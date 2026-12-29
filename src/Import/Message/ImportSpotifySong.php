<?php

namespace App\Import\Message;

use App\Import\Spotify\Song;
use Symfony\Component\Messenger\Attribute\AsMessage;

// One song of a Spotify playlist that isn't in the library: found on YouTube Music, imported, then put
// at its place in the playlist.
#[AsMessage('async')]
final readonly class ImportSpotifySong
{
    public function __construct(
        public Song $song,
        public int $userId,
        public int $playlistId,
        public int $position,
        public int $jobId,
    ) {}
}
