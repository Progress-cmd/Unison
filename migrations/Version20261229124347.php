<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The lyrics of the tracks, kept once found.
 */
final class Version20261229124347 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Paroles des titres, gardées après la première demande.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE lyrics (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(20) NOT NULL, words LONGTEXT NOT NULL, title VARCHAR(255) NOT NULL, searched_at DATETIME NOT NULL, track_id INT NOT NULL, UNIQUE INDEX UNIQ_3BDA6C665ED23C43 (track_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE lyrics ADD CONSTRAINT FK_3BDA6C665ED23C43 FOREIGN KEY (track_id) REFERENCES track (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE lyrics DROP FOREIGN KEY FK_3BDA6C665ED23C43');
        $this->addSql('DROP TABLE lyrics');
    }
}
