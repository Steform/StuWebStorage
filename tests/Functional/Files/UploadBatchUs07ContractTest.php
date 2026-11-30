<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief US-07: a finished batch opens a read-only inspect modal and does not resume the upload modal.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadBatchUs07ContractTest extends TestCase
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
        $path = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief History details for a batch call inspect. The upload modal stays out of that path.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testBatchHistoryOpensInspectInsteadOfResume(): void
    {
        $center = $this->readSource('public/js/files-operations-center.js');
        $ops = $this->readSource('public/js/files-operations.js');
        $inspect = $this->readSource('public/js/files-batch-inspect.js');
        $modal = $this->readSource('templates/operations/_batch_inspect_modal.html.twig');
        $base = $this->readSource('templates/base.html.twig');
        $branchStart = strpos($center, "=== 'upload_batch'");
        $branchEnd = strpos($center, 'isFailedEncryptRetry', $branchStart === false ? 0 : $branchStart);
        self::assertNotFalse($branchStart);
        self::assertNotFalse($branchEnd);
        $branch = substr($center, $branchStart, $branchEnd - $branchStart);
        self::assertStringContainsString('FilesBatchInspect.open', $branch);
        self::assertStringNotContainsString('resume', $branch);
        self::assertStringContainsString('FilesBatchInspect.open', $ops);
        self::assertStringNotContainsString('FilesOperations.resume', $inspect);
        self::assertStringContainsString('id="filesBatchInspectModal"', $modal);
        self::assertStringNotContainsString('filesUploadModal', $modal);
        self::assertStringContainsString('data-bs-dismiss="modal"', $modal);
        self::assertStringNotContainsString('data-ops-cancel', $modal);
        self::assertStringNotContainsString('data-ops-reduce', $modal);
        self::assertStringNotContainsString('data-ops-family', $modal);
        self::assertStringNotContainsString('data-files-upload-submit', $modal);
        self::assertStringNotContainsString('<a ', $modal);
        self::assertStringContainsString('offset=', $inspect);
        self::assertStringContainsString('limit=', $inspect);
        self::assertStringContainsString('json.total', $inspect);
        self::assertStringContainsString('files-batch-inspect.js', $base);
        self::assertStringContainsString("_batch_inspect_modal.html.twig", $base);

        foreach (['fr', 'en', 'de', 'lt', 'no'] as $locale) {
            $yaml = $this->readSource('translations/messages.'.$locale.'.yaml');
            self::assertStringContainsString('details:', $yaml);
            self::assertStringContainsString('inspect:', $yaml);
        }
    }

    /**
     * @brief The operations list hides a batch one day after finished_at and the retention purge does not name SharedFile.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testBatchRetentionHidesTheRowWithoutDeletingDeliveredFiles(): void
    {
        $retention = $this->readSource('src/Service/File/OpsRetention.php');
        $list = $this->readSource('src/Service/File/OperationsListService.php');
        $purge = $this->readSource('src/Service/File/OperationsExpiredPurgeService.php');
        $batch = $this->readSource('src/Service/File/UploadBatchService.php');
        self::assertStringContainsString('TERMINAL_SECONDS = 86400', $retention);
        self::assertStringContainsString('filterOpsTasksByRetention', $list);
        self::assertStringContainsString('hideLinkedChildren', $list);
        self::assertStringContainsString('without touching SharedFile', $purge);
        self::assertStringNotContainsString('SharedFileRepository', $purge);
        self::assertStringNotContainsString('->remove(', $purge);
        self::assertStringContainsString('function hideLinkedChildren', $batch);
    }
}
