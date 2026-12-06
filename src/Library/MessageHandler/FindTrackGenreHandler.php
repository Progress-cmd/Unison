<?php

namespace App\Library\MessageHandler;

use App\Library\Message\FindTrackGenre;
use App\Library\Repository\GenreRepository;
use App\Library\Repository\TrackRepository;
use App\Library\Service\TrackGenre;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class FindTrackGenreHandler
{
    public function __construct(
        private readonly TrackRepository $trackRepository,
        private readonly GenreRepository $genreRepository,
        private readonly TrackGenre $trackGenre,
        private readonly EntityManagerInterface $em,
    ) {}

    public function __invoke(FindTrackGenre $message): void
    {
        $track = $this->trackRepository->find($message->trackId);

        // Deleted since, or already looked for.
        if (null === $track || null !== $track->getGenreSearchedAt()) {
            return;
        }

        $this->genreRepository->assign($track, $this->trackGenre->find($track));
        $this->em->flush();
    }
}
