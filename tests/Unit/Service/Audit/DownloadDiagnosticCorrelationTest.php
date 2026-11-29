<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Audit;

use App\Repository\DownloadDiagnosticEventRepository;
use App\Service\Download\DownloadGrantService;
use App\Service\Download\DownloadResourceInterface;
use App\Service\Download\RangeStreamResponder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @brief One grant jti correlates grant_issued with every Range request of the same transfer.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class DownloadDiagnosticCorrelationTest extends TestCase
{
    /**
     * @brief grant_issued, stream_start, stream_range, stream_abort and stream_failed share extra.jti.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testJtiLinksGrantAndStreamEvents(): void
    {
        $logger = $this->logger();
        $grants = new DownloadGrantService('diag-secret', 604800, 7776000, $logger);
        $token = $grants->mint(DownloadGrantService::KIND_PUBLIC_ARCHIVE, str_repeat('a', 32), DownloadGrantService::ACTOR_PUBLIC_CHALLENGE, '4', '"etag"');
        $parsed = $grants->parse($token);
        self::assertIsArray($parsed);
        $jti = $parsed['jti'];

        $responder = new RangeStreamResponder($logger);
        $context = [
            'downloadId' => 'dl-start',
            'extra' => ['jti' => $jti, 'resource_kind' => 'archive'],
        ];
        $responder->respond(Request::create('/dl/archive/x', 'GET'), new FixedDownloadResource('ABCD'), $context);

        $range = Request::create('/dl/archive/x', 'GET');
        $range->headers->set('Range', 'bytes=1-3');
        $rangeContext = $context;
        $rangeContext['downloadId'] = 'dl-range';
        $responder->respond($range, new FixedDownloadResource('ABCD'), $rangeContext);

        $abort = $responder->respond(
            Request::create('/dl/archive/x', 'GET'),
            new AbortingBeforeOutputResource(),
            ['downloadId' => 'dl-abort', 'extra' => ['jti' => $jti]],
        );
        $this->invokeCallback($abort->getCallback());

        $end = $responder->respond(
            Request::create('/dl/archive/x', 'GET'),
            new SilentDownloadResource(),
            ['downloadId' => 'dl-end', 'extra' => ['jti' => $jti]],
        );
        $this->invokeCallback($end->getCallback());

        $bytesSent = 0;
        $aborted = false;
        ob_start();
        $emit = new \ReflectionMethod(RangeStreamResponder::class, 'emitChunk');
        $emit->invokeArgs($responder, ['AB', &$bytesSent, &$aborted]);
        self::assertSame('AB', ob_get_clean());
        self::assertSame(2, $bytesSent);

        $failed = $responder->respond(
            Request::create('/dl/archive/x', 'GET'),
            new FailingDownloadResource(),
            ['downloadId' => 'dl-fail', 'extra' => ['jti' => $jti]],
        );
        $this->invokeCallback($failed->getCallback());

        $byPhase = [];
        foreach ($logger->events as $event) {
            $byPhase[$event['downloadId'].':'.$event['phase']] = $event;
        }

        $issued = null;
        foreach ($logger->events as $event) {
            if ($event['phase'] === 'grant_issued') {
                $issued = $event;
            }
        }
        self::assertIsArray($issued);
        self::assertSame($jti, $issued['context']['extra']['jti'] ?? null);

        $start = $byPhase['dl-start:stream_start'];
        self::assertSame($jti, $start['context']['extra']['jti'] ?? null);
        self::assertSame(0, $start['context']['extra']['range_start'] ?? null);
        self::assertSame(0, $start['context']['extra']['is_resume'] ?? null);

        $resume = $byPhase['dl-range:stream_range'];
        self::assertSame($jti, $resume['context']['extra']['jti'] ?? null);
        self::assertGreaterThan(0, $resume['context']['extra']['range_start'] ?? 0);
        self::assertSame(1, $resume['context']['extra']['is_resume'] ?? null);
        self::assertArrayHasKey('range_end', $resume['context']['extra']);

        $abortEvent = $byPhase['dl-abort:stream_abort'];
        self::assertSame('error', $abortEvent['status']);
        self::assertSame($jti, $abortEvent['context']['extra']['jti'] ?? null);
        self::assertSame(0, $abortEvent['context']['bytesSent'] ?? null);
        self::assertSame(4, $abortEvent['context']['bytesTotal'] ?? null);
        self::assertLessThan($abortEvent['context']['bytesTotal'], $abortEvent['context']['bytesSent']);
        self::assertNotSame(4, $abortEvent['context']['bytesSent'] ?? null);
        self::assertArrayHasKey('range_end', $abortEvent['context']['extra']);
        self::assertArrayHasKey('durationMs', $abortEvent['context']);

        $endEvent = $byPhase['dl-end:stream_end'];
        self::assertSame('ok', $endEvent['status']);
        self::assertSame($jti, $endEvent['context']['extra']['jti'] ?? null);
        self::assertSame(0, $endEvent['context']['bytesSent'] ?? null);
        self::assertSame(4, $endEvent['context']['bytesTotal'] ?? null);
        self::assertNotSame(4, $endEvent['context']['bytesSent'] ?? null);
        self::assertArrayHasKey('range_end', $endEvent['context']['extra']);
        self::assertArrayHasKey('durationMs', $endEvent['context']);

        $failedEvent = $byPhase['dl-fail:stream_failed'];
        self::assertSame('stream_failed', $failedEvent['context']['errorCode'] ?? null);
        self::assertSame($jti, $failedEvent['context']['extra']['jti'] ?? null);
        self::assertSame(0, $failedEvent['context']['bytesSent'] ?? null);
        self::assertSame(4, $failedEvent['context']['bytesTotal'] ?? null);
        self::assertArrayHasKey('range_end', $failedEvent['context']['extra']);
        self::assertArrayHasKey('durationMs', $failedEvent['context']);
    }

    /**
     * @brief Logger that records events without a database.
     * @return CapturingDiagnosticLogger
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function logger(): CapturingDiagnosticLogger
    {
        return new CapturingDiagnosticLogger(
            new DownloadDiagnosticEventRepository($this->createMock(ManagerRegistry::class)),
            'diag-secret',
        );
    }

    /**
     * @brief Run a streamed callback without leaving PHPUnit's output buffers closed.
     * @param \Closure|null $callback Stream callback.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function invokeCallback(?\Closure $callback): void
    {
        self::assertInstanceOf(\Closure::class, $callback);
        $level = ob_get_level();
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        try {
            $callback();
        } finally {
            while (ob_get_level() < $level) {
                ob_start();
            }
        }
    }
}

/**
 * @brief Resource that returns a fixed plaintext body.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class FixedDownloadResource implements DownloadResourceInterface
{
    public function __construct(private readonly string $body)
    {
    }

    public function getSize(): int
    {
        return strlen($this->body);
    }

    public function getStrongEtag(): string
    {
        return '"fixed"';
    }

    public function getLastModified(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@0');
    }

    public function getFileName(): string
    {
        return 'fixed.bin';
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
        $slice = substr($this->body, $start, $length);
        $sink($slice);

        return strlen($slice);
    }
}

/**
 * @brief Resource that aborts before any plaintext byte is echoed.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class AbortingBeforeOutputResource implements DownloadResourceInterface
{
    public function getSize(): int
    {
        return 4;
    }

    public function getStrongEtag(): string
    {
        return '"abort"';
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
        throw new \RuntimeException('download.client_aborted');
    }
}

/**
 * @brief Resource whose body fails before any byte is echoed.
 * @date 2026-11-27
 * @author Stephane H.
 */
/**
 * @brief Resource that completes without echoing plaintext.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class SilentDownloadResource implements DownloadResourceInterface
{
    public function getSize(): int
    {
        return 4;
    }

    public function getStrongEtag(): string
    {
        return '"silent"';
    }

    public function getLastModified(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@0');
    }

    public function getFileName(): string
    {
        return 'silent.bin';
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
        $sink('');

        return 0;
    }
}

final class FailingDownloadResource implements DownloadResourceInterface
{
    public function getSize(): int
    {
        return 4;
    }

    public function getStrongEtag(): string
    {
        return '"fail"';
    }

    public function getLastModified(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@0');
    }

    public function getFileName(): string
    {
        return 'fail.bin';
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
        throw new \RuntimeException('download.stream_io');
    }
}
