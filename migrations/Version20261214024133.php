<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261214024133 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember which advisories a site was told about, to mail new ones';
    }

    public function up(Schema $schema): void
    {
        // PHP's clock, like the timestamps the app writes: the database may run in another timezone
        $now = new \DateTimeImmutable()->format('Y-m-d H:i:s');

        $this->addSql('ALTER TABLE craft_advisory ADD created_at DATETIME DEFAULT NULL');
        $this->addSql('UPDATE craft_advisory SET created_at = updated_at');
        $this->addSql('ALTER TABLE craft_advisory MODIFY created_at DATETIME NOT NULL');
        $this->addSql('ALTER TABLE typo3_core_advisory ADD created_at DATETIME DEFAULT NULL');
        $this->addSql('UPDATE typo3_core_advisory SET created_at = updated_at');
        $this->addSql('ALTER TABLE typo3_core_advisory MODIFY created_at DATETIME NOT NULL');
        $this->addSql('ALTER TABLE wordpress_plugin_vulnerability ADD created_at DATETIME DEFAULT NULL');
        $this->addSql('UPDATE wordpress_plugin_vulnerability SET created_at = ?', [$now]);
        $this->addSql('ALTER TABLE wordpress_plugin_vulnerability MODIFY created_at DATETIME NOT NULL');

        // what is insecure now was mailed already: only advisories stored from now on are new
        $this->addSql('ALTER TABLE site ADD newest_core_advisory_at DATETIME DEFAULT NULL');
        $this->addSql('UPDATE site SET newest_core_advisory_at = ? WHERE core_insecure = 1', [$now]);
        $this->addSql('ALTER TABLE site_package ADD newest_advisory_at DATETIME DEFAULT NULL');
        $this->addSql('UPDATE site_package SET newest_advisory_at = ? WHERE matched_typo3_advisory_id IS NOT NULL OR matched_wordpress_vulnerability_id IS NOT NULL OR matched_craft_advisory_id IS NOT NULL', [$now]);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE craft_advisory DROP created_at');
        $this->addSql('ALTER TABLE site DROP newest_core_advisory_at');
        $this->addSql('ALTER TABLE site_package DROP newest_advisory_at');
        $this->addSql('ALTER TABLE typo3_core_advisory DROP created_at');
        $this->addSql('ALTER TABLE wordpress_plugin_vulnerability DROP created_at');
    }
}
