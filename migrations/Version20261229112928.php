<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The tiles of the home page: whether each account wants them, and the one the queue comes from.
 */
final class Version20261229112928 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tuiles de l\'accueil : au choix de chaque compte, et celle dont vient la file.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE playback_state ADD station VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE users ADD stations TINYINT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE playback_state DROP station');
        $this->addSql('ALTER TABLE users DROP stations');
    }
}
