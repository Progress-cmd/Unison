<?php

namespace App\Library\Command;

use App\Library\Repository\TrackRepository;
use App\Library\Service\LoudnessMeter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

// Measures how loud the tracks are, right away (without the worker). By default only those never
// measured; --all every track.
#[AsCommand(name: 'app:tracks:loudness', description: 'Mesure le volume des titres, pour que le lecteur l\'égalise')]
final class MeasureLoudnessCommand
{
    public function __construct(
        private readonly TrackRepository $trackRepository,
        private readonly LoudnessMeter $loudnessMeter,
        private readonly EntityManagerInterface $em,
    ) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Mesure à nouveau tous les titres')] bool $all = false,
    ): int {
        $tracks = $this->trackRepository->findBy($all ? [] : ['loudness' => null], ['id' => 'ASC']);
        $unreadable = [];

        $io->progressStart(count($tracks));

        foreach ($tracks as $track) {
            $track->setLoudness($this->loudnessMeter->measure($track));
            // One by one: stopped halfway, what's done stays done.
            $this->em->flush();

            if (null === $track->getLoudness()) {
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
