<?php

namespace App\Tests\Unit;

use App\Library\Service\NameKey;
use PHPUnit\Framework\TestCase;

final class NameKeyTest extends TestCase
{
    public function testTheSameNameWrittenDifferently(): void
    {
        self::assertSame(NameKey::of('Beyoncé'), NameKey::of('BEYONCE.'));
        self::assertSame(NameKey::of('Simon & Garfunkel'), NameKey::of('Simon and Garfunkel'));
        self::assertNotSame(NameKey::of('Muse'), NameKey::of('Mussen'));
    }
}
