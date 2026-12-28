<?php

namespace App\Library\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

// Measure how loud a track is (new track, or « Réparer » in the Maintenance tab).
#[AsMessage('background')]
final readonly class MeasureLoudness
{
    public function __construct(
        public int $trackId,
    ) {}
}
