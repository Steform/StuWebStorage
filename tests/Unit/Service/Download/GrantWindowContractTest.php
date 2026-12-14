<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Download;

use App\Controller\DownloadDeliveryController;
use App\Controller\PublicDownloadController;
use App\Entity\DownloadArchive;
use App\Entity\PublicDownloadChallenge;
use App\Entity\SharedFile;
use App\Entity\User;
use App\Repository\DownloadArchiveRepository;
use App\Repository\DownloadTransferLeaseRepository;
use App\Repository\FolderRepository;
use App\Repository\SharedFileRepository;
use App\Repository\UserRepository;
use App\Service\Audit\DownloadDiagnosticLogger;
use App\Service\Download\DownloadArchiveService;
use App\Service\Download\DownloadGrantService;
use App\Service\Download\DownloadTransferLeaseService;
use App\Service\Download\EncryptedRangeReader;
use App\Service\Download\RangeStreamResponder;
use App\Service\File\FileEncryptionService;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Share\FolderShareAuthorizationService;
use App\Service\Share\FolderTreeService;
use App\Service\Share\FolderZipService;
use App\Service\Share\PublicDownloadTotpService;
use App\Service\Share\PublicLandingAccessService;
use App\Service\Share\PublicSharePasswordCredentialService;
use App\Service\Share\PublicSharePasswordRateLimiterService;
use App\Service\Share\PublicSharePreAuthTokenService;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @brief New download windows are 48 hours and 17 days. Archive and public ticket follow the idle window.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class GrantWindowContractTest extends TestCase
{
    /**
     * @brief Config defaults match the epic and no longer describe a 90-day cap.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testConfigDefaults(): void
    {
        $root = dirname(__DIR__, 4);
        $services = (string) file_get_contents($root.'/config/services.yaml');
        self::assertStringContainsString("env(APP_DOWNLOAD_GRANT_SLIDE_SECONDS): '172800'", $services);
        self::assertStringContainsString("env(APP_DOWNLOAD_GRANT_HARD_CAP_SECONDS): '1468800'", $services);
        self::assertStringContainsString("env(APP_DOWNLOAD_ARCHIVE_TTL_SECONDS): '172800'", $services);
        self::assertStringContainsString("env(APP_DOWNLOAD_GRANT_TTL_SECONDS): '172800'", $services);

        $example = (string) file_get_contents($root.'/.env.exemple');
        self::assertStringContainsString('APP_DOWNLOAD_GRANT_SLIDE_SECONDS=172800', $example);
        self::assertStringContainsString('APP_DOWNLOAD_GRANT_HARD_CAP_SECONDS=1468800', $example);
        self::assertStringContainsString('APP_DOWNLOAD_ARCHIVE_TTL_SECONDS=172800', $example);
        self::assertStringContainsString('APP_DOWNLOAD_GRANT_TTL_SECONDS=172800', $example);
        self::assertStringNotContainsString('90 days', $example);
        unset($services);
        Yaml::parseFile($root.'/config/services.yaml');
    }

    /**
     * @brief A new archive expires 48 hours after creation, and a download cannot push it past the signed cap.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testArchiveFollowsTheIdleWindowAndStopsAtTheHardCap(): void
    {
        $saved = null;
        $archives = $this->createMock(DownloadArchiveRepository::class);
        $archives->method('save')->willReturnCallback(static function (DownloadArchive $archive) use (&$saved): void {
            $saved = $archive;
        });
        $files = $this->createMock(SharedFileRepository::class);
        $file = new SharedFile(1, __FILE__, 'private', 'tok', 'note.txt', 12);
        $files->method('find')->willReturn($file);
        $actor = $this->createMock(User::class);
        $actor->method('getId')->willReturn(4);
        $service = new DownloadArchiveService(
            $archives,
            $files,
            $this->createMock(FolderRepository::class),
            $this->createMock(FolderTreeService::class),
            $this->createMock(FolderZipService::class),
            $this->createMock(FileEncryptionService::class),
            $this->createMock(EntityManagerInterface::class),
            new DatabaseConnectionGuardian($this->createMock(ManagerRegistry::class), new NullLogger()),
        );
        $before = time();
        $service->createFromSelection($actor, static fn (): bool => true, [9], [], 1);
        $after = time();
        self::assertInstanceOf(DownloadArchive::class, $saved);
        $expires = $saved->getExpiresAt()->getTimestamp();
        self::assertGreaterThanOrEqual($before + 172800, $expires);
        self::assertLessThanOrEqual($after + 172800, $expires);

        $now = 1_700_000_000;
        $hard = $now + 3600;
        $archive = new DownloadArchive('arc', DownloadArchive::KIND_SELECTION, 'user', '4', 'a.zip', new DateTimeImmutable('@'.($now + 10)));
        $controller = $this->deliveryController();
        $align = new ReflectionMethod(DownloadDeliveryController::class, 'alignArchiveExpiry');
        $changed = $align->invoke($controller, $archive, $hard, $now, true);
        self::assertTrue($changed);
        self::assertSame($hard, $archive->getExpiresAt()->getTimestamp());
    }

    /**
     * @brief A public ticket lasts 48 hours, is deleted on first read, and is gone once that lifetime has passed.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testPublicTicketUsesTheIdleWindowAndIsSingleUse(): void
    {
        $plain = tempnam(sys_get_temp_dir(), 'grant-ticket-');
        self::assertIsString($plain);
        file_put_contents($plain, 'x');
        try {
            $cache = new ArrayAdapter();
            $file = new SharedFile(1, $plain, 'public', 'token-1', 'note.txt', 1);
            $id = new ReflectionProperty(SharedFile::class, 'id');
            $id->setValue($file, 15);
            $challenge = new PublicDownloadChallenge('token-1', 'ada@example.com', '123456', (new DateTimeImmutable())->add(new DateInterval('PT10M')));
            $challengeId = new ReflectionProperty(PublicDownloadChallenge::class, 'id');
            $challengeId->setValue($challenge, 7);
            $challenge->markEmailChallengeVerified();
            $files = $this->createMock(SharedFileRepository::class);
            $files->method('findOneByPublicToken')->willReturn($file);
            $totp = $this->createMock(PublicDownloadTotpService::class);
            $totp->method('findChallengeById')->willReturn($challenge);
            $controller = $this->publicController($cache, $totp, $files);
            $issue = new ReflectionMethod(PublicDownloadController::class, 'issueAuthorizedFileDownloadJson');
            $response = $issue->invoke($controller, $file, $challenge, 7, 'token-1', 'token-1');
            $payload = json_decode((string) $response->getContent(), true);
            self::assertIsArray($payload);
            $key = (string) ($payload['downloadKey'] ?? '');
            self::assertNotSame('', $key);
            $item = $cache->getItem('pub_dl_tkt.'.hash('sha256', $key));
            self::assertTrue($item->isHit());
            $expiry = (float) ($item->getMetadata()['expiry'] ?? 0);
            self::assertEqualsWithDelta(microtime(true) + 172800, $expiry, 5.0);

            $first = $controller->downloadFile(Request::create('/download/public/file', 'GET', ['key' => $key]));
            self::assertTrue($first->isRedirect());
            $second = $controller->downloadFile(Request::create('/download/public/file', 'GET', ['key' => $key]));
            self::assertSame(404, $second->getStatusCode());

            $stale = $cache->getItem('pub_dl_tkt.'.hash('sha256', str_repeat('a', 64)));
            $stale->set(['challengeId' => 7, 'publicToken' => 'token-1', 'resourceKind' => 'file']);
            $stale->expiresAt((new DateTimeImmutable())->modify('-1 minute'));
            $cache->save($stale);
            $gone = $controller->downloadFile(Request::create('/download/public/file', 'GET', ['key' => str_repeat('a', 64)]));
            self::assertSame(404, $gone->getStatusCode());
        } finally {
            @unlink($plain);
        }
    }

    /**
     * @brief Build a delivery controller whose grant service uses the default windows.
     * @return DownloadDeliveryController
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function deliveryController(): DownloadDeliveryController
    {
        $encryption = $this->createMock(FileEncryptionService::class);
        $logger = $this->createMock(DownloadDiagnosticLogger::class);

        return new DownloadDeliveryController(
            new DownloadGrantService('grant-secret'),
            new DownloadTransferLeaseService($this->createMock(DownloadTransferLeaseRepository::class)),
            new RangeStreamResponder($logger),
            new EncryptedRangeReader($encryption),
            $this->createMock(SharedFileRepository::class),
            $this->createMock(DownloadArchiveRepository::class),
            new FolderShareAuthorizationService(
                $this->createMock(\App\Repository\ShareGrantRepository::class),
                $this->createMock(\App\Repository\FolderShareGrantRepository::class),
            ),
            $this->createMock(UserRepository::class),
            $this->createMock(PublicDownloadTotpService::class),
            new PublicLandingAccessService(),
            $logger,
        );
    }

    /**
     * @brief Build a public controller that keeps tickets in the given cache and uses the default ticket lifetime.
     * @param ArrayAdapter $cache Ticket cache.
     * @param PublicDownloadTotpService $totp Challenge service.
     * @param SharedFileRepository $files File repository.
     * @return PublicDownloadController
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function publicController(ArrayAdapter $cache, PublicDownloadTotpService $totp, SharedFileRepository $files): PublicDownloadController
    {
        $encryption = $this->createMock(FileEncryptionService::class);

        return new PublicDownloadController(
            $totp,
            $files,
            $this->createMock(FolderRepository::class),
            $encryption,
            new DownloadArchiveService(
                $this->createMock(DownloadArchiveRepository::class),
                $files,
                $this->createMock(FolderRepository::class),
                $this->createMock(FolderTreeService::class),
                $this->createMock(FolderZipService::class),
                $encryption,
                $this->createMock(EntityManagerInterface::class),
                new DatabaseConnectionGuardian($this->createMock(ManagerRegistry::class), new NullLogger()),
            ),
            $this->createMock(DownloadArchiveRepository::class),
            new PublicLandingAccessService(),
            new PublicSharePreAuthTokenService('phpunit-preauth-secret', 900),
            new PublicSharePasswordCredentialService($this->createMock(UserPasswordHasherInterface::class)),
            new PublicSharePasswordRateLimiterService(new ArrayAdapter()),
            $cache,
            $this->createMock(TranslatorInterface::class),
            new DownloadGrantService('phpunit-grant-secret'),
            new EncryptedRangeReader($encryption),
            3145728,
        );
    }
}
