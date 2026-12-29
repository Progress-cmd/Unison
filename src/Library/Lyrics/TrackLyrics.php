<?php

namespace App\Library\Lyrics;

use App\Library\Entity\Lyrics;
use App\Library\Entity\Track;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

// The lyrics of a track: looked for the first time somebody wants them, then kept.
final class TrackLyrics
{
    // LRCLIB grows: what it didn't have is asked for again after a while.
    private const AGAIN = '-30 days';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Lrclib $lrclib,
    ) {}

    /** @throws \RuntimeException when they aren't known yet, and LRCLIB doesn't answer */
    public function of(Track $track): Found
    {
        $lyrics = $this->em->getRepository(Lyrics::class)->findOneBy(['track' => $track]);

        if ($lyrics && !$lyrics->isOld(new \DateTimeImmutable(self::AGAIN))) {
            return new Found($lyrics->getKind(), $lyrics->getWords());
        }

        try {
            $artist = $track->getArtists()->first();
            $found = $this->lrclib->find($track->getTitle(), $artist ? $artist->getName() : '', $track->getDuration());
        } catch (\RuntimeException $e) {
            return $lyrics ? new Found($lyrics->getKind(), $lyrics->getWords()) : throw $e;
        }

        if ($lyrics) {
            $lyrics->update($found);
        } else {
            $this->em->persist(new Lyrics($track, $found));
        }

        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            // Two devices asked at the same time: the other one kept them.
        }

        return $found;
    }
}
