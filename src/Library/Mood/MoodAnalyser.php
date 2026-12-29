<?php

namespace App\Library\Mood;

// Finds the energy and the tempo of a track from the level of four frequency bands over time
// (MoodMeter gets them from ffmpeg).
final class MoodAnalyser
{
    // Levels a second, for each band.
    public const RATE = 100;
    // Upper limits, in Hz, of all the bands but the last: bass, low mids, high mids, highs.
    public const BANDS = [150, 800, 4000];

    private const SLOWEST = 50;
    private const FASTEST = 210;
    // Where a listener taps their foot most often. A beat also fits half and twice its tempo: the
    // nearest to this one wins.
    private const USUAL_TEMPO = 118;
    // When the track is that many times more alike every two beats than from one beat to the next, every
    // other beat is hardly there: the notes between the beats were counted too (« Let Her Go », 75
    // and not 150). At the right tempo, it's 1.5 times at most.
    private const EVERY_OTHER = 1.7;
    // Below, the best tempo is only the least bad.
    private const FAINTEST_BEAT = 0.05;
    private const SILENCE = 0.0005;

    /**
     * @param list<list<float>> $bands the levels (0 to 1) of each band, all as long
     *
     * @return Mood|null null when it's too short to tell
     */
    public function analyse(array $bands): ?Mood
    {
        $count = count($bands[0] ?? []);

        if ($count < 5 * self::RATE) {
            return null;
        }

        $levels = array_map(fn (array $band) => array_sum($band) / $count, $bands);
        $level = array_sum($levels);

        if ($level < self::SILENCE) {
            return new Mood(0, null);
        }

        $onsets = $this->onsets($bands, $levels);
        [$tempo, $beat] = $this->tempo($onsets);

        // Each from 0 to 1, between what the calmest and the most energetic tracks give.
        $loud = $this->scale(20 * log10($level), -15, -4.5);
        $bright = $this->scale(($levels[2] + $levels[3]) / $level, 0.15, 0.42);
        $busy = $this->scale(array_sum($onsets) / $count, 0.5, 1.1);
        $driving = $this->scale($beat, 0.1, 0.6);

        return new Mood(
            (int) round(100 * (0.45 * $loud + 0.2 * $bright + 0.2 * $busy + 0.15 * $driving)),
            $beat < self::FAINTEST_BEAT ? null : (int) round($tempo),
        );
    }

    /**
     * How much starts at each moment (a drum hit, a note): the rises of every band, added up. In
     * proportion to the level, so a quiet track counts as much as a loud one.
     *
     * @param list<list<float>> $bands
     * @param list<float>       $levels
     *
     * @return list<float>
     */
    private function onsets(array $bands, array $levels): array
    {
        $count = count($bands[0]);
        $onsets = array_fill(0, $count, 0.0);

        foreach ($bands as $i => $band) {
            // Keeps near silence from counting as a rise.
            $floor = 0.05 * $levels[$i] + 0.00001;
            $log = array_map(fn (float $level) => log(max(0, $level) + $floor), $band);

            for ($t = 3; $t < $count; ++$t) {
                $rise = $log[$t] + $log[$t - 1] - $log[$t - 2] - $log[$t - 3];

                if ($rise > 0) {
                    $onsets[$t] += $rise;
                }
            }
        }

        return $onsets;
    }

    /**
     * The time after which the onsets come again, best over several beats in a row.
     *
     * @param list<float> $onsets
     *
     * @return array{float, float} the tempo, and how marked it is (0 to 1)
     */
    private function tempo(array $onsets): array
    {
        $repeats = $this->repeats($this->peaks($onsets));
        $longest = count($repeats) - 2;
        $at = function (float $lag) use ($repeats): float {
            $before = (int) $lag;

            return $repeats[$before] + ($lag - $before) * ($repeats[$before + 1] - $repeats[$before]);
        };
        [$best, $bestScore] = [0.0, -INF];

        for ($tempo = self::SLOWEST; $tempo <= self::FASTEST; $tempo += 0.5) {
            $lag = 60 * self::RATE / $tempo;
            $score = $weights = 0;

            // Three beats count less: they also come back in tunes in 3/2 of the tempo.
            foreach ([1 => 1, 2 => 1, 3 => 0.5, 4 => 1] as $beats => $weight) {
                if ($beats * $lag <= $longest) {
                    $score += $weight * $at($beats * $lag);
                    $weights += $weight;
                }
            }

            $score = $score / $weights * exp(-0.5 * (log($tempo / self::USUAL_TEMPO, 2) / 0.7) ** 2);

            if ($score > $bestScore) {
                [$best, $bestScore] = [$tempo, $score];
            }
        }

        $lag = 60 * self::RATE / $best;

        if ($best / 2 >= self::SLOWEST && 2 * $lag <= $longest && $at(2 * $lag) > self::EVERY_OTHER * max(0, $at($lag))) {
            $best /= 2;
        }

        return [$best, max(0, $bestScore)];
    }

    /**
     * What rises above the second around it.
     *
     * @param list<float> $onsets
     *
     * @return list<float>
     */
    private function peaks(array $onsets): array
    {
        $count = count($onsets);
        $around = intdiv(self::RATE, 2);
        $sums = [0.0];

        foreach ($onsets as $i => $onset) {
            $sums[] = $sums[$i] + $onset;
        }

        $peaks = [];

        foreach ($onsets as $i => $onset) {
            $from = max(0, $i - $around);
            $to = min($count, $i + $around + 1);
            $peaks[] = max(0, $onset - ($sums[$to] - $sums[$from]) / ($to - $from));
        }

        return $peaks;
    }

    /**
     * How alike the peaks are to themselves, moved by each number of levels (autocorrelation): 1 is
     * the same, 0 no more than by chance.
     *
     * @param list<float> $peaks
     *
     * @return list<float>
     */
    private function repeats(array $peaks): array
    {
        $count = count($peaks);
        // Four beats at the slowest tempo it can hold, with one more for the values in between.
        $longest = min((int) (4 * 60 * self::RATE / self::SLOWEST) + 1, intdiv($count, 2));
        $repeats = [];

        for ($lag = 0; $lag <= $longest; ++$lag) {
            $sum = 0.0;

            for ($i = $lag; $i < $count; ++$i) {
                $sum += $peaks[$i] * $peaks[$i - $lag];
            }

            $repeats[] = $sum / ($count - $lag);
        }

        // The first ones are the peak itself, still going.
        $rest = array_slice($repeats, 20);
        $chance = array_sum($rest) / count($rest);
        $same = $repeats[0] - $chance;

        return array_map(fn (float $repeat) => $same > 0 ? ($repeat - $chance) / $same : 0.0, $repeats);
    }

    private function scale(float $value, float $from, float $to): float
    {
        return max(0, min(1, ($value - $from) / ($to - $from)));
    }
}
