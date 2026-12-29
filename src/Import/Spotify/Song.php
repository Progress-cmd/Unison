<?php

namespace App\Import\Spotify;

// A track as Spotify names it. Sent to the worker with its message.
final readonly class Song
{
    public function __construct(
        public string $title,
        // « Daft Punk, Pharrell Williams ».
        public string $artists,
        // In seconds.
        public int $duration,
        public string $url,
    ) {}

    /** @return list<string> */
    public function artistNames(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->artists))));
    }
}
