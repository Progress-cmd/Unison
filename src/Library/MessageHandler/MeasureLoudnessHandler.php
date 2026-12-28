<?php

namespace App\Library\MessageHandler;

use App\Library\Message\MeasureLoudness;
use App\Library\Repository\TrackRepository;
use App\Library\Service\LoudnessMeter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class MeasureLoudnessHandler
{
    public function __construct(
        private readonly TrackRepository $trackRepository,
        private readonly LoudnessMeter $loudnessMeter,
        private readonly EntityManagerInterface $em,
    ) {}

    public function __invoke(MeasureLoudness $message): void
    {
        $track = $this->trackRepository->find($message->trackId);

        // Deleted since, or already measured.
        if (null === $track || null !== $track->getLoudness()) {
            return;
        }

        $track->setLoudness($this->loudnessMeter->measure($track));
        $this->em->flush();
    }
}
