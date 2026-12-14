<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * @brief Browser proof hash bound to each persistent remember-me series.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class Version20261210190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind each remember-me series to a browser-held proof hash.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE rememberme_token ADD proof_hash CHAR(64) DEFAULT \'\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE rememberme_token DROP proof_hash');
    }
}
