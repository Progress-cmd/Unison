<?php

namespace App\Playlist\Smart;

enum TrackLength: string
{
    case Short = 'short';
    case Medium = 'medium';
    case Long = 'long';

    public function label(): string
    {
        return match ($this) {
            self::Short => 'moins de 3 min',
            self::Medium => 'de 3 à 5 min',
            self::Long => 'plus de 5 min',
        };
    }

    /** @return array{int, int} in seconds, both included */
    public function bounds(): array
    {
        return match ($this) {
            self::Short => [0, 179],
            self::Medium => [180, 300],
            self::Long => [301, PHP_INT_MAX],
        };
    }
}
