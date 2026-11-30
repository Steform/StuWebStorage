<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief US-08: one batch ETA fed with work units, without a per-file or per-phase reset.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadBatchUs08ContractTest extends TestCase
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
     * @brief The lot line uses TransferEta on workDone/workTotal and does not reset when a file changes phase.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testBatchEtaUsesWorkUnitsAndOneEstimator(): void
    {
        $space = $this->readSource('public/js/files-space.js');
        $eta = $this->readSource('public/js/transfer-eta.js');
        self::assertStringContainsString('function paintWorkEta', $space);
        self::assertStringContainsString('globalEta.update(Number(work && work.workDone)', $space);
        self::assertStringContainsString('work.workTotal', $space);
        self::assertStringContainsString('TransferEta.formatLine', $space);
        self::assertStringContainsString('function clearWorkEta', $space);
        self::assertStringContainsString('!activeBatchId && encryptEta', $space);
        self::assertStringNotContainsString('fileEta', $space);
        self::assertStringNotContainsString('data-files-upload-queue-eta', $space);
        $stateStart = strpos($space, 'onFileStateChange: function');
        self::assertNotFalse($stateStart);
        $stateBody = substr($space, $stateStart, 280);
        self::assertStringNotContainsString('.reset(', $stateBody);
        self::assertStringNotContainsString('remaining /', $space);
        self::assertStringContainsString('function formatLine', $eta);
        self::assertStringContainsString('bytesPerSec', $eta);

        $modal = $this->readSource('templates/files/index.html.twig');
        self::assertStringContainsString('data-msg-multi-eta-work-speed', $modal);
        foreach (['fr', 'en', 'de', 'lt', 'no'] as $locale) {
            $yaml = $this->readSource('translations/messages.'.$locale.'.yaml');
            self::assertStringContainsString('eta_work_speed:', $yaml);
            self::assertStringContainsString('eta_work_calculating:', $yaml);
        }
    }
}
