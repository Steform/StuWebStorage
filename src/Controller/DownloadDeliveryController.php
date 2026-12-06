<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\DownloadArchive;
use App\Entity\SharedFile;
use App\Entity\User;
use App\Repository\DownloadArchiveRepository;
use App\Repository\SharedFileRepository;
use App\Repository\UserRepository;
use App\Service\Audit\DownloadDiagnosticLogger;
use App\Service\Download\ArchiveDownloadResource;
use App\Service\Download\DownloadGrantService;
use App\Service\Download\DownloadTransferLeaseService;
use App\Service\Download\EncryptedRangeReader;
use App\Service\Download\FileDownloadResource;
use App\Service\Download\RangeStreamResponder;
use App\Service\Share\FolderShareAuthorizationService;
use App\Service\Share\PublicDownloadTotpService;
use App\Service\Share\PublicLandingAccessService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @brief Stateless Range delivery endpoints for files and virtual archives.
 * @date 2026-11-02
 * @author Stephane H.
 */
final class DownloadDeliveryController extends AbstractController
{
    /**
     * @brief Construct delivery controller.
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function __construct(
        private readonly DownloadGrantService $downloadGrantService,
        private readonly DownloadTransferLeaseService $downloadTransferLeaseService,
        private readonly RangeStreamResponder $rangeStreamResponder,
        private readonly EncryptedRangeReader $encryptedRangeReader,
        private readonly SharedFileRepository $sharedFileRepository,
        private readonly DownloadArchiveRepository $downloadArchiveRepository,
        private readonly FolderShareAuthorizationService $folderShareAuthorizationService,
        private readonly UserRepository $userRepository,
        private readonly PublicDownloadTotpService $publicDownloadTotpService,
        private readonly PublicLandingAccessService $publicLandingAccessService,
        private readonly DownloadDiagnosticLogger $downloadDiagnosticLogger,
    ) {
    }

    /**
     * @brief Deliver one shared file by grant (Range capable).
     * @param Request $request HTTP request.
     * @param int $id Shared file id.
     * @return Response
     * @date 2026-11-02
     * @author Stephane H.
     */
    #[Route('/dl/file/{id}', name: 'download_delivery_file', methods: ['GET', 'HEAD'], requirements: ['id' => '\d+'])]
    public function deliverFile(Request $request, int $id): Response
    {
        $this->releaseSessionLock();

        // #region agent log
        $this->writeDownloadDebugLog([
            'sessionId' => '0d4a6f',
            'runId' => 'pre-fix',
            'hypothesisId' => 'A',
            'location' => 'DownloadDeliveryController.php:deliverFile',
            'message' => 'deliverFile entered',
            'data' => [
                'id' => $id,
                'method' => $request->getMethod(),
                'hasRange' => $request->headers->has('Range'),
                'hasGrant' => $this->downloadGrantService->extractRawFromRequest($request) !== '',
            ],
            'timestamp' => (int) round(microtime(true) * 1000),
        ]);
        // #endregion

        $inspection = $this->downloadGrantService->inspect(
            $this->downloadGrantService->extractRawFromRequest($request),
            null,
            (string) $id,
        );
        if (!$inspection['ok'] || $inspection['grant'] === null) {
            return $this->rejectGrant($inspection['errorCode'] ?? DownloadGrantService::ERROR_INVALID, $inspection['httpStatus'], $inspection['grant']);
        }
        $grant = $inspection['grant'];
        if (!\in_array($grant['kind'], [DownloadGrantService::KIND_FILE, DownloadGrantService::KIND_PUBLIC_FILE], true)) {
            return $this->rejectGrant(DownloadGrantService::ERROR_INVALID, Response::HTTP_FORBIDDEN, $grant);
        }

        $sharedFile = $this->sharedFileRepository->find($id);
        if (!$sharedFile instanceof SharedFile) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $resource = new FileDownloadResource($sharedFile, $this->encryptedRangeReader);
        $decision = $this->downloadTransferLeaseService->authorizeRequest(
            $grant,
            $resource->getStrongEtag(),
            fn (): bool => $this->authorizeFileGrant($grant, $sharedFile),
            $this->downloadGrantService->now(),
        );
        if (!$decision->allowed) {
            // #region agent log
            $this->writeDownloadDebugLog([
                'sessionId' => '0d4a6f',
                'runId' => 'pre-fix',
                'hypothesisId' => 'E',
                'location' => 'DownloadDeliveryController.php:deliverFile',
                'message' => 'lease denied',
                'data' => [
                    'id' => $id,
                    'httpStatus' => $decision->httpStatus,
                    'errorCode' => $decision->errorCode,
                ],
                'timestamp' => (int) round(microtime(true) * 1000),
            ]);
            // #endregion
            if ($decision->errorCode !== null) {
                return $this->rejectGrant($decision->errorCode, $decision->httpStatus, $grant);
            }

            return new Response('', $decision->httpStatus);
        }

        $path = $sharedFile->getStoragePath();
        if ($path === '' || !is_readable($path)) {
            $pathEmpty = $path === '';
            $exists = !$pathEmpty && @file_exists($path);
            $readable = !$pathEmpty && @is_readable($path);
            $pathLen = strlen($path);
            $dir = !$pathEmpty ? dirname($path) : '';
            $request->attributes->set('_download_error_code', 'storage_unreadable');
            $request->attributes->set('_download_storage_empty', $pathEmpty ? 1 : 0);
            $request->attributes->set('_download_storage_exists', $exists ? 1 : 0);
            $request->attributes->set('_download_storage_readable', $readable ? 1 : 0);
            $request->attributes->set('_download_storage_path_len', $pathLen);
            $this->downloadDiagnosticLogger->log(
                $this->downloadDiagnosticLogger->newDownloadId(),
                'storage_unreadable',
                'error',
                [
                    'httpStatus' => Response::HTTP_INTERNAL_SERVER_ERROR,
                    'errorCode' => 'storage_unreadable',
                    'sharedFileId' => $id,
                    'actorType' => (string) ($grant['actorType'] ?? ''),
                    'bytesTotal' => $sharedFile->getByteSize(),
                    'extra' => [
                        'path_empty' => $pathEmpty ? 1 : 0,
                        'exists' => $exists ? 1 : 0,
                        'readable' => $readable ? 1 : 0,
                        'is_file' => !$pathEmpty && @is_file($path) ? 1 : 0,
                        'dir_exists' => $dir !== '' && @is_dir($dir) ? 1 : 0,
                        'path_len' => $pathLen,
                        'path_tail' => $pathLen > 0 ? substr($path, max(0, $pathLen - 80)) : '',
                    ],
                ],
            );
            // #region agent log
            $this->writeDownloadDebugLog([
                'sessionId' => '0d4a6f',
                'runId' => 'pre-fix',
                'hypothesisId' => 'A',
                'location' => 'DownloadDeliveryController.php:deliverFile',
                'message' => 'explicit 500 storage unreadable',
                'data' => [
                    'id' => $id,
                    'pathEmpty' => $pathEmpty,
                    'pathLen' => $pathLen,
                    'pathTail' => $pathLen > 0 ? substr($path, max(0, $pathLen - 80)) : '',
                    'exists' => $exists,
                    'readable' => $readable,
                    'isFile' => !$pathEmpty && @is_file($path),
                    'isDir' => !$pathEmpty && @is_dir($path),
                    'dirExists' => $dir !== '' && @is_dir($dir),
                    'dirReadable' => $dir !== '' && @is_readable($dir),
                    'perms' => $exists ? substr(sprintf('%o', (int) @fileperms($path)), -4) : '',
                    'byteSize' => $sharedFile->getByteSize(),
                    'ownerUserId' => $sharedFile->getOwnerUserId(),
                ],
                'timestamp' => (int) round(microtime(true) * 1000),
            ]);
            // #endregion
            return new Response('storage_unreadable', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        if (!$this->encryptedRangeReader->supportsRanges($path)) {
            return new Response('download.legacy_unsupported', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        $downloadId = $this->downloadDiagnosticLogger->newDownloadId();
        $response = $this->rangeStreamResponder->respond($request, $resource, [
            'downloadId' => $downloadId,
            'sharedFileId' => $id,
            'actorType' => $grant['actorType'],
            'bytesTotal' => $sharedFile->getByteSize(),
            'extra' => [
                'resource_kind' => 'file',
                'jti' => (string) ($grant['jti'] ?? ''),
            ],
        ]);

        // #region agent log
        $this->writeDownloadDebugLog([
            'sessionId' => '0d4a6f',
            'runId' => 'pre-fix',
            'hypothesisId' => 'C',
            'location' => 'DownloadDeliveryController.php:deliverFile',
            'message' => 'respond returned',
            'data' => [
                'id' => $id,
                'status' => $response->getStatusCode(),
                'supportsRanges' => $resource->supportsRanges(),
                'byteSize' => $sharedFile->getByteSize(),
            ],
            'timestamp' => (int) round(microtime(true) * 1000),
        ]);
        // #endregion

        return $response;
    }

    /**
     * @brief Deliver one virtual archive by grant (Range capable).
     * @param Request $request HTTP request.
     * @param string $token Archive token.
     * @return Response
     * @date 2026-11-02
     * @author Stephane H.
     */
    #[Route('/dl/archive/{token}', name: 'download_delivery_archive', methods: ['GET', 'HEAD'], requirements: ['token' => '[a-f0-9]{32}'])]
    public function deliverArchive(Request $request, string $token): Response
    {
        $this->releaseSessionLock();

        $inspection = $this->downloadGrantService->inspect(
            $this->downloadGrantService->extractRawFromRequest($request),
            null,
            $token,
        );
        if (!$inspection['ok'] || $inspection['grant'] === null) {
            return $this->rejectGrant($inspection['errorCode'] ?? DownloadGrantService::ERROR_INVALID, $inspection['httpStatus'], $inspection['grant']);
        }
        $grant = $inspection['grant'];
        if (!\in_array($grant['kind'], [DownloadGrantService::KIND_ARCHIVE, DownloadGrantService::KIND_PUBLIC_ARCHIVE], true)) {
            return $this->rejectGrant(DownloadGrantService::ERROR_INVALID, Response::HTTP_FORBIDDEN, $grant);
        }

        $archive = $this->downloadArchiveRepository->findOneByToken($token);
        if (!$archive instanceof DownloadArchive) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        if ($archive->getActorType() !== $grant['actorType'] || $archive->getActorId() !== $grant['actorId']) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }
        if ($archive->isExpiredAt() || $archive->getStatus() === DownloadArchive::STATUS_EXPIRED) {
            return new Response('', Response::HTTP_GONE);
        }
        if (!$archive->isReady()) {
            return new Response('', Response::HTTP_CONFLICT);
        }

        try {
            $resource = ArchiveDownloadResource::fromReadyArchive(
                $archive,
                $this->sharedFileRepository,
                $this->encryptedRangeReader,
            );
        } catch (\RuntimeException $e) {
            $this->downloadDiagnosticLogger->log(
                $this->downloadDiagnosticLogger->newDownloadId(),
                'archive_invalidated',
                'error',
                [
                    'errorCode' => $e->getMessage(),
                    'extra' => ['archive_token' => $token],
                ],
            );

            return new Response('', Response::HTTP_GONE);
        }

        $archiveUser = null;
        if ($grant['actorType'] === DownloadGrantService::ACTOR_USER) {
            $archiveUser = $this->userRepository->find((int) $grant['actorId']);
            if (!$archiveUser instanceof User) {
                return new Response('', Response::HTTP_FORBIDDEN);
            }
        }

        $now = $this->downloadGrantService->now();
        $decision = $this->downloadTransferLeaseService->authorizeRequest(
            $grant,
            $resource->getStrongEtag(),
            function () use ($grant, $archive, $archiveUser): bool {
                if ($grant['actorType'] === DownloadGrantService::ACTOR_PUBLIC_CHALLENGE) {
                    $challenge = $this->publicDownloadTotpService->findChallengeById((int) $grant['actorId']);
                    if ($challenge === null || !$challenge->isVerified()) {
                        return false;
                    }
                    foreach ($archive->getEntriesJson() as $entry) {
                        $file = $this->sharedFileRepository->find((int) ($entry['fileId'] ?? 0));
                        if (!$file instanceof SharedFile || !$file->isPublicShareActive()) {
                            return false;
                        }
                        try {
                            $this->publicLandingAccessService->requireAccessiblePublicSharedFile($file);
                        } catch (NotFoundHttpException) {
                            return false;
                        }
                    }

                    return true;
                }
                if ($grant['actorType'] !== DownloadGrantService::ACTOR_USER || !$archiveUser instanceof User) {
                    return false;
                }
                foreach ($archive->getEntriesJson() as $entry) {
                    $file = $this->sharedFileRepository->find((int) ($entry['fileId'] ?? 0));
                    if (!$file instanceof SharedFile || !$this->canUserDownloadSharedFile($archiveUser, $file)) {
                        return false;
                    }
                }

                return true;
            },
            $now,
            Response::HTTP_GONE,
        );
        if (!$decision->allowed) {
            if ($decision->errorCode !== null) {
                return $this->rejectGrant($decision->errorCode, $decision->httpStatus, $grant);
            }
            if ($decision->httpStatus === Response::HTTP_GONE) {
                $this->downloadDiagnosticLogger->log(
                    $this->downloadDiagnosticLogger->newDownloadId(),
                    'archive_invalidated',
                    'error',
                    [
                        'httpStatus' => Response::HTTP_GONE,
                        'errorCode' => 'archive_invalidated',
                        'extra' => [
                            'archive_token' => $token,
                            'jti' => (string) ($grant['jti'] ?? ''),
                        ],
                    ],
                );
            }

            return new Response('', $decision->httpStatus);
        }

        if ($this->alignArchiveExpiry($archive, $grant['hardExpiresAt'], $now, $decision->persisted)) {
            $this->downloadArchiveRepository->save($archive);
        }

        $downloadId = $this->downloadDiagnosticLogger->newDownloadId();

        return $this->rangeStreamResponder->respond($request, $resource, [
            'downloadId' => $downloadId,
            'actorType' => $grant['actorType'],
            'bytesTotal' => $resource->getSize(),
            'extra' => [
                'resource_kind' => 'archive',
                'archive_token' => $token,
                'jti' => (string) ($grant['jti'] ?? ''),
            ],
        ]);
    }

    /**
     * @brief Drop the PHP session lock before any database or stream work.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function releaseSessionLock(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    /**
     * @brief Log a grant rejection and return its HTTP response.
     * @param string $errorCode Machine-readable code.
     * @param int $status HTTP status.
     * @param array<string, mixed>|null $grant Parsed grant when available.
     * @return Response
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function rejectGrant(string $errorCode, int $status, ?array $grant): Response
    {
        $this->downloadDiagnosticLogger->log(
            $this->downloadDiagnosticLogger->newDownloadId(),
            'grant_rejected',
            'error',
            [
                'httpStatus' => $status,
                'errorCode' => $errorCode,
                'actorType' => is_array($grant) ? (string) ($grant['actorType'] ?? '') : '',
                'extra' => [
                    'jti' => is_array($grant) ? (string) ($grant['jti'] ?? '') : '',
                ],
            ],
        );

        return new Response($errorCode, $status);
    }

    /**
     * @brief Keep an archive alive for the same slide window as its grant, capped by the hard expiry.
     * @param DownloadArchive $archive Archive row.
     * @param int $hardExpiresAt Signed hard cap.
     * @param int $now Unix timestamp.
     * @param bool $force Whether the lease was just persisted.
     * @return bool Whether the archive row must be saved.
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function alignArchiveExpiry(DownloadArchive $archive, int $hardExpiresAt, int $now, bool $force): bool
    {
        $slide = $this->downloadGrantService->getSlideSeconds();
        $current = $archive->getExpiresAt()->getTimestamp();
        $target = max($current, min($now + $slide, $hardExpiresAt));
        if ($target <= $current) {
            return false;
        }
        if (!$force && ($current - $now) > intdiv($slide, 2)) {
            return false;
        }

        $archive->setExpiresAt((new \DateTimeImmutable('@'.$target))->setTimezone(new \DateTimeZone('UTC')));
        $archive->touchLastAccess();

        return true;
    }

    /**
     * @brief Authorize a file grant against ACL / public challenge.
     * @param array{kind: string, actorType: string, actorId: string} $grant Parsed grant.
     * @param SharedFile $sharedFile Target file.
     * @return bool
     * @date 2026-11-02
     * @author Stephane H.
     */
    private function authorizeFileGrant(array $grant, SharedFile $sharedFile): bool
    {
        if ($grant['actorType'] === DownloadGrantService::ACTOR_USER) {
            $user = $this->userRepository->find((int) $grant['actorId']);
            if (!$user instanceof User) {
                return false;
            }

            return $this->canUserDownloadSharedFile($user, $sharedFile);
        }

        if ($grant['actorType'] === DownloadGrantService::ACTOR_PUBLIC_CHALLENGE) {
            $challenge = $this->publicDownloadTotpService->findChallengeById((int) $grant['actorId']);
            if ($challenge === null || !$challenge->isVerified()) {
                return false;
            }
            if ($challenge->getPublicToken() !== $sharedFile->getPublicToken()) {
                return false;
            }
            try {
                $this->publicLandingAccessService->requireAccessiblePublicSharedFile($sharedFile);
            } catch (NotFoundHttpException) {
                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * @brief Whether a user can download a given shared file.
     * @param User $user User.
     * @param SharedFile $sharedFile File.
     * @return bool
     * @date 2026-11-02
     * @author Stephane H.
     */
    private function canUserDownloadSharedFile(User $user, SharedFile $sharedFile): bool
    {
        $requesterId = (int) $user->getId();
        if ($this->isGranted('ROLE_ADMIN')) {
            // Stateless grants cannot rely on current security token for admin; use roles on loaded user.
            if (\in_array('ROLE_ADMIN', $user->getRoles(), true)) {
                return true;
            }
        }
        if (\in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return true;
        }
        if ($sharedFile->getOwnerUserId() === $requesterId && \in_array('ROLE_SHARE_SEND', $user->getRoles(), true)) {
            return true;
        }

        return $this->folderShareAuthorizationService->canAccessFileViaFriends($sharedFile, $requesterId);
    }

    /**
     * @brief Append one NDJSON debug line locally and in var/log (prod-readable).
     * @param array<string, mixed> $payload Log payload.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function writeDownloadDebugLog(array $payload): void
    {
        $line = json_encode($payload, JSON_UNESCAPED_SLASHES)."\n";
        @file_put_contents('/var/www/StuWebStorage/.cursor/debug-0d4a6f.log', $line, FILE_APPEND);
        @file_put_contents(dirname(__DIR__, 2).'/var/log/debug-0d4a6f.log', $line, FILE_APPEND);
    }
}
