<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\ChunkUploadOpsService;
use App\Service\File\OpsRetention;
use App\Service\File\UploadEncryptJobService;
use PHPUnit\Framework\TestCase;

/**
 * @brief BACKLOG-OPT-2 — integration tests for OperationsListService::listForOwner.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class OperationsListServiceListForOwnerIntegrationTest extends TestCase
{
    use OperationsListServiceIntegrationTestKit;

    private string $tmpRoot = '';

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir().'/stu_list_integ_'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->rmTreeForIntegration($this->tmpRoot);
    }

    /**
     * @brief Scenario A — expired terminal task absent from list.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testScenarioAExpiredTerminalTaskAbsentFromList(): void
    {
        $owner = self::LIST_INTEG_OWNER_ID;
        $uploadId = str_repeat('a', 32);
        $this->writeChunkSnapshotForIntegration(
            $this->tmpRoot,
            $owner,
            $uploadId,
            ChunkUploadOpsService::STATUS_DONE,
            $this->expiredFinishedAtForIntegration(),
        );
        $tasks = $this->buildListServiceForIntegration($this->tmpRoot)
            ->listForOwner($owner, self::LIST_INTEG_ACTOR_ID);
        self::assertNull($this->findTaskByIdForIntegration($tasks, $uploadId));
    }

    /**
     * @brief Scenario B — recent terminal task remains visible.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testScenarioBRecentTerminalTaskRemainsVisible(): void
    {
        $owner = self::LIST_INTEG_OWNER_ID;
        $uploadId = str_repeat('b', 32);
        $this->writeChunkSnapshotForIntegration(
            $this->tmpRoot,
            $owner,
            $uploadId,
            ChunkUploadOpsService::STATUS_FAILED,
            $this->recentFinishedAtForIntegration(),
        );
        $tasks = $this->buildListServiceForIntegration($this->tmpRoot)
            ->listForOwner($owner, self::LIST_INTEG_ACTOR_ID);
        $row = $this->findTaskByIdForIntegration($tasks, $uploadId);
        self::assertNotNull($row);
        self::assertSame(ChunkUploadOpsService::STATUS_FAILED, $row['status']);
    }

    /**
     * @brief Scenario C — running job with stale updated_at remains visible while meta still on disk.
     * @note created_at stays within RUNNING_SESSION purge window so lazy purge does not unlink the meta.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testScenarioCOldRunningTaskRemainsVisible(): void
    {
        $owner = self::LIST_INTEG_OWNER_ID;
        $taskId = str_repeat('c', 32);
        $this->writeEncryptJobMetaForIntegration(
            $this->tmpRoot,
            $owner,
            $taskId,
            UploadEncryptJobService::STATUS_RUNNING,
            null,
            [
                'created_at' => time() - 3600,
                'updated_at' => time() - OpsRetention::TERMINAL_SECONDS - 5000,
            ],
        );
        $tasks = $this->buildListServiceForIntegration($this->tmpRoot)
            ->listForOwner($owner, self::LIST_INTEG_ACTOR_ID);
        $row = $this->findTaskByIdForIntegration($tasks, $taskId);
        self::assertNotNull($row);
        self::assertSame(UploadEncryptJobService::STATUS_RUNNING, $row['status']);
    }

    /**
     * @brief Scenario D — expired terminal archive not listed.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testScenarioDExpiredArchiveNotInList(): void
    {
        $owner = self::LIST_INTEG_OWNER_ID;
        $expiredToken = str_repeat('d', 64);
        $recentToken = str_repeat('e', 64);
        $archives = [
            $this->makeReadyArchiveForIntegration($expiredToken, $this->expiredFinishedAtForIntegration()),
            $this->makeReadyArchiveForIntegration($recentToken, $this->recentFinishedAtForIntegration()),
        ];
        $tasks = $this->buildListServiceForIntegration($this->tmpRoot, $archives)
            ->listForOwner($owner, self::LIST_INTEG_ACTOR_ID);
        self::assertNull($this->findTaskByIdForIntegration($tasks, $expiredToken));
        self::assertNotNull($this->findTaskByIdForIntegration($tasks, $recentToken));
    }

    /**
     * @brief Scenario E — expired task hidden while meta file remains on disk.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testScenarioEExpiredTaskHiddenWhenUnlinkBlocked(): void
    {
        $owner = self::LIST_INTEG_OWNER_ID;
        $uploadId = str_repeat('f', 32);
        $path = $this->writeChunkSnapshotForIntegration(
            $this->tmpRoot,
            $owner,
            $uploadId,
            ChunkUploadOpsService::STATUS_DONE,
            $this->expiredFinishedAtForIntegration(),
        );
        chmod($path, 0400);
        chmod(dirname($path), 0555);
        try {
            $tasks = $this->buildListServiceForIntegration($this->tmpRoot)
                ->listForOwner($owner, self::LIST_INTEG_ACTOR_ID);
            self::assertFileExists($path);
            self::assertNull($this->findTaskByIdForIntegration($tasks, $uploadId));
        } finally {
            chmod(dirname($path), 0777);
            chmod($path, 0644);
        }
    }

    /**
     * @brief Scenario F — chunk/encrypt dedup after TTL filter (active chunk hides encrypt).
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testScenarioFDedupAfterRetentionFilter(): void
    {
        $owner = self::LIST_INTEG_OWNER_ID;
        $uploadId = str_repeat('f', 32);
        $encryptTaskId = str_repeat('e', 32);
        $expiredUpload = str_repeat('d', 32);
        $this->writeChunkSnapshotForIntegration(
            $this->tmpRoot,
            $owner,
            $expiredUpload,
            ChunkUploadOpsService::STATUS_DONE,
            $this->expiredFinishedAtForIntegration(),
        );
        $this->writeChunkSessionForIntegration(
            $this->tmpRoot,
            $owner,
            $uploadId,
            [
                'owner_user_id' => $owner,
                'display_name' => 'live.bin',
                'expected_bytes' => 20,
                'received_bytes' => 5,
                'created_at' => time() - 1800,
            ],
        );
        $this->writeEncryptJobMetaForIntegration(
            $this->tmpRoot,
            $owner,
            $encryptTaskId,
            UploadEncryptJobService::STATUS_RUNNING,
            null,
            [
                'upload_id' => $uploadId,
                'created_at' => time() - 900,
            ],
        );
        $tasks = $this->buildListServiceForIntegration($this->tmpRoot)
            ->listForOwner($owner, self::LIST_INTEG_ACTOR_ID);
        self::assertNull($this->findTaskByIdForIntegration($tasks, $expiredUpload));
        self::assertNotNull($this->findTaskByIdForIntegration($tasks, $uploadId));
        self::assertNull($this->findTaskByIdForIntegration($tasks, $encryptTaskId));
        self::assertCount(1, $tasks);
        self::assertSame(ChunkUploadOpsService::TYPE, $tasks[0]['type']);
    }
}