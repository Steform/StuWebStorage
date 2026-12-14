<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * @brief Owner envelope of one ZK01 file key. The server cannot open it.
 * @date 2026-12-10
 * @author Stephane H.
 */
#[ORM\Entity]
#[ORM\Table(name: 'zk_file_key')]
#[ORM\UniqueConstraint(name: 'uniq_zk_file_key_file', columns: ['shared_file_id'])]
class ZkFileKey
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'shared_file_id', type: 'integer')]
    private int $sharedFileId;

    /**
     * @brief Base64url, without padding, of the 61-byte AES-256-GCM envelope.
     */
    #[ORM\Column(name: 'owner_wrap', length: 128)]
    private string $ownerWrap;

    #[ORM\Column(name: 'share_salt', length: 32, nullable: true)]
    private ?string $shareSalt = null;

    #[ORM\Column(name: 'share_memory_kib', type: 'integer', nullable: true)]
    private ?int $shareMemoryKib = null;

    #[ORM\Column(name: 'share_iterations', type: 'integer', nullable: true)]
    private ?int $shareIterations = null;

    #[ORM\Column(name: 'share_parallelism', type: 'integer', nullable: true)]
    private ?int $shareParallelism = null;

    #[ORM\Column(name: 'share_wrap', length: 128, nullable: true)]
    private ?string $shareWrap = null;

    /**
     * @brief Store the owner envelope for one file.
     * @param int $sharedFileId Shared file identifier.
     * @param string $ownerWrap Base64url envelope.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(int $sharedFileId, string $ownerWrap)
    {
        $this->sharedFileId = $sharedFileId;
        $this->ownerWrap = $ownerWrap;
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
     * @brief Replace the stored envelope.
     * @param string $ownerWrap Base64url envelope.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function setOwnerWrap(string $ownerWrap): void
    {
        $this->ownerWrap = $ownerWrap;
    }

    /**
     * @brief Owner envelope, base64url without padding.
     * @return string
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function getOwnerWrap(): string
    {
        return $this->ownerWrap;
    }

    /**
     * @brief Share-password envelope, or null when the link has no password.
     * @return string|null
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function getShareWrap(): ?string
    {
        return $this->shareWrap;
    }

    /**
     * @brief Store the Argon2id wrap of the file key. The password is not stored.
     * @param string $salt Base64url salt.
     * @param int $memoryKib Memory cost in kibibytes.
     * @param int $iterations Iteration count.
     * @param int $parallelism Lane count.
     * @param string $wrap Base64url envelope.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function setSharePasswordWrap(string $salt, int $memoryKib, int $iterations, int $parallelism, string $wrap): void
    {
        $this->shareSalt = $salt;
        $this->shareMemoryKib = $memoryKib;
        $this->shareIterations = $iterations;
        $this->shareParallelism = $parallelism;
        $this->shareWrap = $wrap;
    }

    /**
     * @brief Drop the share-password envelope.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function clearSharePasswordWrap(): void
    {
        $this->shareSalt = null;
        $this->shareMemoryKib = null;
        $this->shareIterations = null;
        $this->shareParallelism = null;
        $this->shareWrap = null;
    }
}
