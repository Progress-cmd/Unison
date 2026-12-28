<?php

namespace App\Library\Repository;

use App\Library\Entity\Artist;
use App\Library\Entity\Genre;
use App\Library\Passing\LibraryFilter;
use App\Library\Passing\PassingTracks;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\Tools\Pagination\OffsetPaginator;
use Doctrine\ORM\Tools\Pagination\Window;
use Doctrine\ORM\Tools\Pagination\WindowPage;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Artist>
 */
class ArtistRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly PassingTracks $passingTracks)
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
        // Perhaps known by a track passing through only.
        $artist = $this->passingTracks->including(fn () => $this->findOneBy(['name' => $name]));

        if (null === $artist) {
            $artist = new Artist();

            $artist->setName($name);
            $this->getEntityManager()->persist($artist);
        }

        return $artist;
    }

    /**
     * Those that have a page: not only tracks passing through.
     *
     * @param list<Artist> $artists
     *
     * @return list<int>
     */
    public function idsInLibrary(array $artists): array
    {
        return $artists ? array_map(intval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT ar.id FROM artist ar WHERE ar.id IN (?) AND '.LibraryFilter::artist('ar'),
            [array_map(fn (Artist $artist) => $artist->getId(), $artists)],
            [ArrayParameterType::INTEGER],
        )) : [];
    }

    public function removeOrphans(): int
    {
        // Not those of the tracks passing through.
        return $this->passingTracks->including(fn () => $this->createQueryBuilder('a')
            ->delete()
            ->andWhere('a.tracks IS EMPTY')
            ->andWhere('a.albums IS EMPTY')
            ->getQuery()
            ->execute()
        );
    }
}
