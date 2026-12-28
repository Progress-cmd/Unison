<?php

namespace App\Library\Mood;

// What can be heard of a track's mood: how energetic it is, how fast it goes. Not whether it's
// happy or sad: that can't be told from such a simple measure.
final readonly class Mood
{
    public function __construct(
        // 0: a lone quiet piano; 100: a wall of guitars.
        public int $energy,
        // Beats per minute; null when no beat stands out.
        public ?int $tempo,
    ) {}
}
