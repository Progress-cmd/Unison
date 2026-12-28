<?php

namespace App\Playback\Radio;

// What the radio knows of a track.
final readonly class Candidate
{
    /**
     * @param list<int> $genres
     * @param list<int> $artists
     * @param int       $plays by the account
     */
    public function __construct(
        public array $genres,
        public array $artists,
        public int $plays = 0,
        public bool $favorite = false,
        public bool $heardToday = false,
    ) {}
}
