<?php

namespace App\Tests\Unit;

use App\Import\Service\TitleCleaner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TitleCleanerTest extends TestCase
{
    #[DataProvider('titles')]
    public function testCleansTheTitle(string $title, string $expected, array $featuring = []): void
    {
        $cleaned = (new TitleCleaner())->clean($title);

        self::assertSame($expected, $cleaned->title);
        self::assertSame($featuring, $cleaned->featuring);
    }

    public static function titles(): iterable
    {
        yield 'nothing to clean' => ['Alors on danse', 'Alors on danse'];
        yield 'official video' => ['Bohemian Rhapsody (Official Video Remastered)', 'Bohemian Rhapsody'];
        yield 'several' => ['Alors on danse (Lyrics) [HD]', 'Alors on danse'];
        yield 'remaster' => ['Heroes (2017 Remaster)', 'Heroes'];
        yield 'featuring in brackets' => ['Get Lucky (feat. Pharrell Williams & Nile Rodgers)', 'Get Lucky', ['Pharrell Williams', 'Nile Rodgers']];
        yield 'featuring without brackets' => ['Get Lucky (Official Audio) ft. Pharrell Williams, Nile Rodgers', 'Get Lucky', ['Pharrell Williams', 'Nile Rodgers']];
        yield 'words that belong to the title' => ['Paroles, paroles (Live)', 'Paroles, paroles (Live)'];
    }

    public function testSplitsArtistAndTitle(): void
    {
        $cleaner = new TitleCleaner();

        self::assertSame(['artist' => 'Queen', 'title' => 'Bohemian Rhapsody'], $cleaner->splitArtist('Queen – Bohemian Rhapsody'));
        self::assertSame(['artist' => 'Jay-Z', 'title' => 'Empire State Of Mind'], $cleaner->splitArtist('Jay-Z - Empire State Of Mind'));
        self::assertNull($cleaner->splitArtist('Anti-Hero'));
    }
}
