<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief US-01 wiring: both gestures call startBatch after filtering, and the product row is upload_batch.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadBatchUs01ContractTest extends TestCase
{
    /**
     * @brief Read a repository file.
     * @param string $relativePath Path from the project root.
     * @return string
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $path = dirname(__DIR__, 3).'/'.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief Send and drop share startBatch, which filters before creating the server batch.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testBothGesturesCallStartBatchAfterFilter(): void
    {
        $js = $this->readSource('public/js/files-space.js');
        $controller = $this->readSource('src/Controller/FilesController.php');

        self::assertStringContainsString('function startBatch(rawEntries)', $js);
        self::assertStringContainsString('window.filesUploadStartBatch = startBatch', $js);
        self::assertStringContainsString('startBatch(buildEntriesFromInput())', $js);
        self::assertSame(2, substr_count($js, 'window.filesUploadStartBatch(entries)'));
        self::assertMatchesRegularExpression(
            '/function startBatch\(rawEntries\)[\s\S]*filterUploadEntries\([\s\S]*filesUploadBatchUrl/',
            $js,
        );
        self::assertStringContainsString("fdSession.append('batch_id'", $js);
        self::assertStringContainsString("type: 'upload_batch'", $js);
        self::assertStringNotContainsString("type: 'chunk_upload'", $js);
        self::assertStringContainsString("#[Route('/files/upload/batch'", $controller);
        self::assertStringContainsString('bin2hex(random_bytes(16))', $this->readSource('src/Service/File/UploadBatchService.php'));
        self::assertStringContainsString('hideLinkedChildren', $this->readSource('src/Service/File/OperationsListService.php'));
        self::assertStringContainsString("#[Route('/files/operations/batch/{batchId}'", $controller);
        $chunkOps = $this->readSource('src/Service/File/ChunkUploadOpsService.php');
        self::assertStringNotContainsString("'items'", $chunkOps);
        self::assertStringNotContainsString("'relative_path'", $chunkOps);
    }
}
