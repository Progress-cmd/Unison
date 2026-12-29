<?php

namespace App\Import\Spotify;

final readonly class SpotifyList
{
    /** @param list<Song> $songs */
    public function __construct(
        public string $name,
        // The account that made it, or the artists.
        public string $by,
        public array $songs,
    ) {}

    // As many as Spotify gives: there may be more.
    public function isCut(): bool
    {
        return count($this->songs) >= SpotifyEmbed::MAX;
    }
}
