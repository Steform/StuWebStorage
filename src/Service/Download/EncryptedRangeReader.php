<?php

declare(strict_types=1);

namespace App\Service\Download;

use App\Service\File\FileEncryptionService;
use App\Service\File\V2SegmentIndex;
use App\Service\File\V2SegmentIndexService;

/**
 * @brief Read plaintext byte ranges from encrypted v2 storage with segment-index seeks.
 * @date 2026-11-02
 * @author Stephane H.
 */
final class EncryptedRangeReader
{
    /**
     * @brief Construct range reader.
     * @param FileEncryptionService $fileEncryptionService Encryption helpers.
     * @param V2SegmentIndexService $segmentIndexService Segment index sidecars.
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function __construct(
        private readonly FileEncryptionService $fileEncryptionService,
        private readonly V2SegmentIndexService $segmentIndexService,
    ) {
    }

    /**
     * @brief Whether storage is v2 and Range-capable.
     * @param string $storagePath Encrypted path.
     * @return bool
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function supportsRanges(string $storagePath): bool
    {
        return $this->fileEncryptionService->isV2StorageFormat($storagePath);
    }

    /**
     * @brief Require a valid segment index before any CVF2 byte is read.
     * @param string $storagePath Encrypted path.
     * @param int $plainTotal Declared plaintext size.
     * @return void
     * @throws \RuntimeException When PHP is 32-bit or the sidecar is missing, corrupt, or disagrees with the file.
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function ensureIndex(string $storagePath, int $plainTotal): void
    {
        if (!$this->fileEncryptionService->isV2StorageFormat($storagePath)) {
            return;
        }
        if (PHP_INT_SIZE !== 8) {
            throw new \RuntimeException('download.php_int_32');
        }

        try {
            $index = $this->segmentIndexService->loadIndex($storagePath);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'file.encryption.index_corrupt') {
                throw new \RuntimeException('download.index_corrupt', 0, $e);
            }
            throw $e;
        }
        if (!$index instanceof V2SegmentIndex) {
            throw new \RuntimeException('download.index_missing');
        }

        $headerTotal = $this->fileEncryptionService->readV2PlainTotalFromStorage($storagePath);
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
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function readRange(string $storagePath, int $plainStart, int $plainLength, callable $sink): int
    {
        if ($plainStart < 0 || $plainLength < 1) {
            throw new \RuntimeException('file.encryption.range_invalid');
        }

        if (!$this->fileEncryptionService->isV2StorageFormat($storagePath)) {
            throw new \RuntimeException('file.encryption.range_v2_only');
        }
        if (PHP_INT_SIZE !== 8) {
            throw new \RuntimeException('download.php_int_32');
        }

        $handle = CallbackWriteStream::open($sink);
        try {
            try {
                $index = $this->segmentIndexService->loadIndex($storagePath);
            } catch (\RuntimeException $e) {
                if ($e->getMessage() === 'file.encryption.index_corrupt') {
                    throw new \RuntimeException('download.index_corrupt', 0, $e);
                }
                throw $e;
            }
            if (!$index instanceof V2SegmentIndex) {
                throw new \RuntimeException('download.index_missing');
            }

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
     * @brief Stream entire plaintext into sink (legacy v1 or full v2).
     * @param string $storagePath Encrypted path.
     * @param callable(string): void $sink Chunk consumer.
     * @return int Bytes written.
     * @date 2026-11-02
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
