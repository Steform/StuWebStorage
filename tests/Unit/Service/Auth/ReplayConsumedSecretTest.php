<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Auth;

use App\Entity\LoginTotpChallenge;
use App\Entity\PasswordResetRequest;
use App\Entity\User;
use App\Entity\UserInvitationToken;
use App\Repository\LoginTotpChallengeRepository;
use App\Repository\PasswordResetRequestRepository;
use App\Repository\UserInvitationTokenRepository;
use App\Service\Admin\TrustedDeviceAdminService;
use App\Service\Auth\TotpChallengeService;
use App\Service\Auth\UserInvitationService;
use App\Service\Auth\UserPasswordResetService;
use App\Service\Notification\InvitationEmailNotificationService;
use App\Service\Notification\PasswordResetEmailNotificationService;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * @brief A secret that already succeeded cannot be submitted again.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class ReplayConsumedSecretTest extends TestCase
{
    /**
     * @brief The accepted login code fails on the second submit, and the code from before a resend fails too.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testLoginCodeIsSingleUseAndResendReplacesIt(): void
    {
        $held = null;
        $repository = $this->createMock(LoginTotpChallengeRepository::class);
        $repository->method('findLatestActiveByIdentity')->willReturnCallback(
            static function () use (&$held): ?LoginTotpChallenge {
                return $held instanceof LoginTotpChallenge && !$held->isConsumed() ? $held : null;
            },
        );
        $repository->method('findLatestPendingByIdentity')->willReturnCallback(
            static function () use (&$held): ?LoginTotpChallenge {
                return $held instanceof LoginTotpChallenge && !$held->isConsumed() ? $held : null;
            },
        );
        $users = $this->createMock(EntityRepository::class);
        $users->method('findOneBy')->willReturn(null);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(static function (object $entity) use (&$held): void {
            if ($entity instanceof LoginTotpChallenge) {
                $held = $entity;
            }
        });
        $entityManager->method('getRepository')->willReturn($users);
        $service = new TotpChallengeService($repository, $entityManager, 300, 0, 3);

        $service->createLoginChallenge('ada@example.com', '123456');
        self::assertFalse($service->validateLoginChallenge('ada@example.com', '000000'));
        self::assertTrue($service->validateLoginChallenge('ada@example.com', '123456'));
        self::assertFalse($service->validateLoginChallenge('ada@example.com', '123456'));

        $held = null;
        $service->createLoginChallenge('ada@example.com', '111111');
        $replacement = $service->resendLoginChallenge('ada@example.com');
        self::assertNotSame('111111', $replacement);
        self::assertFalse($service->validateLoginChallenge('ada@example.com', '111111'));
        self::assertTrue($service->validateLoginChallenge('ada@example.com', $replacement));
        self::assertFalse($service->validateLoginChallenge('ada@example.com', $replacement));
    }

    /**
     * @brief A consumed password-reset token cannot complete a second reset.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testConsumedPasswordResetIsRefused(): void
    {
        $plain = 'reset-token';
        $request = new PasswordResetRequest(
            4,
            hash('sha256', $plain),
            (new DateTimeImmutable())->add(new DateInterval('PT1H')),
        );
        $repository = $this->createMock(PasswordResetRequestRepository::class);
        $repository->method('findActiveByTokenHash')->willReturnCallback(
            static function () use ($request): ?PasswordResetRequest {
                return $request->isConsumed() ? null : $request;
            },
        );
        $service = new UserPasswordResetService(
            $this->entityManagerWithActiveUser(),
            $repository,
            $this->passwordHasher(),
            $this->createMock(UrlGeneratorInterface::class),
            $this->createMock(PasswordResetEmailNotificationService::class),
            $this->createMock(TrustedDeviceAdminService::class),
        );

        self::assertNotNull($service->completePasswordReset($plain, 'new-password-1'));
        self::assertTrue($request->isConsumed());
        self::assertNull($service->completePasswordReset($plain, 'new-password-2'));
    }

    /**
     * @brief A consumed invitation token cannot activate the account again.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testConsumedInvitationIsRefused(): void
    {
        $plain = 'invite-token';
        $now = new DateTimeImmutable();
        $invitation = new UserInvitationToken(
            4,
            'ada@example.com',
            hash('sha256', $plain),
            1,
            $now,
            $now->add(new DateInterval('PT1H')),
        );
        $repository = $this->createMock(UserInvitationTokenRepository::class);
        $repository->method('findActiveByTokenHash')->willReturnCallback(
            static function () use ($invitation): ?UserInvitationToken {
                return $invitation->isConsumed() ? null : $invitation;
            },
        );
        $service = new UserInvitationService(
            $this->entityManagerWithActiveUser(),
            $repository,
            $this->passwordHasher(),
            $this->createMock(UrlGeneratorInterface::class),
            $this->createMock(InvitationEmailNotificationService::class),
            $this->createMock(TrustedDeviceAdminService::class),
        );

        self::assertNotNull($service->activateInvitation($plain, 'new-password-1'));
        self::assertTrue($invitation->isConsumed());
        self::assertNull($service->activateInvitation($plain, 'new-password-2'));
    }

    /**
     * @brief Build an entity manager that resolves one active user.
     * @return EntityManagerInterface
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function entityManagerWithActiveUser(): EntityManagerInterface
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('getId')->willReturn(4);
        $users = $this->createMock(EntityRepository::class);
        $users->method('find')->willReturn($user);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($users);

        return $entityManager;
    }

    /**
     * @brief Build a hasher that returns a fixed string.
     * @return UserPasswordHasherInterface
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function passwordHasher(): UserPasswordHasherInterface
    {
        $hasher = $this->createMock(UserPasswordHasherInterface::class);
        $hasher->method('hashPassword')->willReturn('hashed-password');

        return $hasher;
    }
}
