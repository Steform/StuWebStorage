<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Repository\SharedFileRepository;
use App\Repository\UserRepository;
use App\Service\Admin\ServerDiskSpaceService;
use App\Service\Audit\UploadDiagnosticLogger;
use App\Service\File\ChunkedUploadService;
use App\Service\File\ChunkUploadOpsService;
use App\Service\File\OpsRetention;
use App\Service\File\UserStorageQuotaService;
use App\Service\Share\FolderTreeService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @brief E5.2 active chunk session OPS listing.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class ChunkUploadActiveOpsTest extends TestCase
{
    private string $tmpRoot = '';

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir().'/stu_chunk_active_'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->rmTree($this->tmpRoot);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testActiveSessionListedAsChunkUploadWithUploadIdTaskId(): void
    {
        $owner = 10;
        $uploadId = str_repeat('d', 32);
        $this->writeSessionMeta($owner, $uploadId, [
            'owner_user_id' => $owner,
            'display_name' => 'video.mp4',
            'expected_bytes' => 2000,
            'received_bytes' => 500,
            'folder_retain_id' => 3,
            'created_at' => time() - 30,
        ]);
        $chunked = $this->makeChunkedService();
        $listed = $chunked->listActiveOpsForOwner($owner);

        self::assertCount(1, $listed);
        self::assertSame($uploadId, $listed[0]['taskId']);
        self::assertSame(ChunkUploadOpsService::TYPE, $listed[0]['type']);
        self::assertContains($listed[0]['status'], ['pending', 'running']);
        self::assertSame(25, $listed[0]['percent']);
        self::assertTrue($listed[0]['cancelSupported']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testListUploadOpsDeduplicatesActiveWhenTerminalSnapshotExists(): void
    {
        $owner = 11;
        $uploadId = str_repeat('e', 32);
        $this->writeSessionMeta($owner, $uploadId, [
            'owner_user_id' => $owner,
            'display_name' => 'dup.bin',
            'expected_bytes' => 100,
            'received_bytes' => 100,
            'created_at' => time() - 10,
        ]);
        $chunked = $this->makeChunkedService();
        $ops = new ChunkUploadOpsService($this->tmpRoot, $chunked, new NullLogger());
        $finishedAt = time() - 120;
        $ops->writeTerminalSnapshot($owner, $uploadId, ChunkUploadOpsService::STATUS_DONE, [
            'label' => 'dup.bin',
            'expected_bytes' => 100,
            'received_bytes' => 100,
            'finished_at' => $finishedAt,
            'created_at' => $finishedAt - 60,
        ]);

        $merged = $ops->listUploadOpsForOwner($owner);
        $ids = array_map(static fn (array $r): string => (string) ($r['taskId'] ?? ''), $merged);
        self::assertSame([$uploadId], array_values(array_unique($ids)));
        self::assertSame('done', $merged[0]['status']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testWrongOwnerInMetaNotListedForRequestedOwner(): void
    {
        $uploadId = str_repeat('f', 32);
        $this->writeSessionMeta(20, $uploadId, [
            'owner_user_id' => 99,
            'display_name' => 'secret.dat',
            'expected_bytes' => 10,
            'received_bytes' => 1,
            'created_at' => time(),
        ]);
        $chunked = $this->makeChunkedService();
        self::assertCount(0, $chunked->listActiveOpsForOwner(20));
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testUnreadableOrInvalidMetaSkipped(): void
    {
        $owner = 21;
        $dir = $this->tmpRoot.'/var/chunk_upload/'.$owner;
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/'.str_repeat('0', 32).'.json', '{not json');
        file_put_contents($dir.'/bad-id.json', '{"owner_user_id":21,"created_at":'.time().'}');
        $chunked = $this->makeChunkedService();
        self::assertCount(0, $chunked->listActiveOpsForOwner($owner));
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testExpiredSessionRemovedBeforeActiveList(): void
    {
        $owner = 22;
        $uploadId = str_repeat('1', 32);
        $this->writeSessionMeta($owner, $uploadId, [
            'owner_user_id' => $owner,
            'display_name' => 'old.bin',
            'expected_bytes' => 1,
            'received_bytes' => 0,
            'created_at' => time() - OpsRetention::RUNNING_SESSION_SECONDS - 120,
        ]);
        $chunked = $this->makeChunkedService(null);
        $ops = new ChunkUploadOpsService($this->tmpRoot, $chunked, new NullLogger());
        $chunked = $this->makeChunkedService($ops);
        $ops = new ChunkUploadOpsService($this->tmpRoot, $chunked, new NullLogger());
        self::assertCount(0, $chunked->listActiveOpsForOwner($owner));
        self::assertFileDoesNotExist($this->sessionMetaPath($owner, $uploadId));
        $listed = $ops->listUploadOpsForOwner($owner);
        self::assertCount(1, $listed);
        self::assertSame('cancelled', $listed[0]['status']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testE51TerminalSnapshotsStillListedViaListUploadOps(): void
    {
        $owner = 23;
        $uploadId = str_repeat('2', 32);
        $chunked = $this->makeChunkedService();
        $ops = new ChunkUploadOpsService($this->tmpRoot, $chunked, new NullLogger());
        $finishedAt = time() - 300;
        $ops->writeTerminalSnapshot($owner, $uploadId, ChunkUploadOpsService::STATUS_FAILED, [
            'label' => 'x',
            'expected_bytes' => 1,
            'received_bytes' => 0,
            'finished_at' => $finishedAt,
            'created_at' => $finishedAt - 5,
            'error_key' => 'files.upload.error.generic',
        ]);
        $listed = $ops->listUploadOpsForOwner($owner);
        self::assertCount(1, $listed);
        self::assertSame('failed', $listed[0]['status']);
        self::assertSame(ChunkUploadOpsService::TYPE, $listed[0]['type']);
    }

    /**
     * @param int $owner Owner id.
     * @param string $uploadId Upload id.
     * @param array<string, mixed> $meta Meta payload.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function writeSessionMeta(int $owner, string $uploadId, array $meta): void
    {
        $path = $this->sessionMetaPath($owner, $uploadId);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($path, json_encode($meta, JSON_THROW_ON_ERROR));
    }

    /**
     * @param int $owner Owner id.
     * @param string $uploadId Upload id.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function sessionMetaPath(int $owner, string $uploadId): string
    {
        return $this->tmpRoot.'/var/chunk_upload/'.$owner.'/'.$uploadId.'.json';
    }

    /**
     * @return ChunkedUploadService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeChunkedService(?ChunkUploadOpsService $ops = null): ChunkedUploadService
    {
        return new ChunkedUploadService(
            $this->createMock(FolderTreeService::class),
            new UserStorageQuotaService(
                $this->createMock(SharedFileRepository::class),
                $this->createMock(UserRepository::class),
            ),
            new ServerDiskSpaceService($this->tmpRoot),
            new UploadDiagnosticLogger(new NullLogger(), $this->tmpRoot),
            $this->tmpRoot,
            4194304,
            chunkUploadOpsService: $ops,
        );
    }

    private function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            if (is_dir($path)) {
                $this->rmTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}