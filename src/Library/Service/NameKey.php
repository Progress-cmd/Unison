<?php

namespace App\Library\Service;

use Symfony\Component\String\UnicodeString;

// To compare names coming from elsewhere (Deezer, iTunes) with ours: "Beyoncé", "BEYONCE" and
// "Beyonce." give the same key; "&" and "and" too.
final class NameKey
{
    public static function of(string $name): string
    {
        $key = (new UnicodeString($name))->ascii()->lower()->toString();
        $key = preg_replace('/\s*&\s*/', ' and ', $key);

        return preg_replace('/[^a-z0-9]+/', '', $key);
    }
}
