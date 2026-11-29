<?php

declare(strict_types=1);

namespace App\Service\File;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @brief Global and per-owner purge of expired Famille B operation metadata (cron + opportunistic).
 * @date 2026-11-27
 * @author Stephane H.
 */
final class OperationsExpiredPurgeService
{
    public const OWNER_PURGE_THROTTLE_SECONDS = 300;

    public function __construct(
        private readonly UploadEncryptJobService $uploadEncryptJobService,
        private readonly ZipExtractService $zipExtractService,
        private readonly ChunkedUploadService $chunkedUploadService,
        private readonly ChunkUploadOpsService $chunkUploadOpsService,
        #[Autowire(service: 'monolog.logger.upload')]
        private readonly LoggerInterface $uploadLogger,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * @brief Throttled per-owner purge for HTTP list (no global scan).
     * @param int $ownerUserId Storage owner id.
     * @return array<string, int|string> Counters; skipped throttle|lock when applicable.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function purgeExpiredForOwnerOpportunistic(int $ownerUserId): array
    {
        if ($ownerUserId < 1) {
            return $this->emptyOwnerSummary();
        }
        if (!$this->shouldRunOwnerPurge($ownerUserId)) {
            return $this->emptyOwnerSummary(['skipped' => 'throttle']);
        }
        $lockHandle = $this->acquireOwnerLock($ownerUserId);
        if ($lockHandle === null) {
            return $this->emptyOwnerSummary(['skipped' => 'lock']);
        }
        try {
            if (!$this->shouldRunOwnerPurge($ownerUserId)) {
                return $this->emptyOwnerSummary(['skipped' => 'throttle']);
            }
            $summary = $this->purgeExpiredForOwner($ownerUserId);
            $this->markOwnerPurgeRan($ownerUserId);
            $this->uploadLogger->info('upload.ops.purge_expired_owner', array_merge(
                $summary,
                ['owner_user_id' => $ownerUserId],
            ));

            return $summary;
        } catch (\Throwable $e) {
            $this->uploadLogger->warning('upload.ops.purge_expired_owner_error', [
                'owner_user_id' => $ownerUserId,
                'message' => $e->getMessage(),
            ]);

            return $this->emptyOwnerSummary(['errors' => 1]);
        } finally {
            $this->releaseOwnerLock($lockHandle);
        }
    }

    /**
     * @brief Purge every expired OPS metadata store without touching SharedFile rows.
     * @return array<string, int>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function purgeAllExpired(): array
    {
        $encrypt = $this->uploadEncryptJobService->purgeExpiredGlobally();
        $extract = $this->zipExtractService->purgeExpiredGlobally();
        $chunks = $this->chunkedUploadService->purgeExpiredGlobally();
        $snapshots = $this->chunkUploadOpsService->purgeExpiredGlobally();

        $summary = [
            'encrypt_removed' => $encrypt['removed'],
            'encrypt_errors' => $encrypt['errors'],
            'extract_removed' => $extract['removed'],
            'extract_errors' => $extract['errors'],
            'chunk_removed' => $chunks['removed'],
            'chunk_errors' => $chunks['errors'],
            'snapshot_removed' => $snapshots['removed'],
            'snapshot_errors' => $snapshots['errors'],
            'owners_touched' => max(
                $encrypt['owners'],
                $extract['owners'],
                $chunks['owners'],
                $snapshots['owners'],
            ),
        ];
        $summary['total_removed'] = $summary['encrypt_removed']
            + $summary['extract_removed']
            + $summary['chunk_removed']
            + $summary['snapshot_removed'];
        $summary['total_errors'] = $summary['encrypt_errors']
            + $summary['extract_errors']
            + $summary['chunk_errors']
            + $summary['snapshot_errors'];

        $this->uploadLogger->info('upload.ops.purge_expired', $summary);

        return $summary;
    }

    /**
     * @brief Purge expired metadata for one owner across OPS stores.
     * @param int $ownerUserId Owner id.
     * @return array<string, int>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function purgeExpiredForOwner(int $ownerUserId): array
    {
        $encrypt = $this->uploadEncryptJobService->purgeExpiredForOwner($ownerUserId);
        $extract = $this->zipExtractService->purgeExpiredForOwner($ownerUserId);
        $chunks = $this->chunkedUploadService->purgeExpiredForOwner($ownerUserId);
        $snapshots = $this->chunkUploadOpsService->purgeExpiredForOwner($ownerUserId);

        $summary = [
            'encrypt_removed' => $encrypt['removed'],
            'encrypt_errors' => $encrypt['errors'],
            'extract_removed' => $extract['removed'],
            'extract_errors' => $extract['errors'],
            'chunk_removed' => $chunks['removed'],
            'chunk_errors' => $chunks['errors'],
            'snapshot_removed' => $snapshots['removed'],
            'snapshot_errors' => $snapshots['errors'],
        ];
        $summary['total_removed'] = $summary['encrypt_removed']
            + $summary['extract_removed']
            + $summary['chunk_removed']
            + $summary['snapshot_removed'];
        $summary['total_errors'] = $summary['encrypt_errors']
            + $summary['extract_errors']
            + $summary['chunk_errors']
            + $summary['snapshot_errors'];

        return $summary;
    }

    /**
     * @param int $ownerUserId Owner id.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function shouldRunOwnerPurge(int $ownerUserId): bool
    {
        $stamp = $this->ownerThrottleStampPath($ownerUserId);
        if (!is_file($stamp)) {
            return true;
        }
        $mtime = @filemtime($stamp);

        return $mtime === false || (time() - $mtime) >= self::OWNER_PURGE_THROTTLE_SECONDS;
    }

    /**
     * @param int $ownerUserId Owner id.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function markOwnerPurgeRan(int $ownerUserId): void
    {
        $dir = $this->purgeCacheDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $stamp = $this->ownerThrottleStampPath($ownerUserId);
        @touch($stamp);
    }

    /**
     * @param int $ownerUserId Owner id.
     * @return resource|null
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function acquireOwnerLock(int $ownerUserId)
    {
        $dir = $this->purgeCacheDir().'/locks';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $path = $dir.'/owner-'.$ownerUserId.'.lock';
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, \LOCK_EX | \LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * @param resource $handle Lock file handle.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function releaseOwnerLock($handle): void
    {
        flock($handle, \LOCK_UN);
        fclose($handle);
    }

    /**
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function purgeCacheDir(): string
    {
        return $this->projectDir.'/var/cache/ops-purge-throttle';
    }

    /**
     * @param int $ownerUserId Owner id.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function ownerThrottleStampPath(int $ownerUserId): string
    {
        return $this->purgeCacheDir().'/'.$ownerUserId.'.stamp';
    }

    /**
     * @param array<string, int|string> $extra Optional skipped key.
     * @return array<string, int|string>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function emptyOwnerSummary(array $extra = []): array
    {
        $base = [
            'encrypt_removed' => 0,
            'encrypt_errors' => 0,
            'extract_removed' => 0,
            'extract_errors' => 0,
            'chunk_removed' => 0,
            'chunk_errors' => 0,
            'snapshot_removed' => 0,
            'snapshot_errors' => 0,
            'total_removed' => 0,
            'total_errors' => 0,
        ];

        return array_merge($base, $extra);
    }
}