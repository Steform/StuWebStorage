<?php

namespace App\Service\File;

use App\Service\Infrastructure\RuntimePermissionFailure;
use RuntimeException;

/**
 * Service FileEncryptionService.
 */
class FileEncryptionService
{
    private ?V3SegmentIndexService $v3SegmentIndexService = null;

    /** @brief CVF3 segments whose tag was accepted while serving a plaintext range. */
    private int $v3SegmentsDecrypted = 0;

    /** @brief Plaintext chunk size for streaming encrypt (4 MiB). */
    public const PLAIN_CHUNK_BYTES = 4194304;

    /** @brief Magic bytes for on-disk format v3 (segmented AES-256-GCM). */
    private const STORAGE_MAGIC_V3 = 'CVF3';

    /** @brief Cipher used by every CVF3 segment. */
    private const CIPHER_V3 = 'aes-256-gcm';

    /** @brief On-disk CVF3 header version byte. */
    private const V3_VERSION = 1;

    /** @brief Random per-file nonce stored in the CVF3 header. */
    private const V3_NONCE_BYTES = 8;

    /** @brief GCM IV size: 8-byte file nonce followed by a 4-byte segment index. */
    private const V3_IV_BYTES = 12;

    /** @brief GCM authentication tag size. */
    private const V3_TAG_BYTES = 16;

    /** @brief Byte offset in v3 storage where the first ciphertext segment begins. */
    public const V3_CIPHER_BODY_START_OFFSET = 32;

    /** @brief Maximum plaintext buffered by decryptFromStorage. */
    private const DECRYPT_STRING_MAX_BYTES = 52428800;

    private readonly string $encryptionKey;

