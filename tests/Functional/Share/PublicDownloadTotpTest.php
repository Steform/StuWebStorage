<?php

namespace App\Tests\Functional\Share;

use App\Controller\PublicDownloadController;
use App\Entity\PublicDownloadChallenge;
use App\Entity\SharedFile;
use App\Repository\DownloadArchiveRepository;
use App\Repository\FolderRepository;
use App\Repository\SharedFileRepository;
use App\Service\Download\DownloadArchiveService;
use App\Service\Download\DownloadGrantService;
use App\Service\Download\EncryptedRangeReader;
use App\Service\File\FileEncryptionService;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Share\FolderTreeService;
use App\Service\Share\FolderZipService;
use App\Service\Share\PublicDownloadTotpService;
use App\Service\Share\PublicLandingAccessService;
use App\Service\Share\PublicSharePasswordCredentialService;
use App\Service\Share\PublicSharePasswordRateLimiterService;
use App\Service\Share\PublicSharePreAuthTokenService;
use DateInterval;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Exercises PublicDownloadController with mocks (no HTTP kernel). Kept under Functional for historical layout; see tests/Unit for comparable isolation style.
 */
class PublicDownloadTotpTest extends TestCase
{
    /**
     * @brief Real archive service so the controller constructor stays wired without a ZIP builder.
     * @param FileEncryptionService $files Encryption collaborator.
     * @return DownloadArchiveService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeDownloadArchiveService(FileEncryptionService $files): DownloadArchiveService
    {
        return new DownloadArchiveService(
            $this->createMock(DownloadArchiveRepository::class),
            $this->createMock(SharedFileRepository::class),
            $this->createMock(FolderRepository::class),
            $this->createMock(FolderTreeService::class),
            new FolderZipService(),
            $files,
            $this->createMock(EntityManagerInterface::class),
            new DatabaseConnectionGuardian($this->createMock(ManagerRegistry::class), new NullLogger()),
        );
    }

    /**
     * @brief Build controller with in-memory cache for one-time download tickets.
     * @return PublicDownloadController
     * @date 2026-04-28
     * @author Stephane H.
     */
    private function makeController(
        PublicDownloadTotpService $totp,
        SharedFileRepository $repo,
        FileEncryptionService $files,
    ): PublicDownloadController {
        return new PublicDownloadController(
            $totp,
            $repo,
            $this->createMock(FolderRepository::class),
            $files,
            $this->makeDownloadArchiveService($files),
            $this->createMock(DownloadArchiveRepository::class),
            new PublicLandingAccessService(),
            new PublicSharePreAuthTokenService('phpunit-preauth-secret', 900),
            new PublicSharePasswordCredentialService($this->createMock(UserPasswordHasherInterface::class)),
            new PublicSharePasswordRateLimiterService(new ArrayAdapter()),
            new ArrayAdapter(),
            $this->createMock(TranslatorInterface::class),
            new DownloadGrantService('phpunit-grant-secret', 3600),
            new EncryptedRangeReader($files),
            3145728,
            7200,
        );
    }

