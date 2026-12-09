<?php

declare(strict_types=1);

namespace App\Domain\Platform\Services;

use App\Domain\Platform\Repositories\AuditLogRepository;
use App\Shared\Backup\TarGzWriter;
use App\Shared\Exceptions\AppException;
use App\Shared\Exceptions\NotFoundException;
use App\Shared\Storage\StorageService;
use FilesystemIterator;
use PDO;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Full backups, taken on demand from Super Admin. Each backup is one folder
 * in object storage with two parts:
 *
 *   <root>/backups/YYYY/MM/<stamp>-<random>/database/shikshapilot-database-*.sql.gz
 *   <root>/backups/YYYY/MM/<stamp>-<random>/code/shikshapilot-code-*.tar.gz
 *
 * database: pure-PHP logical dump over PDO (no mysqldump/exec, which shared
 *   hosting often disables), read inside a REPEATABLE READ consistent snapshot
 *   and gzip-streamed to disk, so memory stays flat.
 * code: the deployed backend (src, vendor, config, public incl. any uploads on
 *   disk, and .env) plus, when deployed under <webroot>/api, the built frontend
 *   in the web root, as a .tar.gz laid out so it extracts straight into the
 *   web root.
 *
 * Restore:  gunzip < database.sql.gz | mysql -u USER -p DBNAME
 *           tar -xzf code.tar.gz -C <webroot>
 */
class DatabaseBackupService
{
    private const LOCK_NAME = 'shikshapilot_db_backup';

    /** Flush an INSERT once it reaches this many bytes (well under max_allowed_packet). */
    private const MAX_INSERT_BYTES = 1_000_000;

    private const BINARY_TYPES = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit'];
    private const NUMERIC_TYPES = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real', 'year'];

    /** Never archived: local backup storage (would nest backups) and VCS/tooling dirs. */
    private const CODE_EXCLUDE_DIRS = ['storage', '.git', 'node_modules'];

    /**
     * @param PDO   $pdo    shared application connection (bookkeeping only)
     * @param array $dbConf ['host','port','dbname','user','pass'] for a dedicated dump connection
     */
    public function __construct(
        private PDO $pdo,
        private StorageService $storage,
        private array $dbConf,
        private AuditLogRepository $auditLogs,
    ) {}

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Take a backup now (database + code). Blocks until both parts are uploaded;
     * callers in a web request should set_time_limit(0) + ignore_user_abort(true).
     *
     * @param 'MANUAL'|'CRON' $source
     */
    public function createBackup(?int $userId, string $source = 'MANUAL', string $ip = ''): array
    {
        // Server-side lock so two clicks can't run at once.
        // MySQL releases it automatically if the holding process dies.
        $locked = (int)$this->pdo->query("SELECT GET_LOCK('" . self::LOCK_NAME . "', 0)")->fetchColumn();
        if ($locked !== 1) {
            throw new AppException('A backup is already in progress. Please wait for it to finish.', 409, 'BACKUP_IN_PROGRESS');
        }

        $backupId = 0;
        $uploaded = []; // [key, driver] of parts already stored, removed again on failure
        $tmpFiles = [];

        try {
            // We hold the lock, so any row still RUNNING belongs to a dead process.
            $this->expireStaleRuns();

            $dbName = (string)$this->dbConf['dbname'];
            $safeDb = preg_replace('/[^A-Za-z0-9_-]/', '', $dbName) ?: 'db';
            $stamp  = date('Ymd-His');
            // Random suffix: object keys must not be guessable.
            $folder   = date('Y/m') . '/' . $stamp . '-' . bin2hex(random_bytes(12));
            $dbFile   = sprintf('shikshapilot-database-%s-%s.sql.gz', $safeDb, $stamp);
            $codeFile = sprintf('shikshapilot-code-%s.tar.gz', $stamp);

            $this->pdo->prepare("
                INSERT INTO database_backups
                    (folder, file_name, code_file_name, storage_driver, status, trigger_source, triggered_by_user_id, started_at)
                VALUES (:folder, :file, :code_file, :driver, 'RUNNING', :source, :uid, NOW())
            ")->execute([
                ':folder'    => $folder,
                ':file'      => $dbFile,
                ':code_file' => $codeFile,
                ':driver'    => $this->storage->usesS3() ? 's3' : 'local',
                ':source'    => $source === 'CRON' ? 'CRON' : 'MANUAL',
                ':uid'       => $userId,
            ]);
            $backupId = (int)$this->pdo->lastInsertId();

            // 1. Database
            $tmpFiles[] = $dbTmp = $this->tempFile();
            $stats    = $this->dumpTo($dbTmp, $dbName);
            $dbSize   = (int)filesize($dbTmp);
            $dbStored = $this->storage->storeBackupFile($dbTmp, $folder . '/database/' . $dbFile, 'application/gzip');
            $uploaded[] = $dbStored;
            @unlink($dbTmp);

            // 2. Code + .env
            $tmpFiles[] = $codeTmp = $this->tempFile();
            $codeFiles  = $this->archiveCodeTo($codeTmp, $dbFile);
            $codeSize   = (int)filesize($codeTmp);
            $codeStored = $this->storage->storeBackupFile($codeTmp, $folder . '/code/' . $codeFile, 'application/gzip');
            $uploaded[] = $codeStored;

            $this->pdo->prepare("
                UPDATE database_backups
                SET status = 'COMPLETED', storage_driver = :driver,
                    storage_key = :key, size_bytes = :size, table_count = :tables, row_count = :rows,
                    code_storage_key = :code_key, code_size_bytes = :code_size, code_file_count = :code_files,
                    completed_at = NOW()
                WHERE id = :id
            ")->execute([
                ':driver'     => $dbStored['driver'],
                ':key'        => $dbStored['key'],
                ':size'       => $dbSize,
                ':tables'     => $stats['tables'],
                ':rows'       => $stats['rows'],
                ':code_key'   => $codeStored['key'],
                ':code_size'  => $codeSize,
                ':code_files' => $codeFiles,
                ':id'         => $backupId,
            ]);

