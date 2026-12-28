<?php

namespace App\Library\Entity;

use Doctrine\ORM\Mapping as ORM;

// « Ce ne sont pas des doublons »: two tracks that look alike and aren't the same song, so that
// they aren't suggested again. The smaller id first.
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'distinct_tracks_pair', fields: ['first', 'second'])]
class DistinctTracks
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Track $first;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Track $second;

    public function __construct(Track $a, Track $b)
    {
        [$this->first, $this->second] = $a->getId() < $b->getId() ? [$a, $b] : [$b, $a];
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFirst(): Track
    {
        return $this->first;
    }

    public function getSecond(): Track
    {
        return $this->second;
    }
}
