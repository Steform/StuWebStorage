<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\DownloadArchive;
use App\Repository\DownloadArchiveRepository;
use App\Service\Download\DownloadArchiveService;
use App\Service\Download\DownloadGrantService;

/**
 * @brief Aggregate Famille B operations (chunk_upload, file_encrypt, extract, archive) into the OPS contract.
 * @date 2026-11-09
 * @author Stephane H.
 */
final class OperationsListService
{
    /**
     * @brief Construct the operations aggregator.
     * @param UploadEncryptJobService $uploadEncryptJobService Encrypt jobs.
     * @param ZipExtractService $zipExtractService Extract jobs.
     * @param DownloadArchiveRepository $downloadArchiveRepository Archive rows.
     * @param DownloadArchiveService $downloadArchiveService Archive public mapping.
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function __construct(
        private readonly UploadEncryptJobService $uploadEncryptJobService,
        private readonly ZipExtractService $zipExtractService,
        private readonly ChunkUploadOpsService $chunkUploadOpsService,
        private readonly DownloadArchiveRepository $downloadArchiveRepository,
        private readonly DownloadArchiveService $downloadArchiveService,
        private readonly OperationsExpiredPurgeService $operationsExpiredPurgeService,
        private readonly UploadBatchService $uploadBatchService,
    ) {
    }

    /**
     * @brief List operations for one storage owner and the current actor.
     * @param int $ownerUserId Effective storage owner (godview-aware).
     * @param int $actorUserId Authenticated actor id (archives are actor-scoped).
     * @return list<array<string, mixed>> OPS task payloads, newest first.
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function listForOwner(int $ownerUserId, int $actorUserId): array
    {
        $this->operationsExpiredPurgeService->purgeExpiredForOwnerOpportunistic($ownerUserId);

        $tasks = [];
        foreach ($this->chunkUploadOpsService->listUploadOpsForOwner($ownerUserId) as $row) {
            $tasks[] = $this->normalizeChunkUpload($row);
        }
        foreach ($this->uploadEncryptJobService->listForOwner($ownerUserId) as $row) {
            $tasks[] = $this->normalizeEncrypt($row);
        }
        foreach ($this->zipExtractService->listForOwner($ownerUserId) as $row) {
            $tasks[] = $row;
        }
        $archives = $this->downloadArchiveRepository->findRecentForActor(
            DownloadGrantService::ACTOR_USER,
            (string) $actorUserId,
            20,
        );
        foreach ($archives as $archive) {
            $mapped = $this->fromArchive($archive);
            if ($mapped !== null) {
                $tasks[] = $mapped;
            }
        }
        foreach ($this->uploadBatchService->listForOwner($ownerUserId) as $row) {
            $tasks[] = $row;
        }
        $tasks = $this->filterOpsTasksWithKnownStatus($tasks);
        $tasks = $this->filterOpsTasksByRetention($tasks);
        $tasks = OperationsChunkEncryptDedup::filter($tasks);
        $tasks = UploadBatchService::hideLinkedChildren($tasks);
        usort(
            $tasks,
            static fn (array $a, array $b): int => ((int) ($b['updatedAt'] ?? 0)) <=> ((int) ($a['updatedAt'] ?? 0)),
        );

        return $tasks;
    }

    /**
     * @brief Omit OPS rows whose status is outside the active/terminal enums (E5 V1).
     * @param list<array<string, mixed>> $tasks Aggregated OPS payloads.
     * @return list<array<string, mixed>>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function filterOpsTasksWithKnownStatus(array $tasks): array
    {
        $out = [];
        foreach ($tasks as $task) {
            if (!\is_array($task)) {
                continue;
            }
            $status = (string) ($task['status'] ?? '');
            if (OpsRetention::isActiveOpsStatus($status) || OpsRetention::isTerminalOpsStatus($status)) {
                $out[] = $task;
            }
        }

        return $out;
    }

    /**
     * @brief Drop terminal tasks older than OpsRetention::TERMINAL_SECONDS (server-side visibility).
     * @param list<array<string, mixed>> $tasks Aggregated OPS payloads.
     * @return list<array<string, mixed>>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function filterOpsTasksByRetention(array $tasks): array
    {
        $out = [];
        foreach ($tasks as $task) {
            if (!\is_array($task)) {
                continue;
            }
            if (OpsRetention::isOpsTaskVisible($task)) {
                $out[] = $task;
            }
        }

        return $out;
    }

    /**
     * @brief Fill OPS contract fields on a file_encrypt job payload (legacy upload_encrypt input tolerated).
     * @param array<string, mixed> $row Encrypt public array from UploadEncryptJobService.
     * @return array<string, mixed>
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function normalizeEncrypt(array $row): array
    {
        $status = (string) ($row['status'] ?? '');
        $taskId = (string) ($row['taskId'] ?? '');
        $uploadId = null;
        if (isset($row['uploadId']) && \is_string($row['uploadId'])) {
            $uploadId = $row['uploadId'];
        }
        $sharedFileId = $row['sharedFileId'] ?? null;
        $batchId = null;
        if (isset($row['batchId']) && \is_string($row['batchId']) && preg_match('/^[a-f0-9]{32}$/', $row['batchId'])) {
            $batchId = $row['batchId'];
        }
        unset($row['uploadId'], $row['sharedFileId'], $row['batchId']);
        $row['type'] = self::publicFileEncryptOpsType((string) ($row['type'] ?? ''));
        $row['phaseKey'] = $row['phaseKey'] ?? 'files.ops.phase.encrypt';
        $row['progressKnown'] = true;
        $row['cancelSupported'] = $status === UploadEncryptJobService::STATUS_RUNNING;
        $row['payload'] = [
            'sharedFileId' => $sharedFileId,
            'uploadId' => $uploadId,
            'encryptTaskId' => $taskId !== '' ? $taskId : null,
            'correlationKey' => $uploadId ?? ($taskId !== '' ? $taskId : null),
            'batchId' => $batchId,
        ];

        return $row;
    }

    /**
     * @brief Homogenous public OPS type for encrypt rows (E5.5.4).
     * @param string $type Type from upstream row (may be legacy upload_encrypt).
     * @return string Public list type.
     * @date 2026-11-27
     * @author Stephane H.
     */
    private static function publicFileEncryptOpsType(string $type): string
    {
        if ($type === UploadEncryptJobService::TYPE
            || $type === UploadEncryptJobService::TYPE_FILE_ENCRYPT
            || $type === '') {
            return UploadEncryptJobService::TYPE_FILE_ENCRYPT;
        }

        return $type;
    }

