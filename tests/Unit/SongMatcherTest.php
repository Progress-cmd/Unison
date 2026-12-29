<?php

namespace App\Tests\Unit;

use App\Import\Service\TitleCleaner;
use App\Import\Spotify\Song;
use App\Import\Spotify\SongMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SongMatcherTest extends TestCase
{
    #[DataProvider('pairs')]
    public function testRecognisesTheSameRecording(bool $same, string $spotify, string $other, string $artists = 'Queen', string $artist = 'Queen', int $gap = 0): void
    {
        $candidates = [['title' => $other, 'artist' => $artist, 'duration' => 200 + $gap]];

        self::assertSame($same ? 0 : null, $this->matcher()->best(new Song($spotify, $artists, 200, ''), $candidates));
    }

    public static function pairs(): iterable
    {
        yield 'the same' => [true, 'Bohemian Rhapsody', 'Bohemian rhapsody'];
        yield 'remaster' => [true, 'Bohemian Rhapsody - Remastered 2011', 'Bohemian Rhapsody'];
        yield 'remaster, year first' => [true, 'Heroes - 2017 Remaster', 'Heroes (2017 Remaster)'];
        yield 'radio edit' => [true, 'Levels - Radio Edit', 'Levels'];
        yield 'featuring' => [true, 'Get Lucky (feat. Pharrell Williams)', 'Get Lucky'];
        yield 'one of the artists' => [true, 'Get Lucky', 'Get Lucky', 'Daft Punk, Pharrell Williams', 'Daft Punk & Nile Rodgers'];
        yield 'live, written otherwise' => [true, 'Hurt - Live', 'Hurt (Live)'];
        yield 'live or not' => [false, 'Hurt - Live at Wembley', 'Hurt'];
        yield 'remix or not' => [false, 'Hurt', 'Hurt (Someone Remix)'];
        yield 'another artist' => [false, 'Hurt', 'Hurt', 'Nine Inch Nails', 'Johnny Cash'];
        yield 'another length' => [false, 'Hurt', 'Hurt', 'gap' => 60];
        yield 'another title' => [false, 'Hurt', 'Hurting'];
    }

    public function testTakesTheClosestLength(): void
    {
        $candidate = fn (int $duration) => ['title' => 'Hurt', 'artist' => 'Queen', 'duration' => $duration];

        self::assertSame(1, $this->matcher()->best(new Song('Hurt', 'Queen', 200, ''), [$candidate(210), $candidate(201), $candidate(205)]));
    }

    // « 残酷な天使のテーゼ » and « A Cruel Angel's Thesis »: only among what the search found.
    public function testANameInAnotherAlphabetNeedsTheSameLength(): void
    {
        $song = new Song('残酷な天使のテーゼ', 'Yoko Takahashi', 245, '');
        $candidate = fn (int $duration) => [['title' => 'A Cruel Angel\'s Thesis', 'artist' => 'Yoko Takahashi', 'duration' => $duration]];

        self::assertSame(0, $this->matcher()->best($song, $candidate(246), true));
        self::assertNull($this->matcher()->best($song, $candidate(255), true));
        self::assertNull($this->matcher()->best($song, $candidate(246)));
    }

    private function matcher(): SongMatcher
    {
        return new SongMatcher(new TitleCleaner());
    }
}
