<?php

namespace App\Subsonic\Service;

use App\Account\Entity\User;
use App\History\Entity\Listen;
use App\Library\Entity\Album;
use App\Library\Entity\Artist;
use App\Library\Entity\Track;
use App\Library\Search\LibrarySearch;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

// What the apps ask of the library. Each list is worked out as ids first, then its items are loaded
// at once with all that's shown of them (Items).
final class Catalog
{
    // The most items in one answer, whatever the app asks for.
    private const MAX = 500;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LibrarySearch $librarySearch,
    ) {}

    /**
     * @param list<int> $ids
     *
     * @return list<Track> in the order of $ids
     */
    public function tracks(array $ids): array
    {
        return $this->inOrder($ids, $this->em->createQueryBuilder()
            ->select('x', 'artists', 'album', 'genres')
            ->from(Track::class, 'x', 'x.id')
            ->leftJoin('x.artists', 'artists')
            ->leftJoin('x.album', 'album')
            ->leftJoin('x.genres', 'genres'));
    }

    /**
     * @param list<int> $ids
     *
     * @return list<Album> in the order of $ids
     */
    public function albums(array $ids): array
    {
        return $this->inOrder($ids, $this->em->createQueryBuilder()
            ->select('x', 'artists')
            ->from(Album::class, 'x', 'x.id')
            ->leftJoin('x.artists', 'artists'));
    }

    /**
     * The API's album lists: newest, recent (last listened to), frequent, random…
     *
     * @return list<int>
     */
    public function albumList(string $type, User $user, int $size, int $offset, ?int $fromYear, ?int $toYear, ?string $genre): array
    {
        $qb = $this->em->createQueryBuilder()->select('a.id')->from(Album::class, 'a')->groupBy('a.id');

        match ($type) {
            'recent', 'frequent' => $qb
                ->addSelect(('recent' === $type ? 'MAX(l.listenedAt)' : 'COUNT(l.id)').' AS HIDDEN rank')
                ->innerJoin('a.tracks', 't')
                ->innerJoin(Listen::class, 'l', 'WITH', 'l.track = t AND l.user = :user')
                ->setParameter('user', $user)
                ->orderBy('rank', 'DESC'),
            'alphabeticalByName' => $qb->orderBy('a.title', 'ASC'),
            'alphabeticalByArtist' => $qb
                ->addSelect('MIN(ar.name) AS HIDDEN artist')
                ->leftJoin('a.artists', 'ar')
                ->orderBy('artist', 'ASC')
                ->addOrderBy('a.title', 'ASC'),
            // From the later year to the earlier one: the other way round.
            'byYear' => $qb
                ->andWhere('a.year BETWEEN :low AND :high')
                ->setParameter('low', min($fromYear ?? 0, $toYear ?? 9999))
                ->setParameter('high', max($fromYear ?? 0, $toYear ?? 9999))
                ->orderBy('a.year', ($fromYear ?? 0) > ($toYear ?? 9999) ? 'DESC' : 'ASC'),
            'byGenre' => $qb
                ->innerJoin('a.tracks', 't')
                ->innerJoin('t.genres', 'g', 'WITH', 'g.name = :genre')
                ->setParameter('genre', (string) $genre)
                ->orderBy('a.title', 'ASC'),
            // Unison has favourite tracks only, and no marks.
            'starred', 'highest' => $qb->andWhere('1 = 0'),
            'random' => null,
            default => $qb->orderBy('a.createdAt', 'DESC'),
        };

        if ('random' === $type) {
            return $this->draw($qb, $size);
        }

        return $this->page($qb->addOrderBy('a.id', 'DESC'), $size, $offset);
    }

    /** @return list<int> */
    public function randomTracks(int $size, ?string $genre, ?int $fromYear, ?int $toYear): array
    {
        $qb = $this->trackIds($genre);

        if (null !== $fromYear || null !== $toYear) {
            $qb->innerJoin('t.album', 'a')
                ->andWhere('a.year BETWEEN :from AND :to')
                ->setParameter('from', $fromYear ?? 0)
                ->setParameter('to', $toYear ?? 9999);
        }

        return $this->draw($qb, $size);
    }

    /** @return list<int> */
    public function tracksOfGenre(string $genre, int $size, int $offset): array
    {
        return $this->page($this->trackIds($genre)->orderBy('t.title', 'ASC')->addOrderBy('t.id', 'ASC'), $size, $offset);
    }

    /** @return list<int> the artist's tracks, the most listened to first (by everyone) */
    public function topTracks(string $artist, int $size): array
    {
        return $this->page($this->trackIds()
            ->addSelect('COUNT(l.id) AS HIDDEN listens')
            ->innerJoin('t.artists', 'ar', 'WITH', 'ar.name = :artist')
            ->leftJoin(Listen::class, 'l', 'WITH', 'l.track = t')
            ->setParameter('artist', $artist)
            ->groupBy('t.id')
            ->orderBy('listens', 'DESC')
            ->addOrderBy('t.title', 'ASC'), $size, 0);
    }

    /** @return list<int> */
    public function albumTracks(Album $album): array
    {
        return $this->ids($this->trackIds()
            ->andWhere('t.album = :album')
            ->setParameter('album', $album)
            // The unnumbered ones last.
            ->addSelect('COALESCE(t.trackNumber, 9999) AS HIDDEN number')
            ->orderBy('number', 'ASC')
            ->addOrderBy('t.id', 'ASC'));
    }

    // The artist's tracks that belong to no album: the apps only go through albums, they get one of
    // their own (Items::singles).
    /** @return list<int> */
    public function singles(Artist $artist): array
    {
        return $this->ids($this->trackIds()
            ->andWhere('t.album IS NULL')
            ->andWhere(':artist MEMBER OF t.artists')
            ->setParameter('artist', $artist)
            ->orderBy('t.title', 'ASC')
            ->addOrderBy('t.id', 'ASC'));
    }

    // Their albums, and those of others they appear on.
    /** @return list<int> */
    public function artistAlbums(Artist $artist): array
    {
        return $this->ids($this->em->createQueryBuilder()
            ->select('DISTINCT a.id', 'a.year', 'a.title')
            ->from(Album::class, 'a')
            ->leftJoin('a.tracks', 't')
            ->andWhere(':artist MEMBER OF a.artists OR :artist MEMBER OF t.artists')
            ->setParameter('artist', $artist)
            ->orderBy('a.year', 'DESC')
            ->addOrderBy('a.title', 'ASC'));
    }

    /**
     * The albums of each artist, counted as artistAlbums() and singles() list them.
     *
     * @return array<int, int> by artist id
     */
    public function albumCounts(): array
    {
        return array_map('intval', $this->em->getConnection()->fetchAllKeyValue(
            // 0: the « Titres seuls » album.
            'SELECT artist_id, COUNT(DISTINCT album_id) FROM (
                SELECT artist_id, album_id FROM album_artist
                UNION
                SELECT ta.artist_id, COALESCE(t.album_id, 0) FROM track_artist ta JOIN track t ON t.id = ta.track_id WHERE t.passing = 0
            ) links GROUP BY artist_id',
        ));
    }

    /**
     * @param list<int> $albumIds
     *
     * @return array<int, array{tracks: int, seconds: int}> by album id
     */
    public function albumFigures(array $albumIds): array
    {
        $rows = [] === $albumIds ? [] : $this->em->createQueryBuilder()
            ->select('IDENTITY(t.album) AS id', 'COUNT(t.id) AS tracks', 'SUM(t.duration) AS seconds')
            ->from(Track::class, 't')
            ->andWhere('t.album IN (:ids)')
            ->setParameter('ids', $albumIds)
            ->groupBy('t.album')
            ->getQuery()
            ->getArrayResult();

        return array_map(
            fn (array $row) => ['tracks' => (int) $row['tracks'], 'seconds' => (int) $row['seconds']],
            array_column($rows, null, 'id'),
        );
    }

    // Everything when $search is empty: that's how an app copies the whole library, page by page.
    // Otherwise the site's search, the best matches first.
    /** @return list<int> */
    public function searchTracks(string $search, int $size, int $offset): array
    {
        if (!$this->isEmpty($search)) {
            return $this->slice($this->librarySearch->trackIds($search)->ids, $size, $offset);
        }

        $qb = $this->trackIds()
            ->orderBy('t.title', 'ASC')
            ->addOrderBy('t.id', 'ASC');

        return $this->page($qb, $size, $offset);
    }

    /** @return list<int> */
    public function searchAlbums(string $search, int $size, int $offset): array
    {
        if (!$this->isEmpty($search)) {
            return $this->slice($this->librarySearch->albumIds($search)->ids, $size, $offset);
        }

        $qb = $this->em->createQueryBuilder()
            ->select('a.id')
            ->from(Album::class, 'a')
            ->orderBy('a.title', 'ASC')
            ->addOrderBy('a.id', 'ASC');

        return $this->page($qb, $size, $offset);
    }

    /** @return list<Artist> */
    public function searchArtists(string $search, int $size, int $offset): array
    {
        if (!$this->isEmpty($search)) {
            return $this->librarySearch->load(Artist::class, $this->slice($this->librarySearch->artistIds($search)->ids, $size, $offset));
        }

        $qb = $this->em->createQueryBuilder()
            ->select('ar')
            ->from(Artist::class, 'ar')
            ->orderBy('ar.name', 'ASC')
            ->addOrderBy('ar.id', 'ASC');

        return $this->limit($qb, $size, $offset)->getQuery()->getResult();
    }

    private function trackIds(?string $genre = null): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->select('t.id')->from(Track::class, 't');

        return null === $genre ? $qb : $qb->innerJoin('t.genres', 'g', 'WITH', 'g.name = :genre')->setParameter('genre', $genre);
    }

    // Some apps send two quotes, or a star, for « everything ».
    private function isEmpty(string $search): bool
    {
        return '' === trim($search, " \"'*");
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function slice(array $ids, int $size, int $offset): array
    {
        return array_slice($ids, max(0, $offset), max(0, min($size, self::MAX)));
    }

    private function limit(QueryBuilder $qb, int $size, int $offset): QueryBuilder
    {
        return $qb->setMaxResults(max(0, min($size, self::MAX)))->setFirstResult(max(0, $offset));
    }

    /** @return list<int> */
    private function page(QueryBuilder $qb, int $size, int $offset): array
    {
        return $this->ids($this->limit($qb, $size, $offset));
    }

    /** @return list<int> */
    private function draw(QueryBuilder $qb, int $size): array
    {
        $ids = $this->ids($qb);
        shuffle($ids);

        return array_slice($ids, 0, max(0, min($size, self::MAX)));
    }

    /** @return list<int> */
    private function ids(QueryBuilder $qb): array
    {
        return array_map('intval', array_column($qb->getQuery()->getScalarResult(), 'id'));
    }

    private function inOrder(array $ids, QueryBuilder $qb): array
    {
        if ([] === $ids) {
            return [];
        }

        $found = $qb->andWhere('x.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getResult();

        return array_values(array_filter(array_map(fn (int $id) => $found[$id] ?? null, $ids)));
    }
}
