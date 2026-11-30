<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\ChunkUploadOpsService;
use App\Service\File\OperationsChunkEncryptDedup;
use App\Service\File\OperationsListService;
use App\Service\File\UploadEncryptJobService;
use PHPUnit\Framework\TestCase;

/**
 * @brief E5.5.4 list pipeline: normalizeEncrypt → A1 dedup with public file_encrypt.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class OperationsListServiceListForOwnerTest extends TestCase
{
    private const UPLOAD_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const ENCRYPT_TASK = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private OperationsListService $listService;

    private \ReflectionMethod $normalizeEncrypt;

    private \ReflectionMethod $normalizeChunkUpload;

    protected function setUp(): void
    {
        $this->listService = (new \ReflectionClass(OperationsListService::class))->newInstanceWithoutConstructor();
        $this->normalizeEncrypt = new \ReflectionMethod(OperationsListService::class, 'normalizeEncrypt');
        $this->normalizeChunkUpload = new \ReflectionMethod(OperationsListService::class, 'normalizeChunkUpload');
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testListPipelineExposesFileEncryptWhenChunkDone(): void
    {
        $tasks = [
            $this->normalizeChunk($this->chunkRow(ChunkUploadOpsService::STATUS_DONE, 300)),
            $this->normalizeEncrypt($this->encryptUpstreamRow('running', UploadEncryptJobService::TYPE)),
        ];
        $out = OperationsChunkEncryptDedup::filter($tasks);
        self::assertCount(2, $out);
        self::assertSame(ChunkUploadOpsService::TYPE, $out[0]['type']);
        self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $out[1]['type']);
        self::assertSame(self::UPLOAD_ID, $out[1]['payload']['uploadId']);
        self::assertSame(self::ENCRYPT_TASK, $out[1]['payload']['encryptTaskId']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testUnknownOpsStatusRowsDroppedFromListPipeline(): void
    {
        $filter = new \ReflectionMethod(OperationsListService::class, 'filterOpsTasksWithKnownStatus');
        $rows = [
            ['taskId' => 'x', 'type' => 'zip_extract', 'status' => 'running'],
            ['taskId' => 'y', 'type' => 'chunk_upload', 'status' => 'bogus'],
            ['taskId' => 'z', 'type' => 'file_encrypt', 'status' => 'done'],
        ];
        $out = $filter->invoke($this->listService, $rows);
        self::assertCount(2, $out);
        self::assertSame('zip_extract', $out[0]['type']);
        self::assertSame('file_encrypt', $out[1]['type']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testListPipelineDedupAfterNormalizeHidesFileEncryptWhenChunkActive(): void
    {
        $tasks = [
            $this->normalizeChunk($this->chunkRow('running', 400)),
            $this->normalizeEncrypt($this->encryptUpstreamRow('running', UploadEncryptJobService::TYPE_FILE_ENCRYPT)),
        ];
        $out = OperationsChunkEncryptDedup::filter($tasks);
        self::assertCount(1, $out);
        self::assertSame(ChunkUploadOpsService::TYPE, $out[0]['type']);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testListForOwnerPassesOwnerUserIdToChunkAndEncryptSources(): void
    {
        $src = (string) file_get_contents(
            dirname(__DIR__, 4).'/src/Service/File/OperationsListService.php',
        );
        self::assertStringContainsString('listUploadOpsForOwner($ownerUserId)', $src);
        self::assertStringContainsString('listForOwner($ownerUserId)', $src);
        self::assertStringContainsString('OperationsChunkEncryptDedup::filter($tasks)', $src);
    }

    /**
     * @param array<string, mixed> $row Upstream chunk row.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function normalizeChunk(array $row): array
    {
        /** @var array<string, mixed> $out */
        $out = $this->normalizeChunkUpload->invoke($this->listService, $row);

        return $out;
    }

    /**
     * @param array<string, mixed> $row Upstream encrypt row.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function normalizeEncrypt(array $row): array
    {
        /** @var array<string, mixed> $out */
        $out = $this->normalizeEncrypt->invoke($this->listService, $row);

        return $out;
    }

    /**
     * @param string $status Chunk status.
     * @param int $updatedAt Sort key.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function chunkRow(string $status, int $updatedAt): array
    {
        return [
            'taskId' => self::UPLOAD_ID,
            'type' => ChunkUploadOpsService::TYPE,
            'status' => $status,
            'updatedAt' => $updatedAt,
            'payload' => ['uploadId' => self::UPLOAD_ID],
        ];
    }

    /**
     * @param string $status Encrypt status.
     * @param string $type Legacy or file_encrypt upstream type.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function encryptUpstreamRow(string $status, string $type): array
    {
        return [
            'taskId' => self::ENCRYPT_TASK,
            'type' => $type,
            'status' => $status,
            'uploadId' => self::UPLOAD_ID,
            'updatedAt' => 100,
            'doneBytes' => 0,
            'totalBytes' => 10,
            'percent' => 0,
        ];
    }
}