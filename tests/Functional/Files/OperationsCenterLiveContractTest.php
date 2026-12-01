<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief Contract checks for EPIC-OPS-LIVE (open fidelity, bars, poll, concurrent batches).
 * @date 2026-11-30
 * @author Stephane H.
 */
final class OperationsCenterLiveContractTest extends TestCase
{
    /**
     * @brief Read repository source.
     * @param string $relativePath Relative path.
     * @return string
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $root = dirname(__DIR__, 3);
        $path = $root.DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief Centre poll, progress bar, and batch view isolation in JS.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testOperationsCenterLiveClientWiring(): void
    {
        $center = $this->readSource('public/js/files-operations-center.js');
        self::assertStringContainsString('ops-center-row__progress', $center);
        self::assertStringContainsString('startOpsPoll', $center);
        self::assertStringContainsString('hidden.bs.collapse', $center);
        self::assertStringContainsString('data-ops-poll-ms', $this->readSource('templates/components/_operations_center_nav.html.twig'));

        $space = $this->readSource('public/js/files-space.js');
        self::assertStringContainsString('displayedBatchId', $space);
        self::assertStringContainsString('manifestViewEntries', $space);
        self::assertStringContainsString('activeQueueEntriesForUi', $space);
        self::assertStringContainsString('hasLocalDrivingQueue', $space);
    }

    /**
     * @brief Server-side concurrent batch ceiling and configuration.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testUploadBatchConcurrentLimitBackend(): void
    {
        $controller = $this->readSource('src/Controller/FilesController.php');
        self::assertStringContainsString('assertConcurrentSlotAvailable', $controller);
        self::assertStringContainsString('resolveUploadMaxConcurrentBatches', $controller);
        self::assertStringContainsString('uploadMaxConcurrentBatches', $controller);
        self::assertStringContainsString('EXCEPTION_CONCURRENT_LIMIT', $controller);

        $yaml = $this->readSource('config/packages/app_files.yaml');
        self::assertStringContainsString('APP_UPLOAD_MAX_CONCURRENT_BATCHES', $yaml);
        self::assertStringContainsString('app.upload_max_concurrent_batches', $yaml);

        $twig = $this->readSource('templates/files/index.html.twig');
        self::assertStringContainsString('data-files-upload-max-concurrent-batches', $twig);
    }
}