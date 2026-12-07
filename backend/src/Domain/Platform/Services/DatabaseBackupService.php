<?php

declare(strict_types=1);

namespace App\Domain\Platform\Services;

use App\Shared\Exceptions\AppException;
use App\Shared\Exceptions\NotFoundException;
use App\Shared\Storage\StorageService;
use PDO;
use Throwable;

/**
 * Full logical backup of the application database, uploaded to object storage.
 *
 * Pure PHP over PDO (no mysqldump/exec, which shared hosting often disables).
 * The dump is read inside a REPEATABLE READ consistent snapshot, so it is a
 * point-in-time copy of every InnoDB table, and is gzip-streamed to a temp
 * file so memory stays flat regardless of database size. The temp file is then
 * streamed to S3 and removed.
 *
 * Restore:  gunzip < backup.sql.gz | mysql -u USER -p DBNAME
 */
class DatabaseBackupService
{
    private const LOCK_NAME = 'shikshapilot_db_backup';

    /** Flush an INSERT once it reaches this many bytes (well under max_allowed_packet). */
    private const MAX_INSERT_BYTES = 1_000_000;

    private const BINARY_TYPES = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit'];
    private const NUMERIC_TYPES = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real', 'year'];

    /**
     * @param PDO   $pdo    shared application connection (bookkeeping only)
     * @param array $dbConf ['host','port','dbname','user','pass'] for a dedicated dump connection
     */
    public function __construct(
        private PDO $pdo,
        private StorageService $storage,
        private array $dbConf,
    ) {}

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Take a backup now. Blocks until it is uploaded (callers in a web request
     * should set_time_limit(0) + ignore_user_abort(true)).
     *
     * @param 'MANUAL'|'CRON' $source
     */
    public function createBackup(?int $userId, string $source = 'MANUAL'): array
    {
        // Server-side lock so two clicks (or click + cron) can't run at once.
        // MySQL releases it automatically if the holding process dies.
        $locked = (int)$this->pdo->query("SELECT GET_LOCK('" . self::LOCK_NAME . "', 0)")->fetchColumn();
        if ($locked !== 1) {
            throw new AppException('A backup is already in progress. Please wait for it to finish.', 409, 'BACKUP_IN_PROGRESS');
        }
        // We hold the lock, so any row still RUNNING belongs to a dead process.
        $this->expireStaleRuns();

        $dbName   = (string)$this->dbConf['dbname'];
        $safeDb   = preg_replace('/[^A-Za-z0-9_-]/', '', $dbName) ?: 'db';
        // Random suffix: the object key must not be guessable.
        $fileName = sprintf('shikshapilot-%s-%s-%s.sql.gz', $safeDb, date('Ymd-His'), bin2hex(random_bytes(12)));

        $stmt = $this->pdo->prepare("
            INSERT INTO database_backups (file_name, storage_driver, status, trigger_source, triggered_by_user_id, started_at)
            VALUES (:file, :driver, 'RUNNING', :source, :uid, NOW())
        ");
        $stmt->execute([
            ':file'   => $fileName,
            ':driver' => $this->storage->usesS3() ? 's3' : 'local',
            ':source' => $source === 'CRON' ? 'CRON' : 'MANUAL',
            ':uid'    => $userId,
        ]);
        $backupId = (int)$this->pdo->lastInsertId();

        $tmpFile = null;
        try {
            $tmpFile = tempnam(sys_get_temp_dir(), 'spbak_');
            if ($tmpFile === false) {
                throw new AppException('Unable to create a temporary file for the backup.');
            }

            $stats  = $this->dumpTo($tmpFile, $dbName);
            $size   = (int)filesize($tmpFile);
            $stored = $this->storage->storeDatabaseBackup($tmpFile, $fileName);

            $this->pdo->prepare("
                UPDATE database_backups
                SET status = 'COMPLETED', storage_key = :key, storage_driver = :driver, size_bytes = :size,
                    table_count = :tables, row_count = :rows, completed_at = NOW()
                WHERE id = :id
            ")->execute([
                ':key'    => $stored['key'],
                ':driver' => $stored['driver'],
                ':size'   => $size,
                ':tables' => $stats['tables'],
                ':rows'   => $stats['rows'],
                ':id'     => $backupId,
            ]);
        } catch (Throwable $e) {
            $this->pdo->prepare("
                UPDATE database_backups SET status = 'FAILED', error_message = :err, completed_at = NOW() WHERE id = :id
            ")->execute([':err' => mb_substr($e->getMessage(), 0, 2000), ':id' => $backupId]);
            error_log('[DB_BACKUP] Backup #' . $backupId . ' failed: ' . $e->getMessage());

            throw $e instanceof AppException ? $e : new AppException('Backup failed: ' . $e->getMessage());
        } finally {
            if ($tmpFile && is_file($tmpFile)) {
                @unlink($tmpFile);
            }
            $this->pdo->query("SELECT RELEASE_LOCK('" . self::LOCK_NAME . "')")->fetchColumn();
        }

        return $this->getBackup($backupId);
    }

    public function listBackups(int $limit = 100): array
    {
        $this->expireStaleRuns();

        $stmt = $this->pdo->prepare("
            SELECT b.id, b.file_name, b.storage_driver, b.size_bytes, b.table_count, b.row_count,
                   b.status, b.error_message, b.trigger_source, b.triggered_by_user_id,
                   u.name AS triggered_by_name, b.started_at, b.completed_at
            FROM database_backups b
            LEFT JOIN users u ON u.id = b.triggered_by_user_id
            ORDER BY b.id DESC
            LIMIT :lim
        ");
        $stmt->bindValue(':lim', max(1, min($limit, 500)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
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
        unset($row['storage_key']); // internal detail; downloads go through getDownload()

        return $row;
    }

    /**
     * How to download a completed backup.
     *
     * @return array{type:'url',url:string,file_name:string}|array{type:'file',path:string,file_name:string}
     */
    public function getDownload(int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT file_name, storage_key, storage_driver, status FROM database_backups WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new NotFoundException('Backup not found.');
        }
        if ($row['status'] !== 'COMPLETED' || empty($row['storage_key'])) {
            throw new AppException('This backup is not available for download.', 400, 'BACKUP_NOT_READY');
        }

        if ($row['storage_driver'] === 's3') {
            $url = $this->storage->databaseBackupUrl((string)$row['storage_key'], 900);
            if ($url === null) {
                throw new AppException('S3 storage is not configured on this server.', 500, 'STORAGE_UNAVAILABLE');
            }
            return ['type' => 'url', 'url' => $url, 'file_name' => $row['file_name']];
        }

        $path = $this->storage->localDatabaseBackupPath((string)$row['storage_key']);
        if ($path === null) {
            throw new NotFoundException('Backup file is missing from local storage.');
        }

        return ['type' => 'file', 'path' => $path, 'file_name' => $row['file_name']];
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
