<?php

namespace App\Library\MessageHandler;

use App\Library\Message\FindArtistPicture;
use App\Library\Repository\ArtistRepository;
use App\Library\Service\ArtistPicture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class FindArtistPictureHandler
{
    public function __construct(
        private readonly ArtistRepository $artistRepository,
        private readonly ArtistPicture $artistPicture,
        private readonly EntityManagerInterface $em,
    ) {}

    public function __invoke(FindArtistPicture $message): void
    {
        $artist = $this->artistRepository->find($message->artistId);

        // Gone since (no track left), or its photo already here.
        if (null === $artist || $this->artistPicture->isHere($artist->getImage())) {
            return;
        }

        // Not found on Deezer: the initial stays, and the date says it was looked for.
        $artist->setImage($this->artistPicture->find($artist));
        $artist->setPictureSearchedAt(new \DateTimeImmutable());
        $this->em->flush();
    }
}
