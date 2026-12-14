<?php

declare(strict_types=1);

namespace App\Service\File;

use InvalidArgumentException;

/**
 * @brief Turn the configured file-encryption secret into a 32-byte AES-256 key.
 *
 * OpenSSL would otherwise keep the first 32 bytes of a longer string and still encrypt.
 * That truncation is rejected. Callers must pass 32 raw bytes or 64 hexadecimal characters.
 */
final class FileEncryptionKey
{
    /**
     * @brief Parse a configured key into exactly 32 bytes.
     * @param string $configured Raw 32-byte key, or 64 hexadecimal characters.
     * @return string 32-byte key.
     * @throws InvalidArgumentException When the value is empty, truncated, or not 32 bytes.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public static function parse(string $configured): string
    {
        $configured = trim($configured);
        if (preg_match('/^[0-9a-fA-F]{64}$/', $configured) === 1) {
            $decoded = hex2bin($configured);
            if ($decoded === false || strlen($decoded) !== 32) {
                throw new InvalidArgumentException('APP_FILE_ENCRYPTION_KEY must decode to 32 bytes.');
            }

            return $decoded;
        }

        if (strlen($configured) === 32) {
            return $configured;
        }

        throw new InvalidArgumentException(
            'APP_FILE_ENCRYPTION_KEY must be 32 raw bytes or 64 hexadecimal characters. A longer string is rejected so OpenSSL cannot silently keep the first 32 bytes.'
        );
    }
}
