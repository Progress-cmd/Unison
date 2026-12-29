<?php

namespace App\Import\MessageHandler;

use App\Account\Repository\UserRepository;
use App\Import\Enum\ImportStatus;
use App\Import\Exception\TrackAlreadyImportedException;
use App\Import\Message\ImportSpotifySong;
use App\Import\Repository\ImportJobRepository;
use App\Import\Service\TrackImporter;
use App\Import\Spotify\SongFinder;
use App\Import\Spotify\SpotifyImporter;
use App\Playlist\Repository\PlaylistRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final class ImportSpotifySongHandler
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly PlaylistRepository $playlists,
        private readonly ImportJobRepository $jobs,
        private readonly SongFinder $finder,
        private readonly TrackImporter $trackImporter,
        private readonly SpotifyImporter $spotifyImporter,
        private readonly EntityManagerInterface $em,
    ) {}

    public function __invoke(ImportSpotifySong $message): void
    {
        $user = $this->users->find($message->userId) ?? throw new UnrecoverableMessageHandlingException('Utilisateur introuvable : '.$message->userId);
        $playlist = $this->playlists->find($message->playlistId);
        $job = $this->jobs->find($message->jobId);

        // Deleted before its turn: the songs still waiting were for it.
        if (null === $playlist) {
            $job?->setStatus(ImportStatus::Failed)->setError('La playlist a été supprimée avant.');
            $this->em->flush();

            return;
        }

        $url = $this->finder->onYouTube($message->song);

        if (null === $url) {
            // Nothing is broken: not for the page Erreurs.
            $job?->setStatus(ImportStatus::Failed)->setError('Introuvable sur YouTube Music.');
            $this->em->flush();

            return;
        }

        // What « Réessayer » (page Erreurs) starts again, if the download fails.
        $job?->setUrl($url);
        $this->em->flush();
        $start = microtime(true);

        try {
            $track = $this->trackImporter->import($url, $user);
            $job?->setStatus(ImportStatus::Done)->setDurationMs((int) round((microtime(true) - $start) * 1000));
        } catch (TrackAlreadyImportedException $e) {
            $track = $e->track;
            $job?->setStatus(ImportStatus::Duplicate);
        }

        $job?->setTitle($track->getTitle());
        $this->spotifyImporter->place($track, $playlist, $message->position, $user);
        $this->em->flush();
    }
}
