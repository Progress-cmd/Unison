<?php

namespace App\Library\Lyrics;

// Reads the LRC format: « [01:02.50]words », several times for a line sung again.
final class Lrc
{
    // A silence as long as this between two lines is shown, instead of leaving the last words lit.
    private const SILENCE = 4;
    private const NOTE = '♪';

    /** @return list<array{at: float, text: string}> */
    public static function parse(string $words): array
    {
        $lines = [];

        foreach (preg_split('/\R/', $words) as $row) {
            if (!preg_match('/^((?:\s*\[\d+:\d+(?:[.:]\d+)?\])+)(.*)$/', $row, $parts)) {
                continue;
            }

            // Some give the time of each word, « <01:02.50> ».
            $text = trim(preg_replace(['/<\d+:\d+(?:[.:]\d+)?>/', '/\s+/'], ['', ' '], $parts[2]));
            preg_match_all('/\[(\d+):(\d+)(?:[.:](\d+))?\]/', $parts[1], $times, \PREG_SET_ORDER);

            foreach ($times as $time) {
                $lines[] = ['at' => $time[1] * 60 + (float) ($time[2].'.'.($time[3] ?? 0)), 'text' => self::NOTE === $text ? '' : $text];
            }
        }

        usort($lines, fn (array $a, array $b) => $a['at'] <=> $b['at']);
        $shown = [];

        foreach ($lines as $i => $line) {
            if ('' !== $line['text']) {
                $shown[] = $line;
            } elseif ($shown && self::NOTE !== end($shown)['text'] && isset($lines[$i + 1]) && $lines[$i + 1]['at'] - $line['at'] >= self::SILENCE) {
                $shown[] = ['at' => $line['at'], 'text' => self::NOTE];
            }
        }

        return $shown;
    }
}