    /**
     * @brief Build the file encryption service with a 32-byte AES-256 key.
     * @param string $encryptionKey Raw 32-byte key, or 64 hexadecimal characters.
     * @return void
     * @throws \InvalidArgumentException When the key is not 32 bytes.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function __construct(string $encryptionKey)
    {
        $this->encryptionKey = FileEncryptionKey::parse($encryptionKey);
    }

    /**
     * @brief Raise a permission exception when the cipher path cannot be created for write.
     * @param string $outputEncryptedPath Target cipher path.
     * @return never
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function throwStorageOpenFailed(string $outputEncryptedPath): never
    {
        $dir = dirname($outputEncryptedPath);
        if (!is_writable($dir) || (is_file($outputEncryptedPath) && !is_writable($outputEncryptedPath))) {
            throw new RuntimeException(RuntimePermissionFailure::EXCEPTION);
        }

        throw new RuntimeException('file.encryption.storage_failed');
    }

    /**
     * @brief Stream-hash a plaintext file for CRC-32 and SHA-256.
     * @param string $plainSourcePath Plain path.
     * @param int $plainTotal Expected size.
     * @return array{plain_total: int, content_crc32: int, content_sha256: string}
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function computePlainFileFingerprints(string $plainSourcePath, int $plainTotal): array
    {
        $in = fopen($plainSourcePath, 'rb');
        if ($in === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        $crcContext = hash_init('crc32b');
        $shaContext = hash_init('sha256');
        try {
            while (!feof($in)) {
                $chunk = fread($in, self::PLAIN_CHUNK_BYTES);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                hash_update($crcContext, $chunk);
                hash_update($shaContext, $chunk);
            }
        } finally {
            fclose($in);
        }
        $crcHex = hash_final($crcContext);

        return [
            'plain_total' => $plainTotal,
            'content_crc32' => ((int) hexdec($crcHex)) & 0xFFFFFFFF,
            'content_sha256' => hash_final($shaContext),
        ];
    }

    /**
     * @brief Compute plaintext CRC-32 and SHA-256 by streaming decrypt without buffering the whole file.
     * @param string $storagePath Encrypted storage path.
     * @return array{content_crc32: int, content_sha256: string, plain_total: int}
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function computeFingerprintsFromStorage(string $storagePath): array
    {
        $crcContext = hash_init('crc32b');
        $shaContext = hash_init('sha256');
        $written = $this->streamDecryptStorageIntoHashContexts($storagePath, $crcContext, $shaContext);
        $crcHex = hash_final($crcContext);

        return [
            'content_crc32' => ((int) hexdec($crcHex)) & 0xFFFFFFFF,
            'content_sha256' => hash_final($shaContext),
            'plain_total' => $written,
        ];
    }

    /**
     * @brief Stream-decrypt storage into fingerprint hash contexts without buffering plaintext.
     * @param string $storagePath Encrypted storage path.
     * @param \HashContext $crcContext Initialized crc32b context.
     * @param \HashContext $shaContext Initialized sha256 context.
     * @return int Plaintext bytes hashed.
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function streamDecryptStorageIntoHashContexts(string $storagePath, \HashContext $crcContext, \HashContext $shaContext): int
    {
        $this->throwIfZk01Path($storagePath);
        $fh = fopen($storagePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        $written = 0;
        try {
            $magic = fread($fh, 4);
            if ($magic === self::STORAGE_MAGIC_V3) {
                if (rewind($fh) === false) {
                    throw new RuntimeException('file.encryption.storage_unreadable');
                }

                return $this->hashV3StorageFromStart($fh, $crcContext, $shaContext);
            }
            $this->throwIfLegacyStorageMagic(is_string($magic) ? $magic : false);
        } finally {
            fclose($fh);
        }
    }


    /**
     * @brief Refuse legacy CVF2 or v1 storage on read paths.
     * @param string|false $magic First four bytes read from storage, or false when unreadable.
     * @return never
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function throwIfLegacyStorageMagic(string|false $magic): never
    {
        if ($magic === 'CVF2') {
            throw new RuntimeException('file.encryption.legacy_cvf2_removed');
        }

        throw new RuntimeException('file.encryption.legacy_format_removed');
    }

    /**
     * @brief Stop before reading ciphertext that is not CVF3.
     * @param string $storagePath Absolute path.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function refuseLegacyStoragePath(string $storagePath): void
    {
        if ($this->isV3StorageFormat($storagePath)) {
            return;
        }
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        $handle = fopen($storagePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        $magic = fread($handle, 4);
        fclose($handle);
        $this->throwIfLegacyStorageMagic(is_string($magic) ? $magic : false);
    }

    /**
     * @brief Copy a plaintext byte range from CVF3 storage into a binary handle.
     * @param string $storagePath Encrypted file path.
     * @param int $plainStart Inclusive plaintext start offset.
     * @param int $plainLength Number of plaintext bytes to write.
     * @param resource $target Writable binary stream.
     * @return int Bytes written.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function streamDecryptStorageRangeToHandle(string $storagePath, int $plainStart, int $plainLength, $target): int
    {
        $this->throwIfZk01Path($storagePath);
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        if ($plainStart < 0 || $plainLength < 0) {
            throw new RuntimeException('file.encryption.range_invalid');
        }
        if ($plainLength === 0) {
            if ($this->isV3StorageFormat($storagePath)) {
                return 0;
            }
            throw new RuntimeException('file.encryption.range_invalid');
        }
        $this->refuseLegacyStoragePath($storagePath);
        $index = $this->ensureV3SegmentIndex($storagePath);

        return $this->streamDecryptStorageRangeFromIndex($storagePath, $index, $plainStart, $plainLength, $target);
    }

    /**
     * @brief Stream a plaintext range using a pre-built CVF3 segment index.
     * @param string $storagePath Encrypted storage path.
     * @param V3SegmentIndex $index Parsed segment index.
     * @param int $plainStart Inclusive plaintext offset.
     * @param int $plainLength Number of plaintext bytes.
     * @param resource $target Writable output handle.
     * @return int Bytes written.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function streamDecryptStorageRangeFromIndex(
        string $storagePath,
        V3SegmentIndex $index,
        int $plainStart,
        int $plainLength,
        $target,
    ): int {
        $this->throwIfZk01Path($storagePath);
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        if ($plainStart < 0 || $plainLength < 1) {
            throw new RuntimeException('file.encryption.range_invalid');
        }
        $this->refuseLegacyStoragePath($storagePath);

        return $this->decryptV3IndexedRange($storagePath, $index, $plainStart, $plainLength, $target);
    }

    /**
     * @brief Copy decrypted plaintext into a binary handle (bounded memory).
     * @param string $storagePath Encrypted file path.
     * @param resource $target Writable binary stream.
     * @return int Total plaintext bytes written.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function streamDecryptStorageToHandle(string $storagePath, $target): int
    {
        $this->throwIfZk01Path($storagePath);
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        $fh = fopen($storagePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        try {
            $magic = fread($fh, 4);
            if ($magic === self::STORAGE_MAGIC_V3) {
                if (rewind($fh) === false) {
                    throw new RuntimeException('file.encryption.storage_unreadable');
                }

                return $this->writeV3PlaintextFromStart($fh, $target);
            }
            $this->throwIfLegacyStorageMagic(is_string($magic) ? $magic : false);
        } finally {
            fclose($fh);
        }
    }

    /**
     * @brief Decrypt a small CVF3 payload into a string (use streaming helpers for large files).
     * @param string $storagePath Storage path.
     * @return string Full plaintext.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function decryptFromStorage(string $storagePath): string
    {
        $this->throwIfZk01Path($storagePath);
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        $size = filesize($storagePath);
        if ($size === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        $this->refuseLegacyStoragePath($storagePath);

        $hdr = fopen($storagePath, 'rb');
        if ($hdr === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        fread($hdr, 4);
        fread($hdr, 1);
        fread($hdr, 3);
        $plainBin = fread($hdr, 8);
        fclose($hdr);
        if ($plainBin === false || strlen($plainBin) !== 8) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $plainExpectedArr = unpack('J', $plainBin);
        $plainExpected = is_array($plainExpectedArr) ? (int) ($plainExpectedArr[1] ?? 0) : 0;
        if ($plainExpected > self::DECRYPT_STRING_MAX_BYTES) {
            throw new RuntimeException('file.encryption.v2_use_streaming');
        }

        $tmp = fopen('php://temp/maxmemory:'.(string) self::DECRYPT_STRING_MAX_BYTES, 'rb+');
        if ($tmp === false) {
            throw new RuntimeException('file.encryption.failed');
        }
        try {
            $this->streamDecryptStorageToHandle($storagePath, $tmp);
            rewind($tmp);

            return stream_get_contents($tmp) ?: '';
        } finally {
            fclose($tmp);
        }
    }

    private function throwIfZk01Path(string $storagePath): void
    {
        if ($storagePath === '' || !is_readable($storagePath)) {
            return;
        }
        $handle = @fopen($storagePath, 'rb');
        if ($handle === false) {
            return;
        }
        $magic = fread($handle, 4);
        fclose($handle);
        if ($magic === 'ZK01') {
            throw new RuntimeException('zk.server_blind');
        }
    }

    public function isV3StorageFormat(string $storagePath): bool
    {
        if ($storagePath === '' || !is_readable($storagePath)) {
            return false;
        }
        $handle = @fopen($storagePath, 'rb');
        if ($handle === false) {
            return false;
        }
        $magic = fread($handle, 4);
        fclose($handle);

        return $magic === self::STORAGE_MAGIC_V3;
    }

    /**
     * @brief Lazy segment index writer for CVF3 sidecars.
     * @return V3SegmentIndexService
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function v3SegmentIndexService(): V3SegmentIndexService
    {
        if (!$this->v3SegmentIndexService instanceof V3SegmentIndexService) {
            $this->v3SegmentIndexService = new V3SegmentIndexService($this);
        }

        return $this->v3SegmentIndexService;
    }

    /**
     * @brief Forget how many CVF3 segments were authenticated while serving ranges.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function resetV3SegmentDecryptCount(): void
    {
        $this->v3SegmentsDecrypted = 0;
    }

    /**
     * @brief How many CVF3 segments had a valid tag while serving a plaintext range since the last reset.
     * @return int Segment count. A scan that only rebuilds the index is not included.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function v3SegmentDecryptCount(): int
    {
        return $this->v3SegmentsDecrypted;
    }

    /**
     * @brief Read the plaintext length stored in a CVF3 header.
     * @param string $storagePath Encrypted file path.
     * @return int Plaintext length in bytes.
     * @throws RuntimeException When the file is not a readable CVF3 header.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function readV3PlainTotalFromStorage(string $storagePath): int
    {
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        $handle = fopen($storagePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        try {
            return $this->readV3Header($handle)['plainTotal'];
        } finally {
            fclose($handle);
        }
    }

    /**
     * @brief Load a valid CVF3 index, or rebuild it by verifying every segment tag.
     * @param string $storagePath Encrypted file path.
     * @return V3SegmentIndex Index whose first offset is the start of segment 0.
     * @throws RuntimeException When the file is not CVF3 or a segment tag is rejected.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function ensureV3SegmentIndex(string $storagePath): V3SegmentIndex
    {
        if (!$this->isV3StorageFormat($storagePath)) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $service = $this->v3SegmentIndexService();
        $headerTotal = $this->readV3PlainTotalFromStorage($storagePath);
        try {
            $loaded = $service->loadIndex($storagePath);
            if ($loaded instanceof V3SegmentIndex && $loaded->plainTotal === $headerTotal) {
                return $loaded;
            }
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'file.encryption.index_corrupt') {
                throw $exception;
            }
        }
        $built = $this->scanV3CipherOffsets($storagePath);
        $service->saveIndex($storagePath, $built['plain_total'], $built['cipher_offsets']);
        $loaded = $service->loadIndex($storagePath);
        if (!$loaded instanceof V3SegmentIndex) {
            throw new RuntimeException('file.encryption.index_write_failed');
        }

        return $loaded;
    }

    /**
     * @brief Walk a CVF3 body, verify each tag, and return the segment start offsets.
     * @param string $storagePath Encrypted file path.
     * @return array{plain_total: int, cipher_offsets: list<int>} Header total and one offset per segment.
     * @throws RuntimeException `file.encryption.invalid_payload` when a tag or the plaintext length does not match.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function scanV3CipherOffsets(string $storagePath): array
    {
        if (!$this->isV3StorageFormat($storagePath)) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $handle = fopen($storagePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        try {
            $header = $this->readV3Header($handle);
            $offsets = [];
            $segmentIndex = 0;
            $sum = 0;
            while (true) {
                $start = ftell($handle);
                if (!is_int($start)) {
                    throw new RuntimeException('file.encryption.invalid_payload');
                }
                $plain = $this->readVerifiedV3Segment($handle, $header['fileNonce'], $segmentIndex, $header['plainTotal'], false);
                if ($plain === null) {
                    break;
                }
                $offsets[] = $start;
                $sum += strlen($plain);
                ++$segmentIndex;
            }
            if ($sum !== $header['plainTotal']) {
                throw new RuntimeException('file.encryption.invalid_payload');
            }

            return [
                'plain_total' => $header['plainTotal'],
                'cipher_offsets' => $offsets,
            ];
        } finally {
            fclose($handle);
        }
    }

    /**
     * @brief Encrypt an in-memory plaintext into a CVF3 file (one pass, one tag per segment).
     * @param string $plaintext Plaintext bytes. An empty string writes the 32-byte header only.
     * @param string $outputEncryptedPath Destination path, replaced from the start.
     * @return void
     * @throws RuntimeException When encryption or the destination write fails.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function encryptPlainToV3Storage(string $plaintext, string $outputEncryptedPath): void
    {
        $source = fopen('php://temp', 'rb+');
        if ($source === false) {
            throw new RuntimeException('file.encryption.failed');
        }
        try {
            $this->writeAll($source, $plaintext);
            if (rewind($source) === false) {
                throw new RuntimeException('file.encryption.failed');
            }
            $offsets = $this->writeV3Storage($source, strlen($plaintext), $outputEncryptedPath);
            $this->v3SegmentIndexService()->saveIndex($outputEncryptedPath, strlen($plaintext), $offsets);
        } finally {
            fclose($source);
        }
    }

    /**
     * @brief Encrypt a plaintext file into a CVF3 file without holding the whole plaintext in one string.
     * @param string $plainSourcePath Readable plaintext path.
     * @param string $outputEncryptedPath Destination path, replaced from the start.
     * @return array{plain_total: int, content_crc32: int, content_sha256: string} Size and plaintext fingerprints.
     * @throws RuntimeException When the source cannot be read, or encryption fails.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function encryptPlainFileToV3Storage(string $plainSourcePath, string $outputEncryptedPath): array
    {
        if ($plainSourcePath === '' || !is_readable($plainSourcePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        $plainTotal = filesize($plainSourcePath);
        if ($plainTotal === false || $plainTotal < 0) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        $plainTotal = (int) $plainTotal;
        $source = fopen($plainSourcePath, 'rb');
        if ($source === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        try {
            $offsets = $this->writeV3Storage($source, $plainTotal, $outputEncryptedPath);
            $this->v3SegmentIndexService()->saveIndex($outputEncryptedPath, $plainTotal, $offsets);
        } finally {
            fclose($source);
        }

        return $this->computePlainFileFingerprints($plainSourcePath, $plainTotal);
    }

    /**
     * @brief Encrypt one budget of a plaintext file into CVF3, resuming without reusing an IV.
     * @param string $plainSourcePath Readable plaintext path.
     * @param string $outputEncryptedPath Destination ciphertext path.
     * @param array{plain_done?: int, cipher_offsets?: list<int>, header_written?: bool, file_nonce?: string}|null $state Prior tick state. Null starts a new file.
     * @param int $maxPlainBytesThisTick Plaintext budget for this call. Raised to one 4 MiB segment when smaller.
     * @param callable|null $shouldCancel Returns true when this tick must stop before writing another segment.
     * @return array{
     *     complete: bool,
     *     plain_total: int,
     *     state: array{plain_done: int, cipher_offsets: list<int>, header_written: bool, file_nonce: string},
     *     fingerprints?: array{plain_total: int, content_crc32: int, content_sha256: string}
     * }
     * @throws RuntimeException `file.encryption.cancelled` before a new segment is written, or `file.encryption.failed` when the resume state disagrees with the header.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function encryptPlainFileToV3StorageTick(
        string $plainSourcePath,
        string $outputEncryptedPath,
        ?array $state,
        int $maxPlainBytesThisTick,
        ?callable $shouldCancel = null,
    ): array {
        if ($plainSourcePath === '' || !is_readable($plainSourcePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        $plainTotal = filesize($plainSourcePath);
        if ($plainTotal === false || $plainTotal < 0) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        $plainTotal = (int) $plainTotal;
        $plainDone = is_array($state) ? (int) ($state['plain_done'] ?? 0) : 0;
        $cipherOffsets = $this->v3OffsetList(is_array($state) ? ($state['cipher_offsets'] ?? []) : []);
        $headerWritten = is_array($state) && (bool) ($state['header_written'] ?? false);
        if ($plainDone < 0 || $plainDone > $plainTotal) {
            throw new RuntimeException('file.encryption.failed');
        }
        if ($plainDone !== $plainTotal && $plainDone % self::PLAIN_CHUNK_BYTES !== 0) {
            throw new RuntimeException('file.encryption.failed');
        }

        $fileNonce = $headerWritten
            ? $this->v3ResumeNonce($outputEncryptedPath, $state, $plainTotal)
            : null;
        if ($plainDone < $plainTotal && \is_callable($shouldCancel) && $shouldCancel()) {
            throw new RuntimeException('file.encryption.cancelled');
        }
        if ($headerWritten && $plainDone === $plainTotal) {
            return $this->completeV3Tick($plainSourcePath, $outputEncryptedPath, $plainTotal, $cipherOffsets, $this->v3NonceHex($fileNonce));
        }

        $source = fopen($plainSourcePath, 'rb');
        if ($source === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        $output = fopen($outputEncryptedPath, $headerWritten ? 'r+b' : 'wb');
        if ($output === false) {
            fclose($source);
            $this->throwStorageOpenFailed($outputEncryptedPath);
        }
        try {
            if (!$headerWritten) {
                $fileNonce = random_bytes(self::V3_NONCE_BYTES);
                $this->writeAll($output, $this->buildV3Header($plainTotal, $fileNonce));
                $cipherOffsets = [self::V3_CIPHER_BODY_START_OFFSET];
                $headerWritten = true;
            }
            if (!\is_string($fileNonce)) {
                throw new RuntimeException('file.encryption.failed');
            }
            if ($plainDone > 0 && fseek($source, $plainDone) !== 0) {
                throw new RuntimeException('file.encryption.storage_unreadable');
            }

            $budget = max(self::PLAIN_CHUNK_BYTES, $maxPlainBytesThisTick);
            $processed = 0;
            while ($plainDone < $plainTotal && $processed < $budget) {
                $segmentLength = (int) min(self::PLAIN_CHUNK_BYTES, $plainTotal - $plainDone);
                if ($processed > 0 && ($processed + $segmentLength) > $budget) {
                    break;
                }
                $segmentIndex = intdiv($plainDone, self::PLAIN_CHUNK_BYTES);
                $start = $this->v3SegmentWriteOffset($outputEncryptedPath, $cipherOffsets, $segmentIndex);
                $plainChunk = $this->readPlainChunk($source, $segmentLength);
                $sealed = $this->sealV3Segment($plainChunk, $fileNonce, $segmentIndex, $plainTotal);
                $this->truncateV3At($output, $outputEncryptedPath, $start);
                $this->writeAll($output, $sealed);
                $end = ftell($output);
                if (!\is_int($end) || $end <= $start) {
                    throw new RuntimeException('file.encryption.storage_failed');
                }
                $cipherOffsets = array_values(array_slice($cipherOffsets, 0, $segmentIndex));
                $cipherOffsets[] = $start;
                $cipherOffsets[] = $end;
                $plainDone += $segmentLength;
                $processed += $segmentLength;
            }
            $nonceHex = bin2hex($fileNonce);
        } finally {
            fclose($source);
            fclose($output);
        }

        if ($plainDone >= $plainTotal) {
            return $this->completeV3Tick($plainSourcePath, $outputEncryptedPath, $plainTotal, $cipherOffsets, $nonceHex);
        }

        return [
            'complete' => false,
            'plain_total' => $plainTotal,
            'state' => [
                'plain_done' => $plainDone,
                'cipher_offsets' => array_values($cipherOffsets),
                'header_written' => $headerWritten,
                'file_nonce' => $nonceHex,
            ],
        ];
    }

    /**
     * @brief Decrypt a CVF3 file into a binary stream. A segment is written only after its tag matches.
     * @param string $storagePath CVF3 ciphertext path.
     * @param resource $target Writable binary stream.
     * @return int Plaintext bytes written.
     * @throws RuntimeException `file.encryption.invalid_payload` when the header, a length, or a tag is rejected.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function decryptV3StorageToHandle(string $storagePath, $target): int
    {
        $this->throwIfZk01Path($storagePath);
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        $handle = fopen($storagePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        try {
            return $this->writeV3PlaintextFromStart($handle, $target);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @brief Decrypt a CVF3 handle from the first byte into a plaintext stream.
     * @param resource $handle Cipher stream positioned at the first byte. The caller closes it.
     * @param resource $target Writable plaintext stream.
     * @return int Plaintext bytes written.
     * @throws RuntimeException `file.encryption.invalid_payload` when a tag or the total length is rejected.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function writeV3PlaintextFromStart($handle, $target): int
    {
        $header = $this->readV3Header($handle);
        $written = 0;
        $segmentIndex = 0;
        while (true) {
            $plainChunk = $this->readVerifiedV3Segment($handle, $header['fileNonce'], $segmentIndex, $header['plainTotal'], false);
            if ($plainChunk === null) {
                break;
            }
            $this->writePlainOrAbort($target, $plainChunk);
            $written += strlen($plainChunk);
            ++$segmentIndex;
        }
        if ($written !== $header['plainTotal']) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }

        return $written;
    }

    /**
     * @brief Hash a CVF3 file from the first byte. A rejected tag is not added to the hash.
     * @param resource $handle Cipher stream positioned at the first byte. The caller closes it.
     * @param \HashContext $crcContext Initialized crc32b context.
     * @param \HashContext $shaContext Initialized sha256 context.
     * @return int Plaintext bytes hashed.
     * @throws RuntimeException `file.encryption.invalid_payload` when a tag or the total length is rejected.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function hashV3StorageFromStart($handle, \HashContext $crcContext, \HashContext $shaContext): int
    {
        $header = $this->readV3Header($handle);
        $written = 0;
        $segmentIndex = 0;
        while (true) {
            $plainChunk = $this->readVerifiedV3Segment($handle, $header['fileNonce'], $segmentIndex, $header['plainTotal'], false);
            if ($plainChunk === null) {
                break;
            }
            hash_update($crcContext, $plainChunk);
            hash_update($shaContext, $plainChunk);
            $written += strlen($plainChunk);
            ++$segmentIndex;
        }
        if ($written !== $header['plainTotal']) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }

        return $written;
    }

    /**
     * @brief Copy one plaintext range from a CVF3 file. Each segment is authenticated before any of its bytes are written.
     * @param string $storagePath Encrypted file path.
     * @param V3SegmentIndex $index Segment offsets.
     * @param int $plainStart Inclusive plaintext offset.
     * @param int $plainLength Number of plaintext bytes.
     * @param resource $target Writable plaintext stream.
     * @return int Bytes written.
     * @throws RuntimeException `file.encryption.invalid_payload` when a tag is rejected.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function decryptV3IndexedRange(string $storagePath, V3SegmentIndex $index, int $plainStart, int $plainLength, $target): int
    {
        $plainTotal = $index->plainTotal;
        if ($plainStart >= $plainTotal) {
            throw new RuntimeException('file.encryption.range_invalid');
        }
        $plainLength = min($plainLength, $plainTotal - $plainStart);
        $plainEnd = $plainStart + $plainLength - 1;
        $handle = fopen($storagePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        try {
            $header = $this->readV3Header($handle);
            if ($header['plainTotal'] !== $plainTotal) {
                throw new RuntimeException('file.encryption.invalid_payload');
            }
            $cipherOffset = $index->resolveCipherOffset($plainStart);
            if (fseek($handle, $cipherOffset) !== 0) {
                throw new RuntimeException('file.encryption.storage_unreadable');
            }
            $first = intdiv($plainStart, self::PLAIN_CHUNK_BYTES);
            $last = intdiv($plainEnd, self::PLAIN_CHUNK_BYTES);
            $written = 0;
            for ($segmentIndex = $first; $segmentIndex <= $last; ++$segmentIndex) {
                $plainChunk = $this->readVerifiedV3Segment($handle, $header['fileNonce'], $segmentIndex, $header['plainTotal'], true);
                if ($plainChunk === null) {
                    throw new RuntimeException('file.encryption.invalid_payload');
                }
                $segmentStart = $segmentIndex * self::PLAIN_CHUNK_BYTES;
                $from = max(0, $plainStart - $segmentStart);
                $until = min(strlen($plainChunk), $plainEnd - $segmentStart + 1);
                $slice = substr($plainChunk, $from, $until - $from);
                if ($slice !== '') {
                    $this->writePlainOrAbort($target, $slice);
                    $written += strlen($slice);
                }
            }

            return $written;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @brief Read one CVF3 segment at the current position and accept it only when the tag matches.
     * @param resource $handle Cipher stream positioned at a segment, or at EOF.
     * @param string $fileNonce 8-byte file nonce from the header.
     * @param int $segmentIndex Zero-based segment index expected at this position.
     * @param int $plainTotal Plaintext length of the whole file.
     * @param bool $countOnSuccess When true, a valid tag increments the range decrypt counter before the plaintext is returned.
     * @return string|null Plaintext of the segment, or null at a clean EOF before the next segment.
     * @throws RuntimeException `file.encryption.invalid_payload` when the frame or the tag is rejected. Nothing is written by this method.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function readVerifiedV3Segment($handle, string $fileNonce, int $segmentIndex, int $plainTotal, bool $countOnSuccess): ?string
    {
        $ivLengthBytes = fread($handle, 2);
        if ($ivLengthBytes === false) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        if ($ivLengthBytes === '') {
            return null;
        }
        if (strlen($ivLengthBytes) !== 2) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $ivLength = unpack('nvalue', $ivLengthBytes);
        if (!is_array($ivLength) || (int) $ivLength['value'] !== self::V3_IV_BYTES) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $storedIv = $this->readExact($handle, self::V3_IV_BYTES);
        $expectedIv = $fileNonce.pack('N', $segmentIndex);
        if (!hash_equals($expectedIv, $storedIv)) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $cipherLengthBytes = $this->readExact($handle, 4);
        $cipherLength = unpack('Nvalue', $cipherLengthBytes);
        $expectedLength = $this->expectedV3SegmentPlainLength($plainTotal, $segmentIndex);
        if (!is_array($cipherLength) || (int) $cipherLength['value'] !== $expectedLength) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $cipherText = $this->readExact($handle, $expectedLength);
        $tagLengthBytes = $this->readExact($handle, 2);
        $tagLength = unpack('nvalue', $tagLengthBytes);
        if (!is_array($tagLength) || (int) $tagLength['value'] !== self::V3_TAG_BYTES) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $tag = $this->readExact($handle, self::V3_TAG_BYTES);
        $plainChunk = openssl_decrypt(
            $cipherText,
            self::CIPHER_V3,
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $expectedIv,
            $tag,
            $this->buildV3Aad($segmentIndex, $expectedLength, $plainTotal, $fileNonce),
        );
        if (!is_string($plainChunk) || strlen($plainChunk) !== $expectedLength) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        if ($countOnSuccess) {
            ++$this->v3SegmentsDecrypted;
        }

        return $plainChunk;
    }

    /**
     * @brief Write one CVF3 file from an open plaintext stream.
     * @param resource $source Plaintext stream positioned at the first byte.
     * @param int $plainTotal Plaintext length in bytes.
     * @param string $outputEncryptedPath Destination path.
     * @return list<int> Absolute offset of each segment's iv_len field. Empty when the plaintext is empty.
     * @throws RuntimeException When a segment cannot be sealed or written.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function writeV3Storage($source, int $plainTotal, string $outputEncryptedPath): array
    {
        $output = fopen($outputEncryptedPath, 'wb');
        if ($output === false) {
            $this->throwStorageOpenFailed($outputEncryptedPath);
        }
        $offsets = [];
        try {
            $fileNonce = random_bytes(self::V3_NONCE_BYTES);
            $this->writeAll($output, $this->buildV3Header($plainTotal, $fileNonce));
            $offset = 0;
            $segmentIndex = 0;
            while ($offset < $plainTotal) {
                $start = ftell($output);
                if (!\is_int($start) || $start < self::V3_CIPHER_BODY_START_OFFSET) {
                    throw new RuntimeException('file.encryption.storage_failed');
                }
                $offsets[] = $start;
                $length = (int) min(self::PLAIN_CHUNK_BYTES, $plainTotal - $offset);
                $plainChunk = $this->readPlainChunk($source, $length);
                $this->writeAll($output, $this->sealV3Segment($plainChunk, $fileNonce, $segmentIndex, $plainTotal));
                $offset += $length;
                ++$segmentIndex;
            }
        } finally {
            fclose($output);
        }

        return $offsets;
    }

    /**
     * @brief Build the 32-byte CVF3 header.
     * @param int $plainTotal Plaintext length in bytes.
     * @param string $fileNonce 8-byte file nonce.
     * @return string Header bytes.
     * @throws RuntimeException When the nonce size is wrong.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function buildV3Header(int $plainTotal, string $fileNonce): string
    {
        if (strlen($fileNonce) !== self::V3_NONCE_BYTES) {
            throw new RuntimeException('file.encryption.failed');
        }
        $header = self::STORAGE_MAGIC_V3
            .chr(self::V3_VERSION)
            ."\0\0\0"
            .pack('J', $plainTotal)
            .$fileNonce
            .str_repeat("\0", 8);
        if (strlen($header) !== self::V3_CIPHER_BODY_START_OFFSET) {
            throw new RuntimeException('file.encryption.failed');
        }

        return $header;
    }

    /**
     * @brief Seal one plaintext segment. The returned bytes include the tag; a failed seal writes nothing.
     * @param string $plainChunk Plaintext of this segment.
     * @param string $fileNonce 8-byte file nonce.
     * @param int $segmentIndex Zero-based segment index.
     * @param int $plainTotal Plaintext length of the whole file.
     * @return string Length-prefixed IV, ciphertext, and tag.
     * @throws RuntimeException `file.encryption.failed` when OpenSSL refuses the segment.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function sealV3Segment(string $plainChunk, string $fileNonce, int $segmentIndex, int $plainTotal): string
    {
        $iv = $fileNonce.pack('N', $segmentIndex);
        if (strlen($iv) !== self::V3_IV_BYTES) {
            throw new RuntimeException('file.encryption.failed');
        }
        $tag = '';
        $cipherText = openssl_encrypt(
            $plainChunk,
            self::CIPHER_V3,
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $this->buildV3Aad($segmentIndex, strlen($plainChunk), $plainTotal, $fileNonce),
        );
        if (!is_string($cipherText) || strlen($tag) !== self::V3_TAG_BYTES || strlen($cipherText) !== strlen($plainChunk)) {
            throw new RuntimeException('file.encryption.failed');
        }

        return pack('n', self::V3_IV_BYTES)
            .$iv
            .pack('N', strlen($cipherText))
            .$cipherText
            .pack('n', self::V3_TAG_BYTES)
            .$tag;
    }

    /**
     * @brief Build the 29-byte associated data for one CVF3 segment.
     * @param int $segmentIndex Zero-based segment index.
     * @param int $segmentPlainLength Plaintext length of this segment.
     * @param int $plainTotal Plaintext length of the whole file.
     * @param string $fileNonce 8-byte file nonce.
     * @return string Associated data.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function buildV3Aad(int $segmentIndex, int $segmentPlainLength, int $plainTotal, string $fileNonce): string
    {
        return self::STORAGE_MAGIC_V3
            .chr(self::V3_VERSION)
            .pack('N', $segmentIndex)
            .pack('N', $segmentPlainLength)
            .pack('J', $plainTotal)
            .$fileNonce;
    }

    /**
     * @brief Read and check a CVF3 header.
     * @param resource $handle Cipher stream positioned at the first byte.
     * @return array{plainTotal: int, fileNonce: string}
     * @throws RuntimeException `file.encryption.invalid_payload` when the header is not CVF3 version 1.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function readV3Header($handle): array
    {
        $magic = $this->readExact($handle, 4);
        if ($magic !== self::STORAGE_MAGIC_V3) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $version = $this->readExact($handle, 1);
        if ($version !== chr(self::V3_VERSION)) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        if ($this->readExact($handle, 3) !== "\0\0\0") {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $plainTotalBytes = $this->readExact($handle, 8);
        $plainTotal = unpack('Jvalue', $plainTotalBytes);
        if (!is_array($plainTotal)) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $fileNonce = $this->readExact($handle, self::V3_NONCE_BYTES);
        if ($this->readExact($handle, 8) !== str_repeat("\0", 8)) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }

        return [
            'plainTotal' => (int) $plainTotal['value'],
            'fileNonce' => $fileNonce,
        ];
    }

    /**
     * @brief Plaintext length of one CVF3 segment, derived from the header total and the segment index.
     * @param int $plainTotal Plaintext length of the whole file.
     * @param int $segmentIndex Zero-based segment index.
     * @return int Expected plaintext length of this segment.
     * @throws RuntimeException `file.encryption.invalid_payload` when the index is past the plaintext.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function expectedV3SegmentPlainLength(int $plainTotal, int $segmentIndex): int
    {
        if ($segmentIndex < 0) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $start = $segmentIndex * self::PLAIN_CHUNK_BYTES;
        if ($start >= $plainTotal) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }

        return (int) min(self::PLAIN_CHUNK_BYTES, $plainTotal - $start);
    }

    /**
     * @brief Read the next plaintext chunk, requiring the full length.
     * @param resource $source Plaintext stream.
     * @param int $length Number of bytes to read.
     * @return string Plaintext chunk.
     * @throws RuntimeException When the source ends before the expected length.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function readPlainChunk($source, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($source, $length - strlen($buffer));
            if (!is_string($chunk)) {
                throw new RuntimeException('file.encryption.storage_unreadable');
            }
            if ($chunk === '') {
                break;
            }
            $buffer .= $chunk;
        }
        if (strlen($buffer) !== $length) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        return $buffer;
    }

    /**
     * @brief Stop streaming when the HTTP client has disconnected.
     * @return void
     * @throws RuntimeException `download.client_aborted` when the connection is gone.
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function throwIfClientAborted(): void
    {
        if (connection_aborted()) {
            throw new RuntimeException('download.client_aborted');
        }
    }

    /**
     * @brief Write plaintext in small pieces and stop when the client or the sink gives up.
     * @param resource $target Writable binary stream.
     * @param string $plain Plaintext slice.
     * @return int Bytes accepted by the target.
     * @throws RuntimeException When the client aborted (`download.client_aborted`).
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function writePlainOrAbort($target, string $plain): int
    {
        $offset = 0;
        $total = strlen($plain);
        while ($offset < $total) {
            $this->throwIfClientAborted();
            $piece = substr($plain, $offset, 65536);
            $accepted = fwrite($target, $piece);
            if ($accepted === false || $accepted < 1) {
                throw new RuntimeException('download.client_aborted');
            }
            $offset += $accepted;
        }

        return $total;
    }

    /**
     * @brief Read an exact number of bytes, or reject the payload.
     * @param resource $handle Input stream.
     * @param int $length Number of bytes required.
     * @return string Bytes read.
     * @throws RuntimeException `file.encryption.invalid_payload` when the stream ends early.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function readExact($handle, int $length): string
    {
        if ($length < 1) {
            return '';
        }
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($handle, $length - strlen($buffer));
            if (!is_string($chunk) || $chunk === '') {
                throw new RuntimeException('file.encryption.invalid_payload');
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    /**
     * @brief Write every byte of a buffer to a binary stream.
     * @param resource $output Destination stream.
     * @param string $bytes Bytes to write.
     * @return void
     * @throws RuntimeException When the stream accepts nothing further.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function writeAll($output, string $bytes): void
    {
        $offset = 0;
        $total = strlen($bytes);
        while ($offset < $total) {
            $accepted = fwrite($output, substr($bytes, $offset));
            if ($accepted === false || $accepted < 1) {
                throw new RuntimeException('file.encryption.storage_failed');
            }
            $offset += $accepted;
        }
    }

    /**
     * @brief Read the CVF3 nonce already stored in the header, rejecting a conflicting resume state.
     * @param string $path Ciphertext path that already has a header.
     * @param array{file_nonce?: string}|null $state Prior tick state.
     * @param int $plainTotal Plaintext length of the source file.
     * @return string 8-byte file nonce from the header.
     * @throws RuntimeException `file.encryption.failed` when the header or the state nonce does not match.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function v3ResumeNonce(string $path, ?array $state, int $plainTotal): string
    {
        if (!is_readable($path)) {
            throw new RuntimeException('file.encryption.failed');
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('file.encryption.failed');
        }
        try {
            try {
                $header = $this->readV3Header($handle);
            } catch (RuntimeException $exception) {
                if ($exception->getMessage() === 'file.encryption.invalid_payload') {
                    throw new RuntimeException('file.encryption.failed', 0, $exception);
                }
                throw $exception;
            }
        } finally {
            fclose($handle);
        }
        if ($header['plainTotal'] !== $plainTotal) {
            throw new RuntimeException('file.encryption.failed');
        }
        $stateNonce = $this->v3NonceFromState($state);
        if ($stateNonce !== null && !hash_equals($header['fileNonce'], $stateNonce)) {
            throw new RuntimeException('file.encryption.failed');
        }

        return $header['fileNonce'];
    }

    /**
     * @brief Decode a 16-hex resume nonce. An empty value means "read the header".
     * @param array{file_nonce?: string}|null $state Prior tick state.
     * @return string|null 8-byte nonce, or null when the state does not carry one.
     * @throws RuntimeException `file.encryption.failed` when the hex value is not 8 bytes.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function v3NonceFromState(?array $state): ?string
    {
        if (!is_array($state) || !isset($state['file_nonce']) || !is_string($state['file_nonce']) || $state['file_nonce'] === '') {
            return null;
        }
        $hex = strtolower($state['file_nonce']);
        if (preg_match('/^[0-9a-f]{16}$/', $hex) !== 1) {
            throw new RuntimeException('file.encryption.failed');
        }
        $decoded = hex2bin($hex);
        if (!is_string($decoded) || strlen($decoded) !== self::V3_NONCE_BYTES) {
            throw new RuntimeException('file.encryption.failed');
        }

        return $decoded;
    }

    /**
     * @brief Encode an 8-byte CVF3 nonce as 16 lowercase hex characters.
     * @param string|null $fileNonce Raw nonce.
     * @return string 16 hexadecimal characters.
     * @throws RuntimeException When the nonce is missing or the wrong size.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function v3NonceHex(?string $fileNonce): string
    {
        if (!is_string($fileNonce) || strlen($fileNonce) !== self::V3_NONCE_BYTES) {
            throw new RuntimeException('file.encryption.failed');
        }

        return bin2hex($fileNonce);
    }

    /**
     * @brief Keep integer ciphertext offsets from a resumed state.
     * @param mixed $raw Offsets stored in the previous tick state.
     * @return list<int>
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function v3OffsetList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $offsets = [];
        foreach ($raw as $value) {
            if (is_int($value)) {
                $offsets[] = $value;
            } elseif (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
                $offsets[] = (int) $value;
            }
        }

        return $offsets;
    }

    /**
     * @brief Build the successful CVF3 tick result, drop the caret, and write the .cvf3idx sidecar.
     * @param string $plainSourcePath Plaintext path used for the fingerprints.
     * @param string $outputEncryptedPath Ciphertext path the sidecar is written beside.
     * @param int $plainTotal Plaintext length.
     * @param list<int> $cipherOffsets Segment starts, optionally followed by the next write offset.
     * @param string $nonceHex 16-character file nonce.
     * @return array{
     *     complete: true,
     *     plain_total: int,
     *     state: array{plain_done: int, cipher_offsets: list<int>, header_written: bool, file_nonce: string},
     *     fingerprints: array{plain_total: int, content_crc32: int, content_sha256: string}
     * }
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function completeV3Tick(
        string $plainSourcePath,
        string $outputEncryptedPath,
        int $plainTotal,
        array $cipherOffsets,
        string $nonceHex,
    ): array {
        $offsets = $this->v3OffsetsWithoutCaret($cipherOffsets, $plainTotal);
        $this->v3SegmentIndexService()->saveIndex($outputEncryptedPath, $plainTotal, $offsets);

        return [
            'complete' => true,
            'plain_total' => $plainTotal,
            'state' => [
                'plain_done' => $plainTotal,
                'cipher_offsets' => $offsets,
                'header_written' => true,
                'file_nonce' => $nonceHex,
            ],
            'fingerprints' => $this->computePlainFileFingerprints($plainSourcePath, $plainTotal),
        ];
    }

    /**
     * @brief Drop the trailing write caret so a finished file keeps one offset per segment.
     * @param list<int> $cipherOffsets Offsets collected while writing.
     * @param int $plainTotal Plaintext length.
     * @return list<int>
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function v3OffsetsWithoutCaret(array $cipherOffsets, int $plainTotal): array
    {
        $expected = $plainTotal === 0
            ? 0
            : intdiv($plainTotal + self::PLAIN_CHUNK_BYTES - 1, self::PLAIN_CHUNK_BYTES);
        if (count($cipherOffsets) > $expected) {
            $cipherOffsets = array_slice($cipherOffsets, 0, $expected);
        }

        return array_values($cipherOffsets);
    }

    /**
     * @brief Absolute offset where segment $segmentIndex must be written.
     * @param string $path Ciphertext path.
     * @param list<int> $cipherOffsets Known segment starts. Index i may also hold the next write offset.
     * @param int $segmentIndex Zero-based segment about to be written.
     * @return int Absolute file offset.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function v3SegmentWriteOffset(string $path, array $cipherOffsets, int $segmentIndex): int
    {
        if (isset($cipherOffsets[$segmentIndex])) {
            return (int) $cipherOffsets[$segmentIndex];
        }

        return $this->offsetAfterCompleteV3Segments($path, $segmentIndex);
    }

    /**
     * @brief Byte offset just after $completeCount whole CVF3 segments, ignoring a trailing partial segment.
     * @param string $path Ciphertext path.
     * @param int $completeCount How many complete segments to skip after the header.
     * @return int Absolute offset.
     * @throws RuntimeException When the header is not present.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function offsetAfterCompleteV3Segments(string $path, int $completeCount): int
    {
        if ($completeCount < 0) {
            throw new RuntimeException('file.encryption.failed');
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('file.encryption.failed');
        }
        try {
            clearstatcache(true, $path);
            $size = filesize($path);
            if ($size === false || $size < self::V3_CIPHER_BODY_START_OFFSET) {
                throw new RuntimeException('file.encryption.failed');
            }
            if (fseek($handle, self::V3_CIPHER_BODY_START_OFFSET) !== 0) {
                throw new RuntimeException('file.encryption.failed');
            }
            $offset = self::V3_CIPHER_BODY_START_OFFSET;
            $fileSize = (int) $size;
            for ($index = 0; $index < $completeCount; ++$index) {
                $next = $this->skipCompleteV3Segment($handle, $fileSize);
                if ($next === null) {
                    return $offset;
                }
                $offset = $next;
            }

            return $offset;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @brief Advance past one complete CVF3 segment, or report that the bytes ahead are not one.
     * @param resource $handle Cipher stream positioned at a segment start.
     * @param int $fileSize Cipher file size in bytes.
     * @return int|null Offset after the segment, or null when the remaining bytes are not a full segment.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function skipCompleteV3Segment($handle, int $fileSize): ?int
    {
        $offset = ftell($handle);
        if (!is_int($offset) || $offset < 0 || ($offset + 2 + self::V3_IV_BYTES + 4) > $fileSize) {
            return null;
        }
        $ivLengthRaw = fread($handle, 2);
        if (!is_string($ivLengthRaw) || strlen($ivLengthRaw) !== 2) {
            return null;
        }
        $ivLength = unpack('nvalue', $ivLengthRaw);
        if (!is_array($ivLength) || (int) $ivLength['value'] !== self::V3_IV_BYTES) {
            return null;
        }
        if (fseek($handle, self::V3_IV_BYTES, SEEK_CUR) !== 0) {
            return null;
        }
        $cipherLengthRaw = fread($handle, 4);
        if (!is_string($cipherLengthRaw) || strlen($cipherLengthRaw) !== 4) {
            return null;
        }
        $cipherLength = unpack('Nvalue', $cipherLengthRaw);
        if (!is_array($cipherLength)) {
            return null;
        }
        $rest = (int) $cipherLength['value'] + 2 + self::V3_TAG_BYTES;
        if (($offset + 2 + self::V3_IV_BYTES + 4 + $rest) > $fileSize) {
            return null;
        }
        if (fseek($handle, $rest, SEEK_CUR) !== 0) {
            return null;
        }
        $end = ftell($handle);

        return is_int($end) ? $end : null;
    }

    /**
     * @brief Shrink the ciphertext so segment $start is written in place, not after a torn tail.
     * @param resource $output Cipher stream opened for update.
     * @param string $path Cipher path, used to read the current size.
     * @param int $start Absolute offset of the segment about to be written.
     * @return void
     * @throws RuntimeException When the offset is outside the file or the truncate fails.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function truncateV3At($output, string $path, int $start): void
    {
        if (fflush($output) === false) {
            throw new RuntimeException('file.encryption.storage_failed');
        }
        $stat = fstat($output);
        $size = is_array($stat) ? (int) ($stat['size'] ?? -1) : -1;
        if ($size < 0) {
            clearstatcache(true, $path);
            $cached = filesize($path);
            $size = $cached === false ? -1 : (int) $cached;
        }
        if ($start < self::V3_CIPHER_BODY_START_OFFSET || $size < $start) {
            throw new RuntimeException('file.encryption.failed');
        }
        if (fseek($output, $start) !== 0 || !ftruncate($output, $start) || fseek($output, $start) !== 0) {
            throw new RuntimeException('file.encryption.storage_failed');
        }
    }
}
