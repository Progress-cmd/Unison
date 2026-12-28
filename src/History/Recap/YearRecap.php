<?php

namespace App\History\Recap;

use App\Account\Entity\User;
use App\Library\Repository\AlbumRepository;
use App\Library\Repository\ArtistRepository;
use App\Library\Repository\TrackRepository;
use App\Shared\Stats\LocalCalendar;
use Doctrine\DBAL\Connection;

// Everything the year recap shows (templates/history/recap.html.twig), for one account and one
// year, in French local time. The year's listens are read once and worked out here; artists,
// discoveries and what the account added to the library have their own small queries.
final class YearRecap
{
    // Below this, a recap says too little: the page says so instead.
    public const MIN_LISTENS = 10;

    private const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    private const DAYS = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
    private const MOMENTS = [['la nuit', 0, 6], ['le matin', 6, 12], ["l'après-midi", 12, 18], ['le soir', 18, 24]];

    private \DateTimeZone $zone;
    private \DateTimeZone $utc;

    public function __construct(
        private readonly Connection $db,
        private readonly TrackRepository $trackRepository,
        private readonly ArtistRepository $artistRepository,
        private readonly AlbumRepository $albumRepository,
    ) {
        $this->zone = new \DateTimeZone(LocalCalendar::TIMEZONE);
        $this->utc = new \DateTimeZone('UTC');
    }

    /**
     * The years with listens, newest first.
     *
     * @return list<int>
     */
    public function yearsWithListens(User $user): array
    {
        $years = [];

        foreach ($this->db->fetchFirstColumn('SELECT DISTINCT DATE_FORMAT(listened_at, "%Y-%m") FROM listens WHERE user_id = ?', [$user->getId()]) as $month) {
            // A listen of 31 December after 23:00 UTC belongs to the next year in Paris: close enough
            // for a list, the recap itself counts exactly.
            $years[(int) substr($month, 0, 4)] = true;
        }

        krsort($years);

        return array_keys($years);
    }

    // A year's recap opens on 1 December of that year, and stays open after.
    public function isOpen(int $year): bool
    {
        $now = new \DateTimeImmutable('now', $this->zone);
        $current = (int) $now->format('Y');

        return $year < $current || ($year === $current && 12 === (int) $now->format('n'));
    }

    // The year a banner announces: in December the current one, in January the one just over.
    public function announcedYear(User $user): ?int
    {
        $now = new \DateTimeImmutable('now', $this->zone);
        $month = (int) $now->format('n');

        if (12 !== $month && 1 !== $month) {
            return null;
        }

        $year = (int) $now->format('Y') - (1 === $month ? 1 : 0);

        return in_array($year, $this->yearsWithListens($user), true) ? $year : null;
    }

    /**
     * Every year with listens, newest first, in a few figures (the « Tes récaps » page): listens,
     * minutes, the artist and the genre of the year, and whether its recap is open yet.
     *
     * @return list<array{year: int, open: bool, enough: bool, listens: int, minutes: int, topArtist: ?\App\Library\Entity\Artist, topGenre: ?string}>
     */
    public function overview(User $user): array
    {
        $years = [];

        foreach ($this->yearsWithListens($user) as $year) {
            [$start, $end] = $this->bounds($year);
            $params = ['user' => $user->getId(), 'start' => $start, 'end' => $end];
            $totals = $this->db->fetchAssociative(
                'SELECT COUNT(*) AS listens, COALESCE(SUM(t.duration), 0) AS seconds
                   FROM listens l JOIN track t ON t.id = l.track_id
                  WHERE l.user_id = :user AND l.listened_at >= :start AND l.listened_at < :end',
                $params,
            );

            // The list of years is approximate around midnight on 31 December (see yearsWithListens).
            if (0 === (int) $totals['listens']) {
                continue;
            }

            $artistId = $this->db->fetchOne(
                'SELECT ta.artist_id FROM listens l JOIN track_artist ta ON ta.track_id = l.track_id
                  WHERE l.user_id = :user AND l.listened_at >= :start AND l.listened_at < :end
                  GROUP BY ta.artist_id ORDER BY COUNT(*) DESC LIMIT 1',
                $params,
            );

            $years[] = [
                'year' => $year,
                'open' => $this->isOpen($year),
                'enough' => (int) $totals['listens'] >= self::MIN_LISTENS,
                'listens' => (int) $totals['listens'],
                'minutes' => intdiv((int) $totals['seconds'], 60),
                'topArtist' => false !== $artistId ? $this->artistRepository->find($artistId) : null,
                'topGenre' => $this->genres($params)['top'][0]['name'] ?? null,
            ];
        }

        return $years;
    }

