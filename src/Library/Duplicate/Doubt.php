<?php

namespace App\Library\Duplicate;

// Why two tracks of the same name may still be two songs.
enum Doubt
{
    case Name;
    case Length;
    case Album;

    public function label(): string
    {
        return match ($this) {
            self::Name => 'noms un peu différents',
            self::Length => 'durées différentes',
            self::Album => 'dans deux albums (l\'un perdra le titre)',
        };
    }
}
