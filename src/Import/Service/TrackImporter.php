<?php

namespace App\Import\Service;

use App\Account\Entity\User;
use App\Import\Exception\TrackAlreadyImportedException;
use App\Library\Entity\Album;
use App\Library\Entity\Track;
use App\Library\Repository\MergedSourceRepository;
use App\Library\Repository\TrackRepository;
use App\Library\Repository\ArtistRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class TrackImporter
{
    public function __construct(
        private readonly YtDlpClient $ytDlpClient,
        private readonly WaveformGenerator $waveformGenerator,
        private readonly TrackRepository $trackRepository,
        private readonly MergedSourceRepository $mergedSourceRepository,
        private readonly ArtistRepository $artistRepository,
        private readonly EntityManagerInterface $em,
        #[Autowire('%env(resolve:MUSIC_DIR)%')]
        private readonly string $musicDir,
        private readonly CoverDownloader $coverDownloader,
        private readonly TitleCleaner $titleCleaner,
    ) {}

    public function import(string $url, User $user, ?Album $album = null, ?int $trackNumber = null): Track
    {
        $existing = $this->findExisting($url);

        if (null !== $existing && (null === $album || $existing->getAlbum() === $album)) {
            throw new TrackAlreadyImportedException($existing->getTitle());
        }

        $metadata = $this->ytDlpClient->fetchMetadata($url);

        $title = $metadata['track'] ?? $metadata['title'];
        $titleArtist = null;

        // Without music metadata, YouTube titles usually read "Artist - Title".
        if (!isset($metadata['track'])) {
            $split = $this->titleCleaner->splitArtist($title);

            if (null !== $split) {
                $title = $split['title'];
                $titleArtist = $split['artist'];
            }
        }

        $cleaned = $this->titleCleaner->clean($title);

        $existing = $this->trackRepository->findOneBy(['sourceUrl' => $metadata['webpage_url']]);
        $merged = null === $existing ? $this->mergedSourceRepository->findTrack($metadata['webpage_url']) : null;

        // The video of a duplicate that was merged: the track kept stands for it, in its own album
        // when it has one.
        if (null !== $merged?->getAlbum()) {
            throw new TrackAlreadyImportedException($merged->getTitle());
        }

        $existing ??= $merged;

        if (null !== $existing) {
            if (null === $album) {
                throw new TrackAlreadyImportedException($cleaned->title);
            }

            $existing->setAlbum($album);
            $existing->setTrackNumber($trackNumber);

            $this->completeAlbum($album, $existing, $metadata);

            $this->em->flush();

            return $existing;
        }

        $fileName = $this->ytDlpClient->downloadAudio($metadata['webpage_url']);
        $waveform = $this->waveformGenerator->generate($this->musicDir . '/' . $fileName);
        // Kept on the server; YouTube's link only as a last resort (app:covers:localize brings
        // it back later).
        $cover = $this->coverDownloader->localize($metadata['thumbnail'] ?? null, $metadata['id']) ?? $metadata['thumbnail'] ?? null;

        $track = new Track();
        $track->setTitle(mb_substr($cleaned->title, 0, 255));
        $track->setOriginalTitle(mb_substr($title, 0, 255));
        $track->setDuration((int) $metadata['duration']);
        $track->setWaveform($waveform);
        $track->setFileName($fileName);
        $track->setSourceUrl($metadata['webpage_url']);
        $track->setCover($cover);
        $track->setAddedBy($user);
        $track->setAlbum($album);
        $track->setSourceAlbum($album);
        $track->setTrackNumber($trackNumber);

        foreach ($this->artistNames($metadata, $cleaned->featuring, $titleArtist) as $name) {
            $track->addArtist($this->artistRepository->findOrCreate($name));
        }

        if (null !== $album) {
            $this->completeAlbum($album, $track, $metadata);
        }

        $this->em->persist($track);
        $this->em->flush();

        return $track;
    }

    private function artistNames(array $metadata, array $featuring, ?string $titleArtist): array
    {
        if (isset($metadata['artists'])) {
            $names = $metadata['artists'];
        } elseif (isset($metadata['artist'])) {
            $names = explode(',', $metadata['artist']);
        } elseif (null !== $titleArtist) {
            $names = [$titleArtist];
        } else {
            $names = [preg_replace('/\s*-\s*Topic$/i', '', $metadata['channel'] ?? '')];
        }

        $names = array_merge($names, $featuring);
        $names = array_map('trim', $names);
        $names = array_filter($names);
        $names = array_map(fn ($name) => mb_substr($name, 0, 100), $names);
        $names = array_unique($names);
        $names = array_values($names);

        return $names;
    }

    private function completeAlbum(Album $album, Track $track, array $metadata): void
    {
        if (null === $album->getCover()) {
            $album->setCover($track->getCover());
        }

        if (null === $album->getYear() && isset($metadata['release_year'])) {
            $album->setYear((int) $metadata['release_year']);
        }

        foreach ($track->getArtists() as $artist) {
            $album->addArtist($artist);
        }
    }

    private function findExisting(string $url): ?Track
    {
        if (1 !== preg_match('#(?:[?&]v=|youtu\.be/)([\w-]{11})#', $url, $matches)) {
            return null;
        }

        $url = 'https://www.youtube.com/watch?v='.$matches[1];

        return $this->trackRepository->findOneBy(['sourceUrl' => $url]) ?? $this->mergedSourceRepository->findTrack($url);
    }
}