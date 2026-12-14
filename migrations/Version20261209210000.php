<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * @brief Widen the public download code column so it can store a password hash.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class Version20261209210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store public download TOTP codes as password hashes.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public_download_challenge CHANGE totp_code totp_code VARCHAR(255) NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public_download_challenge CHANGE totp_code totp_code VARCHAR(16) NOT NULL');
    }
}
