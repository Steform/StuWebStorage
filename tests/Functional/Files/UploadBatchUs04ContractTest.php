<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief US-04: the progress modal uses the batch label, secondary phase text, and resume of the queue.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadBatchUs04ContractTest extends TestCase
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
     * @brief The live modal keeps the batch summary and does not let one encrypt tick own the global bar.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testProgressModalUsesBatchLabelAndSecondaryPhases(): void
    {
        $space = $this->readSource('public/js/files-space.js');
        $work = $this->readSource('public/js/upload-work.js');
        $center = $this->readSource('public/js/files-operations-center.js');
        $modal = $this->readSource('templates/files/index.html.twig');

        self::assertStringContainsString('function showBatchProgressUi()', $space);
        self::assertStringContainsString('function loadBatchProgress(batchId)', $space);
        self::assertStringContainsString('function phaseDetailText(entry)', $space);
        self::assertStringContainsString('activeBatchLabel', $space);
        self::assertStringContainsString('data-files-upload-queue-phases', $space);
        self::assertStringContainsString('window.UploadWork.itemPercent(', $space);
        self::assertStringContainsString('window.UploadWork.phasePercents(', $space);
        self::assertStringContainsString('if (sameLiveBatch)', $space);
        self::assertStringContainsString('loadBatchProgress(incomingId)', $space);
        self::assertStringNotContainsString("msg('msgMultiGlobalLabel')", $space);
        self::assertStringContainsString('if (!activeBatchId && globalLabel)', $space);
        self::assertStringContainsString('if (!activeBatchId && globalBar', $space);

        self::assertStringContainsString('function phasePercents(', $work);
        self::assertStringNotContainsString('phasePercents', $center);
        self::assertStringContainsString('task.percent', $center);
        self::assertStringContainsString('task.label', $center);

        self::assertStringContainsString('data-msg-multi-phase-detail=', $modal);
        self::assertStringContainsString('data-files-operations-batch-url-template=', $modal);

        foreach (['fr', 'en', 'de', 'lt', 'no'] as $locale) {
            $yaml = $this->readSource('translations/messages.'.$locale.'.yaml');
            self::assertStringContainsString('phase_detail:', $yaml, $locale);
            self::assertStringContainsString('batch_label:', $yaml, $locale);
        }
    }
}
