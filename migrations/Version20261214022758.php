<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261214022758 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Name the TYPO3 advisory of a package like the WordPress and Craft ones';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE site_package DROP FOREIGN KEY `FK_25CC855EA123AB1E`');
        $this->addSql('DROP INDEX IDX_25CC855EA123AB1E ON site_package');
        $this->addSql('ALTER TABLE site_package CHANGE matched_advisory_id matched_typo3_advisory_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE site_package ADD CONSTRAINT FK_25CC855E632A9AB FOREIGN KEY (matched_typo3_advisory_id) REFERENCES typo3_extension_advisory (id)');
        $this->addSql('CREATE INDEX IDX_25CC855E632A9AB ON site_package (matched_typo3_advisory_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE site_package DROP FOREIGN KEY FK_25CC855E632A9AB');
        $this->addSql('DROP INDEX IDX_25CC855E632A9AB ON site_package');
        $this->addSql('ALTER TABLE site_package CHANGE matched_typo3_advisory_id matched_advisory_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE site_package ADD CONSTRAINT `FK_25CC855EA123AB1E` FOREIGN KEY (matched_advisory_id) REFERENCES typo3_extension_advisory (id)');
        $this->addSql('CREATE INDEX IDX_25CC855EA123AB1E ON site_package (matched_advisory_id)');
    }
}
