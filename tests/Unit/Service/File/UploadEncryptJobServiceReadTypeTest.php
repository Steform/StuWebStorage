<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\UploadEncryptJobService;
use PHPUnit\Framework\TestCase;

/**
 * @brief E5.5.2 public read alias upload_encrypt → file_encrypt without mutating disk.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class UploadEncryptJobServiceReadTypeTest extends TestCase
{
    private UploadEncryptJobService $service;

    protected function setUp(): void
    {
        $this->service = (new \ReflectionClass(UploadEncryptJobService::class))->newInstanceWithoutConstructor();
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testLegacyDiskUploadEncryptExposesFileEncryptPublic(): void
    {
        $public = $this->service->toPublicArray($this->baseMeta([
            'type' => UploadEncryptJobService::TYPE,
        ]));
        self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $public['type']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testNewDiskFileEncryptExposesFileEncryptPublic(): void
    {
        $public = $this->service->toPublicArray($this->baseMeta([
            'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
        ]));
        self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $public['type']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testPublicPreservesTaskIdProgressStatusTimestampsAndErrors(): void
    {
        $taskId = str_repeat('1', 32);
        $uploadId = str_repeat('2', 32);
        $createdAt = 1_700_000_000;
        $updatedAt = 1_700_000_100;
        $finishedAt = 1_700_000_200;
        $public = $this->service->toPublicArray([
            'task_id' => $taskId,
            'type' => UploadEncryptJobService::TYPE,
            'status' => UploadEncryptJobService::STATUS_FAILED,
            'upload_id' => $uploadId,
            'plain_total' => 1000,
            'plain_done' => 250,
            'error_key' => 'files.flash.storage_failed',
            'label' => 'report.pdf',
            'modal_key' => 'files_upload',
            'shared_file_id' => null,
            'notified' => true,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
            'finished_at' => $finishedAt,
        ]);
        self::assertSame($taskId, $public['taskId']);
        self::assertNotSame($uploadId, $public['taskId']);
        self::assertSame($uploadId, $public['uploadId']);
        self::assertSame(UploadEncryptJobService::STATUS_FAILED, $public['status']);
        self::assertSame(250, $public['doneBytes']);
        self::assertSame(1000, $public['totalBytes']);
        self::assertSame(25, $public['percent']);
        self::assertSame('files.flash.storage_failed', $public['errorKey']);
        self::assertSame($createdAt, $public['createdAt']);
        self::assertSame($updatedAt, $public['updatedAt']);
        self::assertSame($finishedAt, $public['finishedAt']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testPublicUploadIdNullWhenAbsentOrInvalid(): void
    {
        $noField = $this->service->toPublicArray($this->baseMeta([
            'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
        ]));
        self::assertNull($noField['uploadId']);
        $invalid = $this->service->toPublicArray($this->baseMeta([
            'type' => UploadEncryptJobService::TYPE,
            'upload_id' => 'bad-id',
        ]));
        self::assertNull($invalid['uploadId']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testGetPublicDoesNotRewriteHistoricalDiskType(): void
    {
        $tmpRoot = sys_get_temp_dir().'/stu_enc_read_'.bin2hex(random_bytes(4));
        $owner = 42;
        $taskId = str_repeat('f', 32);
        $dir = $tmpRoot.'/var/tasks/'.$owner;
        mkdir($dir, 0777, true);
        $diskPath = $dir.'/'.$taskId.'.json';
        $diskBefore = json_encode([
            'task_id' => $taskId,
            'type' => UploadEncryptJobService::TYPE,
            'status' => UploadEncryptJobService::STATUS_DONE,
            'plain_total' => 8,
            'plain_done' => 8,
            'upload_id' => str_repeat('a', 32),
            'label' => 'legacy.bin',
            'created_at' => 100,
            'updated_at' => 200,
            'finished_at' => 200,
        ], JSON_THROW_ON_ERROR);
        file_put_contents($diskPath, $diskBefore);

        try {
            $live = (new \ReflectionClass(UploadEncryptJobService::class))->newInstanceWithoutConstructor();
            $projectDir = new \ReflectionProperty(UploadEncryptJobService::class, 'projectDir');
            $projectDir->setValue($live, $tmpRoot);
            $loadMeta = new \ReflectionMethod(UploadEncryptJobService::class, 'loadMeta');
            /** @var array<string, mixed>|null $meta */
            $meta = $loadMeta->invoke($live, $owner, $taskId);
            self::assertIsArray($meta);
            $public = $live->toPublicArray($meta);
            self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $public['type']);
            self::assertSame($diskBefore, (string) file_get_contents($diskPath));
            /** @var array<string, mixed> $meta */
            $meta = json_decode($diskBefore, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(UploadEncryptJobService::TYPE, $meta['type']);
        } finally {
            $this->rmTree($tmpRoot);
        }
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testUnknownDiskTypeIsNotSilentlyMappedToFileEncrypt(): void
    {
        $public = $this->service->toPublicArray($this->baseMeta([
            'type' => 'chunk_upload',
        ]));
        self::assertSame('chunk_upload', $public['type']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testMissingDiskTypeDefaultsToPublicFileEncrypt(): void
    {
        $meta = $this->baseMeta([]);
        unset($meta['type']);
        $public = $this->service->toPublicArray($meta);
        self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $public['type']);
    }

    /**
     * @param array<string, mixed> $overrides Field overrides.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function baseMeta(array $overrides): array
    {
        return array_merge([
            'task_id' => str_repeat('9', 32),
            'status' => UploadEncryptJobService::STATUS_RUNNING,
            'plain_total' => 4,
            'plain_done' => 2,
            'label' => 'x.bin',
            'created_at' => 1,
            'updated_at' => 2,
        ], $overrides);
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