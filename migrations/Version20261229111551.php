<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Whether each account wants discoveries in its radio.
 */
final class Version20261229111551 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Découvertes dans la radio : au choix de chaque compte.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD discoveries TINYINT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users DROP discoveries');
    }
}
