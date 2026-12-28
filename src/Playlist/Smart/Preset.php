<?php

namespace App\Playlist\Smart;

use App\Account\Entity\User;
use App\Playlist\Entity\SmartPlaylist;

// Ready-made rules, to start from.
enum Preset: string
{
    case Forgotten = 'forgotten';
    case Unheard = 'unheard';
    case Fresh = 'fresh';
    case Top = 'top';

    public function label(): string
    {
        return match ($this) {
            self::Forgotten => 'Favoris oubliés',
            self::Unheard => 'Jamais écoutés',
            self::Fresh => 'Nouveautés',
            self::Top => 'Mes plus écoutés',
        };
    }

    public function playlist(User $user): SmartPlaylist
    {
        $playlist = (new SmartPlaylist($user))->setName($this->label());

        return match ($this) {
            self::Forgotten => $playlist->setFavorite(true)->setUnheardDays(90)->setSort(SmartSort::LongUnheard),
            self::Unheard => $playlist->setMinListens(0)->setSort(SmartSort::Random),
            self::Fresh => $playlist->setAdded(AddedPeriod::Month),
            self::Top => $playlist->setMinListens(1)->setSort(SmartSort::MostPlayed),
        };
    }
}
