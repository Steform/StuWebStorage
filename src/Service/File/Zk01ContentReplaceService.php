<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\SharedFile;
use App\Service\Infrastructure\RuntimePermissionFailure;
use RuntimeException;

/**
 * @brief Replace ZK01 ciphertext without opening it. The client keeps the file key.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class Zk01ContentReplaceService
{
    /**
     * @brief Wire framing, quota and the project root.
     * @param Zk01Framing $framing Header checks.
     * @param UserStorageQuotaService $userStorageQuotaService Quota.
     * @param string $projectDir Application root.
     * @param int $maxPlainBytes Plaintext cap (text editor).
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(
        private readonly Zk01Framing $framing,
        private readonly UserStorageQuotaService $userStorageQuotaService,
        private readonly string $projectDir,
        private readonly int $maxPlainBytes = 20971520,
    ) {
    }

    /**
     * @brief Write a new ZK01 blob over an owned file and return the plaintext length.
     * @param SharedFile $sharedFile Target row.
     * @param string $cipherBytes Complete ZK01 file.
     * @param int $ownerUserId Owner used for quota.
     * @return int New plaintext size.
     * @throws RuntimeException When the file is not ZK01, the frame is invalid, or quota fails.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function replaceCipher(SharedFile $sharedFile, string $cipherBytes, int $ownerUserId): int
    {
        if (!$sharedFile->isZk01()) {
            throw new RuntimeException(Zk01Framing::EXCEPTION_BLIND);
        }
        if ($cipherBytes === '' || strlen($cipherBytes) < Zk01Framing::HEADER_BYTES) {
            throw new RuntimeException(Zk01Framing::EXCEPTION_INVALID);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'zk01edit_');
        if ($tmp === false) {
            throw new RuntimeException(RuntimePermissionFailure::EXCEPTION);
        }
        if (file_put_contents($tmp, $cipherBytes) === false) {
            @unlink($tmp);
            throw new RuntimeException(RuntimePermissionFailure::EXCEPTION);
        }

        try {
            $plainTotal = $this->framing->assertFile($tmp);
            if ($plainTotal > $this->maxPlainBytes) {
                throw new RuntimeException(SharedFileContentUpdateService::EXCEPTION_TOO_LARGE);
            }
            $deltaBytes = max(0, $plainTotal - $sharedFile->getByteSize());
            if ($deltaBytes > 0) {
                $this->userStorageQuotaService->assertOwnerCanStoreBytes($ownerUserId, $deltaBytes);
            }

            $relativeDir = sprintf('var/shared/%d', $ownerUserId);
            $absoluteDir = $this->projectDir.'/'.$relativeDir;
            RuntimePermissionFailure::ensureWritableDirectory($absoluteDir);
            $destination = $absoluteDir.'/'.bin2hex(random_bytes(16)).'.dat';
            if (!@rename($tmp, $destination)) {
                if (!@copy($tmp, $destination)) {
                    throw new RuntimeException(RuntimePermissionFailure::EXCEPTION);
                }
                @unlink($tmp);
            }
            $tmp = '';
            $previous = $sharedFile->getStoragePath();
            $sharedFile->setStoragePath($destination);
            $sharedFile->setByteSize($plainTotal);
            $sharedFile->setContentCrc32(null);
            $sharedFile->setContentSha256(null);
            $sharedFile->touchUpdatedAt();
            if ($previous !== '' && $previous !== $destination && is_file($previous)) {
                @unlink($previous);
            }

            return $plainTotal;
        } finally {
            if ($tmp !== '' && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
