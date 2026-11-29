<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DownloadTransferLease;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @brief Persistence for download transfer leases.
 * @extends ServiceEntityRepository<DownloadTransferLease>
 * @date 2026-11-27
 * @author Stephane H.
 */
class DownloadTransferLeaseRepository extends ServiceEntityRepository
{
    /**
     * @brief Wire the Doctrine registry.
     * @param ManagerRegistry $registry Doctrine registry.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DownloadTransferLease::class);
    }

    /**
     * @brief Find the lease of one grant.
     * @param string $jti Grant identifier.
     * @return DownloadTransferLease|null
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function findOneByJti(string $jti): ?DownloadTransferLease
    {
        return $this->findOneBy(['jti' => $jti]);
    }

    /**
     * @brief Insert or update a lease.
     * @param DownloadTransferLease $lease Lease row.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function save(DownloadTransferLease $lease): void
    {
        $this->getEntityManager()->persist($lease);
        $this->getEntityManager()->flush();
    }
}
