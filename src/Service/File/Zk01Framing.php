<?php

declare(strict_types=1);

namespace App\Service\File;

use RuntimeException;

/**
 * @brief Check a ZK01 ciphertext file without knowing its key.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class Zk01Framing
{
    public const MAGIC = 'ZK01';

    public const HEADER_BYTES = 32;

    public const VERSION = 1;

    public const PLAIN_CHUNK_BYTES = 4194304;

    public const SEGMENT_OVERHEAD = 28;

    public const EXCEPTION_INVALID = 'zk.framing_invalid';

    public const EXCEPTION_BLIND = 'zk.server_blind';

    /**
     * @brief Read the plaintext length from a 32-byte ZK01 header.
     * @param string $header Header bytes.
     * @return int Plaintext length.
     * @throws RuntimeException When the header is not ZK01 version 1.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function plainTotalFromHeader(string $header): int
    {
        if (strlen($header) < self::HEADER_BYTES || substr($header, 0, 4) !== self::MAGIC) {
            throw new RuntimeException(self::EXCEPTION_INVALID);
        }
        if (ord($header[4]) !== self::VERSION || ord($header[5]) !== 0) {
            throw new RuntimeException(self::EXCEPTION_INVALID);
        }
        if (substr($header, 6, 2) !== "\0\0" || substr($header, 16, 16) !== str_repeat("\0", 16)) {
            throw new RuntimeException(self::EXCEPTION_INVALID);
        }
        $unpacked = unpack('Jvalue', substr($header, 8, 8));
        if (!is_array($unpacked) || !isset($unpacked['value'])) {
            throw new RuntimeException(self::EXCEPTION_INVALID);
        }
        $plainTotal = (int) $unpacked['value'];
        if ($plainTotal < 0) {
            throw new RuntimeException(self::EXCEPTION_INVALID);
        }

        return $plainTotal;
    }

    /**
     * @brief Byte length of a well-formed ZK01 file for a plaintext size.
     * @param int $plainTotal Plaintext length.
     * @return int File length including the header.
     * @throws RuntimeException When the plaintext length is negative.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function expectedLength(int $plainTotal): int
    {
        if ($plainTotal < 0) {
            throw new RuntimeException(self::EXCEPTION_INVALID);
        }
        $full = intdiv($plainTotal, self::PLAIN_CHUNK_BYTES);
        $remainder = $plainTotal % self::PLAIN_CHUNK_BYTES;
        $length = self::HEADER_BYTES + ($full * (self::PLAIN_CHUNK_BYTES + self::SEGMENT_OVERHEAD));
        if ($remainder !== 0) {
            $length += $remainder + self::SEGMENT_OVERHEAD;
        }

        return $length;
    }

    /**
     * @brief Accept a file whose header and length match, and return its plaintext size.
     * @param string $path Absolute path.
     * @return int Plaintext length declared in the header.
     * @throws RuntimeException When the file is missing or the frame does not match.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function assertFile(string $path): int
    {
        if ($path === '' || !is_readable($path)) {
            throw new RuntimeException(self::EXCEPTION_INVALID);
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException(self::EXCEPTION_INVALID);
        }
        $header = fread($handle, self::HEADER_BYTES);
        fclose($handle);
        if (!is_string($header)) {
            throw new RuntimeException(self::EXCEPTION_INVALID);
        }
        $plainTotal = $this->plainTotalFromHeader($header);
        $actual = filesize($path);
        if ($actual === false || $actual !== $this->expectedLength($plainTotal)) {
            throw new RuntimeException(self::EXCEPTION_INVALID);
        }

        return $plainTotal;
    }
}
