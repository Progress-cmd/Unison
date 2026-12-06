<?php

namespace App\Library\Repository;

use App\Library\Entity\Genre;
use App\Library\Entity\Track;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Genre>
 */
class GenreRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Genre::class);
    }

    public function findOrCreate(string $name): Genre
    {
        $genre = $this->findOneBy(['name' => $name]);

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
}
