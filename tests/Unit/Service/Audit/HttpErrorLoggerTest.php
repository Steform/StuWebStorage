<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Audit;

use App\Service\Audit\HttpErrorLogger;
use App\Service\Http\SensitiveDataRedactor;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * @brief Unit tests for the dedicated HTTP error logger.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorLoggerTest extends TestCase
{
    /**
     * @brief 4xx errors are logged at info with masked secrets.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testClientErrorUsesInfoLevelAndMasksToken(): void
    {
        $recording = new HttpErrorRecordingLogger();
        $logger = new HttpErrorLogger($recording, new SensitiveDataRedactor());
        $request = Request::create('/probe?token=secret-token', 'GET');

        $logger->log('abcdef0123456789abcdef0123456789', 404, $request, new HttpException(404, 'missing'));

        self::assertCount(1, $recording->records);
        $record = $recording->records[0];
        self::assertSame(LogLevel::INFO, $record['level']);
        self::assertStringContainsString('error_id=abcdef0123456789abcdef0123456789', $record['message']);
        self::assertSame(404, $record['context']['http_status']);
        self::assertStringNotContainsString('secret-token', json_encode($record['context']));
        self::assertStringContainsString('[redacted]', json_encode($record['context']));
        self::assertNotSame([], $record['context']['exceptions'][0]['frames']);
    }

    /**
     * @brief 5xx errors are logged at error with exception metadata.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testServerErrorUsesErrorLevel(): void
    {
        $recording = new HttpErrorRecordingLogger();
        $logger = new HttpErrorLogger($recording, new SensitiveDataRedactor());
        $request = Request::create('/probe', 'GET');

        $logger->log('fedcba9876543210fedcba9876543210', 500, $request, new \RuntimeException('boom'));

        self::assertSame(LogLevel::ERROR, $recording->records[0]['level']);
        self::assertSame('RuntimeException', $recording->records[0]['context']['exception_class']);
        self::assertSame('boom', $recording->records[0]['context']['exception_message']);
    }
}

/**
 * @brief In-memory PSR-3 logger for HTTP error assertions.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorRecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    /**
     * @brief Capture one log record.
     * @param mixed $level Log level.
     * @param string|\Stringable $message Message.
     * @param array<mixed> $context Context.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}