<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * @brief Shared retention windows and visibility rules for Famille B operation metadata.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class OpsRetention
{
    /** @brief Retention after terminal status (done, failed, cancelled). */
    public const TERMINAL_SECONDS = 86400;

    /** @brief Abandoned running chunk / encrypt / extract session safety window. */
    public const RUNNING_SESSION_SECONDS = 86400;

    /**
     * @brief Whether an OPS status counts as actively in progress.
     * @param string $status OPS status string.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    public static function isActiveOpsStatus(string $status): bool
    {
        return $status === 'running' || $status === 'pending' || $status === 'cancelling';
    }

    /**
     * @brief Whether an OPS status is a terminal historical row.
     * @param string $status OPS status string.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    public static function isTerminalOpsStatus(string $status): bool
    {
        return \in_array($status, ['done', 'failed', 'cancelled'], true);
    }

    /**
     * @brief Whether a task should appear in GET /files/operations (logical expiration).
     * @param array<string, mixed> $task Public OPS task payload.
     * @param int|null $now Reference timestamp (tests).
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    public static function isOpsTaskVisible(array $task, ?int $now = null): bool
    {
        $now = $now ?? time();
        $status = (string) ($task['status'] ?? '');
        if (self::isActiveOpsStatus($status)) {
            return true;
        }
        if (!self::isTerminalOpsStatus($status)) {
            return false;
        }
        $end = self::resolveTerminalEndTimestamp($task);
        if ($end <= 0) {
            return true;
        }

        return self::isWithinTerminalRetention($end, $now);
    }

    /**
     * @brief Whether a terminal end instant is still inside the 24h OPS window.
     * @param int $endTimestamp Unix end of retention clock (finishedAt or fallback).
     * @param int|null $now Reference timestamp.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    public static function isWithinTerminalRetention(int $endTimestamp, ?int $now = null): bool
    {
        $now = $now ?? time();
        if ($endTimestamp <= 0) {
            return true;
        }

        return ($now - $endTimestamp) <= self::TERMINAL_SECONDS;
    }

    /**
     * @brief Resolve when a terminal task ended for retention (finishedAt preferred).
     * @param array<string, mixed> $task Public OPS task payload.
     * @return int Unix timestamp or 0 when unknown.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public static function resolveTerminalEndTimestamp(array $task): int
    {
        $finished = $task['finishedAt'] ?? null;
        if (\is_int($finished) && $finished > 0) {
            return $finished;
        }
        if (\is_numeric($finished) && (int) $finished > 0) {
            return (int) $finished;
        }
        $updated = (int) ($task['updatedAt'] ?? 0);
        if ($updated > 0) {
            return $updated;
        }

        return (int) ($task['createdAt'] ?? 0);
    }
}