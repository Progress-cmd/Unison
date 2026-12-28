<?php

namespace App\Playlist\Smart;

// A slider of the mood page, from 0 to 100. It's about this library: 0 for the energy is its calmest
// track, 100 its most energetic, so that every position finds something. Left alone, it doesn't count.
enum Dial: string
{
    case Energy = 'energy';
    case Pace = 'pace';
    case Discovery = 'discovery';

    // How far from the slider a track may be, on each side.
    public const REACH = 0.2;

    public function label(): string
    {
        return match ($this) {
            self::Energy => 'Énergie',
            self::Pace => 'Rythme',
            self::Discovery => 'Découverte',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Energy => 'material-symbols:bolt-outline',
            self::Pace => 'material-symbols:speed-outline',
            self::Discovery => 'material-symbols:explore-outline',
        };
    }

    /** @return list<string> in words, from one end to the other (about « titres ») */
    public function words(): array
    {
        return match ($this) {
            self::Energy => ['très calmes', 'plutôt calmes', 'ni calmes ni énergiques', 'plutôt énergiques', 'très énergiques'],
            self::Pace => ['très lents', 'plutôt lents', 'à rythme moyen', 'plutôt rapides', 'très rapides'],
            self::Discovery => ['que j\'écoute tout le temps', 'que j\'écoute souvent', 'que j\'écoute parfois', 'que je connais peu', 'jamais écoutés'],
        };
    }

    // The same sum in assets/controllers/mood_controller.js.
    public function word(int $value): string
    {
        return $this->words()[min(4, intdiv($value, 20))];
    }
}
