<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief US-06: one cancel walks the batch after cancelling is persisted, and leaves done files alone.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadBatchUs06ContractTest extends TestCase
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
     * @brief The cancel route, the modal, and the center share one batch action.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testOneCancelControlPostsTheBatchRoute(): void
    {
        $controller = $this->readSource('src/Controller/FilesController.php');
        $space = $this->readSource('public/js/files-space.js');
        $ops = $this->readSource('public/js/files-operations.js');
        $center = $this->readSource('public/js/files-operations-center.js');
        $modal = $this->readSource('templates/files/index.html.twig');
        $nav = $this->readSource('templates/components/_operations_center_nav.html.twig');

        self::assertStringContainsString("'/files/operations/batch/{batchId}/cancel'", $controller);
        self::assertStringContainsString('files_operations_batch_cancel', $controller);
        self::assertStringContainsString('uploadBatchCancelService->cancel', $controller);
        self::assertStringContainsString('data-files-upload-batch-cancel-url-template', $modal);
        self::assertStringContainsString('data-batch-cancel-url-template', $nav);
        self::assertStringContainsString('filesUploadBatchCancelUrlTemplate', $space);
        self::assertStringContainsString('function postBatchCancel', $ops);
        self::assertStringContainsString('function dropBatchChildren', $ops);
        self::assertStringContainsString('function dropBatchChildren', $center);
        self::assertStringContainsString("task.status === 'cancelling'", $center);
        self::assertStringNotContainsString('data-files-upload-item-cancel', $space);
        $submitting = strpos($space, 'function setSubmittingUi');
        self::assertNotFalse($submitting);
        $body = substr($space, $submitting, 900);
        self::assertStringContainsString("querySelectorAll('[data-files-upload-dismiss]')", $body);
        self::assertStringContainsString("querySelectorAll('[data-ops-cancel]')", $body);

        foreach (['fr', 'en', 'de', 'lt', 'no'] as $locale) {
            self::assertStringContainsString('batch_label_cancelled:', $this->readSource('translations/messages.'.$locale.'.yaml'));
        }
    }

    /**
     * @brief Cancelling is stored before child cleanup, and failed retry plains are not a cancel target.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testServerCancelsChildrenAfterTheCancellingFlag(): void
    {
        $cancel = $this->readSource('src/Service/File/UploadBatchCancelService.php');
        $purge = $this->readSource('src/Service/File/OperationsPurgeService.php');
        $encrypt = $this->readSource('src/Service/File/UploadEncryptJobService.php');
        $marked = strpos($cancel, 'markCancelling');
        self::assertNotFalse($marked);
        $openPath = substr($cancel, $marked);
        $stopped = strpos($openPath, 'stopLinkedWork');
        $frozen = strpos($openPath, 'freezeCancelled');
        self::assertNotFalse($stopped);
        self::assertNotFalse($frozen);
        self::assertLessThan($frozen, $stopped);
        self::assertStringContainsString('fallbackUploadId', $cancel);
        self::assertStringContainsString("\$phase === 'done' || \$phase === 'failed' || \$phase === 'pending'", $cancel);
        self::assertStringContainsString('cancelIfRunning', $cancel);
        self::assertStringContainsString('cancelActiveUploadForOwner', $cancel);
        self::assertStringNotContainsString('SharedFile', $cancel);
        self::assertStringNotContainsString('discardPlain', $cancel);
        self::assertStringContainsString('function cancelIfRunning', $encrypt);
        self::assertLessThan(
            strpos($purge, 'purgeNonDoneForOwner'),
            strpos($purge, 'cancelOpenBatches'),
        );
        self::assertStringContainsString("'cancelling'", $this->readSource('src/Service/File/OpsRetention.php'));
    }
}
