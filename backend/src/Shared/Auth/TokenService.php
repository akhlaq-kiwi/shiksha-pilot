<?php

declare(strict_types=1);

namespace App\Shared\Auth;

use Psr\Http\Message\ServerRequestInterface as Request;
use App\Database\Connection;
use RuntimeException;

/**
 * Session tokens: compact JWTs signed with HMAC-SHA256 (HS256).
 *
 *   base64url(header) . "." . base64url(payload) . "." . base64url(signature)
 *
 * The signature key is JWT_SECRET. Any token that is unsigned, signed with a
 * different key, uses a different algorithm, or has expired is rejected, so
 * clients cannot mint or edit their own claims. (Legacy unsigned base64
 * tokens from before this change are rejected too; users simply log in again.)
 */
class TokenService
{
    private const TOKEN_TTL = 180 * 86400; // 180 days in seconds

    /** Minimum secret length outside local development. */
    private const MIN_SECRET_LENGTH = 32;

    private const DEV_FALLBACK_SECRET = 'local-dev-only-insecure-jwt-secret-do-not-use-in-production';

    private string $secret;

    public function __construct(private readonly Connection $connection)
    {
        $this->secret = self::resolveSecret();
    }

    public function getPdo(): \PDO
    {
        return $this->connection->getPdo();
    }

    /**
     * Sign a payload into a token. Adds 'iat' and an 'exp' claim TOKEN_TTL from now.
     */
    public function encode(array $payload): string
    {
        $now = time();
        $payload['iat'] = $now;
        $payload['exp'] = $now + self::TOKEN_TTL;

        $header  = self::b64url((string)json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body    = self::b64url((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
        $signing = $header . '.' . $body;

        return $signing . '.' . self::b64url($this->sign($signing));
    }

    /**
     * Verify and decode a token. Returns null when the token is malformed,
     * not signed with our key, uses another algorithm, or has expired.
     */
    public function decode(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || in_array('', $parts, true)) {
            return null;
        }
        [$h64, $p64, $s64] = $parts;

        // Pin the algorithm: never trust the header to pick it ("alg":"none" etc.).
        $header = json_decode((string)self::b64urlDecode($h64), true);
        if (!is_array($header) || ($header['alg'] ?? null) !== 'HS256') {
            return null;
        }

        $signature = self::b64urlDecode($s64);
        if ($signature === null || !hash_equals($this->sign($h64 . '.' . $p64), $signature)) {
            return null;
        }

        $payload = json_decode((string)self::b64urlDecode($p64), true);
        if (!is_array($payload)) {
            return null;
        }

        if (!isset($payload['exp']) || !is_int($payload['exp']) || time() > $payload['exp']) {
            return null; // Missing or expired.
        }

        return $payload;
    }

    /**
     * Extract and verify the Bearer token from the Authorization header.
     * Returns null when the header is absent, malformed, or the token is invalid.
     */
    public function fromRequest(Request $request): ?array
    {
        $header = $request->getHeaderLine('Authorization');

        if ($header === '' || !str_starts_with($header, 'Bearer ')) {
            return null;
        }

        $token = trim(substr($header, 7));

        return $token === '' ? null : $this->decode($token);
    }

    private function sign(string $data): string
    {
        return hash_hmac('sha256', $data, $this->secret, true);
    }

    /**
     * JWT_SECRET is required (and must be long) on QA/production: fail closed
     * rather than sign tokens with a guessable key. Local development without
     * one gets a fixed dev key and a log warning.
     */
    private static function resolveSecret(): string
    {
        $secret = trim((string)(getenv('JWT_SECRET') ?: ''));
        $env    = strtolower(trim((string)(getenv('APP_ENV') ?: 'local')));
        $strict = in_array($env, ['production', 'prod', 'qa', 'staging'], true);

        if ($strict && strlen($secret) < self::MIN_SECRET_LENGTH) {
            throw new RuntimeException(sprintf(
                'JWT_SECRET must be set to at least %d characters when APP_ENV=%s.',
                self::MIN_SECRET_LENGTH,
                $env
            ));
        }

        if ($secret === '') {
            error_log('TokenService: JWT_SECRET is not set; using the insecure local development key.');
            return self::DEV_FALLBACK_SECRET;
        }

        return $secret;
    }

    private static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $data): ?string
    {
        if (preg_match('/[^A-Za-z0-9_-]/', $data)) {
            return null;
        }
        $decoded = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }
}
