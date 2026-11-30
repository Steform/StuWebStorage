<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * @brief Inter-type dedup between chunk_upload and encrypt ops (E5.4 rule A1, E5.5.3 file_encrypt).
 * @date 2026-11-27
 * @author Stephane H.
 */
final class OperationsChunkEncryptDedup
{
    /**
     * @brief Remove encrypt rows correlated to a non-done chunk_upload for the same upload_id.
     * @param list<array<string, mixed>> $tasks OPS tasks before global sort.
     * @return list<array<string, mixed>>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public static function filter(array $tasks): array
    {
        $suppressEncrypt = [];
        foreach ($tasks as $task) {
            if (($task['type'] ?? '') !== ChunkUploadOpsService::TYPE) {
                continue;
            }
            $uploadId = (string) ($task['taskId'] ?? '');
            if ($uploadId === '' || !preg_match('/^[a-f0-9]{32}$/', $uploadId)) {
                continue;
            }
            $status = (string) ($task['status'] ?? '');
            if ($status === 'pending' || $status === 'running') {
                $suppressEncrypt[$uploadId] = true;
                continue;
            }
            if ($status === ChunkUploadOpsService::STATUS_FAILED
                || $status === ChunkUploadOpsService::STATUS_CANCELLED) {
                $suppressEncrypt[$uploadId] = true;
            }
        }
        if ($suppressEncrypt === []) {
            return $tasks;
        }
        $out = [];
        foreach ($tasks as $task) {
            if (!self::isEncryptOpsType((string) ($task['type'] ?? ''))) {
                $out[] = $task;
                continue;
            }
            $uploadId = self::encryptCorrelationUploadId($task);
            if ($uploadId !== null && isset($suppressEncrypt[$uploadId])) {
                continue;
            }
            $out[] = $task;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $encryptTask Encrypt OPS row.
     * @return string|null
     * @date 2026-11-27
     * @author Stephane H.
     */
    private static function encryptCorrelationUploadId(array $encryptTask): ?string
    {
        $fromPayload = $encryptTask['payload']['uploadId'] ?? null;
        if (\is_string($fromPayload) && preg_match('/^[a-f0-9]{32}$/', $fromPayload)) {
            return $fromPayload;
        }
        $legacy = $encryptTask['uploadId'] ?? null;
        if (\is_string($legacy) && preg_match('/^[a-f0-9]{32}$/', $legacy)) {
            return $legacy;
        }

        return null;
    }

    /**
     * @brief Whether an OPS row type is an encrypt job eligible for A1 suppression.
     * @param string $type Public OPS type string.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    private static function isEncryptOpsType(string $type): bool
    {
        return $type === UploadEncryptJobService::TYPE
            || $type === UploadEncryptJobService::TYPE_FILE_ENCRYPT;
    }
}