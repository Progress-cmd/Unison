<?php

namespace App\Playback\Entity;

use App\Library\Entity\Track;
use Doctrine\ORM\Mapping as ORM;

// A track from outside the library that goes with one of ours, according to YouTube Music: what the
// radio of $seed can play.
#[ORM\Entity]
#[ORM\UniqueConstraint(fields: ['seed', 'track'])]
class OutsideSuggestion
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Track $seed,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Track $track,
    ) {}

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSeed(): Track
    {
        return $this->seed;
    }

    public function getTrack(): Track
    {
        return $this->track;
    }
}
