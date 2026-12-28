<?php

namespace App\Library\Duplicate;

final readonly class DuplicateGroup
{
    /**
     * @param list<int>   $ids
     * @param list<Doubt> $doubts none: surely the same recording
     */
    public function __construct(
        public array $ids,
        public array $doubts,
    ) {}
}
