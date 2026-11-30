<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief US-05: one chunk session overlaps the previous encrypt, and finalize refuses a closed batch.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadBatchUs05ContractTest extends TestCase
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
     * @brief The queue starts the next file's chunks before the previous encrypt poll settles.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testQueueOverlapsTheNextUploadWithThePreviousEncrypt(): void
    {
        $space = $this->readSource('public/js/files-space.js');
        $encrypt = $this->readSource('public/js/files-upload-encrypt.js');
        $queueStart = strpos($space, 'function uploadFileQueue');
        $queueEnd = strpos($space, 'function bindFilesUploadProgress');
        $singleStart = strpos($space, 'function uploadSingleFile');
        self::assertNotFalse($queueStart);
        self::assertNotFalse($queueEnd);
        self::assertNotFalse($singleStart);
        $queue = substr($space, $queueStart, $queueEnd - $queueStart);
        $single = substr($space, $singleStart, $queueStart - $singleStart);

        self::assertStringContainsString('beforeFinalize', $queue);
        self::assertStringContainsString('return encryptGate;', $queue);
        self::assertStringContainsString('deferEncrypt: true', $queue);
        self::assertStringContainsString('skipOpsUpsert: true', $queue);
        self::assertStringContainsString('diskWait', $queue);
        self::assertStringContainsString('__upload_quota__', $space);
        self::assertStringNotContainsString('Promise.all', $queue);
        $scheduled = strpos($queue, 'encryptGate = encryptGate.then');
        $poll = strpos($queue, 'pollUntilTerminal');
        $resume = strpos($queue, 'return runNext();', $scheduled === false ? 0 : $scheduled);
        self::assertNotFalse($scheduled);
        self::assertNotFalse($poll);
        self::assertNotFalse($resume);
        self::assertLessThan($resume, $poll);

        $deferred = strpos($single, 'encryptTask: pack.json.task');
        $inlinePoll = strpos($single, 'pollUntilTerminal');
        self::assertNotFalse($deferred);
        self::assertNotFalse($inlinePoll);
        self::assertLessThan($inlinePoll, $deferred);
        self::assertStringContainsString('skipOpsUpsert', $encrypt);
        self::assertStringNotContainsString("type: 'chunk_upload'", $space);
    }

    /**
     * @brief Admission and encrypt refusal stay outside the chunk snapshot and the finalize failure path.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testServerAdmitsTheNextSessionAndRefusesEncryptOnAClosedBatch(): void
    {
        $batch = $this->readSource('src/Service/File/UploadBatchService.php');
        $chunks = $this->readSource('src/Service/File/ChunkedUploadService.php');
        $jobs = $this->readSource('src/Service/File/UploadEncryptJobService.php');
        $finalize = $this->readSource('src/Service/File/UploadFinalizeOrchestrationService.php');
        $controller = $this->readSource('src/Controller/FilesController.php');
        $chunkOps = $this->readSource('src/Service/File/ChunkUploadOpsService.php');

        self::assertStringContainsString('assertPipelineAdmission', $batch);
        self::assertStringContainsString('assertEncryptAllowed', $batch);
        self::assertStringContainsString('upload_batch.disk_wait', $batch);
        self::assertStringContainsString('upload_batch.encrypt_refused', $batch);
        self::assertStringContainsString("STATUS_CANCELLING = 'cancelling'", $batch);
        self::assertStringContainsString('remainingCipherBytes', $batch);
        self::assertStringNotContainsString('SharedFile', $batch);
        self::assertStringContainsString('assertPipelineAdmission', $chunks);
        self::assertLessThan(
            strpos($chunks, 'assertFreeBytesForUploadEncryptPeak'),
            strpos($chunks, 'assertPipelineAdmission'),
        );
        $allowed = strpos($jobs, 'assertEncryptAllowed');
        $saved = strpos($jobs, 'saveMeta');
        self::assertNotFalse($allowed);
        self::assertNotFalse($saved);
        self::assertLessThan($saved, $allowed);
        $refused = strpos($finalize, 'EXCEPTION_ENCRYPT_REFUSED');
        $failedSnapshot = strpos($finalize, 'writeFailedSnapshotBestEffort');
        self::assertNotFalse($refused);
        self::assertNotFalse($failedSnapshot);
        self::assertLessThan($failedSnapshot, $refused);
        self::assertStringContainsString("'upload_batch.disk_wait' => 'files.flash.upload_disk_wait'", $controller);
        self::assertStringNotContainsString("'items'", $chunkOps);
        self::assertStringNotContainsString("'relative_path'", $chunkOps);

        foreach (['fr', 'en', 'de', 'lt', 'no'] as $locale) {
            self::assertStringContainsString('upload_disk_wait:', $this->readSource('translations/messages.'.$locale.'.yaml'));
        }
    }
}
