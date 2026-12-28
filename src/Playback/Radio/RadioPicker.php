<?php

namespace App\Playback\Radio;

use Random\Randomizer;

// Chooses the tracks of a radio: those that look like the ones it starts from, drawn at random so
// that two radios from the same track aren't the same.
//
// Close tracks come first, but not the closest only: each has a weight, and the heavier it is the
// more likely it comes early. A track with nothing in common only comes when all the others are gone.
final class RadioPicker
{
    // What each likeness is worth.
    private const GENRE = 4.0;
    // A genre of the artist, not of the track.
    private const RELATED = 0.5;
    private const ARTIST = 2.5;
    // Listened to in the same sitting.
    private const TOGETHER = 2.0;
    // Among tracks that look alike, those the account likes.
    private const FAVORITE = 0.4;
    private const PLAYS = 0.3;
    // Heard today: less likely, not impossible (a small library would run out).
    private const HEARD = 0.25;

    // Tracks between two of the same artist, when there is a choice.
    private const APART = 3;

    public function __construct(
        private readonly Randomizer $random = new Randomizer(),
    ) {}

    /**
     * @param array<int, Candidate> $library  every track, by id
     * @param list<int>             $seeds    the tracks to look like
     * @param array<int, int>       $together how many times each track was listened to along with the seeds
     * @param list<int>             $excluded already in the queue, in order
     *
     * @return list<int>
     */
    public function pick(array $library, array $seeds, array $together, array $excluded, int $count): array
    {
        $seeds = array_intersect_key($library, array_flip($seeds));

        if (!$seeds) {
            return [];
        }

        $rarity = $this->rarity($library);
        $genres = $this->genresOf($seeds, $library);
        $artists = array_flip(array_merge(...array_map(fn (Candidate $seed) => $seed->artists, array_values($seeds))));
        $close = $far = [];
        $left = array_diff_key($library, $seeds, array_flip($excluded));

        // Everything was played: once more, except what was just heard.
        if (count($left) < min($count, 10)) {
            $left = array_diff_key($library, $seeds, array_flip(array_slice($excluded, -10)));
        }

        foreach ($left as $id => $track) {
            $likeness = self::GENRE * $this->sharedGenres($track->genres, $genres, $rarity)
                + (array_intersect_key(array_flip($track->artists), $artists) ? self::ARTIST : 0)
                + self::TOGETHER * min(1, log(1 + ($together[$id] ?? 0)) / log(6));

            if ($likeness > 0) {
                $taste = 1 + ($track->favorite ? self::FAVORITE : 0) + self::PLAYS * min(1, log(1 + $track->plays) / log(21));
                $close[$id] = $likeness ** 2 * $taste * ($track->heardToday ? self::HEARD : 1);
            } else {
                $far[$id] = 1;
            }
        }

        return $this->spread($this->draw($close), $this->draw($far), $library, array_key_last($seeds), $count);
    }

    /**
     * A genre half the library has says little: « Alternative » counts less than « Hard rock ».
     *
     * @param array<int, Candidate> $library
     *
     * @return array<int, float> by genre
     */
    private function rarity(array $library): array
    {
        $tracks = array_count_values(array_merge(...array_map(fn (Candidate $track) => $track->genres, array_values($library))));

        return array_map(fn (int $having) => 0.2 + log(count($library) / $having), $tracks);
    }

    /**
     * The seeds' genres, and, for less, those of their artists' other tracks: with a genre one
     * artist alone has, the radio would only play them.
     *
     * @return array<int, float> what each is worth, 1 at most
     */
    private function genresOf(array $seeds, array $library): array
    {
        $own = array_merge(...array_map(fn (Candidate $seed) => $seed->genres, array_values($seeds)));
        $artists = array_merge(...array_map(fn (Candidate $seed) => $seed->artists, array_values($seeds)));
        $related = array_merge(...array_map(fn (Candidate $track) => array_intersect($track->artists, $artists) ? $track->genres : [], array_values($library)));

        return array_fill_keys($own, 1.0) + array_fill_keys($related, self::RELATED);
    }

    // From 0, nothing in common, to 1, the same genres.
    private function sharedGenres(array $genres, array $wanted, array $rarity): float
    {
        $shared = $all = 0;

        foreach ($genres as $genre) {
            $shared += $rarity[$genre] * ($wanted[$genre] ?? 0);
            $all += $rarity[$genre];
        }

        // The seeds' own genres it doesn't have.
        foreach (array_diff_key($wanted, array_flip($genres)) as $genre => $worth) {
            $all += 1.0 === $worth ? $rarity[$genre] : 0;
        }

        return $all > 0 ? $shared / $all : 0;
    }

    /**
     * A draw where each has its weight in tickets (Efraimidis and Spirakis).
     *
     * @param array<int, float> $weights
     *
     * @return list<int>
     */
    private function draw(array $weights): array
    {
        $keys = array_map(fn (float $weight) => log($this->random->getFloat(PHP_FLOAT_MIN, 1)) / $weight, $weights);
        arsort($keys);

        return array_keys($keys);
    }

    /**
     * The draw, moved so that an artist doesn't come back at once.
     *
     * @param list<int> $close
     * @param list<int> $far   when there is nothing else
     *
     * @return list<int>
     */
    private function spread(array $close, array $far, array $library, int $seed, int $count): array
    {
        $picked = [$seed];
        $artistsOf = fn (array $ids) => array_map(fn (int $id) => $library[$id]->artists, $ids);
        $without = fn (array $ids, array $artists) => array_find_key($ids, fn (int $id) => !array_intersect($library[$id]->artists, $artists));

        while (($close || $far) && count($picked) <= $count) {
            $next = $without($close, array_merge(...$artistsOf(array_slice($picked, -self::APART))));

            // The same artist again, but not three times in a row: rather a track with nothing in common.
            if (null === $next && count($picked) > 1) {
                $next = $without($close, array_intersect(...$artistsOf(array_slice($picked, -2))));
            }

            if (null === $next && count($picked) > 1) {
                $other = $without($far, array_intersect(...$artistsOf(array_slice($picked, -2))));

                if (null !== $other) {
                    array_push($picked, ...array_splice($far, $other, 1));

                    continue;
                }
            }

            if ($close) {
                array_push($picked, ...array_splice($close, $next ?? 0, 1));
            } else {
                array_push($picked, ...array_splice($far, $without($far, array_merge(...$artistsOf(array_slice($picked, -self::APART)))) ?? 0, 1));
            }
        }

        return array_slice($picked, 1);
    }
}
