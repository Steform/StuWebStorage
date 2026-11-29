<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * @brief Create the sliding download transfer lease table.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class Version20261127180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create download_transfer_lease for stable v2 download grants.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE download_transfer_lease (
            id INT AUTO_INCREMENT NOT NULL,
            jti VARCHAR(32) NOT NULL,
            kind VARCHAR(32) NOT NULL,
            resource_id VARCHAR(128) NOT NULL,
            actor_type VARCHAR(32) NOT NULL,
            actor_id VARCHAR(128) NOT NULL,
            soft_expires_at DATETIME NOT NULL,
            last_access_at DATETIME NOT NULL,
            hard_expires_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_download_transfer_lease_jti (jti),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE download_transfer_lease');
    }
}
