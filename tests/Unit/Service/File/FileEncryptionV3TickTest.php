<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\FileEncryptionService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @brief CVF3 ticks resume on a segment boundary and do not reuse an IV.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class FileEncryptionV3TickTest extends TestCase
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
        $this->dir = sys_get_temp_dir().'/cvf3_tick_'.bin2hex(random_bytes(4));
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
     * @brief Two ticks keep the same nonce through JSON and decrypt to the original plaintext.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testTwoTicksKeepNonceAndRoundTrip(): void
    {
        $plain = str_repeat('a', FileEncryptionService::PLAIN_CHUNK_BYTES).'Z';
        $source = $this->writePlain('two.bin', $plain);
        $cipher = $this->dir.'/two.dat';

        $first = $this->service->encryptPlainFileToV3StorageTick(
            $source,
            $cipher,
            null,
            FileEncryptionService::PLAIN_CHUNK_BYTES,
        );
        self::assertFalse($first['complete']);
        self::assertFileDoesNotExist($cipher.'.cvf3idx');
        $encoded = json_encode($first['state']);
        self::assertIsString($encoded);
        $reloaded = json_decode($encoded, true);
        self::assertIsArray($reloaded);
        self::assertSame($first['state']['file_nonce'], $reloaded['file_nonce']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $reloaded['file_nonce']);

        $second = $this->service->encryptPlainFileToV3StorageTick(
            $source,
            $cipher,
            $reloaded,
            FileEncryptionService::PLAIN_CHUNK_BYTES,
        );
        self::assertTrue($second['complete']);
        self::assertSame($reloaded['file_nonce'], $second['state']['file_nonce']);
        self::assertSame($plain, $this->decryptToString($cipher));
        $this->assertOneBodyPerSegmentIndex((string) file_get_contents($cipher));
        self::assertFileDoesNotExist($cipher.'.cvf2idx');
        self::assertFileExists($cipher.'.cvf3idx');
    }

    /**
     * @brief A torn tail is cut back to the next segment before that segment is sealed.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testResumeTruncatesTrailingGarbage(): void
    {
        $plain = str_repeat('b', FileEncryptionService::PLAIN_CHUNK_BYTES).'c';
        $source = $this->writePlain('garbage.bin', $plain);
        $cipher = $this->dir.'/garbage.dat';
        $first = $this->service->encryptPlainFileToV3StorageTick(
            $source,
            $cipher,
            null,
            FileEncryptionService::PLAIN_CHUNK_BYTES,
        );
        $garbage = 'TORN-SEGMENT-WITHOUT-TAG';
        file_put_contents($cipher, $garbage, FILE_APPEND);
        self::assertStringContainsString($garbage, (string) file_get_contents($cipher));

        $second = $this->service->encryptPlainFileToV3StorageTick(
            $source,
            $cipher,
            $first['state'],
            FileEncryptionService::PLAIN_CHUNK_BYTES,
        );

        self::assertTrue($second['complete']);
        $raw = (string) file_get_contents($cipher);
        self::assertStringNotContainsString($garbage, $raw);
        self::assertSame($plain, $this->decryptToString($cipher));
        $this->assertOneBodyPerSegmentIndex($raw);
    }

    /**
     * @brief Cancel before the next segment leaves the previous tagged segment untouched.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testCancelLeavesPreviousSegmentTagged(): void
    {
        $source = $this->writePlain('cancel.bin', str_repeat('d', FileEncryptionService::PLAIN_CHUNK_BYTES + 8));
        $cipher = $this->dir.'/cancel.dat';
        $first = $this->service->encryptPlainFileToV3StorageTick(
            $source,
            $cipher,
            null,
            FileEncryptionService::PLAIN_CHUNK_BYTES,
        );
        $before = (string) file_get_contents($cipher);
        $frames = $this->segmentFrames($before);
        self::assertCount(1, $frames);
        self::assertSame(16, $frames[0]['tag_len']);
        self::assertSame(strlen($before), $frames[0]['end']);

        try {
            $this->service->encryptPlainFileToV3StorageTick(
                $source,
                $cipher,
                $first['state'],
                FileEncryptionService::PLAIN_CHUNK_BYTES,
                static fn (): bool => true,
            );
            self::fail('Expected file.encryption.cancelled');
        } catch (RuntimeException $exception) {
            self::assertSame('file.encryption.cancelled', $exception->getMessage());
        }

        self::assertSame($before, (string) file_get_contents($cipher));
    }

    /**
     * @brief An empty plaintext finishes in one tick as a 32-byte header.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testEmptyPlaintextCompletesInOneTick(): void
    {
        $source = $this->writePlain('empty.bin', '');
        $cipher = $this->dir.'/empty.dat';
        $tick = $this->service->encryptPlainFileToV3StorageTick($source, $cipher, null, 1);

        self::assertTrue($tick['complete']);
        self::assertSame(32, filesize($cipher));
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $tick['state']['file_nonce']);
        self::assertSame('', $this->decryptToString($cipher));
    }

    /**
     * @brief A resume nonce that disagrees with the header does not append another header.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testNonceMismatchDoesNotAppendASecondHeader(): void
    {
        $source = $this->writePlain('nonce.bin', str_repeat('e', FileEncryptionService::PLAIN_CHUNK_BYTES + 4));
        $cipher = $this->dir.'/nonce.dat';
        $first = $this->service->encryptPlainFileToV3StorageTick(
            $source,
            $cipher,
            null,
            FileEncryptionService::PLAIN_CHUNK_BYTES,
        );
        $before = (string) file_get_contents($cipher);
        $state = $first['state'];
        $state['file_nonce'] = $state['file_nonce'] === str_repeat('ab', 8)
            ? str_repeat('cd', 8)
            : str_repeat('ab', 8);

        try {
            $this->service->encryptPlainFileToV3StorageTick(
                $source,
                $cipher,
                $state,
                FileEncryptionService::PLAIN_CHUNK_BYTES,
            );
            self::fail('Expected file.encryption.failed');
        } catch (RuntimeException $exception) {
            self::assertSame('file.encryption.failed', $exception->getMessage());
        }

        self::assertSame($before, (string) file_get_contents($cipher));
    }

    /**
     * @brief plain_done past the plaintext is rejected and the ciphertext is left as it was.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testPlainDonePastEndDoesNotRewrite(): void
    {
        $source = $this->writePlain('past.bin', str_repeat('f', FileEncryptionService::PLAIN_CHUNK_BYTES + 4));
        $cipher = $this->dir.'/past.dat';
        $first = $this->service->encryptPlainFileToV3StorageTick(
            $source,
            $cipher,
            null,
            FileEncryptionService::PLAIN_CHUNK_BYTES,
        );
        $before = (string) file_get_contents($cipher);
        $state = $first['state'];
        $state['plain_done'] = filesize($source) + 1;

        try {
            $this->service->encryptPlainFileToV3StorageTick(
                $source,
                $cipher,
                $state,
                FileEncryptionService::PLAIN_CHUNK_BYTES,
            );
            self::fail('Expected file.encryption.failed');
        } catch (RuntimeException $exception) {
            self::assertSame('file.encryption.failed', $exception->getMessage());
        }

        self::assertSame($before, (string) file_get_contents($cipher));
    }

    /**
     * @brief Upload, text, ZIP and edit writers call the CVF3 methods, and CBC encrypt is gone.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testProductionWritersUseV3(): void
    {
        $root = \dirname(__DIR__, 4);
        $job = (string) file_get_contents($root.'/src/Service/File/UploadEncryptJobService.php');
        self::assertStringContainsString('encryptPlainFileToV3StorageTick', $job);
        self::assertStringNotContainsString('encryptPlainFileToV2StorageTick', $job);
        foreach ([
            'src/Controller/FilesController.php',
            'src/Service/File/ZipExtractService.php',
            'src/Service/File/SharedFileContentUpdateService.php',
        ] as $relative) {
            $source = (string) file_get_contents($root.'/'.$relative);
            self::assertStringContainsString('encryptPlainFileToV3Storage(', $source);
            self::assertStringNotContainsString('encryptPlainFileToV2Storage', $source);
        }

        $encryption = (string) file_get_contents($root.'/src/Service/File/FileEncryptionService.php');
        self::assertSame(1, preg_match_all('/openssl_encrypt\s*\((.*?)\);/s', $encryption, $calls));
        self::assertStringContainsString('self::CIPHER_V3', $calls[1][0]);
        self::assertStringNotContainsString('aes-256-cbc', $calls[1][0]);
        self::assertStringNotContainsString('self::CIPHER,', $calls[1][0]);
        self::assertMatchesRegularExpression("/const CIPHER_V3 = 'aes-256-gcm';/", $encryption);
        self::assertStringNotContainsString('function encryptPlainFileToV2Storage', $encryption);
        self::assertDoesNotMatchRegularExpression('/function encrypt\s*\(/', $encryption);
    }

    /**
     * @brief Write a plaintext fixture.
     * @param string $name File name inside the temp directory.
     * @param string $plaintext Plaintext bytes.
     * @return string Absolute path.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function writePlain(string $name, string $plaintext): string
    {
        $path = $this->dir.'/'.$name;
        file_put_contents($path, $plaintext);

        return $path;
    }

    /**
     * @brief Decrypt a finished CVF3 file.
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
     * @brief Each segment index occurs once, and its IV is the header nonce plus that index.
     * @param string $raw Ciphertext bytes.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function assertOneBodyPerSegmentIndex(string $raw): void
    {
        $nonce = substr($raw, 16, 8);
        $seen = [];
        foreach ($this->segmentFrames($raw) as $index => $frame) {
            self::assertSame($nonce.pack('N', $index), $frame['iv']);
            self::assertSame(16, $frame['tag_len']);
            $seen[] = $frame['iv'];
        }
        self::assertSame($seen, array_values(array_unique($seen)));
    }

    /**
     * @brief Walk complete CVF3 segments.
     * @param string $raw Ciphertext bytes.
     * @return list<array{iv: string, tag_len: int, end: int}>
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function segmentFrames(string $raw): array
    {
        $offset = FileEncryptionService::V3_CIPHER_BODY_START_OFFSET;
        $length = strlen($raw);
        $frames = [];
        while ($offset < $length) {
            self::assertGreaterThanOrEqual($offset + 2 + 12 + 4 + 2 + 16, $length);
            $ivLength = unpack('nvalue', substr($raw, $offset, 2));
            self::assertIsArray($ivLength);
            $offset += 2;
            $iv = substr($raw, $offset, (int) $ivLength['value']);
            $offset += (int) $ivLength['value'];
            $cipherLength = unpack('Nvalue', substr($raw, $offset, 4));
            self::assertIsArray($cipherLength);
            $offset += 4 + (int) $cipherLength['value'];
            $tagLength = unpack('nvalue', substr($raw, $offset, 2));
            self::assertIsArray($tagLength);
            $offset += 2 + (int) $tagLength['value'];
            $frames[] = [
                'iv' => $iv,
                'tag_len' => (int) $tagLength['value'],
                'end' => $offset,
            ];
        }
        self::assertSame($length, $offset);

        return $frames;
    }
}
