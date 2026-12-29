<?php

namespace App\Import\Spotify;

// The address of a playlist, an album or a track, as Spotify copies or shares it.
final class SpotifyLink
{
    /** @return array{kind: string, code: string}|null */
    public static function find(string $text): ?array
    {
        return preg_match('#(?:https?://open\.spotify\.com/(?:intl-[a-z-]+/)?(?:embed/)?|\bspotify:)(playlist|album|track)[/:]([A-Za-z0-9]{22})(?![A-Za-z0-9])#', $text, $match)
            ? ['kind' => $match[1], 'code' => $match[2]]
            : null;
    }
}
