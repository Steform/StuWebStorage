<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Download;

use App\Entity\DownloadTransferLease;
use App\Repository\DownloadTransferLeaseRepository;
use App\Service\Download\DownloadGrantService;
use App\Service\Download\DownloadTransferLeaseService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief Sliding lease, hard cap and ACL checks for v2 download grants.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class DownloadTransferLeaseServiceTest extends TestCase
{
    private const SLIDE = 604800;

    private const HARD_CAP = 7776000;

    private const ISSUED_AT = 1_700_000_000;

    /**
     * @brief Build a grant service and a lease service sharing an in-memory repository.
     * @param array<string, DownloadTransferLease> $store Lease rows keyed by jti.
     * @param int $saves Number of repository writes.
     * @return array{0: DownloadGrantService, 1: DownloadTransferLeaseService}
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function services(array &$store, int &$saves, int $slide = self::SLIDE, int $hardCap = self::HARD_CAP): array
    {
        $repository = $this->createMock(DownloadTransferLeaseRepository::class);
        $repository->method('findOneByJti')->willReturnCallback(
            static function (string $jti) use (&$store): ?DownloadTransferLease {
                return $store[$jti] ?? null;
            },
        );
        $repository->method('save')->willReturnCallback(
            static function (DownloadTransferLease $lease) use (&$store, &$saves): void {
                $store[$lease->getJti()] = $lease;
                ++$saves;
            },
        );

        $grants = new DownloadGrantService('lease-secret', $slide, $hardCap);
        $grants->pinClock(self::ISSUED_AT);

        return [$grants, new DownloadTransferLeaseService($repository, $slide)];
    }

    /**
     * @brief A Range six days after the last request is allowed and pushes the lease.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testRangeAfterSixIdleDaysSlidesTheLease(): void
    {
        $store = [];
        $saves = 0;
        [$grants, $leases] = $this->services($store, $saves);
        $grant = $grants->parse($grants->mint(DownloadGrantService::KIND_FILE, '42', DownloadGrantService::ACTOR_USER, '7', '"etag"'));
        self::assertNotNull($grant);

        $first = $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT);
        self::assertTrue($first->allowed);
        self::assertTrue($first->persisted);

        $later = self::ISSUED_AT + (6 * 86400);
        $second = $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, $later);
        self::assertTrue($second->allowed);
        self::assertTrue($second->persisted);
        self::assertSame($later + self::SLIDE, $store[$grant['jti']]->getSoftExpiresAt()->getTimestamp());
    }

    /**
     * @brief A copied grant without the holder cookie fails on the next request.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testCopiedGrantWithoutHolderIsRejectedAfterTheGrace(): void
    {
        $store = [];
        $saves = 0;
        [$grants, $leases] = $this->services($store, $saves);
        $grant = $grants->parse($grants->mint(DownloadGrantService::KIND_FILE, '42', DownloadGrantService::ACTOR_USER, '7', '"etag"'));
        self::assertNotNull($grant);

        $first = $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT, Response::HTTP_FORBIDDEN, '', true);
        self::assertTrue($first->allowed);
        self::assertIsString($first->holder);
        self::assertNotSame('', $first->holder);

        $copiedAtOnce = $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT, Response::HTTP_FORBIDDEN, '', true);
        self::assertFalse($copiedAtOnce->allowed);
        self::assertSame(DownloadTransferLeaseService::ERROR_REPLAY, $copiedAtOnce->errorCode);

        $copied = $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT + 1, Response::HTTP_FORBIDDEN, '', true);
        self::assertFalse($copied->allowed);
        self::assertSame(DownloadTransferLeaseService::ERROR_REPLAY, $copied->errorCode);

        $resumed = $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT + 61, Response::HTTP_FORBIDDEN, (string) $first->holder, true);
        self::assertTrue($resumed->allowed);
    }

    /**
     * @brief Eight days without a request expires the idle lease.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testRangeAfterEightIdleDaysIsRejected(): void
    {
        $store = [];
        $saves = 0;
        [$grants, $leases] = $this->services($store, $saves);
        $grant = $grants->parse($grants->mint(DownloadGrantService::KIND_FILE, '42', DownloadGrantService::ACTOR_USER, '7', '"etag"'));
        self::assertNotNull($grant);
        $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT);

        $later = self::ISSUED_AT + (8 * 86400);
        $decision = $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, $later);
        self::assertFalse($decision->allowed);
        self::assertSame(DownloadTransferLeaseService::ERROR_IDLE_EXPIRED, $decision->errorCode);
        self::assertSame(Response::HTTP_FORBIDDEN, $decision->httpStatus);
        self::assertFalse($decision->persisted);
        self::assertSame(self::ISSUED_AT + self::SLIDE, $store[$grant['jti']]->getSoftExpiresAt()->getTimestamp());
    }

    /**
     * @brief Daily requests stay authorized, and day 91 hits the hard cap.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testDailyRangesStayValidUntilTheHardCap(): void
    {
        $store = [];
        $saves = 0;
        [$grants, $leases] = $this->services($store, $saves);
        $token = $grants->mint(DownloadGrantService::KIND_FILE, '42', DownloadGrantService::ACTOR_USER, '7', '"etag"');
        $grant = $grants->parse($token);
        self::assertNotNull($grant);

        for ($day = 0; $day <= 20; ++$day) {
            $decision = $leases->authorizeRequest(
                $grant,
                '"etag"',
                static fn (): bool => true,
                self::ISSUED_AT + ($day * 86400),
            );
            self::assertTrue($decision->allowed, 'day '.$day);
            self::assertNull($decision->errorCode);
        }

        $grants->pinClock(self::ISSUED_AT + (91 * 86400));
        $expired = $grants->inspect($token);
        self::assertFalse($expired['ok']);
        self::assertSame(DownloadGrantService::ERROR_HARD_EXPIRED, $expired['errorCode']);
    }

    /**
     * @brief Idle expiry is the lease row, not a new signature on the grant.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testSlideIsStoredOnTheLeaseNotInTheSignedToken(): void
    {
        $store = [];
        $saves = 0;
        [$grants, $leases] = $this->services($store, $saves);
        $token = $grants->mint(DownloadGrantService::KIND_FILE, '42', DownloadGrantService::ACTOR_USER, '7', '"etag"');
        $grant = $grants->parse($token);
        self::assertNotNull($grant);
        $hardExpiresAt = $grant['hardExpiresAt'];

        $first = $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT);
        self::assertTrue($first->allowed);
        $store[$grant['jti']]->slide(
            new DateTimeImmutable('@'.self::ISSUED_AT),
            new DateTimeImmutable('@'.(self::ISSUED_AT + 60)),
        );

        $still = $grants->parse($token);
        self::assertNotNull($still);
        self::assertSame($hardExpiresAt, $still['hardExpiresAt']);
        self::assertSame($grant['jti'], $still['jti']);

        $denied = $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT + 61);
        self::assertFalse($denied->allowed);
        self::assertSame(Response::HTTP_FORBIDDEN, $denied->httpStatus);
        self::assertSame(DownloadTransferLeaseService::ERROR_IDLE_EXPIRED, $denied->errorCode);
        self::assertFalse($denied->persisted);

        $grants->pinClock(self::ISSUED_AT + 61);
        $fresh = $grants->parse($grants->mint(DownloadGrantService::KIND_FILE, '42', DownloadGrantService::ACTOR_USER, '7', '"etag"'));
        self::assertNotNull($fresh);
        self::assertNotSame($grant['jti'], $fresh['jti']);
        $allowed = $leases->authorizeRequest($fresh, '"etag"', static fn (): bool => true, self::ISSUED_AT + 61);
        self::assertTrue($allowed->allowed);
    }

    /**
     * @brief A failed ACL check does not extend the lease.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testAclFailureDoesNotSlide(): void
    {
        $store = [];
        $saves = 0;
        [$grants, $leases] = $this->services($store, $saves);
        $grant = $grants->parse($grants->mint(DownloadGrantService::KIND_FILE, '42', DownloadGrantService::ACTOR_USER, '7', '"etag"'));
        self::assertNotNull($grant);
        $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT);
        $soft = $store[$grant['jti']]->getSoftExpiresAt()->getTimestamp();

        $decision = $leases->authorizeRequest(
            $grant,
            '"etag"',
            static fn (): bool => false,
            self::ISSUED_AT + (6 * 86400),
        );
        self::assertFalse($decision->allowed);
        self::assertSame(Response::HTTP_FORBIDDEN, $decision->httpStatus);
        self::assertNull($decision->errorCode);
        self::assertFalse($decision->persisted);
        self::assertSame($soft, $store[$grant['jti']]->getSoftExpiresAt()->getTimestamp());
        self::assertSame(1, $saves);
    }

    /**
     * @brief A changed strong ETag is a conflict and does not extend the lease.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testFingerprintMismatchDoesNotSlide(): void
    {
        $store = [];
        $saves = 0;
        [$grants, $leases] = $this->services($store, $saves);
        $grant = $grants->parse($grants->mint(DownloadGrantService::KIND_FILE, '42', DownloadGrantService::ACTOR_USER, '7', '"etag"'));
        self::assertNotNull($grant);
        $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT);
        $soft = $store[$grant['jti']]->getSoftExpiresAt()->getTimestamp();

        $decision = $leases->authorizeRequest($grant, '"other"', static fn (): bool => true, self::ISSUED_AT + 10);
        self::assertFalse($decision->allowed);
        self::assertSame(Response::HTTP_CONFLICT, $decision->httpStatus);
        self::assertSame(DownloadTransferLeaseService::ERROR_FINGERPRINT_MISMATCH, $decision->errorCode);
        self::assertSame($soft, $store[$grant['jti']]->getSoftExpiresAt()->getTimestamp());
        self::assertSame(1, $saves);
    }

    /**
     * @brief Close Range requests do not write the lease again.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testRapidRangeRequestsDoNotRewriteTheLease(): void
    {
        $store = [];
        $saves = 0;
        [$grants, $leases] = $this->services($store, $saves);
        $grant = $grants->parse($grants->mint(DownloadGrantService::KIND_FILE, '42', DownloadGrantService::ACTOR_USER, '7', '"etag"'));
        self::assertNotNull($grant);

        for ($offset = 0; $offset < 10; ++$offset) {
            $decision = $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT + $offset);
            self::assertTrue($decision->allowed);
        }

        self::assertSame(1, $saves);
        self::assertSame(self::ISSUED_AT + self::SLIDE, $store[$grant['jti']]->getSoftExpiresAt()->getTimestamp());
    }

    /**
     * @brief The sliding expiry never passes the signed hard cap.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testSlideStopsAtTheHardCap(): void
    {
        $store = [];
        $saves = 0;
        [$grants, $leases] = $this->services($store, $saves, 100, 250);
        $grant = $grants->parse($grants->mint(DownloadGrantService::KIND_FILE, '42', DownloadGrantService::ACTOR_USER, '7', '"etag"'));
        self::assertNotNull($grant);
        self::assertSame(self::ISSUED_AT + 250, $grant['hardExpiresAt']);

        $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT);
        $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT + 80);
        $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT + 160);

        self::assertSame(self::ISSUED_AT + 250, $store[$grant['jti']]->getSoftExpiresAt()->getTimestamp());
    }

    /**
     * @brief The default 48-hour idle window allows two ranges, then rejects a later first use.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testDefaultSlideAllowsTwoRangesThenExpires(): void
    {
        $store = [];
        $saves = 0;
        $repository = $this->createMock(DownloadTransferLeaseRepository::class);
        $repository->method('findOneByJti')->willReturnCallback(
            static function (string $jti) use (&$store): ?DownloadTransferLease {
                return $store[$jti] ?? null;
            },
        );
        $repository->method('save')->willReturnCallback(
            static function (DownloadTransferLease $lease) use (&$store, &$saves): void {
                $store[$lease->getJti()] = $lease;
                ++$saves;
            },
        );
        $grants = new DownloadGrantService('lease-secret');
        $grants->pinClock(self::ISSUED_AT);
        $leases = new DownloadTransferLeaseService($repository);
        $grant = $grants->parse($grants->mint(DownloadGrantService::KIND_FILE, '42', DownloadGrantService::ACTOR_USER, '7', '"etag"'));
        self::assertNotNull($grant);

        $first = $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT);
        $second = $leases->authorizeRequest($grant, '"etag"', static fn (): bool => true, self::ISSUED_AT + 3600);
        self::assertTrue($first->allowed);
        self::assertTrue($second->allowed);

        $lateGrant = $grants->parse($grants->mint(DownloadGrantService::KIND_FILE, '43', DownloadGrantService::ACTOR_USER, '7', '"etag"'));
        self::assertNotNull($lateGrant);
        $late = $leases->authorizeRequest($lateGrant, '"etag"', static fn (): bool => true, self::ISSUED_AT + 172801);
        self::assertFalse($late->allowed);
        self::assertSame(DownloadTransferLeaseService::ERROR_IDLE_EXPIRED, $late->errorCode);
    }
}
