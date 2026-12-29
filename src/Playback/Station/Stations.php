<?php

namespace App\Playback\Station;

use App\Account\Entity\User;
use App\Library\Entity\Track;
use App\Library\Repository\TrackRepository;
use App\Playback\Message\FindOutsideTracks;
use App\Playback\Outside\OutsideTracks;
use App\Shared\Stats\LocalCalendar;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Random\Randomizer;
use Symfony\Component\Messenger\MessageBusInterface;

// What the tiles of the home page play.
final class Stations
{
    // Fewer tracks than that isn't worth a tile.
    private const MIN = 5;
    private const LIST = 50;
    // What an endless one starts with, then how many come at a time.
    private const START = 20;
    private const BATCH = 9;
    private const LONG_AGO = '-2 months';
    // The listens that tell the habits, and the taste of the moment.
    private const HABITS = '-6 months';
    private const TASTE = '-3 months';
    // Tracks the discoveries look like. Those already here may come from further down the list: it
    // moves with each listen, and what was downloaded must not be forgotten.
    private const SEEDS = 15;
    private const SEEDS_READY = 60;
    // « Ça monte »: in seconds.
    private const RISE = 3600;
    private const RISE_TRACK = [60, 600];
    // Between two requests for discoveries when none came: YouTube may be limiting us.
    private const ASK_AGAIN = 300;

    public function __construct(
        private readonly Connection $db,
        private readonly TrackRepository $trackRepository,
        private readonly OutsideTracks $outsideTracks,
        private readonly MessageBusInterface $bus,
        private readonly CacheItemPoolInterface $cache,
        private readonly Randomizer $random = new Randomizer(),
    ) {}

    /**
     * The tiles of the home page, in order. One that has too little to play isn't there.
     *
     * @return list<array{station: Station, title: string, coming: bool}>
     */
    public function tiles(User $user): array
    {
        if (!$user->hasStations()) {
            return [];
        }

        $library = $this->library($user);
        $stations = array_filter(Station::cases(), fn (Station $station) => match (true) {
            $station->hasOutside() => $library && $user->hasDiscoveries(),
            Station::Random === $station => (bool) $library,
            default => count($this->ours($user, $station, $library)) >= self::MIN,
        });
        // None is ready yet: said on the tile that plays nothing else.
        $coming = in_array(Station::Fresh, $stations, true) && 0 === $this->stock($user, $library);
        $now = new \DateTimeImmutable();

        return array_map(fn (Station $station) => [
            'station' => $station,
            'title' => $station->title($now),
            'coming' => $coming && Station::Fresh === $station,
        ], array_values($stations));
    }

    /**
     * The queue a tile starts with. The tracks passing through must be visible (WithPassingTracks).
     *
     * @return list<Track>
     */
    public function queue(User $user, Station $station): array
    {
        $library = $this->library($user);
        $ours = $this->ours($user, $station, $library);

        if (!$station->isEndless()) {
            return $this->trackRepository->findByIdsInOrder($ours);
        }

        $ours = array_slice($ours, 0, self::START);
        $outside = $station->hasOutside() ? $this->outside($user, $library, [], intdiv(self::START, OutsideTracks::ONE_IN - 1)) : [];

        return OutsideTracks::mix($this->trackRepository->findByIdsInOrder($ours), $outside);
    }

    /**
     * The next tracks of an endless one.
     *
     * @param list<int> $queued  already in the queue, in order
     * @param int|null  $outside only that many discoveries, for the queue already there
     *
     * @return list<Track>
     */
    public function more(User $user, Station $station, array $queued, ?int $outside = null): array
    {
        if (!$station->isEndless()) {
            return [];
        }

        $library = $this->library($user);
        $discoveries = $station->hasOutside()
            ? $this->outside($user, $library, $queued, min($outside ?? self::BATCH, Station::Fresh === $station ? self::BATCH : intdiv(self::BATCH, OutsideTracks::ONE_IN)))
            : [];

        if (null !== $outside || Station::Fresh === $station) {
            return $discoveries;
        }

        // Half the library must have played before a track comes back: a small one would run out.
        $recent = array_flip(array_slice($queued, -min(count($queued), intdiv(count($library), 2)) ?: count($queued)));
        $ours = array_filter($this->ours($user, $station, $library), fn (int $id) => !isset($recent[$id]));

        return OutsideTracks::mix($this->trackRepository->findByIdsInOrder(array_slice($ours, 0, self::BATCH - count($discoveries))), $discoveries);
    }

