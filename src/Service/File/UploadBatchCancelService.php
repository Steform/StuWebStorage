<?php

declare(strict_types=1);

namespace App\Service\File;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @brief Stop one upload batch: cancelling first, then active children, then a frozen cancelled manifest.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadBatchCancelService
{
    /**
     * @brief Wire the batch manifest, the chunk sessions, and the encrypt jobs.
     * @param UploadBatchService $uploadBatchService Batch snapshots.
     * @param ChunkedUploadService $chunkedUploadService Active chunk sessions.
     * @param UploadEncryptJobService $uploadEncryptJobService Encrypt jobs.
     * @param TranslatorInterface $translator History label.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function __construct(
        private readonly UploadBatchService $uploadBatchService,
        private readonly ChunkedUploadService $chunkedUploadService,
        private readonly UploadEncryptJobService $uploadEncryptJobService,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @brief Cancel one batch for its owner. A second call returns the same snapshot and does not rewrite finished_at.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id (32 hex).
     * @return array<string, mixed> Public OPS task.
     * @throws \RuntimeException When the batch does not exist for this owner.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function cancel(int $ownerUserId, string $batchId): array
    {
        $snapshot = $this->uploadBatchService->loadOwnedSnapshot($ownerUserId, $batchId);
        if ($snapshot === null) {
            throw new \RuntimeException('upload_batch.not_found');
        }
        $status = (string) ($snapshot['status'] ?? '');
        if ($this->isClosed($status)) {
            $this->stopLinkedWork($ownerUserId, $batchId, $snapshot);

            $fresh = $this->uploadBatchService->loadOwnedSnapshot($ownerUserId, $batchId);

            return $this->uploadBatchService->toOperationArray($fresh ?? $snapshot);
        }

        $this->uploadBatchService->markCancelling($ownerUserId, $batchId);
        $open = $this->uploadBatchService->loadOwnedSnapshot($ownerUserId, $batchId) ?? $snapshot;
        $this->stopLinkedWork($ownerUserId, $batchId, $open);
        $after = $this->uploadBatchService->loadOwnedSnapshot($ownerUserId, $batchId) ?? $open;
        $this->stopLinkedWork($ownerUserId, $batchId, $after);

        /** @var list<array<string, mixed>> $items */
        $items = \is_array($after['items'] ?? null) ? $after['items'] : [];

        return $this->uploadBatchService->freezeCancelled($ownerUserId, $batchId, $this->historyLabel($items));
    }

    /**
     * @brief Cancel every batch that is still running or cancelling. Purge uses the same sequence as the button.
     * @param int $ownerUserId Storage owner.
     * @return int Number of batches passed to cancel.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function cancelOpenBatches(int $ownerUserId): int
    {
        $count = 0;
        foreach ($this->uploadBatchService->listForOwner($ownerUserId) as $task) {
            $status = (string) ($task['status'] ?? '');
            if ($status !== UploadBatchService::STATUS_RUNNING && $status !== UploadBatchService::STATUS_CANCELLING) {
                continue;
            }
            try {
                $this->cancel($ownerUserId, (string) ($task['taskId'] ?? ''));
                ++$count;
            } catch (\RuntimeException) {
                continue;
            }
        }

        return $count;
    }

    /**
     * @brief Stop chunk sessions and running encrypt jobs. Done files and failed retry plains are not targets.
     * @param int $ownerUserId Storage owner.
     * @param string $batchId Batch id.
     * @param array<string, mixed> $snapshot Raw snapshot.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function stopLinkedWork(int $ownerUserId, string $batchId, array $snapshot): void
    {
        $this->uploadEncryptJobService->cancelRunningForBatch($ownerUserId, $batchId);
        $items = $snapshot['items'] ?? null;
        if (!\is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $phase = (string) ($item['phase'] ?? 'pending');
            if ($phase === 'done' || $phase === 'failed' || $phase === 'pending') {
                continue;
            }
            $this->cancelUpload($ownerUserId, $item['uploadId'] ?? null);
            $this->cancelUpload($ownerUserId, $item['fallbackUploadId'] ?? null);
            $encryptTaskId = $item['encryptTaskId'] ?? null;
            if (\is_string($encryptTaskId) && $encryptTaskId !== '') {
                $this->uploadEncryptJobService->cancelIfRunning($ownerUserId, $encryptTaskId);
            }
        }
    }

    /**
     * @brief Cancel one chunk session when it still exists. A missing or already terminal session is ignored.
     * @param int $ownerUserId Storage owner.
     * @param mixed $uploadId Upload id from the manifest.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function cancelUpload(int $ownerUserId, mixed $uploadId): void
    {
        if (!\is_string($uploadId) || !preg_match('/^[a-f0-9]{32}$/', $uploadId)) {
            return;
        }
        try {
            $this->chunkedUploadService->cancelActiveUploadForOwner($ownerUserId, $uploadId);
        } catch (\Throwable) {
            return;
        }
    }

    /**
     * @brief History label from the manifest counts. Done items stay visible in the sentence.
     * @param list<array<string, mixed>> $items Manifest items before the freeze rewrites unfinished phases.
     * @return string
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function historyLabel(array $items): string
    {
        $counts = UploadBatchService::cancelledHistoryCounts($items);

        return $this->translator->trans('files.ops.batch_label_cancelled', [
            '%done%' => (string) $counts['done'],
            '%cancelled%' => (string) $counts['cancelled'],
            '%failed%' => (string) $counts['failed'],
        ]);
    }

    /**
     * @brief Whether the manifest must not be rewritten.
     * @param string $status Snapshot status.
     * @return bool
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function isClosed(string $status): bool
    {
        return \in_array($status, [
            UploadBatchService::STATUS_DONE,
            UploadBatchService::STATUS_FAILED,
            UploadBatchService::STATUS_CANCELLED,
        ], true);
    }
}
