<?php

declare(strict_types=1);

namespace App\Domain\Auth\Controllers;

use App\Domain\Auth\Services\AuthService;
use App\Shared\Auth\TokenService;
use App\Shared\BaseController;
use App\Shared\Http\RequestParser;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class AuthController extends BaseController
{
    public function __construct(
        private readonly AuthService $authService,
        TokenService $tokenService,
    ) {
        parent::__construct($tokenService);
    }

    /**
     * POST /auth/identify
     *
     * Body: { "phone": "..." }
     * Returns 200 when the phone exists; exceptions bubble to the global handler.
     */
    public function identify(Request $request, Response $response): Response
    {
        $body = RequestParser::body($request);
        RequestParser::required($body, ['phone']);

        $phone = (string) $body['phone'];

        $this->authService->identify($phone);

        return $this->success($response, null, 'Phone number found.');
    }

    /**
     * POST /auth/login
     *
     * Body: { "phone": "...", "password": "..." }
     * Returns 200 with token + user profile; exceptions bubble to the global handler.
     */
    public function login(Request $request, Response $response): Response
    {
        $body = RequestParser::body($request);
        RequestParser::required($body, ['phone', 'password']);

        $phone    = (string) $body['phone'];
        $password = (string) $body['password'];

        $subdomain = $request->getHeaderLine('X-School-Subdomain');
        if (empty($subdomain)) {
            $subdomain = null;
        }

        $clientType = $body['client_type'] ?? null;

        $result = $this->authService->login($phone, $password, $subdomain, $clientType);

        return $this->success($response, $result, 'Login successful.');
    }

    /**
     * POST /api/auth/change-password
     *
     * Body: { "new_password": "..." }
     * Requires a valid auth token.
     */
    public function changePassword(Request $request, Response $response): Response
    {
        $claims = $this->authenticate($request);
        $role = strtoupper($claims['role'] ?? '');

        $body = RequestParser::body($request);
        RequestParser::required($body, ['new_password']);

        $currentPassword = $body['current_password'] ?? null;

        // Strictly require current password for TEACHER and STUDENT roles!
        if ($role === 'TEACHER' || $role === 'STUDENT') {
            if ($currentPassword === null || $currentPassword === '') {
                throw new \App\Shared\Exceptions\ValidationException(['current_password' => 'Current password is required.']);
            }
        }

        $this->authService->changePassword(
            (int) $claims['id'], 
            $currentPassword, 
            (string) $body['new_password'], 
            $role
        );

        return $this->success($response, null, 'Password updated successfully.');
    }

    /**
     * POST /api/auth/verify-password
     *
     * Body: { "password": "..." }
     * Requires a valid auth token.
     */
    public function verifyPassword(Request $request, Response $response): Response
    {
        $claims = $this->authenticate($request);
        $body = RequestParser::body($request);
        RequestParser::required($body, ['password']);

        $isValid = $this->authService->verifyPassword((int) $claims['id'], (string) $body['password']);
        if (!$isValid) {
            throw new \App\Shared\Exceptions\ValidationException(['password' => 'Current password is incorrect.'], 'Current password is incorrect.');
        }

        return $this->success($response, ['verified' => true], 'Password verified successfully.');
    }

    /**
     * POST /api/auth/app-lock
     *
     * Body: { "pin": "1234", "password": "..." }
     * Requires a valid auth token.
     */
    public function enableAppLock(Request $request, Response $response): Response
    {
        $claims = $this->authenticate($request);
        $body = RequestParser::body($request);
        RequestParser::required($body, ['pin', 'password']);

        $result = $this->authService->enableAppLock(
            (int) $claims['id'],
            (string) $body['pin'],
            (string) $body['password']
        );

        return $this->success($response, $result, 'App Lock enabled successfully.');
    }

    /**
     * POST /api/auth/app-lock/verify
     *
     * Body: { "pin": "1234" }
     * Requires a valid auth token.
     */
    public function verifyAppLock(Request $request, Response $response): Response
    {
        $claims = $this->authenticate($request);
        $body = RequestParser::body($request);
        RequestParser::required($body, ['pin']);

        $isValid = $this->authService->verifyAppLockPin((int) $claims['id'], (string) $body['pin']);
        if (!$isValid) {
            throw new \App\Shared\Exceptions\ValidationException(
                ['pin' => 'Incorrect PIN. Please try again.'],
                'Incorrect PIN. Please try again.'
            );
        }

        return $this->success($response, ['verified' => true], 'PIN verified successfully.');
    }

    /**
     * POST /api/auth/app-lock/disable
     *
     * Body: { "password": "..." }
     * Requires a valid auth token.
     */
    public function disableAppLock(Request $request, Response $response): Response
    {
        $claims = $this->authenticate($request);
        $body = RequestParser::body($request);
        RequestParser::required($body, ['password']);

        $result = $this->authService->disableAppLock(
            (int) $claims['id'],
            (string) $body['password']
        );

        return $this->success($response, $result, 'App Lock disabled successfully.');
    }

    /**
     * POST /api/auth/app-lock/forgot-pin/request-otp
     *
     * Sends a 4-digit OTP to user's registered email.
     * Requires a valid auth token.
     */
    public function requestAppLockForgotPinOtp(Request $request, Response $response): Response
    {
        $claims = $this->authenticate($request);
        $result = $this->authService->requestAppLockForgotPinOtp((int) $claims['id']);

        if (isset($result['code']) && $result['code'] === 'NO_EMAIL_REGISTERED') {
            $body = [
                'status'  => 'error',
                'code'    => 'NO_EMAIL_REGISTERED',
                'message' => $result['message'],
                'data'    => null,
            ];
            return \App\Shared\Http\ResponseFormatter::write($response, $body, 400);
        }

        return $this->success($response, $result, $result['message'] ?? 'OTP sent successfully.');
    }

    /**
     * POST /api/auth/app-lock/forgot-pin/verify-otp
     *
     * Body: { "otp": "1234", "new_pin": "5678" }
     * Requires a valid auth token.
     */
    public function verifyAppLockForgotPinOtp(Request $request, Response $response): Response
    {
        $claims = $this->authenticate($request);
        $body = RequestParser::body($request);
        RequestParser::required($body, ['otp', 'new_pin']);

        $result = $this->authService->resetAppLockPinWithOtp(
            (int) $claims['id'],
            (string) $body['otp'],
            (string) $body['new_pin']
        );

        return $this->success($response, $result, 'App Lock PIN reset successfully.');
    }

    /**
     * GET /api/auth/profile
     *
     * Requires a valid auth token.
     */
    public function getProfile(Request $request, Response $response): Response
    {
        $claims = $this->authenticate($request);

        $profile = $this->authService->getProfile((int) $claims['id']);

        return $this->success($response, $profile, 'Profile fetched successfully.');
    }

    // ---------------------------------------------------------------------
    // Account deletion requests (PF-04)
    // ---------------------------------------------------------------------

    /** Current deletion state, so the app can show the right thing in Settings. */
    public function getAccountDeletionRequest(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);

        return $this->success($response, [
            'request' => $this->authService->getDeletionRequest((int)$user['id']),
        ]);
    }

    public function requestAccountDeletion(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $body = (array)($request->getParsedBody() ?? []);

        $reason = trim((string)($body['reason'] ?? ''));
        if (mb_strlen($reason) > 2000) {
            $reason = mb_substr($reason, 0, 2000);
        }

        $result = $this->authService->requestDeletion((int)$user['id'], $reason);

        $message = $result['already_pending']
            ? 'A deletion request is already being processed for this account.'
            : 'Deletion request received.';

        return $this->success($response, $result, $message);
    }

    public function cancelAccountDeletion(Request $request, Response $response, array $args): Response
    {
        $user = $this->authenticate($request);

        $cancelled = $this->authService->cancelDeletionRequest((int)$user['id'], (int)$args['id']);
        if (!$cancelled) {
            return $this->error($response, 'No pending deletion request to withdraw.', 404);
        }

        return $this->success($response, null, 'Deletion request withdrawn.');
    }

    // ---------------------------------------------------------------------
    // Handwritten signature management (Settings -> Upload Signature)
    // ---------------------------------------------------------------------

    private function resolveRequestedAcademicYearId(Request $request, array $body = []): ?int
    {
        $raw = $request->getHeaderLine('X-Academic-Year-Id');
        if ($raw === '' || !is_numeric($raw)) {
            $q = $request->getQueryParams()['academic_year_id'] ?? $body['academic_year_id'] ?? null;
            if ($q !== null && is_numeric($q)) {
                $raw = (string)$q;
            }
        }
        return ($raw !== '' && is_numeric($raw) && (int)$raw > 0) ? (int)$raw : null;
    }

    public function getSignature(Request $request, Response $response): Response
    {
        $claims = $this->authenticate($request);
        $ayId = $this->resolveRequestedAcademicYearId($request);
        $data = $this->authService->getSignature((int)$claims['id'], $ayId);
        return $this->success($response, $data, 'Signature fetched successfully.');
    }

    public function extractSignature(Request $request, Response $response): Response
    {
        $claims = $this->authenticate($request);
        $uploadedFiles = $request->getUploadedFiles();
        if (empty($uploadedFiles)) {
            return $this->error($response, 'Please select a signature image to extract.', 400);
        }

        $fileKey = isset($uploadedFiles['signature']) ? 'signature' : array_key_first($uploadedFiles);
        $uploadedFile = $uploadedFiles[$fileKey];

        if ($uploadedFile->getError() !== UPLOAD_ERR_OK) {
            return $this->error($response, 'Failed to read uploaded image file.', 400);
        }

        if ($uploadedFile->getSize() > 10 * 1024 * 1024) {
            return $this->error($response, 'Signature image must be smaller than 10MB.', 400);
        }

        $filename = (string)$uploadedFile->getClientFilename();
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($ext !== '' && !in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) {
            return $this->error($response, 'Only PNG, JPG, JPEG, and WEBP signature photos are accepted.', 400);
        }

        $stream = $uploadedFile->getStream();
        $stream->rewind();
        $bytes = (string)$stream->getContents();

        $ayId = $this->resolveRequestedAcademicYearId($request);
        $result = $this->authService->extractSignaturePreview((int)$claims['id'], $bytes, $ayId);
        return $this->success($response, $result, 'Signature extracted cleanly. Please review before saving.');
    }

    public function saveSignature(Request $request, Response $response): Response
    {
        $claims = $this->authenticate($request);
        $uploadedFiles = $request->getUploadedFiles();

        if (!empty($uploadedFiles)) {
            $fileKey = isset($uploadedFiles['signature']) ? 'signature' : array_key_first($uploadedFiles);
            $uploadedFile = $uploadedFiles[$fileKey];
            if ($uploadedFile->getError() !== UPLOAD_ERR_OK) {
                return $this->error($response, 'Failed to read uploaded image file.', 400);
            }
            if ($uploadedFile->getSize() > 10 * 1024 * 1024) {
                return $this->error($response, 'Signature image must be smaller than 10MB.', 400);
            }
            $stream = $uploadedFile->getStream();
            $stream->rewind();
            $bytes = (string)$stream->getContents();
            $ayId = $this->resolveRequestedAcademicYearId($request);
            $data = $this->authService->saveSignature((int)$claims['id'], $bytes, false, $ayId);
            return $this->success($response, $data, 'Signature saved successfully.');
        }

        $body = RequestParser::body($request);
        $dataUrl = (string)($body['signature_data_url'] ?? $body['signature_base64'] ?? '');
        if (trim($dataUrl) === '') {
            return $this->error($response, 'No extracted signature provided to save.', 400);
        }

        $ayId = $this->resolveRequestedAcademicYearId($request, $body);
        $data = $this->authService->saveSignature((int)$claims['id'], $dataUrl, true, $ayId);
        return $this->success($response, $data, 'Signature saved successfully.');
    }

    public function removeSignature(Request $request, Response $response): Response
    {
        $claims = $this->authenticate($request);
        $ayId = $this->resolveRequestedAcademicYearId($request);
        $data = $this->authService->removeSignature((int)$claims['id'], $ayId);
        return $this->success($response, $data, 'Signature removed successfully.');
    }
}
