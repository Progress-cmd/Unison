<?php

namespace App\Playback\Outside;

use App\Library\Entity\Track;
use App\Library\Passing\PassingTracks;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

// Deletes the files of the tracks that passed through and didn't stay. Run each time the worker is
// asked for new ones: without them, there is nothing to clean either.
final readonly class OutsideCleaner
{
    public function __construct(
        private EntityManagerInterface $em,
        private PassingTracks $passingTracks,
        private Filesystem $filesystem,
        #[Autowire('%env(resolve:MUSIC_DIR)%')]
        private string $musicDir,
    ) {}

    public function clean(): int
    {
        $tracks = $this->passingTracks->including(fn () => $this->em->createQueryBuilder()
            ->select('t')
            ->from(Track::class, 't')
            ->andWhere('t.passing = true', 't.fileUntil < :now')
            ->setParameter('now', new \DateTimeImmutable())
            ->getQuery()
            ->getResult());

        foreach ($tracks as $track) {
            $this->filesystem->remove($this->musicDir.'/'.$track->getFileName());
            // The rest stays: if it comes back, its listens still count.
            $track->passThrough(null);
        }

        $this->em->flush();

        return count($tracks);
    }
}
