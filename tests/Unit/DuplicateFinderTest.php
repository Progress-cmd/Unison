<?php

namespace App\Tests\Unit;

use App\Import\Service\TitleCleaner;
use App\Library\Duplicate\Doubt;
use App\Library\Duplicate\DuplicateFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DuplicateFinderTest extends TestCase
{
    #[DataProvider('pairs')]
    public function testCompares(array $a, array $b, ?array $doubts): void
    {
        $groups = $this->find([1 => $a, 2 => $b]);

        self::assertSame($doubts, $groups ? $groups[0]->doubts : null);
    }

    public static function pairs(): iterable
    {
        yield 'écriture' => [self::track('Où es-tu ?'), self::track('OU ES TU'), []];
        yield 'habillage de la vidéo' => [self::track('Faint'), self::track('Faint (Official Video)', 202), []];
        yield 'artiste dans le titre' => [self::track('Faint', 200, 'Linkin Park'), self::track('Linkin Park - Faint', 200, 'Un fan'), []];
        yield 'chaîne officielle' => [self::track('Faint', 200, 'Linkin Park'), self::track('Faint', 200, 'LinkinParkVEVO'), []];
        yield 'invité en plus' => [self::track('Faint'), ['artists' => ['Artiste', 'Autre']] + self::track('Faint'), []];
        yield 'clip plus long' => [self::track('Get Lucky', 249), self::track('Get Lucky', 370), [Doubt::Length]];
        yield 'deux albums' => [self::track('Faint', album: 1), self::track('Faint', album: 2), [Doubt::Album]];
        yield 'même album' => [self::track('Faint', album: 1), self::track('Faint', album: 1), []];
        yield 'précision en plus' => [self::track('Let It Go'), self::track('Let It Go (From Frozen)', 205), [Doubt::Name, Doubt::Length]];
        yield 'faute de frappe' => [self::track('Bohemian Rhapsody'), self::track('Bohemian Rapsody'), [Doubt::Name]];

        yield 'autre artiste' => [self::track('Hello'), self::track('Hello', 200, 'Autre'), null];
        yield 'live' => [self::track('Faint'), self::track('Faint (Live)'), null];
        yield 'live après un tiret' => [self::track('Faint'), self::track('Faint - Live at Wembley'), null];
        yield 'remix' => [self::track('Faint (A Remix)'), self::track('Faint (B Remix)'), null];
        yield 'parties' => [self::track('Another Brick 1'), self::track('Another Brick 2'), null];
        yield 'interludes' => [self::track('Intro', 60, album: 1), self::track('Intro', 90, album: 2), null];
        yield 'que des signes' => [self::track('!!!'), self::track('???'), null];
    }

    public function testGroupsAndSortsThem(): void
    {
        $tracks = [
            1 => self::track('Aaa', 100), 2 => self::track('Bbb'), 3 => self::track('Aaa', 200),
            4 => self::track('Bbb'), 5 => self::track('Bbb'), 6 => self::track('Ccc'),
        ];

        self::assertSame([[2, 4, 5], [1, 3]], array_column($this->find($tracks), 'ids'));
        self::assertSame([[2, 4, 5]], array_column($this->find($tracks, [DuplicateFinder::pair(3, 1) => true]), 'ids'));
    }

    private function find(array $tracks, array $distinct = []): array
    {
        return new DuplicateFinder(new TitleCleaner())->find($tracks, $distinct);
    }

    private static function track(string $title, int $duration = 200, string $artist = 'Artiste', ?int $album = null): array
    {
        return ['title' => $title, 'artists' => [$artist], 'duration' => $duration, 'album' => $album];
    }
}
