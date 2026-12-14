<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * @brief Store vault envelopes and per-grantee file-key envelopes.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class Version20261210140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the client vault columns and zk_file_grant_key.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD zk_vault_salt VARCHAR(32) DEFAULT NULL, ADD zk_vault_memory_kib INT DEFAULT NULL, ADD zk_vault_iterations INT DEFAULT NULL, ADD zk_vault_parallelism INT DEFAULT NULL, ADD zk_vault_wrap VARCHAR(128) DEFAULT NULL, ADD zk_x25519_public VARCHAR(64) DEFAULT NULL, ADD zk_x25519_private_wrap VARCHAR(128) DEFAULT NULL');
        $this->addSql('ALTER TABLE zk_file_key ADD share_salt VARCHAR(32) DEFAULT NULL, ADD share_memory_kib INT DEFAULT NULL, ADD share_iterations INT DEFAULT NULL, ADD share_parallelism INT DEFAULT NULL, ADD share_wrap VARCHAR(128) DEFAULT NULL');
        $this->addSql('CREATE TABLE zk_file_grant_key (id INT AUTO_INCREMENT NOT NULL, shared_file_id INT NOT NULL, grantee_user_id INT NOT NULL, envelope VARCHAR(160) NOT NULL, UNIQUE INDEX uniq_zk_file_grant_key_pair (shared_file_id, grantee_user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE zk_file_grant_key');
        $this->addSql('ALTER TABLE zk_file_key DROP share_salt, DROP share_memory_kib, DROP share_iterations, DROP share_parallelism, DROP share_wrap');
        $this->addSql('ALTER TABLE app_user DROP zk_vault_salt, DROP zk_vault_memory_kib, DROP zk_vault_iterations, DROP zk_vault_parallelism, DROP zk_vault_wrap, DROP zk_x25519_public, DROP zk_x25519_private_wrap');
    }
}
