<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * @brief Count wrong login codes on the pending challenge.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class Version20261209220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add failed_attempt_count to login_totp_challenge.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE login_totp_challenge ADD failed_attempt_count INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE login_totp_challenge DROP failed_attempt_count');
    }
}
