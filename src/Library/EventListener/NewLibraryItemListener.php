<?php

namespace App\Library\EventListener;

use App\Import\Message\RepairTrack;
use App\Library\Entity\Artist;
use App\Library\Entity\Track;
use App\Library\Message\FindArtistPicture;
use App\Library\Message\FindTrackGenre;
use App\Library\Message\MeasureLoudness;
use App\Library\Message\MeasureMood;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Messenger\MessageBusInterface;

// A new artist or track (import): the worker looks for the artist's photo, the track's genre,
// and measures how loud, how energetic and how fast the track is.
// The same when a track passing through is kept.
// Sent once they are saved, so the worker finds them in the database.
#[AsEntityListener(event: Events::postPersist, method: 'artistSaved', entity: Artist::class)]
#[AsEntityListener(event: Events::postPersist, method: 'trackSaved', entity: Track::class)]
#[AsEntityListener(event: Events::preUpdate, method: 'trackChanged', entity: Track::class)]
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
        // Passing through: its loudness is already known (TrackImporter), its mood is of no use yet.
        if ($track->isPassing()) {
            $this->messages[] = new FindTrackGenre($track->getId());

            return;
        }

        // First: they are quick and need no one else.
        $this->messages[] = new MeasureLoudness($track->getId());
        $this->messages[] = new MeasureMood($track->getId());
        $this->messages[] = new FindTrackGenre($track->getId());
    }

    public function trackChanged(Track $track, PreUpdateEventArgs $event): void
    {
        if (!$event->hasChangedField('passing') || $track->isPassing()) {
            return;
        }

        // Its file was already deleted (Track::keep() empties the date otherwise).
        if (!$event->hasChangedField('fileUntil')) {
            $this->messages[] = new RepairTrack($track->getId(), $track->getSourceUrl());
        } else {
            $this->messages[] = new MeasureMood($track->getId());
        }

        // The photo of an artist nobody could see wasn't looked for.
        foreach ($track->getArtists() as $artist) {
            if (null === $artist->getPictureSearchedAt()) {
                $this->messages[] = new FindArtistPicture($artist->getId());
            }
        }
    }

    public function postFlush(): void
    {
        [$messages, $this->messages] = [$this->messages, []];

        foreach ($messages as $message) {
            $this->bus->dispatch($message);
        }
    }
}
