<?php

namespace App\Library\Repository;

use App\Library\Entity\Genre;
use App\Library\Entity\Track;
use App\Library\Passing\PassingTracks;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Genre>
 */
class GenreRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly PassingTracks $passingTracks)
    {
        parent::__construct($registry, Genre::class);
    }

    public function findOrCreate(string $name): Genre
    {
        // Perhaps known by a track passing through only.
        $genre = $this->passingTracks->including(fn () => $this->findOneBy(['name' => $name]));

        if (null === $genre) {
            $genre = (new Genre())->setName($name);
            $this->getEntityManager()->persist($genre);
        }

        return $genre;
    }

    /**
     * Gives the track this genre (iTunes files a song under one), or none when it wasn't found,
     * and notes that it was looked for.
     */
    public function assign(Track $track, ?string $name): void
    {
        foreach ($track->getGenres() as $genre) {
            $track->removeGenre($genre);
        }

        if (null !== $name) {
            $track->addGenre($this->findOrCreate($name));
        }

        $track->setGenreSearchedAt(new \DateTimeImmutable());
    }

    // The genres that have at least one track (an emptied genre stays in its table).
    public function countUsed(): int
    {
        return (int) $this->createQueryBuilder('g')
            ->select('COUNT(DISTINCT g.id)')
            ->innerJoin('g.tracks', 't')
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * The genres that have tracks, the biggest first, with their number of tracks.
     *
     * @return list<array{genre: Genre, tracks: int}>
     */
    public function findWithCounts(): array
    {
        $rows = $this->createQueryBuilder('g')
            ->select('g AS genre, COUNT(t.id) AS tracks')
            ->innerJoin('g.tracks', 't')
            ->groupBy('g.id')
            ->orderBy('tracks', 'DESC')
            ->addOrderBy('g.name', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        return array_map(fn (array $row) => ['genre' => $row['genre'], 'tracks' => (int) $row['tracks']], $rows);
    }

    /**
     * Up to four covers of each genre's tracks (a genre has no picture of its own), the latest first.
     *
     * @param list<int|string> $genreIds
     *
     * @return array<int, list<string>> up to four different covers by genre id
     */
    public function covers(array $genreIds): array
    {
        if ([] === $genreIds) {
            return [];
        }

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            // Each track keeps its own copy of the cover: one per album (or per artist for the tracks
            // without album), or the mosaic shows the same sleeve four times.
            "SELECT tg.genre_id, t.cover,
                    COALESCE(CONCAT('album', t.album_id), CONCAT('artist', (SELECT MIN(ta.artist_id) FROM track_artist ta WHERE ta.track_id = t.id))) AS source
               FROM track_genre tg JOIN track t ON t.id = tg.track_id
              WHERE tg.genre_id IN (?) AND t.passing = 0 AND t.cover IS NOT NULL ORDER BY t.created_at DESC",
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
}
