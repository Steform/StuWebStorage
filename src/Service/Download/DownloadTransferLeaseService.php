<?php

declare(strict_types=1);

namespace App\Service\Download;

use App\Entity\DownloadTransferLease;
use App\Repository\DownloadTransferLeaseRepository;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief Sliding lease for a stable v2 download grant.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class DownloadTransferLeaseService
{
    public const ERROR_IDLE_EXPIRED = 'grant_idle_expired';

    public const ERROR_FINGERPRINT_MISMATCH = 'grant_fingerprint_mismatch';

    public const ERROR_LEASE_MISMATCH = 'grant_lease_mismatch';

    public const ERROR_REPLAY = 'grant_replay_rejected';

    /**
     * @brief Wire persistence and the sliding window.
     * @param DownloadTransferLeaseRepository $leaseRepository Lease repository.
     * @param int $slideSeconds Idle window added after an authorized request.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function __construct(
        private readonly DownloadTransferLeaseRepository $leaseRepository,
        private readonly int $slideSeconds = 172800,
    ) {
    }

    /**
     * @brief Check the lease, the fingerprint and the ACL, then slide only when allowed.
     * @param array{kind: string, resourceId: string, actorType: string, actorId: string, jti: string, issuedAt: int, hardExpiresAt: int, fingerprint: string} $grant Parsed grant.
     * @param string $currentFingerprint Strong ETag of the resource at request time.
     * @param callable(): bool $isAllowed ACL check. Called only when the lease and fingerprint are valid.
     * @param int $now Unix timestamp in UTC.
     * @param int $deniedStatus HTTP status when the ACL callback returns false.
     * @param string $presentedHolder Holder cookie for this jti. Empty when the browser has none.
     * @param bool $bindHolder When true, a copied URL is refused as soon as another request already holds the lease.
     * @return DownloadLeaseDecision
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function authorizeRequest(
        array $grant,
        string $currentFingerprint,
        callable $isAllowed,
        int $now,
        int $deniedStatus = Response::HTTP_FORBIDDEN,
        string $presentedHolder = '',
        bool $bindHolder = false,
    ): DownloadLeaseDecision {
        $lease = $this->leaseRepository->findOneByJti($grant['jti']);
        if ($lease instanceof DownloadTransferLease && !$this->matchesGrant($lease, $grant)) {
            return new DownloadLeaseDecision(false, Response::HTTP_FORBIDDEN, self::ERROR_LEASE_MISMATCH, false);
        }

        if ($lease instanceof DownloadTransferLease) {
            if ($lease->getSoftExpiresAt()->getTimestamp() < $now) {
                return new DownloadLeaseDecision(false, Response::HTTP_FORBIDDEN, self::ERROR_IDLE_EXPIRED, false);
            }
        } elseif (($now - $grant['issuedAt']) > $this->slideSeconds) {
            return new DownloadLeaseDecision(false, Response::HTTP_FORBIDDEN, self::ERROR_IDLE_EXPIRED, false);
        }

        if (!$this->sameFingerprint($grant['fingerprint'], $currentFingerprint)) {
            return new DownloadLeaseDecision(false, Response::HTTP_CONFLICT, self::ERROR_FINGERPRINT_MISMATCH, false);
        }

        if (!$isAllowed()) {
            return new DownloadLeaseDecision(false, $deniedStatus, null, false);
        }

        $persisted = $this->slideIfDue($lease, $grant, $now);
        if (!$bindHolder) {
            return new DownloadLeaseDecision(true, Response::HTTP_OK, null, $persisted);
        }

        $bound = $lease ?? $this->leaseRepository->findOneByJti($grant['jti']);
        $holder = $bound instanceof DownloadTransferLease
            ? $this->acceptHolder($bound, $presentedHolder, $now)
            : '';
        if ($holder === null) {
            return new DownloadLeaseDecision(false, Response::HTTP_FORBIDDEN, self::ERROR_REPLAY, $persisted);
        }

        return new DownloadLeaseDecision(true, Response::HTTP_OK, null, $persisted, $holder !== '' ? $holder : null);
    }

    /**
     * @brief Issue or check the browser secret for one lease.
     * @param DownloadTransferLease $lease Lease row for this grant.
     * @param string $presentedHolder Secret from the DLHOLD cookie, or empty.
     * @param int $now Unix timestamp in UTC.
     * @return string|null The secret to send back, or null when the copy is rejected.
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function acceptHolder(DownloadTransferLease $lease, string $presentedHolder, int $now): ?string
    {
        if ($lease->getHolder() === '' || !$lease->getHolderSince() instanceof DateTimeImmutable) {
            $secret = bin2hex(random_bytes(32));
            $lease->hold($secret, $this->at($now));
            $this->leaseRepository->save($lease);

            return $secret;
        }

        if ($presentedHolder !== '' && hash_equals($lease->getHolder(), $presentedHolder)) {
            return $lease->getHolder();
        }

        return null;
    }

    /**
     * @brief Persist a new lease or extend it once the refresh window is reached.
     * @param DownloadTransferLease|null $lease Existing row, if any.
     * @param array{kind: string, resourceId: string, actorType: string, actorId: string, jti: string, hardExpiresAt: int} $grant Parsed grant.
     * @param int $now Unix timestamp in UTC.
     * @return bool Whether a database write happened.
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function slideIfDue(?DownloadTransferLease $lease, array $grant, int $now): bool
    {
        if ($now >= $grant['hardExpiresAt']) {
            return false;
        }

        $softExpiresAt = min($now + $this->slideSeconds, $grant['hardExpiresAt']);
        if ($lease instanceof DownloadTransferLease) {
            $remaining = $lease->getSoftExpiresAt()->getTimestamp() - $now;
            if ($remaining > intdiv($this->slideSeconds, 2)) {
                return false;
            }
            $lease->slide($this->at($now), $this->at($softExpiresAt));
            $this->leaseRepository->save($lease);

            return true;
        }

        $created = new DownloadTransferLease(
            $grant['jti'],
            $grant['kind'],
            $grant['resourceId'],
            $grant['actorType'],
            $grant['actorId'],
            $this->at($softExpiresAt),
            $this->at($now),
            $this->at($grant['hardExpiresAt']),
        );
        try {
            $this->leaseRepository->save($created);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * @brief Constant-time fingerprint comparison that accepts unequal lengths.
     * @param string $expected Fingerprint stored in the grant.
     * @param string $actual Fingerprint of the resource now.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function sameFingerprint(string $expected, string $actual): bool
    {
        if (strlen($expected) !== strlen($actual)) {
            return false;
        }

        return hash_equals($expected, $actual);
    }

    /**
     * @brief Whether the stored control columns still match the signed grant.
     * @param DownloadTransferLease $lease Stored lease.
     * @param array{kind: string, resourceId: string, actorType: string, actorId: string} $grant Parsed grant.
     * @return bool
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function matchesGrant(DownloadTransferLease $lease, array $grant): bool
    {
        return $lease->getKind() === $grant['kind']
            && $lease->getResourceId() === $grant['resourceId']
            && $lease->getActorType() === $grant['actorType']
            && $lease->getActorId() === $grant['actorId'];
    }

    /**
     * @brief Build a UTC instant from a unix timestamp.
     * @param int $unix Unix timestamp.
     * @return DateTimeImmutable
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function at(int $unix): DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.$unix))->setTimezone(new DateTimeZone('UTC'));
    }
}
