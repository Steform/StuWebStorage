<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\User;
use App\Repository\FolderAncestorRepository;
use App\Repository\FolderRepository;
use App\Repository\SharedFileRepository;
use App\Repository\UserRepository;
use App\Service\Admin\ServerDiskSpaceService;
use App\Service\Audit\UploadDiagnosticLogger;
use App\Service\File\ChunkedUploadService;
use App\Service\File\FileEncryptionKey;
use App\Service\File\FileEncryptionService;
use App\Service\File\FolderPathMaterializerService;
use App\Service\File\OpsRetention;
use App\Service\File\UploadEncryptJobService;
use App\Service\File\UserStorageQuotaService;
use App\Service\File\V3SegmentIndexService;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Share\FolderAncestorService;
use App\Service\Share\FolderTreeService;
use App\Service\File\LegacyStorageFormatProbe;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * @brief Single net for CVF3 tamper, tick resume, range, legacy read, writers, and done-job purge.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class FileEncryptionV3SecurityTest extends TestCase
{
    private const KEY = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';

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
        $this->dir = sys_get_temp_dir().'/cvf3_net_'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
        $this->service = new FileEncryptionService(self::KEY);
    }

    /**
     * @brief Remove the temp directory, including job subdirectories.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    protected function tearDown(): void
    {
        $this->rmTree($this->dir);
    }

    /**
     * @brief T1. Empty, short, exact 4 MiB, and 4 MiB + 1 round-trip as CVF3 with the body at offset 32.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testT1SizesRoundTrip(): void
    {
        self::assertSame(32, FileEncryptionService::V3_CIPHER_BODY_START_OFFSET);
        $samples = [
            'empty.dat' => '',
            'short.dat' => 'platform-file',
            'exact.dat' => str_repeat('a', FileEncryptionService::PLAIN_CHUNK_BYTES),
            'extra.dat' => str_repeat('b', FileEncryptionService::PLAIN_CHUNK_BYTES).'c',
        ];
        foreach ($samples as $name => $plain) {
            $cipher = $this->encrypt($plain, $name);
            $raw = (string) file_get_contents($cipher);
            self::assertSame('CVF3', substr($raw, 0, 4));
            self::assertSame($plain, $this->decryptToString($cipher));
            if ($plain === '') {
                self::assertSame(FileEncryptionService::V3_CIPHER_BODY_START_OFFSET, strlen($raw));
                continue;
            }
            $ivLength = unpack('nvalue', substr($raw, FileEncryptionService::V3_CIPHER_BODY_START_OFFSET, 2));
            self::assertIsArray($ivLength);
            self::assertSame(12, $ivLength['value']);
        }
    }

    /**
     * @brief T2. One flipped ciphertext byte is rejected and that segment's plaintext is not written.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testT2FlippedCipherByteWritesNoPlaintext(): void
    {
        $cipher = $this->encrypt('platform-file', 'flip.dat');
        $this->flipCipherByte($cipher, FileEncryptionService::V3_CIPHER_BODY_START_OFFSET + 2 + 12 + 4);

        $this->assertRejectsWithoutPlaintext($cipher);
    }

    /**
     * @brief T3. Two swapped segments fail because the tag is bound to the segment index.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testT3SwappedSegmentsAreRejected(): void
    {
        $cipher = $this->encrypt(str_repeat('b', FileEncryptionService::PLAIN_CHUNK_BYTES).'c', 'swap.dat');
        $raw = (string) file_get_contents($cipher);
        $segments = $this->splitSegments($raw);
        self::assertCount(2, $segments);
        file_put_contents(
            $cipher,
            substr($raw, 0, FileEncryptionService::V3_CIPHER_BODY_START_OFFSET).$segments[1].$segments[0],
        );

        $this->assertRejectsWithoutPlaintext($cipher);
    }

    /**
     * @brief T4. A shortened tag and a modified header nonce are both rejected with an empty output.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testT4ShortTagAndModifiedNonceAreRejected(): void
    {
        $shortTag = $this->encrypt('platform-file', 'tag.dat');
        $raw = (string) file_get_contents($shortTag);
        $raw = substr_replace($raw, pack('n', 15), strlen($raw) - 16 - 2, 2);
        file_put_contents($shortTag, substr($raw, 0, -1));
        $this->assertRejectsWithoutPlaintext($shortTag);

        $nonce = $this->encrypt('platform-file', 'nonce.dat');
        $raw = (string) file_get_contents($nonce);
        $raw[16] = chr(ord($raw[16]) ^ 0x01);
        file_put_contents($nonce, $raw);
        $this->assertRejectsWithoutPlaintext($nonce);
    }

    /**
     * @brief T5. Two encryptions of the same plaintext use different file nonces. Segment 0 IV is nonce || 0.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testT5TwoFilesUseDifferentNonces(): void
    {
        $first = (string) file_get_contents($this->encrypt('platform-file', 'nonce-a.dat'));
        $second = (string) file_get_contents($this->encrypt('platform-file', 'nonce-b.dat'));
        $nonceA = substr($first, 16, 8);
        $nonceB = substr($second, 16, 8);

        self::assertNotSame($nonceA, $nonceB);
        self::assertSame($nonceA."\0\0\0\0", substr($first, 34, 12));
        self::assertSame($nonceB."\0\0\0\0", substr($second, 34, 12));
    }

    /**
     * @brief T6. Garbage after a finished segment is truncated on resume, and each index has one body.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testT6ResumeTruncatesGarbage(): void
    {
        $plain = str_repeat('b', FileEncryptionService::PLAIN_CHUNK_BYTES).'c';
        $source = $this->writePlain('resume.bin', $plain);
        $cipher = $this->dir.'/resume.dat';
        $first = $this->service->encryptPlainFileToV3StorageTick(
            $source,
            $cipher,
            null,
            FileEncryptionService::PLAIN_CHUNK_BYTES,
        );
        $garbage = 'TORN-SEGMENT-WITHOUT-TAG';
        file_put_contents($cipher, $garbage, FILE_APPEND);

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
     * @brief T7. A middle range decrypts only the intersecting segment, and a bad tag writes nothing.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testT7MiddleRangeDecryptsOnlyTheIntersectingSegment(): void
    {
        $plain = str_repeat('a', FileEncryptionService::PLAIN_CHUNK_BYTES)
            .str_repeat('b', FileEncryptionService::PLAIN_CHUNK_BYTES)
            .str_repeat('c', 64);
        $cipher = $this->encrypt($plain, 'range.dat');
        $start = FileEncryptionService::PLAIN_CHUNK_BYTES;
        $this->service->resetV3SegmentDecryptCount();

        $output = $this->readRange($cipher, $start, FileEncryptionService::PLAIN_CHUNK_BYTES);

        self::assertSame(str_repeat('b', FileEncryptionService::PLAIN_CHUNK_BYTES), $output);
        self::assertSame(1, $this->service->v3SegmentDecryptCount());

        $raw = (string) file_get_contents($cipher);
        $segments = $this->splitSegments($raw);
        $segments[1][18] = chr(ord($segments[1][18]) ^ 0x01);
        file_put_contents($cipher, substr($raw, 0, FileEncryptionService::V3_CIPHER_BODY_START_OFFSET).implode('', $segments));
        $this->service->resetV3SegmentDecryptCount();
        $rejected = $this->dir.'/range-rejected.bin';
        $handle = fopen($rejected, 'wb');
        self::assertIsResource($handle);
        try {
            $this->service->streamDecryptStorageRangeToHandle($cipher, $start, 32, $handle);
            self::fail('Expected file.encryption.invalid_payload');
        } catch (RuntimeException $exception) {
            self::assertSame('file.encryption.invalid_payload', $exception->getMessage());
        } finally {
            fclose($handle);
        }
        self::assertSame('', (string) file_get_contents($rejected));
        self::assertSame(0, $this->service->v3SegmentDecryptCount());
    }

    /**
     * @brief T8. A missing .cvf3idx is rebuilt with the first segment at offset 32.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testT8MissingIndexIsRebuiltAtBodyOffset(): void
    {
        $plain = 'rebuild-index';
        $cipher = $this->encrypt($plain, 'index.dat');
        $indexPath = $cipher.V3SegmentIndexService::INDEX_EXTENSION;
        unlink($indexPath);

        self::assertSame($plain, $this->readRange($cipher, 0, strlen($plain)));
        $decoded = json_decode((string) file_get_contents($indexPath), true);
        self::assertIsArray($decoded);
        self::assertSame(FileEncryptionService::V3_CIPHER_BODY_START_OFFSET, $decoded['cipher_offsets'][0]);
    }

    /**
     * @brief T9. The encrypt job writes CVF3, and the other three writers no longer call the CVF2 methods.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testT9WritersProduceCvf3(): void
    {
        $owner = 9;
        $uploadId = str_repeat('f', 32);
        $plain = str_repeat('x', 24);
        $this->writeChunkSession($owner, $uploadId, strlen($plain));
        $service = $this->makeEncryptJob(new FileEncryptionService(self::KEY));
        $created = $service->createFromUploadSession($owner, $uploadId, 100000);
        $done = $service->tick($owner, (string) $created['taskId']);
        self::assertSame('done', $done['status']);
        $metaPath = $this->dir.'/var/tasks/'.$owner.'/'.$created['taskId'].'.json';
        /** @var array<string, mixed> $meta */
        $meta = json_decode((string) file_get_contents($metaPath), true, 512, JSON_THROW_ON_ERROR);
        $cipher = (string) $meta['cipher_path'];
        self::assertSame('CVF3', (string) file_get_contents($cipher, false, null, 0, 4));

        $root = \dirname(__DIR__, 4);
        foreach ([
            'src/Controller/FilesController.php',
            'src/Service/File/ZipExtractService.php',
            'src/Service/File/SharedFileContentUpdateService.php',
        ] as $relative) {
            $source = (string) file_get_contents($root.'/'.$relative);
            self::assertStringContainsString('encryptPlainFileToV3Storage(', $source);
            self::assertStringNotContainsString('encryptPlainFileToV2Storage', $source);
        }
    }

    /**
     * @brief T10. The only openssl_encrypt in FileEncryptionService uses AES-256-GCM.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testT10OpensslEncryptIsGcm(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4).'/src/Service/File/FileEncryptionService.php');
        self::assertSame(1, preg_match_all('/openssl_encrypt\s*\((.*?)\);/s', $source, $calls));
        self::assertStringContainsString('self::CIPHER_V3', $calls[1][0]);
        self::assertStringNotContainsString('aes-256-cbc', $calls[1][0]);
        self::assertMatchesRegularExpression("/const CIPHER_V3 = 'aes-256-gcm';/", $source);
    }

    /**
     * @brief T11. CVF2 and v1 storage are refused; the probe still classifies them for purge.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testT11LegacyCvf2AndV1AreRefused(): void
    {
        $cipher = $this->dir.'/legacy.dat';
        file_put_contents($cipher, 'CVF2'.str_repeat("\0", 32));
        $blob = $this->sealV1('legacy-v1');
        file_put_contents($this->dir.'/legacy.v1', $blob);
        $probe = new LegacyStorageFormatProbe();
        self::assertTrue($probe->isPurgeCandidate($probe->classifyPath($cipher)));
        self::assertTrue($probe->isPurgeCandidate($probe->classifyPath($this->dir.'/legacy.v1')));

        try {
            $this->readStorage($cipher);
            self::fail('Expected legacy CVF2 refusal');
        } catch (RuntimeException $exception) {
            self::assertSame('file.encryption.legacy_cvf2_removed', $exception->getMessage());
        }

        try {
            $this->readStorage($this->dir.'/legacy.v1');
            self::fail('Expected legacy v1 refusal');
        } catch (RuntimeException $exception) {
            self::assertSame('file.encryption.legacy_format_removed', $exception->getMessage());
        }
    }

    /**
     * @brief T12. A 40-character key is rejected instead of being truncated.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testT12FortyCharacterKeyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FileEncryptionKey::parse(str_repeat('x', 40));
    }

    /**
     * @brief T13. Purging an expired done job drops the meta and keeps the delivered cipher and its index.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testT13DonePurgeKeepsCipher(): void
    {
        $owner = 9;
        $taskId = str_repeat('d', 32);
        $jobsDir = $this->dir.'/var/tasks/'.$owner;
        $sharedDir = $this->dir.'/var/shared/'.$owner;
        mkdir($jobsDir, 0777, true);
        mkdir($sharedDir, 0777, true);
        $cipher = $sharedDir.'/live.dat';
        file_put_contents($cipher, 'ciphertext');
        file_put_contents($cipher.'.cvf3idx', '{"version":1}');
        $metaPath = $jobsDir.'/'.$taskId.'.json';
        file_put_contents($metaPath, json_encode([
            'task_id' => $taskId,
            'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
            'status' => UploadEncryptJobService::STATUS_DONE,
            'cipher_path' => $cipher,
            'created_at' => time() - 200000,
            'finished_at' => time() - OpsRetention::TERMINAL_SECONDS - 10,
        ], JSON_THROW_ON_ERROR));

        $this->makeEncryptJob(null)->purgeExpiredForOwner($owner);

        self::assertFileDoesNotExist($metaPath);
        self::assertSame('ciphertext', (string) file_get_contents($cipher));
        self::assertSame('{"version":1}', (string) file_get_contents($cipher.'.cvf3idx'));
    }

    /**
     * @brief Encrypt a plaintext into the temp directory.
     * @param string $plaintext Plaintext bytes. An empty string writes the header only.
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
     * @brief Decrypt whatever storage format the path uses.
     * @param string $path Cipher or v1 blob path.
     * @return string Plaintext.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function readStorage(string $path): string
    {
        $output = fopen('php://temp', 'rb+');
        self::assertIsResource($output);
        try {
            $this->service->streamDecryptStorageToHandle($path, $output);
            rewind($output);
            $plain = stream_get_contents($output);

            return is_string($plain) ? $plain : '';
        } finally {
            fclose($output);
        }
    }

    /**
     * @brief Read a plaintext range into a string.
     * @param string $path Cipher path.
     * @param int $start Inclusive plaintext offset.
     * @param int $length Number of bytes.
     * @return string Plaintext slice.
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

            return is_string($plain) ? $plain : '';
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
        $outputPath = $this->dir.'/rejected-'.bin2hex(random_bytes(3)).'.bin';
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
     * @brief Flip one byte of a ciphertext file.
     * @param string $path Cipher path.
     * @param int $offset Absolute byte offset.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function flipCipherByte(string $path, int $offset): void
    {
        $raw = (string) file_get_contents($path);
        $raw[$offset] = chr(ord($raw[$offset]) ^ 0x01);
        file_put_contents($path, $raw);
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
        $offset = FileEncryptionService::V3_CIPHER_BODY_START_OFFSET;
        $length = strlen($raw);
        $index = 0;
        while ($offset < $length) {
            $ivLength = unpack('nvalue', substr($raw, $offset, 2));
            self::assertIsArray($ivLength);
            $offset += 2;
            $iv = substr($raw, $offset, (int) $ivLength['value']);
            self::assertSame($nonce.pack('N', $index), $iv);
            $seen[] = $iv;
            $offset += (int) $ivLength['value'];
            $cipherLength = unpack('Nvalue', substr($raw, $offset, 4));
            self::assertIsArray($cipherLength);
            $offset += 4 + (int) $cipherLength['value'];
            $tagLength = unpack('nvalue', substr($raw, $offset, 2));
            self::assertIsArray($tagLength);
            self::assertSame(16, (int) $tagLength['value']);
            $offset += 2 + (int) $tagLength['value'];
            ++$index;
        }
        self::assertSame($length, $offset);
        self::assertSame($seen, array_values(array_unique($seen)));
    }

    /**
     * @brief Seal a v1 blob: a random CBC IV concatenated with the ciphertext, then base64.
     * @param string $plaintext Plaintext bytes.
     * @return string Base64 blob accepted by FileEncryptionService::decrypt().
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function sealV1(string $plaintext): string
    {
        $key = FileEncryptionKey::parse(self::KEY);
        $iv = random_bytes(16);
        $cipherText = openssl_encrypt($plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if (!is_string($cipherText)) {
            self::fail('The v1 fixture could not be sealed.');
        }

        return base64_encode($iv.$cipherText);
    }

    /**
     * @brief Hash every file under the fixture directory.
     * @return array<string, string> Relative path to SHA-256.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function snapshot(): array
    {
        $hashes = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $hashes[substr($file->getPathname(), strlen($this->dir) + 1)] = hash_file('sha256', $file->getPathname());
        }
        ksort($hashes);

        return $hashes;
    }

    /**
     * @brief Relative paths of files whose first four bytes equal $magic.
     * @param string $magic Four-byte magic to match.
     * @return list<string>
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function filesStartingWith(string $magic): array
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $prefix = file_get_contents($file->getPathname(), false, null, 0, 4);
            if ($prefix === $magic) {
                $found[] = substr($file->getPathname(), strlen($this->dir) + 1);
            }
        }

        return $found;
    }

    /**
     * @brief Write a finished chunk-upload session under the temp project directory.
     * @param int $owner Owner id.
     * @param string $uploadId Upload session id.
     * @param int $bytes Plaintext size. The part is filled with the byte x.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function writeChunkSession(int $owner, string $uploadId, int $bytes): void
    {
        $dir = $this->dir.'/var/chunk_upload/'.$owner;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir.'/'.$uploadId.'.json', json_encode([
            'owner_user_id' => $owner,
            'expected_bytes' => $bytes,
            'received_bytes' => $bytes,
            'display_name' => 'clip.bin',
            'folder_retain_id' => 0,
            'created_at' => time(),
        ], JSON_THROW_ON_ERROR));
        file_put_contents($dir.'/'.$uploadId.'.part', str_repeat('x', $bytes));
    }

    /**
     * @brief Build an encrypt-job service rooted in the temp directory.
     * @param FileEncryptionService|null $encryption Real service for a write, or null for a purge that must not encrypt.
     * @return UploadEncryptJobService Job service.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function makeEncryptJob(?FileEncryptionService $encryption): UploadEncryptJobService
    {
        $folderTree = $this->createMock(FolderTreeService::class);
        $folderTree->method('resolveCurrentFolder')->willReturn(null);
        $sharedFileRepository = $this->createMock(SharedFileRepository::class);
        $folderRepository = $this->createMock(FolderRepository::class);
        $em = $this->createMock(EntityManagerInterface::class);
        $ancestor = new FolderAncestorService(
            $em,
            $this->createMock(FolderAncestorRepository::class),
            $folderRepository,
            $folderTree,
        );
        $pathMat = new FolderPathMaterializerService($em, $sharedFileRepository, $folderRepository, $ancestor);
        $disk = new ServerDiskSpaceService($this->dir);
        $user = $this->createMock(User::class);
        $user->method('getStorageQuotaBytes')->willReturn(null);
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('find')->willReturn($user);
        $quota = new UserStorageQuotaService(
            $this->createMock(SharedFileRepository::class),
            $userRepository,
        );
        $chunked = new ChunkedUploadService(
            $folderTree,
            $quota,
            $disk,
            new UploadDiagnosticLogger(new NullLogger(), $this->dir),
            $this->dir,
            4194304,
            chunkUploadOpsService: null,
        );

        return new UploadEncryptJobService(
            $this->createMock(EntityManagerInterface::class),
            $folderTree,
            $encryption ?? $this->createMock(FileEncryptionService::class),
            $quota,
            $pathMat,
            $disk,
            $chunked,
            new UploadDiagnosticLogger(new NullLogger(), $this->dir),
            new DatabaseConnectionGuardian(
                $this->createMock(ManagerRegistry::class),
                new NullLogger(),
            ),
            $this->dir,
        );
    }

    /**
     * @brief Delete a directory tree.
     * @param string $dir Root directory.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            if (is_dir($path)) {
                $this->rmTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
