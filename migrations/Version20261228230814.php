<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The tracks passing through (Track::$passing), and what the radio knows of them.
 */
final class Version20261228230814 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Titres de passage de la radio : hors bibliothèque, avec ce que chaque compte en a fait.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE outside_hearing (id INT AUTO_INCREMENT NOT NULL, heard_on DATE NOT NULL, in_full TINYINT NOT NULL, track_id INT NOT NULL, user_id INT NOT NULL, UNIQUE INDEX UNIQ_5FDDC6D5ED23C43A76ED39564D35A9B (track_id, user_id, heard_on), INDEX IDX_5FDDC6D5ED23C43 (track_id), INDEX IDX_5FDDC6DA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE outside_suggestion (id INT AUTO_INCREMENT NOT NULL, seed_id INT NOT NULL, track_id INT NOT NULL, UNIQUE INDEX UNIQ_73BFA7F764430F6A5ED23C43 (seed_id, track_id), INDEX IDX_73BFA7F764430F6A (seed_id), INDEX IDX_73BFA7F75ED23C43 (track_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE outside_hearing ADD CONSTRAINT FK_5FDDC6D5ED23C43 FOREIGN KEY (track_id) REFERENCES track (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE outside_hearing ADD CONSTRAINT FK_5FDDC6DA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE outside_suggestion ADD CONSTRAINT FK_73BFA7F764430F6A FOREIGN KEY (seed_id) REFERENCES track (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE outside_suggestion ADD CONSTRAINT FK_73BFA7F75ED23C43 FOREIGN KEY (track_id) REFERENCES track (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE track ADD passing TINYINT DEFAULT 0 NOT NULL, ADD file_until DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE outside_hearing DROP FOREIGN KEY FK_5FDDC6D5ED23C43');
        $this->addSql('ALTER TABLE outside_hearing DROP FOREIGN KEY FK_5FDDC6DA76ED395');
        $this->addSql('ALTER TABLE outside_suggestion DROP FOREIGN KEY FK_73BFA7F764430F6A');
        $this->addSql('ALTER TABLE outside_suggestion DROP FOREIGN KEY FK_73BFA7F75ED23C43');
        $this->addSql('DROP TABLE outside_hearing');
        $this->addSql('DROP TABLE outside_suggestion');
        $this->addSql('ALTER TABLE track DROP passing, DROP file_until');
    }
}
