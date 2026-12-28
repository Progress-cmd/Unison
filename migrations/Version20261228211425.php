<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261228211425 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Playlists intelligentes';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE smart_playlist (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(50) NOT NULL, favorite TINYINT DEFAULT NULL, added VARCHAR(10) DEFAULT NULL, min_listens INT DEFAULT NULL, unheard_days INT DEFAULT NULL, length VARCHAR(10) DEFAULT NULL, sort VARCHAR(20) NOT NULL, size INT NOT NULL, created_at DATETIME NOT NULL, owner_id INT NOT NULL, INDEX IDX_FB3AFB2D7E3C61F9 (owner_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE smart_playlist_genre (smart_playlist_id INT NOT NULL, genre_id INT NOT NULL, INDEX IDX_ABB92C346790F1BC (smart_playlist_id), INDEX IDX_ABB92C344296D31F (genre_id), PRIMARY KEY (smart_playlist_id, genre_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE smart_playlist ADD CONSTRAINT FK_FB3AFB2D7E3C61F9 FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE smart_playlist_genre ADD CONSTRAINT FK_ABB92C346790F1BC FOREIGN KEY (smart_playlist_id) REFERENCES smart_playlist (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE smart_playlist_genre ADD CONSTRAINT FK_ABB92C344296D31F FOREIGN KEY (genre_id) REFERENCES genre (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE smart_playlist DROP FOREIGN KEY FK_FB3AFB2D7E3C61F9');
        $this->addSql('ALTER TABLE smart_playlist_genre DROP FOREIGN KEY FK_ABB92C346790F1BC');
        $this->addSql('ALTER TABLE smart_playlist_genre DROP FOREIGN KEY FK_ABB92C344296D31F');
        $this->addSql('DROP TABLE smart_playlist');
        $this->addSql('DROP TABLE smart_playlist_genre');
    }
}
