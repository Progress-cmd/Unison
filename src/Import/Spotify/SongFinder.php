<?php

namespace App\Import\Spotify;

use App\Import\Service\YouTubeMusicSearch;
use Doctrine\ORM\EntityManagerInterface;

final class SongFinder
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly YouTubeMusicSearch $youTubeMusic,
        private readonly SongMatcher $matcher,
    ) {}

    /**
     * Those already in the library.
     *
     * @param array<int, Song> $songs
     *
     * @return array<int, int> the id of the track, by key of the song
     */
    public function inLibrary(array $songs): array
    {
        $byName = [];
        $rows = $this->em->getConnection()->iterateAssociative('SELECT t.id, t.title, t.duration, GROUP_CONCAT(ar.name SEPARATOR \', \') AS artist
            FROM track t
            LEFT JOIN track_artist ta ON ta.track_id = t.id
            LEFT JOIN artist ar ON ar.id = ta.artist_id
            WHERE t.passing = 0
            GROUP BY t.id ORDER BY t.id');

        foreach ($rows as $row) {
            $byName[$this->matcher->nameOf($row['title'])][(int) $row['id']] = ['title' => $row['title'], 'artist' => $row['artist'] ?? '', 'duration' => (int) $row['duration']];
        }

        $found = array_map(fn (Song $song) => $this->matcher->best($song, $byName[$this->matcher->nameOf($song->title)] ?? []), $songs);

        return array_filter($found, is_int(...));
    }

    /**
     * Its address on YouTube, null when it isn't there.
     *
     * @throws \RuntimeException when YouTube Music doesn't answer
     */
    public function onYouTube(Song $song): ?string
    {
        // « 2009 Remaster » may bring the other versions of that year, and not the song: once more without it.
        foreach (array_unique([$song->title, $this->matcher->withoutEdition($song->title)]) as $title) {
            $results = $this->youTubeMusic->search($title.' '.implode(' ', $song->artistNames()));
            $best = $this->matcher->best($song, $results, true);

            if (null !== $best) {
                return $results[$best]['url'];
            }
        }

        return null;
    }
}
