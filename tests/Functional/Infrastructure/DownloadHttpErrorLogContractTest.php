<?php

declare(strict_types=1);

namespace App\Tests\Functional\Infrastructure;

use PHPUnit\Framework\TestCase;

/**
 * @brief Contracts: download HTTP errors must be written to the environment log (dev.log / prod.log).
 * @date 2026-12-06
 * @author Stephane H.
 */
final class DownloadHttpErrorLogContractTest extends TestCase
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
     * @brief Prod writes the download channel at warning into the same file as main (prod.log).
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testProdMonologWritesDownloadChannelToEnvironmentLogAtWarning(): void
    {
        $yaml = $this->readSource('config/packages/monolog.yaml');
        self::assertStringContainsString('- download', $yaml);
        self::assertStringContainsString('channels: ["!event", "!deprecation", "!upload", "!download", "!http_error"]', $yaml);
        self::assertMatchesRegularExpression(
            '/download:\s*\n\s*type: stream\s*\n\s*path: "%kernel.logs_dir%\/%kernel.environment%.log"\s*\n\s*level: warning\s*\n\s*channels: \["download"\]/',
            $yaml,
        );
    }

    /**
     * @brief Delivery, stream, and kernel subscriber are wired to the download Monolog channel.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testDownloadPipelineLogsHttpErrorsViaMonolog(): void
    {
        self::assertFileExists(dirname(__DIR__, 3).'/src/Service/Audit/DownloadHttpErrorLogger.php');
        $logger = $this->readSource('src/Service/Audit/DownloadHttpErrorLogger.php');
        self::assertStringContainsString('monolog.logger.download', $logger);

        $subscriber = $this->readSource('src/EventSubscriber/DownloadHttpErrorSubscriber.php');
        self::assertStringContainsString('download_delivery_', $subscriber);
        self::assertStringContainsString('files_download', $subscriber);
        self::assertStringContainsString('/download-selection-zip', $subscriber);
        self::assertStringContainsString('download_public_', $subscriber);
        self::assertStringContainsString('KernelEvents::EXCEPTION', $subscriber);
        self::assertStringContainsString('KernelEvents::RESPONSE', $subscriber);

        $responder = $this->readSource('src/Service/Download/RangeStreamResponder.php');
        self::assertStringContainsString('DownloadHttpErrorLogger', $responder);
        self::assertStringContainsString('download.http.stream_failed', $responder);
        self::assertStringContainsString('download.http.prepare_failed', $responder);
        self::assertStringContainsString('download.http.stream_abort', $responder);
    }
}
