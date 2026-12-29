<?php

namespace App\Tests\Unit;

use App\Library\Lyrics\Lrc;
use PHPUnit\Framework\TestCase;

final class LrcTest extends TestCase
{
    public function testReadsTheTimesInOrder(): void
    {
        $lines = Lrc::parse("[ar:Quelqu'un]\n[00:12.50] Une ligne\r\n[00:03]<00:03.00>Mot <00:03.50> à mot\n[01:02.500][00:20.00]Le refrain\nsans heure");

        self::assertSame([3.0, 12.5, 20.0, 62.5], array_column($lines, 'at'));
        self::assertSame(['Mot à mot', 'Une ligne', 'Le refrain', 'Le refrain'], array_column($lines, 'text'));
    }

    public function testShowsOnlyTheLongSilences(): void
    {
        $lines = Lrc::parse("[00:00.00]\n[00:10.00]Un\n[00:14.00]\n[00:15.00]Deux\n[00:18.00]\n[00:30.00]Trois\n[00:33.00]");

        self::assertSame(['Un', 'Deux', '♪', 'Trois'], array_column($lines, 'text'));
    }
}
