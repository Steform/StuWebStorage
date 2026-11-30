<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief US-09: one toast on the batch, no child encrypt toast or ack while the parent is the product row.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadBatchUs09ContractTest extends TestCase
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
     * @brief The batch owns notified, children stay quiet, and ack does not drop the history row.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testBatchOwnsTheToastAndTheAck(): void
    {
        $center = $this->readSource('public/js/files-operations-center.js');
        $guard = strpos($center, 'function batchChildWhileParentVisible');
        $toast = strpos($center, 'function maybeToast');
        self::assertNotFalse($guard);
        self::assertNotFalse($toast);
        self::assertLessThan($toast, $guard);
        $toastBody = substr($center, $toast, 1600);
        self::assertStringContainsString('batchChildWhileParentVisible(task)', $toastBody);
        self::assertStringContainsString("kind === 'upload_batch'", $toastBody);
        self::assertStringContainsString('postServerAck([task.taskId])', $toastBody);
        self::assertStringNotContainsString('remove(', $toastBody);

        $space = $this->readSource('public/js/files-space.js');
        $finish = strpos($space, 'clearWorkEta();');
        self::assertNotFalse($finish);
        $completion = substr($space, $finish, 900);
        self::assertStringNotContainsString('pushFilesToast', $completion);

        $service = $this->readSource('src/Service/File/UploadBatchService.php');
        self::assertStringContainsString('function acknowledge', $service);
        self::assertStringContainsString("'notified' => false", $service);
        self::assertStringContainsString("array_key_exists('notified', \$snapshot)", $service);

        $controller = $this->readSource('src/Controller/FilesController.php');
        self::assertStringContainsString('$this->uploadBatchService->acknowledge($ownerId, $taskIds)', $controller);

        $nav = $this->readSource('templates/components/_operations_center_nav.html.twig');
        self::assertStringContainsString('data-msg-toast-cancelled', $nav);
        foreach (['fr', 'en', 'de', 'lt', 'no'] as $locale) {
            $yaml = $this->readSource('translations/messages.'.$locale.'.yaml');
            self::assertStringContainsString('toast_cancelled:', $yaml);
        }
    }
}
