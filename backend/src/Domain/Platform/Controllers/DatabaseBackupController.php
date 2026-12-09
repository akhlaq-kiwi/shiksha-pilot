<?php

declare(strict_types=1);

namespace App\Domain\Platform\Controllers;

use App\Domain\Platform\Services\DatabaseBackupService;
use App\Shared\Auth\TokenService;
use App\Shared\BaseController;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;

/** Super Admin: full backups (database + code) to object storage. */
class DatabaseBackupController extends BaseController
{
    public function __construct(
        private DatabaseBackupService $service,
        TokenService $tokenService,
    ) {
        parent::__construct($tokenService);
    }

    public function listBackups(Request $request, Response $response): Response
    {
        $actor = $this->authenticate($request);
        $this->requireRole($actor, ['SUPER_ADMIN']);

        return $this->success($response, $this->service->listBackups());
    }

    public function createBackup(Request $request, Response $response): Response
    {
        $actor = $this->authenticate($request);
        $this->requireRole($actor, ['SUPER_ADMIN']);

        // A large dump can outlive the browser/proxy timeout. Keep going if the
        // client disconnects; the history list shows the outcome either way.
        @set_time_limit(0);
        @ignore_user_abort(true);

        $backup = $this->service->createBackup(
            isset($actor['id']) ? (int)$actor['id'] : null,
            'MANUAL',
            $this->clientIp($request)
        );

        return $this->success($response, $backup, 'Backup completed and uploaded.', 201);
    }

    public function deleteBackup(Request $request, Response $response, array $args): Response
    {
        $actor = $this->authenticate($request);
        $this->requireRole($actor, ['SUPER_ADMIN']);

        $this->service->deleteBackup(
            (int)($args['id'] ?? 0),
            isset($actor['id']) ? (int)$actor['id'] : null,
            $this->clientIp($request)
        );

        return $this->success($response, null, 'Backup deleted.');
    }

    /** ?part=database (default) or ?part=code */
    private function part(Request $request): string
    {
        return (($request->getQueryParams()['part'] ?? '') === 'code') ? 'code' : 'database';
    }

    private function clientIp(Request $request): string
    {
        $server = $request->getServerParams();

        return (string)($server['HTTP_X_FORWARDED_FOR'] ?? $server['REMOTE_ADDR'] ?? '');
    }

    /** Returns a short-lived download URL (S3), or a URL to the streaming endpoint (local driver). */
    public function getDownloadUrl(Request $request, Response $response, array $args): Response
    {
        $actor = $this->authenticate($request);
        $this->requireRole($actor, ['SUPER_ADMIN']);

        $id       = (int)($args['id'] ?? 0);
        $download = $this->service->getDownload($id, $this->part($request));

        return $this->success($response, [
            'type'       => $download['type'],
            'url'        => $download['type'] === 'url' ? $download['url'] : null,
            'file_name'  => $download['file_name'],
            'expires_in' => $download['type'] === 'url' ? 900 : null,
        ]);
    }

    /** Streams a backup stored with the local driver (development only). */
    public function downloadFile(Request $request, Response $response, array $args): Response
    {
        $actor = $this->authenticate($request);
        $this->requireRole($actor, ['SUPER_ADMIN']);

        $download = $this->service->getDownload((int)($args['id'] ?? 0), $this->part($request));
        if ($download['type'] !== 'file') {
            return $this->error($response, 'This backup is stored on S3; use the download URL.', 400);
        }

        $handle = fopen($download['path'], 'rb');
        if ($handle === false) {
            return $this->error($response, 'Unable to read the backup file.', 500);
        }

        return $response
            ->withBody(new Stream($handle))
            ->withHeader('Content-Type', 'application/gzip')
            ->withHeader('Content-Length', (string)filesize($download['path']))
            ->withHeader('Content-Disposition', 'attachment; filename="' . basename($download['file_name']) . '"')
            ->withHeader('Cache-Control', 'no-store');
    }
}
