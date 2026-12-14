<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Auth;

use App\Entity\LoginTotpChallenge;
use App\Repository\LoginTotpChallengeRepository;
use App\Service\Auth\TotpChallengeService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @brief Five wrong login codes consume the challenge. A short code is not one of those five.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class LoginTotpFailureCapTest extends TestCase
{
    /**
     * @brief Four wrong codes leave the right code usable. Five wrong codes burn it.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testFifthWrongCodeConsumesTheChallenge(): void
    {
        [$service, $box] = $this->service();
        $service->createLoginChallenge('ada@example.com', '123456');
        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            self::assertFalse($service->validateLoginChallenge('ada@example.com', '000000'));
        }
        self::assertTrue($service->validateLoginChallenge('ada@example.com', '123456'));
        self::assertTrue($box->challenge->isConsumed());

        [$burned, $burnedBox] = $this->service();
        $burned->createLoginChallenge('ada@example.com', '123456');
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            self::assertFalse($burned->validateLoginChallenge('ada@example.com', '000000'));
        }
        self::assertTrue($burnedBox->challenge->isConsumed());
        self::assertFalse($burned->validateLoginChallenge('ada@example.com', '123456'));
    }

    /**
     * @brief A code that is not six digits does not advance the failure count.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testShortCodeIsNotCounted(): void
    {
        [$service, $box] = $this->service();
        $service->createLoginChallenge('ada@example.com', '123456');
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            self::assertFalse($service->validateLoginChallenge('ada@example.com', '12'));
        }
        self::assertSame(0, $box->challenge->getFailedAttemptCount());
        self::assertFalse($box->challenge->isConsumed());
        self::assertTrue($service->validateLoginChallenge('ada@example.com', '123456'));
    }

    /**
     * @brief Resend keeps the sixty-second cooldown and does not clear failures already counted.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testResendKeepsCooldownAndFailureCount(): void
    {
        [$cooled] = $this->service(60, 3);
        $cooled->createLoginChallenge('ada@example.com', '123456');
        try {
            $cooled->resendLoginChallenge('ada@example.com');
            self::fail('A resend inside the cooldown must fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('auth.totp.challenge.cooldown', $exception->getMessage());
        }

        [$service, $box] = $this->service(0, 3);
        $service->createLoginChallenge('ada@example.com', '123456');
        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            self::assertFalse($service->validateLoginChallenge('ada@example.com', '000000'));
        }
        $replacement = $service->resendLoginChallenge('ada@example.com');
        self::assertSame(4, $box->challenge->getFailedAttemptCount());
        self::assertFalse($service->validateLoginChallenge('ada@example.com', '000000'));
        self::assertTrue($box->challenge->isConsumed());
        self::assertFalse($service->validateLoginChallenge('ada@example.com', $replacement));
    }

    /**
     * @brief Build a service that keeps the latest challenge in memory.
     * @param int $cooldownSeconds Resend cooldown.
     * @param int $maxResendCount Maximum resends.
     * @return array{0: TotpChallengeService, 1: \stdClass}
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function service(int $cooldownSeconds = 0, int $maxResendCount = 3): array
    {
        $box = new \stdClass();
        $box->challenge = null;
        $repository = $this->createMock(LoginTotpChallengeRepository::class);
        $repository->method('findLatestActiveByIdentity')->willReturnCallback(
            static function () use ($box): ?LoginTotpChallenge {
                $held = $box->challenge;

                return $held instanceof LoginTotpChallenge && !$held->isConsumed() ? $held : null;
            },
        );
        $repository->method('findLatestPendingByIdentity')->willReturnCallback(
            static function () use ($box): ?LoginTotpChallenge {
                $held = $box->challenge;

                return $held instanceof LoginTotpChallenge && !$held->isConsumed() ? $held : null;
            },
        );
        $users = $this->createMock(EntityRepository::class);
        $users->method('findOneBy')->willReturn(null);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(static function (object $entity) use ($box): void {
            if ($entity instanceof LoginTotpChallenge) {
                $box->challenge = $entity;
            }
        });
        $entityManager->method('getRepository')->willReturn($users);

        return [new TotpChallengeService($repository, $entityManager, 300, $cooldownSeconds, $maxResendCount), $box];
    }
}
