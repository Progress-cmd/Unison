<?php

namespace App\Library\Command;

use App\Library\Mood\MoodMeter;
use App\Library\Repository\TrackRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

// Measures how energetic and how fast the tracks are, right away (without the worker). By default
// only those never measured; --all every track.
#[AsCommand(name: 'app:tracks:mood', description: 'Mesure l\'énergie et le rythme des titres, pour les playlists par ambiance')]
final class MeasureMoodCommand
{
    public function __construct(
        private readonly TrackRepository $trackRepository,
        private readonly MoodMeter $moodMeter,
        private readonly EntityManagerInterface $em,
    ) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Mesure à nouveau tous les titres')] bool $all = false,
    ): int {
        $tracks = $this->trackRepository->findBy($all ? [] : ['energy' => null], ['id' => 'ASC']);
        $unreadable = [];

        $io->progressStart(count($tracks));

        foreach ($tracks as $track) {
            $track->setMood($this->moodMeter->measure($track));
            // One by one: stopped halfway, what's done stays done.
            $this->em->flush();

            if (null === $track->getEnergy()) {
                $unreadable[] = $track->getTitle();
            }

            $io->progressAdvance();
        }

        $io->progressFinish();

        if ($unreadable) {
            $io->note('Fichier absent ou illisible : '.implode(', ', $unreadable));
        }

        $measured = count($tracks) - count($unreadable);
        $io->success(sprintf('%d titre%s mesuré%2$s.', $measured, $measured > 1 ? 's' : ''));

        return 0;
    }
}
