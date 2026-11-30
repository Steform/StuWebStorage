<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Download;

use App\Service\Audit\DownloadDiagnosticLogger;
use App\Service\Download\DownloadResourceInterface;
use App\Service\Download\EncryptedRangeReader;
use App\Service\Download\RangeStreamResponder;
use App\Service\File\FileEncryptionService;
use App\Service\File\V2SegmentIndexService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief Client disconnect stops CVF2 decryption before the rest of the file is read.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class DownloadClientAbortTest extends TestCase
{
    private const ENCRYPTION_KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /**
     * @brief The first output piece aborts the reader; later segments are not decrypted.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testAbortDuringFirstPieceStopsBeforeTheNextSegment(): void
    {
        $encryption = new FileEncryptionService(self::ENCRYPTION_KEY);
        $plain = tempnam(sys_get_temp_dir(), 'abort_plain_');
        $storage = tempnam(sys_get_temp_dir(), 'abort_enc_');
        self::assertIsString($plain);
        self::assertIsString($storage);
        $size = (FileEncryptionService::PLAIN_CHUNK_BYTES * 2) + 1;
        $handle = fopen($plain, 'wb');
        self::assertIsResource($handle);
        $left = $size;
        while ($left > 0) {
            $piece = str_repeat('A', min(1048576, $left));
            fwrite($handle, $piece);
            $left -= strlen($piece);
        }
        fclose($handle);

        try {
            $encryption->encryptPlainFileToV2Storage($plain, $storage);
            $reader = new EncryptedRangeReader($encryption, new V2SegmentIndexService($encryption));
            $calls = 0;
            $bytes = 0;
            $beforePeak = memory_get_peak_usage(true);

            try {
                $reader->readRange($storage, 0, $size, function (string $chunk) use (&$calls, &$bytes): bool {
                    ++$calls;
                    $bytes += strlen($chunk);

                    return false;
                });
                self::fail('Expected download.client_aborted');
            } catch (\RuntimeException $e) {
                self::assertSame('download.client_aborted', $e->getMessage());
            }

            self::assertSame(1, $calls);
            self::assertGreaterThan(0, $bytes);
            self::assertLessThanOrEqual(65536, $bytes);
            self::assertLessThan($size, $bytes);
            self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $beforePeak);
            self::assertLessThan(32 * 1024 * 1024, memory_get_usage(true));
        } finally {
            @unlink($plain);
            @unlink($storage);
            @unlink($storage.'.cvf2idx');
        }
    }

    /**
     * @brief Download responses tell a reverse proxy not to buffer the body.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testResponderDisablesProxyBuffering(): void
    {
        $logger = $this->createMock(DownloadDiagnosticLogger::class);
        $logger->method('newDownloadId')->willReturn('dl-abort');
        $response = (new RangeStreamResponder($logger))->respond(
            Request::create('/dl/file/1', 'GET'),
            new AbortingDownloadResource(),
        );

        self::assertSame('no', $response->headers->get('X-Accel-Buffering'));
        $cacheControl = (string) $response->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-transform', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertSame('bytes', $response->headers->get('Accept-Ranges'));
        self::assertSame('4', $response->headers->get('Content-Length'));
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }
}

/**
 * @brief Resource that accepts one byte and then reports a client abort.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class AbortingDownloadResource implements DownloadResourceInterface
{
    public function getSize(): int
    {
        return 4;
    }

    public function getStrongEtag(): string
    {
        return '"abort-etag"';
    }

    public function getLastModified(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@0');
    }

    public function getFileName(): string
    {
        return 'abort.bin';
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
    }

    public function readRange(int $start, int $length, callable $sink): int
    {
        $sink('A');
        throw new \RuntimeException('download.client_aborted');
    }
}
