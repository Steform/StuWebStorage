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
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @brief E5.3 chunk_upload lifecycle transitions and snapshot idempotence.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class ChunkUploadLifecycleTest extends TestCase
{
    private string $tmpRoot = '';

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir().'/stu_chunk_lifecycle_'.bin2hex(random_bytes(4));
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
    public function testTransitionActiveToDoneFailedCancelled(): void
    {
        $owner = 30;
        [$chunked, $ops] = $this->makeStack();
        foreach ([
            ['id' => str_repeat('3', 32), 'method' => 'transitionActiveToDone', 'status' => 'done', 'close' => false],
            ['id' => str_repeat('4', 32), 'method' => 'transitionActiveToFailed', 'status' => 'failed', 'close' => true],
            ['id' => str_repeat('5', 32), 'method' => 'transitionActiveToCancelled', 'status' => 'cancelled', 'close' => true],
        ] as $case) {
            $this->writeSession($owner, $case['id'], [
                'owner_user_id' => $owner,
                'display_name' => $case['status'].'.bin',
                'expected_bytes' => 100,
                'received_bytes' => 50,
                'created_at' => time() - 60,
            ]);
            $task = $ops->{$case['method']}($owner, $case['id'], [], $case['close']);
            self::assertSame($case['id'], $task['taskId']);
            self::assertSame($case['status'], $task['status']);
            self::assertSame(ChunkUploadOpsService::TYPE, $task['type']);
            if ($case['close']) {
                self::assertFileDoesNotExist($this->sessionPath($owner, $case['id']));
            } else {
                self::assertFileExists($this->sessionPath($owner, $case['id']));
            }
        }
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testRepeatedTerminalWriteIsIdempotent(): void
    {
        $owner = 31;
        $uploadId = str_repeat('6', 32);
        [, $ops] = $this->makeStack();
        $ctx = [
            'label' => 'a',
            'expected_bytes' => 10,
            'received_bytes' => 10,
            'finished_at' => time() - 10,
            'created_at' => time() - 20,
        ];
        $first = $ops->writeTerminalSnapshot($owner, $uploadId, ChunkUploadOpsService::STATUS_DONE, $ctx);
        $second = $ops->writeTerminalSnapshot($owner, $uploadId, ChunkUploadOpsService::STATUS_DONE, $ctx);
        self::assertSame($first['status'], $second['status']);
        self::assertSame($first['taskId'], $second['taskId']);
        $raw = (string) file_get_contents($this->snapshotPath($owner, $uploadId));
        self::assertStringContainsString('"status":"done"', str_replace(' ', '', $raw));
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testTerminalSnapshotCannotChangeStatus(): void
    {
        $owner = 32;
        $uploadId = str_repeat('7', 32);
        [, $ops] = $this->makeStack();
        $ops->writeTerminalSnapshot($owner, $uploadId, ChunkUploadOpsService::STATUS_DONE, [
            'label' => 'x',
            'expected_bytes' => 1,
            'received_bytes' => 1,
        ]);
        $blocked = $ops->transitionActiveToFailed($owner, $uploadId, ['error_key' => 'x'], false);
        self::assertSame('done', $blocked['status']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testCancelActiveUploadForOwnerCommitsCancelledSnapshot(): void
    {
        $owner = 55;
        $uploadId = str_repeat('c', 32);
        [$chunked, $ops] = $this->makeStack();
        $this->writeSession($owner, $uploadId, [
            'owner_user_id' => $owner,
            'display_name' => 'stop.bin',
            'expected_bytes' => 200,
            'received_bytes' => 40,
            'created_at' => time() - 30,
        ]);
        $task = $chunked->cancelActiveUploadForOwner($owner, $uploadId);
        self::assertSame($uploadId, $task['taskId']);
        self::assertSame('cancelled', $task['status']);
        self::assertFileDoesNotExist($this->sessionPath($owner, $uploadId));
        $again = $chunked->cancelActiveUploadForOwner($owner, $uploadId);
        self::assertSame('cancelled', $again['status']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testTerminalSnapshotBlocksActiveListing(): void
    {
        $owner = 33;
        $uploadId = str_repeat('8', 32);
        [$chunked, $ops] = $this->makeStack();
        $this->writeSession($owner, $uploadId, [
            'owner_user_id' => $owner,
            'display_name' => 'ghost.bin',
            'expected_bytes' => 100,
            'received_bytes' => 10,
            'created_at' => time(),
        ]);
        $ops->transitionActiveToCancelled($owner, $uploadId, [], false);
        $chunked->abortSession($owner, $uploadId);
        $this->writeSession($owner, $uploadId, [
            'owner_user_id' => $owner,
            'display_name' => 'ghost.bin',
            'expected_bytes' => 100,
            'received_bytes' => 10,
            'created_at' => time(),
        ]);
        self::assertCount(0, $chunked->listActiveOpsForOwner($owner));
        self::assertCount(1, $ops->listUploadOpsForOwner($owner));
        self::assertSame('cancelled', $ops->listUploadOpsForOwner($owner)[0]['status']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testSnapshotWriteFailurePreservesSession(): void
    {
        $owner = 34;
        $uploadId = str_repeat('9', 32);
        [$chunked, $ops] = $this->makeStack();
        $this->writeSession($owner, $uploadId, [
            'owner_user_id' => $owner,
            'display_name' => 'fail.bin',
            'expected_bytes' => 1,
            'received_bytes' => 0,
            'created_at' => time(),
        ]);
        $snapDir = $this->tmpRoot.'/var/ops/chunk_upload/'.$owner;
        $this->ensureDirectory($snapDir);
        chmod($snapDir, 0555);
        try {
            $ops->transitionActiveToFailed($owner, $uploadId, [], true);
            self::fail('Expected write failure');
        } catch (\RuntimeException) {
            self::assertFileExists($this->sessionPath($owner, $uploadId));
        } finally {
            if (is_dir($snapDir)) {
                chmod($snapDir, 0777);
            }
        }
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testAbandonedSessionProducesCancelledSnapshot(): void
    {
        $owner = 35;
        $uploadId = str_repeat('a', 32);
        [$chunked, $ops] = $this->makeStack();
        $this->writeSession($owner, $uploadId, [
            'owner_user_id' => $owner,
            'display_name' => 'old.bin',
            'expected_bytes' => 1,
            'received_bytes' => 0,
            'created_at' => time() - OpsRetention::RUNNING_SESSION_SECONDS - 3600,
        ]);
        $chunked->listActiveOpsForOwner($owner);
        self::assertFileDoesNotExist($this->sessionPath($owner, $uploadId));
        $listed = $ops->listUploadOpsForOwner($owner);
        self::assertCount(1, $listed);
        self::assertSame('cancelled', $listed[0]['status']);
        self::assertSame(ChunkUploadOpsService::ERROR_KEY_SESSION_EXPIRED, $listed[0]['errorKey']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testOwnerMismatchRejectedOnTransition(): void
    {
        $uploadId = str_repeat('b', 32);
        $this->writeSession(40, $uploadId, [
            'owner_user_id' => 99,
            'display_name' => 'x',
            'expected_bytes' => 1,
            'received_bytes' => 0,
            'created_at' => time(),
        ]);
        [, $ops] = $this->makeStack();
        $this->expectException(\InvalidArgumentException::class);
        $ops->transitionActiveToCancelled(40, $uploadId, [], true);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testConcurrentTerminalCommitKeepsSingleStatus(): void
    {
        $owner = 41;
        $uploadId = str_repeat('c', 32);
        [, $ops] = $this->makeStack();
        $ctx = ['label' => 'race', 'expected_bytes' => 1, 'received_bytes' => 1];
        $a = $ops->writeTerminalSnapshot($owner, $uploadId, ChunkUploadOpsService::STATUS_DONE, $ctx);
        $b = $ops->writeTerminalSnapshot($owner, $uploadId, ChunkUploadOpsService::STATUS_FAILED, $ctx);
        self::assertSame('done', $a['status']);
        self::assertSame('done', $b['status']);
    }

    /**
     * @return array{0: ChunkedUploadService, 1: ChunkUploadOpsService}
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeStack(): array
    {
        $chunked = $this->makeChunkedService(null);
        $ops = new ChunkUploadOpsService($this->tmpRoot, $chunked, new NullLogger());
        $chunked = $this->makeChunkedService($ops);

        return [$chunked, new ChunkUploadOpsService($this->tmpRoot, $chunked, new NullLogger())];
    }

    /**
     * @param ChunkUploadOpsService|null $ops Ops service.
     * @return ChunkedUploadService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeChunkedService(?ChunkUploadOpsService $ops): ChunkedUploadService
    {
        return new ChunkedUploadService(
            $this->createMock(\App\Service\Share\FolderTreeService::class),
            new \App\Service\File\UserStorageQuotaService(
                $this->createMock(SharedFileRepository::class),
                $this->createMock(UserRepository::class),
            ),
            new ServerDiskSpaceService($this->tmpRoot),
            new UploadDiagnosticLogger(new NullLogger(), $this->tmpRoot),
            $this->tmpRoot,
            4194304,
            chunkBytesFallback: 1048576,
            chunkBytesMin: 262144,
            chunkTimeBudgetMs: 25000,
            chunkUploadOpsService: $ops,
        );
    }

    /**
     * @param int $owner Owner id.
     * @param string $uploadId Upload id.
     * @param array<string, mixed> $meta Meta.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function writeSession(int $owner, string $uploadId, array $meta): void
    {
        $path = $this->sessionPath($owner, $uploadId);
        $this->ensureDirectory(dirname($path));
        file_put_contents($path, json_encode($meta, JSON_THROW_ON_ERROR));
    }

    /**
     * @brief Create a directory when it is missing, without warning if it already exists.
     * @param string $directory Absolute directory path.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }
        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create directory: '.$directory);
        }
    }

    private function sessionPath(int $owner, string $uploadId): string
    {
        return $this->tmpRoot.'/var/chunk_upload/'.$owner.'/'.$uploadId.'.json';
    }

    private function snapshotPath(int $owner, string $uploadId): string
    {
        return $this->tmpRoot.'/var/ops/chunk_upload/'.$owner.'/'.$uploadId.'.json';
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