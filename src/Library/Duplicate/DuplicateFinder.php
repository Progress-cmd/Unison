<?php

namespace App\Library\Duplicate;

use App\Import\Service\TitleCleaner;
use App\Library\Service\NameKey;
use Symfony\Component\String\UnicodeString;

// Finds the tracks imported twice, from two videos: same name and an artist in common.
//
// The same song also exists live, remixed or acoustic, and those are kept apart. What stays
// uncertain (another length, two albums, a name a letter away) is given with the reason, for a
// person to decide: a single and its album version can be one song or two.
final class DuplicateFinder
{
    // Seconds between two uploads of one recording: silence at the end, rounding.
    private const SAME_LENGTH = 3;
    // Names that aren't quite the same need lengths that nearly are.
    private const CLOSE_LENGTH = 10;

    // Said beside the name, these make another recording of it.
    private const VERSION = '/\b(live|concert|session|unplugged|acoustic|acoustique|remix|rmx|mix|edit|version|extended|bootleg|mashup|cover|reprise|demo|instrumental|karaoke|cappella|acapella|orchestral|symphonic|piano|sped|slowed|nightcore|8d|interlude|part|partie|pt|vol|act|acte|english|francais)\b/';
    // Every album has its own.
    private const COMMON = ['intro', 'outro', 'interlude', 'prelude', 'skit', 'untitled', 'bonus'];

    public function __construct(
        private readonly TitleCleaner $titleCleaner,
    ) {}

    /**
     * @param array<int, array{title: string, artists: list<string>, duration: int, album: ?int}> $tracks by id
     * @param array<string, true> $distinct pairs known to be two songs, see pair()
     *
     * @return list<DuplicateGroup> the certain ones first, then in the order of the tracks
     */
    public function find(array $tracks, array $distinct = []): array
    {
        $byArtist = [];

        foreach ($tracks as $id => $track) {
            foreach ($track['artists'] as $artist) {
                $byArtist[$this->artistKey($artist)][$id] = $id;
            }
        }

        unset($byArtist['']);
        $names = [];

        foreach ($tracks as $id => $track) {
            [$names[$id], $artist] = $this->readTitle($track['title'], $byArtist);

            // « Daft Punk - One More Time » put online by somebody else.
            if (null !== $artist) {
                $byArtist[$artist][$id] = $id;
            }
        }

        // Each track starts as its own group; a pair puts two groups together.
        $groupOf = [];
        $groups = [];

        foreach ($byArtist as $ids) {
            $ids = array_values($ids);

            foreach ($ids as $i => $a) {
                for ($j = $i + 1; $j < count($ids); ++$j) {
                    $b = $ids[$j];

                    if (null === $this->compare($tracks[$a], $names[$a], $tracks[$b], $names[$b]) || isset($distinct[self::pair($a, $b)])) {
                        continue;
                    }

                    $into = $groupOf[$a] ??= $a;
                    $from = $groupOf[$b] ??= $b;
                    $groups[$into] ??= [$a];
                    $groups[$from] ??= [$b];

                    if ($into !== $from) {
                        foreach ($groups[$from] as $id) {
                            $groupOf[$id] = $into;
                            $groups[$into][] = $id;
                        }

                        unset($groups[$from]);
                    }
                }
            }
        }

        $order = array_flip(array_keys($tracks));
        $found = [];

        foreach ($groups as $ids) {
            usort($ids, fn (int $a, int $b) => $order[$a] <=> $order[$b]);
            $found[] = new DuplicateGroup($ids, $this->doubts($ids, $tracks, $names));
        }

        usort($found, fn (DuplicateGroup $a, DuplicateGroup $b) => [(bool) $a->doubts, $order[$a->ids[0]]] <=> [(bool) $b->doubts, $order[$b->ids[0]]]);

        return $found;
    }

    // The two ids in one key, whichever comes first.
    public static function pair(int $a, int $b): string
    {
        return min($a, $b).'-'.max($a, $b);
    }

    /** @return list<Doubt> */
    private function doubts(array $ids, array $tracks, array $names): array
    {
        $doubts = [];

        foreach ($ids as $i => $a) {
            foreach (array_slice($ids, $i + 1) as $b) {
                // Brought together by a third one only.
                foreach ($this->compare($tracks[$a], $names[$a], $tracks[$b], $names[$b]) ?? [Doubt::Name] as $doubt) {
                    $doubts[$doubt->name] = $doubt;
                }
            }
        }

        return array_values($doubts);
    }

    /** @return list<Doubt>|null what makes it uncertain; null: two songs */
    private function compare(array $a, array $nameA, array $b, array $nameB): ?array
    {
        if ('' === $nameA['full'] || '' === $nameB['full']) {
            return null;
        }

        $gap = abs($a['duration'] - $b['duration']);
        $doubts = [];

        if ($nameA['full'] !== $nameB['full']) {
            if ($nameA['version'] || $nameB['version'] || $gap > self::CLOSE_LENGTH) {
                return null;
            }

            if ($nameA['base'] !== $nameB['base'] && ($gap > self::SAME_LENGTH || !$this->oneLetterAway($nameA['base'], $nameB['base']))) {
                return null;
            }

            $doubts[] = Doubt::Name;
        }

        if ($gap > self::SAME_LENGTH) {
            if (in_array($nameA['full'], self::COMMON, true)) {
                return null;
            }

            $doubts[] = Doubt::Length;
        }

        if (null !== $a['album'] && null !== $b['album'] && $a['album'] !== $b['album']) {
            $doubts[] = Doubt::Album;
        }

        return $doubts;
    }

    private function oneLetterAway(string $a, string $b): bool
    {
        // Short names look alike by chance, and « 1 » and « 2 » are never a typing mistake.
        return min(strlen($a), strlen($b)) >= 8
            && preg_replace('/\D/', '', $a) === preg_replace('/\D/', '', $b)
            && levenshtein($a, $b) <= 1;
    }

    /**
     * @param array<string, mixed> $artists by key
     *
     * @return array{array{full: string, base: string, version: bool}, ?string} the name, and the key of the artist written before it
     */
    private function readTitle(string $title, array $artists): array
    {
        $title = $this->titleCleaner->clean($title)->title;
        $artist = null;
        $split = $this->titleCleaner->splitArtist($title);

        // Only an artist of the library: « Song - Live » isn't by « Song ».
        if (null !== $split && isset($artists[$this->artistKey($split['artist'])])) {
            $artist = $this->artistKey($split['artist']);
            $title = $split['title'];
        }

        // What comes in brackets or after a dash: « (From the movie) », « - Remastered 2011 ».
        $base = preg_replace(['/\s*[(\[][^)\]]*[)\]]/u', '/\s+[-–—]\s+.*$/u'], '', $title);
        $beside = str_replace($base, '', $title);
        $full = NameKey::of($title);

        return [[
            'full' => $full,
            'base' => NameKey::of($base) ?: $full,
            'version' => '' !== $beside && 1 === preg_match(self::VERSION, (new UnicodeString($beside))->ascii()->lower()->toString()),
        ], $artist];
    }

    // The channels of a same artist: « DaftPunkVEVO », « Daft Punk - Topic », « Daft Punk Official ».
    private function artistKey(string $name): string
    {
        $key = NameKey::of($name);

        return preg_replace('/(?<=.)(vevo|topic|official)$/', '', $key);
    }
}
