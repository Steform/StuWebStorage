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
 * @brief Retention purge rules for OPS metadata on disk.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class OpsExpiredPurgeTest extends TestCase
{
    private string $tmpRoot = '';

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir().'/stu_ops_purge_'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot.'/var/tasks/42', 0777, true);
        mkdir($this->tmpRoot.'/var/ops/chunk_upload/7', 0777, true);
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
    public function testSnapshotPurgedOnlyWhenTerminalFinishedAtExpired(): void
    {
        $old = time() - OpsRetention::TERMINAL_SECONDS - 5;
        $recent = time() - 100;
        $expiredPath = $this->tmpRoot.'/var/ops/chunk_upload/7/up1.json';
        $keepPath = $this->tmpRoot.'/var/ops/chunk_upload/7/up2.json';
        file_put_contents($expiredPath, json_encode([
            'status' => 'done',
            'finished_at' => $old,
        ], JSON_THROW_ON_ERROR));
        file_put_contents($keepPath, json_encode([
            'status' => 'failed',
            'finished_at' => $recent,
        ], JSON_THROW_ON_ERROR));

        $service = new ChunkUploadOpsService($this->tmpRoot, $this->makeChunkedService(), new NullLogger());
        $result = $service->purgeExpiredForOwner(7);
        self::assertSame(1, $result['removed']);
        self::assertFileDoesNotExist($expiredPath);
        self::assertFileExists($keepPath);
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