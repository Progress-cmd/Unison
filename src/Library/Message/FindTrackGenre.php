<?php

namespace App\Library\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

// Look for a track's genre (new track, or « Réparer » in the Maintenance tab).
#[AsMessage('background')]
final readonly class FindTrackGenre
{
    public function __construct(
        public int $trackId,
    ) {}
}
