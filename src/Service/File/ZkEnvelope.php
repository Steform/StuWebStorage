<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * @brief Checks vault parameters and envelope lengths. It never opens them.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class ZkEnvelope
{
    public const MIN_MEMORY_KIB = 19456;

    public const MIN_ITERATIONS = 2;

    public const PARALLELISM = 1;

    public const SALT_BYTES = 16;

    public const WRAP_BYTES = 61;

    public const PUBLIC_KEY_BYTES = 32;

    public const GRANT_ENVELOPE_BYTES = 92;

    /**
     * @brief Decode a base64url string without padding.
     * @param string $encoded Unpadded base64url.
     * @return string Raw bytes.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public static function decode(string $encoded): string
    {
        if ($encoded === '' || preg_match('/^[A-Za-z0-9_-]+$/', $encoded) !== 1) {
            throw new \InvalidArgumentException(Zk01Framing::EXCEPTION_INVALID);
        }
        $pad = strlen($encoded) % 4;
        $b64 = strtr($encoded, '-_', '+/');
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode($b64, true);
        if (!is_string($raw)) {
            throw new \InvalidArgumentException(Zk01Framing::EXCEPTION_INVALID);
        }

        return $raw;
    }

    /**
     * @brief Accept an Argon2id parameter set at or above the floor.
     * @param int $memoryKiB Memory cost in kibibytes.
     * @param int $iterations Time cost.
     * @param int $parallelism Lane count.
     * @param string $salt Raw salt.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public static function assertKdf(int $memoryKiB, int $iterations, int $parallelism, string $salt): void
    {
        if ($memoryKiB < self::MIN_MEMORY_KIB || $iterations < self::MIN_ITERATIONS || $parallelism !== self::PARALLELISM) {
            throw new \InvalidArgumentException(Zk01Framing::EXCEPTION_INVALID);
        }
        if (strlen($salt) !== self::SALT_BYTES) {
            throw new \InvalidArgumentException(Zk01Framing::EXCEPTION_INVALID);
        }
    }

    /**
     * @brief Accept a version-1 AES-GCM envelope of a 32-byte key.
     * @param string $raw Version byte, 12-byte IV, 32-byte ciphertext, 16-byte tag.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public static function assertWrap(string $raw): void
    {
        if (strlen($raw) !== self::WRAP_BYTES || $raw[0] !== "\x01") {
            throw new \InvalidArgumentException(Zk01Framing::EXCEPTION_INVALID);
        }
    }

    /**
     * @brief Accept a 32-byte X25519 public key.
     * @param string $raw Public key.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public static function assertPublicKey(string $raw): void
    {
        if (strlen($raw) !== self::PUBLIC_KEY_BYTES) {
            throw new \InvalidArgumentException(Zk01Framing::EXCEPTION_INVALID);
        }
    }

    /**
     * @brief Accept one recipient envelope (ephemeral public, IV, tag, ciphertext).
     * @param string $raw 92-byte envelope.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public static function assertGrantEnvelope(string $raw): void
    {
        if (strlen($raw) !== self::GRANT_ENVELOPE_BYTES) {
            throw new \InvalidArgumentException(Zk01Framing::EXCEPTION_INVALID);
        }
    }
}
