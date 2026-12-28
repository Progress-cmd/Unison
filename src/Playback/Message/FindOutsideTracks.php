<?php

namespace App\Playback\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

// The radio is running out of tracks from outside the library: the worker brings one, then sends
// this again while some are missing, so that an import asked for meanwhile goes first.
#[AsMessage('background')]
final readonly class FindOutsideTracks
{
    /**
     * @param list<int> $seedIds the tracks the radio looks like
     * @param list<int> $queued  already in the player's queue: they are no longer in stock
     */
    public function __construct(
        public int $userId,
        public array $seedIds,
        public array $queued = [],
    ) {}
}
