<?php

namespace App\Library\Entity;

use App\Library\Repository\MergedSourceRepository;
use Doctrine\ORM\Mapping as ORM;

// The video of a duplicate that was merged (TrackMerger): importing it again gives the track that
// was kept, rather than the duplicate back.
#[ORM\Entity(repositoryClass: MergedSourceRepository::class)]
class MergedSource
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255, unique: true)]
    private string $sourceUrl;

    // The one kept. Deleted later, it can be imported again, from any of its videos.
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Track $track;

    public function __construct(string $sourceUrl, Track $track)
    {
        $this->sourceUrl = $sourceUrl;
        $this->track = $track;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSourceUrl(): string
    {
        return $this->sourceUrl;
    }

    public function getTrack(): Track
    {
        return $this->track;
    }
}
