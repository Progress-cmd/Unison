<?php

namespace App\Playlist\Mix;

use App\Account\Entity\User;
use App\Library\Entity\Artist;
use App\Library\Entity\Genre;
use App\Library\Repository\ArtistRepository;
use App\Library\Repository\GenreRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

// The « 100 % » playlists: every track of one artist, or of one genre. Never saved: worked out from
// the library each time, so they follow the imports, and they stay out of the shared playlists
// (their list, the « Ajouter à une playlist » dialog). Shown in their own rows of the Playlists tab,
// and on the artist's page.
final class Mixes
{
    // Below this, it's not much of a playlist.
    public const MIN_TRACKS = 5;

    public const ARTIST = 'artist';
    public const GENRE = 'genre';

    // Where each kind finds its tracks.
    private const LINKS = [
        self::ARTIST => ['table' => 'track_artist', 'column' => 'artist_id'],
        self::GENRE => ['table' => 'track_genre', 'column' => 'genre_id'],
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly ArtistRepository $artistRepository,
        private readonly GenreRepository $genreRepository,
    ) {}

    /**
     * The mixes of one kind with enough tracks, those the account listens to most first, then the
     * biggest. Those it hid are left out, or alone with $hidden. The number of tracks leaves out
     * those it removed; a mix still needs MIN_TRACKS in the library to exist.
     *
     * @return list<array{kind: string, subject: Artist|Genre, tracks: int, covers: list<string>}>
     */
    public function forUser(User $user, string $kind, int $limit, bool $hidden = false): array
    {
        ['table' => $table, 'column' => $column] = self::LINKS[$kind];
        $isHidden = 'EXISTS (SELECT 1 FROM mix_exclusion h WHERE h.user_id = :user AND h.kind = :kind AND h.ref_id = m.'.$column.' AND h.track_id IS NULL)';

        $rows = $this->db->fetchAllAssociative(
            "SELECT m.$column AS id, COUNT(DISTINCT m.track_id) AS total,
                    COUNT(DISTINCT CASE WHEN e.id IS NULL THEN m.track_id END) AS tracks,
                    (SELECT COUNT(*) FROM listens l JOIN $table lm ON lm.track_id = l.track_id
                      WHERE lm.$column = m.$column AND l.user_id = :user) AS listens
               FROM $table m
               LEFT JOIN mix_exclusion e ON e.user_id = :user AND e.kind = :kind AND e.ref_id = m.$column AND e.track_id = m.track_id
              WHERE ".($hidden ? '' : 'NOT ')."$isHidden
              GROUP BY m.$column
             HAVING total >= :min
              ORDER BY listens DESC, tracks DESC
              LIMIT $limit",
            ['user' => $user->getId(), 'kind' => $kind, 'min' => self::MIN_TRACKS],
        );

        return $this->withSubjects($kind, $rows);
    }

    // The artist or the genre of a mix, null for an unknown one.
    public function subject(string $kind, int $id): Artist|Genre|null
    {
        return $this->repository($kind)->find($id);
    }

    public static function kindOf(Artist|Genre $subject): string
    {
        return $subject instanceof Artist ? self::ARTIST : self::GENRE;
    }

    /**
     * Four covers of a genre's tracks (its own picture: a genre has no photo), the latest first.
     *
     * @return list<string>
     */
    public function coversOf(Genre $genre): array
    {
        return $this->genreCovers([$genre->getId()])[$genre->getId()] ?? [];
    }

    public function hasMix(int $trackCount): bool
    {
        return $trackCount >= self::MIN_TRACKS;
    }

    /**
     * Rows (id, tracks) with their artist or genre, and the covers of a genre.
     *
     * @return list<array{kind: string, subject: Artist|Genre, tracks: int, covers: list<string>}>
     */
    private function withSubjects(string $kind, array $rows): array
    {
        $subjects = [];

        foreach ($this->repository($kind)->findBy(['id' => array_column($rows, 'id')]) as $subject) {
            $subjects[$subject->getId()] = $subject;
        }

        $covers = self::GENRE === $kind ? $this->genreCovers(array_column($rows, 'id')) : [];
        $mixes = [];

        foreach ($rows as $row) {
            if (isset($subjects[$row['id']])) {
                $mixes[] = [
                    'kind' => $kind,
                    'subject' => $subjects[$row['id']],
                    'tracks' => (int) $row['tracks'],
                    'covers' => $covers[$row['id']] ?? [],
                ];
            }
        }

        return $mixes;
    }

    /**
     * @param list<int|string> $genreIds
     *
     * @return array<int, list<string>> up to four different covers by genre id
     */
    private function genreCovers(array $genreIds): array
    {
        if ([] === $genreIds) {
            return [];
        }

        $rows = $this->db->fetchAllAssociative(
            // Each track keeps its own copy of the cover: one per album (or per artist for the tracks
            // without album), or the mosaic shows the same sleeve four times.
            "SELECT tg.genre_id, t.cover,
                    COALESCE(CONCAT('album', t.album_id), CONCAT('artist', (SELECT MIN(ta.artist_id) FROM track_artist ta WHERE ta.track_id = t.id))) AS source
               FROM track_genre tg JOIN track t ON t.id = tg.track_id
              WHERE tg.genre_id IN (?) AND t.cover IS NOT NULL ORDER BY t.created_at DESC",
            [array_map('intval', $genreIds)],
            [ArrayParameterType::INTEGER],
        );
        $covers = [];
        $seen = [];

        foreach ($rows as $row) {
            $genre = $row['genre_id'];

            if (count($covers[$genre] ?? []) < 4 && !isset($seen[$genre][$row['source']])) {
                $covers[$genre][] = $row['cover'];
                $seen[$genre][$row['source']] = true;
            }
        }

        return $covers;
    }

    private function repository(string $kind): ArtistRepository|GenreRepository
    {
        return self::ARTIST === $kind ? $this->artistRepository : $this->genreRepository;
    }
}
