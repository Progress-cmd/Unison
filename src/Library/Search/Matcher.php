<?php

namespace App\Library\Search;

use Symfony\Component\String\UnicodeString;

// Finds the names a search is about, typing mistakes included, and puts the best first.
//
// Every word of the search has to be somewhere in the item, in any of its fields: « daft one more »
// finds One More Time. Accents, capitals and punctuation don't count. Only when nothing has the
// words as typed, words a letter or two away are accepted: « linkin prak » finds Linkin Park, while
// « love » doesn't bring every « live ».
final class Matcher
{
    // How well a word of the search matches, from the word itself to one that looks like it.
    private const EXACT = 10;
    private const PREFIX = 7;
    private const INSIDE = 4;
    private const JOINED = 3;
    private const CLOSE = 2;

    // The whole search is the whole field, or its beginning.
    private const WHOLE = 20;
    private const START = 8;

    /** @var array<string, array{list<string>, string}> */
    private array $read = [];

    /**
     * @param array<int, list<array{string, float}>> $items by id, the fields of each and how much
     *                                                      they count; equal matches keep this order
     */
    public function match(string $search, array $items): Matches
    {
        [$words, $joined] = $this->read($search);

        // Only signs (« !!! »): looked for as they are.
        if (!$words) {
            $search = mb_strtolower(trim($search));

            return new Matches('' === $search ? [] : array_keys(array_filter(
                $items,
                fn (array $fields) => array_any($fields, fn (array $field) => str_contains(mb_strtolower($field[0]), $search)),
            )));
        }

        $ids = $this->rank($words, $joined, $items, $this->asTyped(...));

        return $ids ? new Matches($ids) : new Matches($this->rank($words, $joined, $items, $this->close(...)), true);
    }

    /**
     * @param list<string>                              $words
     * @param callable(string, list<string>, string): float $score of a word in a field, 0 when it isn't there
     *
     * @return list<int>
     */
    private function rank(array $words, string $joined, array $items, callable $score): array
    {
        $scores = [];
        // The same artist and album come back track after track.
        $known = [];

        foreach ($items as $id => $fields) {
            $total = 0;

            foreach ($words as $word) {
                $best = 0;

                foreach ($fields as [$text, $weight]) {
                    $best = max($best, $weight * $known[$word][$text] ??= $score($word, ...$this->read($text)));
                }

                if (0 == $best) {
                    continue 2;
                }

                $total += $best;
            }

            $bonus = 0;

            foreach ($fields as [$text, $weight]) {
                $field = $this->read($text)[1];
                $bonus = max($bonus, $weight * match (true) {
                    $field === $joined => self::WHOLE,
                    str_starts_with($field, $joined) => self::START,
                    default => 0,
                });
            }

            $scores[$id] = $total + $bonus;
        }

        arsort($scores);

        return array_keys($scores);
    }

    private function asTyped(string $word, array $tokens, string $joined): float
    {
        $best = 0;

        foreach ($tokens as $token) {
            $position = strpos($token, $word);

            if (false !== $position) {
                $best = max($best, match (true) {
                    $token === $word => self::EXACT,
                    0 === $position => self::PREFIX,
                    default => self::INSIDE,
                });
            }
        }

        // « acdc » for AC/DC, « dont » for Don't. Not for short words, found by chance across two.
        if (!$best && strlen($word) >= 4 && str_contains($joined, $word)) {
            return self::JOINED;
        }

        return $best;
    }

    private function close(string $word, array $tokens, string $joined): float
    {
        $typed = $this->asTyped($word, $tokens, $joined);

        if ($typed) {
            return $typed;
        }

        $length = strlen($word);
        $allowed = match (true) {
            $length < 4 => 0,
            $length < 8 => 1,
            default => 2,
        };
        $best = $allowed + 1;

        if ($allowed) {
            foreach ([...$tokens, $joined] as $token) {
                $best = min($best, $this->mistakes($word, $token, $allowed));
            }
        }

        return $best > $allowed ? 0 : self::CLOSE / $best;
    }

    // How many letters are missing, added, changed or swapped with the next one (« prak »: one
    // mistake, PHP's levenshtein() counts two). A longer word may only have been started:
    // « metalic » against the beginning of « metallica ».
    private function mistakes(string $word, string $token, int $allowed): int
    {
        $n = strlen($word);
        $m = min(strlen($token), $n + $allowed);

        if ($m < $n - $allowed) {
            return $allowed + 1;
        }

        $before = [];
        $previous = range(0, $m);

        for ($i = 1; $i <= $n; ++$i) {
            $current = [$i];

            for ($j = 1; $j <= $m; ++$j) {
                $current[$j] = min(
                    $previous[$j] + 1,
                    $current[$j - 1] + 1,
                    $previous[$j - 1] + ($word[$i - 1] === $token[$j - 1] ? 0 : 1),
                );

                if ($i > 1 && $j > 1 && $word[$i - 1] === $token[$j - 2] && $word[$i - 2] === $token[$j - 1]) {
                    $current[$j] = min($current[$j], $before[$j - 2] + 1);
                }
            }

            if (min($current) > $allowed) {
                return $allowed + 1;
            }

            $before = $previous;
            $previous = $current;
        }

        // Short words are compared whole: a mistake in their beginning alone would match too much.
        return $n >= 5 ? min($previous) : ($m === strlen($token) ? $previous[$m] : $allowed + 1);
    }

    /** @return array{list<string>, string} the words of a text, and the same in one piece */
    private function read(string $text): array
    {
        if (isset($this->read[$text])) {
            return $this->read[$text];
        }

        $plain = preg_match('/[^\x20-\x7e]/', $text) ? (new UnicodeString($text))->ascii()->toString() : $text;
        $words = preg_split('/[^a-z0-9]+/', str_replace('&', ' and ', strtolower($plain)), -1, PREG_SPLIT_NO_EMPTY);

        return $this->read[$text] = [$words, implode('', $words)];
    }
}
