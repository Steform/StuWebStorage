<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\ChunkUploadOpsService;
use App\Service\File\OperationsChunkEncryptDedup;
use App\Service\File\UploadEncryptJobService;
use PHPUnit\Framework\TestCase;

/**
 * @brief E5.4 rule A1 inter-type dedup tests (E5.5.3 file_encrypt).
 * @date 2026-11-27
 * @author Stephane H.
 */
final class OperationsChunkEncryptDedupTest extends TestCase
{
  private const UPLOAD_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

  private const ENCRYPT_ID = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testHidesEncryptWhileChunkUploadActive(): void
  {
    $tasks = [
      $this->chunkRow('running'),
      $this->encryptRow('running'),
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
  public function testHidesEncryptWhileChunkUploadPending(): void
  {
    $extract = [
      'taskId' => str_repeat('x', 32),
      'type' => 'zip_extract',
      'status' => 'running',
    ];
    $tasks = [
      $this->chunkRow('pending'),
      $this->encryptRow('running'),
      $extract,
    ];
    $out = OperationsChunkEncryptDedup::filter($tasks);
    self::assertCount(2, $out);
    self::assertSame(ChunkUploadOpsService::TYPE, $out[0]['type']);
    self::assertSame('pending', $out[0]['status']);
    self::assertSame('zip_extract', $out[1]['type']);
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testHidesEncryptWhenChunkCancelled(): void
  {
    $tasks = [
      $this->chunkRow(ChunkUploadOpsService::STATUS_CANCELLED),
      $this->encryptRow('running'),
    ];
    $out = OperationsChunkEncryptDedup::filter($tasks);
    self::assertCount(1, $out);
    self::assertSame(ChunkUploadOpsService::TYPE, $out[0]['type']);
    self::assertSame(ChunkUploadOpsService::STATUS_CANCELLED, $out[0]['status']);
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testTwoDistinctUploadIdsDoNotCrossSuppress(): void
  {
    $uploadA = str_repeat('1', 32);
    $uploadB = str_repeat('2', 32);
    $encryptA = str_repeat('a', 32);
    $encryptB = str_repeat('b', 32);
    $tasks = [
      $this->chunkRow('running', $uploadA),
      $this->encryptRow('running', $uploadA, $encryptA),
      $this->chunkRow(ChunkUploadOpsService::STATUS_DONE, $uploadB),
      $this->encryptRow(UploadEncryptJobService::STATUS_DONE, $uploadB, $encryptB),
    ];
    $out = OperationsChunkEncryptDedup::filter($tasks);
    self::assertCount(3, $out);
    $typesByUpload = [];
    foreach ($out as $row) {
      $uid = $row['type'] === ChunkUploadOpsService::TYPE
        ? (string) ($row['taskId'] ?? '')
        : (string) ($row['payload']['uploadId'] ?? '');
      $typesByUpload[$uid][] = (string) ($row['type'] ?? '');
    }
    self::assertSame(
      [ChunkUploadOpsService::TYPE],
      $typesByUpload[$uploadA],
    );
    self::assertSame(
      [ChunkUploadOpsService::TYPE, UploadEncryptJobService::TYPE],
      $typesByUpload[$uploadB],
    );
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testShowsBothWhenChunkDoneAndEncryptRunning(): void
  {
    $tasks = [
      $this->chunkRow(ChunkUploadOpsService::STATUS_DONE),
      $this->encryptRow('running'),
    ];
    self::assertCount(2, OperationsChunkEncryptDedup::filter($tasks));
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testHidesEncryptWhenChunkFailed(): void
  {
    $tasks = [
      $this->chunkRow(ChunkUploadOpsService::STATUS_FAILED),
      $this->encryptRow('running'),
    ];
    self::assertCount(1, OperationsChunkEncryptDedup::filter($tasks));
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testLegacyEncryptWithoutChunkUnchanged(): void
  {
    $otherUpload = str_repeat('c', 32);
    $tasks = [$this->encryptRow('done', $otherUpload)];
    self::assertCount(1, OperationsChunkEncryptDedup::filter($tasks));
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testEncryptWithoutUploadIdNeverFiltered(): void
  {
    $tasks = [
      $this->chunkRow('running'),
      $this->encryptRow('running', null),
    ];
    self::assertCount(2, OperationsChunkEncryptDedup::filter($tasks));
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testTerminalPairDoneDoneKept(): void
  {
    $tasks = [
      $this->chunkRow(ChunkUploadOpsService::STATUS_DONE),
      $this->encryptRow(UploadEncryptJobService::STATUS_DONE),
    ];
    $out = OperationsChunkEncryptDedup::filter($tasks);
    self::assertCount(2, $out);
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testHidesFileEncryptWhileChunkUploadActive(): void
  {
    $tasks = [
      $this->chunkRow('running'),
      $this->encryptRow('running', type: UploadEncryptJobService::TYPE_FILE_ENCRYPT),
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
  public function testHidesFileEncryptWhenChunkFailed(): void
  {
    $tasks = [
      $this->chunkRow(ChunkUploadOpsService::STATUS_FAILED),
      $this->encryptRow('running', type: UploadEncryptJobService::TYPE_FILE_ENCRYPT),
    ];
    $out = OperationsChunkEncryptDedup::filter($tasks);
    self::assertCount(1, $out);
    self::assertSame(ChunkUploadOpsService::TYPE, $out[0]['type']);
    self::assertSame(ChunkUploadOpsService::STATUS_FAILED, $out[0]['status']);
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testHidesFileEncryptWhenChunkCancelled(): void
  {
    $tasks = [
      $this->chunkRow(ChunkUploadOpsService::STATUS_CANCELLED),
      $this->encryptRow('running', type: UploadEncryptJobService::TYPE_FILE_ENCRYPT),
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
  public function testShowsBothWhenChunkDoneAndFileEncryptRunning(): void
  {
    $tasks = [
      $this->chunkRow(ChunkUploadOpsService::STATUS_DONE),
      $this->encryptRow('running', type: UploadEncryptJobService::TYPE_FILE_ENCRYPT),
    ];
    $out = OperationsChunkEncryptDedup::filter($tasks);
    self::assertCount(2, $out);
    self::assertSame(
      [ChunkUploadOpsService::TYPE, UploadEncryptJobService::TYPE_FILE_ENCRYPT],
      array_column($out, 'type'),
    );
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testTerminalPairDoneDoneKeptWithFileEncrypt(): void
  {
    $tasks = [
      $this->chunkRow(ChunkUploadOpsService::STATUS_DONE),
      $this->encryptRow(
        UploadEncryptJobService::STATUS_DONE,
        type: UploadEncryptJobService::TYPE_FILE_ENCRYPT,
      ),
    ];
    self::assertCount(2, OperationsChunkEncryptDedup::filter($tasks));
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testShowsBothWhenChunkDoneAndFileEncryptFailed(): void
  {
    $tasks = [
      $this->chunkRow(ChunkUploadOpsService::STATUS_DONE),
      $this->encryptRow(
        UploadEncryptJobService::STATUS_FAILED,
        type: UploadEncryptJobService::TYPE_FILE_ENCRYPT,
      ),
    ];
    $out = OperationsChunkEncryptDedup::filter($tasks);
    self::assertCount(2, $out);
    self::assertSame(UploadEncryptJobService::STATUS_FAILED, $out[1]['status']);
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testLegacyUploadEncryptStillHiddenWhenChunkActive(): void
  {
    $tasks = [
      $this->chunkRow('pending'),
      $this->encryptRow('running', type: UploadEncryptJobService::TYPE),
    ];
    self::assertCount(1, OperationsChunkEncryptDedup::filter($tasks));
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testFileEncryptWithoutUploadIdNeverFiltered(): void
  {
    $tasks = [
      $this->chunkRow('running'),
      $this->encryptRow('running', null, type: UploadEncryptJobService::TYPE_FILE_ENCRYPT),
    ];
    self::assertCount(2, OperationsChunkEncryptDedup::filter($tasks));
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testTwoUploadIdsFileEncryptNoCrossSuppress(): void
  {
    $uploadA = str_repeat('3', 32);
    $uploadB = str_repeat('4', 32);
    $tasks = [
      $this->chunkRow('running', $uploadA),
      $this->encryptRow('running', $uploadA, str_repeat('e', 32), UploadEncryptJobService::TYPE_FILE_ENCRYPT),
      $this->chunkRow(ChunkUploadOpsService::STATUS_DONE, $uploadB),
      $this->encryptRow(
        UploadEncryptJobService::STATUS_DONE,
        $uploadB,
        str_repeat('f', 32),
        UploadEncryptJobService::TYPE_FILE_ENCRYPT,
      ),
    ];
    $out = OperationsChunkEncryptDedup::filter($tasks);
    self::assertCount(3, $out);
    $chunkCount = 0;
    foreach ($out as $row) {
      if (($row['type'] ?? '') === ChunkUploadOpsService::TYPE) {
        ++$chunkCount;
      }
    }
    self::assertSame(2, $chunkCount);
  }

  /**
   * @return void
   * @date 2026-11-27
   * @author Stephane H.
   */
  public function testEveryChunkRowIsAlwaysRetained(): void
  {
    $uploadA = self::UPLOAD_ID;
    $uploadB = str_repeat('5', 32);
    $tasks = [
      $this->chunkRow('running', $uploadA),
      $this->chunkRow('pending', $uploadB),
      $this->encryptRow('running', $uploadA, type: UploadEncryptJobService::TYPE_FILE_ENCRYPT),
    ];
    $out = OperationsChunkEncryptDedup::filter($tasks);
    self::assertCount(2, $out);
    self::assertSame(
      [ChunkUploadOpsService::TYPE, ChunkUploadOpsService::TYPE],
      array_column($out, 'type'),
    );
  }

  /**
   * @param string $status Chunk status.
   * @param string|null $uploadId Upload id (defaults to shared fixture id).
   * @return array<string, mixed>
   * @date 2026-11-27
   * @author Stephane H.
   */
  private function chunkRow(string $status, ?string $uploadId = self::UPLOAD_ID): array
  {
    $id = $uploadId ?? self::UPLOAD_ID;

    return [
      'taskId' => $id,
      'type' => ChunkUploadOpsService::TYPE,
      'status' => $status,
      'payload' => ['uploadId' => $id],
    ];
  }

  /**
   * @param string $status Encrypt status.
   * @param string|null $uploadId Correlation upload id.
   * @param string|null $encryptTaskId Encrypt task id.
   * @return array<string, mixed>
   * @date 2026-11-27
   * @author Stephane H.
   */
  private function encryptRow(
    string $status,
    ?string $uploadId = self::UPLOAD_ID,
    ?string $encryptTaskId = self::ENCRYPT_ID,
    string $type = UploadEncryptJobService::TYPE,
  ): array {
    $row = [
      'taskId' => $encryptTaskId ?? self::ENCRYPT_ID,
      'type' => $type,
      'status' => $status,
      'payload' => [],
    ];
    if ($uploadId !== null) {
      $row['payload']['uploadId'] = $uploadId;
    }

    return $row;
  }
}