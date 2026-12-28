<?php

namespace App\Library\Duplicate;

use App\Library\Entity\DistinctTracks;
use App\Library\Entity\Track;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

// The duplicates of the library, and what was said about them.
final class Duplicates
{
    // Between the names of the artists of one track.
    private const SEPARATOR = "\n";

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DuplicateFinder $finder,
    ) {}

    /** @return list<DuplicateGroup> */
    public function groups(): array
    {
        $connection = $this->em->getConnection();
        $tracks = [];

        $rows = $connection->iterateAssociative('SELECT t.id, t.title, t.duration, t.album_id, GROUP_CONCAT(ar.name SEPARATOR \''.self::SEPARATOR.'\') artists
            FROM track t
            JOIN track_artist ta ON ta.track_id = t.id
            JOIN artist ar ON ar.id = ta.artist_id
            WHERE t.passing = 0
            GROUP BY t.id ORDER BY t.title, t.id');

        foreach ($rows as $row) {
            $tracks[(int) $row['id']] = [
                'title' => $row['title'],
                'artists' => explode(self::SEPARATOR, $row['artists']),
                'duration' => (int) $row['duration'],
                'album' => null === $row['album_id'] ? null : (int) $row['album_id'],
            ];
        }

        $distinct = [];

        foreach ($connection->iterateNumeric('SELECT first_id, second_id FROM distinct_tracks') as [$first, $second]) {
            $distinct[DuplicateFinder::pair((int) $first, (int) $second)] = true;
        }

        return $this->finder->find($tracks, $distinct);
    }

    /**
     * How many times each track was listened to and put in the favourites, all accounts together.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{listens: int, favorites: int}>
     */
    public function uses(array $ids): array
    {
        $rows = $ids ? $this->em->getConnection()->fetchAllAssociative('SELECT t.id,
                (SELECT COUNT(*) FROM listens l WHERE l.track_id = t.id) listens,
                (SELECT COUNT(*) FROM favorite_track f WHERE f.track_id = t.id) favorites
            FROM track t WHERE t.id IN (?)', [$ids], [ArrayParameterType::INTEGER]) : [];

        return array_map(fn (array $row) => ['listens' => (int) $row['listens'], 'favorites' => (int) $row['favorites']], array_column($rows, null, 'id'));
    }

    /**
     * The one to suggest: from an album (its cover and its number come with it), then the most
     * listened to, then the oldest.
     *
     * @param non-empty-list<Track>             $tracks
     * @param array<int, array{listens: int}> $uses
     */
    public function best(array $tracks, array $uses): Track
    {
        usort($tracks, fn (Track $a, Track $b) => [null === $a->getAlbum(), -$uses[$a->getId()]['listens'], $a->getId()] <=> [null === $b->getAlbum(), -$uses[$b->getId()]['listens'], $b->getId()]);

        return $tracks[0];
    }

    /**
     * « Ce ne sont pas des doublons »: none of these tracks is another one.
     *
     * @param list<Track> $tracks
     */
    public function dismiss(array $tracks): void
    {
        $known = $this->em->getRepository(DistinctTracks::class);

        foreach ($tracks as $i => $a) {
            foreach (array_slice($tracks, $i + 1) as $b) {
                $pair = new DistinctTracks($a, $b);

                if (!$known->findOneBy(['first' => $pair->getFirst(), 'second' => $pair->getSecond()])) {
                    $this->em->persist($pair);
                }
            }
        }

        $this->em->flush();
    }
}
