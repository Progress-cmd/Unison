<?php

namespace App\Library\Search;

final readonly class Matches
{
    /**
     * @param list<int> $ids         the best first
     * @param bool      $approximate nothing had the words as they were typed: these come close
     */
    public function __construct(
        public array $ids,
        public bool $approximate = false,
    ) {}
}
