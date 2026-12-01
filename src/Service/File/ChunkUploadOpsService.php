<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Service\Infrastructure\RuntimePermissionFailure;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @brief Terminal chunk_upload OPS snapshots (var/ops/chunk_upload).
 * @date 2026-11-27
 * @author Stephane H.
 */
final class ChunkUploadOpsService
{
    public const TYPE = 'chunk_upload';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    private const META_SUFFIX = '.json';

    public function __construct(
        private readonly string $projectDir,
        private readonly ChunkedUploadService $chunkedUploadService,
        #[Autowire(service: 'monolog.logger.upload')]
        private readonly LoggerInterface $uploadLogger,
        private readonly ?UploadBatchService $uploadBatchService = null,
    ) {
    }

    /**
     * @brief Active chunk sessions plus terminal snapshots (deduplicated by upload_id).
     * @param int $ownerUserId Owner id.
     * @return list<array<string, mixed>>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public const ERROR_KEY_DEFAULT_FAILED = 'chunk_upload.failed';

    public const ERROR_KEY_DEFAULT_CANCELLED = 'chunk_upload.cancelled';

    public const ERROR_KEY_SESSION_EXPIRED = 'chunk_upload.session_expired';

    public const ERROR_KEY_SUPERSEDED = 'chunk_upload.superseded';

    public function listUploadOpsForOwner(int $ownerUserId): array
    {
        $terminal = $this->listForOwner($ownerUserId);
        $terminalIds = [];
        foreach ($terminal as $row) {
            $terminalIds[(string) ($row['taskId'] ?? '')] = true;
        }
        $active = $this->chunkedUploadService->listActiveOpsForOwner($ownerUserId);
        $tasks = [];
        foreach ($active as $row) {
            $id = (string) ($row['taskId'] ?? '');
            if ($id !== '' && !isset($terminalIds[$id])) {
                $tasks[] = $row;
            }
        }
        foreach ($terminal as $row) {
            $tasks[] = $row;
        }
        usort(
            $tasks,
            static fn (array $a, array $b): int => ((int) ($b['updatedAt'] ?? 0)) <=> ((int) ($a['updatedAt'] ?? 0)),
        );

        return $tasks;
    }

    /**
     * @brief Persist a terminal snapshot for one upload session.
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload session id (32 hex).
     * @param string $status One of STATUS_DONE, STATUS_FAILED, STATUS_CANCELLED.
     * @param array<string, mixed> $context label, expected_bytes, received_bytes, encrypt_task_id?, error_key?, created_at?, folder_id?
     * @return array<string, mixed> Public OPS task payload.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function writeTerminalSnapshot(int $ownerUserId, string $uploadId, string $status, array $context = []): array
    {
        return $this->commitTerminalSnapshot($ownerUserId, $uploadId, $status, $context);
    }

    /**
     * @brief Commit chunk_upload from active session to done (finalize orchestration calls this in E5.5).
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload session id.
     * @param array<string, mixed> $context Optional override fields for snapshot.
     * @param bool $closeSession When true, remove var/chunk_upload session after snapshot.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function transitionActiveToDone(
        int $ownerUserId,
        string $uploadId,
        array $context = [],
        bool $closeSession = false,
    ): array {
        return $this->transitionFromActive($ownerUserId, $uploadId, self::STATUS_DONE, $context, $closeSession);
    }

    /**
     * @brief Commit chunk_upload from active session to failed.
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload session id.
     * @param array<string, mixed> $context error_key?, label?, bytes?, folder_id?
     * @param bool $closeSession When true, remove session files after snapshot.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function transitionActiveToFailed(
        int $ownerUserId,
        string $uploadId,
        array $context = [],
        bool $closeSession = true,
    ): array {
        return $this->transitionFromActive($ownerUserId, $uploadId, self::STATUS_FAILED, $context, $closeSession);
    }

    /**
     * @brief Commit chunk_upload from active session to cancelled (explicit abort or supersede).
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload session id.
     * @param array<string, mixed> $context error_key?, label?, bytes?, folder_id?
     * @param bool $closeSession When true, remove session files after snapshot.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function transitionActiveToCancelled(
        int $ownerUserId,
        string $uploadId,
        array $context = [],
        bool $closeSession = true,
    ): array {
        return $this->transitionFromActive($ownerUserId, $uploadId, self::STATUS_CANCELLED, $context, $closeSession);
    }

    /**
     * @brief Whether a terminal snapshot already exists for one upload_id.
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload session id.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function hasTerminalSnapshot(int $ownerUserId, string $uploadId): bool
    {
        $existing = $this->loadSnapshot($ownerUserId, $uploadId);

        return $existing !== null && $this->isTerminalStatus((string) ($existing['status'] ?? ''));
    }

    /**
     * @brief Snapshot abandoned sessions as cancelled, then remove session files (E4 running TTL).
     * @param int $ownerUserId Owner id.
     * @return array{removed: int, errors: int}
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function purgeExpiredActiveSessionsForOwner(int $ownerUserId): array
    {
        $dir = $this->chunkSessionBaseDir($ownerUserId);
        if (!is_dir($dir)) {
            return ['removed' => 0, 'errors' => 0];
        }
        $removed = 0;
        $errors = 0;
        $now = time();
        foreach (glob($dir.'/*.json') ?: [] as $metaFile) {
            $raw = @file_get_contents($metaFile);
            if (!is_string($raw)) {
                continue;
            }
            try {
                /** @var array<string, mixed> $meta */
                $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                ++$errors;
                continue;
            }
            $created = (int) ($meta['created_at'] ?? 0);
            if ($created < 1 || ($now - $created) <= OpsRetention::RUNNING_SESSION_SECONDS) {
                continue;
            }
            $uploadId = basename($metaFile, self::META_SUFFIX);
            if (!$this->isValidUploadId($uploadId)) {
                continue;
            }
            if ((int) ($meta['owner_user_id'] ?? 0) !== $ownerUserId) {
                continue;
            }
            try {
                $this->transitionActiveToCancelled(
                    $ownerUserId,
                    $uploadId,
                    [
                        'error_key' => self::ERROR_KEY_SESSION_EXPIRED,
                        'label' => (string) ($meta['display_name'] ?? 'upload'),
                        'expected_bytes' => (int) ($meta['expected_bytes'] ?? 0),
                        'received_bytes' => (int) ($meta['received_bytes'] ?? 0),
                        'folder_id' => (int) ($meta['folder_retain_id'] ?? 0),
                        'created_at' => $created,
                    ],
                    true,
                );
                ++$removed;
            } catch (\Throwable $e) {
                ++$errors;
                $this->uploadLogger->warning('upload.ops.lifecycle.abandon_purge_failed', [
                    'owner_user_id' => $ownerUserId,
                    'upload_id' => $uploadId,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return ['removed' => $removed, 'errors' => $errors];
    }

    /**
     * @brief Purge abandoned chunk sessions for every owner directory.
     * @return array{removed: int, errors: int, owners: int}
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function purgeExpiredActiveSessionsGlobally(): array
    {
        $removed = 0;
        $errors = 0;
        $owners = 0;
        $root = $this->projectDir.'/var/chunk_upload';
        if (!is_dir($root)) {
            return ['removed' => 0, 'errors' => 0, 'owners' => 0];
        }
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || !ctype_digit($entry)) {
                continue;
            }
            ++$owners;
            $chunk = $this->purgeExpiredActiveSessionsForOwner((int) $entry);
            $removed += $chunk['removed'];
            $errors += $chunk['errors'];
        }

        return ['removed' => $removed, 'errors' => $errors, 'owners' => $owners];
    }

    /**
     * @brief Load one snapshot raw array or null.
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload session id.
     * @return array<string, mixed>|null
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function loadSnapshot(int $ownerUserId, string $uploadId): ?array
    {
        if (!$this->isValidUploadId($uploadId)) {
            return null;
        }
        $path = $this->snapshotPath($ownerUserId, $uploadId);
        if (!is_readable($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            return null;
        }
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            return $decoded;
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * @brief List terminal upload snapshots as OPS tasks for one owner.
     * @param int $ownerUserId Owner id.
     * @return list<array<string, mixed>>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function listForOwner(int $ownerUserId): array
    {
        $this->purgeExpiredForOwner($ownerUserId);
        $dir = $this->snapshotBaseDir($ownerUserId);
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (glob($dir.'/*'.self::META_SUFFIX) ?: [] as $metaFile) {
            $raw = @file_get_contents($metaFile);
            if (!is_string($raw)) {
                continue;
            }
            try {
                /** @var array<string, mixed> $meta */
                $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }
            $uploadId = basename($metaFile, self::META_SUFFIX);
            if ((int) ($meta['owner_user_id'] ?? $ownerUserId) !== $ownerUserId) {
                continue;
            }
            $out[] = $this->toOperationArray($uploadId, $meta);
        }
        usort(
            $out,
            static fn (array $a, array $b): int => ((int) ($b['updatedAt'] ?? 0)) <=> ((int) ($a['updatedAt'] ?? 0)),
        );

        return $out;
    }

    /**
     * @brief Map snapshot meta to the public OPS task contract.
     * @param string $uploadId Upload session id.
     * @param array<string, mixed> $meta Snapshot meta.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function toOperationArray(string $uploadId, array $meta): array
    {
        $status = (string) ($meta['status'] ?? self::STATUS_DONE);
        if (!\in_array($status, [self::STATUS_DONE, self::STATUS_FAILED, self::STATUS_CANCELLED], true)) {
            $status = self::STATUS_FAILED;
        }
        $total = (int) ($meta['expected_bytes'] ?? 0);
        $done = (int) ($meta['received_bytes'] ?? 0);
        $percent = $total > 0 ? (int) min(100, floor(($done / $total) * 100)) : 0;
        $label = trim((string) ($meta['label'] ?? ''));
        if ($label === '') {
            $label = 'upload';
        }
        $finishedAt = (int) ($meta['finished_at'] ?? 0);
        $encryptTaskId = $meta['encrypt_task_id'] ?? null;

        return [
            'taskId' => $uploadId,
            'type' => self::TYPE,
            'status' => $status,
            'label' => $label,
            'phaseKey' => $status === self::STATUS_DONE ? 'files.ops.phase.upload' : null,
            'doneBytes' => $done,
            'totalBytes' => $total,
            'percent' => $percent,
            'progressKnown' => true,
            'cancelSupported' => false,
            'modalKey' => 'files_upload',
            'errorKey' => $status === self::STATUS_DONE ? null : (string) ($meta['error_key'] ?? ''),
            'notified' => true,
            'createdAt' => (int) ($meta['created_at'] ?? 0),
            'updatedAt' => (int) ($meta['updated_at'] ?? $finishedAt),
            'finishedAt' => $finishedAt > 0 ? $finishedAt : null,
            'payload' => [
                'uploadId' => $uploadId,
                'encryptTaskId' => \is_string($encryptTaskId) ? $encryptTaskId : null,
                'folderRetainId' => (int) ($meta['folder_id'] ?? 0),
                'correlationKey' => $uploadId,
                'batchId' => self::normalizedBatchId($meta['batch_id'] ?? null),
            ],
        ];
    }

    /**
     * @brief Keep a batch id only when it is 32 hex characters.
     * @param mixed $batchId Raw snapshot value.
     * @return string|null
     * @date 2026-11-30
     * @author Stephane H.
     */
    private static function normalizedBatchId(mixed $batchId): ?string
    {
        if (!\is_string($batchId) || !preg_match('/^[a-f0-9]{32}$/', $batchId)) {
            return null;
        }

        return $batchId;
    }

    /**
     * @brief Purge expired terminal upload snapshots for one owner.
     * @param int $ownerUserId Owner id.
     * @return array{removed: int, errors: int}
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function purgeExpiredForOwner(int $ownerUserId): array
    {
        $dir = $this->snapshotBaseDir($ownerUserId);
        if (!is_dir($dir)) {
            return ['removed' => 0, 'errors' => 0];
        }
        $removed = 0;
        $errors = 0;
        $now = time();
        foreach (glob($dir.'/*'.self::META_SUFFIX) ?: [] as $metaFile) {
            try {
                if (!$this->shouldPurgeSnapshotFile($metaFile, $now)) {
                    continue;
                }
                if (@unlink($metaFile)) {
                    ++$removed;
                } else {
                    ++$errors;
                }
            } catch (\Throwable $e) {
                ++$errors;
                $this->uploadLogger->warning('upload.ops.snapshot.purge_error', [
                    'owner_user_id' => $ownerUserId,
                    'path' => $metaFile,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return ['removed' => $removed, 'errors' => $errors];
    }

    /**
     * @brief Drop every terminal chunk_upload snapshot listed in the operations center.
     * @param int $ownerUserId Owner id.
     * @return int Number of files removed.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function purgeAllListableSnapshotsForOwner(int $ownerUserId): int
    {
        $dir = $this->snapshotBaseDir($ownerUserId);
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
     * @brief Purge expired snapshots for every owner directory.
     * @return array{removed: int, errors: int, owners: int}
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function purgeExpiredGlobally(): array
    {
        $removed = 0;
        $errors = 0;
        $owners = 0;
        foreach ($this->discoverOwnerIds() as $ownerUserId) {
            ++$owners;
            $chunk = $this->purgeExpiredForOwner($ownerUserId);
            $removed += $chunk['removed'];
            $errors += $chunk['errors'];
        }

        return ['removed' => $removed, 'errors' => $errors, 'owners' => $owners];
    }

    /**
     * @brief Whether a snapshot JSON file is past terminal retention.
     * @param string $metaFile Absolute path.
     * @param int $now Reference unix time.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function shouldPurgeSnapshotFile(string $metaFile, int $now): bool
    {
        $raw = @file_get_contents($metaFile);
        if (!is_string($raw)) {
            return false;
        }
        try {
            /** @var array<string, mixed> $meta */
            $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        $status = (string) ($meta['status'] ?? $meta['ops_status'] ?? '');
        if (!\in_array($status, [self::STATUS_DONE, self::STATUS_FAILED, self::STATUS_CANCELLED], true)) {
            return false;
        }
        $finished = (int) ($meta['finished_at'] ?? $meta['ops_finished_at'] ?? 0);
        if ($finished < 1) {
            return false;
        }

        return ($now - $finished) > OpsRetention::TERMINAL_SECONDS;
    }

    /**
     * @param string $uploadId Upload id.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function assertValidUploadId(string $uploadId): void
    {
        if (!$this->isValidUploadId($uploadId)) {
            throw new \InvalidArgumentException('chunk_upload.snapshot.invalid_upload_id');
        }
    }

    /**
     * @param string $uploadId Upload id.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function isValidUploadId(string $uploadId): bool
    {
        return $uploadId !== '' && (bool) preg_match('/^[a-f0-9]{32}$/', $uploadId);
    }

    /**
     * @brief Base directory for upload snapshots.
     * @param int $ownerUserId Owner id.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function snapshotBaseDir(int $ownerUserId): string
    {
        return $this->projectDir.'/var/ops/chunk_upload/'.$ownerUserId;
    }

    /**
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload id.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function snapshotPath(int $ownerUserId, string $uploadId): string
    {
        return $this->snapshotBaseDir($ownerUserId).'/'.$uploadId.self::META_SUFFIX;
    }

    /**
     * @return list<int>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function discoverOwnerIds(): array
    {
        $root = $this->projectDir.'/var/ops/chunk_upload';
        if (!is_dir($root)) {
            return [];
        }
        $ids = [];
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (ctype_digit($entry)) {
                $ids[] = (int) $entry;
            }
        }

        return $ids;
    }

    /**
     * @brief Active session to terminal snapshot with idempotent commit.
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload id.
     * @param string $terminalStatus Terminal status.
     * @param array<string, mixed> $context Context overrides.
     * @param bool $closeSession Remove chunk session when true.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function transitionFromActive(
        int $ownerUserId,
        string $uploadId,
        string $terminalStatus,
        array $context,
        bool $closeSession,
    ): array {
        $this->assertValidUploadId($uploadId);
        if (!$this->isTerminalStatus($terminalStatus)) {
            throw new \InvalidArgumentException('chunk_upload.lifecycle.invalid_status');
        }

        $existing = $this->loadSnapshot($ownerUserId, $uploadId);
        if ($existing !== null && $this->isTerminalStatus((string) ($existing['status'] ?? ''))) {
            if ((string) ($existing['status'] ?? '') !== $terminalStatus) {
                $this->uploadLogger->warning('upload.ops.lifecycle.terminal_immutable', [
                    'owner_user_id' => $ownerUserId,
                    'upload_id' => $uploadId,
                    'existing_status' => (string) ($existing['status'] ?? ''),
                    'requested_status' => $terminalStatus,
                ]);
            }

            return $this->toOperationArray($uploadId, $existing);
        }

        $sessionMeta = $this->chunkedUploadService->loadSessionMeta($ownerUserId, $uploadId);
        $merged = $this->mergeSessionContext($ownerUserId, $sessionMeta, $context, $terminalStatus);
        $task = $this->commitTerminalSnapshot($ownerUserId, $uploadId, $terminalStatus, $merged);

        if ($closeSession && $sessionMeta !== null) {
            $this->chunkedUploadService->abortSession($ownerUserId, $uploadId);
        }

        return $task;
    }

    /**
     * @param int $ownerUserId Owner id.
     * @param array<string, mixed>|null $sessionMeta Live session meta.
     * @param array<string, mixed> $context Caller context.
     * @param string $terminalStatus Target terminal status.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function mergeSessionContext(
        int $ownerUserId,
        ?array $sessionMeta,
        array $context,
        string $terminalStatus,
    ): array {
        if ($sessionMeta !== null) {
            if ((int) ($sessionMeta['owner_user_id'] ?? 0) !== $ownerUserId) {
                throw new \InvalidArgumentException('chunk_upload.lifecycle.owner_mismatch');
            }
            if (!isset($context['label'])) {
                $context['label'] = (string) ($sessionMeta['display_name'] ?? 'upload');
            }
            if (!isset($context['expected_bytes'])) {
                $context['expected_bytes'] = (int) ($sessionMeta['expected_bytes'] ?? 0);
            }
            if (!isset($context['received_bytes'])) {
                $context['received_bytes'] = (int) ($sessionMeta['received_bytes'] ?? 0);
            }
            if (!isset($context['folder_id'])) {
                $context['folder_id'] = (int) ($sessionMeta['folder_retain_id'] ?? 0);
            }
            if (!isset($context['created_at'])) {
                $context['created_at'] = (int) ($sessionMeta['created_at'] ?? time());
            }
            if (!isset($context['batch_id']) && isset($sessionMeta['batch_id'])) {
                $context['batch_id'] = $sessionMeta['batch_id'];
            }
        }

        if ($terminalStatus === self::STATUS_FAILED && !isset($context['error_key'])) {
            $context['error_key'] = self::ERROR_KEY_DEFAULT_FAILED;
        }
        if ($terminalStatus === self::STATUS_CANCELLED && !isset($context['error_key'])) {
            $context['error_key'] = self::ERROR_KEY_DEFAULT_CANCELLED;
        }

        if ($sessionMeta === null
            && !isset($context['label'], $context['expected_bytes'], $context['received_bytes'])) {
            throw new \InvalidArgumentException('chunk_upload.lifecycle.missing_context');
        }

        return $context;
    }

    /**
     * @brief Idempotent, locked terminal snapshot write (atomic rename when creating).
     * @param int $ownerUserId Owner id.
     * @param string $uploadId Upload id.
     * @param string $status Terminal status.
     * @param array<string, mixed> $context Snapshot fields.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function commitTerminalSnapshot(int $ownerUserId, string $uploadId, string $status, array $context): array
    {
        $this->assertValidUploadId($uploadId);
        if (!$this->isTerminalStatus($status)) {
            throw new \InvalidArgumentException('chunk_upload.snapshot.invalid_status');
        }

        $dir = $this->snapshotBaseDir($ownerUserId);
        RuntimePermissionFailure::ensureWritableDirectory($dir);
        $path = $this->snapshotPath($ownerUserId, $uploadId);

        $existing = $this->readSnapshotUnderLock($path);
        if ($existing !== null && $this->isTerminalStatus((string) ($existing['status'] ?? ''))) {
            if ((string) ($existing['status'] ?? '') !== $status) {
                $this->uploadLogger->warning('upload.ops.snapshot.immutable', [
                    'owner_user_id' => $ownerUserId,
                    'upload_id' => $uploadId,
                    'existing_status' => (string) ($existing['status'] ?? ''),
                    'requested_status' => $status,
                ]);
            }

            return $this->toOperationArray($uploadId, $existing);
        }

        $now = time();
        $finishedAt = (int) ($context['finished_at'] ?? $now);
        $createdAt = (int) ($context['created_at'] ?? $finishedAt);
        $expected = (int) ($context['expected_bytes'] ?? 0);
        $received = (int) ($context['received_bytes'] ?? 0);
        $label = trim((string) ($context['label'] ?? ''));
        if ($label === '') {
            $label = 'upload';
        }
        $errorKey = $status === self::STATUS_DONE ? '' : trim((string) ($context['error_key'] ?? ''));

        $snapshot = [
            'upload_id' => $uploadId,
            'owner_user_id' => $ownerUserId,
            'type' => self::TYPE,
            'status' => $status,
            'label' => $label,
            'expected_bytes' => $expected,
            'received_bytes' => $received,
            'encrypt_task_id' => $context['encrypt_task_id'] ?? null,
            'error_key' => $status === self::STATUS_DONE ? null : ($errorKey !== '' ? $errorKey : null),
            'folder_id' => (int) ($context['folder_id'] ?? 0),
            'created_at' => $createdAt,
            'updated_at' => $now,
            'finished_at' => $finishedAt,
            'batch_id' => self::normalizedBatchId($context['batch_id'] ?? null),
        ];
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);

        if (!$this->writeSnapshotAtomic($path, $encoded)) {
            throw new \RuntimeException(RuntimePermissionFailure::EXCEPTION);
        }

        $batchId = self::normalizedBatchId($context['batch_id'] ?? null);
        if ($batchId !== null) {
            $this->uploadBatchService?->noteChunkTerminal(
                $ownerUserId,
                $uploadId,
                $batchId,
                $status,
                $received,
                $status === self::STATUS_DONE ? null : ($errorKey !== '' ? $errorKey : null),
            );
        }

        $this->uploadLogger->info('upload.ops.snapshot.written', [
            'owner_user_id' => $ownerUserId,
            'upload_id' => $uploadId,
            'status' => $status,
            'path' => $path,
        ]);

        return $this->toOperationArray($uploadId, $snapshot);
    }

    /**
     * @param string $absolutePath Snapshot path.
     * @return array<string, mixed>|null
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function readSnapshotUnderLock(string $absolutePath): ?array
    {
        if (!is_file($absolutePath)) {
            return null;
        }
        $handle = @fopen($absolutePath, 'rb');
        if (!\is_resource($handle)) {
            return null;
        }
        try {
            if (!flock($handle, LOCK_SH)) {
                return null;
            }
            $raw = stream_get_contents($handle);
            flock($handle, LOCK_UN);
            if (!\is_string($raw) || $raw === '') {
                return null;
            }
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            return $decoded;
        } catch (\Throwable) {
            return null;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param string $absolutePath Target snapshot path.
     * @param string $encoded Json payload.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function writeSnapshotAtomic(string $absolutePath, string $encoded): bool
    {
        $tmp = $absolutePath.'.tmp.'.bin2hex(random_bytes(4));
        $written = @file_put_contents($tmp, $encoded, LOCK_EX);
        if ($written === false) {
            @unlink($tmp);

            return false;
        }
        if (!@rename($tmp, $absolutePath)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /**
     * @param string $status Status value.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function isTerminalStatus(string $status): bool
    {
        return \in_array($status, [self::STATUS_DONE, self::STATUS_FAILED, self::STATUS_CANCELLED], true);
    }

    /**
     * @param int $ownerUserId Owner id.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function chunkSessionBaseDir(int $ownerUserId): string
    {
        return $this->projectDir.'/var/chunk_upload/'.$ownerUserId;
    }
}