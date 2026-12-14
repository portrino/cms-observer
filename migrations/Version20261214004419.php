<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261214004419 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the security advisories of the TYPO3 core';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE typo3_core_advisory (id INT AUTO_INCREMENT NOT NULL, updated_at DATETIME NOT NULL, advisory_key VARCHAR(255) NOT NULL, title LONGTEXT NOT NULL, link VARCHAR(255) NOT NULL, affected_versions LONGTEXT NOT NULL, cve VARCHAR(32) DEFAULT NULL, severity VARCHAR(16) DEFAULT NULL, package_names JSON NOT NULL, UNIQUE INDEX UNIQ_F43BF4EB280E28D6 (advisory_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE typo3_core_advisory');
    }
}
