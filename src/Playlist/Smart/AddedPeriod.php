<?php

namespace App\Playlist\Smart;

use App\Shared\Stats\LocalCalendar;

// When a track came into the library.
enum AddedPeriod: string
{
    case Week = 'week';
    case Month = 'month';
    case Quarter = 'quarter';
    case Year = 'year';

    public function label(): string
    {
        return match ($this) {
            self::Week => 'depuis une semaine',
            self::Month => 'depuis un mois',
            self::Quarter => 'depuis trois mois',
            self::Year => 'cette année',
        };
    }

    // In UTC, as the dates of the database.
    public function since(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable(match ($this) {
            self::Week => 'today -7 days',
            self::Month => 'today -1 month',
            self::Quarter => 'today -3 months',
            self::Year => 'first day of January this year midnight',
        }, new \DateTimeZone(LocalCalendar::TIMEZONE)))->setTimezone(new \DateTimeZone('UTC'));
    }
}
