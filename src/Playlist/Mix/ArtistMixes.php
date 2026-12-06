<?php

namespace App\Playlist\Mix;

use App\Account\Entity\User;
use App\Library\Entity\Artist;
use App\Library\Repository\ArtistRepository;
use Doctrine\DBAL\Connection;

// The « 100 % » playlists: every track of one artist. Never saved: worked out from the library each
// time, so they follow the imports, and they stay out of the shared playlists (their list, the
// « Ajouter à une playlist » dialog). Shown in their own row of the Playlists tab, and on the
// artist's page.
final class ArtistMixes
{
    // Below this, it's not much of a playlist.
    public const MIN_TRACKS = 5;

    public function __construct(
        private readonly Connection $db,
        private readonly ArtistRepository $artistRepository,
    ) {}

    /**
     * The artists with enough tracks, those the account listens to most first, then the biggest.
     *
     * @return list<array{artist: Artist, tracks: int}>
     */
    public function forUser(User $user, int $limit): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT ta.artist_id AS id, COUNT(DISTINCT ta.track_id) AS tracks,
                    (SELECT COUNT(*) FROM listens l JOIN track_artist la ON la.track_id = l.track_id
                      WHERE la.artist_id = ta.artist_id AND l.user_id = :user) AS listens
               FROM track_artist ta
              GROUP BY ta.artist_id
             HAVING tracks >= :min
              ORDER BY listens DESC, tracks DESC
              LIMIT '.$limit,
            ['user' => $user->getId(), 'min' => self::MIN_TRACKS],
        );

        $artists = [];

        foreach ($this->artistRepository->findBy(['id' => array_column($rows, 'id')]) as $artist) {
            $artists[$artist->getId()] = $artist;
        }

        $mixes = [];

        foreach ($rows as $row) {
            if (isset($artists[$row['id']])) {
                $mixes[] = ['artist' => $artists[$row['id']], 'tracks' => (int) $row['tracks']];
            }
        }

        return $mixes;
    }

    public function hasMix(int $trackCount): bool
    {
        return $trackCount >= self::MIN_TRACKS;
    }
}
