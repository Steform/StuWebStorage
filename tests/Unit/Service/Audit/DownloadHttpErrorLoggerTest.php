<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Audit;

use App\Service\Audit\DownloadHttpErrorLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * @brief Unit tests for permanent download HTTP-error diagnostics.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class DownloadHttpErrorLoggerTest extends TestCase
{
    /**
     * @brief 4xx responses are warnings and grant keys are stripped.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testClientErrorIsWarningWithoutGrantSecrets(): void
    {
        $recording = new DownloadRecordingLogger();
        $logger = new DownloadHttpErrorLogger($recording);
        $logger->log('download.http.response', 403, [
            'route' => 'download_delivery_file',
            'g' => 'secret-grant',
            'download_grant' => 'also-secret',
            'error_body' => 'grant_invalid',
        ]);

        self::assertCount(1, $recording->records);
        $record = $recording->records[0];
        self::assertSame(LogLevel::WARNING, $record['level']);
        self::assertStringContainsString('download.http download.http.response status=403', $record['message']);
        self::assertStringContainsString('error_body=grant_invalid', $record['message']);
        self::assertSame('download_delivery_file', $record['context']['route']);
        self::assertSame(403, $record['context']['http_status']);
        self::assertSame('grant_invalid', $record['context']['error_body']);
        self::assertArrayNotHasKey('g', $record['context']);
        self::assertArrayNotHasKey('download_grant', $record['context']);
    }

    /**
     * @brief 5xx and stream failures are errors and keep the exception class.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testServerErrorAndStreamFailureUseErrorLevel(): void
    {
        $recording = new DownloadRecordingLogger();
        $logger = new DownloadHttpErrorLogger($recording);
        $logger->log('download.http.response', 500, ['path' => '/dl/file/1'], new \RuntimeException('storage unreadable'));
        $logger->log('download.http.stream_failed', 200, ['bytes_sent' => 12]);

        self::assertSame(LogLevel::ERROR, $recording->records[0]['level']);
        self::assertSame(LogLevel::ERROR, $recording->records[1]['level']);
        self::assertStringContainsString('exception_class=RuntimeException', $recording->records[0]['message']);
        self::assertSame('RuntimeException', $recording->records[0]['context']['exception_class']);
        self::assertSame('storage unreadable', $recording->records[0]['context']['exception_message']);
    }
}

/**
 * @brief In-memory PSR-3 logger for download HTTP-error assertions.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class DownloadRecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    /**
     * @brief Capture one log record.
     * @param mixed $level PSR-3 level.
     * @param string|\Stringable $message Message.
     * @param array<string, mixed> $context Context.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [
            'level' => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
