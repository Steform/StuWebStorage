<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\ChunkUploadOpsService;
use App\Service\File\OpsRetention;
use App\Service\File\UploadBatchService;
use App\Service\File\UploadEncryptJobService;
use PHPUnit\Framework\TestCase;

/**
 * @brief US-01 batch identity: one id before chunks, one product row, children hidden.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadBatchServiceTest extends TestCase
{
    private string $tmpRoot = '';

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir().'/stu_upload_batch_'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpRoot)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmpRoot, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->tmpRoot);
        }
    }

    /**
     * @brief A single file and several files both receive one unpredictable batch id.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testCreateAssignsOneBatchIdBeforeAnyChunkSession(): void
    {
        $service = new UploadBatchService($this->tmpRoot);
        $one = $service->create(7, [[
            'clientKey' => '0',
            'displayName' => 'a.bin',
            'relativePath' => '',
            'expectedBytes' => 12,
        ]], '1 fichier · 12 o', 1000);
        $many = $service->create(7, [
            ['clientKey' => '0', 'displayName' => 'a.bin', 'relativePath' => 'dir/a.bin', 'expectedBytes' => 12],
            ['clientKey' => '1', 'displayName' => 'b.bin', 'relativePath' => '', 'expectedBytes' => 40],
        ], '2 fichiers · 52 o', 1000);

        self::assertSame(UploadBatchService::TYPE, $one['type']);
        self::assertSame(UploadBatchService::TYPE, $many['type']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $one['taskId']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $many['taskId']);
        self::assertNotSame($one['taskId'], $many['taskId']);
        self::assertSame(1, $one['payload']['fileCount']);
        self::assertSame(2, $many['payload']['fileCount']);
        self::assertSame(52, $many['payload']['totalBytes']);
        self::assertSame('running', $one['status']);
        self::assertTrue($one['cancelSupported']);
        self::assertArrayNotHasKey('items', $one);

        $listed = $service->listForOwner(7);
        self::assertCount(2, $listed);
        $service->assertAcceptingSessions(7, (string) $one['taskId']);
    }

    /**
     * @brief Finish is terminal and idempotent. A closed batch refuses new sessions.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testFinishFreezesTheBatch(): void
    {
        $service = new UploadBatchService($this->tmpRoot);
        $created = $service->create(3, [[
            'clientKey' => '0',
            'displayName' => 'a.bin',
            'relativePath' => '',
            'expectedBytes' => 1,
        ]], '1 fichier', 1000);
        $batchId = (string) $created['taskId'];
        $done = $service->finish(3, $batchId, UploadBatchService::STATUS_DONE);
        $again = $service->finish(3, $batchId, UploadBatchService::STATUS_CANCELLED);

        self::assertSame(UploadBatchService::STATUS_DONE, $done['status']);
        self::assertFalse($done['notified']);
        self::assertSame(UploadBatchService::STATUS_DONE, $again['status']);
        self::assertFalse($done['cancelSupported']);
        self::assertNotNull($done['finishedAt']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('upload_batch.not_running');
        $service->assertAcceptingSessions(3, $batchId);
    }

    /**
     * @brief Ack sets notified on the closed batch and leaves the history snapshot in place.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testAcknowledgeMarksTheBatchWithoutRemovingIt(): void
    {
        $service = new UploadBatchService($this->tmpRoot);
        $created = $service->create(3, [[
            'clientKey' => '0',
            'displayName' => 'a.bin',
            'relativePath' => '',
            'expectedBytes' => 8,
        ]], '1 fichier', 1000);
        $batchId = (string) $created['taskId'];
        self::assertFalse($created['notified']);
        $service->acknowledge(3, [$batchId]);
        $stillRunning = $service->listForOwner(3);
        self::assertCount(1, $stillRunning);
        self::assertFalse($stillRunning[0]['notified']);

        $done = $service->finish(3, $batchId, UploadBatchService::STATUS_DONE);
        self::assertFalse($done['notified']);
        $service->acknowledge(3, [$batchId, 'not-an-id']);
        $service->acknowledge(3, [$batchId]);
        $listed = $service->listForOwner(3);
        self::assertCount(1, $listed);
        self::assertTrue($listed[0]['notified']);
        self::assertSame(UploadBatchService::STATUS_DONE, $listed[0]['status']);
        self::assertSame($batchId, $listed[0]['taskId']);
    }

    /**
     * @brief Linked chunk and encrypt rows disappear. Zip, archive, and legacy rows stay.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testHideLinkedChildrenKeepsUnrelatedOperations(): void
    {
        $batchId = str_repeat('a', 32);
        $tasks = [
            ['taskId' => $batchId, 'type' => UploadBatchService::TYPE, 'status' => 'running'],
            [
                'taskId' => str_repeat('b', 32),
                'type' => ChunkUploadOpsService::TYPE,
                'payload' => ['batchId' => $batchId],
            ],
            [
                'taskId' => str_repeat('c', 32),
                'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
                'payload' => ['batchId' => $batchId],
            ],
            [
                'taskId' => str_repeat('d', 32),
                'type' => ChunkUploadOpsService::TYPE,
                'payload' => ['batchId' => null],
            ],
            ['taskId' => 'zip', 'type' => 'zip_extract', 'payload' => []],
            ['taskId' => 'arc', 'type' => 'archive_prepare', 'payload' => []],
        ];

        $out = UploadBatchService::hideLinkedChildren($tasks);
        $ids = array_map(static fn (array $task): string => (string) $task['taskId'], $out);

        self::assertSame([$batchId, str_repeat('d', 32), 'zip', 'arc'], $ids);
    }

    /**
     * @brief The list row is a summary. Detail is paginated and progress sticks after the batch is closed.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testSummaryOmitsItemsAndDetailIsPaginated(): void
    {
        $service = new UploadBatchService($this->tmpRoot);
        $created = $service->create(9, [
            ['clientKey' => '0', 'displayName' => 'a.bin', 'relativePath' => 'a.bin', 'expectedBytes' => 10],
            ['clientKey' => '1', 'displayName' => 'b.bin', 'relativePath' => 'dir/b.bin', 'expectedBytes' => 0],
            ['clientKey' => '2', 'displayName' => 'c.bin', 'relativePath' => '', 'expectedBytes' => 30],
        ], '3 fichiers', 1000);
        $batchId = (string) $created['taskId'];
        $uploadId = str_repeat('1', 32);

        self::assertArrayNotHasKey('items', $created);
        self::assertSame(80, $created['payload']['workTotal']);
        self::assertSame(0, $created['payload']['workDone']);
        self::assertSame(3, $created['payload']['phaseCounts']['pending']);

        $service->syncFromChunkMeta(9, $uploadId, [
            'batch_id' => $batchId,
            'client_key' => '0',
            'received_bytes' => 4,
        ]);
        $fallbackId = str_repeat('3', 32);
        $service->syncFromChunkMeta(9, $fallbackId, [
            'batch_id' => $batchId,
            'client_key' => '0',
            'received_bytes' => 2,
            'fallback' => true,
        ]);
        $service->syncFromEncryptMeta(9, [
            'batch_id' => $batchId,
            'task_id' => str_repeat('2', 32),
            'upload_id' => $uploadId,
            'status' => 'running',
            'plain_done' => 3,
        ]);

        $listed = $service->listForOwner(9)[0];
        self::assertArrayNotHasKey('items', $listed);
        self::assertSame(7, $listed['payload']['workDone']);
        self::assertSame(1, $listed['payload']['phaseCounts']['encrypting']);

        $page = $service->detail(9, $batchId, 1, 1);
        self::assertNotNull($page);
        self::assertSame(3, $page['total']);
        self::assertCount(1, $page['items']);
        self::assertSame('1', $page['items'][0]['clientKey']);
        self::assertSame('dir/b.bin', $page['items'][0]['relativePath']);
        $first = $service->detail(9, $batchId, 0, 1);
        self::assertNotNull($first);
        self::assertSame($uploadId, $first['items'][0]['uploadId']);
        self::assertSame($fallbackId, $first['items'][0]['fallbackUploadId']);
        self::assertSame(4, $first['items'][0]['uploadBytes']);
        self::assertArrayHasKey('fallbackUploadId', $page['items'][0]);
        self::assertNull($service->detail(4, $batchId, 0, 50));

        $service->finish(9, $batchId, UploadBatchService::STATUS_DONE);
        $service->syncFromChunkMeta(9, $uploadId, [
            'batch_id' => $batchId,
            'client_key' => '0',
            'received_bytes' => 10,
        ]);
        $frozen = $service->detail(9, $batchId, 0, 1);
        self::assertNotNull($frozen);
        self::assertArrayNotHasKey('items', $frozen['task']);
        self::assertSame(4, $frozen['items'][0]['uploadBytes']);
        self::assertSame(7, $frozen['task']['payload']['workDone']);

        $raw = (string) file_get_contents($this->tmpRoot.'/var/ops/upload_batch/9/'.$batchId.'.json');
        self::assertStringNotContainsString('"percent"', $raw);
    }

    /**
     * @brief A ciphertext tick is projected, a stored percent is ignored, and a failed item cannot close the lot as done.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testCipherTickFailedItemAndStoredPercent(): void
    {
        $service = new UploadBatchService($this->tmpRoot);
        $created = $service->create(3, [
            ['clientKey' => '0', 'displayName' => 'a.bin', 'relativePath' => 'a.bin', 'expectedBytes' => 100],
        ], '1 fichier', 1000);
        $batchId = (string) $created['taskId'];
        $uploadId = str_repeat('a', 32);
        $taskId = str_repeat('b', 32);

        $service->syncFromChunkMeta(3, $uploadId, [
            'batch_id' => $batchId,
            'client_key' => '0',
            'received_bytes' => 100,
        ]);
        $service->syncFromEncryptMeta(3, [
            'batch_id' => $batchId,
            'task_id' => $taskId,
            'upload_id' => $uploadId,
            'status' => 'running',
            'cipher_done' => 150,
            'cipher_total' => 200,
        ]);
        $mid = $service->detail(3, $batchId, 0, 1);
        self::assertNotNull($mid);
        self::assertSame(75, $mid['items'][0]['encryptBytes']);
        self::assertSame(87, $mid['task']['percent']);

        $service->syncFromEncryptMeta(3, [
            'batch_id' => $batchId,
            'task_id' => $taskId,
            'upload_id' => $uploadId,
            'status' => 'failed',
            'plain_done' => 40,
            'error_key' => 'files.flash.upload_invalid',
        ]);
        $service->syncFromEncryptMeta(3, [
            'batch_id' => $batchId,
            'task_id' => $taskId,
            'upload_id' => $uploadId,
            'status' => 'running',
            'plain_done' => 100,
        ]);
        $failed = $service->finish(3, $batchId, UploadBatchService::STATUS_DONE);
        self::assertSame(UploadBatchService::STATUS_FAILED, $failed['status']);
        self::assertLessThan(100, $failed['percent']);
        $page = $service->detail(3, $batchId, 0, 1);
        self::assertNotNull($page);
        self::assertSame(100, $page['items'][0]['uploadBytes']);
        self::assertSame(75, $page['items'][0]['encryptBytes']);

        $ignored = $service->toOperationArray([
            'batch_id' => str_repeat('c', 32),
            'status' => 'running',
            'percent' => 99,
            'items' => [
                ['expectedBytes' => 100, 'uploadBytes' => 0, 'encryptBytes' => 0, 'phase' => 'pending', 'percent' => 99],
            ],
        ]);
        self::assertSame(0, $ignored['percent']);
        self::assertSame(200, $ignored['payload']['workTotal']);
    }

    /**
     * @brief Disk budget counts waiting plaintext and the active cipher temp, then refuses without touching the manifest.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testPipelineAdmissionWaitsWhenDiskCannotHoldTheNextFile(): void
    {
        $service = new UploadBatchService($this->tmpRoot);
        $created = $service->create(4, [
            ['clientKey' => '0', 'displayName' => 'a.bin', 'relativePath' => '', 'expectedBytes' => 100],
            ['clientKey' => '1', 'displayName' => 'b.bin', 'relativePath' => '', 'expectedBytes' => 50],
        ], '2 fichiers', 1000);
        $batchId = (string) $created['taskId'];
        $this->rewriteItems(4, $batchId, [
            ['clientKey' => '0', 'displayName' => 'a.bin', 'expectedBytes' => 100, 'uploadBytes' => 80, 'encryptBytes' => 30, 'phase' => 'encrypting'],
            ['clientKey' => '1', 'displayName' => 'b.bin', 'expectedBytes' => 50, 'uploadBytes' => 0, 'encryptBytes' => 0, 'phase' => 'pending'],
        ]);
        $budget = UploadBatchService::pipelineBudgetBytes([
            ['phase' => 'done', 'uploadBytes' => 100, 'encryptBytes' => 100],
            ['phase' => 'failed', 'uploadBytes' => 40, 'encryptBytes' => 0],
            ['phase' => 'encrypting', 'uploadBytes' => 80, 'encryptBytes' => 30],
            ['phase' => 'cancelled', 'uploadBytes' => 10, 'encryptBytes' => 10],
        ], 50);
        self::assertSame(120 + 30 + 50 + 16777216, $budget);
        self::assertSame(100 + 50, UploadBatchService::remainingCipherBytes([
            ['phase' => 'done', 'expectedBytes' => 80],
            ['phase' => 'failed', 'expectedBytes' => 40],
            ['phase' => 'cancelled', 'expectedBytes' => 10],
            ['phase' => 'encrypting', 'expectedBytes' => 100],
            ['phase' => 'pending', 'expectedBytes' => 50],
        ]));

        $needed = UploadBatchService::pipelineBudgetBytes([
            ['phase' => 'encrypting', 'uploadBytes' => 80, 'encryptBytes' => 30],
            ['phase' => 'pending', 'uploadBytes' => 0, 'encryptBytes' => 0],
        ], 50);
        try {
            $service->assertPipelineAdmission(4, $batchId, 50, $needed - 1);
            self::fail('Expected a disk wait.');
        } catch (\RuntimeException $e) {
            self::assertSame(UploadBatchService::EXCEPTION_DISK_WAIT, $e->getMessage());
        }
        $still = $service->detail(4, $batchId, 0, 10);
        self::assertNotNull($still);
        self::assertSame('encrypting', $still['items'][0]['phase']);
        self::assertSame('pending', $still['items'][1]['phase']);
        $service->assertPipelineAdmission(4, $batchId, 50, $needed);
    }

    /**
     * @brief A cancelling or closed batch refuses a new encrypt job and stays writable only while cancelling.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testEncryptIsRefusedWhenTheBatchIsCancellingOrClosed(): void
    {
        $service = new UploadBatchService($this->tmpRoot);
        $created = $service->create(4, [
            ['clientKey' => '0', 'displayName' => 'empty.bin', 'relativePath' => '', 'expectedBytes' => 0],
        ], '1 fichier', 1000);
        $batchId = (string) $created['taskId'];
        $service->assertEncryptAllowed(4, $batchId);

        $this->rewriteStatus(4, $batchId, UploadBatchService::STATUS_CANCELLING);
        $service->noteEmptyItem(4, $batchId, '0');
        $open = $service->detail(4, $batchId, 0, 10);
        self::assertNotNull($open);
        self::assertSame('done', $open['items'][0]['phase']);
        $view = $service->toOperationArray([
            'batch_id' => $batchId,
            'status' => UploadBatchService::STATUS_CANCELLING,
            'items' => [],
        ]);
        self::assertSame(UploadBatchService::STATUS_CANCELLING, $view['status']);
        self::assertTrue($view['cancelSupported']);
        try {
            $service->assertEncryptAllowed(4, $batchId);
            self::fail('Expected encrypt to be refused.');
        } catch (\RuntimeException $e) {
            self::assertSame(UploadBatchService::EXCEPTION_ENCRYPT_REFUSED, $e->getMessage());
        }
        try {
            $service->assertAcceptingSessions(4, $batchId);
            self::fail('Expected new sessions to be refused.');
        } catch (\RuntimeException $e) {
            self::assertSame('upload_batch.not_running', $e->getMessage());
        }

        $this->rewriteStatus(4, $batchId, UploadBatchService::STATUS_CANCELLED);
        try {
            $service->assertEncryptAllowed(4, $batchId);
            self::fail('Expected a closed batch to refuse encrypt.');
        } catch (\RuntimeException $e) {
            self::assertSame(UploadBatchService::EXCEPTION_ENCRYPT_REFUSED, $e->getMessage());
        }
    }

    /**
     * @brief Cancel freezes unfinished items, keeps done and failed rows, and does not rewrite a closed snapshot.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testCancelFreezesTheManifestWithoutTouchingDoneOrFailedItems(): void
    {
        $service = new UploadBatchService($this->tmpRoot);
        $created = $service->create(4, [
            ['clientKey' => '0', 'displayName' => 'done.bin', 'relativePath' => 'a/done.bin', 'expectedBytes' => 100],
            ['clientKey' => '1', 'displayName' => 'failed.bin', 'relativePath' => '', 'expectedBytes' => 40],
            ['clientKey' => '2', 'displayName' => 'up.bin', 'relativePath' => '', 'expectedBytes' => 80],
            ['clientKey' => '3', 'displayName' => 'wait.bin', 'relativePath' => '', 'expectedBytes' => 20],
        ], '4 fichiers', 1000);
        $batchId = (string) $created['taskId'];
        $this->rewriteItems(4, $batchId, [
            ['clientKey' => '0', 'displayName' => 'done.bin', 'relativePath' => 'a/done.bin', 'expectedBytes' => 100, 'uploadBytes' => 100, 'encryptBytes' => 100, 'phase' => 'done'],
            ['clientKey' => '1', 'displayName' => 'failed.bin', 'relativePath' => '', 'expectedBytes' => 40, 'uploadBytes' => 40, 'encryptBytes' => 0, 'phase' => 'failed'],
            ['clientKey' => '2', 'displayName' => 'up.bin', 'relativePath' => '', 'expectedBytes' => 80, 'uploadBytes' => 30, 'encryptBytes' => 0, 'phase' => 'uploading', 'uploadId' => str_repeat('a', 32), 'fallbackUploadId' => str_repeat('b', 32)],
            ['clientKey' => '3', 'displayName' => 'wait.bin', 'relativePath' => '', 'expectedBytes' => 20, 'uploadBytes' => 0, 'encryptBytes' => 0, 'phase' => 'pending'],
        ]);

        $marked = $service->markCancelling(4, $batchId);
        self::assertSame(UploadBatchService::STATUS_CANCELLING, $marked['status']);
        self::assertNull($marked['finishedAt']);
        self::assertTrue($marked['cancelSupported']);
        try {
            $service->assertEncryptAllowed(4, $batchId);
            self::fail('Expected encrypt to be refused while cancelling.');
        } catch (\RuntimeException $e) {
            self::assertSame(UploadBatchService::EXCEPTION_ENCRYPT_REFUSED, $e->getMessage());
        }

        $counts = UploadBatchService::cancelledHistoryCounts([
            ['phase' => 'done'],
            ['phase' => 'failed'],
            ['phase' => 'uploading'],
            ['phase' => 'pending'],
        ]);
        self::assertSame(['done' => 1, 'cancelled' => 2, 'failed' => 1], $counts);

        $frozen = $service->freezeCancelled(4, $batchId, '1 livrés, 2 annulés, 1 en échec');
        self::assertSame(UploadBatchService::STATUS_CANCELLED, $frozen['status']);
        self::assertNotNull($frozen['finishedAt']);
        self::assertFalse($frozen['cancelSupported']);
        self::assertSame('1 livrés, 2 annulés, 1 en échec', $frozen['label']);
        self::assertSame(2 * (100 + 40 + 80 + 20), $frozen['payload']['workTotal']);
        $page = $service->detail(4, $batchId, 0, 10);
        self::assertNotNull($page);
        self::assertSame('done', $page['items'][0]['phase']);
        self::assertSame(100, $page['items'][0]['encryptBytes']);
        self::assertSame('a/done.bin', $page['items'][0]['relativePath']);
        self::assertSame('failed', $page['items'][1]['phase']);
        self::assertSame(40, $page['items'][1]['uploadBytes']);
        self::assertSame('cancelled', $page['items'][2]['phase']);
        self::assertSame(30, $page['items'][2]['uploadBytes']);
        self::assertSame(str_repeat('b', 32), $page['items'][2]['fallbackUploadId']);
        self::assertSame('cancelled', $page['items'][3]['phase']);

        $path = $this->tmpRoot.'/var/ops/upload_batch/4/'.$batchId.'.json';
        $raw = (string) file_get_contents($path);
        $again = $service->freezeCancelled(4, $batchId, 'autre libellé');
        self::assertSame($raw, (string) file_get_contents($path));
        self::assertSame($frozen['finishedAt'], $again['finishedAt']);
        self::assertSame('1 livrés, 2 annulés, 1 en échec', $again['label']);
    }

    /**
     * @brief A terminal batch leaves the operations list one day after finished_at. The check does not delete a file.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testTerminalBatchDropsFromTheListAfterOneDay(): void
    {
        $old = time() - OpsRetention::TERMINAL_SECONDS - 5;
        self::assertFalse(OpsRetention::isOpsTaskVisible([
            'type' => UploadBatchService::TYPE,
            'status' => UploadBatchService::STATUS_CANCELLED,
            'finishedAt' => $old,
        ]));
        self::assertFalse(OpsRetention::isOpsTaskVisible([
            'type' => UploadBatchService::TYPE,
            'status' => UploadBatchService::STATUS_DONE,
            'finishedAt' => $old,
        ]));
        self::assertTrue(OpsRetention::isOpsTaskVisible([
            'type' => UploadBatchService::TYPE,
            'status' => UploadBatchService::STATUS_CANCELLED,
            'finishedAt' => time() - 30,
        ]));
        self::assertSame(86400, OpsRetention::TERMINAL_SECONDS);
    }

    /**
     * @brief Replace manifest items in the snapshot file.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id.
     * @param list<array<string, mixed>> $items Replacement items.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function rewriteItems(int $ownerUserId, string $batchId, array $items): void
    {
        $path = $this->tmpRoot.'/var/ops/upload_batch/'.$ownerUserId.'/'.$batchId.'.json';
        /** @var array<string, mixed> $snapshot */
        $snapshot = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $snapshot['items'] = $items;
        file_put_contents($path, json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    /**
     * @brief Replace the snapshot status without going through finish.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id.
     * @param string $status Replacement status.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function rewriteStatus(int $ownerUserId, string $batchId, string $status): void
    {
        $path = $this->tmpRoot.'/var/ops/upload_batch/'.$ownerUserId.'/'.$batchId.'.json';
        /** @var array<string, mixed> $snapshot */
        $snapshot = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $snapshot['status'] = $status;
        file_put_contents($path, json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    /**
     * @brief Active batch count and concurrent ceiling gate new lots.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testConcurrentSlotLimitCountsRunningAndCancellingBatches(): void
    {
        $service = new UploadBatchService($this->tmpRoot);
        $item = [
            'clientKey' => '0',
            'displayName' => 'a.bin',
            'relativePath' => '',
            'expectedBytes' => 12,
        ];
        $service->create(9, [$item], 'lot', 1000);
        self::assertSame(1, $service->countActiveForOwner(9));
        $service->assertConcurrentSlotAvailable(9, 2);
        $service->create(9, [$item], 'lot 2', 1000);
        self::assertSame(2, $service->countActiveForOwner(9));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(UploadBatchService::EXCEPTION_CONCURRENT_LIMIT);
        $service->assertConcurrentSlotAvailable(9, 2);
    }
}
