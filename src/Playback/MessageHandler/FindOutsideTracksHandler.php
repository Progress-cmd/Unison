<?php

namespace App\Playback\MessageHandler;

use App\Account\Entity\User;
use App\Account\Repository\UserRepository;
use App\Import\Exception\TrackAlreadyImportedException;
use App\Import\Exception\VideoUnavailableException;
use App\Import\Exception\YouTubeRateLimitedException;
use App\Import\Service\CoverDownloader;
use App\Import\Service\TitleCleaner;
use App\Import\Service\TrackImporter;
use App\Import\Service\YouTubeMusicSearch;
use App\Library\Entity\Track;
use App\Library\Passing\PassingTracks;
use App\Library\Repository\MergedSourceRepository;
use App\Library\Repository\TrackRepository;
use App\Library\Service\NameKey;
use App\Playback\Entity\OutsideSuggestion;
use App\Playback\Message\FindOutsideTracks;
use App\Playback\Outside\OutsideCleaner;
use App\Playback\Outside\OutsideTracks;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

// Brings the radio one track from outside the library: YouTube Music says what goes with the seed.
// Nobody waits for it: when it fails, the radio plays the library, and that isn't an error to report.
#[AsMessageHandler]
final class FindOutsideTracksHandler
{
    // Neither an interlude nor a whole concert.
    private const SECONDS = [60, 600];
    // Once YouTube limits the downloads, or several fail in a row (no network…).
    private const PAUSE = 3600;
    private const FAILURES = 2;
    // Before a video is tried again: gone for good, or refused this time (YouTube does that now and then).
    private const UNAVAILABLE = 30 * 86400;
    private const REFUSED = 86400;

    private int $failures = 0;

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly TrackRepository $trackRepository,
        private readonly MergedSourceRepository $mergedSourceRepository,
        private readonly OutsideTracks $outsideTracks,
        private readonly OutsideCleaner $cleaner,
        private readonly YouTubeMusicSearch $youTubeMusic,
        private readonly TrackImporter $importer,
        private readonly TitleCleaner $titleCleaner,
        private readonly PassingTracks $passingTracks,
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(FindOutsideTracks $message): void
    {
        $this->passingTracks->including(function () use ($message): void {
            $this->cleaner->clean();

            $user = $this->userRepository->find($message->userId);
            $seeds = $this->trackRepository->findByIdsInOrder($message->seedIds);

            if (null === $user || !$user->hasDiscoveries() || !$seeds || $this->missing($user, $message) <= 0 || $this->cache->getItem('outside_pause')->isHit()) {
                return;
            }

            try {
                $found = $this->findOne($user, $seeds[array_rand($seeds)], $message);
            } catch (\RuntimeException $e) {
                $this->logger->warning('Titre à découvrir introuvable pour la radio : {reason}', ['reason' => $e->getMessage()]);
                $this->remember('outside_pause', self::PAUSE);

                return;
            }

            if ($found && $this->missing($user, $message) > 0) {
                $this->bus->dispatch($message);
            }
        });
    }

    private function missing(User $user, FindOutsideTracks $message): int
    {
        return OutsideTracks::STOCK - count($this->outsideTracks->ready($user, $message->seedIds, $message->queued)['new']);
    }

    // True when a track was added to what the seed's radio can play.
    private function findOne(User $user, Track $seed, FindOutsideTracks $message): bool
    {
        $videoId = CoverDownloader::videoIdFrom($seed->getSourceUrl());

        if (null === $videoId) {
            return false;
        }

        $known = $this->knownSongs();
        $suggested = $this->suggested($seed);
        $later = [];
        $this->failures = 0;

        foreach ($this->youTubeMusic->similar($videoId) as $song) {
            if ($song['duration'] < self::SECONDS[0] || $song['duration'] > self::SECONDS[1] || $this->cache->getItem('outside_gone_'.$song['id'])->isHit()) {
                continue;
            }

            $track = $this->trackRepository->findOneBy(['sourceUrl' => $song['url']]);

            // In the library, under this video or another, or already offered for this seed with its file.
            if (null === $track
                ? $this->isKnown($song, $known) || null !== $this->mergedSourceRepository->findTrack($song['url'])
                : !$track->isPassing() || (isset($suggested['tracks'][$track->getId()]) && $track->isPlayable()) || $this->isRefused($user, $track)) {
                continue;
            }

            // One track by artist first, and not by the seed's: it's about hearing something else.
            if (isset($suggested['artists'][NameKey::of($this->firstArtist($song['artist']))])) {
                $later[] = $song;

                continue;
            }

            if ($this->bring($user, $seed, $song)) {
                return true;
            }
        }

        foreach ($later as $song) {
            if ($this->bring($user, $seed, $song)) {
                return true;
            }
        }

        return false;
    }

