<?php

namespace App\Library\EventListener;

use App\Library\Entity\Artist;
use App\Library\Message\FindArtistPicture;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Messenger\MessageBusInterface;

// A new artist (import): the worker looks for their photo. Sent once the artist is saved, so the
// worker finds it in the database.
#[AsEntityListener(event: Events::postPersist, entity: Artist::class)]
#[AsDoctrineListener(event: Events::postFlush)]
final class NewArtistListener
{
    /** @var list<int> */
    private array $newIds = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
    ) {}

    public function postPersist(Artist $artist): void
    {
        $this->newIds[] = $artist->getId();
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        [$ids, $this->newIds] = [$this->newIds, []];

        foreach ($ids as $id) {
            $this->bus->dispatch(new FindArtistPicture($id));
        }
    }
}
