<?php

namespace App\Library\Search;

use App\Library\Entity\Album;
use App\Library\Entity\Artist;
use App\Library\Entity\Track;
use App\Library\Passing\LibraryFilter;
use Doctrine\ORM\EntityManagerInterface;

// The search of the library, for the site, the administration and the music apps. Every name is read
// and compared here rather than by the database, which knows nothing of typing mistakes: a few
// thousand short names, some hundredths of a second.
final class LibrarySearch
{
    // Between the names of the artists of one item.
    private const SEPARATOR = "\n";

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Matcher $matcher,
    ) {}

    // By title, artist or album, the album counting less.
    public function trackIds(string $search): Matches
    {
        return $this->match($search, [1, 1, 0.5], 'SELECT t.id, t.title, GROUP_CONCAT(ar.name SEPARATOR \''.self::SEPARATOR.'\'), al.title
            FROM track t
            LEFT JOIN track_artist ta ON ta.track_id = t.id
            LEFT JOIN artist ar ON ar.id = ta.artist_id
            LEFT JOIN album al ON al.id = t.album_id
            WHERE t.passing = 0
            GROUP BY t.id ORDER BY t.title, t.id');
    }

    public function albumIds(string $search): Matches
    {
        return $this->match($search, [1, 1], 'SELECT al.id, al.title, GROUP_CONCAT(ar.name SEPARATOR \''.self::SEPARATOR.'\')
            FROM album al
            LEFT JOIN album_artist aa ON aa.album_id = al.id
            LEFT JOIN artist ar ON ar.id = aa.artist_id
            GROUP BY al.id ORDER BY al.title, al.id');
    }

    public function artistIds(string $search): Matches
    {
        return $this->match($search, [1], 'SELECT ar.id, ar.name FROM artist ar WHERE '.LibraryFilter::artist('ar').' ORDER BY ar.name, ar.id');
    }

    /**
     * The items of a page of ids, in their order, with their artists.
     *
     * @template T of Track|Album|Artist
     *
     * @param class-string<T> $class
     * @param list<int>       $ids
     *
     * @return list<T>
     */
    public function load(string $class, array $ids): array
    {
        if (!$ids) {
            return [];
        }

        $qb = $this->em->createQueryBuilder()->select('x')->from($class, 'x', 'x.id')->andWhere('x.id IN (:ids)')->setParameter('ids', $ids);

        if (Artist::class !== $class) {
            $qb->leftJoin('x.artists', 'a')->addSelect('a');
        }

        $found = $qb->getQuery()->getResult();

        return array_values(array_filter(array_map(fn (int $id) => $found[$id] ?? null, $ids)));
    }

    /** @param list<float> $weights of the columns after the id */
    private function match(string $search, array $weights, string $sql): Matches
    {
        $items = [];

        foreach ($this->em->getConnection()->iterateNumeric($sql) as $row) {
            $id = (int) array_shift($row);

            foreach ($row as $i => $value) {
                foreach (explode(self::SEPARATOR, $value ?? '') as $name) {
                    $items[$id][] = [$name, $weights[$i]];
                }
            }
        }

        return $this->matcher->match($search, $items);
    }
}
