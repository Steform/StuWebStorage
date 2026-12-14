<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * @brief Mark client-encrypted files and store the owner key envelope.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add shared_file.storage_format and zk_file_key.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE shared_file ADD storage_format VARCHAR(16) DEFAULT 'server' NOT NULL");
        $this->addSql('CREATE TABLE zk_file_key (id INT AUTO_INCREMENT NOT NULL, shared_file_id INT NOT NULL, owner_wrap VARCHAR(128) NOT NULL, UNIQUE INDEX uniq_zk_file_key_file (shared_file_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE zk_file_key');
        $this->addSql('ALTER TABLE shared_file DROP storage_format');
    }
}
