<?php

namespace App\Playlist\Smart;

// Keeps the tracks around the sliders of the mood page.
final class MoodFilter
{
    // Fewer than that around the sliders (a small library, a rare mix): the nearest ones complete it.
    public const FEWEST = 15;

    /**
     * @param array<int, array<string, float|null>> $places where each track is on each slider, 0 to 1; null: not known
     * @param array<string, int>                    $dials  the sliders that count, 0 to 100
     *
     * @return list<int> the tracks kept, in the order they came
     */
    public function keep(array $places, array $dials): array
    {
        $gaps = [];
        $around = 0;

        foreach ($places as $id => $place) {
            $furthest = 0.0;
            $sum = 0.0;

            foreach ($dials as $dial => $value) {
                if (null === $place[$dial]) {
                    continue 2;
                }

                $gap = abs($place[$dial] - $value / 100);
                $furthest = max($furthest, $gap);
                $sum += $gap ** 2;
            }

            // Those around every slider come before all the others.
            $isAround = $furthest <= Dial::REACH + 0.000001;
            $around += (int) $isAround;
            $gaps[$id] = $sum + ($isAround ? 0 : 10);
        }

        $nearest = $gaps;
        asort($nearest);
        $kept = array_slice($nearest, 0, max($around, self::FEWEST), true);

        return array_keys(array_intersect_key($gaps, $kept));
    }
}
