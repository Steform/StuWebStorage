<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\PublicDownloadChallenge;
use App\Service\Share\PublicSharePasswordRateLimiterService;
use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * @brief Public download codes are hashed, and a legacy plaintext row still verifies once.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class PublicDownloadChallengeCodeTest extends TestCase
{
    /**
     * @brief A new challenge stores a hash, accepts the code once, and rejects the replay.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testNewCodeIsHashedAndSingleUse(): void
    {
        $now = new DateTimeImmutable();
        $challenge = new PublicDownloadChallenge(
            'token-1',
            'ada@example.com',
            '123456',
            $now->add(new DateInterval('PT10M')),
        );
        $stored = $this->storedCode($challenge);

        self::assertNotSame('123456', $stored);
        self::assertStringNotContainsString('123456', $stored);
        self::assertTrue($challenge->verify('123456', $now));
        self::assertFalse($challenge->verify('123456', $now));
    }

    /**
     * @brief A row that still holds the six digits verifies until it is consumed.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testLegacyPlaintextCodeStillVerifies(): void
    {
        $now = new DateTimeImmutable();
        $challenge = new PublicDownloadChallenge(
            'token-1',
            'ada@example.com',
            '000000',
            $now->add(new DateInterval('PT10M')),
        );
        $property = new ReflectionProperty(PublicDownloadChallenge::class, 'totpCode');
        $property->setValue($challenge, '654321');

        self::assertTrue($challenge->verify('654321', $now));
        self::assertFalse($challenge->verify('654321', $now));
    }

    /**
     * @brief Resend replaces the stored hash. The previous code no longer matches.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testResendStoresANewHash(): void
    {
        $now = new DateTimeImmutable();
        $challenge = new PublicDownloadChallenge(
            'token-1',
            'ada@example.com',
            '123456',
            $now->add(new DateInterval('PT10M')),
        );
        $challenge->resend('222333', $now->add(new DateInterval('PT10M')), $now);
        $stored = $this->storedCode($challenge);

        self::assertStringNotContainsString('222333', $stored);
        self::assertFalse($challenge->verifyTotpCodeOnly('123456', $now));
        self::assertSame(1, $challenge->getAttemptCount());
        self::assertTrue($challenge->verifyTotpCodeOnly('222333', $now));
        self::assertSame(1, $challenge->getAttemptCount());
        self::assertFalse($challenge->isVerified());
    }

    /**
     * @brief Four wrong public codes still leave the right code usable. The fifth closes the challenge.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testFifthWrongPublicCodeClosesTheChallenge(): void
    {
        $now = new DateTimeImmutable();
        $open = $this->challenge($now);
        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            self::assertFalse($open->verify('000000', $now));
        }
        self::assertTrue($open->verify('123456', $now));
        self::assertTrue($open->isVerified());

        $closed = $this->challenge($now);
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            self::assertFalse($closed->verify('000000', $now));
        }
        self::assertFalse($closed->verify('123456', $now));
        self::assertFalse($closed->isVerified());

        $codeOnly = $this->challenge($now);
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            self::assertFalse($codeOnly->verifyTotpCodeOnly('000000', $now));
        }
        self::assertFalse($codeOnly->verifyTotpCodeOnly('123456', $now));
        self::assertFalse($codeOnly->isVerified());
    }

    /**
     * @brief Three wrong share passwords still lock the next try for 300 seconds.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testSharePasswordLockStaysAtThreeFailures(): void
    {
        $limiter = new PublicSharePasswordRateLimiterService(new ArrayAdapter());
        $limiter->recordFailure('token-1', '192.0.2.50');
        $limiter->recordFailure('token-1', '192.0.2.50');
        self::assertFalse($limiter->isLocked('token-1', '192.0.2.50'));
        $limiter->recordFailure('token-1', '192.0.2.50');
        self::assertTrue($limiter->isLocked('token-1', '192.0.2.50'));
    }

    /**
     * @brief Build a challenge whose plaintext code is 123456.
     * @param DateTimeImmutable $now Current time.
     * @return PublicDownloadChallenge
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function challenge(DateTimeImmutable $now): PublicDownloadChallenge
    {
        return new PublicDownloadChallenge(
            'token-1',
            'ada@example.com',
            '123456',
            $now->add(new DateInterval('PT10M')),
        );
    }

    /**
     * @brief Read the persisted code column.
     * @param PublicDownloadChallenge $challenge Challenge under test.
     * @return string Stored value.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function storedCode(PublicDownloadChallenge $challenge): string
    {
        $property = new ReflectionProperty(PublicDownloadChallenge::class, 'totpCode');

        return (string) $property->getValue($challenge);
    }
}
