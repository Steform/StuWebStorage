<?php

namespace App\Service\File;

use App\Service\Infrastructure\RuntimePermissionFailure;
use RuntimeException;

/**
 * Service FileEncryptionService.
 */
class FileEncryptionService
{
    private const CIPHER = 'aes-256-cbc';

    private ?V2SegmentIndexService $segmentIndexService = null;

    /** @brief Magic bytes for on-disk format v2 (segmented CBC, binary). */
    private const STORAGE_MAGIC_V2 = 'CVF2';

    /** @brief Plaintext chunk size for streaming encrypt (4 MiB). */
    public const PLAIN_CHUNK_BYTES = 4194304;

    /** @brief Byte offset in v2 storage where the first ciphertext segment begins. */
    public const V2_CIPHER_BODY_START_OFFSET = 16;

    /** @brief Maximum plaintext buffered by decryptFromStorage for legacy callers (v2 path). */
    private const DECRYPT_STRING_MAX_BYTES = 52428800;

    public function __construct(private readonly string $encryptionKey)
    {
    }

    /**
     * @brief Encrypt file content payload (legacy v1: single base64 blob).
     * @param string $content Plain content.
     * @return string
     * @date 2026-04-22
     * @author Stephane H.
     */
    public function encrypt(string $content): string
    {
        if ($this->encryptionKey === '') {
            throw new RuntimeException('file.encryption.key_missing');
        }

        $ivLength = openssl_cipher_iv_length(self::CIPHER);
        if ($ivLength <= 0) {
            throw new RuntimeException('file.encryption.cipher_invalid');
        }

        $iv = random_bytes($ivLength);
        $cipherText = openssl_encrypt($content, self::CIPHER, $this->encryptionKey, OPENSSL_RAW_DATA, $iv);
        if (!is_string($cipherText)) {
            throw new RuntimeException('file.encryption.failed');
        }

        return base64_encode($iv.$cipherText);
    }

    /**
     * @brief Encrypt a plaintext file on disk into v2 binary storage without loading whole file in RAM.
     * @param string $plainSourcePath Readable plaintext path.
     * @param string $outputEncryptedPath Writable destination path.
     * @param callable|null $onProgress Optional `function (int $done, int $total): void`.
     * @param callable|null $shouldCancel Optional `function (): bool` — true aborts with encryption.cancelled.
     * @return array{plain_total: int, content_crc32: int, content_sha256: string} Size and fingerprints.
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function encryptPlainFileToV2Storage(
        string $plainSourcePath,
        string $outputEncryptedPath,
        ?callable $onProgress = null,
        ?callable $shouldCancel = null,
    ): array {
        $state = null;
        $plainTotal = 0;
        do {
            $tick = $this->encryptPlainFileToV2StorageTick(
                $plainSourcePath,
                $outputEncryptedPath,
                $state,
                self::PLAIN_CHUNK_BYTES * 4,
                $shouldCancel,
            );
            $state = $tick['state'];
            $plainTotal = (int) $tick['plain_total'];
            if (\is_callable($onProgress)) {
                $onProgress((int) $state['plain_done'], $plainTotal);
            }
            if ($tick['complete']) {
                return $tick['fingerprints'];
            }
        } while (true);
    }

    /**
     * @brief Encrypt up to maxPlainBytesThisTick of a plaintext file into CVF2 (resumable across HTTP ticks).
     * @param string $plainSourcePath Plaintext source path.
     * @param string $outputEncryptedPath Destination cipher path.
     * @param array{plain_done: int, cipher_offsets: list<int>, header_written: bool}|null $state Prior tick state.
     * @param int $maxPlainBytesThisTick Max plaintext bytes to process in this call.
     * @param callable|null $shouldCancel Optional cancel probe.
     * @return array{
     *     complete: bool,
     *     plain_total: int,
     *     state: array{plain_done: int, cipher_offsets: list<int>, header_written: bool},
     *     fingerprints?: array{plain_total: int, content_crc32: int, content_sha256: string}
     * }
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function encryptPlainFileToV2StorageTick(
        string $plainSourcePath,
        string $outputEncryptedPath,
        ?array $state,
        int $maxPlainBytesThisTick,
        ?callable $shouldCancel = null,
    ): array {
        if ($this->encryptionKey === '') {
            throw new RuntimeException('file.encryption.key_missing');
        }

        $ivLength = openssl_cipher_iv_length(self::CIPHER);
        if ($ivLength <= 0) {
            throw new RuntimeException('file.encryption.cipher_invalid');
        }

        if ($plainSourcePath === '' || !is_readable($plainSourcePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        $plainTotal = filesize($plainSourcePath);
        if ($plainTotal === false || $plainTotal < 0) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        $plainTotal = (int) $plainTotal;

        $plainDone = (int) ($state['plain_done'] ?? 0);
        /** @var list<int> $cipherOffsets */
        $cipherOffsets = isset($state['cipher_offsets']) && \is_array($state['cipher_offsets'])
            ? array_map('intval', $state['cipher_offsets'])
            : [];
        $headerWritten = (bool) ($state['header_written'] ?? false);

