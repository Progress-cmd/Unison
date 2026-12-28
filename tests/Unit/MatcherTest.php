<?php

namespace App\Tests\Unit;

use App\Library\Search\Matcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MatcherTest extends TestCase
{
    // Title, artist, album.
    private const TRACKS = [
        ['In the End', 'Linkin Park', 'Hybrid Theory'],
        ['One More Time', 'Daft Punk', 'Discovery'],
        ['Alors on danse', 'Stromae', 'Cheese'],
        ['Nothing Else Matters', 'Metallica', 'Metallica'],
        ['Love Me Do', 'The Beatles', 'Please Please Me'],
        ['Live Forever', 'Oasis', 'Definitely Maybe'],
        ['Thunderstruck', 'AC/DC', 'The Razors Edge'],
        ["Don't Stop Me Now", 'Queen', 'Jazz'],
        ['Déjà vu', 'Beyoncé', "B'Day"],
        ['Mrs. Robinson', 'Simon & Garfunkel', 'Bookends'],
        ['Discovery', 'Autre groupe', 'Autre album'],
        ['!!!', 'Groupe', 'Signes'],
        ['夜に駆ける', 'YOASOBI', 'The Book'],
    ];

    #[DataProvider('asTyped')]
    public function testFindsTheWordsAsTyped(string $search, array $expected): void
    {
        self::assertSame([$expected, false], $this->search($search));
    }

    public static function asTyped(): iterable
    {
        yield 'words in several fields' => ['daft one more', ['One More Time']];
        yield 'a word being typed' => ['thund', ['Thunderstruck']];
        yield 'the middle of a word' => ['truck', ['Thunderstruck']];
        yield 'accents and capitals' => ['DEJA beyonce', ['Déjà vu']];
        yield 'accents added' => ['stromaé', ['Alors on danse']];
        yield 'signs left out' => ['acdc', ['Thunderstruck']];
        yield 'signs put in' => ['ac/dc', ['Thunderstruck']];
        yield 'an apostrophe left out' => ['dont stop', ["Don't Stop Me Now"]];
        yield 'the « and » written out' => ['simon and garfunkel', ['Mrs. Robinson']];
        yield 'in one word' => ['daftpunk', ['One More Time']];
        yield 'the title before the album' => ['discovery', ['Discovery', 'One More Time']];
        yield 'nothing like « live »' => ['love', ['Love Me Do']];
        yield 'signs only' => ['!!', ['!!!']];
        yield 'another alphabet' => ['夜に', ['夜に駆ける']];
    }

    #[DataProvider('mistyped')]
    public function testFindsWhatComesClose(string $search, array $expected): void
    {
        self::assertSame([$expected, true], $this->search($search));
    }

    public static function mistyped(): iterable
    {
        yield 'two letters swapped' => ['linkin prak', ['In the End']];
        yield 'a letter missing' => ['metalica', ['Nothing Else Matters']];
        yield 'a letter missing, still typing' => ['metalic', ['Nothing Else Matters']];
        yield 'a letter too many' => ['beattles', ['Love Me Do']];
        yield 'two mistakes in a long word' => ['garfunkle simonn', ['Mrs. Robinson']];
        yield 'the wrong letter' => ['queem', ["Don't Stop Me Now"]];
        yield 'one word wrong, one right' => ['daft pukn', ['One More Time']];
        yield 'in one word' => ['linkinprak', ['In the End']];
        yield 'nothing' => ['zzzzzz', []];
        yield 'too short to guess' => ['qen', []];
    }

    public function testAnEmptySearchFindsNothing(): void
    {
        self::assertSame([[], false], $this->search('  '));
    }

    /** @return array{list<string>, bool} */
    private function search(string $search): array
    {
        $matches = (new Matcher())->match($search, array_map(fn (array $t) => [[$t[0], 1], [$t[1], 1], [$t[2], 0.5]], self::TRACKS));

        return [array_map(fn (int $id) => self::TRACKS[$id][0], $matches->ids), $matches->approximate];
    }
}
