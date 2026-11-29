<?php

declare(strict_types=1);

namespace App\Tests\Functional\Share;

use App\Controller\DownloadDeliveryController;
use App\Entity\DownloadArchive;
use App\Entity\PublicDownloadChallenge;
use App\Entity\SharedFile;
use App\Repository\DownloadArchiveRepository;
use App\Repository\DownloadDiagnosticEventRepository;
use App\Repository\DownloadTransferLeaseRepository;
use App\Repository\SharedFileRepository;
use App\Repository\UserRepository;
use App\Tests\Unit\Service\Audit\CapturingDiagnosticLogger;
use App\Service\Download\DownloadGrantService;
use App\Service\Download\DownloadTransferLeaseService;
use App\Service\Download\EncryptedRangeReader;
use App\Service\Download\RangeStreamResponder;
use App\Service\Download\VirtualZipLayout;
use App\Service\File\FileEncryptionService;
use App\Service\File\V2SegmentIndexService;
use App\Service\Share\FolderShareAuthorizationService;
use App\Service\Share\PublicDownloadTotpService;
use App\Service\Share\PublicLandingAccessService;
use DateInterval;
use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief A public archive whose entry is no longer public is refused with 410.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class PublicArchiveAccessTest extends TestCase
{
    /**
     * @brief Revoking one entry between requests invalidates the archive without sliding the lease.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testRevokedPublicEntryReturns410(): void
    {
        $file = new SharedFile(1, '/tmp/revoked.bin', 'private', 'token-revoked', 'secret.txt', 4);
        $this->setId($file, 3);
        $file->setContentCrc32(99);
        $mtime = $file->getUpdatedAt()->getTimestamp();
        $layout = VirtualZipLayout::fromEntries([[
            'name' => 'secret.txt',
            'size' => 4,
            'mtime' => $mtime,
            'crc32' => 99,
        ]]);
        $token = str_repeat('b', 32);
        $archive = new DownloadArchive(
            $token,
            DownloadArchive::KIND_PUBLIC_FOLDER,
            DownloadGrantService::ACTOR_PUBLIC_CHALLENGE,
            '8',
            'docs.zip',
            new DateTimeImmutable('+1 day'),
        );
        $archive->setEntriesJson([[
            'fileId' => 3,
            'entryName' => 'secret.txt',
            'size' => 4,
            'mtime' => $mtime,
            'crc32' => 99,
        ]]);
        $archive->setTotalBytes($layout->getTotalSize());
        $archive->setStatus(DownloadArchive::STATUS_READY);
        $archive->setEtag('"revoked-etag"');

        $logger = new CapturingDiagnosticLogger(
            new DownloadDiagnosticEventRepository($this->createMock(ManagerRegistry::class)),
            'access-secret',
        );
        $grants = new DownloadGrantService('access-secret', 604800, 7776000, $logger);
        $grants->pinClock(1_700_000_000);
        $grant = $grants->mint(
            DownloadGrantService::KIND_PUBLIC_ARCHIVE,
            $token,
            DownloadGrantService::ACTOR_PUBLIC_CHALLENGE,
            '8',
            '"revoked-etag"',
        );

        $challenge = new PublicDownloadChallenge('folder-token', 'friend@example.com', '123456', (new DateTimeImmutable())->add(new DateInterval('PT10M')));
        $this->setId($challenge, 8);
        $challenge->markEmailChallengeVerified();
        $totp = $this->createMock(PublicDownloadTotpService::class);
        $totp->method('findChallengeById')->willReturn($challenge);

        $files = $this->createMock(SharedFileRepository::class);
        $files->method('find')->willReturn($file);
        $archives = $this->createMock(DownloadArchiveRepository::class);
        $archives->method('findOneByToken')->willReturn($archive);
        $leases = $this->createMock(DownloadTransferLeaseRepository::class);
        $leases->expects(self::never())->method('save');
        $leases->method('findOneByJti')->willReturn(null);

        $encryption = new FileEncryptionService('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        $controller = new DownloadDeliveryController(
            $grants,
            new DownloadTransferLeaseService($leases, 604800),
            new RangeStreamResponder($logger),
            new EncryptedRangeReader($encryption, new V2SegmentIndexService($encryption)),
            $files,
            $archives,
            new FolderShareAuthorizationService(
                $this->createMock(\App\Repository\ShareGrantRepository::class),
                $this->createMock(\App\Repository\FolderShareGrantRepository::class),
            ),
            $this->createMock(UserRepository::class),
            $totp,
            new PublicLandingAccessService(),
            $logger,
        );

        $response = $controller->deliverArchive(Request::create('/dl/archive/'.$token, 'GET', ['g' => $grant]), $token);

        self::assertSame(Response::HTTP_GONE, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        $invalidated = null;
        foreach ($logger->events as $event) {
            if ($event['phase'] === 'archive_invalidated') {
                $invalidated = $event;
            }
        }
        self::assertIsArray($invalidated);
        self::assertSame('archive_invalidated', $invalidated['context']['errorCode'] ?? null);
        $parsed = $grants->parse($grant);
        self::assertIsArray($parsed);
        self::assertSame($parsed['jti'], $invalidated['context']['extra']['jti'] ?? null);
    }

    /**
     * @param object $object Entity.
     * @param int $id Identifier.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function setId(object $object, int $id): void
    {
        $property = new \ReflectionProperty($object, 'id');
        $property->setValue($object, $id);
    }
}
