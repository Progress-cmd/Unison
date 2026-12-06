<?php

namespace App\Library\Service;

use App\Library\Entity\Artist;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;
use Symfony\Component\String\UnicodeString;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// An artist's photo, found on Deezer (free, no key) and kept on the server like the covers:
// public/covers/artists/{id}.jpg, square 400 × 400. Deezer's link could change any day.
final class ArtistPicture
{
    private const SEARCH = 'https://api.deezer.com/search/artist';

    // Deezer gives an artist without a photo a grey silhouette, whose address has no picture id
    // (".../images/artist//500x500-…"): better the initial than that.
    private const NO_PICTURE = '#/images/artist//#';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%kernel.project_dir%/public/covers/artists')]
        private readonly string $picturesDir,
    ) {}

    /**
     * Downloads the photo of this artist and returns its address on the server, or null when
     * Deezer knows no artist of that exact name, or has no photo of them.
     *
     * @throws \RuntimeException when Deezer doesn't answer (the worker tries again later)
     */
    public function find(Artist $artist): ?string
    {
        $url = $this->search($artist->getName());

        return null === $url ? null : $this->download($url, $artist->getId());
    }

    /**
     * The photo is still on the disk, and readable.
     */
    public function isHere(?string $image): bool
    {
        if (null === $image || !str_starts_with($image, '/covers/artists/')) {
            return false;
        }

        $file = $this->picturesDir.'/'.basename(strtok($image, '?'));

        return is_file($file) && filesize($file) > 0 && false !== @getimagesize($file);
    }

    private function search(string $name): ?string
    {
        try {
            $data = $this->httpClient->request('GET', self::SEARCH, [
                'query' => ['q' => $name, 'limit' => 5],
                'timeout' => 10,
            ])->toArray();
        } catch (ExceptionInterface $e) {
            throw new \RuntimeException('Deezer ne répond pas.', previous: $e);
        }

        // The search also returns lookalikes ("Gorillaz" brings other bands): only the same name
        // counts, accents, case and punctuation aside. The first is the most followed.
        foreach ($data['data'] ?? [] as $found) {
            if ($this->key($found['name'] ?? '') !== $this->key($name)) {
                continue;
            }

            $picture = $found['picture_big'] ?? null;

            return \is_string($picture) && !preg_match(self::NO_PICTURE, $picture) ? $picture : null;
        }

        return null;
    }

    // "Beyoncé", "BEYONCE" and "Beyonce." give the same key; "&" and "and" too.
    private function key(string $name): string
    {
        $key = (new UnicodeString($name))->ascii()->lower()->toString();
        $key = preg_replace('/\s*&\s*/', ' and ', $key);

        return preg_replace('/[^a-z0-9]+/', '', $key);
    }

    private function download(string $url, int $artistId): ?string
    {
        if (!is_dir($this->picturesDir)) {
            mkdir($this->picturesDir, 0775, true);
        }

        $process = new Process([
            'ffmpeg', '-v', 'quiet',
            '-y', '-i', $url,
            '-vf', 'crop=min(iw\,ih):min(iw\,ih),scale=400:400',
            '-frames:v', '1',
            '-q:v', '4',
            $this->picturesDir.'/'.$artistId.'.jpg',
        ]);

        $process->setTimeout(30);
        $process->run();

        // The time in the address: a new photo is not hidden by the old one in the browser cache.
        return $process->isSuccessful() ? '/covers/artists/'.$artistId.'.jpg?v='.time() : null;
    }
}
