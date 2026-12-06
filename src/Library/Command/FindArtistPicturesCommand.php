<?php

namespace App\Library\Command;

use App\Library\Repository\ArtistRepository;
use App\Library\Service\ArtistPicture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

// Looks for the artists' photos on Deezer, right away (without the worker). By default only those
// never looked for or whose photo is lost; --retry also those Deezer didn't know last time.
#[AsCommand(name: 'app:artists:pictures', description: 'Cherche chez Deezer la photo des artistes qui n\'en ont pas')]
final class FindArtistPicturesCommand
{
    public function __construct(
        private readonly ArtistRepository $artistRepository,
        private readonly ArtistPicture $artistPicture,
        private readonly EntityManagerInterface $em,
    ) {}

    public function __invoke(SymfonyStyle $io, #[Option('Cherche aussi les artistes que Deezer ne connaissait pas')] bool $retry = false): int
    {
        $artists = array_filter(
            $this->artistRepository->findBy([], ['name' => 'ASC']),
            fn ($artist) => !$this->artistPicture->isHere($artist->getImage())
                && ($retry || null === $artist->getPictureSearchedAt() || null !== $artist->getImage()),
        );

        $io->progressStart(count($artists));
        $missing = [];

        foreach ($artists as $artist) {
            try {
                $artist->setImage($this->artistPicture->find($artist));
                $artist->setPictureSearchedAt(new \DateTimeImmutable());
                // One by one: stopped halfway, what's done stays done.
                $this->em->flush();
            } catch (\RuntimeException $e) {
                $io->warning($artist->getName().' : '.$e->getMessage());
            }

            if (null === $artist->getImage()) {
                $missing[] = $artist->getName();
            }

            $io->progressAdvance();
        }

        $io->progressFinish();

        if ($missing) {
            $io->note('Sans photo chez Deezer : '.implode(', ', $missing));
        }

        $io->success(sprintf('%d photo%s trouvée%s.', count($artists) - count($missing), count($artists) - count($missing) > 1 ? 's' : '', count($artists) - count($missing) > 1 ? 's' : ''));

        return 0;
    }
}
