<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\Audit\DownloadDiagnosticLogger;
use App\Service\Download\DownloadResourceInterface;
use App\Service\Download\EncryptedRangeReader;
use App\Service\Download\RangeStreamResponder;
use App\Service\File\FileEncryptionService;
use App\Service\File\V2SegmentIndex;
use App\Service\File\V2SegmentIndexService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief Strict CVF2 sidecar validation and 64-bit offset seeks.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class V2SegmentIndexStrictTest extends TestCase
{
    private const ENCRYPTION_KEY = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const HUNDRED_GIB = 107374182400;

    /**
     * @brief Skip the suite when PHP cannot represent a 100 GiB offset.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    protected function setUp(): void
    {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped('CVF2 range delivery requires 64-bit PHP.');
        }
    }

    /**
     * @brief Resolve the last 4 MiB segment of a 100 GiB plaintext without allocating it.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testResolveCipherOffsetAtHundredGibBoundary(): void
    {
        $chunk = FileEncryptionService::PLAIN_CHUNK_BYTES;
        $count = V2SegmentIndex::expectedOffsetCount(self::HUNDRED_GIB, $chunk);
        self::assertSame(25600, $count);
        self::assertSame(25599, intdiv(self::HUNDRED_GIB - 1, $chunk));

        $offsets = [];
        for ($i = 0; $i < $count; ++$i) {
            $offsets[] = FileEncryptionService::V2_CIPHER_BODY_START_OFFSET + ($i * 1000);
        }
        $index = new V2SegmentIndex(V2SegmentIndexService::INDEX_VERSION, $chunk, self::HUNDRED_GIB, $offsets);

        self::assertSame($offsets[0], $index->resolveCipherOffset(0));
        self::assertSame($offsets[1], $index->resolveCipherOffset($chunk));
        self::assertSame($offsets[25599], $index->resolveCipherOffset(self::HUNDRED_GIB - 1));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('file.encryption.index_invalid');
        $index->resolveCipherOffset(self::HUNDRED_GIB);
    }

    /**
     * @brief Reject truncated JSON, a short offset list, and a decreasing offset.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testLoadIndexRejectsCorruptSidecars(): void
    {
        $dir = $this->makeDir('corrupt');
        $storage = $dir.'/storage.dat';
        file_put_contents($storage, 'CVF2');
        $service = new V2SegmentIndexService(new FileEncryptionService(self::ENCRYPTION_KEY));

        file_put_contents($storage.'.cvf2idx', '{');
        $this->assertCorrupt($service, $storage);

        $this->writeSidecar($storage, [
            'version' => 1,
            'plain_chunk_bytes' => FileEncryptionService::PLAIN_CHUNK_BYTES,
            'plain_total' => FileEncryptionService::PLAIN_CHUNK_BYTES * 2,
            'cipher_offsets' => [16],
        ]);
        $this->assertCorrupt($service, $storage);

        $this->writeSidecar($storage, [
            'version' => 1,
            'plain_chunk_bytes' => FileEncryptionService::PLAIN_CHUNK_BYTES,
            'plain_total' => FileEncryptionService::PLAIN_CHUNK_BYTES,
            'cipher_offsets' => [16, 10],
        ]);
        $this->assertCorrupt($service, $storage);

        $this->writeSidecar($storage, [
            'version' => 1,
            'plain_chunk_bytes' => 1024,
            'plain_total' => 1024,
            'cipher_offsets' => [16],
        ]);
        $this->assertCorrupt($service, $storage);

        @unlink($storage.'.cvf2idx');
        self::assertNull($service->loadIndex($storage));
    }

    /**
     * @brief A decreasing cipher offset is corrupt even when the segment count is correct.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testLoadIndexRejectsNonMonotonicOffsets(): void
    {
        $dir = $this->makeDir('monotonic');
        $storage = $dir.'/storage.dat';
        file_put_contents($storage, 'CVF2');
        $service = new V2SegmentIndexService(new FileEncryptionService(self::ENCRYPTION_KEY));
        $chunk = FileEncryptionService::PLAIN_CHUNK_BYTES;
        $this->writeSidecar($storage, [
            'version' => 1,
            'plain_chunk_bytes' => $chunk,
            'plain_total' => $chunk * 2,
            'cipher_offsets' => [1000, 16],
        ]);

        $this->assertCorrupt($service, $storage);
    }

    /**
     * @brief Round-trip a valid sidecar and refuse an inconsistent offset count on write.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testSaveIndexRoundTripAndRejectsBadCount(): void
    {
        $dir = $this->makeDir('roundtrip');
        $storage = $dir.'/storage.dat';
        file_put_contents($storage, 'CVF2');
        $service = new V2SegmentIndexService(new FileEncryptionService(self::ENCRYPTION_KEY));
        $plainTotal = (FileEncryptionService::PLAIN_CHUNK_BYTES * 2) + 10;

        $service->saveIndex($storage, $plainTotal, [16, 1000, 2000]);
        $loaded = $service->loadIndex($storage);
        self::assertInstanceOf(V2SegmentIndex::class, $loaded);
        self::assertSame($plainTotal, $loaded->plainTotal);
        self::assertSame([16, 1000, 2000], $loaded->cipherOffsets);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('file.encryption.index_corrupt');
        $service->saveIndex($storage, $plainTotal, [16, 1000]);
    }

    /**
     * @brief A missing sidecar fails the range read without scanning the ciphertext.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testMissingIndexDoesNotScanDuringRangeRead(): void
    {
        [$encryption, $storage, $plain] = $this->encryptSample('missing', 9000000);
        @unlink($storage.'.cvf2idx');
        $reader = new EncryptedRangeReader($encryption, new V2SegmentIndexService($encryption));

        try {
            $reader->readRange($storage, 6000000, 64, static function (string $chunk): void {
            });
            self::fail('Expected a missing index.');
        } catch (\RuntimeException $e) {
            self::assertSame('download.index_missing', $e->getMessage());
        }
        self::assertSame(0, $encryption->scans);

        self::assertSame('built', (new V2SegmentIndexService($encryption))->buildIndex($storage, false));
        self::assertSame(1, $encryption->scans);

        $got = '';
        $written = $reader->readRange($storage, 6000000, 64, static function (string $chunk) use (&$got): void {
            $got .= $chunk;
        });
        self::assertSame(64, $written);
        self::assertSame(substr($plain, 6000000, 64), $got);
        self::assertSame(1, $encryption->scans);
    }

    /**
     * @brief A corrupt sidecar is not scanned until the offline rebuild command path runs.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testCorruptIndexIsRebuiltOnlyByBuildIndex(): void
    {
        [$encryption, $storage] = $this->encryptSample('rebuild', 9000000);
        file_put_contents($storage.'.cvf2idx', '{');
        $service = new V2SegmentIndexService($encryption);
        $reader = new EncryptedRangeReader($encryption, $service);

        try {
            $reader->ensureIndex($storage, 9000000);
            self::fail('Expected a corrupt index.');
        } catch (\RuntimeException $e) {
            self::assertSame('download.index_corrupt', $e->getMessage());
        }
        self::assertSame(0, $encryption->scans);
        self::assertSame('rebuilt', $service->buildIndex($storage, true));
        self::assertSame(0, $encryption->scans);
        self::assertSame('rebuilt', $service->buildIndex($storage, false));
        self::assertSame(1, $encryption->scans);
        $reader->ensureIndex($storage, 9000000);
    }

    /**
     * @brief Delivery returns 503 before a body when the resource index is missing.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testResponderReturns503WhenIndexIsMissing(): void
    {
        $logger = $this->createMock(DownloadDiagnosticLogger::class);
        $logger->expects(self::once())->method('log')->with(
            'dl-test',
            'index_missing',
            'error',
            self::callback(static function (array $context): bool {
                return ($context['errorCode'] ?? '') === 'download.index_missing'
                    && ($context['httpStatus'] ?? 0) === Response::HTTP_SERVICE_UNAVAILABLE;
            }),
        );
        $responder = new RangeStreamResponder($logger);
        $response = $responder->respond(
            Request::create('/dl/file/1', 'GET'),
            new IndexFailureResource('download.index_missing'),
            ['downloadId' => 'dl-test'],
        );

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertSame('', $response->getContent());
    }

    /**
     * @brief The range reader no longer carries the 1 GiB lazy-build switch.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testHttpReaderHasNoLazyIndexCap(): void
    {
        $root = dirname(__DIR__, 4);
        $source = (string) file_get_contents($root.'/src/Service/Download/EncryptedRangeReader.php');
        self::assertStringNotContainsString('lazyIndexMaxBytes', $source);
        self::assertStringNotContainsString('streamDecryptStorageRangeToHandle', $source);
        $services = (string) file_get_contents($root.'/config/services.yaml');
        self::assertStringNotContainsString('APP_DOWNLOAD_LAZY_INDEX_MAX_BYTES', $services);
        $command = (string) file_get_contents($root.'/src/Command/BuildV2SegmentIndexCommand.php');
        self::assertStringContainsString("'id'", $command);
    }

    /**
     * @brief Assert loadIndex rejects one sidecar.
     * @param V2SegmentIndexService $service Index service.
     * @param string $storagePath Cipher path.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function assertCorrupt(V2SegmentIndexService $service, string $storagePath): void
    {
        try {
            $service->loadIndex($storagePath);
            self::fail('Expected a corrupt sidecar.');
        } catch (\RuntimeException $e) {
            self::assertSame('file.encryption.index_corrupt', $e->getMessage());
        }
    }

    /**
     * @brief Encrypt a repetitive plaintext sample and count offline index scans.
     * @param string $name Directory suffix.
     * @param int $size Plaintext size.
     * @return array{0: ScanCountingEncryption, 1: string, 2: string}
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function encryptSample(string $name, int $size): array
    {
        $dir = $this->makeDir($name);
        $plain = str_repeat('Q', $size);
        $plainPath = $dir.'/plain.bin';
        $storage = $dir.'/storage.dat';
        file_put_contents($plainPath, $plain);
        $encryption = new ScanCountingEncryption(self::ENCRYPTION_KEY);
        $encryption->encryptPlainFileToV2Storage($plainPath, $storage);

        return [$encryption, $storage, $plain];
    }

    /**
     * @brief Create a temporary directory.
     * @param string $name Suffix.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeDir(string $name): string
    {
        $dir = sys_get_temp_dir().'/cvf2-idx-'.$name.'-'.bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);

        return $dir;
    }

    /**
     * @brief Write a JSON sidecar next to a cipher path.
     * @param string $storagePath Cipher path.
     * @param array<string, mixed> $payload JSON object.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function writeSidecar(string $storagePath, array $payload): void
    {
        file_put_contents($storagePath.'.cvf2idx', json_encode($payload, JSON_THROW_ON_ERROR));
    }
}

/**
 * @brief Encryption double that counts ciphertext scans.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class ScanCountingEncryption extends FileEncryptionService
{
    public int $scans = 0;

    /**
     * @brief Count calls to the linear segment scan.
     * @param string $storagePath Encrypted storage path.
     * @return array{plain_total: int, cipher_offsets: array<int, int>}
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function scanV2CipherOffsets(string $storagePath): array
    {
        ++$this->scans;

        return parent::scanV2CipherOffsets($storagePath);
    }
}

/**
 * @brief Download resource that fails index preparation.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class IndexFailureResource implements DownloadResourceInterface
{
    /**
     * @brief Construct a resource that fails with a fixed error code.
     * @param string $errorCode Runtime exception message.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function __construct(private readonly string $errorCode)
    {
    }

    public function getSize(): int
    {
        return 1;
    }

    public function getStrongEtag(): string
    {
        return '"x"';
    }

    public function getLastModified(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-01-01T00:00:00Z');
    }

    public function getFileName(): string
    {
        return 'a.bin';
    }

    public function getMimeType(): string
    {
        return 'application/octet-stream';
    }

    public function supportsRanges(): bool
    {
        return true;
    }

    public function prepareForDelivery(): void
    {
        throw new \RuntimeException($this->errorCode);
    }

    public function readRange(int $start, int $length, callable $sink): int
    {
        return 0;
    }
}
