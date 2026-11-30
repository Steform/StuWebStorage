<?php

declare(strict_types=1);

namespace App\Service\Download;

use App\Service\Audit\DownloadDiagnosticLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief Issue and validate stable HMAC download grants (v2) with a hard cap.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class DownloadGrantService
{
    public const KIND_FILE = 'file';

    public const KIND_ARCHIVE = 'archive';

    public const KIND_PUBLIC_FILE = 'public-file';

    public const KIND_PUBLIC_ARCHIVE = 'public-archive';

    public const ACTOR_USER = 'user';

    public const ACTOR_PUBLIC_CHALLENGE = 'public-challenge';

    public const ERROR_LEGACY = 'grant_legacy';

    public const ERROR_HARD_EXPIRED = 'grant_hard_expired';

    public const ERROR_INVALID = 'grant_invalid';

    private ?int $clockNow = null;

    /**
     * @brief Construct grant service.
     * @param string $appSecret HMAC signing secret.
     * @param int $slideSeconds Idle window used by the lease, in seconds.
     * @param int $hardCapSeconds Absolute lifetime from issue time, in seconds.
     * @param DownloadDiagnosticLogger|null $diagnosticLogger Optional issue logger.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function __construct(
        private readonly string $appSecret,
        private readonly int $slideSeconds = 604800,
        private readonly int $hardCapSeconds = 7776000,
        private readonly ?DownloadDiagnosticLogger $diagnosticLogger = null,
    ) {
    }

    /**
     * @brief Pin the clock for tests. Production callers leave it unset.
     * @param int|null $now Unix timestamp, or null to follow time().
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function pinClock(?int $now): void
    {
        $this->clockNow = $now;
    }

    /**
     * @brief Current unix time used for issue and hard-cap checks.
     * @return int
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function now(): int
    {
        return $this->clockNow ?? time();
    }

    /**
     * @brief Mint a signed v2 grant token. The URL stays stable for the hard cap.
     * @param string $kind Resource kind constant.
     * @param string $resourceId Resource identifier (file id or archive token).
     * @param string $actorType Actor type constant.
     * @param string $actorId Actor identifier.
     * @param string $fingerprint Strong ETag or content fingerprint at issue time.
     * @return string Base64url-encoded grant.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function mint(
        string $kind,
        string $resourceId,
        string $actorType,
        string $actorId,
        string $fingerprint = '',
    ): string {
        $issuedAt = $this->now();
        $hardExpiresAt = $issuedAt + max(1, $this->hardCapSeconds);
        $jti = bin2hex(random_bytes(16));
        $payload = implode('|', [
            'v2',
            $kind,
            $resourceId,
            $actorType,
            $actorId,
            $jti,
            (string) $issuedAt,
            (string) $hardExpiresAt,
            $fingerprint,
        ]);
        $signature = hash_hmac('sha256', $payload, $this->appSecret);
        $token = $this->base64UrlEncode($payload.'|'.$signature);

        $this->diagnosticLogger?->log($this->diagnosticLogger->newDownloadId(), 'grant_issued', 'ok', [
            'actorType' => $actorType,
            'extra' => [
                'jti' => $jti,
                'hard_expires_at' => $hardExpiresAt,
            ],
        ]);

        return $token;
    }

    /**
     * @brief Extract raw grant string from request query or header.
     * @param Request $request HTTP request.
     * @return string
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function extractRawFromRequest(Request $request): string
    {
        $raw = trim((string) $request->query->get('g', ''));
        if ($raw === '') {
            $raw = trim((string) $request->headers->get('X-Download-Grant', ''));
        }

        return $raw;
    }

    /**
     * @brief Parse a v2 grant. Returns null when the token is unusable.
     * @param string $token Encoded grant.
     * @param string|null $expectedKind Optional kind constraint.
     * @param string|null $expectedResourceId Optional resource constraint.
     * @return array{
     *     kind: string,
     *     resourceId: string,
     *     actorType: string,
     *     actorId: string,
     *     jti: string,
     *     issuedAt: int,
     *     hardExpiresAt: int,
     *     fingerprint: string
     * }|null
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function parse(string $token, ?string $expectedKind = null, ?string $expectedResourceId = null): ?array
    {
        $inspection = $this->inspect($token, $expectedKind, $expectedResourceId);

        return $inspection['ok'] ? $inspection['grant'] : null;
    }

    /**
     * @brief Validate a grant and distinguish legacy, hard-cap and invalid tokens.
     * @param string $token Encoded grant.
     * @param string|null $expectedKind Optional kind constraint.
     * @param string|null $expectedResourceId Optional resource constraint.
     * @return array{
     *     ok: bool,
     *     errorCode: string|null,
     *     httpStatus: int,
     *     grant: array{
     *         kind: string,
     *         resourceId: string,
     *         actorType: string,
     *         actorId: string,
     *         jti: string,
     *         issuedAt: int,
     *         hardExpiresAt: int,
     *         fingerprint: string
     *     }|null
     * }
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function inspect(string $token, ?string $expectedKind = null, ?string $expectedResourceId = null): array
    {
        $rejected = static function (string $errorCode, int $status = Response::HTTP_FORBIDDEN): array {
            return [
                'ok' => false,
                'errorCode' => $errorCode,
                'httpStatus' => $status,
                'grant' => null,
            ];
        };

        if ($token === '') {
            return $rejected(self::ERROR_INVALID);
        }

        $decoded = $this->base64UrlDecode($token);
        if ($decoded === null || $decoded === '') {
            return $rejected(self::ERROR_INVALID);
        }

        $parts = explode('|', $decoded);
        if (count($parts) === 8) {
            return $rejected(self::ERROR_LEGACY);
        }
        if (count($parts) !== 10 || $parts[0] !== 'v2') {
            return $rejected(self::ERROR_INVALID);
        }

        [$version, $kind, $resourceId, $actorType, $actorId, $jti, $issuedAt, $hardExpiresAt, $fingerprint, $signature] = $parts;
        $payload = implode('|', [$version, $kind, $resourceId, $actorType, $actorId, $jti, $issuedAt, $hardExpiresAt, $fingerprint]);
        $expected = hash_hmac('sha256', $payload, $this->appSecret);
        if (!hash_equals($expected, $signature)) {
            return $rejected(self::ERROR_INVALID);
        }
        if (!preg_match('/^[a-f0-9]{32}$/', $jti) || !ctype_digit($issuedAt) || !ctype_digit($hardExpiresAt)) {
            return $rejected(self::ERROR_INVALID);
        }
        if ($expectedKind !== null && $kind !== $expectedKind) {
            return $rejected(self::ERROR_INVALID);
        }
        if ($expectedResourceId !== null && $resourceId !== $expectedResourceId) {
            return $rejected(self::ERROR_INVALID);
        }

        $grant = [
            'kind' => $kind,
            'resourceId' => $resourceId,
            'actorType' => $actorType,
            'actorId' => $actorId,
            'jti' => $jti,
            'issuedAt' => (int) $issuedAt,
            'hardExpiresAt' => (int) $hardExpiresAt,
            'fingerprint' => $fingerprint,
        ];
        if ($this->now() >= $grant['hardExpiresAt']) {
            return [
                'ok' => false,
                'errorCode' => self::ERROR_HARD_EXPIRED,
                'httpStatus' => Response::HTTP_FORBIDDEN,
                'grant' => $grant,
            ];
        }

        return [
            'ok' => true,
            'errorCode' => null,
            'httpStatus' => Response::HTTP_OK,
            'grant' => $grant,
        ];
    }

    /**
     * @brief Idle window in seconds.
     * @return int
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getSlideSeconds(): int
    {
        return max(1, $this->slideSeconds);
    }

    /**
     * @brief Absolute grant lifetime in seconds.
     * @return int
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getHardCapSeconds(): int
    {
        return max(1, $this->hardCapSeconds);
    }

    /**
     * @brief Idle window in seconds. Kept for callers that still read the grant lifetime.
     * @return int
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function getTtlSeconds(): int
    {
        return $this->getSlideSeconds();
    }

    /**
     * @brief Encode binary as base64url without padding.
     * @param string $raw Payload.
     * @return string
     * @date 2026-11-02
     * @author Stephane H.
     */
    private function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * @brief Decode base64url payload.
     * @param string $encoded Encoded string.
     * @return string|null
     * @date 2026-11-02
     * @author Stephane H.
     */
    private function base64UrlDecode(string $encoded): ?string
    {
        $padded = strtr($encoded, '-_', '+/');
        $padLen = (4 - (strlen($padded) % 4)) % 4;
        $padded .= str_repeat('=', $padLen);
        $decoded = base64_decode($padded, true);

        return is_string($decoded) ? $decoded : null;
    }
}
