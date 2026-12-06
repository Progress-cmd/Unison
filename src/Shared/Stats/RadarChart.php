<?php

namespace App\Shared\Stats;

// The geometry of a radar chart (templates/shared/_charts.html.twig, macro radar): one axis per
// row, around a circle, starting at the top. Twig has no sine nor cosine, so it is worked out here.
//
// The distance from the centre follows the square root of the value: with one genre far ahead
// (40 listens against 2), a straight scale would draw a needle and flatten all the others.
// The numbers themselves are written next to the labels and in the table.
final class RadarChart
{
    // The web is drawn in a 300 × 300 box; the SVG adds room around it for the labels.
    private const CENTRE = 150;
    private const RADIUS = 92;
    private const LABEL = 112;
    private const RINGS = 4;

    /**
     * @param list<array{name: string, value: int}> $rows
     *
     * @return array{axes: list<array>, rings: list<string>, shape: string}|null null under 3 rows:
     *                                                                         a web needs three axes
     */
    public static function build(array $rows): ?array
    {
        $count = count($rows);

        if ($count < 3) {
            return null;
        }

        $max = max(array_column($rows, 'value'));
        $total = array_sum(array_column($rows, 'value'));
        $axes = [];
        $shape = [];

        foreach (array_values($rows) as $i => $row) {
            $angle = -M_PI / 2 + 2 * M_PI * $i / $count;
            [$cos, $sin] = [cos($angle), sin($angle)];
            $reach = $max > 0 ? sqrt($row['value'] / $max) : 0;
            $point = self::at($cos, $sin, self::RADIUS * $reach);
            $shape[] = $point;

            $axes[] = [
                'name' => $row['name'],
                'value' => $row['value'],
                'share' => (int) round($row['value'] / max(1, $total) * 100),
                'end' => self::at($cos, $sin, self::RADIUS),
                'point' => $point,
                // Two lines (name, share): those at the bottom go a line lower, so as not to touch the web.
                'label' => self::at($cos, $sin, self::LABEL + ($sin > 0.2 ? 12 : 0)),
                // Labels on the left end at their point, on the right start there, centred top and bottom.
                'anchor' => abs($cos) < 0.2 ? 'middle' : ($cos < 0 ? 'end' : 'start'),
                // Labels at the top sit a line higher, those at the sides are centred on their point.
                'baseline' => abs($sin) <= 0.2 ? 'middle' : 'auto',
                'lift' => $sin < -0.2,
            ];
        }

        $rings = [];

        for ($r = 1; $r <= self::RINGS; ++$r) {
            $ring = [];

            foreach ($axes as $i => $axis) {
                $angle = -M_PI / 2 + 2 * M_PI * $i / $count;
                $ring[] = self::at(cos($angle), sin($angle), self::RADIUS * $r / self::RINGS);
            }

            $rings[] = implode(' ', array_map(fn ($p) => $p['x'].','.$p['y'], $ring));
        }

        return [
            'axes' => $axes,
            'rings' => $rings,
            'shape' => implode(' ', array_map(fn ($p) => $p['x'].','.$p['y'], $shape)),
            'centre' => self::CENTRE,
        ];
    }

    /**
     * @return array{x: float, y: float}
     */
    private static function at(float $cos, float $sin, float $distance): array
    {
        return ['x' => round(self::CENTRE + $cos * $distance, 1), 'y' => round(self::CENTRE + $sin * $distance, 1)];
    }
}
