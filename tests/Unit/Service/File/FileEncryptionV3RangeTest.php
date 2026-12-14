<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\Download\EncryptedRangeReader;
use App\Service\File\FileEncryptionService;
use App\Service\File\V3SegmentIndexService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @brief CVF3 range reads verify a segment tag before emitting its plaintext.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class FileEncryptionV3RangeTest extends TestCase
{
    private string $dir = '';

    private FileEncryptionService $service;

    /**
     * @brief Create a private temp directory and a service with a 32-byte key.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/cvf3_range_'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
        $this->service = new FileEncryptionService(str_repeat('k', 32));
    }

    /**
     * @brief Remove the temp directory.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        foreach (scandir($this->dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            @unlink($this->dir.'/'.$entry);
        }
        @rmdir($this->dir);
    }

    /**
     * @brief A range that covers only the middle segment decrypts that segment alone.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testMiddleRangeDecryptsOnlyTheIntersectingSegment(): void
    {
        $plain = $this->threeSegmentPlain();
        $cipher = $this->encrypt($plain, 'middle.dat');
        $this->service->resetV3SegmentDecryptCount();
        $start = FileEncryptionService::PLAIN_CHUNK_BYTES;
        $length = FileEncryptionService::PLAIN_CHUNK_BYTES;

        $output = $this->readRange($cipher, $start, $length);

        self::assertSame(substr($plain, $start, $length), $output);
        self::assertSame(1, $this->service->v3SegmentDecryptCount());
        self::assertTrue($this->service->isV3StorageFormat($cipher));
        $reader = new EncryptedRangeReader($this->service);
        self::assertTrue($reader->supportsRanges($cipher));
        $viaReader = '';
        $reader->readRange($cipher, $start, $length, static function (string $chunk) use (&$viaReader): void {
            $viaReader .= $chunk;
        });
        self::assertSame(substr($plain, $start, $length), $viaReader);
    }

    /**
     * @brief A flipped ciphertext byte in the requested segment produces no plaintext from that segment.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testTamperedSegmentWritesNoPlaintext(): void
    {
        $cipher = $this->encrypt($this->threeSegmentPlain(), 'tamper.dat');
        $this->readRange($cipher, 0, 16);
        $this->flipCipherByte($cipher, 1);
        $this->service->resetV3SegmentDecryptCount();
        $output = $this->dir.'/tamper-out.bin';
        $handle = fopen($output, 'wb');
        self::assertIsResource($handle);
        try {
            $this->service->streamDecryptStorageRangeToHandle(
                $cipher,
                FileEncryptionService::PLAIN_CHUNK_BYTES,
                32,
                $handle,
            );
            self::fail('Expected file.encryption.invalid_payload');
        } catch (RuntimeException $exception) {
            self::assertSame('file.encryption.invalid_payload', $exception->getMessage());
        } finally {
            fclose($handle);
        }
        self::assertSame('', (string) file_get_contents($output));
        self::assertSame(0, $this->service->v3SegmentDecryptCount());
    }

    /**
     * @brief A missing sidecar is rebuilt, and its first offset is the CVF3 body.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testMissingIndexIsRebuiltWithBodyOffset(): void
    {
        $plain = $this->threeSegmentPlain();
        $cipher = $this->encrypt($plain, 'index.dat');
        $indexPath = $cipher.V3SegmentIndexService::INDEX_EXTENSION;
        file_put_contents($cipher.'.cvf2idx', '{"version":1,"not":"cvf3"}');
        self::assertFileExists($indexPath);
        unlink($indexPath);
        self::assertFileDoesNotExist($indexPath);

        $start = FileEncryptionService::PLAIN_CHUNK_BYTES + 10;
        $output = $this->readRange($cipher, $start, 20);

        self::assertSame(substr($plain, $start, 20), $output);
        self::assertFileExists($indexPath);
        $decoded = json_decode((string) file_get_contents($indexPath), true);
        self::assertIsArray($decoded);
        self::assertSame(FileEncryptionService::V3_CIPHER_BODY_START_OFFSET, $decoded['cipher_offsets'][0]);
        self::assertSame('{"version":1,"not":"cvf3"}', (string) file_get_contents($cipher.'.cvf2idx'));
    }

    /**
     * @brief A CVF2 payload is refused instead of being decrypted with CBC.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testCvf2RangeIsRefused(): void
    {
        $cipher = $this->dir.'/v2.dat';
        file_put_contents($cipher, 'CVF2'.str_repeat("\0", 32));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('file.encryption.legacy_cvf2_removed');
        $this->readRange($cipher, 0, 1);
    }

    /**
     * @brief A zero-length CVF3 range writes nothing and decrypts no segment.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testZeroLengthRangeDecryptsNothing(): void
    {
        $cipher = $this->encrypt('short-cvf3', 'zero.dat');
        $this->service->resetV3SegmentDecryptCount();
        $output = $this->dir.'/zero-out.bin';
        $handle = fopen($output, 'wb');
        self::assertIsResource($handle);
        try {
            $written = $this->service->streamDecryptStorageRangeToHandle($cipher, 0, 0, $handle);
        } finally {
            fclose($handle);
        }
        self::assertSame(0, $written);
        self::assertSame('', (string) file_get_contents($output));
        self::assertSame(0, $this->service->v3SegmentDecryptCount());
    }

    /**
     * @brief Changing the header plaintext length is rejected before any range bytes are written.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testHeaderPlainTotalMismatchIsRejected(): void
    {
        $cipher = $this->encrypt('header-total', 'header.dat');
        $raw = (string) file_get_contents($cipher);
        $total = unpack('Jvalue', substr($raw, 8, 8));
        self::assertIsArray($total);
        $raw = substr_replace($raw, pack('J', ((int) $total['value']) + 1), 8, 8);
        file_put_contents($cipher, $raw);
        $output = $this->dir.'/header-out.bin';
        $handle = fopen($output, 'wb');
        self::assertIsResource($handle);
        try {
            $this->service->streamDecryptStorageRangeToHandle($cipher, 0, 4, $handle);
            self::fail('Expected file.encryption.invalid_payload');
        } catch (RuntimeException $exception) {
            self::assertSame('file.encryption.invalid_payload', $exception->getMessage());
        } finally {
            fclose($handle);
        }
        self::assertSame('', (string) file_get_contents($output));
    }

    /**
     * @brief Fingerprints and buffered decrypt follow the authenticated plaintext.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testFingerprintsFollowAuthenticatedPlaintext(): void
    {
        $plain = 'fingerprint-cvf3';
        $cipher = $this->encrypt($plain, 'hash.dat');
        $fingerprints = $this->service->computeFingerprintsFromStorage($cipher);

        self::assertSame(hash('sha256', $plain), $fingerprints['content_sha256']);
        self::assertSame(strlen($plain), $fingerprints['plain_total']);
        self::assertSame($plain, $this->service->decryptFromStorage($cipher));
    }

    /**
     * @brief Build a plaintext of exactly three CVF3 segments.
     * @return string Plaintext.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function threeSegmentPlain(): string
    {
        $chunk = FileEncryptionService::PLAIN_CHUNK_BYTES;

        return str_repeat('a', $chunk).str_repeat('b', $chunk).str_repeat('c', $chunk);
    }

    /**
     * @brief Encrypt a plaintext into the temp directory.
     * @param string $plaintext Plaintext.
     * @param string $name Cipher file name.
     * @return string Absolute ciphertext path.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function encrypt(string $plaintext, string $name): string
    {
        $path = $this->dir.'/'.$name;
        $this->service->encryptPlainToV3Storage($plaintext, $path);

        return $path;
    }

    /**
     * @brief Read a plaintext range into a string.
     * @param string $path Ciphertext path.
     * @param int $start Inclusive plaintext offset.
     * @param int $length Number of bytes.
     * @return string Plaintext range.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function readRange(string $path, int $start, int $length): string
    {
        $output = fopen('php://temp', 'rb+');
        self::assertIsResource($output);
        try {
            $this->service->streamDecryptStorageRangeToHandle($path, $start, $length, $output);
            rewind($output);
            $plain = stream_get_contents($output);
            self::assertIsString($plain);

            return $plain;
        } finally {
            fclose($output);
        }
    }

    /**
     * @brief Invert one ciphertext byte inside a CVF3 segment.
     * @param string $path Ciphertext path.
     * @param int $segmentIndex Zero-based segment index.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function flipCipherByte(string $path, int $segmentIndex): void
    {
        $raw = (string) file_get_contents($path);
        $offset = FileEncryptionService::V3_CIPHER_BODY_START_OFFSET;
        for ($index = 0; $index <= $segmentIndex; ++$index) {
            $ivLength = unpack('nvalue', substr($raw, $offset, 2));
            self::assertIsArray($ivLength);
            $offset += 2 + (int) $ivLength['value'];
            $cipherLength = unpack('Nvalue', substr($raw, $offset, 4));
            self::assertIsArray($cipherLength);
            $cipherStart = $offset + 4;
            $offset = $cipherStart + (int) $cipherLength['value'];
            $tagLength = unpack('nvalue', substr($raw, $offset, 2));
            self::assertIsArray($tagLength);
            $offset += 2 + (int) $tagLength['value'];
            if ($index === $segmentIndex) {
                $raw[$cipherStart] = chr(ord($raw[$cipherStart]) ^ 0x01);
            }
        }
        file_put_contents($path, $raw);
    }
}
