<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Service\Admin\ServerDiskSpaceService;
use App\Service\Infrastructure\RuntimePermissionFailure;

/**
 * @brief One user gesture (send or drop) stored as a single upload_batch operation.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadBatchService
{
    public const TYPE = 'upload_batch';

    public const STATUS_RUNNING = 'running';

    public const STATUS_CANCELLING = 'cancelling';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const MAX_ITEMS = 2000;

    public const EXCEPTION_DISK_WAIT = 'upload_batch.disk_wait';

    public const EXCEPTION_ENCRYPT_REFUSED = 'upload_batch.encrypt_refused';

    public const EXCEPTION_CONCURRENT_LIMIT = 'upload_batch.concurrent_limit';

    /** @brief Same reserve the single-file disk check keeps free. */
    private const PIPELINE_DISK_HEADROOM = 16777216;

    private const META_SUFFIX = '.json';

    public function __construct(
        private readonly string $projectDir,
        private readonly ?ServerDiskSpaceService $serverDiskSpaceService = null,
        private readonly ?UserStorageQuotaService $userStorageQuotaService = null,
    ) {
    }

    /**
     * @brief Create a batch from items that are already filtered and capped by the caller.
     * @param int $ownerUserId Storage owner.
     * @param list<array<string, mixed>> $rawItems Client item descriptors (clientKey, displayName, relativePath, expectedBytes).
     * @param string $label Human label stored on the snapshot (locale chosen by the HTTP layer).
     * @param int $maxBytesPerItem Per-file ceiling. Zero disables the ceiling.
     * @return array<string, mixed> Public OPS task. The batch id exists before any chunk session.
     * @throws \RuntimeException When the payload is empty, too large, or the snapshot cannot be written.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function create(int $ownerUserId, array $rawItems, string $label, int $maxBytesPerItem): array
    {
        $items = $this->normalizeItems($rawItems, $maxBytesPerItem);
        $batchId = bin2hex(random_bytes(16));
        $now = time();
        $totalBytes = 0;
        foreach ($items as $item) {
            $totalBytes += (int) $item['expectedBytes'];
        }
        $snapshot = [
            'batch_id' => $batchId,
            'owner_user_id' => $ownerUserId,
            'type' => self::TYPE,
            'status' => self::STATUS_RUNNING,
            'label' => $this->cleanLabel($label, \count($items)),
            'file_count' => \count($items),
            'total_bytes' => $totalBytes,
            'items' => $items,
            'created_at' => $now,
            'updated_at' => $now,
            'finished_at' => null,
            'notified' => false,
        ];
        $this->writeSnapshot($ownerUserId, $batchId, $snapshot);

        return $this->toOperationArray($snapshot);
    }

    /**
     * @brief Count upload_batch rows still consuming a concurrent slot for one owner.
     * @param int $ownerUserId Storage owner.
     * @return int
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function countActiveForOwner(int $ownerUserId): int
    {
        $active = 0;
        foreach ($this->listForOwner($ownerUserId) as $task) {
            $status = (string) ($task['status'] ?? '');
            if ($status === self::STATUS_RUNNING || $status === self::STATUS_CANCELLING) {
                ++$active;
            }
        }

        return $active;
    }

    /**
     * @brief Refuse a new batch when the owner already has the maximum active upload operations.
     * @param int $ownerUserId Storage owner.
     * @param int $maxConcurrent Positive ceiling; values below 1 disable the check.
     * @return void
     * @throws \RuntimeException When active count is at or above the ceiling.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function assertConcurrentSlotAvailable(int $ownerUserId, int $maxConcurrent): void
    {
        if ($maxConcurrent < 1) {
            return;
        }
        if ($this->countActiveForOwner($ownerUserId) >= $maxConcurrent) {
            throw new \RuntimeException(self::EXCEPTION_CONCURRENT_LIMIT);
        }
    }

    /**
     * @brief Remove every upload_batch snapshot so the operations center has no batch rows.
     * @param int $ownerUserId Storage owner.
     * @return int Number of snapshot files removed.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function purgeAllListableForOwner(int $ownerUserId): int
    {
        $dir = $this->baseDir($ownerUserId);
        if (!is_dir($dir)) {
            return 0;
        }
        $removed = 0;
        foreach (glob($dir.'/*'.self::META_SUFFIX) ?: [] as $metaFile) {
            if (@unlink($metaFile)) {
                ++$removed;
            }
        }

        return $removed;
    }

    /**
     * @brief Whether a new chunk session may attach to this batch.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id (32 hex).
     * @return void
     * @throws \RuntimeException When the batch is missing or no longer running.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function assertAcceptingSessions(int $ownerUserId, string $batchId): void
    {
        $snapshot = $this->loadSnapshot($ownerUserId, $batchId);
        if ($snapshot === null) {
            throw new \RuntimeException('upload_batch.not_found');
        }
        if ((string) ($snapshot['status'] ?? '') !== self::STATUS_RUNNING) {
            throw new \RuntimeException('upload_batch.not_running');
        }
    }

    /**
     * @brief Refuse the next chunk session when disk or quota cannot take it. Disk shortage waits; quota fails the rest.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id (32 hex).
     * @param int $nextBytes Plain size of the session about to open.
     * @param int|null $freeBytesOverride Free disk bytes. Null reads the storage filesystem.
     * @return void
     * @throws \RuntimeException When the batch is not running, disk must wait, or the remaining cipher sum exceeds quota.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function assertPipelineAdmission(int $ownerUserId, string $batchId, int $nextBytes, ?int $freeBytesOverride = null): void
    {
        $snapshot = $this->loadSnapshot($ownerUserId, $batchId);
        if ($snapshot === null) {
            throw new \RuntimeException('upload_batch.not_found');
        }
        if ((string) ($snapshot['status'] ?? '') !== self::STATUS_RUNNING) {
            throw new \RuntimeException('upload_batch.not_running');
        }
        /** @var list<array<string, mixed>> $items */
        $items = \is_array($snapshot['items'] ?? null) ? $snapshot['items'] : [];
        $freeBytes = $freeBytesOverride;
        if ($freeBytes === null && $this->serverDiskSpaceService !== null) {
            $probe = $this->serverDiskSpaceService->buildSnapshot();
            $freeBytes = $probe['available'] ? $probe['freeBytes'] : null;
        }
        if ($freeBytes !== null && $freeBytes < self::pipelineBudgetBytes($items, $nextBytes)) {
            throw new \RuntimeException(self::EXCEPTION_DISK_WAIT);
        }
        $this->userStorageQuotaService?->assertOwnerCanStoreBytes($ownerUserId, self::remainingCipherBytes($items));
    }

    /**
     * @brief Refuse a new encrypt job once the batch is cancelling or already closed.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id (32 hex).
     * @return void
     * @throws \RuntimeException When the batch must not gain another file_encrypt job.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function assertEncryptAllowed(int $ownerUserId, string $batchId): void
    {
        $snapshot = $this->loadSnapshot($ownerUserId, $batchId);
        if ($snapshot === null) {
            throw new \RuntimeException('upload_batch.not_found');
        }
        if ((string) ($snapshot['status'] ?? '') !== self::STATUS_RUNNING) {
            throw new \RuntimeException(self::EXCEPTION_ENCRYPT_REFUSED);
        }
    }

    /**
     * @brief Mark a zero-byte item done without a chunk session or an encrypt job.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id (32 hex).
     * @param string $clientKey Item key.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function noteEmptyItem(int $ownerUserId, string $batchId, string $clientKey): void
    {
        $clientKey = trim($clientKey);
        if ($clientKey === '') {
            return;
        }
        $this->mutateItems($ownerUserId, $batchId, function (array $items) use ($clientKey): array {
            foreach ($items as $index => $item) {
                if ((string) ($item['clientKey'] ?? '') !== $clientKey) {
                    continue;
                }
                if ((int) ($item['expectedBytes'] ?? 0) !== 0) {
                    break;
                }
                $item['phase'] = 'done';
                $item['uploadBytes'] = 0;
                $item['encryptBytes'] = 0;
                $item['errorKey'] = null;
                $items[$index] = $item;
                break;
            }

            return $items;
        });
    }

    /**
     * @brief Disk bytes required before opening the next session: waiting plaintext, active cipher temp, and that session.
     * @param list<array<string, mixed>> $items Manifest items.
     * @param int $nextBytes Plain size about to be received.
     * @return int
     * @date 2026-11-30
     * @author Stephane H.
     */
    public static function pipelineBudgetBytes(array $items, int $nextBytes): int
    {
        $waitingPlain = 0;
        $cipherTemp = 0;
        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $phase = (string) ($item['phase'] ?? 'pending');
            if ($phase === 'done' || $phase === 'cancelled') {
                continue;
            }
            $waitingPlain += max(0, (int) ($item['uploadBytes'] ?? 0));
            if ($phase === 'encrypting') {
                $cipherTemp += max(0, (int) ($item['encryptBytes'] ?? 0));
            }
        }

        return $waitingPlain + $cipherTemp + max(0, $nextBytes) + self::PIPELINE_DISK_HEADROOM;
    }

    /**
     * @brief Sum of final cipher bytes still to store. Done and cancelled items are already settled.
     * @param list<array<string, mixed>> $items Manifest items.
     * @return int
     * @date 2026-11-30
     * @author Stephane H.
     */
    public static function remainingCipherBytes(array $items): int
    {
        $remaining = 0;
        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $phase = (string) ($item['phase'] ?? 'pending');
            if ($phase === 'done' || $phase === 'cancelled' || $phase === 'failed') {
                continue;
            }
            $remaining += max(0, (int) ($item['expectedBytes'] ?? 0));
        }

        return $remaining;
    }

    /**
     * @brief Freeze a running batch as done, failed, or cancelled. A second call with the same status is a no-op.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id (32 hex).
     * @param string $status Terminal status.
     * @return array<string, mixed> Public OPS task after the write.
     * @throws \RuntimeException When the id is unknown or the requested status is not terminal.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function finish(int $ownerUserId, string $batchId, string $status): array
    {
        if (!\in_array($status, [self::STATUS_DONE, self::STATUS_FAILED, self::STATUS_CANCELLED], true)) {
            throw new \RuntimeException('upload_batch.status_invalid');
        }
        $path = $this->snapshotPath($ownerUserId, $batchId);
        $snapshot = $this->mutateSnapshot($path, static function (array $current) use ($status): array {
            $existing = (string) ($current['status'] ?? '');
            if ($existing !== self::STATUS_RUNNING) {
                return $current;
            }
            if ($status === self::STATUS_DONE && self::snapshotHasFailedItem($current)) {
                $status = self::STATUS_FAILED;
            }
            $now = time();
            $current['status'] = $status;
            $current['updated_at'] = $now;
            $current['finished_at'] = $now;

            return $current;
        });
        if ($snapshot === null) {
            throw new \RuntimeException('upload_batch.not_found');
        }

        return $this->toOperationArray($snapshot);
    }

    /**
     * @brief Mark closed batches as notified after the single toast. The history row stays.
     * @param int $ownerUserId Storage owner.
     * @param list<string> $batchIds Batch ids posted to the ack endpoint.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function acknowledge(int $ownerUserId, array $batchIds): void
    {
        foreach ($batchIds as $batchId) {
            $batchId = trim((string) $batchId);
            if (!self::isBatchId($batchId)) {
                continue;
            }
            $this->markNotified($this->snapshotPath($ownerUserId, $batchId));
        }
    }

    /**
     * @brief Read one owner snapshot, including every item. Null when the id is not this owner's.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id (32 hex).
     * @return array<string, mixed>|null Raw snapshot.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function loadOwnedSnapshot(int $ownerUserId, string $batchId): ?array
    {
        return $this->loadSnapshot($ownerUserId, $batchId);
    }

    /**
     * @brief Persist cancelling before any child is stopped, so a concurrent finalize cannot start a job.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id (32 hex).
     * @return array<string, mixed> Public OPS task. Closed batches are returned unchanged.
     * @throws \RuntimeException When the batch does not exist for this owner.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function markCancelling(int $ownerUserId, string $batchId): array
    {
        $path = $this->snapshotPath($ownerUserId, $batchId);
        $snapshot = $this->mutateSnapshot($path, static function (array $current): array {
            $existing = (string) ($current['status'] ?? '');
            if (self::isClosedStatus($existing) || $existing === self::STATUS_CANCELLING) {
                return $current;
            }
            if ($existing !== self::STATUS_RUNNING) {
                return $current;
            }
            $current['status'] = self::STATUS_CANCELLING;
            $current['updated_at'] = time();

            return $current;
        });
        if ($snapshot === null) {
            throw new \RuntimeException('upload_batch.not_found');
        }

        return $this->toOperationArray($snapshot);
    }

    /**
     * @brief Freeze a cancelling batch as cancelled. Done and failed items stay as they are.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id (32 hex).
     * @param string $label History label with done, cancelled, and failed counts.
     * @return array<string, mixed> Public OPS task. An already closed batch is not rewritten.
     * @throws \RuntimeException When the batch does not exist for this owner.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function freezeCancelled(int $ownerUserId, string $batchId, string $label): array
    {
        $path = $this->snapshotPath($ownerUserId, $batchId);
        $snapshot = $this->mutateSnapshot($path, static function (array $current) use ($label): array {
            $existing = (string) ($current['status'] ?? '');
            if (self::isClosedStatus($existing)) {
                return $current;
            }
            if ($existing !== self::STATUS_RUNNING && $existing !== self::STATUS_CANCELLING) {
                return $current;
            }
            $items = \is_array($current['items'] ?? null) ? $current['items'] : [];
            foreach ($items as $index => $item) {
                if (!\is_array($item)) {
                    continue;
                }
                $phase = (string) ($item['phase'] ?? 'pending');
                if ($phase === 'done' || $phase === 'failed') {
                    continue;
                }
                $item['phase'] = 'cancelled';
                $items[$index] = $item;
            }
            $current['items'] = $items;
            $current['status'] = self::STATUS_CANCELLED;
            $current['updated_at'] = time();
            if ((int) ($current['finished_at'] ?? 0) <= 0) {
                $current['finished_at'] = time();
            }
            $clean = trim($label);
            if ($clean !== '') {
                $current['label'] = $clean;
            }

            return $current;
        });
        if ($snapshot === null) {
            throw new \RuntimeException('upload_batch.not_found');
        }

        return $this->toOperationArray($snapshot);
    }

    /**
     * @brief Count the history label after cancel: unfinished items become cancelled, done and failed stay.
     * @param list<array<string, mixed>> $items Manifest items.
     * @return array{done: int, cancelled: int, failed: int}
     * @date 2026-11-30
     * @author Stephane H.
     */
    public static function cancelledHistoryCounts(array $items): array
    {
        $done = 0;
        $cancelled = 0;
        $failed = 0;
        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $phase = (string) ($item['phase'] ?? 'pending');
            if ($phase === 'done') {
                ++$done;
            } elseif ($phase === 'failed') {
                ++$failed;
            } else {
                ++$cancelled;
            }
        }

        return ['done' => $done, 'cancelled' => $cancelled, 'failed' => $failed];
    }

    /**
     * @brief List batch snapshots for one owner.
     * @param int $ownerUserId Storage owner.
     * @return list<array<string, mixed>> Public OPS tasks, newest first.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function listForOwner(int $ownerUserId): array
    {
        $dir = $this->baseDir($ownerUserId);
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (glob($dir.'/*'.self::META_SUFFIX) ?: [] as $metaFile) {
            $batchId = basename($metaFile, self::META_SUFFIX);
            $snapshot = $this->loadSnapshot($ownerUserId, $batchId);
            if ($snapshot === null) {
                continue;
            }
            $out[] = $this->toOperationArray($snapshot);
        }
        usort(
            $out,
            static fn (array $a, array $b): int => ((int) ($b['updatedAt'] ?? 0)) <=> ((int) ($a['updatedAt'] ?? 0)),
        );

        return $out;
    }

    /**
     * @brief Drop chunk and encrypt rows that belong to a batch still present in the same list.
     * @param list<array<string, mixed>> $tasks OPS tasks after per-row normalization.
     * @return list<array<string, mixed>>
     * @date 2026-11-30
     * @author Stephane H.
     */
    public static function hideLinkedChildren(array $tasks): array
    {
        $batchIds = [];
        foreach ($tasks as $task) {
            if (($task['type'] ?? '') !== self::TYPE) {
                continue;
            }
            $batchId = (string) ($task['taskId'] ?? '');
            if (self::isBatchId($batchId)) {
                $batchIds[$batchId] = true;
            }
        }
        if ($batchIds === []) {
            return $tasks;
        }
        $out = [];
        foreach ($tasks as $task) {
            $type = (string) ($task['type'] ?? '');
            if ($type === ChunkUploadOpsService::TYPE
                || $type === UploadEncryptJobService::TYPE
                || $type === UploadEncryptJobService::TYPE_FILE_ENCRYPT) {
                $payload = \is_array($task['payload'] ?? null) ? $task['payload'] : [];
                $batchId = (string) ($payload['batchId'] ?? '');
                if ($batchId !== '' && isset($batchIds[$batchId])) {
                    continue;
                }
            }
            $out[] = $task;
        }

        return $out;
    }

    /**
     * @brief Map a snapshot to the public OPS task. Item rows stay on disk.
     * @param array<string, mixed> $snapshot Stored snapshot.
     * @return array<string, mixed>
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function toOperationArray(array $snapshot): array
    {
        $status = (string) ($snapshot['status'] ?? self::STATUS_FAILED);
        if (!\in_array($status, [self::STATUS_RUNNING, self::STATUS_CANCELLING, self::STATUS_DONE, self::STATUS_FAILED, self::STATUS_CANCELLED], true)) {
            $status = self::STATUS_FAILED;
        }
        $batchId = (string) ($snapshot['batch_id'] ?? '');
        $finishedAt = (int) ($snapshot['finished_at'] ?? 0);
        $fileCount = (int) ($snapshot['file_count'] ?? 0);
        $totalBytes = (int) ($snapshot['total_bytes'] ?? 0);
        /** @var list<array<string, mixed>> $items */
        $items = \is_array($snapshot['items'] ?? null) ? $snapshot['items'] : [];
        $progress = $this->progress($items, $status);

        return [
            'taskId' => $batchId,
            'type' => self::TYPE,
            'status' => $status,
            'label' => $this->cleanLabel((string) ($snapshot['label'] ?? ''), $fileCount),
            'phaseKey' => $status === self::STATUS_RUNNING || $status === self::STATUS_CANCELLING ? 'files.ops.phase.upload' : null,
            'doneBytes' => $progress['workDone'],
            'totalBytes' => $progress['workTotal'],
            'percent' => $progress['percent'],
            'progressKnown' => true,
            'cancelSupported' => $status === self::STATUS_RUNNING || $status === self::STATUS_CANCELLING,
            'modalKey' => 'files_upload',
            'errorKey' => null,
            'notified' => \array_key_exists('notified', $snapshot)
                ? (bool) $snapshot['notified']
                : self::isClosedStatus($status),
            'createdAt' => (int) ($snapshot['created_at'] ?? 0),
            'updatedAt' => (int) ($snapshot['updated_at'] ?? 0),
            'finishedAt' => $finishedAt > 0 ? $finishedAt : null,
            'payload' => [
                'batchId' => $batchId,
                'fileCount' => $fileCount,
                'totalBytes' => $totalBytes,
                'workDone' => $progress['workDone'],
                'workTotal' => $progress['workTotal'],
                'phaseCounts' => $progress['phaseCounts'],
            ],
        ];
    }

    /**
     * @brief One page of manifest items for the owner of the batch. The list endpoint stays a summary.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id (32 hex).
     * @param int $offset Zero-based item offset.
     * @param int $limit Page size. Clamped to 1..100.
     * @return array{task: array<string, mixed>, items: list<array<string, mixed>>, total: int, offset: int, limit: int}|null Null when the batch is not this owner's.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function detail(int $ownerUserId, string $batchId, int $offset, int $limit): ?array
    {
        $snapshot = $this->loadSnapshot($ownerUserId, $batchId);
        if ($snapshot === null) {
            return null;
        }
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        /** @var list<array<string, mixed>> $items */
        $items = \is_array($snapshot['items'] ?? null) ? array_values($snapshot['items']) : [];
        $page = [];
        foreach (array_slice($items, $offset, $limit) as $item) {
            if (\is_array($item)) {
                $page[] = $this->publicItem($item);
            }
        }

        return [
            'task' => $this->toOperationArray($snapshot),
            'items' => $page,
            'total' => \count($items),
            'offset' => $offset,
            'limit' => $limit,
        ];
    }

    /**
     * @brief Copy chunk-session progress onto the matching manifest item. No-op once the batch is terminal.
     * @param int $ownerUserId Storage owner.
     * @param string $uploadId Chunk session id.
     * @param array<string, mixed> $meta Chunk session meta (batch_id, client_key, received_bytes, fallback).
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function syncFromChunkMeta(int $ownerUserId, string $uploadId, array $meta): void
    {
        $batchId = $this->hexOrNull($meta['batch_id'] ?? null);
        $clientKey = trim((string) ($meta['client_key'] ?? ''));
        if ($batchId === null || $clientKey === '' || !$this->isBatchId($uploadId)) {
            return;
        }
        $received = max(0, (int) ($meta['received_bytes'] ?? 0));
        $fallback = !empty($meta['fallback']);
        $this->mutateItems($ownerUserId, $batchId, function (array $items) use ($clientKey, $uploadId, $received, $fallback): array {
            foreach ($items as $index => $item) {
                if ((string) ($item['clientKey'] ?? '') !== $clientKey) {
                    continue;
                }
                $size = max(0, (int) ($item['expectedBytes'] ?? 0));
                if ($fallback) {
                    $item['fallbackUploadId'] = $uploadId;
                } elseif (($item['uploadId'] ?? null) === null || $item['uploadId'] === '') {
                    $item['uploadId'] = $uploadId;
                } elseif ((string) $item['uploadId'] !== $uploadId && (($item['fallbackUploadId'] ?? null) === null || $item['fallbackUploadId'] === '')) {
                    $item['fallbackUploadId'] = $uploadId;
                }
                $item['uploadBytes'] = max(
                    (int) ($item['uploadBytes'] ?? 0),
                    UploadWorkProgress::boundedPlain($size, $received, false, 0),
                );
                $phase = (string) ($item['phase'] ?? 'pending');
                if ($phase === 'pending') {
                    $item['phase'] = 'uploading';
                }
                $items[$index] = $item;
                break;
            }

            return $items;
        });
    }

    /**
     * @brief Copy encrypt-job progress onto the manifest item correlated by batch id and upload id.
     * @param int $ownerUserId Storage owner.
     * @param array<string, mixed> $meta Encrypt job meta.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function syncFromEncryptMeta(int $ownerUserId, array $meta): void
    {
        $batchId = $this->hexOrNull($meta['batch_id'] ?? null);
        $taskId = $this->hexOrNull($meta['task_id'] ?? null);
        $uploadId = $this->hexOrNull($meta['upload_id'] ?? null);
        if ($batchId === null || $taskId === null) {
            return;
        }
        $plainDone = max(0, (int) ($meta['plain_done'] ?? 0));
        $hasPlain = \array_key_exists('plain_done', $meta);
        $cipherDone = (int) ($meta['cipher_done'] ?? 0);
        $cipherTotal = (int) ($meta['cipher_total'] ?? 0);
        $status = (string) ($meta['status'] ?? '');
        $errorKey = isset($meta['error_key']) && \is_string($meta['error_key']) && $meta['error_key'] !== ''
            ? $meta['error_key']
            : null;
        $this->mutateItems($ownerUserId, $batchId, function (array $items) use ($taskId, $uploadId, $plainDone, $hasPlain, $cipherDone, $cipherTotal, $status, $errorKey): array {
            foreach ($items as $index => $item) {
                $matchesTask = (string) ($item['encryptTaskId'] ?? '') === $taskId;
                $matchesUpload = $uploadId !== null && (
                    (string) ($item['uploadId'] ?? '') === $uploadId
                    || (string) ($item['fallbackUploadId'] ?? '') === $uploadId
                );
                if (!$matchesTask && !$matchesUpload) {
                    continue;
                }
                $size = max(0, (int) ($item['expectedBytes'] ?? 0));
                $item['encryptTaskId'] = $taskId;
                $phase = (string) ($item['phase'] ?? 'pending');
                $terminal = $phase === 'done' || $phase === 'failed' || $phase === 'cancelled';
                if (!$terminal) {
                    $reported = (!$hasPlain && $cipherTotal > 0)
                        ? UploadWorkProgress::boundedPlain($size, $cipherDone, true, $cipherTotal)
                        : UploadWorkProgress::boundedPlain($size, $plainDone, false, 0);
                    $item['encryptBytes'] = max((int) ($item['encryptBytes'] ?? 0), $reported);
                }
                if ($status === self::STATUS_DONE) {
                    $item['phase'] = 'done';
                    $item['encryptBytes'] = $size > 0 ? $size : (int) $item['encryptBytes'];
                    $item['errorKey'] = null;
                } elseif ($status === self::STATUS_FAILED && !$terminal) {
                    $item['phase'] = 'failed';
                    $item['errorKey'] = $errorKey;
                } elseif ($status === self::STATUS_CANCELLED && $phase !== 'done') {
                    $item['phase'] = 'cancelled';
                } elseif ($status === self::STATUS_RUNNING && !$terminal) {
                    $item['phase'] = 'encrypting';
                }
                $items[$index] = $item;
                break;
            }

            return $items;
        });
    }

    /**
     * @brief Record a terminal chunk snapshot on the item that owns that upload id.
     * @param int $ownerUserId Storage owner.
     * @param string $uploadId Chunk session id.
     * @param string $batchId Parent batch id stored on the chunk snapshot.
     * @param string $status Terminal chunk status.
     * @param int $receivedBytes Bytes accepted for that session.
     * @param string|null $errorKey Failure key. Null when the upload itself succeeded.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function noteChunkTerminal(
        int $ownerUserId,
        string $uploadId,
        string $batchId,
        string $status,
        int $receivedBytes,
        ?string $errorKey,
    ): void {
        if (!$this->isBatchId($uploadId) || !$this->isBatchId($batchId)) {
            return;
        }
        $this->mutateItems($ownerUserId, $batchId, function (array $items) use ($uploadId, $status, $receivedBytes, $errorKey): array {
            foreach ($items as $index => $item) {
                $owns = (string) ($item['uploadId'] ?? '') === $uploadId
                    || (string) ($item['fallbackUploadId'] ?? '') === $uploadId;
                if (!$owns) {
                    continue;
                }
                $size = max(0, (int) ($item['expectedBytes'] ?? 0));
                $item['uploadBytes'] = max(
                    (int) ($item['uploadBytes'] ?? 0),
                    UploadWorkProgress::boundedPlain($size, $receivedBytes, false, 0),
                );
                $phase = (string) ($item['phase'] ?? 'pending');
                if ($status === self::STATUS_FAILED && $phase !== 'done' && $phase !== 'encrypting') {
                    $item['phase'] = 'failed';
                    $item['errorKey'] = $errorKey;
                } elseif ($status === self::STATUS_CANCELLED && $phase !== 'done' && $phase !== 'encrypting') {
                    $item['phase'] = 'cancelled';
                    $item['errorKey'] = $errorKey;
                }
                $items[$index] = $item;
                break;
            }

            return $items;
        });
    }

    /**
     * @param list<array<string, mixed>> $rawItems Raw items.
     * @param int $maxBytesPerItem Per-file ceiling.
     * @return list<array<string, mixed>>
     * @throws \RuntimeException When validation fails.
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function normalizeItems(array $rawItems, int $maxBytesPerItem): array
    {
        if ($rawItems === []) {
            throw new \RuntimeException('upload_batch.empty');
        }
        if (\count($rawItems) > self::MAX_ITEMS) {
            throw new \RuntimeException('upload_batch.too_many');
        }
        $items = [];
        $seen = [];
        foreach ($rawItems as $raw) {
            if (!\is_array($raw)) {
                throw new \RuntimeException('upload_batch.item_invalid');
            }
            $clientKey = trim((string) ($raw['clientKey'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $clientKey) || isset($seen[$clientKey])) {
                throw new \RuntimeException('upload_batch.item_invalid');
            }
            $seen[$clientKey] = true;
            $expected = (int) ($raw['expectedBytes'] ?? -1);
            if ($expected < 0 || ($maxBytesPerItem > 0 && $expected > $maxBytesPerItem)) {
                throw new \RuntimeException($expected < 0 ? 'upload_batch.item_invalid' : 'upload_batch.too_large');
            }
            $displayName = trim((string) ($raw['displayName'] ?? ''));
            if ($displayName === '') {
                $displayName = 'file';
            }
            if (strlen($displayName) > 255) {
                $displayName = substr($displayName, 0, 255);
            }
            $relativePath = str_replace('\\', '/', trim((string) ($raw['relativePath'] ?? '')));
            if (strlen($relativePath) > 1024) {
                throw new \RuntimeException('upload_batch.item_invalid');
            }
            $items[] = [
                'clientKey' => $clientKey,
                'displayName' => $displayName,
                'relativePath' => $relativePath,
                'expectedBytes' => $expected,
                'phase' => 'pending',
                'uploadId' => null,
                'encryptTaskId' => null,
                'fallbackUploadId' => null,
                'uploadBytes' => 0,
                'encryptBytes' => 0,
                'errorKey' => null,
            ];
        }

        return $items;
    }

    /**
     * @param string $label Requested label.
     * @param int $fileCount Item count used when the label is empty.
     * @return string
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function cleanLabel(string $label, int $fileCount): string
    {
        $label = trim($label);
        if ($label === '') {
            return $fileCount.' files';
        }
        if (strlen($label) > 180) {
            return substr($label, 0, 180);
        }

        return $label;
    }

    /**
     * @param int $ownerUserId Owner id.
     * @param string $batchId Batch id.
     * @return array<string, mixed>|null
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function loadSnapshot(int $ownerUserId, string $batchId): ?array
    {
        if (!self::isBatchId($batchId)) {
            return null;
        }
        $path = $this->snapshotPath($ownerUserId, $batchId);
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!\is_string($raw) || $raw === '') {
            return null;
        }
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!\is_array($decoded) || (int) ($decoded['owner_user_id'] ?? 0) !== $ownerUserId) {
            return null;
        }

        return $decoded;
    }

    /**
     * @param int $ownerUserId Owner id.
     * @param string $batchId Batch id.
     * @param array<string, mixed> $snapshot Snapshot body.
     * @return void
     * @throws \RuntimeException When the directory or the file is not writable.
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function writeSnapshot(int $ownerUserId, string $batchId, array $snapshot): void
    {
        $path = $this->snapshotPath($ownerUserId, $batchId);
        RuntimePermissionFailure::ensureWritableDirectory($this->baseDir($ownerUserId));
        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);
        if (@file_put_contents($tmp, $encoded, LOCK_EX) === false) {
            throw new \RuntimeException(RuntimePermissionFailure::EXCEPTION);
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException(RuntimePermissionFailure::EXCEPTION);
        }
    }

    /**
     * @param string $path Snapshot path.
     * @param callable(array<string, mixed>): array<string, mixed> $mutator Mutator. Return the same array to keep the bytes.
     * @return array<string, mixed>|null Null when the file does not exist.
     * @throws \RuntimeException When the file cannot be locked or rewritten.
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function mutateSnapshot(string $path, callable $mutator): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $lockHandle = @fopen($path.'.lock', 'c');
        if ($lockHandle === false) {
            throw new \RuntimeException(RuntimePermissionFailure::EXCEPTION);
        }
        try {
            if (!flock($lockHandle, LOCK_EX)) {
                throw new \RuntimeException(RuntimePermissionFailure::EXCEPTION);
            }
            $raw = @file_get_contents($path);
            if (!\is_string($raw) || $raw === '') {
                throw new \RuntimeException('upload_batch.not_found');
            }
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (!\is_array($decoded)) {
                throw new \RuntimeException('upload_batch.not_found');
            }
            $next = $mutator($decoded);
            $encoded = json_encode($next, JSON_THROW_ON_ERROR);
            $wasOpen = !self::isClosedStatus((string) ($decoded['status'] ?? ''));
            $nowClosed = self::isClosedStatus((string) ($next['status'] ?? ''));
            if ($wasOpen) {
            if ($encoded !== $raw) {
                if ($nowClosed) {
                    $this->replaceSnapshotAtomic($path, $encoded);
                } else {
                    $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
                    if (@file_put_contents($tmp, $encoded, LOCK_EX) === false) {
                        throw new \RuntimeException(RuntimePermissionFailure::EXCEPTION);
                    }
                    if (!@rename($tmp, $path)) {
                        @unlink($tmp);
                        throw new \RuntimeException(RuntimePermissionFailure::EXCEPTION);
                    }
                }
            }
            }

            return $next;
        } catch (\JsonException $e) {
            throw new \RuntimeException('upload_batch.not_found', 0, $e);
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /**
     * @param list<array<string, mixed>> $items Manifest items.
     * @param string $status Batch status.
     * @return array{workDone: int, workTotal: int, percent: int, phaseCounts: array<string, int>}
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function progress(array $items, string $status): array
    {
        $phaseCounts = [
            'pending' => 0,
            'uploading' => 0,
            'encrypting' => 0,
            'done' => 0,
            'failed' => 0,
            'cancelled' => 0,
        ];
        foreach ($items as $item) {
            $phase = (string) ($item['phase'] ?? 'pending');
            if (!isset($phaseCounts[$phase])) {
                $phase = 'pending';
            }
            ++$phaseCounts[$phase];
        }
        $measured = UploadWorkProgress::summarize($items, $status);

        return [
            'workDone' => $measured['workDone'],
            'workTotal' => $measured['workTotal'],
            'percent' => $measured['percent'],
            'phaseCounts' => $phaseCounts,
        ];
    }

    /**
     * @param array<string, mixed> $item Stored item.
     * @return array<string, mixed>
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function publicItem(array $item): array
    {
        $uploadId = $this->hexOrNull($item['uploadId'] ?? null);
        $encryptTaskId = $this->hexOrNull($item['encryptTaskId'] ?? null);
        $fallbackUploadId = $this->hexOrNull($item['fallbackUploadId'] ?? null);
        $errorKey = isset($item['errorKey']) && \is_string($item['errorKey']) && $item['errorKey'] !== ''
            ? $item['errorKey']
            : null;

        return [
            'clientKey' => (string) ($item['clientKey'] ?? ''),
            'relativePath' => (string) ($item['relativePath'] ?? ''),
            'displayName' => (string) ($item['displayName'] ?? ''),
            'expectedBytes' => max(0, (int) ($item['expectedBytes'] ?? 0)),
            'phase' => (string) ($item['phase'] ?? 'pending'),
            'uploadId' => $uploadId,
            'encryptTaskId' => $encryptTaskId,
            'fallbackUploadId' => $fallbackUploadId,
            'uploadBytes' => max(0, (int) ($item['uploadBytes'] ?? 0)),
            'encryptBytes' => max(0, (int) ($item['encryptBytes'] ?? 0)),
            'errorKey' => $errorKey,
        ];
    }

    /**
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id.
     * @param callable(list<array<string, mixed>>): list<array<string, mixed>> $mutator Item mutator.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function mutateItems(int $ownerUserId, string $batchId, callable $mutator): void
    {
        $path = $this->snapshotPath($ownerUserId, $batchId);
        $this->mutateSnapshot($path, function (array $snapshot) use ($mutator): array {
            $status = (string) ($snapshot['status'] ?? '');
            if ($status !== self::STATUS_RUNNING && $status !== self::STATUS_CANCELLING) {
                return $snapshot;
            }
            /** @var list<array<string, mixed>> $items */
            $items = \is_array($snapshot['items'] ?? null) ? array_values($snapshot['items']) : [];
            $snapshot['items'] = $mutator($items);
            $snapshot['updated_at'] = time();

            return $snapshot;
        });
    }

    /**
     * @param mixed $value Candidate id.
     * @return string|null
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function hexOrNull(mixed $value): ?string
    {
        if (!\is_string($value) || !self::isBatchId($value)) {
            return null;
        }

        return $value;
    }

    /**
     * @brief Replace a snapshot by rename so a terminal write is not a partial in-place update.
     * @param string $path Final snapshot path.
     * @param string $encoded JSON body.
     * @return void
     * @throws \RuntimeException When the replacement cannot be written.
     * @date 2026-11-30
     * @author Stephane H.
     */
    /**
     * @brief Persist notified on a closed snapshot without reopening the manifest.
     * @param string $path Snapshot path.
     * @return void
     * @throws \RuntimeException When the lock or the replacement cannot be written.
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function markNotified(string $path): void
    {
        if (!is_file($path)) {
            return;
        }
        $lockHandle = @fopen($path.'.lock', 'c');
        if ($lockHandle === false) {
            throw new \RuntimeException(RuntimePermissionFailure::EXCEPTION);
        }
        try {
            if (!flock($lockHandle, LOCK_EX)) {
                throw new \RuntimeException(RuntimePermissionFailure::EXCEPTION);
            }
            $raw = @file_get_contents($path);
            if (!\is_string($raw) || $raw === '') {
                return;
            }
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (!\is_array($decoded) || !self::isClosedStatus((string) ($decoded['status'] ?? ''))) {
                return;
            }
            if (($decoded['notified'] ?? false) === true) {
                return;
            }
            $decoded['notified'] = true;
            $decoded['updated_at'] = time();
            $this->replaceSnapshotAtomic($path, json_encode($decoded, JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            return;
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    private function replaceSnapshotAtomic(string $path, string $encoded): void
    {
        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, $encoded, LOCK_EX) === false) {
            throw new \RuntimeException(RuntimePermissionFailure::EXCEPTION);
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException(RuntimePermissionFailure::EXCEPTION);
        }
    }

    /**
     * @brief Closed batches are immutable. Cancelling stays open so finalize can still observe it.
     * @param string $status Snapshot status.
     * @return bool
     * @date 2026-11-30
     * @author Stephane H.
     */
    private static function isClosedStatus(string $status): bool
    {
        return \in_array($status, [self::STATUS_DONE, self::STATUS_FAILED, self::STATUS_CANCELLED], true);
    }

    /**
     * @brief Whether any manifest item has already failed. A done finish must not hide that.
     * @param array<string, mixed> $snapshot Snapshot body.
     * @return bool
     * @date 2026-11-30
     * @author Stephane H.
     */
    private static function snapshotHasFailedItem(array $snapshot): bool
    {
        $items = $snapshot['items'] ?? null;
        if (!\is_array($items)) {
            return false;
        }
        foreach ($items as $item) {
            if (\is_array($item) && (string) ($item['phase'] ?? '') === 'failed') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $batchId Candidate id.
     * @return bool
     * @date 2026-11-30
     * @author Stephane H.
     */
    private static function isBatchId(string $batchId): bool
    {
        return $batchId !== '' && (bool) preg_match('/^[a-f0-9]{32}$/', $batchId);
    }

    /**
     * @param int $ownerUserId Owner id.
     * @return string
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function baseDir(int $ownerUserId): string
    {
        return $this->projectDir.'/var/ops/upload_batch/'.$ownerUserId;
    }

    /**
     * @param int $ownerUserId Owner id.
     * @param string $batchId Batch id.
     * @return string
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function snapshotPath(int $ownerUserId, string $batchId): string
    {
        return $this->baseDir($ownerUserId).'/'.$batchId.self::META_SUFFIX;
    }
}
