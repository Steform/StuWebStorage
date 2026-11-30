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
use App\Service\File\ChunkUploadOpsService;
use App\Service\File\ChunkedUploadService;
use App\Service\File\FileEncryptionService;
use App\Service\File\FolderPathMaterializerService;
use App\Service\File\OperationsChunkEncryptDedup;
use App\Service\File\OperationsListService;
use App\Service\File\UploadEncryptJobService;
use App\Service\File\UserStorageQuotaService;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Share\FolderTreeService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @brief E5.5.5 cross-cutting verification: types, A1 matrix, list pipeline, owner paths.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class E5FileEncryptIntegrationTest extends TestCase
{
    private const UPLOAD_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const ENCRYPT_TASK = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /**
     * @return list<array{string, string, string, int, bool}>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public static function a1MatrixProvider(): array
    {
        return [
            'pending + legacy encrypt' => ['pending', UploadEncryptJobService::TYPE, 'running', 1, false],
            'pending + file_encrypt' => ['pending', UploadEncryptJobService::TYPE_FILE_ENCRYPT, 'running', 1, false],
            'running + file_encrypt' => ['running', UploadEncryptJobService::TYPE_FILE_ENCRYPT, 'running', 1, false],
            'failed + file_encrypt' => [ChunkUploadOpsService::STATUS_FAILED, UploadEncryptJobService::TYPE_FILE_ENCRYPT, 'running', 1, false],
            'cancelled + file_encrypt' => [ChunkUploadOpsService::STATUS_CANCELLED, UploadEncryptJobService::TYPE_FILE_ENCRYPT, 'running', 1, false],
            'done + running' => [ChunkUploadOpsService::STATUS_DONE, UploadEncryptJobService::TYPE_FILE_ENCRYPT, 'running', 2, true],
            'done + done' => [ChunkUploadOpsService::STATUS_DONE, UploadEncryptJobService::TYPE_FILE_ENCRYPT, UploadEncryptJobService::STATUS_DONE, 2, true],
            'done + failed explicit' => [ChunkUploadOpsService::STATUS_DONE, UploadEncryptJobService::TYPE_FILE_ENCRYPT, UploadEncryptJobService::STATUS_FAILED, 2, true],
        ];
    }

    /**
     * @param string $chunkStatus Chunk OPS status.
     * @param string $encryptType Public encrypt type on row.
     * @param string $encryptStatus Encrypt job status.
     * @param int $expectedCount Expected row count after A1.
     * @param bool $expectEncryptVisible Whether encrypt row should remain.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    #[DataProvider('a1MatrixProvider')]
    public function testA1MatrixOnNormalizedOpsRows(
        string $chunkStatus,
        string $encryptType,
        string $encryptStatus,
        int $expectedCount,
        bool $expectEncryptVisible,
    ): void {

        $list = $this->listServiceWithoutConstructor();
        $normalizeChunk = new \ReflectionMethod(OperationsListService::class, 'normalizeChunkUpload');
        $normalizeEncrypt = new \ReflectionMethod(OperationsListService::class, 'normalizeEncrypt');

        $chunk = $normalizeChunk->invoke($list, [
            'taskId' => self::UPLOAD_ID,
            'type' => ChunkUploadOpsService::TYPE,
            'status' => $chunkStatus,
            'updatedAt' => 500,
            'payload' => ['uploadId' => self::UPLOAD_ID],
        ]);

        $encryptInputType = $encryptType === UploadEncryptJobService::TYPE_FILE_ENCRYPT
            ? UploadEncryptJobService::TYPE_FILE_ENCRYPT
            : UploadEncryptJobService::TYPE;
        $encrypt = $normalizeEncrypt->invoke($list, [
            'taskId' => self::ENCRYPT_TASK,
            'type' => $encryptInputType,
            'status' => $encryptStatus,
            'uploadId' => self::UPLOAD_ID,
            'updatedAt' => 100,
        ]);

        $out = OperationsChunkEncryptDedup::filter([$chunk, $encrypt]);
        self::assertCount($expectedCount, $out);
        $types = array_column($out, 'type');
        self::assertContains(ChunkUploadOpsService::TYPE, $types);
        if ($expectEncryptVisible) {
            self::assertContains(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $types);
            foreach ($out as $row) {
                if (($row['type'] ?? '') === UploadEncryptJobService::TYPE_FILE_ENCRYPT) {
                    self::assertSame(self::UPLOAD_ID, $row['payload']['uploadId']);
                    self::assertSame(self::ENCRYPT_TASK, $row['payload']['encryptTaskId']);
                    self::assertNotSame($row['payload']['uploadId'], $row['payload']['encryptTaskId']);
                }
            }
        } else {
            self::assertNotContains(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $types);
            self::assertNotContains(UploadEncryptJobService::TYPE, $types);
        }
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testLegacyEncryptAloneStaysVisibleAfterPipeline(): void
    {
        $list = $this->listServiceWithoutConstructor();
        $normalizeEncrypt = new \ReflectionMethod(OperationsListService::class, 'normalizeEncrypt');
        $otherUpload = str_repeat('c', 32);
        /** @var array<string, mixed> $row */
        $row = $normalizeEncrypt->invoke($list, [
            'taskId' => self::ENCRYPT_TASK,
            'type' => UploadEncryptJobService::TYPE,
            'status' => 'done',
            'uploadId' => $otherUpload,
            'updatedAt' => 50,
        ]);
        $out = $this->pipelineDedupAndSort([$row]);
        self::assertCount(1, $out);
        self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $out[0]['type']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testEncryptWithoutUploadIdNotFilteredBesideActiveChunk(): void
    {
        $list = $this->listServiceWithoutConstructor();
        $normalizeChunk = new \ReflectionMethod(OperationsListService::class, 'normalizeChunkUpload');
        $normalizeEncrypt = new \ReflectionMethod(OperationsListService::class, 'normalizeEncrypt');
        $chunk = $normalizeChunk->invoke($list, [
            'taskId' => self::UPLOAD_ID,
            'type' => ChunkUploadOpsService::TYPE,
            'status' => 'running',
            'updatedAt' => 10,
            'payload' => [],
        ]);
        $encrypt = $normalizeEncrypt->invoke($list, [
            'taskId' => self::ENCRYPT_TASK,
            'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
            'status' => 'running',
            'updatedAt' => 20,
        ]);
        self::assertCount(2, $this->pipelineDedupAndSort([$chunk, $encrypt]));
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testDedupDoesNotRemoveZipExtractOrArchivePrepare(): void
    {
        $list = $this->listServiceWithoutConstructor();
        $normalizeChunk = new \ReflectionMethod(OperationsListService::class, 'normalizeChunkUpload');
        $normalizeEncrypt = new \ReflectionMethod(OperationsListService::class, 'normalizeEncrypt');
        $chunk = $normalizeChunk->invoke($list, [
            'taskId' => self::UPLOAD_ID,
            'type' => ChunkUploadOpsService::TYPE,
            'status' => 'running',
            'updatedAt' => 100,
            'payload' => ['uploadId' => self::UPLOAD_ID],
        ]);
        $encrypt = $normalizeEncrypt->invoke($list, [
            'taskId' => self::ENCRYPT_TASK,
            'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
            'status' => 'running',
            'uploadId' => self::UPLOAD_ID,
            'updatedAt' => 90,
        ]);
        $extract = ['taskId' => str_repeat('z', 32), 'type' => 'zip_extract', 'status' => 'running', 'updatedAt' => 80];
        $archive = ['taskId' => 'arc-token', 'type' => 'archive_prepare', 'status' => 'running', 'updatedAt' => 70];
        $out = $this->pipelineDedupAndSort([$chunk, $encrypt, $extract, $archive]);
        self::assertCount(3, $out);
        $types = array_column($out, 'type');
        self::assertSame(
            [ChunkUploadOpsService::TYPE, 'zip_extract', 'archive_prepare'],
            $types,
        );
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testPipelineSortOrderMatchesListServiceContract(): void
    {
        $list = $this->listServiceWithoutConstructor();
        $normalizeEncrypt = new \ReflectionMethod(OperationsListService::class, 'normalizeEncrypt');
        $old = $normalizeEncrypt->invoke($list, [
            'taskId' => str_repeat('1', 32),
            'type' => UploadEncryptJobService::TYPE,
            'status' => 'done',
            'updatedAt' => 10,
        ]);
        $new = $normalizeEncrypt->invoke($list, [
            'taskId' => str_repeat('2', 32),
            'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
            'status' => 'running',
            'updatedAt' => 50,
        ]);
        $out = $this->pipelineDedupAndSort([$old, $new]);
        self::assertSame(50, $out[0]['updatedAt']);
        self::assertSame(10, $out[1]['updatedAt']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testOwnerTaskPathsAreIsolatedOnDisk(): void
    {
        $tmpRoot = sys_get_temp_dir().'/stu_e55_iso_'.bin2hex(random_bytes(3));
        $ownerA = 11;
        $ownerB = 22;
        $uploadA = str_repeat('a', 32);
        $uploadB = str_repeat('b', 32);
        try {
            $this->seedEncryptJobMeta($tmpRoot, $ownerA, str_repeat('1', 32), $uploadA);
            $this->seedEncryptJobMeta($tmpRoot, $ownerB, str_repeat('2', 32), $uploadB);
            $service = $this->makeEncryptJobService($tmpRoot);
            $listA = $service->listForOwner($ownerA);
            $listB = $service->listForOwner($ownerB);
            self::assertCount(1, $listA);
            self::assertCount(1, $listB);
            self::assertSame($uploadA, $listA[0]['uploadId']);
            self::assertNotSame($listA[0]['taskId'], $listB[0]['taskId']);
        } finally {
            $this->rmTree($tmpRoot);
        }
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testEndToEndTypeContractLegacyAndNewMetaOnDisk(): void
    {
        $tmpRoot = sys_get_temp_dir().'/stu_e55_types_'.bin2hex(random_bytes(3));
        $owner = 5;
        try {
            $legacyTask = str_repeat('d', 32);
            $newTask = str_repeat('e', 32);
            $legacyPath = $tmpRoot.'/var/tasks/'.$owner.'/'.$legacyTask.'.json';
            $newPath = $tmpRoot.'/var/tasks/'.$owner.'/'.$newTask.'.json';
            mkdir(\dirname($legacyPath), 0777, true);
            $now = time();
            $legacyJson = json_encode([
                'task_id' => $legacyTask,
                'type' => UploadEncryptJobService::TYPE,
                'status' => 'done',
                'plain_total' => 4,
                'plain_done' => 4,
                'created_at' => $now - 100,
                'updated_at' => $now - 50,
                'finished_at' => $now - 50,
            ], JSON_THROW_ON_ERROR);
            $newJson = json_encode([
                'task_id' => $newTask,
                'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
                'status' => 'running',
                'plain_total' => 8,
                'plain_done' => 0,
                'created_at' => $now - 10,
                'updated_at' => $now - 5,
            ], JSON_THROW_ON_ERROR);
            file_put_contents($legacyPath, $legacyJson);
            file_put_contents($newPath, $newJson);
            $service = $this->makeEncryptJobService($tmpRoot);
            $listed = $service->listForOwner($owner);
            self::assertCount(2, $listed);
            foreach ($listed as $row) {
                self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $row['type']);
            }
            self::assertSame($legacyJson, (string) file_get_contents($legacyPath));
            self::assertSame($newJson, (string) file_get_contents($newPath));
        } finally {
            $this->rmTree($tmpRoot);
        }
    }

    /**
     * @param list<array<string, mixed>> $tasks Normalized tasks.
     * @return list<array<string, mixed>>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function pipelineDedupAndSort(array $tasks): array
    {
        $tasks = OperationsChunkEncryptDedup::filter($tasks);
        usort(
            $tasks,
            static fn (array $a, array $b): int => ((int) ($b['updatedAt'] ?? 0)) <=> ((int) ($a['updatedAt'] ?? 0)),
        );

        return $tasks;
    }

    /**
     * @return OperationsListService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function listServiceWithoutConstructor(): OperationsListService
    {
        return (new \ReflectionClass(OperationsListService::class))->newInstanceWithoutConstructor();
    }

    /**
     * @param string $tmpdir Project root.
     * @param int $owner Owner id.
     * @param string $taskId Encrypt task id.
     * @param string $uploadId Upload id.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function seedEncryptJobMeta(string $tmpdir, int $owner, string $taskId, string $uploadId): void
    {
        $path = $tmpdir.'/var/tasks/'.$owner.'/'.$taskId.'.json';
        mkdir(\dirname($path), 0777, true);
        file_put_contents($path, json_encode([
            'task_id' => $taskId,
            'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
            'status' => 'done',
            'upload_id' => $uploadId,
            'plain_total' => 1,
            'plain_done' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param string $tmpdir Project root.
     * @return UploadEncryptJobService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeEncryptJobService(string $tmpdir): UploadEncryptJobService
    {
        $folderTree = $this->createMock(FolderTreeService::class);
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
        $disk = new ServerDiskSpaceService($tmpdir);
        $user = $this->createMock(User::class);
        $user->method('getStorageQuotaBytes')->willReturn(null);
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('find')->willReturn($user);
        $quota = new UserStorageQuotaService(
            $this->createMock(SharedFileRepository::class),
            $userRepository,
        );
        $chunked = new ChunkedUploadService(
            $folderTree,
            $quota,
            $disk,
            new UploadDiagnosticLogger(new NullLogger(), $tmpdir),
            $tmpdir,
            4194304,
            chunkUploadOpsService: null,
        );

        return new UploadEncryptJobService(
            $em,
            $folderTree,
            $this->createMock(FileEncryptionService::class),
            $quota,
            $pathMat,
            $disk,
            $chunked,
            new UploadDiagnosticLogger(new NullLogger(), $tmpdir),
            new DatabaseConnectionGuardian(
                $this->createMock(ManagerRegistry::class),
                new NullLogger(),
            ),
            $tmpdir,
        );
    }

    /**
     * @param string $dir Directory root.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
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