    /**
     * Discoveries for a mix made in one go (the music apps): those that go with it, then others to the
     * account's taste. The first ones take a minute each to come, and such a mix can't wait for them.
     * The tracks passing through must be visible.
     *
     * @param list<int> $seeds
     *
     * @return list<Track>
     */
    public function discoveriesFor(User $user, array $seeds, int $count): array
    {
        if (!$user->hasDiscoveries() || !$seeds || $count < 1) {
            return [];
        }

        $picked = $this->outsideTracks->pick($user, $seeds, $seeds, $count);

        if (count($this->outsideTracks->ready($user, $seeds, [...$seeds, ...$picked])['new']) < OutsideTracks::STOCK) {
            $this->bus->dispatch(new FindOutsideTracks($user->getId(), $seeds, [...$seeds, ...$picked]));
        }

        return [
            ...$this->trackRepository->findByIdsInOrder($picked),
            ...$this->outside($user, $this->library($user), [...$seeds, ...$picked], $count - count($picked)),
        ];
    }

    /**
     * The tracks of the library a tile plays, in order.
     *
     * @param array<int, array<string, mixed>> $library
     *
     * @return list<int>
     */
    private function ours(User $user, Station $station, array $library): array
    {
        $random = $this->random;
        $longAgo = $this->utc(self::LONG_AGO);
        $keep = fn (callable $test) => array_slice($random->shuffleArray(array_keys(array_filter($library, $test))), 0, self::LIST);

        return match ($station) {
            Station::Random, Station::Mixed => $random->shuffleArray(array_keys($library)),
            Station::Fresh => [],
            Station::LongAgo => $keep(fn (array $track) => null !== $track['last'] && $track['last'] < $longAgo && ($track['plays'] > 1 || $track['favorite'])),
            Station::Never => $keep(fn (array $track) => !$track['plays']),
            Station::Habits => $this->draw($this->habits($user, $library)),
            Station::Others => $this->draw(array_filter(array_map(
                fn (array $track) => !$track['plays'] && ($track['hearts'] || $track['theirs'] > 1) ? 2 * $track['hearts'] + $track['theirs'] : 0,
                $library,
            ))),
            Station::Rising => $this->rising($library),
        };
    }

    /**
     * How much each track goes with this moment: listened to within two hours of it, whatever the
     * day, three times as much on the same day of the week.
     *
     * @param array<int, array<string, mixed>> $library
     *
     * @return array<int, int>
     */
    private function habits(User $user, array $library): array
    {
        $zone = new \DateTimeZone(LocalCalendar::TIMEZONE);
        $utc = new \DateTimeZone('UTC');
        $now = new \DateTimeImmutable('now', $zone);
        $weights = [];

        // An hour more on each side: the clocks change twice a year, the database knows only UTC.
        $hours = array_map(fn (int $apart) => (int) $now->modify("$apart hours")->setTimezone($utc)->format('G'), range(-3, 3));
        $rows = $this->db->iterateNumeric(
            "SELECT track_id, DATE_FORMAT(listened_at, '%Y-%m-%d %H:00') FROM listens WHERE user_id = ? AND listened_at > ? AND HOUR(listened_at) IN (?)",
            [$user->getId(), $this->utc(self::HABITS), $hours],
            [2 => ArrayParameterType::INTEGER],
        );
        $weightOf = [];

        foreach ($rows as [$id, $hour]) {
            if (!isset($weightOf[$hour])) {
                $date = (new \DateTimeImmutable($hour, $utc))->setTimezone($zone);
                $apart = abs((int) $date->format('G') - (int) $now->format('G'));
                $weightOf[$hour] = min($apart, 24 - $apart) > 2 ? 0 : ($date->format('N') === $now->format('N') ? 3 : 1);
            }

            if ($weightOf[$hour] && isset($library[$id])) {
                $weights[$id] = ($weights[$id] ?? 0) + $weightOf[$hour];
            }
        }

        return $weights;
    }

    /**
     * An hour that goes from the calmest to the loudest: the library cut in as many slices as there
     * are tracks to play, by energy, and one track drawn from each.
     *
     * @param array<int, array<string, mixed>> $library
     *
     * @return list<int>
     */
    private function rising(array $library): array
    {
        $measured = array_filter($library, fn (array $track) => null !== $track['energy'] && $track['duration'] >= self::RISE_TRACK[0] && $track['duration'] <= self::RISE_TRACK[1]);

        if (count($measured) < 2 * self::MIN) {
            return [];
        }

        $ids = array_keys($measured);
        usort($ids, fn (int $a, int $b) => $measured[$a]['energy'] <=> $measured[$b]['energy'] ?: $a <=> $b);

        $count = count($ids);
        $slices = min($count, (int) round(self::RISE / (array_sum(array_column($measured, 'duration')) / $count)));

        return array_map(
            fn (int $i) => $ids[$this->random->getInt(intdiv($i * $count, $slices), intdiv(($i + 1) * $count, $slices) - 1)],
            range(0, $slices - 1),
        );
    }

