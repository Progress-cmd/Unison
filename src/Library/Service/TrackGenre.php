<?php

namespace App\Library\Service;

use App\Library\Entity\Track;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// The genre of a track, as the iTunes Store files it (free, no key, one genre per song, given by
// the label): "Alternative", "Hip-hop/Rap", "Électronique"… The song first; when iTunes doesn't
// have it, the main genre of its artist.
final class TrackGenre
{
    private const SEARCH = 'https://itunes.apple.com/search';

    // iTunes answers about 20 searches a minute, then refuses (403): one every 3.5 s, worker and
    // command together (the time of the last one is shared through the cache).
    private const GAP = 3.5;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
    ) {}

    /**
     * The genre's name, or null when iTunes knows neither the song nor its artists.
     *
     * @throws \RuntimeException when iTunes doesn't answer or refuses (the worker tries again later)
     */
    public function find(Track $track): ?string
    {
        $artists = array_values(array_filter(array_map(fn ($artist) => $artist->getName(), $track->getArtists()->toArray())));
        $artistKeys = array_map(NameKey::of(...), $artists);
        $titleKey = NameKey::of($track->getTitle());

        if ($artists) {
            $songs = $this->search(['term' => $artists[0].' '.$track->getTitle(), 'entity' => 'song', 'limit' => 10]);

            // Same title (a "(feat. …)" or " - Remastered" after it aside) by one of its artists.
            foreach ($songs as $song) {
                $songTitle = NameKey::of($song['trackName'] ?? '');
                $songArtist = NameKey::of($song['artistName'] ?? '');

                if ('' !== $songTitle && str_starts_with($songTitle, $titleKey) && $this->sameArtist($songArtist, $artistKeys)) {
                    return $this->clean($song['primaryGenreName'] ?? null);
                }
            }
        }

        // Not the song: the genre its first known artist is filed under.
        foreach (array_slice($artists, 0, 2) as $i => $artist) {
            foreach ($this->search(['term' => $artist, 'entity' => 'musicArtist', 'limit' => 5]) as $found) {
                if (NameKey::of($found['artistName'] ?? '') === $artistKeys[$i]) {
                    return $this->clean($found['primaryGenreName'] ?? null);
                }
            }
        }

        return null;
    }

    // "Gorillaz & De La Soul" is Gorillaz too.
    private function sameArtist(string $found, array $artistKeys): bool
    {
        foreach ($artistKeys as $key) {
            if ('' !== $key && str_contains($found, $key)) {
                return true;
            }
        }

        return false;
    }

    private function clean(?string $genre): ?string
    {
        $genre = trim((string) $genre);

        // "Musique" alone says nothing.
        if ('' === $genre || 'Musique' === $genre || 'Music' === $genre) {
            return null;
        }

        return mb_strtoupper(mb_substr($genre, 0, 1)).mb_substr($genre, 1, 49);
    }

    private function search(array $query): array
    {
        $this->wait();

        try {
            $response = $this->httpClient->request('GET', self::SEARCH, [
                'query' => $query + ['country' => 'fr', 'lang' => 'fr_fr', 'media' => 'music'],
                'timeout' => 10,
            ]);

            // iTunes answers its results as text/javascript: toArray() would refuse them.
            $data = json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        } catch (ExceptionInterface|\JsonException $e) {
            throw new \RuntimeException('iTunes ne répond pas, ou refuse pour l\'instant.', previous: $e);
        }

        return $data['results'] ?? [];
    }

    // Sleeps until GAP seconds have passed since the previous search.
    private function wait(): void
    {
        $item = 'itunes_last_search';
        $last = (float) $this->cache->get($item, fn () => 0.0);
        $pause = $last + self::GAP - microtime(true);

        if ($pause > 0) {
            usleep((int) ($pause * 1_000_000));
        }

        $this->cache->delete($item);
        $this->cache->get($item, function (ItemInterface $cached) {
            $cached->expiresAfter(60);

            return microtime(true);
        });
    }
}
