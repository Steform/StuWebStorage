<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Service\Audit\UploadDiagnosticLogger;

/**
 * @brief Finalize upload: terminal chunk_upload snapshot then encrypt job (E5.6).
 * @date 2026-11-27
 * @author Stephane H.
 */
final class UploadFinalizeOrchestrationService
{
    private const SNAPSHOT_WRITE_ATTEMPTS = 3;

    public function __construct(
        private readonly ChunkUploadOpsService $chunkUploadOpsService,
        private readonly UploadEncryptJobService $uploadEncryptJobService,
        private readonly UploadDiagnosticLogger $uploadDiagnosticLogger,
    ) {
    }

    /**
     * @brief Validate session, create encrypt job, write chunk_upload done snapshot with encrypt link.
     * @param int $ownerUserId Storage owner id.
     * @param string $uploadId Chunk session id (32 hex).
     * @param int $maxUploadBytes Application upload size cap.
     * @return array<string, mixed> Public encrypt task from UploadEncryptJobService.
     * @throws \RuntimeException When finalize cannot create encrypt (snapshot failed written when possible).
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function finalizeAndStartEncrypt(int $ownerUserId, string $uploadId, int $maxUploadBytes): array
    {
        $linkedTask = $this->resolveExistingEncryptTask($ownerUserId, $uploadId);
        if ($linkedTask !== null) {
            $encryptTaskId = (string) ($linkedTask['taskId'] ?? '');
            $this->writeDoneSnapshotWithRetry($ownerUserId, $uploadId, $encryptTaskId);

            return $linkedTask;
        }

        $this->assertNoTerminalUploadBlock($ownerUserId, $uploadId);

        try {
            $task = $this->uploadEncryptJobService->createFromUploadSession($ownerUserId, $uploadId, $maxUploadBytes);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === UploadBatchService::EXCEPTION_ENCRYPT_REFUSED) {
                throw $e;
            }
            $this->writeFailedSnapshotBestEffort($ownerUserId, $uploadId, $e);
            throw $e;
        }

        $encryptTaskId = (string) ($task['taskId'] ?? '');
        $this->writeDoneSnapshotWithRetry($ownerUserId, $uploadId, $encryptTaskId);

        return $task;
    }

    /**
     * @brief Refuse encrypt creation when upload already closed as failed or cancelled (E5 / A1).
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload session id.
     * @return void
     * @throws \RuntimeException When snapshot blocks encrypt start.
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function assertNoTerminalUploadBlock(int $ownerUserId, string $uploadId): void
    {
        $snapshot = $this->chunkUploadOpsService->loadSnapshot($ownerUserId, $uploadId);
        if ($snapshot === null) {
            return;
        }
        $status = (string) ($snapshot['status'] ?? '');
        if ($status === ChunkUploadOpsService::STATUS_FAILED) {
            $key = trim((string) ($snapshot['error_key'] ?? ''));
            throw new \RuntimeException($key !== '' ? $key : ChunkUploadOpsService::ERROR_KEY_DEFAULT_FAILED);
        }
        if ($status === ChunkUploadOpsService::STATUS_CANCELLED) {
            throw new \RuntimeException(ChunkUploadOpsService::ERROR_KEY_DEFAULT_CANCELLED);
        }
    }

    /**
     * @brief Idempotent replay: snapshot link or live encrypt row for this upload_id (sequential only).
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload session id.
     * @return array<string, mixed>|null Public encrypt task when already started.
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function resolveExistingEncryptTask(int $ownerUserId, string $uploadId): ?array
    {
        $snapshot = $this->chunkUploadOpsService->loadSnapshot($ownerUserId, $uploadId);
        if ($snapshot !== null && ($snapshot['status'] ?? '') === ChunkUploadOpsService::STATUS_DONE) {
            $linkedId = $snapshot['encrypt_task_id'] ?? null;
            if (\is_string($linkedId) && $linkedId !== '' && preg_match('/^[a-f0-9]{32}$/', $linkedId) === 1) {
                try {
                    return $this->uploadEncryptJobService->getPublic($ownerUserId, $linkedId);
                } catch (\RuntimeException $e) {
                    $this->uploadDiagnosticLogger->fail('upload.finalize.encrypt_link_stale', [
                        'owner_user_id' => $ownerUserId,
                        'upload_id' => $uploadId,
                        'encrypt_task_id' => $linkedId,
                    ], $e);
                }
            }
        }

        return $this->findEncryptJobByUploadId($ownerUserId, $uploadId);
    }

    /**
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload correlation id.
     * @return array<string, mixed>|null
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function findEncryptJobByUploadId(int $ownerUserId, string $uploadId): ?array
    {
        foreach ($this->uploadEncryptJobService->listForOwner($ownerUserId) as $row) {
            if (($row['uploadId'] ?? null) === $uploadId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload id.
     * @param string $encryptTaskId Encrypt job task id.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function writeDoneSnapshotWithRetry(int $ownerUserId, string $uploadId, string $encryptTaskId): void
    {
        if ($encryptTaskId === '') {
            return;
        }

        $context = [
            'encrypt_task_id' => $encryptTaskId,
        ];
        $last = null;
        for ($attempt = 1; $attempt <= self::SNAPSHOT_WRITE_ATTEMPTS; ++$attempt) {
            try {
                $this->chunkUploadOpsService->transitionActiveToDone(
                    $ownerUserId,
                    $uploadId,
                    $context,
                    false,
                );

                return;
            } catch (\Throwable $e) {
                $last = $e;
                if ($attempt < self::SNAPSHOT_WRITE_ATTEMPTS) {
                    usleep(50_000);
                }
            }
        }

        $this->uploadDiagnosticLogger->fail('upload.finalize.snapshot_done', [
            'owner_user_id' => $ownerUserId,
            'upload_id' => $uploadId,
            'encrypt_task_id' => $encryptTaskId,
            'attempts' => self::SNAPSHOT_WRITE_ATTEMPTS,
        ], $last);
    }

    /**
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload id.
     * @param \RuntimeException $cause Finalize failure.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function writeFailedSnapshotBestEffort(
        int $ownerUserId,
        string $uploadId,
        \RuntimeException $cause,
    ): void {
        try {
            $this->chunkUploadOpsService->transitionActiveToFailed(
                $ownerUserId,
                $uploadId,
                ['error_key' => $this->snapshotErrorKeyFromException($cause)],
                true,
            );
        } catch (\Throwable $e) {
            $this->uploadDiagnosticLogger->fail('upload.finalize.snapshot_failed', [
                'owner_user_id' => $ownerUserId,
                'upload_id' => $uploadId,
                'error_code' => $cause->getMessage(),
            ], $e);
        }
    }

    /**
     * @param \RuntimeException $exception Encrypt/finalize error.
     * @return string Snapshot error_key.
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function snapshotErrorKeyFromException(\RuntimeException $exception): string
    {
        $message = trim($exception->getMessage());
        if ($message !== '' && preg_match('/^[a-z][a-z0-9_.]+$/', $message) === 1) {
            return $message;
        }

        return ChunkUploadOpsService::ERROR_KEY_DEFAULT_FAILED;
    }
}