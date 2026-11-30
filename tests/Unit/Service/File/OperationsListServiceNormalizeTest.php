<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\ChunkUploadOpsService;
use App\Service\File\OperationsListService;
use App\Service\File\UploadEncryptJobService;
use PHPUnit\Framework\TestCase;

/**
 * @brief E5.4 / E5.5.4 OperationsListService normalization tests via reflection.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class OperationsListServiceNormalizeTest extends TestCase
{
  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testNormalizeEncryptMovesUploadIdIntoPayload(): void
  {
    $service = $this->makeListService();
    $method = new \ReflectionMethod(OperationsListService::class, 'normalizeEncrypt');
    /** @var array<string, mixed> $out */
    $out = $method->invoke($service, [
      'taskId' => str_repeat('e', 32),
      'type' => UploadEncryptJobService::TYPE,
      'status' => 'running',
      'uploadId' => str_repeat('u', 32),
      'sharedFileId' => 42,
    ]);
    self::assertArrayNotHasKey('uploadId', $out);
    self::assertSame(str_repeat('u', 32), $out['payload']['uploadId']);
    self::assertSame(42, $out['payload']['sharedFileId']);
    self::assertSame('files.ops.phase.encrypt', $out['phaseKey']);
    self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $out['type']);
    self::assertSame(str_repeat('e', 32), $out['payload']['encryptTaskId']);
    self::assertNotSame($out['payload']['uploadId'], $out['payload']['encryptTaskId']);
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testNormalizeEncryptKeepsFileEncryptType(): void
  {
    $service = $this->makeListService();
    $method = new \ReflectionMethod(OperationsListService::class, 'normalizeEncrypt');
    /** @var array<string, mixed> $out */
    $out = $method->invoke($service, [
      'taskId' => str_repeat('a', 32),
      'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
      'status' => 'done',
      'uploadId' => str_repeat('b', 32),
      'plain_total' => 0,
    ]);
    self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $out['type']);
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testNormalizeEncryptPreservesStatusProgressAndTimestamps(): void
  {
    $service = $this->makeListService();
    $method = new \ReflectionMethod(OperationsListService::class, 'normalizeEncrypt');
    /** @var array<string, mixed> $out */
    $out = $method->invoke($service, [
      'taskId' => str_repeat('c', 32),
      'type' => UploadEncryptJobService::TYPE,
      'status' => 'failed',
      'doneBytes' => 12,
      'totalBytes' => 40,
      'percent' => 30,
      'errorKey' => 'files.flash.storage_failed',
      'createdAt' => 100,
      'updatedAt' => 200,
      'finishedAt' => 200,
    ]);
    self::assertSame('failed', $out['status']);
    self::assertSame(12, $out['doneBytes']);
    self::assertSame(40, $out['totalBytes']);
    self::assertSame(30, $out['percent']);
    self::assertSame('files.flash.storage_failed', $out['errorKey']);
    self::assertSame(100, $out['createdAt']);
    self::assertSame(200, $out['updatedAt']);
    self::assertSame(200, $out['finishedAt']);
    self::assertSame(UploadEncryptJobService::TYPE_FILE_ENCRYPT, $out['type']);
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testNormalizeEncryptUnknownTypeNotSilentlyMapped(): void
  {
    $service = $this->makeListService();
    $method = new \ReflectionMethod(OperationsListService::class, 'normalizeEncrypt');
    /** @var array<string, mixed> $out */
    $out = $method->invoke($service, [
      'taskId' => str_repeat('d', 32),
      'type' => 'zip_extract',
      'status' => 'running',
    ]);
    self::assertSame('zip_extract', $out['type']);
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testNormalizeEncryptCorrelationKeyFallsBackToTaskIdWithoutUploadId(): void
  {
    $taskId = str_repeat('9', 32);
    $service = $this->makeListService();
    $method = new \ReflectionMethod(OperationsListService::class, 'normalizeEncrypt');
    /** @var array<string, mixed> $out */
    $out = $method->invoke($service, [
      'taskId' => $taskId,
      'type' => UploadEncryptJobService::TYPE_FILE_ENCRYPT,
      'status' => 'running',
    ]);
    self::assertNull($out['payload']['uploadId']);
    self::assertSame($taskId, $out['payload']['correlationKey']);
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testNormalizeChunkUploadEnsuresCorrelationPayload(): void
  {
    $uploadId = str_repeat('f', 32);
    $service = $this->makeListService();
    $method = new \ReflectionMethod(OperationsListService::class, 'normalizeChunkUpload');
    /** @var array<string, mixed> $out */
    $out = $method->invoke($service, [
      'taskId' => $uploadId,
      'type' => ChunkUploadOpsService::TYPE,
      'status' => 'running',
      'payload' => [],
    ]);
    self::assertSame($uploadId, $out['payload']['uploadId']);
    self::assertSame($uploadId, $out['payload']['correlationKey']);
  }

  private function makeListService(): OperationsListService
  {
    $ref = new \ReflectionClass(OperationsListService::class);

    return $ref->newInstanceWithoutConstructor();
  }
}