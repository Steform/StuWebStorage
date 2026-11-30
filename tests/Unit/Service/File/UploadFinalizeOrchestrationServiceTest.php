<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\User;
use App\Repository\FolderAncestorRepository;
use App\Repository\FolderRepository;
use App\Repository\SharedFileRepository;
use App\Repository\UserRepository;
use App\Service\Share\FolderAncestorService;
use App\Service\Admin\ServerDiskSpaceService;
use App\Service\Audit\UploadDiagnosticLogger;
use App\Service\File\ChunkedUploadService;
use App\Service\File\ChunkUploadOpsService;
use App\Service\File\FileEncryptionService;
use App\Service\File\FolderPathMaterializerService;
use App\Service\File\OperationsChunkEncryptDedup;
use App\Service\File\OperationsListService;
use App\Service\File\UploadEncryptJobService;
use App\Service\File\UploadFinalizeOrchestrationService;
use App\Service\File\UserStorageQuotaService;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Share\FolderTreeService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @brief E5.6 finalize upload ↔ chunk_upload terminal snapshots.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class UploadFinalizeOrchestrationServiceTest extends TestCase
{
    private string $tmpRoot = '';

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir().'/stu_finalize_'.bin2hex(random_bytes(4));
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
    public function testSuccessfulFinalizeWritesDoneSnapshotWithEncryptTaskId(): void
    {
        $owner = 40;
        $uploadId = str_repeat('a', 32);
        $this->writeCompleteSession($owner, $uploadId, 128);
        $orchestrator = $this->makeOrchestrator();
        $task = $orchestrator->finalizeAndStartEncrypt($owner, $uploadId, 1_000_000);
        $encryptTaskId = (string) $task['taskId'];
        self::assertNotSame($uploadId, $encryptTaskId);
        $snapshot = $this->snapshotMeta($owner, $uploadId);
        self::assertSame('done', $snapshot['status']);
        self::assertSame($encryptTaskId, $snapshot['encrypt_task_id']);
        self::assertGreaterThan(0, (int) ($snapshot['finished_at'] ?? 0));
        self::assertFileExists($this->sessionPath($owner, $uploadId));
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testFailedFinalizeWritesFailedSnapshotAndNoEncryptJob(): void
    {
        $owner = 41;
        $uploadId = str_repeat('b', 32);
        $this->writeIncompleteSession($owner, $uploadId);
        $orchestrator = $this->makeOrchestrator();
        try {
            $orchestrator->finalizeAndStartEncrypt($owner, $uploadId, 1_000_000);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('chunk_upload.incomplete', $e->getMessage());
        }
        $snapshot = $this->snapshotMeta($owner, $uploadId);
        self::assertSame('failed', $snapshot['status']);
        self::assertSame('chunk_upload.incomplete', $snapshot['error_key']);
        self::assertFileDoesNotExist($this->sessionPath($owner, $uploadId));
        self::assertCount(0, glob($this->tmpRoot.'/var/tasks/'.$owner.'/*.json') ?: []);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testEncryptJobFailedDoesNotChangeUploadSnapshotDone(): void
    {
        $owner = 42;
        $uploadId = str_repeat('c', 32);
        $this->writeCompleteSession($owner, $uploadId, 64);
        $encrypt = $this->makeEncryptService();
        $ops = $this->makeOpsService();
        $orchestrator = new UploadFinalizeOrchestrationService(
            $ops,
            $encrypt,
            new UploadDiagnosticLogger(new NullLogger(), $this->tmpRoot),
        );
        $task = $orchestrator->finalizeAndStartEncrypt($owner, $uploadId, 1_000_000);
        $taskId = (string) $task['taskId'];
        $metaPath = $this->tmpRoot.'/var/tasks/'.$owner.'/'.$taskId.'.json';
        /** @var array<string, mixed> $meta */
        $meta = json_decode((string) file_get_contents($metaPath), true, 512, JSON_THROW_ON_ERROR);
        $meta['status'] = UploadEncryptJobService::STATUS_FAILED;
        $meta['error_key'] = 'files.flash.storage_failed';
        $meta['finished_at'] = time();
        file_put_contents($metaPath, json_encode($meta, JSON_THROW_ON_ERROR));
        $snapshot = $this->snapshotMeta($owner, $uploadId);
        self::assertSame('done', $snapshot['status']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testDoubleFinalizeCreatesOnlyOneEncryptJobAndPreservesSnapshot(): void
    {
        $owner = 43;
        $uploadId = str_repeat('d', 32);
        $this->writeCompleteSession($owner, $uploadId, 32);
        $orchestrator = $this->makeOrchestrator();
        $first = $orchestrator->finalizeAndStartEncrypt($owner, $uploadId, 1_000_000);
        $before = $this->snapshotMeta($owner, $uploadId);
        $second = $orchestrator->finalizeAndStartEncrypt($owner, $uploadId, 1_000_000);
        $after = $this->snapshotMeta($owner, $uploadId);
        self::assertSame('done', $after['status']);
        self::assertSame($before['finished_at'], $after['finished_at']);
        self::assertSame($first['taskId'], $second['taskId']);
        self::assertNotSame($uploadId, $first['taskId']);
        self::assertCount(1, glob($this->tmpRoot.'/var/tasks/'.$owner.'/*.json') ?: []);
        self::assertSame($first['taskId'], $after['encrypt_task_id']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testRetryFinalizeAfterMissingSnapshotRestoresLinkWithoutDuplicateJob(): void
    {
        $owner = 46;
        $uploadId = str_repeat('7', 32);
        $this->writeCompleteSession($owner, $uploadId, 48);
        $orchestrator = $this->makeOrchestrator();
        $first = $orchestrator->finalizeAndStartEncrypt($owner, $uploadId, 1_000_000);
        @unlink($this->snapshotPath($owner, $uploadId));
        self::assertFileDoesNotExist($this->snapshotPath($owner, $uploadId));
        $second = $orchestrator->finalizeAndStartEncrypt($owner, $uploadId, 1_000_000);
        self::assertSame($first['taskId'], $second['taskId']);
        self::assertCount(1, glob($this->tmpRoot.'/var/tasks/'.$owner.'/*.json') ?: []);
        $restored = $this->snapshotMeta($owner, $uploadId);
        self::assertSame('done', $restored['status']);
        self::assertSame($first['taskId'], $restored['encrypt_task_id']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testOwnerMismatchOnSessionRejected(): void
    {
        $uploadId = str_repeat('e', 32);
        $this->writeCompleteSession(44, $uploadId, 16);
        $orchestrator = $this->makeOrchestrator();
        try {
            $orchestrator->finalizeAndStartEncrypt(99, $uploadId, 1_000_000);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException) {
        }
        self::assertFileDoesNotExist($this->snapshotPath(99, $uploadId));
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testFinalizeRejectedWhenTerminalSnapshotCancelled(): void
    {
        $owner = 47;
        $uploadId = str_repeat('8', 32);
        $ops = $this->makeOpsService();
        $ops->transitionActiveToCancelled(
            $owner,
            $uploadId,
            [
                'error_key' => ChunkUploadOpsService::ERROR_KEY_DEFAULT_CANCELLED,
                'label' => 'cancelled.bin',
                'expected_bytes' => 10,
                'received_bytes' => 0,
                'created_at' => time() - 60,
            ],
            false,
        );
        $orchestrator = $this->makeOrchestrator();
        try {
            $orchestrator->finalizeAndStartEncrypt($owner, $uploadId, 1_000_000);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame(ChunkUploadOpsService::ERROR_KEY_DEFAULT_CANCELLED, $e->getMessage());
        }
        self::assertCount(0, glob($this->tmpRoot.'/var/tasks/'.$owner.'/*.json') ?: []);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testA1ShowsChunkDoneAndEncryptFailedPairAfterFinalize(): void
    {
        $owner = 45;
        $uploadId = str_repeat('f', 32);
        $this->writeCompleteSession($owner, $uploadId, 32);
        $orchestrator = $this->makeOrchestrator();
        $encryptTask = $orchestrator->finalizeAndStartEncrypt($owner, $uploadId, 1_000_000);
        $ops = $this->makeOpsService();
        $chunkRow = $ops->toOperationArray($uploadId, $this->snapshotMeta($owner, $uploadId));
        $listService = (new \ReflectionClass(OperationsListService::class))->newInstanceWithoutConstructor();
        $normalizeEncrypt = new \ReflectionMethod(OperationsListService::class, 'normalizeEncrypt');
        $normalizeChunk = new \ReflectionMethod(OperationsListService::class, 'normalizeChunkUpload');
        $encryptRow = $normalizeEncrypt->invoke($listService, array_merge($encryptTask, [
            'status' => UploadEncryptJobService::STATUS_FAILED,
        ]));
        $chunkNorm = $normalizeChunk->invoke($listService, $chunkRow);
        $out = OperationsChunkEncryptDedup::filter([$chunkNorm, $encryptRow]);
        self::assertCount(2, $out);
    }

    /**
     * @return UploadFinalizeOrchestrationService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeOrchestrator(): UploadFinalizeOrchestrationService
    {
        return new UploadFinalizeOrchestrationService(
            $this->makeOpsService(),
            $this->makeEncryptService(),
            new UploadDiagnosticLogger(new NullLogger(), $this->tmpRoot),
        );
    }

    /**
     * @return ChunkUploadOpsService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeOpsService(): ChunkUploadOpsService
    {
        return new ChunkUploadOpsService($this->tmpRoot, $this->makeChunkedService(), new NullLogger());
    }

    /**
     * @return UploadEncryptJobService
     * @date 2026-11-27
     * @author Stephane H.
     */
    /**
     * @param ChunkUploadOpsService|null $ops Shared ops instance.
     * @return UploadEncryptJobService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeEncryptService(?ChunkUploadOpsService $ops = null): UploadEncryptJobService
    {
        $ops ??= $this->makeOpsService();
        $folderTree = $this->createMock(FolderTreeService::class);
        $folderTree->method('resolveCurrentFolder')->willReturn(null);
        $em = $this->createMock(EntityManagerInterface::class);
        $sharedFileRepository = $this->createMock(SharedFileRepository::class);
        $folderRepository = $this->createMock(FolderRepository::class);
        $ancestor = new FolderAncestorService(
            $em,
            $this->createMock(FolderAncestorRepository::class),
            $folderRepository,
            $folderTree,
        );
        $pathMat = new FolderPathMaterializerService($em, $sharedFileRepository, $folderRepository, $ancestor);
        $disk = new ServerDiskSpaceService($this->tmpRoot);
        $user = $this->createMock(User::class);
        $user->method('getStorageQuotaBytes')->willReturn(null);
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('find')->willReturn($user);
        $quota = new UserStorageQuotaService(
            $this->createMock(SharedFileRepository::class),
            $userRepository,
        );
        $chunked = $this->makeChunkedService($ops);

        return new UploadEncryptJobService(
            $em,
            $folderTree,
            $this->createMock(FileEncryptionService::class),
            $quota,
            $pathMat,
            $disk,
            $chunked,
            new UploadDiagnosticLogger(new NullLogger(), $this->tmpRoot),
            new DatabaseConnectionGuardian(
                $this->createMock(ManagerRegistry::class),
                new NullLogger(),
            ),
            $this->tmpRoot,
        );
    }

    /**
     * @param ChunkUploadOpsService|null $ops Ops service for chunked wiring.
     * @return ChunkedUploadService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeChunkedService(?ChunkUploadOpsService $ops = null): ChunkedUploadService
    {
        $folderTree = $this->createMock(FolderTreeService::class);
        $userRepository = $this->createMock(UserRepository::class);
        $user = $this->createMock(User::class);
        $user->method('getStorageQuotaBytes')->willReturn(null);
        $userRepository->method('find')->willReturn($user);

        return new ChunkedUploadService(
            $folderTree,
            new UserStorageQuotaService(
                $this->createMock(SharedFileRepository::class),
                $userRepository,
            ),
            new ServerDiskSpaceService($this->tmpRoot),
            new UploadDiagnosticLogger(new NullLogger(), $this->tmpRoot),
            $this->tmpRoot,
            4194304,
            chunkUploadOpsService: $ops,
        );
    }

    /**
     * @param int $owner Owner.
     * @param string $uploadId Upload id.
     * @param int $bytes Size.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function writeCompleteSession(int $owner, string $uploadId, int $bytes): void
    {
        $dir = $this->tmpRoot.'/var/chunk_upload/'.$owner;
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/'.$uploadId.'.json', json_encode([
            'owner_user_id' => $owner,
            'expected_bytes' => $bytes,
            'received_bytes' => $bytes,
            'display_name' => 'f.bin',
            'folder_retain_id' => 0,
            'created_at' => time(),
        ], JSON_THROW_ON_ERROR));
        file_put_contents($dir.'/'.$uploadId.'.part', str_repeat('x', $bytes));
    }

    /**
     * @param int $owner Owner.
     * @param string $uploadId Upload id.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function writeIncompleteSession(int $owner, string $uploadId): void
    {
        $dir = $this->tmpRoot.'/var/chunk_upload/'.$owner;
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/'.$uploadId.'.json', json_encode([
            'owner_user_id' => $owner,
            'expected_bytes' => 100,
            'received_bytes' => 10,
            'display_name' => 'part.bin',
            'created_at' => time(),
        ], JSON_THROW_ON_ERROR));
        file_put_contents($dir.'/'.$uploadId.'.part', str_repeat('y', 10));
    }

    /**
     * @param int $owner Owner.
     * @param string $uploadId Upload id.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function snapshotMeta(int $owner, string $uploadId): array
    {
        $raw = file_get_contents($this->snapshotPath($owner, $uploadId));
        self::assertIsString($raw);

        /** @var array<string, mixed> $meta */
        $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return $meta;
    }

    private function snapshotPath(int $owner, string $uploadId): string
    {
        return $this->tmpRoot.'/var/ops/chunk_upload/'.$owner.'/'.$uploadId.'.json';
    }

    private function sessionPath(int $owner, string $uploadId): string
    {
        return $this->tmpRoot.'/var/chunk_upload/'.$owner.'/'.$uploadId.'.json';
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