    /**
     * Draws tracks at random, the heavier ones more likely to come first.
     *
     * @param array<int, int> $weights
     *
     * @return list<int>
     */
    private function draw(array $weights): array
    {
        $keys = array_map(fn (int $weight) => $this->random->nextFloat() ** (1 / $weight), $weights);
        arsort($keys);

        return array_slice(array_keys($keys), 0, self::LIST);
    }

    /**
     * Discoveries that are ready, and asks the worker for the next ones.
     *
     * @param array<int, array<string, mixed>> $library
     * @param list<int>                        $queued
     *
     * @return list<Track>
     */
    private function outside(User $user, array $library, array $queued, int $count): array
    {
        if (!$user->hasDiscoveries() || $count < 1) {
            return [];
        }

        $picked = $this->outsideTracks->pick($user, $this->taste($library, self::SEEDS_READY), $queued, $count);
        $this->stock($user, $library, [...$queued, ...$picked], [] !== $picked);

        return $this->trackRepository->findByIdsInOrder($picked);
    }

    /**
     * How many discoveries are ready. Asks for more when there are few: a tile that made one wait a
     * minute before its first note wouldn't be touched twice.
     *
     * @param array<int, array<string, mixed>> $library
     * @param list<int>                        $queued
     */
    private function stock(User $user, array $library, array $queued = [], bool $now = false): int
    {
        $seeds = $this->taste($library, self::SEEDS);
        ['new' => $new, 'again' => $again] = $this->outsideTracks->ready($user, $this->taste($library, self::SEEDS_READY), $queued);

        if ($seeds && count($new) < OutsideTracks::STOCK) {
            $asked = $this->cache->getItem('outside_asked_'.$user->getId());

            if ($now || !$asked->isHit()) {
                $this->cache->save($asked->set(true)->expiresAfter(self::ASK_AGAIN));
                $this->bus->dispatch(new FindOutsideTracks($user->getId(), $seeds, $queued));
            }
        }

        return count($new) + count($again);
    }

    /**
     * What the discoveries look like: the tracks most listened to lately, and the favourites.
     *
     * @param array<int, array<string, mixed>> $library
     *
     * @return list<int>
     */
    private function taste(array $library, int $count): array
    {
        $ids = array_keys($library);
        $score = fn (int $id) => $library[$id]['recent'] + ($library[$id]['favorite'] ? 3 : 0);
        // Nothing listened to yet: the latest arrivals.
        usort($ids, fn (int $a, int $b) => $score($b) <=> $score($a) ?: $b <=> $a);

        return array_slice($ids, 0, $count);
    }

    /**
     * What the account, and the others, made of each track of the library.
     *
     * @return array<int, array{cover: ?string, energy: ?int, duration: int, favorite: int, plays: int, last: ?string, recent: int, theirs: int, hearts: int}>
     */
    private function library(User $user): array
    {
        return $this->db->fetchAllAssociativeIndexed(
            'SELECT t.id, t.cover, t.energy, t.duration,
                    COALESCE(f.mine, 0) favorite, COALESCE(f.hearts, 0) hearts,
                    COALESCE(l.plays, 0) plays, l.last, COALESCE(l.recent, 0) recent, COALESCE(l.theirs, 0) theirs
               FROM track t
               LEFT JOIN (SELECT track_id, SUM(user_id = :user) mine, SUM(user_id <> :user) hearts FROM favorite_track GROUP BY track_id) f ON f.track_id = t.id
               LEFT JOIN (SELECT track_id, SUM(user_id = :user) plays, MAX(IF(user_id = :user, listened_at, NULL)) last,
                                 SUM(user_id = :user AND listened_at > :taste) recent, SUM(user_id <> :user) theirs
                            FROM listens GROUP BY track_id) l ON l.track_id = t.id
              WHERE t.passing = 0
              ORDER BY t.id',
            ['user' => $user->getId(), 'taste' => $this->utc(self::TASTE)],
        );
    }

    private function utc(string $when): string
    {
        return (new \DateTimeImmutable($when, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
