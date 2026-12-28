<?php

namespace App\Library\Service;

use Symfony\Component\String\UnicodeString;

// To compare names coming from elsewhere (Deezer, iTunes) with ours: "Beyoncé", "BEYONCE" and
// "Beyonce." give the same key; "&" and "and" too.
final class NameKey
{
    public static function of(string $name): string
    {
        // Most names are plain letters: nothing to convert, and thousands of them are compared at once.
        $key = strtolower(preg_match('/[^\x20-\x7e]/', $name) ? (new UnicodeString($name))->ascii()->toString() : $name);
        $key = preg_replace('/\s*&\s*/', ' and ', $key);

        return preg_replace('/[^a-z0-9]+/', '', $key);
    }
}
