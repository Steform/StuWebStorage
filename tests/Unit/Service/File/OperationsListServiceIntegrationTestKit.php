<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\DownloadArchive;
use App\Repository\DownloadArchiveRepository;
use App\Repository\FolderRepository;
use App\Repository\PublicDownloadChallengeRepository;
use App\Repository\SharedFileRepository;
use App\Repository\UserRepository;
use App\Service\Admin\ServerDiskSpaceService;
use App\Service\Audit\UploadDiagnosticLogger;
use App\Service\Download\DownloadArchiveService;
use App\Service\File\ChunkedUploadService;
use App\Service\File\ChunkUploadOpsService;
use App\Service\File\FileEncryptionService;
use App\Service\File\FolderPathMaterializerService;
use App\Service\File\OperationsExpiredPurgeService;
use App\Service\File\OperationsListService;
use App\Service\File\OpsRetention;
use App\Service\File\UploadBatchService;
use App\Service\File\UploadEncryptJobService;
use App\Service\File\UserStorageQuotaService;
use App\Service\File\ZipExtractService;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Share\FolderAncestorService;
use App\Service\Share\FolderTreeService;
use App\Service\Share\FolderZipService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\NullLogger;

/**
 * @brief Fixtures and service wiring for OperationsListService::listForOwner integration tests.
 * @date 2026-11-27
 * @author Stephane H.
 */
trait OperationsListServiceIntegrationTestKit
{
    private const LIST_INTEG_OWNER_ID = 501;

    private const LIST_INTEG_ACTOR_ID = 501;

    /**
     * @param string $tmpRoot Isolated project root.
     * @param list<DownloadArchive> $archives Archives returned by repository mock.
     * @return OperationsListService
     * @date 2026-11-27
     * @author Stephane H.
     */
    protected function buildListServiceForIntegration(string $tmpRoot, array $archives = []): OperationsListService
    {
        [$chunked, $chunkOps] = $this->makeChunkStackForIntegration($tmpRoot);
        $encrypt = $this->makeEncryptServiceForIntegration($tmpRoot, $chunked);
        $extract = $this->makeExtractServiceForIntegration($tmpRoot);
        $purge = new OperationsExpiredPurgeService(
            $encrypt,
            $extract,
            $chunked,
            $chunkOps,
            new NullLogger(),
            $tmpRoot,
        );
        $archiveRepo = $this->createMock(DownloadArchiveRepository::class);
        $archiveRepo->method('findRecentForActor')->willReturn($archives);

        return new OperationsListService(
            $encrypt,
            $extract,
            $chunkOps,
            $archiveRepo,
            $this->makeDownloadArchiveServiceForIntegration(),
            $purge,
            new UploadBatchService($tmpRoot),
        );
    }

