<?php

declare(strict_types=1);

namespace App\Domain\Platform\Services;

use App\Domain\Platform\Repositories\AuditLogRepository;
use App\Shared\Exceptions\NotFoundException;
use App\Shared\Exceptions\ValidationException;
use PDO;
use Throwable;

/**
 * Mobile app version control.
 *
 * Super Admin publishes the latest version (name + build number) and whether
 * the update is forced. The app calls the public check endpoint on start and
 * on resume, and shows an update prompt when it is older than the latest.
 */
class AppVersionService
{
    public const PLATFORMS = ['android'];

    public function __construct(
        private PDO $pdo,
        private AuditLogRepository $auditLogs,
    ) {}

    /** The live setting for a platform (newest row). */
    public function current(string $platform = 'android'): array
    {
        $platform = $this->platform($platform);
        $stmt = $this->pdo->prepare("
            SELECT v.*, u.name AS created_by_name
            FROM app_versions v
            LEFT JOIN users u ON u.id = v.created_by_user_id
            WHERE v.platform = :p
            ORDER BY v.id DESC
            LIMIT 1
        ");
        $stmt->execute([':p' => $platform]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new NotFoundException('No app version has been set for this platform.');
        }

        return $this->format($row);
    }

    /** Past settings, newest first (includes the live one). */
    public function history(string $platform = 'android', int $limit = 50): array
    {
        $platform = $this->platform($platform);
        $stmt = $this->pdo->prepare("
            SELECT v.*, u.name AS created_by_name
            FROM app_versions v
            LEFT JOIN users u ON u.id = v.created_by_user_id
            WHERE v.platform = :p
            ORDER BY v.id DESC
            LIMIT :lim
        ");
        $stmt->bindValue(':p', $platform);
        $stmt->bindValue(':lim', max(1, min($limit, 200)), PDO::PARAM_INT);
        $stmt->execute();

        return array_map(fn(array $r) => $this->format($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Publish a new live setting. */
    public function publish(array $input, ?int $userId, string $ip): array
    {
        $platform = $this->platform((string)($input['platform'] ?? 'android'));
        $version  = trim((string)($input['version_name'] ?? ''));
        $buildRaw = $input['build_number'] ?? null;
        $force    = filter_var($input['force_update'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $url      = trim((string)($input['update_url'] ?? ''));
        $notes    = trim((string)($input['release_notes'] ?? ''));

        $errors = [];
        if (!preg_match('/^\d{1,4}(\.\d{1,4}){0,3}$/', $version)) {
            $errors['version_name'] = 'Version must look like 1.0.1 (numbers and dots only).';
        }
        $build = filter_var($buildRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2100000000]]);
        if ($build === false) {
            $errors['build_number'] = 'Build number must be a whole number of 1 or more (the Play "version code").';
        }
        if ($url === '') {
            $url = 'https://play.google.com/store/apps/details?id=com.shikshapilot.app';
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['https', 'market'], true) || strlen($url) > 500) {
            $errors['update_url'] = 'Update link must start with https:// (or market://).';
        }
        if (mb_strlen($notes) > 2000) {
            $errors['release_notes'] = 'Message must be 2000 characters or less.';
        }
        if ($errors) {
            throw new ValidationException($errors);
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO app_versions
                (platform, version_name, build_number, force_update, update_url, release_notes, created_by_user_id)
            VALUES (:p, :v, :b, :f, :u, :n, :uid)
        ");
        $stmt->execute([
            ':p'   => $platform,
            ':v'   => $version,
            ':b'   => $build,
            ':f'   => $force ? 1 : 0,
            ':u'   => $url,
            ':n'   => $notes !== '' ? $notes : null,
            ':uid' => $userId,
        ]);

        $this->audit($userId, $ip, sprintf(
            'Set %s app version to %s (build %d), %s update.',
            $platform, $version, $build, $force ? 'forced' : 'optional'
        ));

        return $this->current($platform);
    }

    /**
     * What the app should do. Public: no secrets here.
     * Pass the app's own version name and build number.
     */
    public function check(string $platform, string $appVersion, int $appBuild): array
    {
        $live = $this->current($platform);

        $cmp = self::compare($appVersion, $appBuild, $live['version_name'], $live['build_number']);
        $updateAvailable = $appVersion !== '' && $cmp < 0;

        return [
            'platform'         => $live['platform'],
            'latest_version'   => $live['version_name'],
            'latest_build'     => $live['build_number'],
            'update_url'       => $live['update_url'],
            'release_notes'    => $live['release_notes'],
            'update_available' => $updateAvailable,
            'force_update'     => $updateAvailable && $live['force_update'],
        ];
    }

    /**
     * Compare version name first (1.2.0 vs 1.10.0 numerically), then build
     * number. Returns -1, 0 or 1 like strcmp.
     */
    public static function compare(string $aVersion, int $aBuild, string $bVersion, int $bBuild): int
    {
        $a = array_map('intval', explode('.', $aVersion));
        $b = array_map('intval', explode('.', $bVersion));
        $len = max(count($a), count($b));
        for ($i = 0; $i < $len; $i++) {
            $x = $a[$i] ?? 0;
            $y = $b[$i] ?? 0;
            if ($x !== $y) {
                return $x <=> $y;
            }
        }

        return $aBuild <=> $bBuild;
    }

    private function platform(string $platform): string
    {
        $platform = strtolower(trim($platform));
        if (!in_array($platform, self::PLATFORMS, true)) {
            throw new ValidationException(['platform' => 'Unsupported platform.']);
        }

        return $platform;
    }

    private function format(array $r): array
    {
        return [
            'id'              => (int)$r['id'],
            'platform'        => $r['platform'],
            'version_name'    => $r['version_name'],
            'build_number'    => (int)$r['build_number'],
            'force_update'    => (bool)$r['force_update'],
            'update_url'      => $r['update_url'],
            'release_notes'   => $r['release_notes'],
            'created_by_name' => $r['created_by_name'] ?? null,
            'created_at'      => $r['created_at'],
        ];
    }

    private function audit(?int $userId, string $ip, string $description): void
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
            $this->auditLogs->log('APP_VERSION_UPDATED', null, $name, $ip, $role, $description);
        } catch (Throwable $e) {
            error_log('[APP_VERSION] Audit log failed: ' . $e->getMessage());
        }
    }
}
