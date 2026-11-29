<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Download;

use App\Entity\SharedFile;
use App\Service\Audit\DownloadDiagnosticLogger;
use App\Service\Download\DownloadResourceInterface;
use App\Service\Download\EncryptedRangeReader;
use App\Service\Download\FileDownloadResource;
use App\Service\Download\RangeStreamResponder;
use App\Service\File\FileEncryptionService;
use App\Service\File\V2SegmentIndexService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief RFC 9110 matrix for RangeStreamResponder and FileDownloadResource.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class RangeStreamResponderFileTest extends TestCase
{
    private const ENCRYPTION_KEY = 'rrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrr';

    /**
     * @brief Build a responder with a silent diagnostic logger.
     * @return RangeStreamResponder
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function responder(): RangeStreamResponder
    {
        $logger = $this->createMock(DownloadDiagnosticLogger::class);
        $logger->method('newDownloadId')->willReturn('dl-test');

        return new RangeStreamResponder($logger);
    }

    /**
     * @brief HEAD, full GET, partial GET, 416, 304 and 412 on one in-memory resource.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testRfcMatrixOnDownloadResource(): void
    {
        $resource = new MemoryBytesResource('abcdefghij', 'video/mp4');
        $responder = $this->responder();

        $head = $responder->respond(Request::create('/dl/file/1', 'HEAD'), $resource);
        self::assertSame(Response::HTTP_OK, $head->getStatusCode());
        self::assertSame('', $head->getContent());
        self::assertSame('10', $head->headers->get('Content-Length'));
        self::assertSame('bytes', $head->headers->get('Accept-Ranges'));
        self::assertSame('no', $head->headers->get('X-Accel-Buffering'));
        $cacheControl = (string) $head->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-transform', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('attachment', (string) $head->headers->get('Content-Disposition'));

        $full = $responder->respond(Request::create('/dl/file/1', 'GET'), $resource);
        self::assertSame(Response::HTTP_OK, $full->getStatusCode());
        self::assertSame('10', $full->headers->get('Content-Length'));
        self::assertSame('video/mp4', $full->headers->get('Content-Type'));

        $partialRequest = Request::create('/dl/file/1', 'GET');
        $partialRequest->headers->set('Range', 'bytes=0-3');
        $partial = $responder->respond($partialRequest, $resource, [], HeaderUtils::DISPOSITION_INLINE);
        self::assertSame(Response::HTTP_PARTIAL_CONTENT, $partial->getStatusCode());
        self::assertSame('bytes 0-3/10', $partial->headers->get('Content-Range'));
        self::assertSame('4', $partial->headers->get('Content-Length'));
        self::assertStringContainsString('inline', (string) $partial->headers->get('Content-Disposition'));

        $slice = '';
        $written = $resource->readRange(0, 4, static function (string $chunk) use (&$slice): void {
            $slice .= $chunk;
        });
        self::assertSame(4, $written);
        self::assertSame('abcd', $slice);

        $invalid = Request::create('/dl/file/1', 'GET');
        $invalid->headers->set('Range', 'bytes=50-60');
        $unsatisfiable = $responder->respond($invalid, $resource);
        self::assertSame(Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE, $unsatisfiable->getStatusCode());
        self::assertSame('bytes */10', $unsatisfiable->headers->get('Content-Range'));

        $notModified = Request::create('/dl/file/1', 'GET');
        $notModified->headers->set('If-None-Match', '"mem-etag"');
        $cached = $responder->respond($notModified, $resource);
        self::assertSame(Response::HTTP_NOT_MODIFIED, $cached->getStatusCode());
        self::assertFalse($cached->headers->has('Content-Disposition'));

        $precondition = Request::create('/dl/file/1', 'GET');
        $precondition->headers->set('If-Match', '"other"');
        self::assertSame(Response::HTTP_PRECONDITION_FAILED, $responder->respond($precondition, $resource)->getStatusCode());

        $staleRange = Request::create('/dl/file/1', 'GET');
        $staleRange->headers->set('Range', 'bytes=0-0');
        $staleRange->headers->set('If-Range', '"other"');
        $ignored = $responder->respond($staleRange, $resource);
        self::assertSame(Response::HTTP_OK, $ignored->getStatusCode());
        self::assertSame('10', $ignored->headers->get('Content-Length'));
    }

    /**
     * @brief A real CVF2 file answers 206 inline through FileDownloadResource.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testFileDownloadResourceServesPartialInlineRange(): void
    {
        $encryption = new FileEncryptionService(self::ENCRYPTION_KEY);
        $plain = tempnam(sys_get_temp_dir(), 'dl_plain_');
        $storage = tempnam(sys_get_temp_dir(), 'dl_enc_');
        self::assertIsString($plain);
        self::assertIsString($storage);
        $payload = str_repeat('Z', 2048);
        file_put_contents($plain, $payload);

        try {
            $encryption->encryptPlainFileToV2Storage($plain, $storage);
            $sharedFile = new SharedFile(1, $storage, 'private', str_repeat('a', 32), 'clip.mp4', strlen($payload));
            $reader = new EncryptedRangeReader($encryption, new V2SegmentIndexService($encryption));
            $resource = new FileDownloadResource($sharedFile, $reader, 'video/mp4');
            $request = Request::create('/dl/file/1', 'GET');
            $request->headers->set('Range', 'bytes=0-1023');
            $response = $this->responder()->respond($request, $resource, [], HeaderUtils::DISPOSITION_INLINE);

            self::assertSame(Response::HTTP_PARTIAL_CONTENT, $response->getStatusCode());
            self::assertSame('bytes 0-1023/2048', $response->headers->get('Content-Range'));
            self::assertSame('video/mp4', $response->headers->get('Content-Type'));
            self::assertStringContainsString('inline', (string) $response->headers->get('Content-Disposition'));

            $body = '';
            $resource->readRange(0, 1024, static function (string $chunk) use (&$body): void {
                $body .= $chunk;
            });
            self::assertSame(substr($payload, 0, 1024), $body);
        } finally {
            @unlink($plain);
            @unlink($storage);
            @unlink($storage.'.cvf2idx');
        }
    }

    /**
     * @brief The stream callback closes an active PHP session before writing bytes.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testStreamCallbackReleasesTheSessionLock(): void
    {
        $root = dirname(__DIR__, 4);
        $script = tempnam(sys_get_temp_dir(), 'dl-sess-');
        self::assertIsString($script);
        file_put_contents($script, <<<PHP
<?php
declare(strict_types=1);
require '{$root}/vendor/autoload.php';

use App\Service\Audit\DownloadDiagnosticLogger;
use App\Service\Download\DownloadResourceInterface;
use App\Service\Download\RangeStreamResponder;
use Symfony\Component\HttpFoundation\Request;

final class SilentDownloadLogger extends DownloadDiagnosticLogger
{
    public function __construct()
    {
    }

    public function newDownloadId(): string
    {
        return 'dl-test';
    }

    public function log(string \$downloadId, string \$phase, string \$status, array \$context = []): void
    {
    }
}

final class OneByteResource implements DownloadResourceInterface
{
    public function getSize(): int { return 1; }
    public function getStrongEtag(): string { return '"e"'; }
    public function getLastModified(): DateTimeImmutable { return new DateTimeImmutable('@0'); }
    public function getFileName(): string { return 'a.bin'; }
    public function getMimeType(): string { return 'application/octet-stream'; }
    public function supportsRanges(): bool { return true; }
    public function prepareForDelivery(): void {}
    public function readRange(int \$start, int \$length, callable \$sink): int
    {
        echo session_status() === PHP_SESSION_ACTIVE ? 'active' : 'closed';
        \$sink('Z');

        return 1;
    }
}

session_save_path(sys_get_temp_dir());
ini_set('session.use_cookies', '0');
session_id('dltestsession01');
session_start();
\$_SESSION['open'] = '1';
\$response = (new RangeStreamResponder(new SilentDownloadLogger()))->respond(Request::create('/dl/file/1', 'GET'), new OneByteResource());
\$response->sendContent();
PHP);
        $run = shell_exec('php '.escapeshellarg($script).' 2>/dev/null');
        @unlink($script);

        self::assertIsString($run);
        self::assertStringContainsString('closed', $run);
        self::assertStringNotContainsString('active', $run);
    }
}

/**
 * @brief In-memory download resource used to exercise the responder without storage.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class MemoryBytesResource implements DownloadResourceInterface
{
    /**
     * @brief Store plaintext bytes.
     * @param string $bytes Plaintext payload.
     * @param string $mimeType Content-Type.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function __construct(
        private readonly string $bytes,
        private readonly string $mimeType,
    ) {
    }

    public function getSize(): int
    {
        return strlen($this->bytes);
    }

    public function getStrongEtag(): string
    {
        return '"mem-etag"';
    }

    public function getLastModified(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-01-01 00:00:00 UTC');
    }

    public function getFileName(): string
    {
        return 'clip.mp4';
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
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
        $slice = substr($this->bytes, $start, $length);
        $sink($slice);

        return strlen($slice);
    }
}
