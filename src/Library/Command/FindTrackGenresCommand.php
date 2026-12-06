<?php

namespace App\Library\Command;

use App\Library\Repository\GenreRepository;
use App\Library\Repository\TrackRepository;
use App\Library\Service\TrackGenre;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

// Looks for the tracks' genres on iTunes, right away (without the worker; about 17 a minute).
// By default only those never looked for; --retry also those without genre; --all every track.
#[AsCommand(name: 'app:tracks:genres', description: 'Cherche chez iTunes le genre des titres')]
final class FindTrackGenresCommand
{
    public function __construct(
        private readonly TrackRepository $trackRepository,
        private readonly GenreRepository $genreRepository,
        private readonly TrackGenre $trackGenre,
        private readonly EntityManagerInterface $em,
    ) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Cherche aussi les titres restés sans genre')] bool $retry = false,
        #[Option('Cherche à nouveau le genre de tous les titres')] bool $all = false,
    ): int {
        $tracks = array_filter(
            $this->trackRepository->findBy([], ['id' => 'ASC']),
            fn ($track) => $all || null === $track->getGenreSearchedAt() || ($retry && $track->getGenres()->isEmpty()),
        );

        $io->progressStart(count($tracks));
        $missing = [];

        foreach ($tracks as $track) {
            try {
                $this->genreRepository->assign($track, $this->trackGenre->find($track));
                // One by one: stopped halfway, what's done stays done.
                $this->em->flush();
            } catch (\RuntimeException $e) {
                $io->warning($track->getTitle().' : '.$e->getMessage());
            }

            if ($track->getGenres()->isEmpty()) {
                $missing[] = $track->getTitle();
            }

            $io->progressAdvance();
        }

        $io->progressFinish();

        if ($missing) {
            $io->note('Sans genre : '.implode(', ', $missing));
        }

        $io->success(sprintf('%d titre%s avec un genre.', count($tracks) - count($missing), count($tracks) - count($missing) > 1 ? 's' : ''));

        return 0;
    }
}
