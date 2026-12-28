<?php

namespace App\Playback\Entity;

use App\Account\Entity\User;
use App\Library\Entity\Track;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// What an account made of a track passing through, one day: listened to in full, or skipped after a
// few seconds. In between, nothing is noted. Written by OutsideTracks.
#[ORM\Entity]
#[ORM\UniqueConstraint(fields: ['track', 'user', 'heardOn'])]
class OutsideHearing
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Track $track,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        // In French local time (LocalCalendar).
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private \DateTimeImmutable $heardOn,
        // False: skipped.
        #[ORM\Column]
        private bool $inFull,
    ) {}

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTrack(): Track
    {
        return $this->track;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getHeardOn(): \DateTimeImmutable
    {
        return $this->heardOn;
    }

    public function isInFull(): bool
    {
        return $this->inFull;
    }
}
