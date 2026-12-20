<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261220012812 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the PHP and database requirements of the WordPress releases';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE wordpress_core_release ADD requirements JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE wordpress_core_release DROP requirements');
    }
}
