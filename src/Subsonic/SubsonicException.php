<?php

namespace App\Subsonic;

// An error told to the app in the API's own way (Service\Envelope), with the API's codes.
final class SubsonicException extends \RuntimeException
{
    public const GENERIC = 0;
    public const MISSING_PARAMETER = 10;
    public const WRONG_CREDENTIALS = 40;
    public const NOT_FOUND = 70;

    public static function notFound(string $what): self
    {
        return new self($what.' introuvable.', self::NOT_FOUND);
    }
}
