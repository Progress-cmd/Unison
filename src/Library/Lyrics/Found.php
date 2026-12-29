<?php

namespace App\Library\Lyrics;

final readonly class Found
{
    public function __construct(
        public Kind $kind,
        public string $words = '',
    ) {}
}
