<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use App\Controller\DownloadDeliveryController;
use App\Entity\PublicDownloadChallenge;
use App\Entity\SharedFile;
use App\Repository\DownloadArchiveRepository;
use App\Repository\DownloadDiagnosticEventRepository;
use App\Repository\DownloadTransferLeaseRepository;
use App\Repository\FolderShareGrantRepository;
use App\Repository\ShareGrantRepository;
use App\Repository\SharedFileRepository;
use App\Repository\UserRepository;
use App\Service\Download\DownloadGrantService;
use App\Service\Download\DownloadResourceInterface;
use App\Service\Download\DownloadTransferLeaseService;
use App\Service\Download\EncryptedRangeReader;
use App\Service\Download\FileDownloadResource;
use App\Service\Download\RangeStreamResponder;
use App\Service\File\FileEncryptionService;
use App\Service\Share\FolderShareAuthorizationService;
use App\Service\Share\PublicDownloadTotpService;
use App\Service\Share\PublicLandingAccessService;
use App\Tests\Unit\Service\Audit\CapturingDiagnosticLogger;
use DateInterval;
use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief Range, resume, lease and memory bounds of the single download engine.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class DownloadEngineRangeMatrixTest extends TestCase
{
    private const KEY = 'cccccccccccccccccccccccccccccccc';

    private const TWELVE_MIB = 12582912;

    private const SIXTY_FOUR_MIB = 67108864;

    /**
     * @brief HEAD, 200, 206 at both ends and the middle, 304, 412, 416, then a resume.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testTwelveMegabyteFileCoversRangeMatrixAndResume(): void
    {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped('CVF3 ranges require 64-bit PHP.');
        }

        $dir = $this->makeDir('matrix');
        try {
            $plainPath = $dir.'/plain.bin';
            $cipherPath = $dir.'/cipher.dat';
            $sha = $this->writeCyclicPlain($plainPath, self::TWELVE_MIB);
            $encryption = new FileEncryptionService(self::KEY);
            $encryption->encryptPlainFileToV3Storage($plainPath, $cipherPath);
            $reader = new EncryptedRangeReader($encryption);
            $shared = new SharedFile(1, $cipherPath, 'private', str_repeat('a', 16), 'sample.bin', self::TWELVE_MIB);
            $this->setId($shared, 77);
            $resource = new FileDownloadResource($shared, $reader);
            $logger = $this->logger();
            $responder = new RangeStreamResponder($logger);
            $size = self::TWELVE_MIB;

            $head = $responder->respond(Request::create('/dl/file/77', 'HEAD'), $resource);
            self::assertSame(Response::HTTP_OK, $head->getStatusCode());
            self::assertSame('', $head->getContent());
            self::assertSame((string) $size, $head->headers->get('Content-Length'));
            self::assertSame('bytes', $head->headers->get('Accept-Ranges'));

            $full = $responder->respond(Request::create('/dl/file/77', 'GET'), $resource);
            self::assertSame(Response::HTTP_OK, $full->getStatusCode());
            self::assertSame((string) $size, $full->headers->get('Content-Length'));

            $windows = [
                [0, 4095],
                [4194304, 4198399],
                [$size - 100, $size - 1],
            ];
            foreach ($windows as [$start, $end]) {
                $request = Request::create('/dl/file/77', 'GET');
                $request->headers->set('Range', 'bytes='.$start.'-'.$end);
                $partial = $responder->respond($request, $resource);
                self::assertSame(Response::HTTP_PARTIAL_CONTENT, $partial->getStatusCode());
                self::assertSame('bytes '.$start.'-'.$end.'/'.$size, $partial->headers->get('Content-Range'));
                $body = $this->readPlain($reader, $cipherPath, $start, $end - $start + 1);
                self::assertSame($this->cyclicSlice($start, $end - $start + 1), $body);
            }

            $hashed = hash_init('sha256');
            $written = $reader->readRange($cipherPath, 0, $size, static function (string $chunk) use ($hashed): void {
                hash_update($hashed, $chunk);
            });
            self::assertSame($size, $written);
            self::assertSame($sha, hash_final($hashed));

            $notModified = Request::create('/dl/file/77', 'GET');
            $notModified->headers->set('If-None-Match', $resource->getStrongEtag());
            self::assertSame(Response::HTTP_NOT_MODIFIED, $responder->respond($notModified, $resource)->getStatusCode());

            $precondition = Request::create('/dl/file/77', 'GET');
            $precondition->headers->set('If-Match', '"other-etag"');
            self::assertSame(Response::HTTP_PRECONDITION_FAILED, $responder->respond($precondition, $resource)->getStatusCode());

            $beyond = Request::create('/dl/file/77', 'GET');
            $beyond->headers->set('Range', 'bytes='.$size.'-'.$size);
            $unsatisfiable = $responder->respond($beyond, $resource);
            self::assertSame(Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE, $unsatisfiable->getStatusCode());
            self::assertSame('bytes */'.$size, $unsatisfiable->headers->get('Content-Range'));

            $copy = $dir.'/copy.dat';
            copy($cipherPath, $copy);
            self::assertFileDoesNotExist($copy.'.cvf3idx');
            $copyFile = new SharedFile(1, $copy, 'private', str_repeat('b', 16), 'copy.bin', $size);
            $rebuilt = $responder->respond(Request::create('/dl/file/78', 'GET'), new FileDownloadResource($copyFile, $reader));
            self::assertSame(Response::HTTP_OK, $rebuilt->getStatusCode());
            self::assertSame((string) $size, $rebuilt->headers->get('Content-Length'));
            self::assertFileExists($copy.'.cvf3idx');

            $stopAfter = 100000;
            $probe = $this->runAbortProbe($cipherPath, $stopAfter, $size, 'jti-resume-12m');
            self::assertSame('stream_abort', $probe['phase']);
            self::assertSame('jti-resume-12m', $probe['jti']);
            self::assertGreaterThan(0, $probe['bytesSent']);
            self::assertLessThanOrEqual($stopAfter + FileEncryptionService::PLAIN_CHUNK_BYTES, $probe['bytesSent']);
            self::assertNotSame($size, $probe['bytesSent']);
            self::assertSame($probe['bytesSent'], strlen($probe['body']));
            self::assertSame($this->cyclicSlice(0, $probe['bytesSent']), $probe['body']);

            $resumeStart = $probe['bytesSent'];
            $resume = Request::create('/dl/file/77', 'GET');
            $resume->headers->set('Range', 'bytes='.$resumeStart.'-');
            $resumeResponse = $responder->respond($resume, $resource, [
                'downloadId' => 'dl-resume',
                'extra' => ['jti' => 'jti-resume-12m'],
            ]);
            self::assertSame(Response::HTTP_PARTIAL_CONTENT, $resumeResponse->getStatusCode());
            self::assertSame('bytes '.$resumeStart.'-'.($size - 1).'/'.$size, $resumeResponse->headers->get('Content-Range'));

            $tail = $this->readPlain($reader, $cipherPath, $resumeStart, $size - $resumeStart);
            self::assertSame($sha, hash('sha256', $probe['body'].$tail));

            $rangeLog = null;
            foreach ($logger->events as $event) {
                if ($event['downloadId'] === 'dl-resume' && $event['phase'] === 'stream_range') {
                    $rangeLog = $event;
                }
            }
            self::assertIsArray($rangeLog);
            self::assertSame('jti-resume-12m', $rangeLog['context']['extra']['jti'] ?? null);
            self::assertSame($resumeStart, $rangeLog['context']['extra']['range_start'] ?? null);
            self::assertSame(1, $rangeLog['context']['extra']['is_resume'] ?? null);
        } finally {
            $this->removeDir($dir);
        }
    }

    /**
     * @brief Streaming a 64 MiB ciphertext does not grow memory by 32 MiB.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testSixtyFourMegabyteReadRangeStaysUnder32MiB(): void
    {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped('CVF3 ranges require 64-bit PHP.');
        }

        $dir = $this->makeDir('peak');
        try {
            $plainPath = $dir.'/plain.bin';
            $cipherPath = $dir.'/cipher.dat';
            $this->writeCyclicPlain($plainPath, self::SIXTY_FOUR_MIB);
            $encryption = new FileEncryptionService(self::KEY);
            $encryption->encryptPlainFileToV3Storage($plainPath, $cipherPath);
            $reader = new EncryptedRangeReader($encryption);

            memory_reset_peak_usage();
            $before = memory_get_usage(true);
            $written = $reader->readRange($cipherPath, 0, self::SIXTY_FOUR_MIB, static function (string $chunk): void {
            });
            $peak = memory_get_peak_usage(true);
            self::assertSame(self::SIXTY_FOUR_MIB, $written);
            self::assertLessThan(33_554_432, $peak - $before);
        } finally {
            $this->removeDir($dir);
        }
    }

    /**
     * @brief An idle lease returns 403; a new grant serves the same range with 206.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testIdleLeaseThenFreshGrantServesTheSameRange(): void
    {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped('CVF3 ranges require 64-bit PHP.');
        }

        $dir = $this->makeDir('lease');
        try {
            $plainPath = $dir.'/plain.bin';
            $cipherPath = $dir.'/cipher.dat';
            $this->writeCyclicPlain($plainPath, 4096);
            $encryption = new FileEncryptionService(self::KEY);
            $encryption->encryptPlainFileToV3Storage($plainPath, $cipherPath);
            $shared = new SharedFile(1, $cipherPath, 'public', 'pub-token', 'note.txt', 4096);
            $this->setId($shared, 15);
            $reader = new EncryptedRangeReader($encryption);
            $etag = (new FileDownloadResource($shared, $reader))->getStrongEtag();

            $issuedAt = 1_700_000_000;
            $grants = new DownloadGrantService('matrix-secret', 604800, 7776000);
            $grants->pinClock($issuedAt);
            $store = [];
            $leases = new DownloadTransferLeaseService($this->leaseRepository($store), 604800);
            $controller = $this->controller($grants, $leases, $reader, $shared, $this->logger());

            $token = $grants->mint(
                DownloadGrantService::KIND_PUBLIC_FILE,
                '15',
                DownloadGrantService::ACTOR_PUBLIC_CHALLENGE,
                '4',
                $etag,
            );
            $parsed = $grants->parse($token);
            self::assertIsArray($parsed);
            $first = Request::create('/dl/file/15', 'GET', ['g' => $token]);
            $first->headers->set('Range', 'bytes=10-19');
            $ok = $controller->deliverFile($first, 15);
            self::assertSame(Response::HTTP_PARTIAL_CONTENT, $ok->getStatusCode());
            self::assertSame('bytes 10-19/4096', $ok->headers->get('Content-Range'));

            $holder = null;
            foreach ($ok->headers->getCookies() as $cookie) {
                if ($cookie->getName() === 'DLHOLD') {
                    $holder = $cookie->getValue();
                }
            }
            self::assertIsString($holder);
            $second = Request::create('/dl/file/15', 'GET', ['g' => $token]);
            $second->cookies->set('DLHOLD', $holder);
            $second->headers->set('Range', 'bytes=20-29');
            $secondOk = $controller->deliverFile($second, 15);
            self::assertSame(Response::HTTP_PARTIAL_CONTENT, $secondOk->getStatusCode());
            self::assertSame('bytes 20-29/4096', $secondOk->headers->get('Content-Range'));

            $store[$parsed['jti']]->slide(
                new DateTimeImmutable('@'.$issuedAt),
                new DateTimeImmutable('@'.($issuedAt + 60)),
            );
            $grants->pinClock($issuedAt + 61);
            $denied = $controller->deliverFile(Request::create('/dl/file/15', 'GET', ['g' => $token]), 15);
            self::assertSame(Response::HTTP_FORBIDDEN, $denied->getStatusCode());
            self::assertStringContainsString('grant_idle_expired', (string) $denied->getContent());

            $fresh = $grants->mint(
                DownloadGrantService::KIND_PUBLIC_FILE,
                '15',
                DownloadGrantService::ACTOR_PUBLIC_CHALLENGE,
                '4',
                $etag,
            );
            $again = Request::create('/dl/file/15', 'GET', ['g' => $fresh]);
            $again->headers->set('Range', 'bytes=10-19');
            $resumed = $controller->deliverFile($again, 15);
            self::assertSame(Response::HTTP_PARTIAL_CONTENT, $resumed->getStatusCode());
            self::assertSame('bytes 10-19/4096', $resumed->headers->get('Content-Range'));
            self::assertSame($this->cyclicSlice(10, 10), $this->readPlain($reader, $cipherPath, 10, 10));
        } finally {
            $this->removeDir($dir);
        }
    }

    /**
     * @brief Run one aborted HTTP body outside PHPUnit's output buffers.
     * @param string $cipherPath CVF2 path.
     * @param int $stopAfter Plaintext bytes after which the client leaves.
     * @param int $size Plaintext size.
     * @param string $jti Correlation id.
     * @return array{phase: string, jti: string, bytesSent: int, body: string}
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function runAbortProbe(string $cipherPath, int $stopAfter, int $size, string $jti): array
    {
        $dir = dirname($cipherPath);
        $resultPath = $dir.'/abort.json';
        $script = $dir.'/abort-probe.php';
        $root = dirname(__DIR__, 3);
        $class = self::class;
        file_put_contents($script, <<<PHP
<?php
declare(strict_types=1);
require '{$root}/vendor/autoload.php';
require '{$root}/tests/Functional/Files/DownloadEngineRangeMatrixTest.php';
{$class}::executeAbortProbe();
PHP);
        $process = proc_open(
            [PHP_BINARY, $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            [
                'DL110_CIPHER' => $cipherPath,
                'DL110_KEY' => self::KEY,
                'DL110_STOP' => (string) $stopAfter,
                'DL110_SIZE' => (string) $size,
                'DL110_JTI' => $jti,
                'DL110_RESULT' => $resultPath,
            ],
        );
        self::assertIsResource($process);
        $body = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        self::assertSame(0, $code, (string) $stderr);
        $decoded = json_decode((string) file_get_contents($resultPath), true);
        self::assertIsArray($decoded);
        $decoded['body'] = (string) $body;

        return $decoded;
    }

    /**
     * @brief Child entry point: abort a real CVF2 stream and record bytesSent.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public static function executeAbortProbe(): void
    {
        $cipher = (string) getenv('DL110_CIPHER');
        $key = (string) getenv('DL110_KEY');
        $stop = (int) getenv('DL110_STOP');
        $size = (int) getenv('DL110_SIZE');
        $jti = (string) getenv('DL110_JTI');
        $result = (string) getenv('DL110_RESULT');
        $encryption = new FileEncryptionService($key);
        $reader = new EncryptedRangeReader($encryption);
        $shared = new SharedFile(1, $cipher, 'private', str_repeat('c', 16), 'sample.bin', $size);
        $logger = new CapturingDiagnosticLogger(new DownloadDiagnosticEventRepository(new ProbeManagerRegistry()), 'probe');
        $responder = new RangeStreamResponder($logger);
        $response = $responder->respond(
            Request::create('/dl/file/77', 'GET'),
            new AbortingFileResource(new FileDownloadResource($shared, $reader), $stop),
            ['downloadId' => 'dl-abort', 'extra' => ['jti' => $jti, 'resource_kind' => 'file']],
        );
        $callback = $response->getCallback();
        if ($callback instanceof \Closure) {
            $callback();
        }
        $abort = null;
        foreach ($logger->events as $event) {
            if ($event['phase'] === 'stream_abort') {
                $abort = $event;
            }
        }
        if (!is_array($abort)) {
            fwrite(STDERR, "stream_abort was not recorded\n");
            exit(1);
        }
        file_put_contents($result, json_encode([
            'phase' => $abort['phase'],
            'jti' => $abort['context']['extra']['jti'] ?? '',
            'bytesSent' => (int) ($abort['context']['bytesSent'] ?? -1),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param DownloadGrantService $grants Grant service.
     * @param DownloadTransferLeaseService $leases Lease service.
     * @param EncryptedRangeReader $reader Range reader.
     * @param SharedFile $shared Shared file served by the controller.
     * @param CapturingDiagnosticLogger $logger Diagnostic logger.
     * @return DownloadDeliveryController
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function controller(
        DownloadGrantService $grants,
        DownloadTransferLeaseService $leases,
        EncryptedRangeReader $reader,
        SharedFile $shared,
        CapturingDiagnosticLogger $logger,
    ): DownloadDeliveryController {
        $files = $this->createMock(SharedFileRepository::class);
        $files->method('find')->willReturn($shared);
        $challenge = new PublicDownloadChallenge(
            'pub-token',
            'friend@example.com',
            '123456',
            (new DateTimeImmutable())->add(new DateInterval('PT10M')),
        );
        $this->setId($challenge, 4);
        $challenge->markEmailChallengeVerified();
        $totp = $this->createMock(PublicDownloadTotpService::class);
        $totp->method('findChallengeById')->willReturn($challenge);

        return new DownloadDeliveryController(
            $grants,
            $leases,
            new RangeStreamResponder($logger),
            $reader,
            $files,
            $this->createMock(DownloadArchiveRepository::class),
            new FolderShareAuthorizationService(
                $this->createMock(ShareGrantRepository::class),
                $this->createMock(FolderShareGrantRepository::class),
            ),
            $this->createMock(UserRepository::class),
            $totp,
            new PublicLandingAccessService(),
            $logger,
        );
    }

    /**
     * @param array<string, \App\Entity\DownloadTransferLease> $store Lease rows.
     * @return DownloadTransferLeaseRepository
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function leaseRepository(array &$store): DownloadTransferLeaseRepository
    {
        $repository = $this->createMock(DownloadTransferLeaseRepository::class);
        $repository->method('findOneByJti')->willReturnCallback(
            static function (string $jti) use (&$store): ?\App\Entity\DownloadTransferLease {
                return $store[$jti] ?? null;
            },
        );
        $repository->method('save')->willReturnCallback(
            static function (\App\Entity\DownloadTransferLease $lease) use (&$store): void {
                $store[$lease->getJti()] = $lease;
            },
        );

        return $repository;
    }

    /**
     * @return CapturingDiagnosticLogger
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function logger(): CapturingDiagnosticLogger
    {
        return new CapturingDiagnosticLogger(
            new DownloadDiagnosticEventRepository($this->createMock(ManagerRegistry::class)),
            'matrix-secret',
        );
    }

    /**
     * @param EncryptedRangeReader $reader Range reader.
     * @param string $cipherPath CVF2 path.
     * @param int $start Inclusive plaintext offset.
     * @param int $length Byte count.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function readPlain(EncryptedRangeReader $reader, string $cipherPath, int $start, int $length): string
    {
        $body = '';
        $reader->readRange($cipherPath, $start, $length, static function (string $chunk) use (&$body): void {
            $body .= $chunk;
        });

        return $body;
    }

    /**
     * @param string $path Destination plaintext path.
     * @param int $size Byte count.
     * @return string SHA-256 of the plaintext.
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function writeCyclicPlain(string $path, int $size): string
    {
        $handle = fopen($path, 'wb');
        self::assertIsResource($handle);
        $hash = hash_init('sha256');
        $block = str_repeat('ABCDEFGHIJKLMNOPQRSTUVWXYZ', 4096);
        $left = $size;
        while ($left > 0) {
            $piece = substr($block, 0, min(strlen($block), $left));
            fwrite($handle, $piece);
            hash_update($hash, $piece);
            $left -= strlen($piece);
        }
        fclose($handle);

        return hash_final($hash);
    }

    /**
     * @param int $start Inclusive offset.
     * @param int $length Byte count.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function cyclicSlice(int $start, int $length): string
    {
        $cycle = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $slice = '';
        for ($i = 0; $i < $length; ++$i) {
            $slice .= $cycle[($start + $i) % 26];
        }

        return $slice;
    }

    /**
     * @param string $name Directory suffix.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeDir(string $name): string
    {
        $dir = sys_get_temp_dir().'/dl110-'.$name.'-'.bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);

        return $dir;
    }

    /**
     * @param string $dir Directory to remove.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function removeDir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * @param object $object Entity.
     * @param int $id Identifier.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function setId(object $object, int $id): void
    {
        $property = new ReflectionProperty($object, 'id');
        $property->setValue($object, $id);
    }
}

/**
 * @brief File resource that leaves after a plaintext budget, once those bytes were echoed.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class AbortingFileResource implements DownloadResourceInterface
{
    /**
     * @brief Wrap a file resource with a plaintext budget.
     * @param FileDownloadResource $inner Real CVF2 resource.
     * @param int $stopAfter Plaintext bytes to echo before aborting.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function __construct(
        private readonly FileDownloadResource $inner,
        private readonly int $stopAfter,
    ) {
    }

    /**
     * @brief Plaintext size of the wrapped file.
     * @return int
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getSize(): int
    {
        return $this->inner->getSize();
    }

    /**
     * @brief Strong ETag of the wrapped file.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getStrongEtag(): string
    {
        return $this->inner->getStrongEtag();
    }

    /**
     * @brief Last-Modified instant of the wrapped file.
     * @return \DateTimeImmutable
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getLastModified(): \DateTimeImmutable
    {
        return $this->inner->getLastModified();
    }

    /**
     * @brief Download file name of the wrapped file.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getFileName(): string
    {
        return $this->inner->getFileName();
    }

    /**
     * @brief MIME type of the wrapped file.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getMimeType(): string
    {
        return $this->inner->getMimeType();
    }

    /**
     * @brief Whether the wrapped file accepts Range.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function supportsRanges(): bool
    {
        return $this->inner->supportsRanges();
    }

    /**
     * @brief Prepare the wrapped CVF2 for delivery.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function prepareForDelivery(): void
    {
        $this->inner->prepareForDelivery();
    }

    /**
     * @brief Echo plaintext until the budget is reached, then abort.
     * @param int $start Inclusive plaintext offset.
     * @param int $length Requested byte count.
     * @param callable(string): void $sink Chunk consumer.
     * @return int Bytes accepted before the abort.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function readRange(int $start, int $length, callable $sink): int
    {
        $sent = 0;

        return $this->inner->readRange($start, $length, function (string $chunk) use ($sink, &$sent): void {
            $sink($chunk);
            $sent += strlen($chunk);
            if ($sent >= $this->stopAfter) {
                throw new \RuntimeException('download.client_aborted');
            }
        });
    }
}
