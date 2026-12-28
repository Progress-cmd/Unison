<?php

namespace App\Playlist\Smart;

use App\Account\Entity\User;
use App\Library\Entity\Genre;
use App\Library\Entity\Track;
use App\Playlist\Entity\SmartPlaylist;
use App\Shared\Stats\LocalCalendar;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

// The tracks that follow the rules of a smart playlist, at the time they are asked for.
final class SmartTracks
{
    private const DATE = 'Y-m-d H:i:s';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MoodFilter $moodFilter,
    ) {}

    /** @return list<SmartPlaylist> those of the account, by name */
    public function playlists(User $user): array
    {
        return $this->em->getRepository(SmartPlaylist::class)->findBy(['owner' => $user], ['name' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * The same with what their cards show: how many tracks, and four covers at most.
     *
     * @return list<array{playlist: SmartPlaylist, tracks: int, covers: list<string>}>
     */
    public function cards(User $user): array
    {
        return array_map(function (SmartPlaylist $playlist): array {
            $ids = $this->list($playlist)->ids;

            return ['playlist' => $playlist, 'tracks' => count($ids), 'covers' => array_slice($this->covers($ids), 0, 4)];
        }, $this->playlists($user));
    }

    /**
     * The covers of the first tracks, each once. The album's rather than theirs: its tracks have the
     * same picture under different names.
     *
     * @param list<int> $ids
     *
     * @return list<string>
     */
    public function covers(array $ids): array
    {
        $first = array_slice($ids, 0, 40);
        $covers = $first ? $this->em->getConnection()->fetchAllKeyValue('SELECT t.id, COALESCE(al.cover, t.cover) FROM track t LEFT JOIN album al ON al.id = t.album_id WHERE t.id IN (?)', [$first], [ArrayParameterType::INTEGER]) : [];

        return array_values(array_unique(array_filter(array_map(fn (int $id) => $covers[$id] ?? null, $first))));
    }

    // The tracks the sliders can't find yet.
    public function unmeasured(): int
    {
        return $this->em->getRepository(Track::class)->count(['energy' => null]);
    }

    // The draw: what a random order depends on, instead of the playlist and the day.
    public function list(SmartPlaylist $playlist, ?string $draw = null): SmartList
    {
        $rules = ['1 = 1'];
        $values = ['user' => $playlist->getOwner()->getId()];

        if (null !== $playlist->getFavorite()) {
            $rules[] = $playlist->getFavorite() ? 'f.id IS NOT NULL' : 'f.id IS NULL';
        }

        if (!$playlist->getGenres()->isEmpty()) {
            $rules[] = 'EXISTS (SELECT 1 FROM track_genre g WHERE g.track_id = t.id AND g.genre_id IN (:genres))';
            $values['genres'] = $playlist->getGenres()->map(fn (Genre $genre) => $genre->getId())->getValues();
        }

        if ($playlist->getAdded()) {
            $rules[] = 't.created_at >= :added';
            $values['added'] = $playlist->getAdded()->since()->format(self::DATE);
        }

        if (0 === $playlist->getMinListens()) {
            $rules[] = 'l.track_id IS NULL';
        } elseif (null !== $playlist->getMinListens()) {
            $rules[] = 'l.plays >= :plays';
            $values['plays'] = $playlist->getMinListens();
        }

        if ($playlist->getUnheardDays()) {
            $rules[] = '(l.last IS NULL OR l.last < :heard)';
            $values['heard'] = (new \DateTimeImmutable(sprintf('-%d days', $playlist->getUnheardDays()), new \DateTimeZone('UTC')))->format(self::DATE);
        }

        if ($playlist->getLength()) {
            $rules[] = 't.duration BETWEEN :shortest AND :longest';
            [$values['shortest'], $values['longest']] = $playlist->getLength()->bounds();
        }

        if (SmartSort::Random === $playlist->getSort()) {
            // The same order all day: the page, the player and the app show one list.
            $values['seed'] = $draw ?? $playlist->getId().(new \DateTimeImmutable('now', new \DateTimeZone(LocalCalendar::TIMEZONE)))->format('Y-m-d');
        }

        $rows = $this->em->getConnection()->fetchAllKeyValue(
            'SELECT t.id, t.duration
               FROM track t
               LEFT JOIN favorite_track f ON f.track_id = t.id AND f.user_id = :user
               LEFT JOIN (SELECT track_id, COUNT(*) plays, MAX(listened_at) last FROM listens WHERE user_id = :user GROUP BY track_id) l ON l.track_id = t.id
              WHERE '.implode(' AND ', ['t.passing = 0', ...$rules]).'
              ORDER BY '.match ($playlist->getSort()) {
                SmartSort::Newest => 't.created_at DESC, t.id DESC',
                SmartSort::MostPlayed => 'l.plays DESC, l.last DESC, t.id',
                SmartSort::LongUnheard => 'l.last, t.created_at, t.id',
                SmartSort::Random => 'MD5(CONCAT(t.id, :seed)), t.id',
                SmartSort::Title => 't.title, t.id',
            },
            $values,
            ['genres' => ArrayParameterType::INTEGER],
        );

        if ($playlist->dials()) {
            $places = $this->places($playlist->getOwner());
            $around = $this->moodFilter->keep(array_intersect_key(array_replace($rows, $places), $rows), $playlist->dials());
            $rows = array_intersect_key($rows, array_flip($around));
        }

        $kept = array_slice($rows, 0, $playlist->getSize(), true);

        return new SmartList(array_keys($kept), array_sum($kept), count($rows));
    }

    /**
     * Where every track of the library is on each slider (Dial), from 0 to 1: how many are below it.
     *
     * @return array<int, array<string, float|null>>
     */
    private function places(User $user): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociativeIndexed(
            'SELECT t.id,
                    IF(t.energy IS NULL, NULL, PERCENT_RANK() OVER (PARTITION BY t.energy IS NULL ORDER BY t.energy)) energy,
                    IF(t.tempo IS NULL, NULL, PERCENT_RANK() OVER (PARTITION BY t.tempo IS NULL ORDER BY t.tempo)) pace,
                    -- Never listened to: all at the end, well away from those listened to once.
                    IF(l.plays IS NULL, 1, 0.75 * PERCENT_RANK() OVER (PARTITION BY l.plays IS NULL ORDER BY l.plays DESC)) discovery
               FROM track t
               LEFT JOIN (SELECT track_id, COUNT(*) plays FROM listens WHERE user_id = :user GROUP BY track_id) l ON l.track_id = t.id
              WHERE t.passing = 0',
            ['user' => $user->getId()],
        );

        return array_map(fn (array $row) => array_map(fn (mixed $place) => null === $place ? null : (float) $place, $row), $rows);
    }
}
