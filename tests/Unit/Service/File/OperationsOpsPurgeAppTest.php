<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Repository\FolderRepository;
use App\Repository\PublicDownloadChallengeRepository;
use App\Repository\SharedFileRepository;
use App\Repository\UserRepository;
use App\Service\Admin\ServerDiskSpaceService;
use App\Service\Audit\UploadDiagnosticLogger;
use App\Service\File\ChunkedUploadService;
use App\Service\File\ChunkUploadOpsService;
use App\Service\File\FileEncryptionService;
use App\Service\File\FolderPathMaterializerService;
use App\Service\File\OperationsExpiredPurgeService;
use App\Service\File\PlaintextScratchDirectory;
use App\Service\File\OperationsListService;
use App\Service\File\OpsRetention;
use App\Service\File\UploadEncryptJobService;
use App\Service\File\UserStorageQuotaService;
use App\Service\File\ZipExtractService;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Share\FolderAncestorService;
use App\Service\Share\FolderTreeService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @brief CORR-OPS-PURGE-APP — logical expiration and opportunistic owner purge.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class OperationsOpsPurgeAppTest extends TestCase
{
    private string $tmpRoot = '';

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir().'/stu_purge_app_'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot.'/var/cache/ops-purge-throttle/locks', 0777, true);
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
    public function testExpiredTerminalTaskExcludedFromLogicalVisibility(): void
    {
        $old = time() - OpsRetention::TERMINAL_SECONDS - 10;
        self::assertFalse(OpsRetention::isOpsTaskVisible([
            'status' => 'done',
            'finishedAt' => $old,
        ]));
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testRecentTerminalTaskRemainsVisible(): void
    {
        $recent = time() - 3600;
        self::assertTrue(OpsRetention::isOpsTaskVisible([
            'status' => 'failed',
            'finishedAt' => $recent,
        ]));
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testLogicalFilterHidesExpiredEvenWhenUnlinkWouldFail(): void
    {
        $list = (new \ReflectionClass(OperationsListService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(OperationsListService::class, 'filterOpsTasksByRetention');
        $expired = [
            'taskId' => 'e1',
            'type' => 'file_encrypt',
            'status' => 'done',
            'finishedAt' => time() - OpsRetention::TERMINAL_SECONDS - 1,
        ];
        $active = [
            'taskId' => 'e2',
            'type' => 'file_encrypt',
            'status' => 'running',
            'finishedAt' => null,
        ];
        /** @var list<array<string, mixed>> $out */
        $out = $method->invoke($list, [$expired, $active]);
        self::assertCount(1, $out);
        self::assertSame('running', $out[0]['status']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testHomogeneousRetentionAcrossOpTypes(): void
    {
        $old = time() - OpsRetention::TERMINAL_SECONDS - 5;
        $recent = time() - 100;
        $types = [
            ['type' => 'file_encrypt', 'status' => 'done', 'finishedAt' => $old],
            ['type' => 'zip_extract', 'status' => 'cancelled', 'finishedAt' => $old],
            ['type' => 'chunk_upload', 'status' => 'failed', 'finishedAt' => $old],
            ['type' => 'archive_prepare', 'status' => 'done', 'finishedAt' => $old],
            ['type' => 'file_encrypt', 'status' => 'done', 'finishedAt' => $recent],
        ];
        foreach ($types as $i => $task) {
            $visible = OpsRetention::isOpsTaskVisible($task);
            self::assertSame($i === 4, $visible, 'task index '.$i);
        }
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testOwnerPurgeDoesNotCallGlobalPurge(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 4).'/src/Service/File/OperationsExpiredPurgeService.php');
        $body = $this->methodBody($src, 'purgeExpiredForOwnerOpportunistic');
        self::assertStringContainsString('purgeExpiredForOwner', $body);
        self::assertStringNotContainsString('purgeAllExpired', $body);
        self::assertStringNotContainsString('purgeExpiredGlobally', $body);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testThrottleSkipsSecondPurgeWithin300Seconds(): void
    {
        $svc = $this->buildExpiredPurgeService();
        $first = $svc->purgeExpiredForOwnerOpportunistic(9);
        self::assertArrayNotHasKey('skipped', $first);
        $second = $svc->purgeExpiredForOwnerOpportunistic(9);
        self::assertSame('throttle', $second['skipped'] ?? null);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testConcurrentLockBlocksSecondPurgeAttempt(): void
    {
        $svc = $this->buildExpiredPurgeService();
        $lockPath = $this->tmpRoot.'/var/cache/ops-purge-throttle/locks/owner-55.lock';
        $held = fopen($lockPath, 'c+');
        self::assertNotFalse($held);
        flock($held, \LOCK_EX);
        $summary = $svc->purgeExpiredForOwnerOpportunistic(55);
        self::assertSame('lock', $summary['skipped'] ?? null);
        flock($held, \LOCK_UN);
        fclose($held);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testListForOwnerSourceDoesNotInvokeGlobalPurge(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 4).'/src/Service/File/OperationsListService.php');
        self::assertStringContainsString('purgeExpiredForOwnerOpportunistic', $src);
        self::assertStringNotContainsString('purgeAllExpired', $src);
        self::assertStringContainsString('filterOpsTasksByRetention', $src);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testRunningActiveTaskAlwaysVisible(): void
    {
        self::assertTrue(OpsRetention::isOpsTaskVisible([
            'status' => 'running',
            'finishedAt' => null,
            'updatedAt' => time() - OpsRetention::TERMINAL_SECONDS - 100,
        ]));
    }

    public function testOwnerPurgeTouchesOnlyRequestedOwner(): void
    {
        $old = time() - OpsRetention::TERMINAL_SECONDS - 5;
        $recent = time() - 60;
        mkdir($this->tmpRoot.'/var/ops/chunk_upload/42', 0777, true);
        mkdir($this->tmpRoot.'/var/ops/chunk_upload/77', 0777, true);
        $path42 = $this->tmpRoot.'/var/ops/chunk_upload/42/expired.json';
        $path77 = $this->tmpRoot.'/var/ops/chunk_upload/77/recent.json';
        file_put_contents($path42, json_encode(['status' => 'done', 'finished_at' => $old], JSON_THROW_ON_ERROR));
        file_put_contents($path77, json_encode(['status' => 'done', 'finished_at' => $recent], JSON_THROW_ON_ERROR));
        $svc = $this->buildExpiredPurgeService();
        $summary = $svc->purgeExpiredForOwner(42);
        self::assertSame(1, $summary['snapshot_removed']);
        self::assertFileDoesNotExist($path42);
        self::assertFileExists($path77);
    }

    public function testOpportunisticPathNeverInvokesGlobalPurge(): void
    {
        $svc = $this->buildExpiredPurgeService();
        $svc->purgeExpiredForOwnerOpportunistic(3);
        $src = (string) file_get_contents(dirname(__DIR__, 4).'/src/Service/File/OperationsExpiredPurgeService.php');
        $body = $this->methodBody($src, 'purgeExpiredForOwnerOpportunistic');
        self::assertStringNotContainsString('purgeAllExpired', $body);
    }

    public function testIdempotentOwnerPurgeSummary(): void
    {
        $svc = $this->buildExpiredPurgeService();
        $a = $svc->purgeExpiredForOwner(1);
        $b = $svc->purgeExpiredForOwner(1);
        self::assertSame($a, $b);
    }

    public function testPurgeOrchestratorDocumentsSharedFileSafety(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 4).'/src/Service/File/OperationsExpiredPurgeService.php');
        self::assertStringContainsString('without touching SharedFile', $src);
        self::assertStringNotContainsString('SharedFileRepository', $src);
        self::assertStringNotContainsString('->remove(', $src);
    }

    public function testActiveOpsSnapshotNotPurged(): void
    {
        $old = time() - OpsRetention::TERMINAL_SECONDS - 5;
        mkdir($this->tmpRoot.'/var/ops/chunk_upload/9', 0777, true);
        $active = $this->tmpRoot.'/var/ops/chunk_upload/9/running.json';
        $terminal = $this->tmpRoot.'/var/ops/chunk_upload/9/recent_done.json';
        file_put_contents($active, json_encode(['status' => 'running', 'finished_at' => $old], JSON_THROW_ON_ERROR));
        file_put_contents($terminal, json_encode(['status' => 'done', 'finished_at' => time() - 100], JSON_THROW_ON_ERROR));
        $svc = $this->buildExpiredPurgeService();
        $svc->purgeExpiredForOwner(9);
        self::assertFileExists($active);
        self::assertFileExists($terminal);
    }

    public function testThrottleWindowIs300Seconds(): void
    {
        self::assertSame(300, OperationsExpiredPurgeService::OWNER_PURGE_THROTTLE_SECONDS);
    }

    public function testInactiveUserSeesNoExpiredHistoryAfterReturn(): void
    {
        $old = time() - OpsRetention::TERMINAL_SECONDS - 3600;
        $tasks = [
            ['status' => 'done', 'type' => 'file_encrypt', 'finishedAt' => $old, 'taskId' => 'a'],
            ['status' => 'running', 'type' => 'chunk_upload', 'finishedAt' => null, 'taskId' => 'b'],
        ];
        $visible = array_values(array_filter($tasks, static fn (array $t): bool => OpsRetention::isOpsTaskVisible($t)));
        self::assertCount(1, $visible);
        self::assertSame('b', $visible[0]['taskId']);
    }

    /**
     * @return OperationsExpiredPurgeService
     * @date 2026-11-27
     * @author Stephane H.
     */
    /**
     * @return OperationsExpiredPurgeService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function buildExpiredPurgeService(): OperationsExpiredPurgeService
    {
        $chunked = $this->makeChunkedService();

        return new OperationsExpiredPurgeService(
            $this->makeEncryptService($chunked),
            $this->makeExtractService(),
            $chunked,
            new ChunkUploadOpsService($this->tmpRoot, $chunked, new NullLogger()),
            new NullLogger(),
            $this->tmpRoot,
        );
    }

    /**
     * @return ChunkedUploadService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeChunkedService(): ChunkedUploadService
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
            chunkUploadOpsService: null,
        );
    }

    /**
     * @param ChunkedUploadService $chunked Chunk upload service.
     * @return UploadEncryptJobService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeEncryptService(ChunkedUploadService $chunked): UploadEncryptJobService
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
            $this->makePathMaterializer($sharedFileRepository),
            new ServerDiskSpaceService($this->tmpRoot),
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
     * @return ZipExtractService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeExtractService(): ZipExtractService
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
            folderPathMaterializerService: $this->makePathMaterializer($sharedFileRepository),
            databaseConnectionGuardian: new DatabaseConnectionGuardian(
                $this->createMock(ManagerRegistry::class),
                new NullLogger(),
            ),
            projectDir: $this->tmpRoot,
            plaintextScratchDirectory: new PlaintextScratchDirectory($this->tmpRoot),
        );
    }

    /**
     * @param SharedFileRepository $sharedFileRepository Shared file repository mock.
     * @return FolderPathMaterializerService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makePathMaterializer(SharedFileRepository $sharedFileRepository): FolderPathMaterializerService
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
     * @param string $source File contents.
     * @param string $method Method name.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function methodBody(string $source, string $method): string
    {
        if (!preg_match('/function\s+'.preg_quote($method, '/').'\([^)]*\)(?:\s*:\s*[^{]+)?\s*\{/', $source, $match, PREG_OFFSET_CAPTURE)) {
            return '';
        }
        $start = $match[0][1] + strlen($match[0][0]);
        $depth = 1;
        $len = strlen($source);
        for ($i = $start; $i < $len; ++$i) {
            $ch = $source[$i];
            if ($ch === '{') {
                ++$depth;
            } elseif ($ch === '}') {
                --$depth;
                if ($depth === 0) {
                    return substr($source, $start, $i - $start);
                }
            }
        }

        return '';
    }

    /**
     * @param string $path Root path.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function rmTree(string $path): void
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
                $this->rmTree($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($path);
    }
}