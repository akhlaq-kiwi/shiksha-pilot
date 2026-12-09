<?php

declare(strict_types=1);

namespace App\Domain\Platform\Controllers;

use App\Domain\Platform\Services\AppVersionService;
use App\Shared\Auth\TokenService;
use App\Shared\BaseController;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Mobile app version control: Super Admin settings + the app's public check. */
class AppVersionController extends BaseController
{
    public function __construct(
        private AppVersionService $service,
        TokenService $tokenService,
    ) {
        parent::__construct($tokenService);
    }

    /** GET /api/platform/app-version: live setting + history (Super Admin). */
    public function getSettings(Request $request, Response $response): Response
    {
        $actor = $this->authenticate($request);
        $this->requireRole($actor, ['SUPER_ADMIN']);

        $platform = (string)($request->getQueryParams()['platform'] ?? 'android');

        return $this->success($response, [
            'current' => $this->service->current($platform),
            'history' => $this->service->history($platform),
        ]);
    }

    /** POST /api/platform/app-version: publish a new version (Super Admin). */
    public function publish(Request $request, Response $response): Response
    {
        $actor = $this->authenticate($request);
        $this->requireRole($actor, ['SUPER_ADMIN']);

        $server = $request->getServerParams();
        $ip     = (string)($server['HTTP_X_FORWARDED_FOR'] ?? $server['REMOTE_ADDR'] ?? '');

        $current = $this->service->publish(
            (array)($request->getParsedBody() ?? []),
            isset($actor['id']) ? (int)$actor['id'] : null,
            $ip
        );

        return $this->success($response, $current, 'App version updated.', 201);
    }

    /**
     * GET /api/app/version?platform=android&version=1.0.0&build=8
     * Public (no login): the app calls it before and after sign-in.
     */
    public function check(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();

        $result = $this->service->check(
            (string)($q['platform'] ?? 'android'),
            trim((string)($q['version'] ?? '')),
            (int)($q['build'] ?? 0)
        );

        return $this->success($response, $result)
            ->withHeader('Cache-Control', 'no-store');
    }
}
