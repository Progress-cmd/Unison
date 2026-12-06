<?php

namespace App\Library\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

// Look for an artist's photo (new artist, or « Réparer » in the Maintenance tab).
#[AsMessage('background')]
final readonly class FindArtistPicture
{
    public function __construct(
        public int $artistId,
    ) {}
}
