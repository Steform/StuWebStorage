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
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @brief Stateless Range delivery endpoints for files and virtual archives.
 * @date 2026-11-02
 * @author Stephane H.
 */
final class DownloadDeliveryController extends AbstractController
{
    private const HOLDER_COOKIE = 'DLHOLD';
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
            Response::HTTP_FORBIDDEN,
            $this->presentedHolder($request, (string) $grant['jti']),
            true,
        );
        if (!$decision->allowed) {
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
                    'httpStatus' => Response::HTTP_NOT_FOUND,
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
            return new Response('storage_unreadable', Response::HTTP_NOT_FOUND);
        }
        $magic = file_get_contents($path, false, null, 0, 4);
        if ($magic === 'ZK01') {
            if (!$this->sharedFileRepository->hasZkOwnerWrap($id)) {
                return new Response('zk.key_missing', Response::HTTP_CONFLICT);
            }
            $response = new BinaryFileResponse($path);
            $response->headers->set('X-Stuweb-Storage-Format', 'ZK01');
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $sharedFile->getOriginalFileName());

            return $this->withHolderCookie($response, $request, (string) $grant['jti'], $decision->holder);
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

        return $this->withHolderCookie($response, $request, (string) $grant['jti'], $decision->holder);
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
            $this->presentedHolder($request, (string) $grant['jti']),
            true,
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

        return $this->withHolderCookie($this->rangeStreamResponder->respond($request, $resource, [
            'downloadId' => $downloadId,
            'actorType' => $grant['actorType'],
            'bytesTotal' => $resource->getSize(),
            'extra' => [
                'resource_kind' => 'archive',
                'archive_token' => $token,
                'jti' => (string) ($grant['jti'] ?? ''),
            ],
        ]), $request, (string) $grant['jti'], $decision->holder);
    }

    /**
     * @brief Holder secret already stored for this grant, if the browser sent it.
     * @param Request $request HTTP request.
     * @param string $jti Grant identifier.
     * @return string Empty when this jti has no DLHOLD pair.
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function presentedHolder(Request $request, string $jti): string
    {
        $raw = $request->cookies->get(self::HOLDER_COOKIE);
        if (!is_string($raw) || $raw === '') {
            return '';
        }
        foreach (explode('~', $raw) as $pair) {
            $parts = explode('.', $pair, 2);
            if (count($parts) === 2 && strlen($parts[0]) === strlen($jti) && hash_equals($jti, $parts[0])) {
                return $parts[1];
            }
        }

        return '';
    }

    /**
     * @brief Remember the holder secret for later Range requests on this browser.
     * @param Response $response Delivery response.
     * @param Request $request HTTP request.
     * @param string $jti Grant identifier.
     * @param string|null $holder Secret issued for this lease.
     * @return Response
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function withHolderCookie(Response $response, Request $request, string $jti, ?string $holder): Response
    {
        if ($holder === null || $holder === '' || $jti === '') {
            return $response;
        }
        $pairs = [];
        $raw = $request->cookies->get(self::HOLDER_COOKIE);
        if (is_string($raw) && $raw !== '') {
            foreach (explode('~', $raw) as $pair) {
                $parts = explode('.', $pair, 2);
                if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
                    $pairs[$parts[0]] = $parts[1];
                }
            }
        }
        $pairs[$jti] = $holder;
        if (count($pairs) > 8) {
            $pairs = array_slice($pairs, -8, 8, true);
        }
        $encoded = [];
        foreach ($pairs as $id => $secret) {
            $encoded[] = $id.'.'.$secret;
        }
        $response->headers->setCookie(new Cookie(
            self::HOLDER_COOKIE,
            implode('~', $encoded),
            time() + 1468800,
            '/dl',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));

        return $response;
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
}
