<?php

namespace App\Playlist\Smart;

// The order of a smart playlist; with more tracks than it holds, the first ones are kept.
enum SmartSort: string
{
    case Newest = 'newest';
    case MostPlayed = 'most_played';
    case LongUnheard = 'long_unheard';
    case Random = 'random';
    case Title = 'title';

    public function label(): string
    {
        return match ($this) {
            self::Newest => 'les derniers ajoutés d\'abord',
            self::MostPlayed => 'les plus écoutés d\'abord',
            self::LongUnheard => 'les plus oubliés d\'abord',
            self::Random => 'au hasard, renouvelé chaque jour',
            self::Title => 'par titre',
        };
    }
}