            $this->audit('Backup created', $userId, $ip, sprintf(
                'Backup #%d: database %s (%d tables, %d rows), code %s (%d files).',
                $backupId, $this->humanBytes($dbSize), $stats['tables'], $stats['rows'], $this->humanBytes($codeSize), $codeFiles
            ));
        } catch (Throwable $e) {
            // Don't leave half a backup behind in storage.
            foreach ($uploaded as $part) {
                $this->storage->deleteBackupFile($part['key'], $part['driver']);
            }
            if ($backupId > 0) {
                $this->pdo->prepare("
                    UPDATE database_backups
                    SET status = 'FAILED', error_message = :err, completed_at = NOW(),
                        storage_key = NULL, code_storage_key = NULL
                    WHERE id = :id
                ")->execute([':err' => mb_substr($e->getMessage(), 0, 2000), ':id' => $backupId]);
            }
            error_log('[BACKUP] Backup #' . $backupId . ' failed: ' . $e->getMessage());

            throw $e instanceof AppException ? $e : new AppException('Backup failed: ' . $e->getMessage());
        } finally {
            foreach ($tmpFiles as $tmp) {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
            $this->pdo->query("SELECT RELEASE_LOCK('" . self::LOCK_NAME . "')")->fetchColumn();
        }

        return $this->getBackup($backupId);
    }

    public function listBackups(int $limit = 100): array
    {
        $this->expireStaleRuns();

        $stmt = $this->pdo->prepare("
            SELECT b.id, b.file_name, b.code_file_name, b.storage_driver,
                   b.size_bytes, b.table_count, b.row_count, b.code_size_bytes, b.code_file_count,
                   (b.storage_key IS NOT NULL) AS has_database, (b.code_storage_key IS NOT NULL) AS has_code,
                   b.status, b.error_message, b.trigger_source, b.triggered_by_user_id,
                   u.name AS triggered_by_name, b.started_at, b.completed_at
            FROM database_backups b
            LEFT JOIN users u ON u.id = b.triggered_by_user_id
            ORDER BY b.id DESC
            LIMIT :lim
        ");
        $stmt->bindValue(':lim', max(1, min($limit, 500)), PDO::PARAM_INT);
        $stmt->execute();

        return array_map(static function (array $r): array {
            $r['has_database'] = (bool)$r['has_database'];
            $r['has_code']     = (bool)$r['has_code'];
            return $r;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function getBackup(int $id): array
    {
        $stmt = $this->pdo->prepare("
            SELECT b.*, u.name AS triggered_by_name
            FROM database_backups b
            LEFT JOIN users u ON u.id = b.triggered_by_user_id
            WHERE b.id = :id
        ");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new NotFoundException('Backup not found.');
        }
        $row['has_database'] = !empty($row['storage_key']);
        $row['has_code']     = !empty($row['code_storage_key']);
        // Internal details; downloads go through getDownload().
        unset($row['storage_key'], $row['code_storage_key'], $row['folder']);

        return $row;
    }

    /**
     * How to download one part of a completed backup.
     *
     * @param 'database'|'code' $part
     * @return array{type:'url',url:string,file_name:string}|array{type:'file',path:string,file_name:string}
     */
    public function getDownload(int $id, string $part = 'database'): array
    {
        $stmt = $this->pdo->prepare("
            SELECT file_name, code_file_name, storage_key, code_storage_key, storage_driver, status
            FROM database_backups WHERE id = :id
        ");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new NotFoundException('Backup not found.');
        }

        $isCode   = $part === 'code';
        $key      = (string)($isCode ? $row['code_storage_key'] : $row['storage_key']);
        $fileName = (string)($isCode ? $row['code_file_name'] : $row['file_name']);
        if ($row['status'] !== 'COMPLETED' || $key === '') {
            throw new AppException('This part of the backup is not available for download.', 400, 'BACKUP_NOT_READY');
        }

        if ($row['storage_driver'] === 's3') {
            $url = $this->storage->backupFileUrl($key, 900);
            if ($url === null) {
                throw new AppException('S3 storage is not configured on this server.', 500, 'STORAGE_UNAVAILABLE');
            }
            return ['type' => 'url', 'url' => $url, 'file_name' => $fileName];
        }

        $path = $this->storage->localBackupFilePath($key);
        if ($path === null) {
            throw new NotFoundException('Backup file is missing from local storage.');
        }

        return ['type' => 'file', 'path' => $path, 'file_name' => $fileName];
    }

    /**
     * Permanently delete a backup: both files in storage, then its history row.
     * If storage refuses, nothing is removed from the history.
     */
    public function deleteBackup(int $id, ?int $userId = null, string $ip = ''): void
    {
        $this->expireStaleRuns();

        $stmt = $this->pdo->prepare("
            SELECT id, status, storage_driver, storage_key, code_storage_key, size_bytes, code_size_bytes, started_at
            FROM database_backups WHERE id = :id
        ");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new NotFoundException('Backup not found.');
        }
        if ($row['status'] === 'RUNNING') {
            throw new AppException('This backup is still running. Wait for it to finish before deleting it.', 409, 'BACKUP_IN_PROGRESS');
        }

        foreach (['storage_key', 'code_storage_key'] as $col) {
            $key = (string)($row[$col] ?? '');
            if ($key !== '' && !$this->storage->deleteBackupFile($key, (string)$row['storage_driver'])) {
                throw new AppException('Could not delete the backup file from storage. Nothing was removed; please try again.', 502, 'BACKUP_DELETE_FAILED');
            }
        }

        $this->pdo->prepare('DELETE FROM database_backups WHERE id = :id')->execute([':id' => $id]);

        $this->audit('Backup deleted', $userId, $ip, sprintf(
            'Backup #%d from %s deleted (database %s, code %s).',
            $id,
            (string)$row['started_at'],
            $row['size_bytes'] !== null ? $this->humanBytes((int)$row['size_bytes']) : 'none',
            $row['code_size_bytes'] !== null ? $this->humanBytes((int)$row['code_size_bytes']) : 'none'
        ));
    }

    // -------------------------------------------------------------------------
    // Code archive
    // -------------------------------------------------------------------------

    /**
     * Archive the deployed application into $path. Returns the number of files.
     *
     * Layout mirrors the server so it extracts straight into the web root:
     *   api/...          backend (incl. .env, config/, vendor/, public/uploads)
     *   index.html, assets/, .htaccess, ...   built frontend (only when the
     *                    backend is deployed as <webroot>/api, as on Hostinger)
     */
    private function archiveCodeTo(string $path, string $dbFileName): int
    {
        $apiRoot = dirname(__DIR__, 4);   // .../api (prod) or backend/ (local)
        $tar     = new TarGzWriter($path);

        try {
            $this->addTree($tar, $apiRoot, 'api', self::CODE_EXCLUDE_DIRS);

            $webRoot = dirname($apiRoot);
            $hasFrontend = basename($apiRoot) === 'api' && is_file($webRoot . '/index.html');
            if ($hasFrontend) {
                // Top-level files of the web root (index.html, .htaccess, icons...) and assets/.
                foreach (new FilesystemIterator($webRoot, FilesystemIterator::SKIP_DOTS) as $item) {
                    /** @var SplFileInfo $item */
                    if ($item->isFile() && !$item->isLink()) {
                        $tar->addFile($item->getPathname(), $item->getFilename());
                    }
                }
                if (is_dir($webRoot . '/assets')) {
                    $this->addTree($tar, $webRoot . '/assets', 'assets', []);
                }
            }

            $tar->addString('_RESTORE_README.txt', $this->restoreReadme($dbFileName, $hasFrontend, is_file($apiRoot . '/.env')));
            $tar->close();
        } catch (Throwable $e) {
            $tar->close();
            throw $e;
        }

        return $tar->fileCount();
    }

    /** Recursively add $dir under $prefix, skipping symlinks and top-level $excludeDirs. */
    private function addTree(TarGzWriter $tar, string $dir, string $prefix, array $excludeDirs): void
    {
        $dir   = rtrim($dir, '/');
        $inner = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            static function (SplFileInfo $f) use ($dir, $excludeDirs): bool {
                if ($f->isLink()) {
                    return false;
                }
                // Excludes apply to the top level only (e.g. api/storage, not vendor/x/storage).
                return !($f->isDir() && dirname($f->getPathname()) === $dir && in_array($f->getFilename(), $excludeDirs, true));
            }
        );

        foreach (new RecursiveIteratorIterator($inner) as $file) {
            /** @var SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }
            if (!$file->isReadable()) {
                throw new AppException('Cannot read ' . $file->getPathname() . ' for the code backup (check file permissions).');
            }
            $relative = substr($file->getPathname(), strlen($dir) + 1);
            $tar->addFile($file->getPathname(), $prefix . '/' . str_replace('\\', '/', $relative));
        }
    }

    private function restoreReadme(string $dbFileName, bool $hasFrontend, bool $hasEnv): string
    {
        $lines = [
            'ShikshaPilot backup - code archive',
            'Created: ' . date('Y-m-d H:i:s T'),
            '',
            'Contents:',
            '  api/        Backend: src/, vendor/, config/, public/ (incl. any uploads stored on disk)'
                . ($hasEnv ? ', and .env' : ' (no .env file was present on the server)'),
            $hasFrontend ? '  (root)      Built frontend: index.html, assets/, .htaccess, ...' : '  (frontend not included: backend was not deployed as <webroot>/api)',
            '',
            'Restore:',
            '  1. Extract into the web root:   tar -xzf <this file> -C <webroot>',
            '  2. Restore the database from the matching database/ part:',
            '       gunzip < ' . $dbFileName . ' | mysql -u USER -p DBNAME',
            '  3. If restoring to a different server, update api/.env (DB_*, AWS_*, SMTP_*, JWT_SECRET).',
            '',
            'SECURITY: api/.env contains live credentials. Keep this archive private.',
            '',
        ];

        return implode("\n", $lines);
    }

    private function tempFile(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'spbak_');
        if ($tmp === false) {
            throw new AppException('Unable to create a temporary file for the backup.');
        }

        return $tmp;
    }

    private function audit(string $action, ?int $userId, string $ip, string $description): void
    {
        try {
            $name = 'System';
            $role = 'SYSTEM';
            if ($userId) {
                $stmt = $this->pdo->prepare('SELECT name, role FROM users WHERE id = :id');
                $stmt->execute([':id' => $userId]);
                if ($u = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $name = (string)$u['name'];
                    $role = (string)$u['role'];
                }
            }
            $this->auditLogs->log($action, null, $name, $ip, $role, $description);
        } catch (Throwable $e) {
            error_log('[BACKUP] Audit log failed: ' . $e->getMessage()); // never fail a backup over logging
        }
    }

    private function humanBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $n = (float)$bytes;
        while ($n >= 1024 && $i < count($units) - 1) {
            $n /= 1024;
            $i++;
        }

        return ($i === 0 ? (string)$bytes : number_format($n, 1)) . ' ' . $units[$i];
    }

    // -------------------------------------------------------------------------
    // Dump
    // -------------------------------------------------------------------------

    /** @return array{tables:int,rows:int} */
    private function dumpTo(string $path, string $dbName): array
    {
        $gz = gzopen($path, 'wb6');
        if ($gz === false) {
            throw new AppException('Unable to open the temporary backup file for writing.');
        }

        $write = static function (string $s) use ($gz): void {
            if (gzwrite($gz, $s) === false) {
                throw new AppException('Failed writing to the temporary backup file (disk full?).');
            }
        };

        $db = $this->openDumpConnection();
        $tableCount = 0;
        $rowCount   = 0;

        try {
            // Point-in-time snapshot across all InnoDB tables, like mysqldump --single-transaction.
            $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

            $version = (string)($this->all($db, 'SELECT VERSION()')[0][0] ?? '');
            $objects = $this->all($db, 'SHOW FULL TABLES');
            $tables  = [];
            $views   = [];
            foreach ($objects as [$name, $type]) {
                if ($type === 'VIEW') {
                    $views[] = $name;
                } else {
                    $tables[] = $name;
                }
            }

            $write("-- ShikshaPilot database backup\n");
            $write('-- Database: ' . $dbName . "\n");
            $write('-- Server version: ' . $version . "\n");
            $write('-- Generated: ' . gmdate('Y-m-d H:i:s') . " UTC\n");
            $write('-- Tables: ' . count($tables) . ', Views: ' . count($views) . "\n");
            $write("-- Restore: gunzip < file.sql.gz | mysql -u USER -p DBNAME\n\n");
            $write("SET NAMES utf8mb4;\n");
            $write("SET TIME_ZONE = '+00:00';\n");
            $write("SET FOREIGN_KEY_CHECKS = 0;\n");
            $write("SET UNIQUE_CHECKS = 0;\n");
            $write("SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");

            foreach ($tables as $table) {
                $rowCount += $this->dumpTable($db, $table, $write);
                $tableCount++;
            }

            foreach ($views as $view) {
                $create = (string)($this->all($db, 'SHOW CREATE VIEW ' . $this->ident($view))[0][1] ?? '');
                // DEFINER would tie the view to a user that may not exist where it is restored.
                $create = preg_replace('/\sDEFINER=`[^`]*`@`[^`]*`/', '', $create) ?? $create;
                $write("\n-- View " . $this->ident($view) . "\n");
                $write('DROP VIEW IF EXISTS ' . $this->ident($view) . ";\n");
                $write($create . ";\n");
            }

            $write("\nSET FOREIGN_KEY_CHECKS = 1;\n");
            $write("SET UNIQUE_CHECKS = 1;\n");
            $write("-- Dump completed\n");

            $db->exec('COMMIT');
        } finally {
            gzclose($gz);
        }

        return ['tables' => $tableCount, 'rows' => $rowCount];
    }

    /** Writes DROP/CREATE + batched INSERTs for one table. Returns rows written. */
    private function dumpTable(PDO $db, string $table, callable $write): int
    {
        $create = $this->all($db, 'SHOW CREATE TABLE ' . $this->ident($table))[0][1] ?? null;
        if ($create === null) {
            return 0;
        }

        $write("\n-- Table " . $this->ident($table) . "\n");
        $write('DROP TABLE IF EXISTS ' . $this->ident($table) . ";\n");
        $write($create . ";\n");

        // Column list, skipping generated columns (MySQL rejects explicit values for them).
        $colStmt = $db->prepare("
            SELECT COLUMN_NAME, DATA_TYPE, EXTRA
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
            ORDER BY ORDINAL_POSITION
        ");
        $colStmt->execute([':t' => $table]);
        $columns = [];
        foreach ($colStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            // Only true generated columns. Note MySQL 8 reports plain
            // "DEFAULT CURRENT_TIMESTAMP" columns as EXTRA='DEFAULT_GENERATED';
            // those hold real data and must be kept.
            if (preg_match('/\b(VIRTUAL|STORED) GENERATED\b/i', (string)$c['EXTRA'])) {
                continue;
            }
            $columns[] = ['name' => $c['COLUMN_NAME'], 'type' => strtolower((string)$c['DATA_TYPE'])];
        }
        if ($columns === []) {
            return 0;
        }

        $colList = implode(', ', array_map(fn($c) => $this->ident($c['name']), $columns));
        $prefix  = 'INSERT INTO ' . $this->ident($table) . ' (' . $colList . ") VALUES\n";

        // Unbuffered: rows stream from the server instead of being held in memory.
        $rows  = $db->query('SELECT ' . $colList . ' FROM ' . $this->ident($table), PDO::FETCH_NUM);
        $count = 0;
        $batch = '';

        foreach ($rows as $row) {
            $values = [];
            foreach ($row as $i => $value) {
                $values[] = $this->sqlValue($db, $value, $columns[$i]['type']);
            }
            $tuple = '(' . implode(',', $values) . ')';

            if ($batch !== '' && strlen($batch) + strlen($tuple) > self::MAX_INSERT_BYTES) {
                $write($prefix . $batch . ";\n");
                $batch = '';
            }
            $batch .= ($batch === '' ? '' : ",\n") . $tuple;
            $count++;
        }
        $rows->closeCursor();

        if ($batch !== '') {
            $write($prefix . $batch . ";\n");
        }

        return $count;
    }

    private function sqlValue(PDO $db, mixed $value, string $type): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (in_array($type, self::BINARY_TYPES, true)) {
            return $value === '' ? "''" : '0x' . bin2hex((string)$value);
        }
        if (in_array($type, self::NUMERIC_TYPES, true) && is_numeric($value)) {
            return (string)$value;
        }

        return $db->quote((string)$value);
    }

    /**
     * Run a small query to completion. On an unbuffered connection every result
     * set must be fully consumed before the next query can run.
     */
    private function all(PDO $db, string $sql): array
    {
        $stmt = $db->query($sql);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        $stmt->closeCursor();

        return $rows;
    }

    private function ident(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private function openDumpConnection(): PDO
    {
        $c   = $this->dbConf;
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $c['host'],
            $c['port'] ?: '3306',
            $c['dbname']
        );
        $db = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE                  => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
            PDO::ATTR_EMULATE_PREPARES         => true,
            PDO::ATTR_STRINGIFY_FETCHES        => true,
        ]);
        $db->exec('SET NAMES utf8mb4');
        // UTC so TIMESTAMP values round-trip exactly (header sets the same on restore).
        $db->exec("SET time_zone = '+00:00'");
        // Long tables can take a while to stream; don't let the server drop us mid-read.
        $db->exec('SET SESSION net_write_timeout = 600');
        $db->exec('SET SESSION wait_timeout = 3600');

        return $db;
    }

    /**
     * A live backup always holds LOCK_NAME. If nobody holds it (or we do, before
     * starting), any RUNNING row is left over from a process that was killed.
     */
    private function expireStaleRuns(): void
    {
        $holder = $this->pdo->query("SELECT IS_USED_LOCK('" . self::LOCK_NAME . "')")->fetchColumn();
        $mine   = $this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
        if ($holder !== null && (string)$holder !== (string)$mine) {
            return; // another process is genuinely running a backup
        }

        $this->pdo->exec("
            UPDATE database_backups
            SET status = 'FAILED', completed_at = NOW(),
                error_message = 'Backup did not finish (process stopped or timed out).'
            WHERE status = 'RUNNING'
        ");
    }
}
