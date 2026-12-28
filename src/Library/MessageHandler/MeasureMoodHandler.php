<?php

namespace App\Library\MessageHandler;

use App\Library\Message\MeasureMood;
use App\Library\Mood\MoodMeter;
use App\Library\Repository\TrackRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class MeasureMoodHandler
{
    public function __construct(
        private readonly TrackRepository $trackRepository,
        private readonly MoodMeter $moodMeter,
        private readonly EntityManagerInterface $em,
    ) {}

    public function __invoke(MeasureMood $message): void
    {
        $track = $this->trackRepository->find($message->trackId);

        // Deleted since, or already measured.
        if (null === $track || null !== $track->getEnergy()) {
            return;
        }

        $track->setMood($this->moodMeter->measure($track));
        $this->em->flush();
    }
}