        if ($plainDone < 0 || $plainDone > $plainTotal) {
            throw new RuntimeException('file.encryption.failed');
        }
        if ($plainTotal === 0) {
            if (!$headerWritten) {
                $out = fopen($outputEncryptedPath, 'wb');
                if ($out === false) {
                    $this->throwStorageOpenFailed($outputEncryptedPath);
                }
                try {
                    fwrite($out, self::STORAGE_MAGIC_V2);
                    fwrite($out, chr(1));
                    fwrite($out, "\0\0\0");
                    fwrite($out, pack('J', 0));
                } finally {
                    fclose($out);
                }
            }

            return $this->completeEncryptTick($plainSourcePath, $outputEncryptedPath, 0, []);
        }

        if ($plainDone === $plainTotal && $headerWritten) {
            return $this->completeEncryptTick($plainSourcePath, $outputEncryptedPath, $plainTotal, $cipherOffsets);
        }

        $in = fopen($plainSourcePath, 'rb');
        if ($in === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        $mode = $headerWritten ? 'ab' : 'wb';
        $out = fopen($outputEncryptedPath, $mode);
        if ($out === false) {
            fclose($in);
            $this->throwStorageOpenFailed($outputEncryptedPath);
        }
        // fopen(..., 'ab') reports ftell() from 0 until the handle is seeked.
        // Segment offsets must stay absolute across ticks, or the sidecar is rejected.
        if ($headerWritten && fseek($out, 0, SEEK_END) !== 0) {
            fclose($in);
            fclose($out);
            throw new RuntimeException('file.encryption.storage_failed');
        }

        $budget = max(self::PLAIN_CHUNK_BYTES, $maxPlainBytesThisTick);
        $processed = 0;

        try {
            if (!$headerWritten) {
                fwrite($out, self::STORAGE_MAGIC_V2);
                fwrite($out, chr(1));
                fwrite($out, "\0\0\0");
                fwrite($out, pack('J', $plainTotal));
                $cipherOffsets = [(int) ftell($out)];
                $headerWritten = true;
            }

            if ($plainDone > 0 && fseek($in, $plainDone) !== 0) {
                throw new RuntimeException('file.encryption.storage_unreadable');
            }

            while ($plainDone < $plainTotal && $processed < $budget) {
                if (\is_callable($shouldCancel) && $shouldCancel()) {
                    throw new RuntimeException('file.encryption.cancelled');
                }
                $toRead = (int) min(self::PLAIN_CHUNK_BYTES, $plainTotal - $plainDone, $budget - $processed);
                if ($toRead < 1) {
                    break;
                }
                $plainChunk = fread($in, $toRead);
                if (!is_string($plainChunk) || $plainChunk === '') {
                    throw new RuntimeException('file.encryption.storage_unreadable');
                }
                $len = strlen($plainChunk);
                $iv = random_bytes($ivLength);
                $cipherText = openssl_encrypt($plainChunk, self::CIPHER, $this->encryptionKey, OPENSSL_RAW_DATA, $iv);
                if (!is_string($cipherText)) {
                    throw new RuntimeException('file.encryption.failed');
                }
                $this->writeBinarySegment($out, $iv, $cipherText);
                $cipherOffsets[] = (int) ftell($out);
                $plainDone += $len;
                $processed += $len;
            }
        } finally {
            fclose($in);
            fclose($out);
        }

        // After each written segment ftell() is the next segment start, or EOF on the last one.
        // Keep that caret between ticks. Drop it only when the plaintext is fully written.
        $indexOffsets = $cipherOffsets;
        if ($plainDone >= $plainTotal && $processed > 0 && \count($indexOffsets) > 0) {
            array_pop($indexOffsets);
        }

        if ($plainDone >= $plainTotal) {
            return $this->completeEncryptTick($plainSourcePath, $outputEncryptedPath, $plainTotal, $indexOffsets);
        }

        return [
            'complete' => false,
            'plain_total' => $plainTotal,
            'state' => [
                'plain_done' => $plainDone,
                'cipher_offsets' => $indexOffsets,
                'header_written' => $headerWritten,
            ],
        ];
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
     * @brief Write segment index and compute plaintext fingerprints after the last encrypt tick.
     * @param string $plainSourcePath Plaintext path.
     * @param string $outputEncryptedPath Cipher path.
     * @param int $plainTotal Plain total.
     * @param list<int> $cipherOffsets Segment start offsets.
     * @return array{complete: bool, plain_total: int, state: array{plain_done: int, cipher_offsets: list<int>, header_written: bool}, fingerprints: array{plain_total: int, content_crc32: int, content_sha256: string}}
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function completeEncryptTick(
        string $plainSourcePath,
        string $outputEncryptedPath,
        int $plainTotal,
        array $cipherOffsets,
    ): array {
        $this->writeV2SegmentIndexSidecar($outputEncryptedPath, $plainTotal, $cipherOffsets);
        $fingerprints = $this->computePlainFileFingerprints($plainSourcePath, $plainTotal);

        return [
            'complete' => true,
            'plain_total' => $plainTotal,
            'state' => [
                'plain_done' => $plainTotal,
                'cipher_offsets' => $cipherOffsets,
                'header_written' => true,
            ],
            'fingerprints' => $fingerprints,
        ];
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
        $fh = fopen($storagePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        $written = 0;
        try {
            $magic = fread($fh, 4);
            if ($magic === self::STORAGE_MAGIC_V2) {
                $expectedTotal = $this->readV2PlainTotalFromHandleAfterMagic($fh);
                if ($this->encryptionKey === '') {
                    throw new RuntimeException('file.encryption.key_missing');
                }
                while (!feof($fh)) {
                    $segment = $this->readV2CipherSegment($fh);
                    if ($segment === null) {
                        break;
                    }
                    $plainChunk = openssl_decrypt(
                        $segment['cipherText'],
                        self::CIPHER,
                        $this->encryptionKey,
                        OPENSSL_RAW_DATA,
                        $segment['iv'],
                    );
                    if (!is_string($plainChunk)) {
                        throw new RuntimeException('file.encryption.failed');
                    }
                    hash_update($crcContext, $plainChunk);
                    hash_update($shaContext, $plainChunk);
                    $written += strlen($plainChunk);
                }
                if ($expectedTotal > 0 && $written !== $expectedTotal) {
                    throw new RuntimeException('file.encryption.invalid_payload');
                }

                return $written;
            }

            rewind($fh);
            $encryptedContent = stream_get_contents($fh);
            if (!is_string($encryptedContent) || $encryptedContent === '') {
                throw new RuntimeException('file.encryption.storage_empty');
            }
            $plain = $this->decrypt($encryptedContent);
            hash_update($crcContext, $plain);
            hash_update($shaContext, $plain);

            return strlen($plain);
        } finally {
            fclose($fh);
        }
    }

    /**
     * @brief Write one ciphertext segment: iv length, iv, cipher length, cipher.
     * @param resource $out Binary output handle.
     * @param string $iv Initialization vector.
     * @param string $cipher Raw ciphertext.
     * @return void
     * @date 2026-05-03
     * @author Stephane H.
     */
    private function writeBinarySegment($out, string $iv, string $cipher): void
    {
        $ivLen = strlen($iv);
        if ($ivLen > 65535) {
            throw new RuntimeException('file.encryption.segment_invalid');
        }
        fwrite($out, pack('n', $ivLen));
        fwrite($out, $iv);
        $cl = strlen($cipher);
        fwrite($out, pack('N', $cl));
        fwrite($out, $cipher);
    }

    /**
     * @brief Whether storage file uses v2 segmented binary format.
     * @param string $storagePath Absolute path.
     * @return bool
     * @date 2026-05-03
     * @author Stephane H.
     */
    public function isV2StorageFormat(string $storagePath): bool
    {
        if ($storagePath === '' || !is_readable($storagePath)) {
            return false;
        }
        $h = @fopen($storagePath, 'rb');
        if ($h === false) {
            return false;
        }
        $magic = fread($h, 4);
        fclose($h);

        return $magic === self::STORAGE_MAGIC_V2;
    }

    /**
     * @brief Continue decrypting v2 storage from a stored cipher file offset (incremental jobs).
     * @param string $storagePath Encrypted file path.
     * @param int $cipherOffset Absolute read offset in the cipher file (use V2_CIPHER_BODY_START_OFFSET for first tick).
     * @param int $maxPlainBytes Maximum plaintext bytes to emit in this call.
     * @param resource $target Writable binary stream (append mode recommended).
     * @return array{plainWritten: int, nextCipherOffset: int}
     * @date 2026-07-07
     * @author Stephane H.
     */
    public function streamDecryptStorageContinueToHandle(string $storagePath, int $cipherOffset, int $maxPlainBytes, $target): array
    {
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        if ($maxPlainBytes < 1) {
            throw new RuntimeException('file.encryption.range_invalid');
        }
        if (!$this->isV2StorageFormat($storagePath)) {
            throw new RuntimeException('file.encryption.range_v2_only');
        }

        $fh = fopen($storagePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        try {
            $magic = fread($fh, 4);
            if ($magic !== self::STORAGE_MAGIC_V2) {
                throw new RuntimeException('file.encryption.invalid_payload');
            }

            $plainTotal = $this->readV2PlainTotalFromHandleAfterMagic($fh);
            $startOffset = $cipherOffset < 1 ? self::V2_CIPHER_BODY_START_OFFSET : $cipherOffset;
            if ($startOffset < self::V2_CIPHER_BODY_START_OFFSET) {
                throw new RuntimeException('file.encryption.range_invalid');
            }
            if (fseek($fh, $startOffset) !== 0) {
                throw new RuntimeException('file.encryption.storage_unreadable');
            }

            $plainWritten = $this->decryptV2SegmentsUpToPlainBytes($fh, $target, $plainTotal, $maxPlainBytes);
            $nextCipherOffset = (int) ftell($fh);

            return [
                'plainWritten' => $plainWritten,
                'nextCipherOffset' => $nextCipherOffset,
            ];
        } finally {
            fclose($fh);
        }
    }

    /**
     * @brief Read expected v2 plaintext byte length from storage header.
     * @param string $storagePath Encrypted file path.
     * @return int
     * @date 2026-07-07
     * @author Stephane H.
     */
    public function readV2PlainTotalFromStorage(string $storagePath): int
    {
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        if (!$this->isV2StorageFormat($storagePath)) {
            throw new RuntimeException('file.encryption.range_v2_only');
        }

        $fh = fopen($storagePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        try {
            $magic = fread($fh, 4);
            if ($magic !== self::STORAGE_MAGIC_V2) {
                throw new RuntimeException('file.encryption.invalid_payload');
            }

            return $this->readV2PlainTotalFromHandleAfterMagic($fh);
        } finally {
            fclose($fh);
        }
    }

    /**
     * @brief Copy a plaintext byte range from storage into a binary handle (v2 only).
     * @param string $storagePath Encrypted file path.
     * @param int $plainStart Inclusive plaintext start offset.
     * @param int $plainLength Number of plaintext bytes to write.
     * @param resource $target Writable binary stream.
     * @return int Bytes written.
     * @date 2026-06-26
     * @author Stephane H.
     */
    public function streamDecryptStorageRangeToHandle(string $storagePath, int $plainStart, int $plainLength, $target): int
    {
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        if ($plainStart < 0 || $plainLength < 1) {
            throw new RuntimeException('file.encryption.range_invalid');
        }

        if (!$this->isV2StorageFormat($storagePath)) {
            throw new RuntimeException('file.encryption.range_v2_only');
        }

        $fh = fopen($storagePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        try {
            $magic = fread($fh, 4);
            if ($magic !== self::STORAGE_MAGIC_V2) {
                throw new RuntimeException('file.encryption.invalid_payload');
            }

            $plainTotal = $this->readV2PlainTotalFromHandleAfterMagic($fh);
            if ($plainStart >= $plainTotal) {
                throw new RuntimeException('file.encryption.range_invalid');
            }

            $maxLength = $plainTotal - $plainStart;
            $plainLength = min($plainLength, $maxLength);
            $plainEnd = $plainStart + $plainLength - 1;

            return $this->decryptV2SegmentRange($fh, $target, $plainTotal, $plainStart, $plainEnd);
        } finally {
            fclose($fh);
        }
    }

    /**
     * @brief Stream a plaintext range using a pre-built segment index.
     * @param string $storagePath Encrypted storage path.
     * @param V2SegmentIndex $index Parsed segment index.
     * @param int $plainStart Inclusive plaintext offset.
     * @param int $plainLength Number of plaintext bytes.
     * @param resource $target Writable output handle.
     * @return int Bytes written.
     * @date 2026-07-07
     * @author Stephane H.
     */
    public function streamDecryptStorageRangeFromIndex(
        string $storagePath,
        V2SegmentIndex $index,
        int $plainStart,
        int $plainLength,
        $target,
    ): int {
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }
        if ($plainStart < 0 || $plainLength < 1) {
            throw new RuntimeException('file.encryption.range_invalid');
        }

        $plainTotal = $index->plainTotal;
        if ($plainStart >= $plainTotal) {
            throw new RuntimeException('file.encryption.range_invalid');
        }

        $plainLength = min($plainLength, $plainTotal - $plainStart);
        $plainEnd = $plainStart + $plainLength - 1;

        $fh = fopen($storagePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        try {
            $cipherOffset = $index->resolveCipherOffset($plainStart);
            if (fseek($fh, $cipherOffset) !== 0) {
                throw new RuntimeException('file.encryption.storage_unreadable');
            }
            $position = ftell($fh);
            if ($position !== $cipherOffset) {
                throw new RuntimeException('file.encryption.storage_unreadable');
            }

            return $this->decryptV2SegmentRangeFromSeek($fh, $target, $plainTotal, $plainStart, $plainEnd, $index->plainChunkBytes);
        } finally {
            fclose($fh);
        }
    }

    /**
     * @brief Scan v2 storage and collect cipher offsets for each segment.
     * @param string $storagePath Encrypted storage path.
     * @return array{plain_total: int, cipher_offsets: array<int, int>}
     * @date 2026-07-07
     * @author Stephane H.
     */
    public function scanV2CipherOffsets(string $storagePath): array
    {
        if (!$this->isV2StorageFormat($storagePath)) {
            throw new RuntimeException('file.encryption.range_v2_only');
        }

        $fh = fopen($storagePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        try {
            $magic = fread($fh, 4);
            if ($magic !== self::STORAGE_MAGIC_V2) {
                throw new RuntimeException('file.encryption.invalid_payload');
            }

            $plainTotal = $this->readV2PlainTotalFromHandleAfterMagic($fh);
            $cipherOffsets = [(int) ftell($fh)];

            while (!feof($fh)) {
                $segment = $this->readV2CipherSegment($fh);
                if ($segment === null) {
                    break;
                }
                $cipherOffsets[] = (int) ftell($fh);
            }
            array_pop($cipherOffsets);

            return [
                'plain_total' => $plainTotal,
                'cipher_offsets' => $cipherOffsets,
            ];
        } finally {
            fclose($fh);
        }
    }

    /**
     * @brief Copy decrypted plaintext into a binary handle (bounded memory).
     * @param string $storagePath Encrypted file path.
     * @param resource $target Writable binary stream.
     * @return int Total plaintext bytes written.
     * @date 2026-05-03
     * @author Stephane H.
     */
    public function streamDecryptStorageToHandle(string $storagePath, $target): int
    {
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        $fh = fopen($storagePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        try {
            $magic = fread($fh, 4);
            if ($magic === self::STORAGE_MAGIC_V2) {
                return $this->decryptV2BodyFromHandleAfterMagic($fh, $target);
            }

            rewind($fh);
            $encryptedContent = stream_get_contents($fh);
            if (!is_string($encryptedContent) || $encryptedContent === '') {
                throw new RuntimeException('file.encryption.storage_empty');
            }

            $plain = $this->decrypt($encryptedContent);
            fwrite($target, $plain);

            return strlen($plain);
        } finally {
            fclose($fh);
        }
    }

    /**
     * @brief Decrypt v2 payload after magic; handle positioned after first 4 bytes.
     * @param resource $fh Open read handle positioned after magic bytes.
     * @param resource $target Writable handle.
     * @return int Plain bytes written.
     * @date 2026-05-03
     * @author Stephane H.
     */
    private function decryptV2BodyFromHandleAfterMagic($fh, $target): int
    {
        $expectedTotal = $this->readV2PlainTotalFromHandleAfterMagic($fh);

        return $this->decryptV2Segments($fh, $target, $expectedTotal);
    }

    /**
     * @brief Read v2 plaintext total from handle positioned after magic bytes.
     * @param resource $fh Open read handle positioned after magic bytes.
     * @return int Expected plaintext byte length.
     * @date 2026-06-26
     * @author Stephane H.
     */
    private function readV2PlainTotalFromHandleAfterMagic($fh): int
    {
        $version = fread($fh, 1);
        if ($version === false || $version === '') {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        fread($fh, 3);
        $lenBin = fread($fh, 8);
        if ($lenBin === false || strlen($lenBin) !== 8) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $plainExpected = unpack('J', $lenBin);

        return is_array($plainExpected) ? (int) ($plainExpected[1] ?? 0) : 0;
    }

    /**
     * @brief Decrypt only v2 segments overlapping a plaintext byte range.
     * @param resource $fh Cipher file handle positioned at first segment.
     * @param resource $target Plain output handle.
     * @param int $plainTotal Total plaintext size from header.
     * @param int $plainStart Inclusive range start in plaintext space.
     * @param int $plainEnd Inclusive range end in plaintext space.
     * @return int Bytes written.
     * @date 2026-06-26
     * @author Stephane H.
     */
    private function decryptV2SegmentRange($fh, $target, int $plainTotal, int $plainStart, int $plainEnd): int
    {
        if ($this->encryptionKey === '') {
            throw new RuntimeException('file.encryption.key_missing');
        }

        $ivLength = openssl_cipher_iv_length(self::CIPHER);
        if ($ivLength <= 0) {
            throw new RuntimeException('file.encryption.cipher_invalid');
        }

        $written = 0;
        $segmentPlainStart = 0;

        while ($segmentPlainStart < $plainTotal && !feof($fh)) {
            $this->throwIfClientAborted();
            $segmentPlainLen = (int) min(self::PLAIN_CHUNK_BYTES, $plainTotal - $segmentPlainStart);
            $segmentPlainEnd = $segmentPlainStart + $segmentPlainLen - 1;
            $overlaps = $segmentPlainStart <= $plainEnd && $segmentPlainEnd >= $plainStart;

            $segment = $this->readV2CipherSegment($fh);
            if ($segment === null) {
                break;
            }

            if ($overlaps) {
                $plainChunk = openssl_decrypt(
                    $segment['cipherText'],
                    self::CIPHER,
                    $this->encryptionKey,
                    OPENSSL_RAW_DATA,
                    $segment['iv'],
                );
                if (!is_string($plainChunk)) {
                    throw new RuntimeException('file.encryption.failed');
                }

                $sliceStart = max(0, $plainStart - $segmentPlainStart);
                $sliceEnd = min(strlen($plainChunk) - 1, $plainEnd - $segmentPlainStart);
                if ($sliceEnd >= $sliceStart) {
                    $slice = substr($plainChunk, $sliceStart, $sliceEnd - $sliceStart + 1);
                    $written += $this->writePlainOrAbort($target, $slice);
                }
            }

            $segmentPlainStart += $segmentPlainLen;
            if ($segmentPlainStart > $plainEnd) {
                break;
            }
        }

        return $written;
    }

    /**
     * @brief Decrypt v2 segments overlapping a range when cipher handle is already seeked.
     * @param resource $fh Cipher file handle at first relevant segment.
     * @param resource $target Plain output handle.
     * @param int $plainTotal Total plaintext size.
     * @param int $plainStart Inclusive plaintext start.
     * @param int $plainEnd Inclusive plaintext end.
     * @param int $plainChunkBytes Plaintext bytes per segment.
     * @return int Bytes written.
     * @date 2026-07-07
     * @author Stephane H.
     */
    private function decryptV2SegmentRangeFromSeek($fh, $target, int $plainTotal, int $plainStart, int $plainEnd, int $plainChunkBytes): int
    {
        if ($this->encryptionKey === '') {
            throw new RuntimeException('file.encryption.key_missing');
        }

        $written = 0;
        $segmentPlainStart = (int) (floor($plainStart / $plainChunkBytes) * $plainChunkBytes);

        while ($segmentPlainStart < $plainTotal && !feof($fh)) {
            $this->throwIfClientAborted();
            $segmentPlainLen = (int) min($plainChunkBytes, $plainTotal - $segmentPlainStart);
            $segmentPlainEnd = $segmentPlainStart + $segmentPlainLen - 1;
            $overlaps = $segmentPlainStart <= $plainEnd && $segmentPlainEnd >= $plainStart;

            $segment = $this->readV2CipherSegment($fh);
            if ($segment === null) {
                break;
            }

            if ($overlaps) {
                $plainChunk = openssl_decrypt(
                    $segment['cipherText'],
                    self::CIPHER,
                    $this->encryptionKey,
                    OPENSSL_RAW_DATA,
                    $segment['iv'],
                );
                if (!is_string($plainChunk)) {
                    throw new RuntimeException('file.encryption.failed');
                }

                $sliceStart = max(0, $plainStart - $segmentPlainStart);
                $sliceEnd = min(strlen($plainChunk) - 1, $plainEnd - $segmentPlainStart);
                if ($sliceEnd >= $sliceStart) {
                    $slice = substr($plainChunk, $sliceStart, $sliceEnd - $sliceStart + 1);
                    $written += $this->writePlainOrAbort($target, $slice);
                }
            }

            $segmentPlainStart += $segmentPlainLen;
            if ($segmentPlainStart > $plainEnd) {
                break;
            }
        }

        return $written;
    }

    /**
     * @brief Write v2 segment index sidecar next to encrypted storage.
     * @param string $outputEncryptedPath Encrypted output path.
     * @param int $plainTotal Total plaintext bytes.
     * @param array<int, int> $cipherOffsets Cipher offsets per segment.
     * @return void
     * @date 2026-07-07
     * @author Stephane H.
     */
    /**
     * @brief Write the segment index through the single validated sidecar writer.
     * @param string $outputEncryptedPath Cipher path.
     * @param int $plainTotal Plaintext size.
     * @param list<int> $cipherOffsets Segment start offsets.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function writeV2SegmentIndexSidecar(string $outputEncryptedPath, int $plainTotal, array $cipherOffsets): void
    {
        $this->segmentIndexService()->saveIndex($outputEncryptedPath, $plainTotal, $cipherOffsets);
    }

    /**
     * @brief Sidecar writer bound to this encryption service.
     * @return V2SegmentIndexService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function segmentIndexService(): V2SegmentIndexService
    {
        if (!$this->segmentIndexService instanceof V2SegmentIndexService) {
            $this->segmentIndexService = new V2SegmentIndexService($this);
        }

        return $this->segmentIndexService;
    }

    /**
     * @brief Read one v2 ciphertext segment from an open storage handle.
     * @param resource $fh Cipher file handle.
     * @return array{iv: string, cipherText: string}|null Segment payload or null at EOF.
     * @date 2026-06-26
     * @author Stephane H.
     */
    private function readV2CipherSegment($fh): ?array
    {
        $lenIvPack = fread($fh, 2);
        if ($lenIvPack === false || $lenIvPack === '') {
            return null;
        }
        if (strlen($lenIvPack) !== 2) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $ivLenArr = unpack('n', $lenIvPack);
        $ivLen = (int) ($ivLenArr[1] ?? 0);
        if ($ivLen < 1) {
            return null;
        }
        $iv = fread($fh, $ivLen);
        if (!is_string($iv) || strlen($iv) !== $ivLen) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $cipherLenBin = fread($fh, 4);
        if ($cipherLenBin === false || strlen($cipherLenBin) !== 4) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }
        $cipherLenArr = unpack('N', $cipherLenBin);
        $cipherLen = (int) ($cipherLenArr[1] ?? 0);
        $cipherText = fread($fh, $cipherLen);
        if (!is_string($cipherText) || strlen($cipherText) !== $cipherLen) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }

        return ['iv' => $iv, 'cipherText' => $cipherText];
    }

    /**
     * @brief Decrypt chained segments until EOF; verifies total length when possible.
     * @param resource $fh Cipher file handle.
     * @param resource $target Plain output handle.
     * @param int $expectedPlainTotal Expected plaintext length from header (metadata).
     * @return int Bytes written.
     * @date 2026-05-03
     * @author Stephane H.
     */
    private function decryptV2Segments($fh, $target, int $expectedPlainTotal): int
    {
        return $this->decryptV2SegmentsUpToPlainBytes($fh, $target, $expectedPlainTotal, PHP_INT_MAX, true);
    }

    /**
     * @brief Decrypt chained v2 segments until a plaintext byte budget is reached or EOF.
     * @param resource $fh Cipher file handle positioned at the next segment.
     * @param resource $target Plain output handle.
     * @param int $expectedPlainTotal Expected total plaintext length from header.
     * @param int $maxPlainBytes Maximum plaintext bytes to write in this call.
     * @param bool $requireExactTotal When true at EOF, plaintext written must equal expected total.
     * @return int Plaintext bytes written.
     * @date 2026-07-07
     * @author Stephane H.
     */
    private function decryptV2SegmentsUpToPlainBytes($fh, $target, int $expectedPlainTotal, int $maxPlainBytes, bool $requireExactTotal = false): int
    {
        if ($this->encryptionKey === '') {
            throw new RuntimeException('file.encryption.key_missing');
        }

        $ivLength = openssl_cipher_iv_length(self::CIPHER);
        if ($ivLength <= 0) {
            throw new RuntimeException('file.encryption.cipher_invalid');
        }

        $written = 0;
        while (!feof($fh) && $written < $maxPlainBytes) {
            $this->throwIfClientAborted();
            $segment = $this->readV2CipherSegment($fh);
            if ($segment === null) {
                break;
            }
            $plainChunk = openssl_decrypt($segment['cipherText'], self::CIPHER, $this->encryptionKey, OPENSSL_RAW_DATA, $segment['iv']);
            if (!is_string($plainChunk)) {
                throw new RuntimeException('file.encryption.failed');
            }

            $nextWritten = $written + strlen($plainChunk);
            if ($nextWritten > $maxPlainBytes && $written > 0) {
                $segmentSize = 2 + strlen($segment['iv']) + 4 + strlen($segment['cipherText']);
                fseek($fh, -$segmentSize, SEEK_CUR);
                break;
            }

            $this->writePlainOrAbort($target, $plainChunk);
            $written = $nextWritten;
        }

        if ($requireExactTotal && $expectedPlainTotal > 0 && $written !== $expectedPlainTotal) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }

        return $written;
    }

    /**
     * @brief Stop a CVF2 loop when the client has gone or the output stream rejects bytes.
     * @return void
     * @throws RuntimeException When the client aborted (`download.client_aborted`).
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function throwIfClientAborted(): void
    {
        if (connection_aborted()) {
            throw new RuntimeException('download.client_aborted');
        }
    }

    /**
     * @brief Write plaintext in small pieces and stop as soon as the client or the sink gives up.
     * @param resource $target Writable binary stream.
     * @param string $plain Plaintext slice of at most one CVF2 segment.
     * @return int Bytes accepted by the target.
     * @throws RuntimeException When the client aborted (`download.client_aborted`).
     * @date 2026-11-27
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
     * @brief Decrypt encrypted payload from storage path (legacy v1 base64 string file, or small v2 buffered).
     * @param string $storagePath Storage path.
     * @return string Full plaintext (avoid for very large v2 files; use streaming helpers).
     * @date 2026-04-26
     * @author Stephane H.
     */
    public function decryptFromStorage(string $storagePath): string
    {
        if ($storagePath === '' || !is_readable($storagePath)) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        $size = filesize($storagePath);
        if ($size === false) {
            throw new RuntimeException('file.encryption.storage_unreadable');
        }

        if ($this->isV2StorageFormat($storagePath)) {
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

        $encryptedContent = @file_get_contents($storagePath);
        if (!is_string($encryptedContent) || $encryptedContent === '') {
            throw new RuntimeException('file.encryption.storage_empty');
        }

        return $this->decrypt($encryptedContent);
    }

    /**
     * @brief Decrypt file content payload.
     * @param string $content Encrypted content.
     * @return string
     * @date 2026-04-22
     * @author Stephane H.
     */
    public function decrypt(string $content): string
    {
        if ($this->encryptionKey === '') {
            throw new RuntimeException('file.encryption.key_missing');
        }

        $decoded = base64_decode($content, true);
        if (!is_string($decoded)) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }

        $ivLength = openssl_cipher_iv_length(self::CIPHER);
        if ($ivLength <= 0 || strlen($decoded) <= $ivLength) {
            throw new RuntimeException('file.encryption.invalid_payload');
        }

        $iv = substr($decoded, 0, $ivLength);
        $cipherText = substr($decoded, $ivLength);
        $plainText = openssl_decrypt($cipherText, self::CIPHER, $this->encryptionKey, OPENSSL_RAW_DATA, $iv);
        if (!is_string($plainText)) {
            throw new RuntimeException('file.encryption.failed');
        }

        return $plainText;
    }
}
