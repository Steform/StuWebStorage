<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * @brief Persistent remember-me tokens, and a holder secret on download leases.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class Version20261210180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store remember-me series and bind a download grant to a browser holder.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE rememberme_token (series CHAR(88) NOT NULL, value CHAR(88) NOT NULL, lastUsed DATETIME NOT NULL, class VARCHAR(100) DEFAULT \'\' NOT NULL, username VARCHAR(200) NOT NULL, PRIMARY KEY(series)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE download_transfer_lease ADD holder VARCHAR(64) DEFAULT \'\' NOT NULL, ADD holder_since DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE download_transfer_lease DROP holder, DROP holder_since');
        $this->addSql('DROP TABLE rememberme_token');
    }
}
