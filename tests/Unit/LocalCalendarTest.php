<?php

namespace App\Tests\Unit;

use App\Shared\Stats\LocalCalendar;
use PHPUnit\Framework\TestCase;

// Dates are stored in UTC and counted in French time: in winter one hour apart, in summer two.
final class LocalCalendarTest extends TestCase
{
    public function testAListenAfterMidnightInParisBelongsToTheNight(): void
    {
        $moments = array_column((new LocalCalendar())->moments([
            '2026-01-10 23:00:00' => 2, // midnight in Paris
            '2026-07-10 22:00:00' => 3, // midnight in Paris
            '2026-01-10 22:00:00' => 5, // 23 h
        ]), 'value', 'name');

        self::assertSame(['Nuit' => 5, 'Matin' => 0, 'Après-midi' => 0, 'Soir' => 5], $moments);
    }

    public function testEveryDayIsThereEvenEmpty(): void
    {
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:00:00');
        $days = (new LocalCalendar())->lastDays([$now => 4], 7);

        self::assertSame([0, 0, 0, 0, 0, 0, 4], array_column($days, 'value'));
    }
}
