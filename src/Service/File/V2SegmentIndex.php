<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * @brief Parsed v2 segment index sidecar for O(1) cipher seeks.
 * @author Stephane H.
 * @date 2026-07-07
 */
final class V2SegmentIndex
{
    /**
     * @brief Construct segment index aggregate.
     * @param int $version Index format version.
     * @param int $plainChunkBytes Plaintext bytes per segment.
     * @param int $plainTotal Total plaintext size.
     * @param array<int, int> $cipherOffsets Cipher file offset per segment index.
     * @return void
     * @date 2026-07-07
     * @author Stephane H.
     */
    public function __construct(
        public readonly int $version,
        public readonly int $plainChunkBytes,
        public readonly int $plainTotal,
        public readonly array $cipherOffsets,
    ) {
    }

    /**
     * @brief Number of ciphertext segments required to cover a plaintext size.
     * @param int $plainTotal Total plaintext size in bytes.
     * @param int $plainChunkBytes Plaintext bytes per segment.
     * @return int Zero when the plaintext is empty.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public static function expectedOffsetCount(int $plainTotal, int $plainChunkBytes): int
    {
        if ($plainChunkBytes < 1) {
            throw new \RuntimeException('file.encryption.index_invalid');
        }
        if ($plainTotal < 0) {
            throw new \RuntimeException('file.encryption.index_invalid');
        }
        if ($plainTotal === 0) {
            return 0;
        }

        return intdiv($plainTotal + $plainChunkBytes - 1, $plainChunkBytes);
    }

    /**
     * @brief Resolve cipher file offset for a plaintext start byte.
     * @param int $plainStart Inclusive plaintext offset.
     * @return int Cipher file offset.
     * @date 2026-07-07
     * @author Stephane H.
     */
    public function resolveCipherOffset(int $plainStart): int
    {
        if (PHP_INT_SIZE !== 8) {
            throw new \RuntimeException('download.php_int_32');
        }
        if ($this->plainChunkBytes !== FileEncryptionService::PLAIN_CHUNK_BYTES) {
            throw new \RuntimeException('file.encryption.index_invalid');
        }
        if ($plainStart < 0 || $plainStart >= $this->plainTotal) {
            throw new \RuntimeException('file.encryption.index_invalid');
        }

        $segmentIndex = intdiv($plainStart, $this->plainChunkBytes);
        if (!isset($this->cipherOffsets[$segmentIndex]) || !is_int($this->cipherOffsets[$segmentIndex])) {
            throw new \RuntimeException('file.encryption.index_invalid');
        }

        return $this->cipherOffsets[$segmentIndex];
    }
}
