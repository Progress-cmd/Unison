<?php

namespace App\Import\Spotify;

use App\Import\Service\TitleCleaner;
use App\Library\Service\NameKey;
use Symfony\Component\String\UnicodeString;

// The same song under the name Spotify gives it and the one it has elsewhere: « Heaven - 2009 Remaster »
// and « Heaven (Remastered) ». Not another recording of it (live, remix…).
final class SongMatcher
{
    // Seconds between two editions of a recording. Beyond, it's another one.
    private const GAP = 15;
    // When a name is written otherwise (another alphabet), the length has to be the very same.
    private const SAME_LENGTH = 2;

    // Says nothing of the recording.
    private const EDITION = '/\s+[-–—]\s+(?:(?:\d{4}\s+)?(?:digital\s+)?remaster(?:ed)?(?:\s+\d{4})?(?:\s+version)?|(?:single|album|original|mono|stereo)(?:\s+(?:version|mix|edit))?|radio (?:edit|mix|version)|bonus track)\s*$/iu';
    private const RECORDING = '/\b(live|concert|session|unplugged|acoustic|acoustique|remix|rmx|mix|edit|version|extended|bootleg|mashup|cover|reprise|demo|instrumental|karaoke|acapella|orchestral|piano|sped|slowed|nightcore|part|pt|vol)\b/';

    public function __construct(
        private readonly TitleCleaner $titleCleaner,
    ) {}

    /**
     * The key of the best candidate, null when none is this song.
     *
     * @param iterable<int, array{title: string, artist: string, duration: int}> $candidates the most likely first
     */
    public function best(Song $song, iterable $candidates, bool $otherAlphabet = false): ?int
    {
        [$name, $recording] = $this->read($song->title);
        $best = null;
        $bestGap = self::GAP + 1;
        $fallback = null;

        foreach ($candidates as $key => $candidate) {
            [$otherName, $otherRecording] = $this->read($candidate['title']);
            $gap = abs($song->duration - $candidate['duration']);
            $sameName = $name === $otherName;
            $sameArtist = $this->sameArtist($song, $candidate['artist']);

            if ($recording !== $otherRecording) {
                continue;
            }

            if ($sameName && $sameArtist && $gap < $bestGap) {
                $best = $key;
                $bestGap = $gap;
            } elseif ($otherAlphabet && ($sameName || $sameArtist) && $gap <= self::SAME_LENGTH) {
                $fallback ??= $key;
            }
        }

        return $best ?? $fallback;
    }

    // « Heaven - 2009 Remaster » is « Heaven ».
    public function withoutEdition(string $title): string
    {
        return preg_replace(self::EDITION, '', $title);
    }

    // To find candidates without comparing every title.
    public function nameOf(string $title): string
    {
        return $this->read($title)[0];
    }

    private function sameArtist(Song $song, string $artist): bool
    {
        $other = $this->key($artist);

        return array_any($song->artistNames(), function (string $name) use ($other) {
            $key = $this->key($name);

            // « Daft Punk & Pharrell Williams », « DaftPunkVEVO ».
            return $key === $other || (mb_strlen($key) >= 3 && str_contains($other, $key));
        });
    }

    /** @return array{string, list<string>} its name, and what makes it another recording */
    private function read(string $title): array
    {
        $title = $this->titleCleaner->clean($this->withoutEdition($title))->title;
        // In brackets or after a dash.
        $base = preg_replace(['/\s*[(\[][^)\]]*[)\]]/u', '/\s+[-–—]\s+.*$/u'], '', $title);
        $beside = str_replace($base, ' ', $title);
        preg_match_all(self::RECORDING, (new UnicodeString($beside))->ascii()->lower()->toString(), $words);
        $words = array_values(array_unique($words[1]));
        sort($words);

        return [$this->key($base) ?: $this->key($title), $words];
    }

    // A name made of signs only (« ??? ») is compared as it is.
    private function key(string $name): string
    {
        return NameKey::of($name) ?: mb_strtolower(trim($name));
    }
}
