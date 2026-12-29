<?php

namespace App\Playback\Station;

use App\Shared\Stats\LocalCalendar;

// The tiles of the home page: each starts a queue of its own (Stations). In the order they show.
enum Station: string
{
    case Random = 'random';
    case Mixed = 'mixed';
    case Fresh = 'fresh';
    case LongAgo = 'long-ago';
    case Never = 'never';
    case Habits = 'habits';
    case Others = 'others';
    case Rising = 'rising';

    private const DAYS = ['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];

    // $now: for the tile named after the moment. Without, its name for a queue started who knows when.
    public function title(?\DateTimeInterface $now = null): string
    {
        return match ($this) {
            self::Random => 'Au hasard',
            self::Mixed => 'Hasard et découvertes',
            self::Fresh => 'Que des découvertes',
            self::LongAgo => 'Ça fait longtemps',
            self::Never => 'Jamais écoutés',
            self::Habits => $now ? self::moment($now) : 'Tes habitudes',
            self::Others => 'Aimés des autres',
            self::Rising => 'Ça monte',
        };
    }

    // On the tile: what it plays, in a few words.
    public function detail(): string
    {
        return match ($this) {
            self::Random => 'Toute la bibliothèque',
            self::Mixed => '1 titre sur 3 vient d\'ailleurs',
            self::Fresh => 'Des titres que tu n\'as pas',
            self::LongAgo => 'Aimés, puis oubliés',
            self::Never => 'Déjà là, jamais lancés',
            self::Habits => 'Tes habitudes à cette heure',
            self::Others => 'Mais jamais écoutés par toi',
            self::Rising => 'Du plus calme au plus fort',
        };
    }

    // The whole of it, under the pointer.
    public function help(): string
    {
        return match ($this) {
            self::Random => 'N\'importe quel titre de la bibliothèque, sans fin.',
            self::Mixed => 'Le même hasard, avec un titre sur trois qui n\'est pas dans la bibliothèque.',
            self::Fresh => 'Seulement des titres hors de la bibliothèque, choisis d\'après ce que tu écoutes le plus.',
            self::LongAgo => 'Tes favoris et les titres que tu as écoutés plusieurs fois, mais plus depuis deux mois.',
            self::Never => 'Les titres de la bibliothèque que tu n\'as pas encore écoutés.',
            self::Habits => 'Ce que tu écoutes d\'habitude à cette heure, surtout ce jour de la semaine. Son nom change avec le moment.',
            self::Others => 'Ce que les autres comptes aiment ou réécoutent, et que tu n\'as jamais écouté.',
            self::Rising => 'Une heure de musique qui commence doucement et finit à fond.',
        };
    }

    public function icon(): string
    {
        return 'material-symbols:'.match ($this) {
            self::Random => 'casino-outline',
            self::Mixed => 'public',
            self::Fresh => 'auto-awesome-outline',
            self::LongAgo => 'history',
            self::Never => 'inventory-2-outline',
            self::Habits => 'bedtime-outline',
            self::Others => 'group-outline',
            self::Rising => 'stairs-outline',
        };
    }

    // More tracks come as it plays. The others are a list, with an end.
    public function isEndless(): bool
    {
        return in_array($this, [self::Random, self::Mixed, self::Fresh], true);
    }

    // Plays tracks from outside the library (Playback\Outside).
    public function hasOutside(): bool
    {
        return in_array($this, [self::Mixed, self::Fresh], true);
    }

    // What the player keeps about where its queue comes from (assets/player/radio.js).
    public function origin(?\DateTimeInterface $now = null): array
    {
        return [
            'station' => $this->value,
            'title' => $this->title($now),
            'url' => "/stations/{$this->value}/more",
            'endless' => $this->isEndless(),
            'mixed' => self::Mixed === $this,
        ];
    }

    private static function moment(\DateTimeInterface $now): string
    {
        $local = \DateTimeImmutable::createFromInterface($now)->setTimezone(new \DateTimeZone(LocalCalendar::TIMEZONE));
        $day = self::DAYS[$local->format('N') - 1];

        return match (intdiv((int) $local->format('G'), 6)) {
            0 => 'Cette nuit',
            1 => "$day matin",
            2 => "$day après-midi",
            default => "$day soir",
        };
    }
}
