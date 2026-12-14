<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\User;
use App\Repository\FolderAncestorRepository;
use App\Repository\FolderRepository;
use App\Repository\SharedFileRepository;
use App\Repository\UserRepository;
use App\Service\Admin\ServerDiskSpaceService;
use App\Service\Audit\UploadDiagnosticLogger;
use App\Service\File\ChunkedUploadService;
use App\Service\File\FileEncryptionService;
use App\Service\File\V3SegmentIndexService;
use App\Service\File\FolderPathMaterializerService;
use App\Service\File\OpsRetention;
use App\Service\File\UploadEncryptJobService;
use App\Service\File\UserStorageQuotaService;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Share\FolderAncestorService;
use App\Service\Share\FolderTreeService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @brief Failed encrypt keeps plaintext 24h and retry restarts the same job.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class UploadEncryptJobServiceRetryTest extends TestCase
{
    private string $tmpRoot = '';

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir().'/stu_enc_retry_'.bin2hex(random_bytes(4));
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
    public function testFailureKeepsPlainAndRetryRestartsSameTask(): void
    {
        $owner = 9;
        $uploadId = str_repeat('a', 32);
        $this->writeChunkSession($owner, $uploadId, 64);
        $service = $this->makeService();
        $created = $service->createFromUploadSession($owner, $uploadId, 100000);
        $taskId = (string) $created['taskId'];
        self::assertFalse($created['retrySupported']);

        $failed = $this->failJob($service, $owner, $taskId, 'files.flash.storage_failed');
        $plain = $this->tmpRoot.'/var/tasks/'.$owner.'/'.$taskId.'.plain';
        self::assertSame('failed', $failed['status']);
        self::assertTrue($failed['retrySupported']);
        self::assertFileExists($plain);
        self::assertFileDoesNotExist($this->tmpRoot.'/var/chunk_upload/'.$owner.'/'.$uploadId.'.part');
        self::assertFileDoesNotExist($this->tmpRoot.'/var/chunk_upload/'.$owner.'/'.$uploadId.'.json');
        $retainUntil = (int) $failed['retainUntil'];
        self::assertGreaterThan(time(), $retainUntil);

        $again = $this->failJob($service, $owner, $taskId, 'files.flash.disk_full');
        self::assertSame($retainUntil, (int) $again['retainUntil']);
        self::assertFileExists($plain);

        $retried = $service->retry($owner, $taskId);
        self::assertSame($taskId, $retried['taskId']);
        self::assertSame('running', $retried['status']);
        self::assertFalse($retried['retrySupported']);
        self::assertSame($retainUntil, (int) $retried['retainUntil']);
        self::assertSame(0, $retried['doneBytes']);
        self::assertFileExists($plain);
        self::assertSame($retried, $service->retry($owner, $taskId));
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testCancelAndExpiredPurgeDeleteRetainedPlain(): void
    {
        $owner = 9;
        $uploadId = str_repeat('b', 32);
        $this->writeChunkSession($owner, $uploadId, 32);
        $service = $this->makeService();
        $created = $service->createFromUploadSession($owner, $uploadId, 100000);
        $taskId = (string) $created['taskId'];
        $this->failJob($service, $owner, $taskId, 'files.flash.storage_failed');
        $plain = $this->tmpRoot.'/var/tasks/'.$owner.'/'.$taskId.'.plain';
        self::assertFileExists($plain);

        $cancelled = $service->cancel($owner, $taskId);
        self::assertSame('cancelled', $cancelled['status']);
        self::assertFalse($cancelled['retrySupported']);
        self::assertFileDoesNotExist($plain);

        $uploadId2 = str_repeat('c', 32);
        $this->writeChunkSession($owner, $uploadId2, 16);
        $created2 = $service->createFromUploadSession($owner, $uploadId2, 100000);
        $taskId2 = (string) $created2['taskId'];
        $failed = $this->failJob($service, $owner, $taskId2, 'files.flash.storage_failed');
        $plain2 = $this->tmpRoot.'/var/tasks/'.$owner.'/'.$taskId2.'.plain';
        $metaPath = $this->tmpRoot.'/var/tasks/'.$owner.'/'.$taskId2.'.json';
        /** @var array<string, mixed> $disk */
        $disk = json_decode((string) file_get_contents($metaPath), true, 512, JSON_THROW_ON_ERROR);
        $disk['retain_until'] = time() - 5;
        $disk['finished_at'] = time();
        file_put_contents($metaPath, json_encode($disk, JSON_THROW_ON_ERROR));
        self::assertFileExists($plain2);

        $service->purgeExpiredForOwner($owner);
        self::assertFileDoesNotExist($plain2);
        self::assertFileDoesNotExist($metaPath);

        try {
            $service->retry($owner, $taskId2);
            self::fail('Expired retry must refuse');
        } catch (\RuntimeException $e) {
            self::assertSame('upload_encrypt.not_found', $e->getMessage());
        }
        self::assertGreaterThan(0, (int) $failed['retainUntil']);
    }

    /**
     * @brief Expired done OPS meta is dropped but the live SharedFile cipher stays on disk.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testExpiredDonePurgeRemovesMetaButKeepsCipher(): void
    {
        $owner = 9;
        $taskId = str_repeat('d', 32);
        $jobsDir = $this->tmpRoot.'/var/tasks/'.$owner;
        mkdir($jobsDir, 0777, true);
        $sharedDir = $this->tmpRoot.'/var/shared/'.$owner;
        mkdir($sharedDir, 0777, true);
        $cipher = $sharedDir.'/live.dat';
        file_put_contents($cipher, 'ciphertext');
        file_put_contents($cipher.'.cvf3idx', '{"version":1}');
        $metaPath = $jobsDir.'/'.$taskId.'.json';
        file_put_contents($metaPath, json_encode([
            'task_id' => $taskId,
            'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
            'status' => UploadEncryptJobService::STATUS_DONE,
            'cipher_path' => $cipher,
            'created_at' => time() - 200000,
            'finished_at' => time() - OpsRetention::TERMINAL_SECONDS - 10,
        ], JSON_THROW_ON_ERROR));

        $this->makeService()->purgeExpiredForOwner($owner);

        self::assertFileDoesNotExist($metaPath);
        self::assertFileExists($cipher);
        self::assertSame('ciphertext', (string) file_get_contents($cipher));
        self::assertFileExists($cipher.'.cvf3idx');
        self::assertSame('{"version":1}', (string) file_get_contents($cipher.'.cvf3idx'));
    }

    /**
     * @brief A failed job drops the partial cipher and its CVF3 sidecar.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testFailedJobRemovesPartialCipherAndV3Index(): void
    {
        $owner = 9;
        $uploadId = str_repeat('e', 32);
        $this->writeChunkSession($owner, $uploadId, 16);
        $service = $this->makeService();
        $created = $service->createFromUploadSession($owner, $uploadId, 100000);
        $taskId = (string) $created['taskId'];
        $metaPath = $this->tmpRoot.'/var/tasks/'.$owner.'/'.$taskId.'.json';
        /** @var array<string, mixed> $meta */
        $meta = json_decode((string) file_get_contents($metaPath), true, 512, JSON_THROW_ON_ERROR);
        $cipher = (string) $meta['cipher_path'];
        file_put_contents($cipher, 'partial');
        file_put_contents($cipher.V3SegmentIndexService::INDEX_EXTENSION, '{"version":1}');

        $this->failJob($service, $owner, $taskId, 'files.flash.storage_failed');

        self::assertFileDoesNotExist($cipher);
        self::assertFileDoesNotExist($cipher.V3SegmentIndexService::INDEX_EXTENSION);
    }

    /**
     * @brief One encrypt tick of a real upload writes CVF3 and the neighboring index.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testFinishedEncryptJobWritesCvf3AndIndex(): void
    {
        $owner = 9;
        $uploadId = str_repeat('f', 32);
        $plain = str_repeat('x', 24);
        $this->writeChunkSession($owner, $uploadId, strlen($plain));
        $service = $this->makeService(new FileEncryptionService(str_repeat('k', 32)));
        $created = $service->createFromUploadSession($owner, $uploadId, 100000);
        $taskId = (string) $created['taskId'];

        $done = $service->tick($owner, $taskId);

        self::assertSame('done', $done['status']);
        $metaPath = $this->tmpRoot.'/var/tasks/'.$owner.'/'.$taskId.'.json';
        /** @var array<string, mixed> $meta */
        $meta = json_decode((string) file_get_contents($metaPath), true, 512, JSON_THROW_ON_ERROR);
        $cipher = (string) $meta['cipher_path'];
        $state = $meta['encrypt_state'];
        self::assertIsArray($state);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) ($state['file_nonce'] ?? ''));
        self::assertSame('CVF3', (string) file_get_contents($cipher, false, null, 0, 4));
        self::assertFileExists($cipher.V3SegmentIndexService::INDEX_EXTENSION);
        self::assertSame($plain, (new FileEncryptionService(str_repeat('k', 32)))->decryptFromStorage($cipher));
    }

    /**
     * @param UploadEncryptJobService $service Service.
     * @param int $owner Owner id.
     * @param string $taskId Task id.
     * @param string $errorKey Error key.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function failJob(UploadEncryptJobService $service, int $owner, string $taskId, string $errorKey): array
    {
        $metaPath = $this->tmpRoot.'/var/tasks/'.$owner.'/'.$taskId.'.json';
        /** @var array<string, mixed> $meta */
        $meta = json_decode((string) file_get_contents($metaPath), true, 512, JSON_THROW_ON_ERROR);
        $fail = new \ReflectionMethod(UploadEncryptJobService::class, 'fail');
        /** @var array<string, mixed> $public */
        $public = $fail->invoke($service, $owner, $meta, $errorKey);

        return $public;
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
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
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
    private function makeService(?FileEncryptionService $encryption = null): UploadEncryptJobService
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
            $encryption ?? $this->createMock(FileEncryptionService::class),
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
     * @brief Purge must not append owner id or cipher path to an agent debug log.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testPurgeSourceHasNoAdHocDebugTelemetry(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4).'/src/Service/File/UploadEncryptJobService.php');
        self::assertNotSame('', $source);
        foreach (['#region agent log', 'debug-0d4a6f', '.cursor/debug'] as $needle) {
            self::assertStringNotContainsString($needle, $source);
        }
    }

    /**
     * @param string $dir Root directory.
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