    /**
     * @brief Ensure chunk_upload rows expose a consistent OPS payload (E5.4).
     * @param array<string, mixed> $row Chunk upload task.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function normalizeChunkUpload(array $row): array
    {
        $uploadId = (string) ($row['taskId'] ?? '');
        /** @var array<string, mixed> $payload */
        $payload = \is_array($row['payload'] ?? null) ? $row['payload'] : [];
        $payload['uploadId'] = $payload['uploadId'] ?? ($uploadId !== '' ? $uploadId : null);
        $payload['correlationKey'] = $payload['correlationKey'] ?? ($uploadId !== '' ? $uploadId : null);
        $row['payload'] = $payload;
        $row['progressKnown'] = (bool) ($row['progressKnown'] ?? true);

        return $row;
    }

    /**
     * @brief Map a download archive row to an OPS task, or null when expired.
     * @param DownloadArchive $archive Archive entity.
     * @return array<string, mixed>|null
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function fromArchive(DownloadArchive $archive): ?array
    {
        $rawStatus = $archive->getStatus();
        if ($rawStatus === DownloadArchive::STATUS_EXPIRED) {
            return null;
        }
        $status = match ($rawStatus) {
            DownloadArchive::STATUS_PREPARING => 'running',
            DownloadArchive::STATUS_READY => 'done',
            DownloadArchive::STATUS_FAILED => 'failed',
            default => 'failed',
        };
        if ($status !== 'running' && !$this->isArchiveWithinOpsRetention($archive, $status)) {
            return null;
        }
        $total = $archive->getTotalBytes();
        $done = $archive->getPreparedBytes();
        $percent = $total > 0 ? (int) min(100, floor(($done / $total) * 100)) : 0;
        $public = $this->downloadArchiveService->toPublicArray($archive);

        return [
            'taskId' => $archive->getToken(),
            'type' => 'archive_prepare',
            'status' => $status,
            'label' => $archive->getFileName(),
            'phaseKey' => $status === 'running' ? 'files.ops.phase.archive' : null,
            'doneBytes' => $done,
            'totalBytes' => $total,
            'percent' => $percent,
            'progressKnown' => true,
            'cancelSupported' => $status === 'running',
            'modalKey' => 'files_archive',
            'errorKey' => $archive->getErrorCode(),
            'notified' => $status !== 'running',
            'createdAt' => $archive->getCreatedAt()->getTimestamp(),
            'updatedAt' => $archive->getCreatedAt()->getTimestamp(),
            'finishedAt' => $status === 'running' ? null : $this->archiveOpsFinishedTimestamp($archive, $status),
            'payload' => [
                'archiveToken' => $archive->getToken(),
                'archiveStatus' => $rawStatus,
                'fileName' => $public['fileName'],
            ],
        ];
    }

    /**
     * @brief Whether a terminal archive row stays visible in the operations center (24h after end).
     * @param DownloadArchive $archive Archive entity.
     * @param string $opsStatus Mapped OPS status.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function isArchiveWithinOpsRetention(DownloadArchive $archive, string $opsStatus): bool
    {
        $endTs = $this->archiveOpsFinishedTimestamp($archive, $opsStatus);

        return OpsRetention::isWithinTerminalRetention($endTs);
    }

    /**
     * @brief Effective OPS finish instant for an archive row.
     * @param DownloadArchive $archive Archive entity.
     * @param string $opsStatus Mapped OPS status.
     * @return int Unix timestamp.
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function archiveOpsFinishedTimestamp(DownloadArchive $archive, string $opsStatus): int
    {
        if ($opsStatus === 'done') {
            $ready = $archive->getReadyAt();

            return $ready instanceof \DateTimeImmutable ? $ready->getTimestamp() : $archive->getCreatedAt()->getTimestamp();
        }

        return $archive->getCreatedAt()->getTimestamp();
    }
}
