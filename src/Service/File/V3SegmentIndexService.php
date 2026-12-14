<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * @brief Load, persist, and rebuild CVF3 segment index sidecars (.cvf3idx).
 * @author Stephane H.
 * @date 2026-12-09
 */
final class V3SegmentIndexService
{
    public const INDEX_VERSION = 1;

    public const INDEX_EXTENSION = '.cvf3idx';

    /**
     * @brief Construct the CVF3 index store.
     * @param FileEncryptionService $fileEncryptionService Scanner for a missing sidecar.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function __construct(
        private readonly FileEncryptionService $fileEncryptionService,
    ) {
    }

    /**
     * @brief Resolve the sidecar path for a storage file.
     * @param string $storagePath Encrypted storage path.
     * @return string Absolute sidecar path.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function indexPath(string $storagePath): string
    {
        return $storagePath.self::INDEX_EXTENSION;
    }

    /**
     * @brief Load a CVF3 index. A missing file is null; a present but invalid file is rejected.
     * @param string $storagePath Encrypted storage path.
     * @return V3SegmentIndex|null Null only when the sidecar file does not exist.
     * @throws \RuntimeException When the sidecar exists but fails validation.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function loadIndex(string $storagePath): ?V3SegmentIndex
    {
        $this->assert64BitPhp();
        $path = $this->indexPath($storagePath);
        if (!is_file($path)) {
            return null;
        }
        if (!is_readable($path)) {
            throw new \RuntimeException('file.encryption.index_corrupt');
        }

        $raw = file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            throw new \RuntimeException('file.encryption.index_corrupt');
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw new \RuntimeException('file.encryption.index_corrupt');
        }
        if (!is_array($decoded)) {
            throw new \RuntimeException('file.encryption.index_corrupt');
        }

        /** @var array<string, mixed> $decoded */
        $version = $this->parseUnsignedInt($decoded['version'] ?? null);
        $plainChunkBytes = $this->parseUnsignedInt($decoded['plain_chunk_bytes'] ?? null);
        $plainTotal = $this->parseUnsignedInt($decoded['plain_total'] ?? null);
        $cipherOffsets = $decoded['cipher_offsets'] ?? null;
        if ($version !== self::INDEX_VERSION || $plainChunkBytes !== FileEncryptionService::PLAIN_CHUNK_BYTES || !is_array($cipherOffsets) || !array_is_list($cipherOffsets)) {
            throw new \RuntimeException('file.encryption.index_corrupt');
        }

        return new V3SegmentIndex($version, $plainChunkBytes, $plainTotal, $this->normalizeOffsets($plainTotal, $cipherOffsets));
    }

    /**
     * @brief Persist a CVF3 index atomically, then reload it to confirm the bytes on disk.
     * @param string $storagePath Encrypted storage path.
     * @param int $plainTotal Total plaintext bytes.
     * @param array<int, int> $cipherOffsets Cipher offset of each segment.
     * @return void
     * @throws \RuntimeException When the write or the reload check fails.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function saveIndex(string $storagePath, int $plainTotal, array $cipherOffsets): void
    {
        $this->assert64BitPhp();
        $offsets = $this->normalizeOffsets($plainTotal, array_values($cipherOffsets));
        $payload = [
            'version' => self::INDEX_VERSION,
            'plain_chunk_bytes' => FileEncryptionService::PLAIN_CHUNK_BYTES,
            'plain_total' => $plainTotal,
            'cipher_offsets' => $offsets,
        ];
        $target = $this->indexPath($storagePath);
        $temporary = $target.'.tmp';
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('file.encryption.index_write_failed');
        }
        if (!is_string($json) || file_put_contents($temporary, $json) === false) {
            @unlink($temporary);
            throw new \RuntimeException('file.encryption.index_write_failed');
        }
        if (!rename($temporary, $target)) {
            @unlink($temporary);
            throw new \RuntimeException('file.encryption.index_write_failed');
        }

        try {
            $loaded = $this->loadIndex($storagePath);
            if (!$loaded instanceof V3SegmentIndex || $loaded->plainTotal !== $plainTotal || $loaded->cipherOffsets !== $offsets) {
                throw new \RuntimeException('file.encryption.index_write_failed');
            }
        } catch (\RuntimeException $exception) {
            @unlink($target);
            @unlink($temporary);
            if ($exception->getMessage() === 'file.encryption.index_write_failed') {
                throw $exception;
            }
            throw new \RuntimeException('file.encryption.index_write_failed', 0, $exception);
        }
    }

    /**
     * @brief Reject this process when PHP integers cannot hold a large ciphertext offset.
     * @return void
     * @throws \RuntimeException When PHP_INT_SIZE is not 8.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function assert64BitPhp(): void
    {
        if (PHP_INT_SIZE !== 8) {
            throw new \RuntimeException('download.php_int_32');
        }
    }

    /**
     * @brief Parse a non-negative integer without truncating a value that does not fit.
     * @param mixed $value JSON scalar.
     * @return int Parsed integer.
     * @throws \RuntimeException When the value is not an exact non-negative integer.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function parseUnsignedInt(mixed $value): int
    {
        $this->assert64BitPhp();
        if (is_int($value)) {
            if ($value < 0) {
                throw new \RuntimeException('file.encryption.index_corrupt');
            }

            return $value;
        }
        if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/', $value) === 1) {
            $max = (string) PHP_INT_MAX;
            if (strlen($value) > strlen($max) || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
                throw new \RuntimeException('file.encryption.index_corrupt');
            }
            $parsed = (int) $value;
            if ((string) $parsed !== $value) {
                throw new \RuntimeException('file.encryption.index_corrupt');
            }

            return $parsed;
        }

        throw new \RuntimeException('file.encryption.index_corrupt');
    }

    /**
     * @brief Validate CVF3 segment offsets against the plaintext size.
     * @param int $plainTotal Declared plaintext size.
     * @param array<int, mixed> $cipherOffsets Raw offset list.
     * @return list<int> Normalized offsets.
     * @throws \RuntimeException When the list length or the sequence is invalid.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function normalizeOffsets(int $plainTotal, array $cipherOffsets): array
    {
        $expected = V3SegmentIndex::expectedOffsetCount($plainTotal, FileEncryptionService::PLAIN_CHUNK_BYTES);
        if (count($cipherOffsets) !== $expected) {
            throw new \RuntimeException('file.encryption.index_corrupt');
        }

        $offsets = [];
        $previous = null;
        foreach ($cipherOffsets as $offset) {
            $value = $this->parseUnsignedInt($offset);
            if ($value < FileEncryptionService::V3_CIPHER_BODY_START_OFFSET) {
                throw new \RuntimeException('file.encryption.index_corrupt');
            }
            if ($previous !== null && $value <= $previous) {
                throw new \RuntimeException('file.encryption.index_corrupt');
            }
            $offsets[] = $value;
            $previous = $value;
        }

        return $offsets;
    }
}
