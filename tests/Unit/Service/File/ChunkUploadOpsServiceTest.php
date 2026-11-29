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
 * @brief E5.1 chunk_upload snapshot write/read OPS mapping.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class ChunkUploadOpsServiceTest extends TestCase
{
    private string $tmpRoot = '';

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir().'/stu_chunk_ops_'.bin2hex(random_bytes(4));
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
    public function testWriteAndListProducesChunkUploadOpsPayload(): void
    {
        $uploadId = str_repeat('a', 32);
        $service = $this->makeService();
        $finishedAt = time() - 3600;
        $task = $service->writeTerminalSnapshot(42, $uploadId, ChunkUploadOpsService::STATUS_DONE, [
            'label' => 'clip.mkv',
            'expected_bytes' => 1000,
            'received_bytes' => 1000,
            'encrypt_task_id' => str_repeat('b', 32),
            'created_at' => $finishedAt - 60,
            'finished_at' => $finishedAt,
        ]);

        self::assertSame($uploadId, $task['taskId']);
        self::assertSame(ChunkUploadOpsService::TYPE, $task['type']);
        self::assertSame('done', $task['status']);
        self::assertSame(100, $task['percent']);
        self::assertSame(str_repeat('b', 32), $task['payload']['encryptTaskId']);
        self::assertFalse($task['cancelSupported']);

        $listed = $service->listForOwner(42);
        self::assertCount(1, $listed);
        self::assertSame($uploadId, $listed[0]['taskId']);

        $loaded = $service->loadSnapshot(42, $uploadId);
        self::assertIsArray($loaded);
        self::assertSame('done', $loaded['status']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testListExcludesExpiredSnapshots(): void
    {
        $uploadId = str_repeat('c', 32);
        $service = $this->makeService();
        $oldFinished = time() - OpsRetention::TERMINAL_SECONDS - 60;
        $dir = $this->tmpRoot.'/var/ops/chunk_upload/7';
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/'.$uploadId.'.json', json_encode([
            'status' => 'done',
            'finished_at' => $oldFinished,
            'label' => 'x',
            'expected_bytes' => 1,
            'received_bytes' => 1,
            'created_at' => $oldFinished - 10,
            'updated_at' => $oldFinished,
        ], JSON_THROW_ON_ERROR));

        self::assertCount(0, $service->listForOwner(7));
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testInvalidUploadIdRejected(): void
    {
        $service = $this->makeService();
        $this->expectException(\InvalidArgumentException::class);
        $service->writeTerminalSnapshot(1, 'not-hex', ChunkUploadOpsService::STATUS_FAILED, []);
    }

    /**
     * @return ChunkUploadOpsService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeService(): ChunkUploadOpsService
    {
        return new ChunkUploadOpsService($this->tmpRoot, $this->makeChunkedService(), new NullLogger());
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