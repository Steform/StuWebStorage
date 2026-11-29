<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief E5.1 contract for ChunkUploadOpsService surface.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class ChunkUploadOpsContractTest extends TestCase
{
    /**
     * @param string $relativePath Relative path.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $root = dirname(__DIR__, 3);
        $path = $root.DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testChunkUploadOpsServiceApiExists(): void
    {
        $root = dirname(__DIR__, 3);
        self::assertFileExists($root.'/src/Service/File/ChunkUploadOpsService.php');
        $src = $this->readSource('src/Service/File/ChunkUploadOpsService.php');
        self::assertStringContainsString("public const TYPE = 'chunk_upload'", $src);
        self::assertStringContainsString('function writeTerminalSnapshot', $src);
        self::assertStringContainsString('function listForOwner', $src);
        self::assertStringContainsString('function listUploadOpsForOwner', $src);
        self::assertStringContainsString('function transitionActiveToDone', $src);
        self::assertStringContainsString('function transitionActiveToFailed', $src);
        self::assertStringContainsString('function transitionActiveToCancelled', $src);
        self::assertStringContainsString('function purgeExpiredActiveSessionsForOwner', $src);
        self::assertStringContainsString('function toOperationArray', $src);
        self::assertStringContainsString('function loadSnapshot', $src);
        self::assertStringContainsString("'encryptTaskId'", $src);
        self::assertStringContainsString('var/ops/chunk_upload', $src);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testChunkedUploadServiceExposesActiveOpsListing(): void
    {
        $src = $this->readSource('src/Service/File/ChunkedUploadService.php');
        self::assertStringContainsString('function listActiveOpsForOwner', $src);
        self::assertStringContainsString('function toActiveOperationArray', $src);
        self::assertStringContainsString('ChunkUploadOpsService::TYPE', $src);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testOperationsListServiceAggregatesChunkUploadOps(): void
    {
        $src = $this->readSource('src/Service/File/OperationsListService.php');
        self::assertStringContainsString('ChunkUploadOpsService', $src);
        self::assertStringContainsString('listUploadOpsForOwner', $src);
        self::assertStringContainsString('OperationsChunkEncryptDedup', $src);
        self::assertStringContainsString('normalizeChunkUpload', $src);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testChunkEncryptDedupServiceExists(): void
    {
        $root = dirname(__DIR__, 3);
        self::assertFileExists($root.'/src/Service/File/OperationsChunkEncryptDedup.php');
        self::assertFileExists($root.'/operation-center-audit/E5-A1-coexistence-chunk-upload-upload-encrypt.md');
    }
}