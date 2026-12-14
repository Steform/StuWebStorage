<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * @brief Parsed CVF3 segment index sidecar for seeks to a ciphertext segment.
 * @author Stephane H.
 * @date 2026-12-09
 */
final class V3SegmentIndex
{
    /**
     * @brief Construct a CVF3 segment index.
     * @param int $version Index format version.
     * @param int $plainChunkBytes Plaintext bytes per full segment.
     * @param int $plainTotal Total plaintext size in bytes.
     * @param array<int, int> $cipherOffsets Absolute ciphertext offset of each segment.
     * @return void
     * @date 2026-12-09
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
     * @param int $plainChunkBytes Plaintext bytes per full segment.
     * @return int Zero when the plaintext is empty.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public static function expectedOffsetCount(int $plainTotal, int $plainChunkBytes): int
    {
        if ($plainChunkBytes < 1 || $plainTotal < 0) {
            throw new \RuntimeException('file.encryption.index_invalid');
        }
        if ($plainTotal === 0) {
            return 0;
        }

        return intdiv($plainTotal + $plainChunkBytes - 1, $plainChunkBytes);
    }

    /**
     * @brief Resolve the ciphertext offset of the segment that contains a plaintext byte.
     * @param int $plainStart Inclusive plaintext offset.
     * @return int Absolute offset of that segment in the ciphertext file.
     * @date 2026-12-09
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
