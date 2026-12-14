<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DownloadTransferLeaseRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * @brief Sliding authorization lease for one stable download grant.
 * @date 2026-11-27
 * @author Stephane H.
 */
#[ORM\Entity(repositoryClass: DownloadTransferLeaseRepository::class)]
#[ORM\Table(name: 'download_transfer_lease')]
#[ORM\UniqueConstraint(name: 'uniq_download_transfer_lease_jti', columns: ['jti'])]
class DownloadTransferLease
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(length: 32)]
    private string $jti;

    #[ORM\Column(length: 32)]
    private string $kind;

    #[ORM\Column(name: 'resource_id', length: 128)]
    private string $resourceId;

    #[ORM\Column(name: 'actor_type', length: 32)]
    private string $actorType;

    #[ORM\Column(name: 'actor_id', length: 128)]
    private string $actorId;

    #[ORM\Column(name: 'soft_expires_at', type: 'datetime_immutable')]
    private DateTimeImmutable $softExpiresAt;

    #[ORM\Column(name: 'last_access_at', type: 'datetime_immutable')]
    private DateTimeImmutable $lastAccessAt;

    #[ORM\Column(name: 'hard_expires_at', type: 'datetime_immutable')]
    private DateTimeImmutable $hardExpiresAt;

    #[ORM\Column(length: 64, options: ['default' => ''])]
    private string $holder = '';

    #[ORM\Column(name: 'holder_since', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $holderSince = null;

    /**
     * @brief Create a lease bound to one grant jti.
     * @param string $jti Grant identifier.
     * @param string $kind Resource kind.
     * @param string $resourceId Resource identifier.
     * @param string $actorType Actor type.
     * @param string $actorId Actor identifier.
     * @param DateTimeImmutable $softExpiresAt Sliding expiry.
     * @param DateTimeImmutable $lastAccessAt Last authorized request.
     * @param DateTimeImmutable $hardExpiresAt Signed hard cap.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function __construct(
        string $jti,
        string $kind,
        string $resourceId,
        string $actorType,
        string $actorId,
        DateTimeImmutable $softExpiresAt,
        DateTimeImmutable $lastAccessAt,
        DateTimeImmutable $hardExpiresAt,
    ) {
        $this->jti = $jti;
        $this->kind = $kind;
        $this->resourceId = $resourceId;
        $this->actorType = $actorType;
        $this->actorId = $actorId;
        $this->softExpiresAt = $softExpiresAt;
        $this->lastAccessAt = $lastAccessAt;
        $this->hardExpiresAt = $hardExpiresAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJti(): string
    {
        return $this->jti;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getResourceId(): string
    {
        return $this->resourceId;
    }

    public function getActorType(): string
    {
        return $this->actorType;
    }

    public function getActorId(): string
    {
        return $this->actorId;
    }

    public function getSoftExpiresAt(): DateTimeImmutable
    {
        return $this->softExpiresAt;
    }

    public function getLastAccessAt(): DateTimeImmutable
    {
        return $this->lastAccessAt;
    }

    public function getHardExpiresAt(): DateTimeImmutable
    {
        return $this->hardExpiresAt;
    }

    /**
     * @brief Move the sliding window forward, never past the hard cap.
     * @param DateTimeImmutable $lastAccessAt Request instant.
     * @param DateTimeImmutable $softExpiresAt New sliding expiry.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function slide(DateTimeImmutable $lastAccessAt, DateTimeImmutable $softExpiresAt): void
    {
        $this->lastAccessAt = $lastAccessAt;
        $this->softExpiresAt = $softExpiresAt;
    }

    /**
     * @brief Secret the browser must send back after the grace window.
     * @return string Empty until the first bound request.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function getHolder(): string
    {
        return $this->holder;
    }

    /**
     * @brief Instant the holder secret was issued.
     * @return DateTimeImmutable|null Null until a holder exists.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function getHolderSince(): ?DateTimeImmutable
    {
        return $this->holderSince;
    }

    /**
     * @brief Bind this lease to one browser secret.
     * @param string $holder Hex secret stored for the cookie.
     * @param DateTimeImmutable $since Issue instant.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function hold(string $holder, DateTimeImmutable $since): void
    {
        $this->holder = $holder;
        $this->holderSince = $since;
    }
}
