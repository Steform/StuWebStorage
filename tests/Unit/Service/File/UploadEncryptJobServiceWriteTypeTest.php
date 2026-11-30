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
use App\Service\File\FileEncryptionService;
use App\Service\File\FolderPathMaterializerService;
use App\Service\File\UploadEncryptJobService;
use App\Service\File\UserStorageQuotaService;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use Doctrine\Persistence\ManagerRegistry;
use App\Service\Share\FolderTreeService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @brief E5.5.1 new encrypt jobs persist type file_encrypt on disk.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class UploadEncryptJobServiceWriteTypeTest extends TestCase
{
    private string $tmpRoot = '';

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir().'/stu_enc_write_'.bin2hex(random_bytes(4));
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
    public function testNewJobPersistsFileEncryptTypeAndCorrelation(): void
    {
        $owner = 9;
        $uploadId = str_repeat('a', 32);
        $this->writeChunkSession(9, $uploadId, 64);
        $service = $this->makeService();
        $public = $service->createFromUploadSession($owner, $uploadId, 100000);
        $taskId = (string) ($public['taskId'] ?? '');
        self::assertNotSame('', $taskId);
        self::assertNotSame($uploadId, $taskId);
        self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $public['type']);
        self::assertSame('running', $public['status']);
        self::assertSame(64, $public['totalBytes']);
        self::assertSame(0, $public['doneBytes']);
        self::assertSame(str_repeat('a', 32), $public['uploadId']);
        $diskPath = $this->tmpRoot.'/var/tasks/'.$owner.'/'.$taskId.'.json';
        self::assertFileExists($diskPath);
        /** @var array<string, mixed> $meta */
        $meta = json_decode((string) file_get_contents($diskPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $meta['type']);
        self::assertSame($uploadId, $meta['upload_id']);
        self::assertSame($taskId, $meta['task_id']);
        self::assertSame(64, (int) ($meta['plain_total'] ?? 0));
        self::assertSame(0, (int) ($meta['plain_done'] ?? 0));
        self::assertIsInt($meta['created_at']);
        self::assertIsInt($meta['updated_at']);
        self::assertNull($meta['finished_at']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testToPublicArrayMapsLegacyDiskUploadEncryptToPublicFileEncrypt(): void
    {
        $service = (new \ReflectionClass(UploadEncryptJobService::class))->newInstanceWithoutConstructor();
        /** @var array<string, mixed> $legacy */
        $legacy = $service->toPublicArray([
            'task_id' => str_repeat('b', 32),
            'type' => UploadEncryptJobService::TYPE,
            'status' => 'done',
            'plain_total' => 10,
            'plain_done' => 10,
            'upload_id' => str_repeat('c', 32),
            'label' => 'legacy.dat',
            'finished_at' => time() - 100,
            'created_at' => time() - 200,
            'updated_at' => time() - 100,
        ]);
        self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $legacy['type']);
        self::assertSame(str_repeat('c', 32), $legacy['uploadId']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testToPublicArrayExposesNullUploadIdWhenInvalidOrAbsent(): void
    {
        $method = new \ReflectionMethod(UploadEncryptJobService::class, 'toPublicArray');
        $service = (new \ReflectionClass(UploadEncryptJobService::class))->newInstanceWithoutConstructor();
        /** @var array<string, mixed> $missing */
        $missing = $method->invoke($service, [
            'task_id' => str_repeat('d', 32),
            'type' => UploadEncryptJobService::TYPE,
            'status' => 'done',
            'plain_total' => 1,
            'plain_done' => 1,
        ]);
        self::assertNull($missing['uploadId']);
        /** @var array<string, mixed> $invalid */
        $invalid = $method->invoke($service, [
            'task_id' => str_repeat('e', 32),
            'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
            'status' => 'running',
            'plain_total' => 1,
            'plain_done' => 0,
            'upload_id' => 'not-a-valid-id',
        ]);
        self::assertNull($invalid['uploadId']);
    }

    /**
     * @param int $owner Owner id.
     * @param string $uploadId Upload id.
     * @param int $bytes Byte size.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function writeChunkSession(int $owner, string $uploadId, int $bytes): void
    {
        $dir = $this->tmpRoot.'/var/chunk_upload/'.$owner;
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/'.$uploadId.'.json', json_encode([
            'owner_user_id' => $owner,
            'expected_bytes' => $bytes,
            'received_bytes' => $bytes,
            'display_name' => 'clip.bin',
            'folder_retain_id' => 0,
            'created_at' => time(),
        ], JSON_THROW_ON_ERROR));
        file_put_contents($dir.'/'.$uploadId.'.part', str_repeat('x', $bytes));
    }

    /**
     * @return UploadEncryptJobService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeService(): UploadEncryptJobService
    {
        $folderTree = $this->createMock(FolderTreeService::class);
        $folderTree->method('resolveCurrentFolder')->willReturn(null);
        $sharedFileRepository = $this->createMock(SharedFileRepository::class);
        $folderRepository = $this->createMock(FolderRepository::class);
        $em = $this->createMock(EntityManagerInterface::class);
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
        $chunked = new ChunkedUploadService(
            $folderTree,
            $quota,
            $disk,
            new UploadDiagnosticLogger(new NullLogger(), $this->tmpRoot),
            $this->tmpRoot,
            4194304,
            chunkUploadOpsService: null,
        );

        return new UploadEncryptJobService(
            $this->createMock(EntityManagerInterface::class),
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