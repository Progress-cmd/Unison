<?php

namespace App\Library\Repository;

use App\Library\Entity\Artist;
use App\Library\Entity\Genre;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Tools\Pagination\OffsetPaginator;
use Doctrine\ORM\Tools\Pagination\Window;
use Doctrine\ORM\Tools\Pagination\WindowPage;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Artist>
 */
class ArtistRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Artist::class);
    }

    public function findTop(int $limit): array
    {
        return $this->createQueryBuilder('a')
            ->leftJoin('a.tracks', 't')
            ->addSelect('COUNT(t.id) AS HIDDEN trackCount')
            ->groupBy('a.id')
            ->orderBy('trackCount', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * One page of artists, by name.
     */
    public function paginateByName(Window $window): WindowPage
    {
        $query = $this->createQueryBuilder('a')
            ->orderBy('a.name', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
        ;

        return (new OffsetPaginator(fetchJoinCollection: false))->paginate($query, $window);
    }

    /**
     * How many tracks each of these artists has, by artist id, in one query
     * (artist.tracks|length would load every track of every artist).
     *
     * @param iterable<Artist> $artists
     *
     * @return array<int, int>
     */
    public function countTracks(iterable $artists): array
    {
        $ids = [];

        foreach ($artists as $artist) {
            $ids[] = $artist->getId();
        }

        if ([] === $ids) {
            return [];
        }

        $rows = $this->createQueryBuilder('a')
            ->select('a.id, COUNT(t.id) AS tracks')
            ->leftJoin('a.tracks', 't')
            ->andWhere('a.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->groupBy('a.id')
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map('intval', array_column($rows, 'tracks', 'id'));
    }

    /**
     * The artists of a genre, those with the most tracks in it first, with that number (only the
     * tracks of the genre).
     *
     * @return list<array{0: Artist, id: int, tracks: int}>
     */
    public function findByGenre(Genre $genre, int $limit): array
    {
        $rows = $this->createQueryBuilder('a')
            ->select('a', 'a.id AS id', 'COUNT(t.id) AS tracks')
            ->innerJoin('a.tracks', 't')
            ->innerJoin('t.genres', 'g', 'WITH', 'g = :genre')
            ->setParameter('genre', $genre)
            ->groupBy('a.id')
            ->orderBy('tracks', 'DESC')
            ->addOrderBy('a.name', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult()
        ;

        return array_map(fn (array $row) => [$row[0], 'id' => (int) $row['id'], 'tracks' => (int) $row['tracks']], $rows);
    }

    public function findOrCreate(string $name): Artist
    {
        $artist = $this->findOneBy(['name' => $name]);

        if (null === $artist) {
            $artist = new Artist();

            $artist->setName($name);
            $this->getEntityManager()->persist($artist);
        }

        return $artist;
    }

    public function removeOrphans(): int
    {
        return $this->createQueryBuilder('a')
            ->delete()
            ->andWhere('a.tracks IS EMPTY')
            ->andWhere('a.albums IS EMPTY')
            ->getQuery()
            ->execute()
        ;
    }

    public function search(string $search, int $limit = 10): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.name LIKE :search')
            ->setParameter('search', '%'.$search.'%')
            ->setMaxResults($limit)
            ->orderBy('a.name', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }
}
