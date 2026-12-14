<?php

declare(strict_types=1);

namespace App\Service\Download;

use App\Service\File\FileEncryptionService;

/**
 * @brief Read plaintext byte ranges from encrypted CVF3 storage with segment-index seeks.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class EncryptedRangeReader
{
    /**
     * @brief Construct range reader.
     * @param FileEncryptionService $fileEncryptionService Encryption helpers.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(
        private readonly FileEncryptionService $fileEncryptionService,
    ) {
    }

    /**
     * @brief Whether storage is CVF3 and Range-capable.
     * @param string $storagePath Encrypted path.
     * @return bool
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function supportsRanges(string $storagePath): bool
    {
        return $this->fileEncryptionService->isV3StorageFormat($storagePath);
    }

    /**
     * @brief Require a valid segment index before any CVF3 byte is read.
     * @param string $storagePath Encrypted path.
     * @param int $plainTotal Declared plaintext size.
     * @return void
     * @throws \RuntimeException When PHP is 32-bit or the sidecar is missing, corrupt, or disagrees with the file.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function ensureIndex(string $storagePath, int $plainTotal): void
    {
        if (!$this->fileEncryptionService->isV3StorageFormat($storagePath)) {
            throw new \RuntimeException('file.encryption.legacy_format_removed');
        }
        if (PHP_INT_SIZE !== 8) {
            throw new \RuntimeException('download.php_int_32');
        }
        $index = $this->fileEncryptionService->ensureV3SegmentIndex($storagePath);
        $headerTotal = $this->fileEncryptionService->readV3PlainTotalFromStorage($storagePath);
        if ($index->plainTotal !== $plainTotal || $index->plainTotal !== $headerTotal) {
            throw new \RuntimeException('download.index_corrupt');
        }
    }

    /**
     * @brief Emit a plaintext range as chunks into a sink callback (bounded memory).
     * @param string $storagePath Encrypted path.
     * @param int $plainStart Inclusive plaintext offset.
     * @param int $plainLength Number of bytes.
     * @param callable(string): void $sink Chunk consumer.
     * @return int Bytes written.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function readRange(string $storagePath, int $plainStart, int $plainLength, callable $sink): int
    {
        if ($plainStart < 0 || $plainLength < 0) {
            throw new \RuntimeException('file.encryption.range_invalid');
        }
        if ($plainLength === 0) {
            if ($this->fileEncryptionService->isV3StorageFormat($storagePath)) {
                return 0;
            }
            throw new \RuntimeException('file.encryption.range_invalid');
        }

        if (!$this->fileEncryptionService->isV3StorageFormat($storagePath)) {
            throw new \RuntimeException('file.encryption.legacy_format_removed');
        }
        if (PHP_INT_SIZE !== 8) {
            throw new \RuntimeException('download.php_int_32');
        }

        $handle = CallbackWriteStream::open($sink);
        try {
            $index = $this->fileEncryptionService->ensureV3SegmentIndex($storagePath);

            return $this->fileEncryptionService->streamDecryptStorageRangeFromIndex(
                $storagePath,
                $index,
                $plainStart,
                $plainLength,
                $handle,
            );
        } finally {
            fclose($handle);
        }
    }

    /**
     * @brief Stream entire plaintext into sink (CVF3 only).
     * @param string $storagePath Encrypted path.
     * @param callable(string): void $sink Chunk consumer.
     * @return int Bytes written.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function readAll(string $storagePath, callable $sink): int
    {
        $handle = CallbackWriteStream::open($sink);
        try {
            return $this->fileEncryptionService->streamDecryptStorageToHandle($storagePath, $handle);
        } finally {
            fclose($handle);
        }
    }
}