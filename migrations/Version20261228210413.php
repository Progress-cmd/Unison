<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261228210413 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Doublons : vidéos fusionnées, titres à ne plus rapprocher';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE distinct_tracks (id INT AUTO_INCREMENT NOT NULL, first_id INT NOT NULL, second_id INT NOT NULL, UNIQUE INDEX distinct_tracks_pair (first_id, second_id), INDEX IDX_F4195569E84D625F (first_id), INDEX IDX_F4195569FF961BCC (second_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE merged_source (id INT AUTO_INCREMENT NOT NULL, source_url VARCHAR(255) NOT NULL, track_id INT NOT NULL, UNIQUE INDEX UNIQ_1AAF3EA5A58240EF (source_url), INDEX IDX_1AAF3EA55ED23C43 (track_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE distinct_tracks ADD CONSTRAINT FK_F4195569E84D625F FOREIGN KEY (first_id) REFERENCES track (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE distinct_tracks ADD CONSTRAINT FK_F4195569FF961BCC FOREIGN KEY (second_id) REFERENCES track (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE merged_source ADD CONSTRAINT FK_1AAF3EA55ED23C43 FOREIGN KEY (track_id) REFERENCES track (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE distinct_tracks DROP FOREIGN KEY FK_F4195569E84D625F');
        $this->addSql('ALTER TABLE distinct_tracks DROP FOREIGN KEY FK_F4195569FF961BCC');
        $this->addSql('ALTER TABLE merged_source DROP FOREIGN KEY FK_1AAF3EA55ED23C43');
        $this->addSql('DROP TABLE distinct_tracks');
        $this->addSql('DROP TABLE merged_source');
    }
}