    /**
     * @brief Ensure public download is blocked without valid TOTP.
     * @param void No input parameter.
     * @return void
     * @date 2026-04-22
     * @author Stephane H.
     */
    public function testDownloadDeniedWithoutValidTotp(): void
    {
        $totpService = $this->createMock(PublicDownloadTotpService::class);
        $challenge = new PublicDownloadChallenge(
            'token-1',
            'friend@example.com',
            '123456',
            (new DateTimeImmutable())->add(new DateInterval('PT10M'))
        );
        $totpService->method('createChallenge')->willReturn($challenge);
        $totpService->method('verifyChallenge')->willReturn(false);
        $totpService->method('findChallengeById')->willReturn($challenge);
        $sharedFileRepository = $this->createMock(SharedFileRepository::class);
        $sharedFileRepository->method('findOneByPublicToken')->willReturn(new SharedFile(1, __FILE__, 'public', 'token-1'));

        $controller = $this->makeController(
            $totpService,
            $sharedFileRepository,
            $this->createMock(FileEncryptionService::class)
        );

        $challengeResponse = $controller->createChallenge(new Request(content: json_encode([
            'publicToken' => 'token-1',
            'email' => 'friend@example.com',
        ], JSON_THROW_ON_ERROR)));
        self::assertSame(201, $challengeResponse->getStatusCode());

        $request = new Request(content: json_encode([
            'challengeId' => 1,
            'inputCode' => '000000',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->verifyChallenge($request);

        self::assertSame(401, $response->getStatusCode());
    }

    /**
     * @brief Ensure payload validation returns bad request.
     * @param void No input parameter.
     * @return void
     * @date 2026-04-24
     * @author Stephane H.
     */
    public function testDownloadRejectsInvalidPayload(): void
    {
        $controller = $this->makeController(
            $this->createMock(PublicDownloadTotpService::class),
            $this->createMock(SharedFileRepository::class),
            $this->createMock(FileEncryptionService::class)
        );

        $response = $controller->createChallenge(new Request(content: '{}'));
        self::assertSame(400, $response->getStatusCode());
    }

    /**
     * @brief Ensure challenge creation is throttled on cooldown.
     * @param void No input parameter.
     * @return void
     * @date 2026-04-26
     * @author Stephane H.
     */
    public function testChallengeCooldownReturnsTooManyRequests(): void
    {
        $totpService = $this->createMock(PublicDownloadTotpService::class);
        $totpService->method('createChallenge')->willThrowException(new \RuntimeException('download.challenge.cooldown'));
        $sharedFileRepository = $this->createMock(SharedFileRepository::class);
        $sharedFileRepository->method('findOneByPublicToken')->willReturn(new SharedFile(1, __FILE__, 'public', 'token-1'));

        $controller = $this->makeController(
            $totpService,
            $sharedFileRepository,
            $this->createMock(FileEncryptionService::class)
        );

        $response = $controller->createChallenge(new Request(content: json_encode([
            'publicToken' => 'token-1',
            'email' => 'friend@example.com',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(429, $response->getStatusCode());
    }

    /**
     * @brief Ensure valid challenge flow authorizes, returns download key and payload.
     * @param void No input parameter.
     * @return void
     * @date 2026-04-28
     * @author Stephane H.
     */
    public function testValidChallengeAuthorizesDownload(): void
    {
        $totpService = $this->createMock(PublicDownloadTotpService::class);
        $challenge = new PublicDownloadChallenge(
            'token-1',
            'friend@example.com',
            '123456',
            (new DateTimeImmutable())->add(new DateInterval('PT10M'))
        );
        $idProp = new ReflectionProperty($challenge, 'id');
        $idProp->setAccessible(true);
        $idProp->setValue($challenge, 1);
        $totpService->method('findChallengeById')->willReturn($challenge);
        $totpService->method('verifyChallenge')->willReturn(true);
        $sharedFileRepository = $this->createMock(SharedFileRepository::class);
        $sharedFileRepository->method('findOneByPublicToken')->willReturn(new SharedFile(1, __FILE__, 'public', 'token-1'));
        $fileEncryptionService = $this->createMock(FileEncryptionService::class);
        $fileEncryptionService->method('decryptFromStorage')->willReturn('decrypted-content');

        $controller = $this->makeController(
            $totpService,
            $sharedFileRepository,
            $fileEncryptionService
        );

        $response = $controller->verifyChallenge(new Request(content: json_encode([
            'challengeId' => 1,
            'inputCode' => '123456',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertIsArray($data);
        self::assertArrayHasKey('downloadKey', $data);
        self::assertArrayHasKey('fileName', $data);
        self::assertArrayHasKey('contentBase64', $data);
        self::assertArrayNotHasKey('useNative', $data);
        self::assertArrayNotHasKey('useManager', $data);
    }

    /**
     * @brief A payload above the inline cap is never returned as base64.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testLargeFileOmitsInlineBase64(): void
    {
        $totpService = $this->createMock(PublicDownloadTotpService::class);
        $challenge = new PublicDownloadChallenge(
            'token-large',
            'friend@example.com',
            '123456',
            (new DateTimeImmutable())->add(new DateInterval('PT10M'))
        );
        $idProp = new ReflectionProperty($challenge, 'id');
        $idProp->setAccessible(true);
        $idProp->setValue($challenge, 2);
        $totpService->method('findChallengeById')->willReturn($challenge);
        $totpService->method('verifyChallenge')->willReturn(true);
        $sharedFileRepository = $this->createMock(SharedFileRepository::class);
        $sharedFileRepository->method('findOneByPublicToken')->willReturn(new SharedFile(
            1,
            __FILE__,
            'public',
            'token-large',
            'clip.bin',
            3145729,
        ));
        $fileEncryptionService = $this->createMock(FileEncryptionService::class);
        $fileEncryptionService->expects(self::never())->method('decryptFromStorage');

        $controller = $this->makeController(
            $totpService,
            $sharedFileRepository,
            $fileEncryptionService
        );

        $response = $controller->verifyChallenge(new Request(content: json_encode([
            'challengeId' => 2,
            'inputCode' => '123456',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertIsArray($data);
        self::assertArrayNotHasKey('contentBase64', $data);
        self::assertTrue($data['inlinePayloadOmitted'] ?? false);
        self::assertSame(3145729, $data['bytes'] ?? null);
        self::assertStringContainsString('/dl/file/', (string) ($data['downloadUrl'] ?? ''));
    }

    /**
     * @brief A pre-auth token cannot open the password step once the challenge is verified.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testVerifiedChallengeRejectsReplayOfPreAuthToken(): void
    {
        $challenge = new PublicDownloadChallenge(
            'token-1',
            'friend@example.com',
            '123456',
            (new DateTimeImmutable())->add(new DateInterval('PT10M')),
        );
        $idProp = new ReflectionProperty($challenge, 'id');
        $idProp->setValue($challenge, 7);
        $challenge->markEmailChallengeVerified();
        $totpService = $this->createMock(PublicDownloadTotpService::class);
        $totpService->method('findChallengeById')->willReturn($challenge);
        $token = (new PublicSharePreAuthTokenService('phpunit-preauth-secret', 900))->mint(7, 'token-1');
        $controller = $this->makeController(
            $totpService,
            $this->createMock(SharedFileRepository::class),
            $this->createMock(FileEncryptionService::class),
        );

        $response = $controller->verifySharePassword(new Request(content: json_encode([
            'preAuthToken' => $token,
            'sharePassword' => 'secret',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(400, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true);
        self::assertIsArray($payload);
        self::assertSame('download.share_password.preauth_invalid', $payload['message'] ?? null);
    }
}