    /**
     * The year's most listened track ids, best first (« Écouter ton top »).
     *
     * @return list<int>
     */
    public function topTrackIds(User $user, int $year, int $limit): array
    {
        [$start, $end] = $this->bounds($year);

        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT track_id FROM listens WHERE user_id = ? AND listened_at >= ? AND listened_at < ?
              GROUP BY track_id ORDER BY COUNT(*) DESC, MIN(listened_at) LIMIT '.$limit,
            [$user->getId(), $start, $end],
        ));
    }

    public function build(User $user, int $year): array
    {
        [$start, $end] = $this->bounds($year);
        $params = ['user' => $user->getId(), 'start' => $start, 'end' => $end];

        $rows = $this->db->fetchAllAssociative(
            'SELECT l.listened_at, l.track_id, t.duration, t.album_id
               FROM listens l JOIN track t ON t.id = l.track_id
              WHERE l.user_id = :user AND l.listened_at >= :start AND l.listened_at < :end
              ORDER BY l.listened_at',
            $params,
        );

        $recap = ['year' => $year, 'listens' => count($rows)];

        if ($recap['listens'] < self::MIN_LISTENS) {
            return $recap;
        }

        $seconds = 0;
        $perTrack = [];
        $perAlbum = [];
        $months = array_fill(1, 12, 0);
        $monthSeconds = array_fill(1, 12, 0);
        $hours = array_fill(0, 24, 0);
        $weekdays = array_fill(0, 7, 0);
        $days = [];
        $trackDays = [];

        foreach ($rows as $row) {
            $at = (new \DateTimeImmutable($row['listened_at'], $this->utc))->setTimezone($this->zone);
            $duration = (int) $row['duration'];
            $day = $at->format('Y-m-d');
            $month = (int) $at->format('n');

            $seconds += $duration;
            $perTrack[$row['track_id']] = ($perTrack[$row['track_id']] ?? 0) + 1;

            if (null !== $row['album_id']) {
                $perAlbum[$row['album_id']] = ($perAlbum[$row['album_id']] ?? 0) + 1;
            }

            ++$months[$month];
            $monthSeconds[$month] += $duration;
            ++$hours[(int) $at->format('G')];
            ++$weekdays[(int) $at->format('N') - 1];
            $days[$day] = ($days[$day] ?? 0) + 1;
            $trackDays[$day.'|'.$row['track_id']] = ($trackDays[$day.'|'.$row['track_id']] ?? 0) + 1;
        }

        arsort($perTrack);
        arsort($perAlbum);

        $minutes = intdiv($seconds, 60);
        $previousSeconds = $this->previousYearSeconds($user, $year);
        $topTracks = $this->tracksWithCounts(array_slice($perTrack, 0, 5, true));

        $recap += [
            'minutes' => $minutes,
            'days' => round($seconds / 86400, 1),
            'previousMinutes' => null !== $previousSeconds ? intdiv($previousSeconds, 60) : null,
            'distinctTracks' => count($perTrack),
            'distinctArtists' => $this->distinctArtists($params),
            'discoveries' => $this->discoveries($params),
            'topTracks' => $topTracks,
            'topArtists' => $this->topArtists($params),
            'topAlbums' => $this->albumsWithCounts(array_slice($perAlbum, 0, 5, true)),
            'genres' => $this->genres($params),
            'months' => $this->monthSeries($months, $monthSeconds),
            'moments' => $this->moments($hours),
            'peakHour' => array_search(max($hours), $hours, true),
            'favoriteWeekday' => self::DAYS[array_search(max($weekdays), $weekdays, true)],
            'bestDay' => $this->bestDay($days),
            'streak' => $this->longestStreak(array_keys($days)),
            'activeDays' => count($days),
            'onRepeat' => $this->onRepeat($trackDays),
            'first' => $this->listenAt($rows[0]),
            'last' => $this->listenAt($rows[count($rows) - 1]),
            'library' => $this->library($params),
        ];

        $recap['profile'] = $this->profile($recap, $perTrack);

        return $recap;
    }

    /**
     * The year's first and last moment in Paris, as UTC dates for the queries.
     *
     * @return array{string, string}
     */
    private function bounds(int $year): array
    {
        $format = fn (int $y) => (new \DateTimeImmutable(sprintf('%d-01-01 00:00:00', $y), $this->zone))->setTimezone($this->utc)->format('Y-m-d H:i:s');

        return [$format($year), $format($year + 1)];
    }

    private function previousYearSeconds(User $user, int $year): ?int
    {
        [$start, $end] = $this->bounds($year - 1);
        $seconds = $this->db->fetchOne(
            'SELECT SUM(t.duration) FROM listens l JOIN track t ON t.id = l.track_id WHERE l.user_id = ? AND l.listened_at >= ? AND l.listened_at < ?',
            [$user->getId(), $start, $end],
        );

        return null === $seconds ? null : (int) $seconds;
    }

    private function distinctArtists(array $params): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(DISTINCT ta.artist_id) FROM listens l JOIN track_artist ta ON ta.track_id = l.track_id
              WHERE l.user_id = :user AND l.listened_at >= :start AND l.listened_at < :end',
            $params,
        );
    }

    // Tracks heard for the very first time this year.
    private function discoveries(array $params): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM (SELECT MIN(listened_at) AS first FROM listens WHERE user_id = :user GROUP BY track_id) f
              WHERE f.first >= :start AND f.first < :end',
            $params,
        );
    }

    private function topArtists(array $params): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT ta.artist_id AS id, COUNT(*) AS listens, SUM(t.duration) AS seconds
               FROM listens l JOIN track t ON t.id = l.track_id JOIN track_artist ta ON ta.track_id = l.track_id
              WHERE l.user_id = :user AND l.listened_at >= :start AND l.listened_at < :end
              GROUP BY ta.artist_id ORDER BY listens DESC, seconds DESC LIMIT 5',
            $params,
        );
        $artists = [];

        foreach ($rows as $row) {
            if (null !== $artist = $this->artistRepository->find($row['id'])) {
                $artists[] = ['artist' => $artist, 'listens' => (int) $row['listens'], 'minutes' => intdiv((int) $row['seconds'], 60)];
            }
        }

        return $artists;
    }

    /**
     * The year's genres, the most listened first: the top 5, and how many in all. The share is
     * among the listens of tracks with a genre (one per track, from iTunes).
     *
     * @return array{top: list<array{name: string, listens: int, share: int}>, count: int}
     */
    private function genres(array $params): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT g.name, COUNT(*) AS listens
               FROM listens l JOIN track_genre tg ON tg.track_id = l.track_id JOIN genre g ON g.id = tg.genre_id
              WHERE l.user_id = :user AND l.listened_at >= :start AND l.listened_at < :end
              GROUP BY g.id, g.name ORDER BY listens DESC, g.name ASC',
            $params,
        );
        $total = array_sum(array_column($rows, 'listens'));
        $top = array_map(fn (array $row) => [
            'name' => $row['name'],
            'listens' => (int) $row['listens'],
            'share' => (int) round($row['listens'] / max(1, $total) * 100),
        ], array_slice($rows, 0, 5));

        return ['top' => $top, 'count' => count($rows)];
    }

    /**
     * @param array<int, int> $counts track id => listens, best first
     */
    private function tracksWithCounts(array $counts): array
    {
        $tracks = $this->trackRepository->findByIdsInOrder(array_keys($counts));

        return array_map(fn ($track) => ['track' => $track, 'listens' => $counts[$track->getId()]], $tracks);
    }

    private function albumsWithCounts(array $counts): array
    {
        $albums = [];

        foreach ($counts as $id => $listens) {
            if (null !== $album = $this->albumRepository->find($id)) {
                $albums[] = ['album' => $album, 'listens' => $listens];
            }
        }

        return $albums;
    }

    private function monthSeries(array $months, array $monthSeconds): array
    {
        $best = array_search(max($months), $months, true);

        return [
            'series' => array_map(fn (int $m) => [
                'label' => mb_substr(self::MONTHS[$m - 1], 0, 1),
                'title' => self::MONTHS[$m - 1],
                'value' => $months[$m],
            ], range(1, 12)),
            'best' => self::MONTHS[$best - 1],
            'bestListens' => $months[$best],
            'bestMinutes' => intdiv($monthSeconds[$best], 60),
        ];
    }

    private function moments(array $hours): array
    {
        $total = array_sum($hours);
        $moments = [];

        foreach (self::MOMENTS as [$name, $from, $to]) {
            $count = array_sum(array_slice($hours, $from, $to - $from));
            $moments[] = ['name' => $name, 'hours' => sprintf('%d h – %d h', $from, $to), 'share' => (int) round($count / $total * 100), 'value' => $count];
        }

        return $moments;
    }

    private function bestDay(array $days): array
    {
        $best = array_search(max($days), $days, true);
        $date = new \DateTimeImmutable($best, $this->zone);

        return ['date' => $this->longDate($date), 'listens' => $days[$best]];
    }

    // The most days in a row with at least one listen.
    private function longestStreak(array $days): array
    {
        sort($days);
        $best = ['length' => 0, 'from' => null, 'to' => null];
        $length = 0;
        $from = null;
        $previous = null;

        foreach ($days as $day) {
            $date = new \DateTimeImmutable($day, $this->zone);
            $length = null !== $previous && $previous->modify('+1 day')->format('Y-m-d') === $day ? $length + 1 : 1;
            $from = 1 === $length ? $date : $from;

            if ($length > $best['length']) {
                $best = ['length' => $length, 'from' => $from, 'to' => $date];
            }

            $previous = $date;
        }

        return [
            'length' => $best['length'],
            'from' => $best['from'] ? $this->longDate($best['from']) : null,
            'to' => $best['to'] ? $this->longDate($best['to']) : null,
        ];
    }

    // The track played the most times on one single day.
    private function onRepeat(array $trackDays): ?array
    {
        arsort($trackDays);
        $key = array_key_first($trackDays);
        [$day, $trackId] = explode('|', $key);

        if ($trackDays[$key] < 3) {
            return null;
        }

        $track = $this->trackRepository->find($trackId);

        return $track ? ['track' => $track, 'times' => $trackDays[$key], 'date' => $this->longDate(new \DateTimeImmutable($day, $this->zone))] : null;
    }

    private function listenAt(array $row): array
    {
        $at = (new \DateTimeImmutable($row['listened_at'], $this->utc))->setTimezone($this->zone);

        return ['track' => $this->trackRepository->find($row['track_id']), 'date' => $this->longDate($at), 'time' => $at->format('G \h i')];
    }

    private function library(array $params): array
    {
        $count = fn (string $sql) => (int) $this->db->fetchOne($sql, $params);

        return [
            'imported' => $count('SELECT COUNT(*) FROM track WHERE passing = 0 AND added_by_id = :user AND created_at >= :start AND created_at < :end'),
            'favorites' => $count('SELECT COUNT(*) FROM favorite_track WHERE user_id = :user AND added_at >= :start AND added_at < :end'),
            'playlists' => $count('SELECT COUNT(*) FROM playlist WHERE created_by_id = :user AND created_at >= :start AND created_at < :end'),
        ];
    }

    // A small portrait: how the account listens (in a loop, discovering, hopping between artists,
    // or a bit of everything), and when.
    private function profile(array $recap, array $perTrack): array
    {
        $topShare = reset($perTrack) / $recap['listens'];
        $discovery = $recap['discoveries'] / max(1, $recap['distinctTracks']);
        $variety = $recap['distinctArtists'] / max(1, $recap['distinctTracks']);
        $moment = array_reduce($recap['moments'], fn ($best, $m) => null === $best || $m['value'] > $best['value'] ? $m : $best);

        [$title, $text] = match (true) {
            $topShare >= 0.08 => ['En boucle', 'Quand un titre te plaît, tu ne le lâches plus : ton n°1 représente à lui seul '.round($topShare * 100).' % de tes écoutes.'],
            $discovery >= 0.6 => ['À l\'affût', 'Tu pars sans cesse à la découverte : '.round($discovery * 100).' % des titres que tu as écoutés cette année étaient nouveaux pour toi.'],
            $variety >= 0.6 => ['Touche-à-tout', 'Tu passes d\'un univers à l\'autre : '.$recap['distinctArtists'].' artistes différents pour '.$recap['distinctTracks'].' titres.'],
            default => ['En équilibre', 'Entre tes classiques et tes découvertes, tu as trouvé ton rythme.'],
        };

        return ['title' => $title, 'text' => $text, 'moment' => $moment['name'], 'momentShare' => $moment['share']];
    }

    private function longDate(\DateTimeImmutable $date): string
    {
        return sprintf('%s %d %s', self::DAYS[(int) $date->format('N') - 1], (int) $date->format('j'), self::MONTHS[(int) $date->format('n') - 1]);
    }
}
