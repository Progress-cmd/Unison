<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261228215429 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les curseurs d\'ambiance des playlists intelligentes';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE smart_playlist ADD energy SMALLINT DEFAULT NULL, ADD pace SMALLINT DEFAULT NULL, ADD discovery SMALLINT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE smart_playlist DROP energy, DROP pace, DROP discovery');
    }
}