    /** @param array{id: string, url: string} $song */
    private function bring(User $user, Track $seed, array $song): bool
    {
        try {
            $track = $this->trackRepository->findOneBy(['sourceUrl' => $song['url']]);

            // Brought for another radio: its file is still here.
            if (null === $track || !$track->isPlayable()) {
                $track = $this->importer->importPassing($song['url'], $user, OutsideTracks::fileUntil());
            }
        } catch (VideoUnavailableException|TrackAlreadyImportedException) {
            $this->remember('outside_gone_'.$song['id'], self::UNAVAILABLE);

            return false;
        } catch (YouTubeRateLimitedException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            if (++$this->failures >= self::FAILURES) {
                throw $e;
            }

            $this->remember('outside_gone_'.$song['id'], self::REFUSED);

            return false;
        }

        if (null === $this->em->getRepository(OutsideSuggestion::class)->findOneBy(['seed' => $seed, 'track' => $track])) {
            $this->em->persist(new OutsideSuggestion($seed, $track));
            $this->em->flush();
        }

        return true;
    }

    /**
     * Every song we have, passing through or not, by title and first artist: the same one may be on
     * YouTube several times.
     *
     * @return array<string, true>
     */
    private function knownSongs(): array
    {
        $known = [];

        foreach ($this->em->getConnection()->iterateNumeric('SELECT t.title, ar.name FROM track t JOIN track_artist ta ON ta.track_id = t.id JOIN artist ar ON ar.id = ta.artist_id') as [$title, $artist]) {
            $known[$this->key($title, $artist)] = true;
        }

        return $known;
    }

    // Under any of its artists: « Jay-Z & Linkin Park » may be ours as « Linkin Park ».
    private function isKnown(array $song, array $known): bool
    {
        $title = $this->titleCleaner->clean($song['title'])->title;

        return array_any([$song['artist'], ...preg_split('/, | & /', $song['artist'])], fn (string $artist) => isset($known[$this->key($title, $artist)]));
    }

    /**
     * What was already brought for this seed, and the artists heard enough with it.
     *
     * @return array{tracks: array<int, true>, artists: array<string, true>}
     */
    private function suggested(Track $seed): array
    {
        $tracks = array_map(fn (OutsideSuggestion $suggestion) => $suggestion->getTrack(), $this->em->getRepository(OutsideSuggestion::class)->findBy(['seed' => $seed]));
        $artists = [];

        foreach ([$seed, ...$tracks] as $track) {
            foreach ($track->getArtists() as $artist) {
                $artists[NameKey::of($artist->getName())] = true;
            }
        }

        return ['tracks' => array_fill_keys(array_map(fn (Track $track) => $track->getId(), $tracks), true), 'artists' => $artists];
    }

    private function isRefused(User $user, Track $track): bool
    {
        return (bool) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM outside_hearing WHERE track_id = ? AND user_id = ? AND in_full = 0', [$track->getId(), $user->getId()]);
    }

    private function key(string $title, string $artist): string
    {
        return NameKey::of($title).'/'.NameKey::of($artist);
    }

    // « Artist, Other & Another »: cut at the comma only when there is one, « Simon & Garfunkel » is one name.
    private function firstArtist(string $artists): string
    {
        return explode(', ', $artists)[0];
    }

    private function remember(string $key, int $seconds): void
    {
        $this->cache->save($this->cache->getItem($key)->set(true)->expiresAfter($seconds));
    }
}
