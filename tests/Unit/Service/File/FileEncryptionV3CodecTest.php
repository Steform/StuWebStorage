<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\FileEncryptionService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @brief CVF3 AES-256-GCM codec: round trip and rejected tampering.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class FileEncryptionV3CodecTest extends TestCase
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
        $this->dir = sys_get_temp_dir().'/cvf3_codec_'.bin2hex(random_bytes(4));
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
     * @brief A short plaintext round-trips and segment 0 uses the header nonce.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testShortPlaintextRoundTripAndSegmentZeroIv(): void
    {
        $plain = 'platform-file';
        $source = $this->dir.'/plain.txt';
        $cipher = $this->dir.'/short.dat';
        file_put_contents($source, $plain);

        $this->service->encryptPlainFileToV3Storage($source, $cipher);

        $raw = (string) file_get_contents($cipher);
        self::assertSame('CVF3', substr($raw, 0, 4));
        self::assertSame("\x01", $raw[4]);
        self::assertSame("\0\0\0", substr($raw, 5, 3));
        self::assertSame(str_repeat("\0", 8), substr($raw, 24, 8));
        $nonce = substr($raw, 16, 8);
        self::assertSame(12, unpack('nvalue', substr($raw, FileEncryptionService::V3_CIPHER_BODY_START_OFFSET, 2))['value']);
        self::assertSame($nonce."\0\0\0\0", substr($raw, 34, 12));
        self::assertTrue($this->service->isV3StorageFormat($cipher));
        self::assertSame(1, $this->countSegments($raw));
        self::assertSame($plain, $this->decryptToString($cipher));
    }

    /**
     * @brief An empty plaintext is a 32-byte header and decrypts to an empty string.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testEmptyPlaintextIsHeaderOnly(): void
    {
        $cipher = $this->dir.'/empty.dat';
        $this->service->encryptPlainToV3Storage('', $cipher);

        self::assertSame(FileEncryptionService::V3_CIPHER_BODY_START_OFFSET, filesize($cipher));
        self::assertSame('', $this->decryptToString($cipher));
    }

    /**
     * @brief One chunk stays one segment; one extra byte opens a second segment.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testExactChunkAndOneExtraByteRoundTrip(): void
    {
        $oneChunk = str_repeat('a', FileEncryptionService::PLAIN_CHUNK_BYTES);
        $twoChunks = str_repeat('b', FileEncryptionService::PLAIN_CHUNK_BYTES).'c';
        $onePath = $this->dir.'/one.dat';
        $twoPath = $this->dir.'/two.dat';

        $this->service->encryptPlainToV3Storage($oneChunk, $onePath);
        $this->service->encryptPlainToV3Storage($twoChunks, $twoPath);

        self::assertSame(1, $this->countSegments((string) file_get_contents($onePath)));
        self::assertSame(2, $this->countSegments((string) file_get_contents($twoPath)));
        self::assertSame($oneChunk, $this->decryptToString($onePath));
        self::assertSame($twoChunks, $this->decryptToString($twoPath));
    }

    /**
     * @brief Two encryptions of the same plaintext use different file nonces.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testTwoEncryptionsUseDifferentNonces(): void
    {
        $first = $this->dir.'/nonce-a.dat';
        $second = $this->dir.'/nonce-b.dat';
        $this->service->encryptPlainToV3Storage('platform-file', $first);
        $this->service->encryptPlainToV3Storage('platform-file', $second);

        $nonceA = substr((string) file_get_contents($first), 16, 8);
        $nonceB = substr((string) file_get_contents($second), 16, 8);
        self::assertNotSame($nonceA, $nonceB);
    }

    /**
     * @brief Flipping one ciphertext byte is rejected and writes no plaintext.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testFlippedCipherByteWritesNoPlaintext(): void
    {
        $cipher = $this->encrypt('platform-file', 'flip.dat');
        $raw = (string) file_get_contents($cipher);
        $cipherOffset = FileEncryptionService::V3_CIPHER_BODY_START_OFFSET + 2 + 12 + 4;
        $raw[$cipherOffset] = chr(ord($raw[$cipherOffset]) ^ 0x01);
        file_put_contents($cipher, $raw);

        $this->assertRejectsWithoutPlaintext($cipher);
    }

    /**
     * @brief A tag length other than 16 is rejected and writes no plaintext.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testShortenedTagWritesNoPlaintext(): void
    {
        $cipher = $this->encrypt('platform-file', 'tag.dat');
        $raw = (string) file_get_contents($cipher);
        $tagLengthOffset = strlen($raw) - 16 - 2;
        $raw = substr_replace($raw, pack('n', 15), $tagLengthOffset, 2);
        $raw = substr($raw, 0, -1);
        file_put_contents($cipher, $raw);

        $this->assertRejectsWithoutPlaintext($cipher);
    }

    /**
     * @brief Changing the header nonce is rejected and writes no plaintext.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testModifiedHeaderNonceWritesNoPlaintext(): void
    {
        $cipher = $this->encrypt('platform-file', 'nonce.dat');
        $raw = (string) file_get_contents($cipher);
        $raw[16] = chr(ord($raw[16]) ^ 0x01);
        file_put_contents($cipher, $raw);

        $this->assertRejectsWithoutPlaintext($cipher);
    }

    /**
     * @brief Swapping two segments is rejected and writes no plaintext.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testSwappedSegmentsWriteNoPlaintext(): void
    {
        $plain = str_repeat('b', FileEncryptionService::PLAIN_CHUNK_BYTES).'c';
        $cipher = $this->encrypt($plain, 'swap.dat');
        $raw = (string) file_get_contents($cipher);
        $segments = $this->splitSegments($raw);
        self::assertCount(2, $segments);
        $swapped = substr($raw, 0, FileEncryptionService::V3_CIPHER_BODY_START_OFFSET).$segments[1].$segments[0];
        file_put_contents($cipher, $swapped);

        $this->assertRejectsWithoutPlaintext($cipher);
    }

    /**
     * @brief Encrypt a plaintext into the temp directory.
     * @param string $plaintext Plaintext.
     * @param string $name File name inside the temp directory.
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
     * @brief Decrypt a CVF3 file to a string.
     * @param string $path Ciphertext path.
     * @return string Plaintext.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function decryptToString(string $path): string
    {
        $output = fopen('php://temp', 'rb+');
        self::assertIsResource($output);
        try {
            $this->service->decryptV3StorageToHandle($path, $output);
            rewind($output);
            $plain = stream_get_contents($output);
            self::assertIsString($plain);

            return $plain;
        } finally {
            fclose($output);
        }
    }

    /**
     * @brief The reader must throw and leave the output file empty.
     * @param string $path Tampered ciphertext path.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function assertRejectsWithoutPlaintext(string $path): void
    {
        $outputPath = $this->dir.'/rejected.bin';
        $output = fopen($outputPath, 'wb');
        self::assertIsResource($output);
        try {
            $this->service->decryptV3StorageToHandle($path, $output);
            self::fail('Expected file.encryption.invalid_payload');
        } catch (RuntimeException $exception) {
            self::assertSame('file.encryption.invalid_payload', $exception->getMessage());
        } finally {
            fclose($output);
        }
        self::assertSame('', (string) file_get_contents($outputPath));
    }

    /**
     * @brief Count CVF3 segments by walking length prefixes.
     * @param string $raw Ciphertext bytes.
     * @return int Segment count.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function countSegments(string $raw): int
    {
        return count($this->splitSegments($raw));
    }

    /**
     * @brief Split the CVF3 body into raw segment blobs.
     * @param string $raw Ciphertext bytes.
     * @return list<string> Segments in file order.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function splitSegments(string $raw): array
    {
        $offset = FileEncryptionService::V3_CIPHER_BODY_START_OFFSET;
        $length = strlen($raw);
        $segments = [];
        while ($offset < $length) {
            $start = $offset;
            $ivLength = unpack('nvalue', substr($raw, $offset, 2));
            self::assertIsArray($ivLength);
            $offset += 2 + (int) $ivLength['value'];
            $cipherLength = unpack('Nvalue', substr($raw, $offset, 4));
            self::assertIsArray($cipherLength);
            $offset += 4 + (int) $cipherLength['value'];
            $tagLength = unpack('nvalue', substr($raw, $offset, 2));
            self::assertIsArray($tagLength);
            $offset += 2 + (int) $tagLength['value'];
            $segments[] = substr($raw, $start, $offset - $start);
        }
        self::assertSame($length, $offset);

        return $segments;
    }
}
