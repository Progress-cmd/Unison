<?php

namespace App\Import\Spotify;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// Reads the small player Spotify makes for other sites to show: no account and no key. Its official API
// asks the owner of the application for a Premium subscription (since February 2026).
// It isn't made to be read: if Spotify changes it, read() throws and the page says so.
final class SpotifyEmbed
{
    // What this player holds, whatever the length of the playlist.
    public const MAX = 100;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {}

    /**
     * @throws NotFoundOnSpotify
     * @throws \RuntimeException when Spotify doesn't answer, or answers in a shape we don't know
     */
    public function read(string $kind, string $code): SpotifyList
    {
        try {
            $page = $this->httpClient->request('GET', "https://open.spotify.com/embed/$kind/$code", ['timeout' => 6, 'max_duration' => 8])->getContent();
        } catch (ExceptionInterface $e) {
            throw new \RuntimeException('Spotify ne répond pas.', previous: $e);
        }

        preg_match('#<script id="__NEXT_DATA__"[^>]*>(.*?)</script>#s', $page, $match);
        $props = json_decode($match[1] ?? '', true)['props']['pageProps'] ?? null;

        if (404 === ($props['status'] ?? null)) {
            throw new NotFoundOnSpotify('Introuvable sur Spotify.');
        }

        $entity = $props['state']['data']['entity'] ?? null;

        if (!is_string($entity['name'] ?? null)) {
            throw new \RuntimeException('Spotify a répondu dans un format inconnu.');
        }

        $songs = [];

        foreach ($entity['trackList'] ?? [] as $row) {
            // Podcasts and files of a computer are left out.
            if ('track' !== ($row['entityType'] ?? null) || !preg_match('/^spotify:track:(\w+)$/', $row['uri'] ?? '', $id) || '' === trim($row['title'] ?? '')) {
                continue;
            }

            $songs[] = new Song($this->text($row['title']), $this->text($row['subtitle'] ?? ''), (int) round(($row['duration'] ?? 0) / 1000), 'https://open.spotify.com/track/'.$id[1]);
        }

        $artists = implode(', ', array_column($entity['artists'] ?? [], 'name'));

        return new SpotifyList($this->text($entity['name']), $artists ?: $this->text($entity['subtitle'] ?? ''), $songs);
    }

    // Spotify puts unbreakable spaces between the artists.
    private function text(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
