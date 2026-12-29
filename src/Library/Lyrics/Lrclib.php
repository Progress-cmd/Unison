<?php

namespace App\Library\Lyrics;

use App\Library\Service\NameKey;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// Lyrics from lrclib.net: free, no key, written by volunteers. It is told the title, the artist and the
// length of the track, never who listens. It refuses (429) when asked too much in a short time.
final class Lrclib
{
    private const API = 'https://lrclib.net/api/';
    // Another version of the song (live, extended…) has other times.
    private const SAME_LENGTH = 3;
    private const REFUSED = 'lrclib_refused';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheItemPoolInterface $cache,
    ) {}

    /** @throws \RuntimeException when LRCLIB doesn't answer: to ask again later */
    public function find(string $title, string $artist, int $seconds): Found
    {
        $exact = $this->read($this->ask('get', ['track_name' => $title, 'artist_name' => $artist, 'duration' => $seconds]) ?? []);

        if (\in_array($exact->kind, [Kind::Synced, Kind::Instrumental], true)) {
            return $exact;
        }

        // Spelt a little differently, or another contribution has the times.
        $found = [];

        foreach ($this->ask('search', ['track_name' => $title, 'artist_name' => $artist]) ?? [] as $row) {
            $sameLength = abs(($row['duration'] ?? 0) - $seconds) <= self::SAME_LENGTH;

            if ($sameLength && NameKey::of($row['trackName'] ?? '') === NameKey::of($title)) {
                $one = $this->read($row);
                $found[$one->kind->value] ??= $one;
            }
        }

        return $found[Kind::Synced->value]
            ?? (Kind::Text === $exact->kind ? $exact : null)
            ?? $found[Kind::Text->value]
            ?? $found[Kind::Instrumental->value]
            ?? new Found(Kind::None);
    }

    private function read(array $row): Found
    {
        return match (true) {
            '' !== trim($row['syncedLyrics'] ?? '') => new Found(Kind::Synced, $row['syncedLyrics']),
            '' !== trim($row['plainLyrics'] ?? '') => new Found(Kind::Text, $row['plainLyrics']),
            (bool) ($row['instrumental'] ?? false) => new Found(Kind::Instrumental),
            default => new Found(Kind::None),
        };
    }

    // Null when it knows nothing.
    private function ask(string $path, array $query): ?array
    {
        $refused = $this->cache->getItem(self::REFUSED);

        if ($refused->isHit()) {
            throw new \RuntimeException('LRCLIB a demandé d\'attendre.');
        }

        try {
            $response = $this->httpClient->request('GET', self::API.$path, [
                'query' => $query,
                'headers' => ['User-Agent' => 'music-player'],
                'timeout' => 6,
                'max_duration' => 8,
            ]);
            $status = $response->getStatusCode();

            if (429 === $status) {
                $wait = (int) ($response->getHeaders(false)['retry-after'][0] ?? 0);
                $this->cache->save($refused->set(true)->expiresAfter(min(3600, max(30, $wait))));
            }

            return 404 === $status ? null : $response->toArray();
        } catch (ExceptionInterface $e) {
            throw new \RuntimeException('LRCLIB ne répond pas.', previous: $e);
        }
    }
}