    /**
     * @param string $tmpRoot Temp root.
     * @return array{0: ChunkedUploadService, 1: ChunkUploadOpsService}
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeChunkStackForIntegration(string $tmpRoot): array
    {
        $chunked = $this->makeChunkedServiceForIntegration($tmpRoot, null);
        $chunkOps = new ChunkUploadOpsService($tmpRoot, $chunked, new NullLogger());
        $chunked = $this->makeChunkedServiceForIntegration($tmpRoot, $chunkOps);

        return [$chunked, new ChunkUploadOpsService($tmpRoot, $chunked, new NullLogger())];
    }

    /**
     * @param string $tmpRoot Temp root.
     * @param ChunkUploadOpsService|null $ops Chunk ops service.
     * @return ChunkedUploadService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeChunkedServiceForIntegration(string $tmpRoot, ?ChunkUploadOpsService $ops): ChunkedUploadService
    {
        return new ChunkedUploadService(
            $this->createMock(FolderTreeService::class),
            new UserStorageQuotaService(
                $this->createMock(SharedFileRepository::class),
                $this->createMock(UserRepository::class),
            ),
            new ServerDiskSpaceService($tmpRoot),
            new UploadDiagnosticLogger(new NullLogger(), $tmpRoot),
            $tmpRoot,
            4194304,
            chunkUploadOpsService: $ops,
        );
    }

    /**
     * @param string $tmpRoot Temp root.
     * @param ChunkedUploadService $chunked Chunk service.
     * @return UploadEncryptJobService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeEncryptServiceForIntegration(string $tmpRoot, ChunkedUploadService $chunked): UploadEncryptJobService
    {
        $sharedFileRepository = $this->createMock(SharedFileRepository::class);

        return new UploadEncryptJobService(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(FolderTreeService::class),
            $this->createMock(FileEncryptionService::class),
            new UserStorageQuotaService(
                $sharedFileRepository,
                $this->createMock(UserRepository::class),
            ),
            $this->makePathMaterializerForIntegration($sharedFileRepository),
            new ServerDiskSpaceService($tmpRoot),
            $chunked,
            new UploadDiagnosticLogger(new NullLogger(), $tmpRoot),
            new DatabaseConnectionGuardian(
                $this->createMock(ManagerRegistry::class),
                new NullLogger(),
            ),
            $tmpRoot,
        );
    }

    /**
     * @param string $tmpRoot Temp root.
     * @return ZipExtractService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeExtractServiceForIntegration(string $tmpRoot): ZipExtractService
    {
        $sharedFileRepository = $this->createMock(SharedFileRepository::class);

        return new ZipExtractService(
            entityManager: $this->createMock(EntityManagerInterface::class),
            sharedFileRepository: $sharedFileRepository,
            folderRepository: $this->createMock(FolderRepository::class),
            folderTreeService: $this->createMock(FolderTreeService::class),
            fileEncryptionService: $this->createMock(FileEncryptionService::class),
            userStorageQuotaService: new UserStorageQuotaService($sharedFileRepository, $this->createMock(UserRepository::class)),
            shareGrantRepository: $this->createMock(\App\Repository\ShareGrantRepository::class),
            publicDownloadChallengeRepository: $this->createMock(PublicDownloadChallengeRepository::class),
            folderPathMaterializerService: $this->makePathMaterializerForIntegration($sharedFileRepository),
            databaseConnectionGuardian: new DatabaseConnectionGuardian(
                $this->createMock(ManagerRegistry::class),
                new NullLogger(),
            ),
            projectDir: $tmpRoot,
            plaintextScratchDirectory: new \App\Service\File\PlaintextScratchDirectory($tmpRoot),
        );
    }

    /**
     * @return DownloadArchiveService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeDownloadArchiveServiceForIntegration(): DownloadArchiveService
    {
        return new DownloadArchiveService(
            $this->createMock(DownloadArchiveRepository::class),
            $this->createMock(SharedFileRepository::class),
            $this->createMock(FolderRepository::class),
            $this->createMock(FolderTreeService::class),
            $this->createMock(FolderZipService::class),
            $this->createMock(FileEncryptionService::class),
            $this->createMock(EntityManagerInterface::class),
            new DatabaseConnectionGuardian(
                $this->createMock(ManagerRegistry::class),
                new NullLogger(),
            ),
        );
    }

    /**
     * @param SharedFileRepository $sharedFileRepository Repository.
     * @return FolderPathMaterializerService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makePathMaterializerForIntegration(SharedFileRepository $sharedFileRepository): FolderPathMaterializerService
    {
        $folderRepository = $this->createMock(FolderRepository::class);

        return new FolderPathMaterializerService(
            $this->createMock(EntityManagerInterface::class),
            $sharedFileRepository,
            $folderRepository,
            new FolderAncestorService(
                $this->createMock(EntityManagerInterface::class),
                $this->createMock(\App\Repository\FolderAncestorRepository::class),
                $folderRepository,
                $this->createMock(FolderTreeService::class),
            ),
        );
    }

    /**
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload id.
     * @param string $status Terminal status.
     * @param int $finishedAt Finished unix timestamp.
     * @param array<string, mixed> $extra Extra meta fields.
     * @return string Absolute path to snapshot file.
     * @date 2026-11-27
     * @author Stephane H.
     */
    protected function writeChunkSnapshotForIntegration(
        string $tmpRoot,
        int $ownerUserId,
        string $uploadId,
        string $status,
        int $finishedAt,
        array $extra = [],
    ): string {
        $dir = $tmpRoot.'/var/ops/chunk_upload/'.$ownerUserId;
        mkdir($dir, 0777, true);
        $path = $dir.'/'.$uploadId.'.json';
        $meta = array_merge([
            'owner_user_id' => $ownerUserId,
            'status' => $status,
            'label' => 'test.bin',
            'expected_bytes' => 100,
            'received_bytes' => 100,
            'finished_at' => $finishedAt,
            'created_at' => $finishedAt - 60,
            'updated_at' => $finishedAt,
        ], $extra);
        file_put_contents($path, json_encode($meta, JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * @param int $ownerUserId Owner id.
     * @param string $taskId Task id.
     * @param string $status Job status.
     * @param int|null $finishedAt Terminal finish instant.
     * @param array<string, mixed> $extra Extra meta fields.
     * @return string Absolute path to encrypt meta file.
     * @date 2026-11-27
     * @author Stephane H.
     */
    protected function writeEncryptJobMetaForIntegration(
        string $tmpRoot,
        int $ownerUserId,
        string $taskId,
        string $status,
        ?int $finishedAt,
        array $extra = [],
    ): string {
        $dir = $tmpRoot.'/var/tasks/'.$ownerUserId;
        mkdir($dir, 0777, true);
        $path = $dir.'/'.$taskId.'.json';
        $created = $extra['created_at'] ?? ($finishedAt ?? time()) - 100000;
        $meta = array_merge([
            'task_id' => $taskId,
            'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
            'status' => $status,
            'plain_total' => 10,
            'plain_done' => $status === UploadEncryptJobService::STATUS_RUNNING ? 2 : 10,
            'created_at' => $created,
            'updated_at' => time(),
            'finished_at' => $finishedAt,
        ], $extra);
        file_put_contents($path, json_encode($meta, JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload id.
     * @param array<string, mixed> $meta Session meta.
     * @return string Session meta path.
     * @date 2026-11-27
     * @author Stephane H.
     */
    protected function writeChunkSessionForIntegration(
        string $tmpRoot,
        int $ownerUserId,
        string $uploadId,
        array $meta,
    ): string {
        $dir = $tmpRoot.'/var/chunk_upload/'.$ownerUserId;
        mkdir($dir, 0777, true);
        $path = $dir.'/'.$uploadId.'.json';
        file_put_contents($path, json_encode($meta, JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * @param string $token Archive token.
     * @param int $readyAtUnix Ready timestamp for terminal archive.
     * @return DownloadArchive
     * @date 2026-11-27
     * @author Stephane H.
     */
    protected function makeReadyArchiveForIntegration(string $token, int $readyAtUnix): DownloadArchive
    {
        $archive = new DownloadArchive(
            $token,
            DownloadArchive::KIND_SELECTION,
            'user',
            (string) self::LIST_INTEG_ACTOR_ID,
            'bundle.zip',
            new \DateTimeImmutable('+7 days'),
        );
        $archive->setOwnerUserId(self::LIST_INTEG_OWNER_ID);
        $archive->setStatus(DownloadArchive::STATUS_READY);
        $archive->setReadyAt(new \DateTimeImmutable('@'.$readyAtUnix));
        $archive->setTotalBytes(100);
        $archive->setPreparedBytes(100);

        return $archive;
    }

    /**
     * @param string $path Directory root.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    protected function rmTreeForIntegration(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path.'/'.$entry;
            if (is_dir($full)) {
                @chmod($full, 0777);
                $this->rmTreeForIntegration($full);
            } else {
                @chmod($full, 0666);
                @unlink($full);
            }
        }
        @chmod($path, 0777);
        @rmdir($path);
    }

    /**
     * @param list<array<string, mixed>> $tasks Listed tasks.
     * @param string $taskId Task id to find.
     * @return array<string, mixed>|null
     * @date 2026-11-27
     * @author Stephane H.
     */
    protected function findTaskByIdForIntegration(array $tasks, string $taskId): ?array
    {
        foreach ($tasks as $task) {
            if (($task['taskId'] ?? '') === $taskId) {
                return $task;
            }
        }

        return null;
    }

    /**
     * @return int Expired finished_at timestamp.
     * @date 2026-11-27
     * @author Stephane H.
     */
    protected function expiredFinishedAtForIntegration(): int
    {
        return time() - OpsRetention::TERMINAL_SECONDS - 3600;
    }

    /**
     * @return int Recent finished_at timestamp.
     * @date 2026-11-27
     * @author Stephane H.
     */
    protected function recentFinishedAtForIntegration(): int
    {
        return time() - 3600;
    }
}