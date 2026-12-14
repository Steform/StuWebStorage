<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * @brief X25519 envelope of one file key for one grantee. The server cannot open it.
 * @date 2026-12-10
 * @author Stephane H.
 */
#[ORM\Entity]
#[ORM\Table(name: 'zk_file_grant_key')]
#[ORM\UniqueConstraint(name: 'uniq_zk_file_grant_key_pair', columns: ['shared_file_id', 'grantee_user_id'])]
class ZkFileGrantKey
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'shared_file_id', type: 'integer')]
    private int $sharedFileId;

    #[ORM\Column(name: 'grantee_user_id', type: 'integer')]
    private int $granteeUserId;

    /**
     * @brief Base64url of ephemeral public key, IV, tag and ciphertext.
     */
    #[ORM\Column(name: 'envelope', length: 160)]
    private string $envelope;

    /**
     * @brief Store one recipient envelope.
     * @param int $sharedFileId Shared file identifier.
     * @param int $granteeUserId Recipient user identifier.
     * @param string $envelope Base64url envelope.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(int $sharedFileId, int $granteeUserId, string $envelope)
    {
        $this->sharedFileId = $sharedFileId;
        $this->granteeUserId = $granteeUserId;
        $this->envelope = $envelope;
    }

    /**
     * @brief Shared file this envelope belongs to.
     * @return int
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function getSharedFileId(): int
    {
        return $this->sharedFileId;
    }

    /**
     * @brief Recipient of this envelope.
     * @return int
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function getGranteeUserId(): int
    {
        return $this->granteeUserId;
    }

    /**
     * @brief Stored envelope.
     * @return string
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function getEnvelope(): string
    {
        return $this->envelope;
    }

    /**
     * @brief Replace the stored envelope.
     * @param string $envelope Base64url envelope.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function setEnvelope(string $envelope): void
    {
        $this->envelope = $envelope;
    }
}
