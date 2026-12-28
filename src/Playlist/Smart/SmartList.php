<?php

namespace App\Playlist\Smart;

// What a smart playlist holds now.
final readonly class SmartList
{
    /**
     * @param list<int> $ids     in order
     * @param int       $matching how many follow the rules, those over its size included
     */
    public function __construct(
        public array $ids,
        public int $seconds,
        public int $matching,
    ) {}
}
