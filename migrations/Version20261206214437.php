<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261206214437 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Playlists 100 % : titres retirés et playlists masquées, par compte';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE mix_exclusion (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(10) NOT NULL, ref_id INT NOT NULL, created_at DATETIME NOT NULL, user_id INT NOT NULL, track_id INT DEFAULT NULL, INDEX mix_exclusion_mix (user_id, kind, ref_id), INDEX IDX_1456B88AA76ED395 (user_id), INDEX IDX_1456B88A5ED23C43 (track_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE mix_exclusion ADD CONSTRAINT FK_1456B88AA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mix_exclusion ADD CONSTRAINT FK_1456B88A5ED23C43 FOREIGN KEY (track_id) REFERENCES track (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE mix_exclusion DROP FOREIGN KEY FK_1456B88AA76ED395');
        $this->addSql('ALTER TABLE mix_exclusion DROP FOREIGN KEY FK_1456B88A5ED23C43');
        $this->addSql('DROP TABLE mix_exclusion');
    }
}
