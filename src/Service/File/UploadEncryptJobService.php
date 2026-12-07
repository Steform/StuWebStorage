<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\Folder;
use App\Entity\SharedFile;
use App\Service\Admin\ServerDiskSpaceService;
use App\Service\Audit\UploadDiagnosticLogger;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Infrastructure\RuntimePermissionFailure;
use App\Service\Share\FolderTreeService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @brief Background upload-encrypt jobs with tick progress, cancel, and task listing.
 * @date 2026-11-09
 * @author Stephane H.
 */
final class UploadEncryptJobService
{
    /** @brief Disk meta type for newly created encrypt jobs (E5.5.1). */
    public const TYPE_FILE_ENCRYPT = 'file_encrypt';

    /**
     * @brief Legacy on-disk / E5.4 dedup discriminator (E5.5.3 until extended to file_encrypt).
     * @date 2026-11-27
     * @author Stephane H.
     */
    public const TYPE = 'upload_encrypt';

    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    private const META_SUFFIX = '.json';

    private const CANCEL_SUFFIX = '.cancel';

    private const SESSION_TTL_SECONDS = OpsRetention::RUNNING_SESSION_SECONDS;

    private const TERMINAL_RETENTION_SECONDS = OpsRetention::TERMINAL_SECONDS;

    /** @brief Plaintext bytes processed per HTTP tick (~8 MiB) — stays under proxy/PHP timeouts. */
    private const TICK_PLAIN_BUDGET = 8388608;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FolderTreeService $folderTreeService,
        private readonly FileEncryptionService $fileEncryptionService,
        private readonly UserStorageQuotaService $userStorageQuotaService,
        private readonly FolderPathMaterializerService $folderPathMaterializerService,
        private readonly ServerDiskSpaceService $serverDiskSpaceService,
        private readonly ChunkedUploadService $chunkedUploadService,
        private readonly UploadDiagnosticLogger $uploadDiagnosticLogger,
        private readonly DatabaseConnectionGuardian $databaseConnectionGuardian,
        private readonly string $projectDir,
        private readonly ?UploadBatchService $uploadBatchService = null,
    ) {
    }

    /**
     * @brief Validate assembled chunk session and create a running encrypt job.
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Chunk upload session id.
     * @param int $maxUploadBytes Max allowed plaintext size.
     * @return array<string, mixed> Public task payload.
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function createFromUploadSession(int $ownerUserId, string $uploadId, int $maxUploadBytes): array
    {
        $this->purgeExpiredForOwner($ownerUserId);
        $jobCtx = [
            'owner_user_id' => $ownerUserId,
            'upload_id' => $uploadId,
            'max_upload_bytes' => $maxUploadBytes,
        ];
        $session = $this->chunkedUploadService->loadSessionMeta($ownerUserId, $uploadId);
        if ($session === null) {
            $this->throwLogged('upload.encrypt.session', 'chunk_upload.session_not_found', $jobCtx);
        }
        $sessionBatchId = $session['batch_id'] ?? null;
        if (\is_string($sessionBatchId) && preg_match('/^[a-f0-9]{32}$/', $sessionBatchId)) {
            $this->uploadBatchService?->assertEncryptAllowed($ownerUserId, $sessionBatchId);
        }

        $expectedTotal = (int) ($session['expected_bytes'] ?? 0);
        $received = (int) ($session['received_bytes'] ?? 0);
        $jobCtx['plain_total'] = $expectedTotal;
        $jobCtx['received_bytes'] = $received;
        if ($received !== $expectedTotal || $expectedTotal < 1) {
            $this->throwLogged('upload.encrypt.incomplete', 'chunk_upload.incomplete', $jobCtx);
        }
        if ($expectedTotal > $maxUploadBytes) {
            $this->throwLogged('upload.encrypt.too_large', 'chunk_upload.too_large', $jobCtx);
        }

        $resolved = $this->resolveDisplayAndFolder($ownerUserId, $session);
        $replaceId = (int) ($resolved['replace_shared_file_id'] ?? 0);
        $replacedBytes = 0;
        if ($replaceId > 0) {
            $existing = $this->entityManager->find(SharedFile::class, $replaceId);
            if ($existing instanceof SharedFile && $existing->getOwnerUserId() === $ownerUserId) {
                $replacedBytes = $existing->getByteSize();
            } else {
                $replaceId = 0;
            }
        }
        $quotaBytes = max(0, $expectedTotal - $replacedBytes);

        try {
            if ($quotaBytes > 0) {
                $this->userStorageQuotaService->assertOwnerCanStoreBytes($ownerUserId, $quotaBytes);
            }
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === UserStorageQuotaService::EXCEPTION_QUOTA_EXCEEDED) {
                $this->throwLogged('upload.encrypt.quota', 'chunk_upload.quota_exceeded', $jobCtx, $e);
            }
            $this->uploadDiagnosticLogger->fail('upload.encrypt.quota', $jobCtx, $e);
            throw $e;
        }

        try {
            // Plaintext .part already occupies disk; only need room for the cipher output.
            $this->serverDiskSpaceService->assertFreeBytesForRemainingCipher($expectedTotal);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === ServerDiskSpaceService::EXCEPTION_DISK_FULL) {
                $this->throwLogged('upload.encrypt.disk', 'chunk_upload.disk_full', $jobCtx, $e);
            }
            $this->uploadDiagnosticLogger->fail('upload.encrypt.disk', $jobCtx, $e);
            throw $e;
        }

        $partPath = $this->chunkedUploadService->resolvePartPath($ownerUserId, $uploadId);
        if (!is_readable($partPath)) {
            $this->throwLogged('upload.encrypt.part', 'chunk_upload.part_missing', $jobCtx + ['path' => $partPath]);
        }

        $relativeDir = \sprintf('var/shared/%d', $ownerUserId);
        $absoluteDir = $this->projectDir.'/'.$relativeDir;
        $this->ensureWritableDirectory($absoluteDir);
        $this->ensureWritableDirectory($this->jobsBaseDir($ownerUserId));

        $taskId = bin2hex(random_bytes(16));
        $storageName = bin2hex(random_bytes(16)).'.dat';
        $cipherPath = $absoluteDir.'/'.$storageName;

        $meta = [
            'task_id' => $taskId,
            'type' => self::TYPE_FILE_ENCRYPT,
            'status' => self::STATUS_RUNNING,
            'owner_user_id' => $ownerUserId,
            'upload_id' => $uploadId,
            'label' => $resolved['display_name'],
            'folder_id' => $resolved['folder_id'],
            'part_path' => $partPath,
            'cipher_path' => $cipherPath,
            'plain_total' => $expectedTotal,
            'plain_done' => 0,
            'encrypt_state' => null,
            'shared_file_id' => null,
            'replace_shared_file_id' => $replaceId > 0 ? $replaceId : null,
            'error_key' => null,
            'modal_key' => 'files_upload',
            'notified' => false,
            'created_at' => time(),
            'updated_at' => time(),
            'finished_at' => null,
        ];
        if (\is_string($sessionBatchId) && preg_match('/^[a-f0-9]{32}$/', $sessionBatchId)) {
            $this->uploadBatchService?->assertEncryptAllowed($ownerUserId, $sessionBatchId);
            $meta['batch_id'] = $sessionBatchId;
        }
        $this->saveMeta($ownerUserId, $taskId, $meta);

        $this->uploadDiagnosticLogger->info('upload.encrypt.created', [
            'owner_user_id' => $ownerUserId,
            'upload_id' => $uploadId,
            'task_id' => $taskId,
            'plain_total' => $expectedTotal,
            'path' => $cipherPath,
            'part_path' => $partPath,
        ]);

        return $this->toPublicArray($meta);
    }

    /**
     * @brief Advance encryption for one tick budget.
     * @param int $ownerUserId Owner id.
     * @param string $taskId Task id.
     * @return array<string, mixed>
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function tick(int $ownerUserId, string $taskId): array
    {
        $this->purgeExpiredForOwner($ownerUserId, $taskId);
        $meta = $this->loadMeta($ownerUserId, $taskId);
        if ($meta === null) {
            $this->throwLogged('upload.encrypt.not_found', 'upload_encrypt.not_found', [
                'owner_user_id' => $ownerUserId,
                'task_id' => $taskId,
                'path' => $this->metaPath($ownerUserId, $taskId),
            ]);
        }
        if (($meta['status'] ?? '') !== self::STATUS_RUNNING) {
            return $this->toPublicArray($meta);
        }
        if ($this->isCancelRequested($ownerUserId, $taskId)) {
            return $this->cancel($ownerUserId, $taskId);
        }

        $plainTotal = (int) ($meta['plain_total'] ?? 0);
        try {
            $this->serverDiskSpaceService->assertFreeBytesForRemainingCipher(
                max(0, $plainTotal - (int) ($meta['plain_done'] ?? 0))
            );
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === ServerDiskSpaceService::EXCEPTION_DISK_FULL) {
                return $this->fail($ownerUserId, $meta, 'files.flash.disk_full', $e);
            }
            $this->uploadDiagnosticLogger->fail('upload.encrypt.disk', [
                'owner_user_id' => $ownerUserId,
                'task_id' => $taskId,
            ], $e);
            throw $e;
        }

        $state = isset($meta['encrypt_state']) && \is_array($meta['encrypt_state']) ? $meta['encrypt_state'] : null;
        $cipherPath = (string) ($meta['cipher_path'] ?? '');
        $partPath = (string) ($meta['part_path'] ?? '');

        try {
            $tick = $this->fileEncryptionService->encryptPlainFileToV2StorageTick(
                $partPath,
                $cipherPath,
                $state,
                self::TICK_PLAIN_BUDGET,
                function () use ($ownerUserId, $taskId): bool {
                    return $this->isCancelRequested($ownerUserId, $taskId);
                },
            );
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'file.encryption.cancelled') {
                return $this->cancel($ownerUserId, $taskId);
            }
            if (RuntimePermissionFailure::matches($e)) {
                return $this->fail($ownerUserId, $meta, RuntimePermissionFailure::FLASH_KEY, $e);
            }

            return $this->fail($ownerUserId, $meta, 'files.flash.storage_failed', $e);
        }

        $meta['encrypt_state'] = $tick['state'];
        $meta['plain_done'] = (int) $tick['state']['plain_done'];
        $meta['updated_at'] = time();

        if (!$tick['complete']) {
            $this->saveMeta($ownerUserId, $taskId, $meta);

            return $this->toPublicArray($meta);
        }

        /** @var array{plain_total: int, content_crc32: int, content_sha256: string} $fingerprints */
        $fingerprints = $tick['fingerprints'];
        $dbContext = [
            'owner_user_id' => $ownerUserId,
            'task_id' => $taskId,
            'phase' => 'encrypt_finalize',
        ];

        try {
            return $this->databaseConnectionGuardian->withRetry(function () use (
                $ownerUserId,
                $taskId,
                $meta,
                $fingerprints,
                $cipherPath,
            ): array {
                $folderId = (int) ($meta['folder_id'] ?? 0);
                $folder = $folderId > 0
                    ? $this->folderTreeService->resolveCurrentFolder($ownerUserId, $folderId)
                    : null;

                $replaceId = (int) ($meta['replace_shared_file_id'] ?? 0);
                $replacedBytes = 0;
                if ($replaceId > 0) {
                    $replaced = $this->entityManager->find(SharedFile::class, $replaceId);
                    if ($replaced instanceof SharedFile && $replaced->getOwnerUserId() === $ownerUserId) {
                        $replacedBytes = $replaced->getByteSize();
                    }
                }
                $additionalBytes = max(0, (int) $fingerprints['plain_total'] - $replacedBytes);
                try {
                    if ($additionalBytes > 0) {
                        $this->userStorageQuotaService->assertOwnerCanStoreBytes($ownerUserId, $additionalBytes);
                    }
                } catch (\RuntimeException $e) {
                    $this->cleanupCipherArtifacts($cipherPath);
                    if ($e->getMessage() === UserStorageQuotaService::EXCEPTION_QUOTA_EXCEEDED) {
                        return $this->fail($ownerUserId, $meta, 'files.flash.quota_exceeded', $e);
                    }
                    $this->uploadDiagnosticLogger->fail('upload.encrypt.quota', [
                        'owner_user_id' => $ownerUserId,
                        'task_id' => $taskId,
                    ], $e);
                    throw $e;
                }

                $sharedFile = $this->placeEncryptedSharedFile(
                    $ownerUserId,
                    $meta,
                    $cipherPath,
                    $fingerprints,
                    $folder instanceof Folder ? $folder : null,
                );

                $this->discardPlain($ownerUserId, $meta);

                $meta['status'] = self::STATUS_DONE;
                $meta['plain_done'] = (int) $fingerprints['plain_total'];
                $meta['shared_file_id'] = $sharedFile->getId();
                $meta['finished_at'] = time();
                $meta['updated_at'] = time();
                $this->saveMeta($ownerUserId, $taskId, $meta);
                @unlink($this->cancelPath($ownerUserId, $taskId));

                $this->uploadDiagnosticLogger->info('upload.encrypt.done', [
                    'owner_user_id' => $ownerUserId,
                    'task_id' => $taskId,
                    'upload_id' => (string) ($meta['upload_id'] ?? ''),
                    'plain_total' => (int) $fingerprints['plain_total'],
                    'shared_file_id' => $sharedFile->getId(),
                    'path' => $cipherPath,
                ]);

                return $this->toPublicArray($meta);
            }, $dbContext);
        } catch (\RuntimeException $e) {
            // Keep job running so the client can retry the final tick after a dead MySQL socket.
            if ($e->getMessage() === DatabaseConnectionGuardian::EXCEPTION) {
                $this->uploadDiagnosticLogger->fail('upload.encrypt.db_lost', $dbContext, $e);
                throw $e;
            }
            throw $e;
        }
    }

    /**
     * @brief Cancel an encrypt job only while it is running. A failed retry plaintext is left in place.
     * @param int $ownerUserId Owner id.
     * @param string $taskId Task id.
     * @return array<string, mixed>|null Public task, or null when the id is unknown.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function cancelIfRunning(int $ownerUserId, string $taskId): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $taskId)) {
            return null;
        }
        $meta = $this->loadMeta($ownerUserId, $taskId);
        if ($meta === null) {
            return null;
        }
        if ((string) ($meta['status'] ?? '') !== self::STATUS_RUNNING) {
            return $this->toPublicArray($meta);
        }

        return $this->cancel($ownerUserId, $taskId);
    }

    /**
     * @brief Cancel every running encrypt job linked to one batch. Failed jobs are not opened.
     * @param int $ownerUserId Owner id.
     * @param string $batchId Batch id (32 hex).
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function cancelRunningForBatch(int $ownerUserId, string $batchId): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $batchId)) {
            return;
        }
        foreach ($this->listForOwner($ownerUserId) as $task) {
            $payload = \is_array($task['payload'] ?? null) ? $task['payload'] : [];
            if ((string) ($payload['batchId'] ?? '') !== $batchId) {
                continue;
            }
            if ((string) ($task['status'] ?? '') !== self::STATUS_RUNNING) {
                continue;
            }
            $this->cancelIfRunning($ownerUserId, (string) ($task['taskId'] ?? ''));
        }
    }

    /**
     * @brief Request cancel and perform cleanup if running.
     * @param int $ownerUserId Owner id.
     * @param string $taskId Task id.
     * @return array<string, mixed>
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function cancel(int $ownerUserId, string $taskId): array
    {
        $meta = $this->loadMeta($ownerUserId, $taskId);
        if ($meta === null) {
            $this->throwLogged('upload.encrypt.not_found', 'upload_encrypt.not_found', [
                'owner_user_id' => $ownerUserId,
                'task_id' => $taskId,
                'path' => $this->metaPath($ownerUserId, $taskId),
            ]);
        }
        if (\in_array(($meta['status'] ?? ''), [self::STATUS_DONE, self::STATUS_CANCELLED], true)) {
            return $this->toPublicArray($meta);
        }

        $cancelPath = $this->cancelPath($ownerUserId, $taskId);
        if (@file_put_contents($cancelPath, '1') === false) {
            $this->throwLogged('upload.encrypt.cancel_flag', RuntimePermissionFailure::EXCEPTION, [
                'owner_user_id' => $ownerUserId,
                'task_id' => $taskId,
                'path' => $cancelPath,
            ]);
        }
        $this->cleanupCipherArtifacts((string) ($meta['cipher_path'] ?? ''));
        $this->discardPlain($ownerUserId, $meta);

        $meta['status'] = self::STATUS_CANCELLED;
        $meta['finished_at'] = time();
        $meta['updated_at'] = time();
        $this->saveMeta($ownerUserId, $taskId, $meta);
        @unlink($cancelPath);

        $this->uploadDiagnosticLogger->info('upload.encrypt.cancelled', [
            'owner_user_id' => $ownerUserId,
            'task_id' => $taskId,
            'upload_id' => (string) ($meta['upload_id'] ?? ''),
            'path' => (string) ($meta['cipher_path'] ?? ''),
        ]);

        return $this->toPublicArray($meta);
    }

    /**
     * @brief List tasks for the owner (running + recent terminal).
     * @param int $ownerUserId Owner id.
     * @return list<array<string, mixed>>
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function listForOwner(int $ownerUserId): array
    {
        $this->purgeExpiredForOwner($ownerUserId);
        $dir = $this->jobsBaseDir($ownerUserId);
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        $files = glob($dir.'/*'.self::META_SUFFIX) ?: [];
        foreach ($files as $file) {
            $raw = @file_get_contents($file);
            if (!is_string($raw)) {
                continue;
            }
            try {
                /** @var array<string, mixed> $meta */
                $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }
            $out[] = $this->toPublicArray($meta);
        }
        usort($out, static fn (array $a, array $b): int => ((int) ($b['updatedAt'] ?? 0)) <=> ((int) ($a['updatedAt'] ?? 0)));

        return $out;
    }

    /**
     * @brief Cancel running encrypt jobs and delete every non-done meta for the owner.
     * @param int $ownerUserId Owner id.
     * @return array{cancelled: int, removed: int}
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function purgeNonDoneForOwner(int $ownerUserId): array
    {
        $this->purgeExpiredForOwner($ownerUserId);
        $dir = $this->jobsBaseDir($ownerUserId);
        $cancelled = 0;
        $removed = 0;
        if (!is_dir($dir)) {
            return ['cancelled' => 0, 'removed' => 0];
        }
        foreach (glob($dir.'/*'.self::META_SUFFIX) ?: [] as $metaFile) {
            $raw = @file_get_contents($metaFile);
            if (!is_string($raw)) {
                continue;
            }
            try {
                /** @var array<string, mixed> $meta */
                $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                @unlink($metaFile);
                ++$removed;
                continue;
            }
            $status = (string) ($meta['status'] ?? '');
            if ($status === self::STATUS_DONE) {
                continue;
            }
            $taskId = (string) ($meta['task_id'] ?? '');
            if ($status === self::STATUS_RUNNING && $taskId !== '') {
                try {
                    $this->cancel($ownerUserId, $taskId);
                    ++$cancelled;
                } catch (\Throwable) {
                    $this->cleanupCipherArtifacts((string) ($meta['cipher_path'] ?? ''));
                    $this->discardPlain($ownerUserId, $meta);
                    ++$cancelled;
                }
            } elseif ($status === self::STATUS_FAILED || $status === self::STATUS_CANCELLED) {
                $this->cleanupCipherArtifacts((string) ($meta['cipher_path'] ?? ''));
                $this->discardPlain($ownerUserId, $meta);
            }
            @unlink($metaFile);
            if ($taskId !== '') {
                @unlink($this->cancelPath($ownerUserId, $taskId));
            }
            ++$removed;
        }

        return ['cancelled' => $cancelled, 'removed' => $removed];
    }

    /**
     * @brief Remove terminal encrypt job rows from the operations center (done/failed/cancelled metadata only).
     * @param int $ownerUserId Owner id.
     * @return int Number of meta files removed.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function purgeTerminalListableForOwner(int $ownerUserId): int
    {
        $dir = $this->jobsBaseDir($ownerUserId);
        if (!is_dir($dir)) {
            return 0;
        }
        $removed = 0;
        foreach (glob($dir.'/*'.self::META_SUFFIX) ?: [] as $metaFile) {
            $raw = @file_get_contents($metaFile);
            if (!is_string($raw)) {
                continue;
            }
            try {
                /** @var array<string, mixed> $meta */
                $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                if (@unlink($metaFile)) {
                    ++$removed;
                }
                continue;
            }
            $status = (string) ($meta['status'] ?? '');
            if (!\in_array($status, [self::STATUS_DONE, self::STATUS_FAILED, self::STATUS_CANCELLED], true)) {
                continue;
            }
            $taskId = (string) ($meta['task_id'] ?? '');
            if (@unlink($metaFile)) {
                ++$removed;
            }
            if ($taskId !== '') {
                @unlink($this->cancelPath($ownerUserId, $taskId));
            }
        }

        return $removed;
    }

    /**
     * @brief Mark terminal tasks as notified (toast consumed).
     * @param int $ownerUserId Owner id.
     * @param list<string> $taskIds Task ids.
     * @return void
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function acknowledge(int $ownerUserId, array $taskIds): void
    {
        foreach ($taskIds as $taskId) {
            $taskId = trim((string) $taskId);
            if ($taskId === '' || !preg_match('/^[a-f0-9]{32}$/', $taskId)) {
                continue;
            }
            $meta = $this->loadMeta($ownerUserId, $taskId);
            if ($meta === null) {
                continue;
            }
            if (!\in_array(($meta['status'] ?? ''), [self::STATUS_DONE, self::STATUS_FAILED, self::STATUS_CANCELLED], true)) {
                continue;
            }
            $meta['notified'] = true;
            $meta['updated_at'] = time();
            $this->saveMeta($ownerUserId, $taskId, $meta);
        }
    }

    /**
     * @brief Load one task as public array.
     * @param int $ownerUserId Owner id.
     * @param string $taskId Task id.
     * @return array<string, mixed>
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function getPublic(int $ownerUserId, string $taskId): array
    {
        $meta = $this->loadMeta($ownerUserId, $taskId);
        if ($meta === null) {
            throw new \RuntimeException('upload_encrypt.not_found');
        }

        return $this->toPublicArray($meta);
    }

    /**
     * @brief Restart a failed encrypt job from the retained plaintext.
     * @param int $ownerUserId Owner id.
     * @param string $taskId Task id.
     * @return array<string, mixed> Public task payload (running).
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function retry(int $ownerUserId, string $taskId): array
    {
        $this->purgeExpiredForOwner($ownerUserId, $taskId);
        $meta = $this->loadMeta($ownerUserId, $taskId);
        if ($meta === null) {
            $this->throwLogged('upload.encrypt.retry.not_found', 'upload_encrypt.not_found', [
                'owner_user_id' => $ownerUserId,
                'task_id' => $taskId,
            ]);
        }
        $status = (string) ($meta['status'] ?? '');
        if ($status === self::STATUS_RUNNING) {
            return $this->toPublicArray($meta);
        }
        if ($status !== self::STATUS_FAILED) {
            $this->throwLogged('upload.encrypt.retry.status', 'upload_encrypt.retry_unavailable', [
                'owner_user_id' => $ownerUserId,
                'task_id' => $taskId,
                'status' => $status,
            ]);
        }

        $retainUntil = (int) ($meta['retain_until'] ?? 0);
        $partPath = (string) ($meta['part_path'] ?? '');
        if ($retainUntil > 0 && time() > $retainUntil) {
            $this->cleanupCipherArtifacts((string) ($meta['cipher_path'] ?? ''));
            $this->discardPlain($ownerUserId, $meta);
            @unlink($this->metaPath($ownerUserId, $taskId));
            @unlink($this->cancelPath($ownerUserId, $taskId));
            $this->throwLogged('upload.encrypt.retry.expired', 'upload_encrypt.retry_expired', [
                'owner_user_id' => $ownerUserId,
                'task_id' => $taskId,
                'retain_until' => $retainUntil,
            ]);
        }
        if ($partPath === '' || !is_readable($partPath) || $retainUntil <= 0) {
            $this->throwLogged('upload.encrypt.retry.plain', 'upload_encrypt.retry_unavailable', [
                'owner_user_id' => $ownerUserId,
                'task_id' => $taskId,
                'part_path' => $partPath,
                'retain_until' => $retainUntil,
            ]);
        }

        $plainTotal = (int) ($meta['plain_total'] ?? 0);
        try {
            $this->serverDiskSpaceService->assertFreeBytesForRemainingCipher($plainTotal);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === ServerDiskSpaceService::EXCEPTION_DISK_FULL) {
                $this->throwLogged('upload.encrypt.retry.disk', 'chunk_upload.disk_full', [
                    'owner_user_id' => $ownerUserId,
                    'task_id' => $taskId,
                ], $e);
            }
            throw $e;
        }

        $cipherPath = (string) ($meta['cipher_path'] ?? '');
        $this->cleanupCipherArtifacts($cipherPath);
        if ($cipherPath === '') {
            $relativeDir = \sprintf('var/shared/%d', $ownerUserId);
            $absoluteDir = $this->projectDir.'/'.$relativeDir;
            $this->ensureWritableDirectory($absoluteDir);
            $cipherPath = $absoluteDir.'/'.bin2hex(random_bytes(16)).'.dat';
            $meta['cipher_path'] = $cipherPath;
        }

        $meta['status'] = self::STATUS_RUNNING;
        $meta['plain_done'] = 0;
        $meta['encrypt_state'] = null;
        $meta['error_key'] = null;
        $meta['finished_at'] = null;
        $meta['notified'] = false;
        $meta['shared_file_id'] = null;
        $meta['updated_at'] = time();
        $this->saveMeta($ownerUserId, $taskId, $meta);
        @unlink($this->cancelPath($ownerUserId, $taskId));

        $this->uploadDiagnosticLogger->info('upload.encrypt.retry', [
            'owner_user_id' => $ownerUserId,
            'task_id' => $taskId,
            'upload_id' => (string) ($meta['upload_id'] ?? ''),
            'retain_until' => $retainUntil,
            'part_path' => $partPath,
            'path' => $cipherPath,
        ]);

        return $this->toPublicArray($meta);
    }

    /**
     * @brief Map on-disk encrypt meta type to the homogenous public OPS type (E5.5.2).
     * @param string|null $diskType Value from meta type field (null when absent).
     * @return string Public type string.
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function resolvePublicEncryptType(?string $diskType): string
    {
        $raw = $diskType ?? self::TYPE;
        if ($raw === self::TYPE || $raw === self::TYPE_FILE_ENCRYPT) {
            return self::TYPE_FILE_ENCRYPT;
        }

        return $raw;
    }

    /**
     * @param array<string, mixed> $meta Job meta.
     * @return array<string, mixed>
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function toPublicArray(array $meta): array
    {
        $total = (int) ($meta['plain_total'] ?? 0);
        $done = (int) ($meta['plain_done'] ?? 0);
        $percent = $total > 0 ? (int) min(100, floor(($done / $total) * 100)) : 0;

        $uploadId = $meta['upload_id'] ?? null;
        $correlationUploadId = \is_string($uploadId) && preg_match('/^[a-f0-9]{32}$/', $uploadId)
            ? $uploadId
            : null;

        $diskType = isset($meta['type']) ? (string) $meta['type'] : null;
        $batchRaw = $meta['batch_id'] ?? null;
        $batchId = \is_string($batchRaw) && preg_match('/^[a-f0-9]{32}$/', $batchRaw) ? $batchRaw : null;

        return [
            'taskId' => (string) ($meta['task_id'] ?? ''),
            'type' => $this->resolvePublicEncryptType($diskType),
            'uploadId' => $correlationUploadId,
            'status' => (string) ($meta['status'] ?? ''),
            'label' => (string) ($meta['label'] ?? ''),
            'doneBytes' => $done,
            'totalBytes' => $total,
            'percent' => $percent,
            'errorKey' => $meta['error_key'] ?? null,
            'modalKey' => (string) ($meta['modal_key'] ?? 'files_upload'),
            'sharedFileId' => $meta['shared_file_id'] ?? null,
            'notified' => (bool) ($meta['notified'] ?? false),
            'createdAt' => (int) ($meta['created_at'] ?? 0),
            'updatedAt' => (int) ($meta['updated_at'] ?? 0),
            'finishedAt' => $meta['finished_at'] ?? null,
            'retrySupported' => $this->isRetrySupported($meta),
            'retainUntil' => (int) ($meta['retain_until'] ?? 0) > 0 ? (int) $meta['retain_until'] : null,
            'batchId' => $batchId,
        ];
    }

    /**
     * @param int $ownerUserId Owner.
     * @param array<string, mixed> $session Chunk session meta.
     * @return array{display_name: string, folder_id: int, replace_shared_file_id: int}
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function resolveDisplayAndFolder(int $ownerUserId, array $session): array
    {
        $displayName = trim((string) ($session['display_name'] ?? ''));
        if ($displayName === '') {
            $displayName = 'file';
        }
        $targetFolderId = (int) ($session['folder_retain_id'] ?? 0);
        $targetFolder = $this->folderTreeService->resolveCurrentFolder($ownerUserId, $targetFolderId > 0 ? $targetFolderId : null);
        if ($targetFolderId > 0 && !$targetFolder instanceof Folder) {
            throw new \RuntimeException('chunk_upload.folder_invalid');
        }

        $relativePath = trim((string) ($session['relative_path'] ?? ''));
        if ($relativePath !== '') {
            $split = $this->folderPathMaterializerService->splitRelativeFilePath($relativePath);
            $displayName = $split['file_name'];
            $folderResult = $this->folderPathMaterializerService->ensureFolderPathFromRelative(
                $ownerUserId,
                $targetFolder,
                $split['folder_path'],
                FolderPathMaterializerService::CONFLICT_ABORT
            );
            if ($folderResult === FolderPathMaterializerService::CONFLICT_ABORT) {
                throw new \RuntimeException('chunk_upload.path_invalid');
            }
            /** @var Folder|null $targetFolder */
            $targetFolder = $folderResult;
        }

        if ($this->folderPathMaterializerService->hasFolderNameConflict($ownerUserId, $targetFolder, $displayName)) {
            throw new \RuntimeException('chunk_upload.name_conflict');
        }
        $existing = $this->folderPathMaterializerService->findConflictingOwnedFile($ownerUserId, $targetFolder, $displayName);

        return [
            'display_name' => $displayName,
            'folder_id' => $targetFolder instanceof Folder ? (int) $targetFolder->getId() : 0,
            'replace_shared_file_id' => $existing instanceof SharedFile ? (int) $existing->getId() : 0,
        ];
    }

    /**
     * @brief Store the new cipher. An existing file of the same name is replaced in place; its previous cipher is removed only after the row points at the new one.
     * @param int $ownerUserId Storage owner.
     * @param array<string, mixed> $meta Encrypt job meta.
     * @param string $cipherPath Absolute path of the new cipher.
     * @param array{plain_total: int, content_crc32: int, content_sha256: string} $fingerprints Content fingerprints.
     * @param Folder|null $folder Target folder.
     * @return SharedFile
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function placeEncryptedSharedFile(int $ownerUserId, array $meta, string $cipherPath, array $fingerprints, ?Folder $folder): SharedFile
    {
        $replaceId = (int) ($meta['replace_shared_file_id'] ?? 0);
        $existing = $replaceId > 0 ? $this->entityManager->find(SharedFile::class, $replaceId) : null;
        $label = (string) ($meta['label'] ?? 'file');
        if ($existing instanceof SharedFile && $existing->getOwnerUserId() === $ownerUserId) {
            $previousCipher = $existing->getStoragePath();
            $existing->setOriginalFileName($label);
            $existing->setStoragePath($cipherPath);
            $existing->setByteSize((int) $fingerprints['plain_total']);
            $existing->applyContentFingerprints($fingerprints);
            $existing->setFolder($folder);
            $existing->touchUpdatedAt();
            $this->entityManager->flush();
            if ($previousCipher !== '' && $previousCipher !== $cipherPath && is_file($previousCipher)) {
                @unlink($previousCipher);
            }

            return $existing;
        }

        $sharedFile = new SharedFile(
            $ownerUserId,
            $cipherPath,
            'private',
            bin2hex(random_bytes(16)),
            $label,
            (int) $fingerprints['plain_total'],
            null,
            null
        );
        $sharedFile->applyContentFingerprints($fingerprints);
        if ($folder instanceof Folder) {
            $sharedFile->setFolder($folder);
        }
        $this->entityManager->persist($sharedFile);
        $this->entityManager->flush();

        return $sharedFile;
    }

    /**
     * @param int $ownerUserId Owner.
     * @param array<string, mixed> $meta Meta.
     * @param string $errorKey Flash/i18n key.
     * @param \Throwable|null $cause Optional root cause.
     * @return array<string, mixed>
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function fail(int $ownerUserId, array $meta, string $errorKey, ?\Throwable $cause = null): array
    {
        $taskId = (string) ($meta['task_id'] ?? '');
        $cipherPath = (string) ($meta['cipher_path'] ?? '');
        $uploadId = (string) ($meta['upload_id'] ?? '');
        $this->uploadDiagnosticLogger->fail('upload.encrypt.failed', [
            'owner_user_id' => $ownerUserId,
            'task_id' => $taskId,
            'upload_id' => $uploadId,
            'error_key' => $errorKey,
            'plain_done' => (int) ($meta['plain_done'] ?? 0),
            'plain_total' => (int) ($meta['plain_total'] ?? 0),
            'path' => $cipherPath,
            'part_path' => (string) ($meta['part_path'] ?? ''),
        ], $cause);
        $this->cleanupCipherArtifacts($cipherPath);
        $placement = $this->retainPlainAfterFailure($ownerUserId, $meta);
        if ($placement !== 'inplace' && $uploadId !== '') {
            $this->chunkedUploadService->abortSession($ownerUserId, $uploadId);
        }
        $now = time();
        $meta['status'] = self::STATUS_FAILED;
        $meta['error_key'] = $errorKey;
        $meta['encrypt_state'] = null;
        $meta['finished_at'] = $now;
        $meta['updated_at'] = $now;
        $this->saveMeta($ownerUserId, $taskId, $meta);
        @unlink($this->cancelPath($ownerUserId, $taskId));

        return $this->toPublicArray($meta);
    }

    /**
     * @brief Whether a failed job can be retried from its retained plaintext.
     * @param array<string, mixed> $meta Job meta.
     * @param int|null $now Reference timestamp.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function isRetrySupported(array $meta, ?int $now = null): bool
    {
        if ((string) ($meta['status'] ?? '') !== self::STATUS_FAILED) {
            return false;
        }
        $partPath = (string) ($meta['part_path'] ?? '');
        if ($partPath === '' || !is_file($partPath)) {
            return false;
        }
        $retainUntil = (int) ($meta['retain_until'] ?? 0);
        if ($retainUntil <= 0) {
            return false;
        }
        $now = $now ?? time();

        return $now <= $retainUntil;
    }

    /**
     * @brief Move the assembled plaintext next to the encrypt job so chunk purge cannot delete it.
     * @param int $ownerUserId Owner id.
     * @param array<string, mixed> $meta Job meta, updated with part_path and retain_until.
     * @return string moved when the chunk session may be closed, inplace when the plain stays in the chunk dir, missing when no plain remains.
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function retainPlainAfterFailure(int $ownerUserId, array &$meta): string
    {
        $taskId = (string) ($meta['task_id'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $taskId)) {
            return 'missing';
        }
        $source = (string) ($meta['part_path'] ?? '');
        $target = $this->retainedPlainPath($ownerUserId, $taskId);
        if ($source !== '' && $source !== $target && is_file($source)) {
            $this->ensureWritableDirectory($this->jobsBaseDir($ownerUserId));
            $moved = @rename($source, $target);
            if (!$moved) {
                $moved = @copy($source, $target);
                if ($moved) {
                    @unlink($source);
                }
            }
            if (!$moved) {
                $this->markPlainRetained($meta);

                return 'inplace';
            }
            $meta['part_path'] = $target;
        }
        if (!is_file((string) ($meta['part_path'] ?? ''))) {
            return 'missing';
        }
        $this->markPlainRetained($meta);

        return 'moved';
    }

    /**
     * @brief Set the fixed 24h retry clock the first time a plaintext is kept.
     * @param array<string, mixed> $meta Job meta.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function markPlainRetained(array &$meta): void
    {
        $meta['plain_retained'] = true;
        if ((int) ($meta['retain_until'] ?? 0) <= 0) {
            $meta['retain_until'] = time() + self::TERMINAL_RETENTION_SECONDS;
        }
    }

    /**
     * @brief Delete a retained or chunk plaintext and close the chunk session.
     * @param int $ownerUserId Owner id.
     * @param array<string, mixed> $meta Job meta.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function discardPlain(int $ownerUserId, array $meta): void
    {
        $partPath = (string) ($meta['part_path'] ?? '');
        if ($partPath !== '') {
            @unlink($partPath);
        }
        $taskId = (string) ($meta['task_id'] ?? '');
        if (preg_match('/^[a-f0-9]{32}$/', $taskId)) {
            @unlink($this->retainedPlainPath($ownerUserId, $taskId));
        }
        $uploadId = (string) ($meta['upload_id'] ?? '');
        if ($uploadId !== '') {
            $this->chunkedUploadService->abortSession($ownerUserId, $uploadId);
        }
    }

    /**
     * @brief Absolute path of a plaintext kept for encrypt retry.
     * @param int $ownerUserId Owner id.
     * @param string $taskId Task id.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function retainedPlainPath(int $ownerUserId, string $taskId): string
    {
        return $this->jobsBaseDir($ownerUserId).'/'.$taskId.'.plain';
    }

    /**
     * @param string $cipherPath Cipher path.
     * @return void
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function cleanupCipherArtifacts(string $cipherPath): void
    {
        if ($cipherPath === '') {
            return;
        }
        @unlink($cipherPath);
        @unlink($cipherPath.V2SegmentIndexService::INDEX_EXTENSION);
        @unlink($cipherPath.V2SegmentIndexService::INDEX_EXTENSION.'.tmp');
    }

    /**
     * @param int $ownerUserId Owner.
     * @param string $taskId Task.
     * @return bool
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function isCancelRequested(int $ownerUserId, string $taskId): bool
    {
        return is_file($this->cancelPath($ownerUserId, $taskId));
    }

    /**
     * @brief Purge expired encrypt job metadata for one owner. Done jobs drop meta only; the live SharedFile cipher is never unlinked.
     * @param int $ownerUserId Owner id.
     * @param string|null $exceptTaskId Optional task id left untouched (active tick).
     * @return array{removed: int, errors: int}
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function purgeExpiredForOwner(int $ownerUserId, ?string $exceptTaskId = null): array
    {
        $dir = $this->jobsBaseDir($ownerUserId);
        if (!is_dir($dir)) {
            return ['removed' => 0, 'errors' => 0];
        }
        $removed = 0;
        $errors = 0;
        $now = time();
        foreach (glob($dir.'/*'.self::META_SUFFIX) ?: [] as $metaFile) {
            $raw = @file_get_contents($metaFile);
            if (!is_string($raw)) {
                continue;
            }
            try {
                /** @var array<string, mixed> $m */
                $m = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }
            $created = (int) ($m['created_at'] ?? 0);
            $finished = (int) ($m['finished_at'] ?? 0);
            $status = (string) ($m['status'] ?? '');
            $taskId = (string) ($m['task_id'] ?? '');
            if ($exceptTaskId !== null && $exceptTaskId !== '' && $taskId === $exceptTaskId) {
                continue;
            }
            $retainUntil = (int) ($m['retain_until'] ?? 0);
            if ($status === self::STATUS_FAILED && $retainUntil > $now) {
                continue;
            }
            $expiredRunning = $created > 0 && ($now - $created) > self::SESSION_TTL_SECONDS && $status === self::STATUS_RUNNING;
            $expiredRetain = $status === self::STATUS_FAILED && $retainUntil > 0 && $now > $retainUntil;
            $expiredTerminal = $finished > 0 && ($now - $finished) > self::TERMINAL_RETENTION_SECONDS && $status !== self::STATUS_RUNNING;
            if (!$expiredRunning && !$expiredTerminal && !$expiredRetain) {
                continue;
            }
            $cipherPath = (string) ($m['cipher_path'] ?? '');
            $keepLiveCipher = $status === self::STATUS_DONE;
            // #region agent log
            @file_put_contents('/var/www/StuWebStorage/.cursor/debug-0d4a6f.log', json_encode([
                'sessionId' => '0d4a6f',
                'runId' => 'post-fix',
                'hypothesisId' => 'PURGE',
                'location' => 'UploadEncryptJobService.php:purgeExpiredForOwner',
                'message' => 'expired encrypt meta purge',
                'data' => [
                    'ownerUserId' => $ownerUserId,
                    'status' => $status,
                    'keepLiveCipher' => $keepLiveCipher,
                    'cipherExistsBefore' => $cipherPath !== '' && @is_file($cipherPath),
                    'pathTail' => $cipherPath !== '' ? substr($cipherPath, max(0, strlen($cipherPath) - 80)) : '',
                ],
                'timestamp' => (int) round(microtime(true) * 1000),
            ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
            @file_put_contents(dirname(__DIR__, 3).'/var/log/debug-0d4a6f.log', json_encode([
                'sessionId' => '0d4a6f',
                'runId' => 'post-fix',
                'hypothesisId' => 'PURGE',
                'location' => 'UploadEncryptJobService.php:purgeExpiredForOwner',
                'message' => 'expired encrypt meta purge',
                'data' => [
                    'ownerUserId' => $ownerUserId,
                    'status' => $status,
                    'keepLiveCipher' => $keepLiveCipher,
                ],
                'timestamp' => (int) round(microtime(true) * 1000),
            ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
            // #endregion
            if (!$keepLiveCipher) {
                $this->cleanupCipherArtifacts($cipherPath);
                $this->discardPlain($ownerUserId, $m);
            }
            if (@unlink($metaFile)) {
                ++$removed;
            } else {
                ++$errors;
            }
            if ($taskId !== '') {
                @unlink($this->cancelPath($ownerUserId, $taskId));
            }
        }

        return ['removed' => $removed, 'errors' => $errors];
    }

    /**
     * @brief Purge expired encrypt job metadata for every owner directory.
     * @return array{removed: int, errors: int, owners: int}
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function purgeExpiredGlobally(): array
    {
        $removed = 0;
        $errors = 0;
        $owners = 0;
        $root = $this->projectDir.'/var/tasks';
        if (!is_dir($root)) {
            return ['removed' => 0, 'errors' => 0, 'owners' => 0];
        }
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || !ctype_digit($entry)) {
                continue;
            }
            ++$owners;
            $chunk = $this->purgeExpiredForOwner((int) $entry);
            $removed += $chunk['removed'];
            $errors += $chunk['errors'];
        }

        return ['removed' => $removed, 'errors' => $errors, 'owners' => $owners];
    }

    /**
     * @param int $ownerUserId Owner.
     * @param string $taskId Task.
     * @return array<string, mixed>|null
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function loadMeta(int $ownerUserId, string $taskId): ?array
    {
        $path = $this->metaPath($ownerUserId, $taskId);
        if (!is_readable($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw)) {
            return null;
        }
        try {
            /** @var array<string, mixed> $meta */
            $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            return $meta;
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * @param int $ownerUserId Owner.
     * @param string $taskId Task.
     * @param array<string, mixed> $meta Meta.
     * @return void
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function saveMeta(int $ownerUserId, string $taskId, array $meta): void
    {
        $this->ensureWritableDirectory($this->jobsBaseDir($ownerUserId));
        $written = @file_put_contents(
            $this->metaPath($ownerUserId, $taskId),
            json_encode($meta, JSON_THROW_ON_ERROR),
        );
        if ($written === false) {
            $this->throwLogged('upload.encrypt.meta_write', RuntimePermissionFailure::EXCEPTION, [
                'owner_user_id' => $ownerUserId,
                'task_id' => $taskId,
                'path' => $this->metaPath($ownerUserId, $taskId),
            ]);
        }
        $this->uploadBatchService?->syncFromEncryptMeta($ownerUserId, $meta);
    }

    /**
     * @param int $ownerUserId Owner.
     * @return string
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function jobsBaseDir(int $ownerUserId): string
    {
        return $this->projectDir.'/var/tasks/'.$ownerUserId;
    }

    /**
     * @param int $ownerUserId Owner.
     * @param string $taskId Task.
     * @return string
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function metaPath(int $ownerUserId, string $taskId): string
    {
        return $this->jobsBaseDir($ownerUserId).'/'.$taskId.self::META_SUFFIX;
    }

    /**
     * @param int $ownerUserId Owner.
     * @param string $taskId Task.
     * @return string
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function cancelPath(int $ownerUserId, string $taskId): string
    {
        return $this->jobsBaseDir($ownerUserId).'/'.$taskId.self::CANCEL_SUFFIX;
    }

    /**
     * @param string $dir Directory.
     * @return void
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function ensureWritableDirectory(string $dir): void
    {
        try {
            RuntimePermissionFailure::ensureWritableDirectory($dir);
        } catch (\RuntimeException $e) {
            $this->uploadDiagnosticLogger->fail('upload.encrypt.mkdir', ['path' => $dir], $e);
            throw $e;
        }
    }

    /**
     * @brief Log then throw an encrypt-job failure with a stable error code.
     * @param string $event Diagnostic event name.
     * @param string $code Exception message / error code.
     * @param array<string, mixed> $ctx Scalar context.
     * @param \Throwable|null $previous Optional cause.
     * @return never
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function throwLogged(string $event, string $code, array $ctx, ?\Throwable $previous = null): never
    {
        $exception = new \RuntimeException($code, 0, $previous);
        $this->uploadDiagnosticLogger->fail($event, $ctx + ['error_code' => $code], $exception);
        throw $exception;
    }
}
