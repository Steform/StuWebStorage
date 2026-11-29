<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\SharedFile;
use App\File\PublicImagePreviewSupport;
use App\Repository\SharedFileRepository;
use App\Service\Download\EncryptedRangeReader;
use App\Service\Download\FileDownloadResource;
use App\Service\Download\RangeStreamResponder;
use App\Service\Share\PublicLandingAccessService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @brief Serves a public inline image preview for active public shares (anyone with the link).
 */
class PublicFilePreviewController extends AbstractController
{
    /**
     * @brief Wire public image preview onto the shared range responder.
     * @param SharedFileRepository $sharedFileRepository Shared file aggregate repository.
     * @param PublicLandingAccessService $publicLandingAccessService Public share access gate.
     * @param EncryptedRangeReader $encryptedRangeReader CVF2 range reader.
     * @param RangeStreamResponder $rangeStreamResponder RFC 9110 responder.
     * @param int $publicDownloadInlineMaxBytes Maximum plaintext size served inline.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function __construct(
        private readonly SharedFileRepository $sharedFileRepository,
        private readonly PublicLandingAccessService $publicLandingAccessService,
        private readonly EncryptedRangeReader $encryptedRangeReader,
        private readonly RangeStreamResponder $rangeStreamResponder,
        private readonly int $publicDownloadInlineMaxBytes = 3145728,
    ) {
    }

    /**
     * @brief Stream a public image inline when it stays under the inline byte cap.
     * @param Request $request HTTP request (Range / validators).
     * @param string $publicToken Opaque public token in the share URL.
     * @return Response
     * @date 2026-11-27
     * @author Stephane H.
     */
    #[Route(
        path: '/p/{publicToken}/preview',
        name: 'file_public_preview',
        methods: ['GET', 'HEAD'],
        requirements: ['publicToken' => '[a-f0-9]{32,128}'],
    )]
    public function show(Request $request, string $publicToken): Response
    {
        $sharedFile = $this->sharedFileRepository->findOneByPublicToken($publicToken);
        $sharedFile = $this->publicLandingAccessService->requireAccessiblePublicSharedFile($sharedFile);
        if (!PublicImagePreviewSupport::isImageExtension($sharedFile->getFileExtension())) {
            throw $this->createNotFoundException();
        }

        $byteSize = (int) $sharedFile->getByteSize();
        if ($byteSize > $this->publicDownloadInlineMaxBytes) {
            return new Response('', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $storagePath = $sharedFile->getStoragePath();
        if ($storagePath === '' || !is_readable($storagePath)) {
            return new Response('', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $resource = new FileDownloadResource(
            $sharedFile,
            $this->encryptedRangeReader,
            $this->mimeFromExtension($sharedFile),
        );

        return $this->rangeStreamResponder->respond(
            $request,
            $resource,
            [
                'sharedFileId' => (int) ($sharedFile->getId() ?? 0),
                'actorType' => 'public',
                'bytesTotal' => $byteSize,
                'extra' => ['resource_kind' => 'public_preview'],
            ],
            HeaderUtils::DISPOSITION_INLINE,
        );
    }

    /**
     * @brief MIME type from the stored file extension.
     * @param SharedFile $sharedFile Shared file row.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function mimeFromExtension(SharedFile $sharedFile): string
    {
        $ext = strtolower($sharedFile->getFileExtension());
        $map = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'bmp' => 'image/bmp',
            'ico' => 'image/x-icon',
        ];

        return $map[$ext] ?? 'application/octet-stream';
    }
}
