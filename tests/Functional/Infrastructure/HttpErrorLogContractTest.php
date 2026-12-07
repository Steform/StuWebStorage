<?php

declare(strict_types=1);

namespace App\Tests\Functional\Infrastructure;

use PHPUnit\Framework\TestCase;

/**
 * @brief Contracts for the dedicated http_error Monolog channel.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorLogContractTest extends TestCase
{
    /**
     * @brief Read repository source.
     * @param string $relativePath Relative path.
     * @return string
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $root = dirname(__DIR__, 3);
        $path = $root.DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief Dedicated channel writes to http_error_{env}.log outside main.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testMonologDefinesDedicatedHttpErrorChannel(): void
    {
        $yaml = $this->readSource('config/packages/monolog.yaml');
        self::assertStringContainsString('- http_error', $yaml);
        self::assertStringContainsString('http_error_%kernel.environment%.log', $yaml);
        self::assertStringContainsString('channels: ["http_error"]', $yaml);
        self::assertStringContainsString('channels: ["!event", "!http_error"]', $yaml);
        self::assertStringContainsString('"!download","!http_error"]', str_replace(' ', '', $yaml));
    }

    /**
     * @brief Logging is wired before rendering and download correlation stays available.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testHttpErrorPipelineLogsBeforeRendering(): void
    {
        $logger = $this->readSource('src/Service/Audit/HttpErrorLogger.php');
        self::assertStringContainsString('monolog.logger.http_error', $logger);
        self::assertStringContainsString('SensitiveDataRedactor', $logger);

        $subscriber = $this->readSource('src/EventSubscriber/HttpErrorLoggingSubscriber.php');
        self::assertStringContainsString('KernelEvents::EXCEPTION', $subscriber);
        self::assertStringContainsString('http_error_id', $subscriber);
        self::assertStringContainsString('HttpErrorIdGenerator', $subscriber);

        $controller = $this->readSource('src/Controller/HttpErrorController.php');
        self::assertStringContainsString('HttpErrorLoggingSubscriber::REQUEST_ID_ATTRIBUTE', $controller);

        $downloadSubscriber = $this->readSource('src/EventSubscriber/DownloadHttpErrorSubscriber.php');
        self::assertStringContainsString('http_error_id', $downloadSubscriber);
    }
}