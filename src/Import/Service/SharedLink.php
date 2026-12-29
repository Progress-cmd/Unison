<?php

namespace App\Import\Service;

// What a phone shares: an address, often lost in a sentence, with the tracking of the app it comes from.
final class SharedLink
{
    private const LINK = '#https?://(?:(?:www|music|m)\.)?(?:youtube\.com|youtu\.be)/[^\s<>"]+#i';

    // The video or the playlist, null for anything else (a channel, another site…).
    // Same addresses as the search results: what is already here is recognized.
    /** @return array{id: string, url: string, playlist: bool}|null */
    public static function find(string $text): ?array
    {
        if (!preg_match(self::LINK, $text, $match)) {
            return null;
        }

        $parts = parse_url($match[0]);

        if (!$parts) {
            return null;
        }

        parse_str($parts['query'] ?? '', $query);
        $path = $parts['path'] ?? '';
        $video = match (true) {
            str_ends_with(strtolower($parts['host']), 'youtu.be') => ltrim($path, '/'),
            '/watch' === $path => $query['v'] ?? null,
            default => preg_match('#^/(?:shorts|live|embed)/([^/]+)#', $path, $short) ? $short[1] : null,
        };

        if (is_string($video) && preg_match('/^[\w-]{11}$/', $video)) {
            return ['id' => $video, 'url' => 'https://www.youtube.com/watch?v='.$video, 'playlist' => false];
        }

        $list = '/playlist' === $path ? $query['list'] ?? null : null;

        return is_string($list) && preg_match('/^[\w-]+$/', $list)
            ? ['id' => $list, 'url' => 'https://www.youtube.com/playlist?list='.$list, 'playlist' => true]
            : null;
    }
}
