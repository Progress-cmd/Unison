<?php

namespace App\Library\EventListener;

use App\Library\Entity\Artist;
use App\Library\Entity\Track;
use App\Library\Message\FindArtistPicture;
use App\Library\Message\FindTrackGenre;
use App\Library\Message\MeasureLoudness;
use App\Library\Message\MeasureMood;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Symfony\Component\Messenger\MessageBusInterface;

// A new artist or track (import): the worker looks for the artist's photo, the track's genre,
// and measures how loud, how energetic and how fast the track is.
// Sent once they are saved, so the worker finds them in the database.
#[AsEntityListener(event: Events::postPersist, method: 'artistSaved', entity: Artist::class)]
#[AsEntityListener(event: Events::postPersist, method: 'trackSaved', entity: Track::class)]
#[AsDoctrineListener(event: Events::postFlush)]
final class NewLibraryItemListener
{
    /** @var list<object> */
    private array $messages = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
    ) {}

    public function artistSaved(Artist $artist): void
    {
        $this->messages[] = new FindArtistPicture($artist->getId());
    }

    public function trackSaved(Track $track): void
    {
        // First: they are quick and need no one else.
        $this->messages[] = new MeasureLoudness($track->getId());
        $this->messages[] = new MeasureMood($track->getId());
        $this->messages[] = new FindTrackGenre($track->getId());
    }

    public function postFlush(): void
    {
        [$messages, $this->messages] = [$this->messages, []];

        foreach ($messages as $message) {
            $this->bus->dispatch($message);
        }
    }
}
