<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\Folder;
use App\Entity\SharedFile;
use App\Service\Infrastructure\RuntimePermissionFailure;
use App\Service\Share\FolderTreeService;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

/**
 * @brief Store an already encrypted ZK01 upload without starting a server encrypt job.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class Zk01UploadPublisher
{
    /**
     * @brief Build the publisher.
     * @param ChunkedUploadService $chunkedUploadService Chunk sessions.
     * @param EntityManagerInterface $entityManager Persistence.
     * @param Zk01Framing $framing Header and length checks.
     * @param FolderTreeService $folderTreeService Folder lookup.
     * @param FolderPathMaterializerService $folderPathMaterializerService Relative paths and name conflicts.
     * @param string $projectDir Application root.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(
        private readonly ChunkedUploadService $chunkedUploadService,
        private readonly EntityManagerInterface $entityManager,
        private readonly Zk01Framing $framing,
        private readonly FolderTreeService $folderTreeService,
        private readonly FolderPathMaterializerService $folderPathMaterializerService,
        private readonly string $projectDir,
    ) {
    }

    /**
     * @brief Move a finished ZK01 part into var/shared and create or replace the row.
     * @param int $ownerUserId Storage owner.
     * @param string $uploadId Chunk session id.
     * @param int $maxUploadBytes Application upload cap.
     * @return SharedFile Stored row. The owner envelope is not written here.
     * @throws RuntimeException When the session, the frame, or the name is invalid.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function publish(int $ownerUserId, string $uploadId, int $maxUploadBytes): SharedFile
    {
        $session = $this->chunkedUploadService->loadSessionMeta($ownerUserId, $uploadId);
        if ($session === null) {
            throw new RuntimeException('chunk_upload.session_not_found');
        }
        if (($session['format'] ?? '') !== 'zk01') {
            throw new RuntimeException('chunk_upload.format_invalid');
        }
        $existingId = (int) ($session['zk_shared_file_id'] ?? 0);
        if ($existingId > 0) {
            $existing = $this->entityManager->find(SharedFile::class, $existingId);
            if ($existing instanceof SharedFile && $existing->getOwnerUserId() === $ownerUserId && $existing->isZk01()) {
                return $existing;
            }
        }

        $expected = (int) ($session['expected_bytes'] ?? 0);
        $received = (int) ($session['received_bytes'] ?? 0);
        if ($received !== $expected || $expected < Zk01Framing::HEADER_BYTES || $expected > $maxUploadBytes) {
            throw new RuntimeException('chunk_upload.incomplete');
        }
        $partPath = $this->chunkedUploadService->resolvePartPath($ownerUserId, $uploadId);
        $plainTotal = $this->framing->assertFile($partPath);
        if (filesize($partPath) !== $expected) {
            throw new RuntimeException(Zk01Framing::EXCEPTION_INVALID);
        }

        $placement = $this->resolvePlacement($ownerUserId, $session);
        $relativeDir = sprintf('var/shared/%d', $ownerUserId);
        $absoluteDir = $this->projectDir.'/'.$relativeDir;
        RuntimePermissionFailure::ensureWritableDirectory($absoluteDir);
        $destination = $absoluteDir.'/'.bin2hex(random_bytes(16)).'.dat';
        if (!@rename($partPath, $destination)) {
            if (!@copy($partPath, $destination) || !@unlink($partPath)) {
                throw new RuntimeException(RuntimePermissionFailure::EXCEPTION);
            }
        }

        $sharedFile = $this->placeRow($ownerUserId, $placement, $destination, $plainTotal);
        $this->chunkedUploadService->rememberPublishedFile($ownerUserId, $uploadId, (int) $sharedFile->getId());

        return $sharedFile;
    }

    /**
     * @brief Resolve the display name and folder the same way a server encrypt job does.
     * @param int $ownerUserId Owner.
     * @param array<string, mixed> $session Chunk session meta.
     * @return array{display_name: string, folder: Folder|null, replace_shared_file_id: int}
     * @throws RuntimeException When the folder or the name is rejected.
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function resolvePlacement(int $ownerUserId, array $session): array
    {
        $displayName = trim((string) ($session['display_name'] ?? ''));
        if ($displayName === '') {
            $displayName = 'file';
        }
        $targetFolderId = (int) ($session['folder_retain_id'] ?? 0);
        $targetFolder = $this->folderTreeService->resolveCurrentFolder($ownerUserId, $targetFolderId > 0 ? $targetFolderId : null);
        if ($targetFolderId > 0 && !$targetFolder instanceof Folder) {
            throw new RuntimeException('chunk_upload.folder_invalid');
        }
        $relativePath = trim((string) ($session['relative_path'] ?? ''));
        if ($relativePath !== '') {
            $split = $this->folderPathMaterializerService->splitRelativeFilePath($relativePath);
            $displayName = $split['file_name'];
            $folderResult = $this->folderPathMaterializerService->ensureFolderPathFromRelative(
                $ownerUserId,
                $targetFolder,
                $split['folder_path'],
                FolderPathMaterializerService::CONFLICT_ABORT,
            );
            if ($folderResult === FolderPathMaterializerService::CONFLICT_ABORT) {
                throw new RuntimeException('chunk_upload.path_invalid');
            }
            $targetFolder = $folderResult;
        }
        if ($this->folderPathMaterializerService->hasFolderNameConflict($ownerUserId, $targetFolder, $displayName)) {
            throw new RuntimeException('chunk_upload.name_conflict');
        }
        $existing = $this->folderPathMaterializerService->findConflictingOwnedFile($ownerUserId, $targetFolder, $displayName);

        return [
            'display_name' => $displayName,
            'folder' => $targetFolder instanceof Folder ? $targetFolder : null,
            'replace_shared_file_id' => $existing instanceof SharedFile ? (int) $existing->getId() : 0,
        ];
    }

    /**
     * @brief Insert or replace the shared file row pointing at the ZK01 bytes.
     * @param int $ownerUserId Owner.
     * @param array{display_name: string, folder: Folder|null, replace_shared_file_id: int} $placement Placement.
     * @param string $destination Absolute ciphertext path.
     * @param int $plainTotal Plaintext length from the header.
     * @return SharedFile
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function placeRow(int $ownerUserId, array $placement, string $destination, int $plainTotal): SharedFile
    {
        $replaceId = $placement['replace_shared_file_id'];
        $existing = $replaceId > 0 ? $this->entityManager->find(SharedFile::class, $replaceId) : null;
        if ($existing instanceof SharedFile && $existing->getOwnerUserId() === $ownerUserId) {
            $previous = $existing->getStoragePath();
            $existing->setOriginalFileName($placement['display_name']);
            $existing->setStoragePath($destination);
            $existing->setByteSize($plainTotal);
            $existing->setStorageFormat('zk01');
            $existing->setContentCrc32(null);
            $existing->setContentSha256(null);
            $existing->setFolder($placement['folder']);
            $existing->touchUpdatedAt();
            $this->entityManager->flush();
            if ($previous !== '' && $previous !== $destination && is_file($previous)) {
                @unlink($previous);
            }

            return $existing;
        }

        $sharedFile = new SharedFile(
            $ownerUserId,
            $destination,
            'private',
            bin2hex(random_bytes(16)),
            $placement['display_name'],
            $plainTotal,
        );
        $sharedFile->setStorageFormat('zk01');
        if ($placement['folder'] instanceof Folder) {
            $sharedFile->setFolder($placement['folder']);
        }
        $this->entityManager->persist($sharedFile);
        $this->entityManager->flush();

        return $sharedFile;
    }
}
