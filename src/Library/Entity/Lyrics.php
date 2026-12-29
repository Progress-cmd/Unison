<?php

namespace App\Library\Entity;

use App\Library\Lyrics\Found;
use App\Library\Lyrics\Kind;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// The words of a track, as LRCLIB gave them, or the fact that it has none. Apart from the track: long,
// and only read when somebody opens them.
#[ORM\Entity]
class Lyrics
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Track $track;

    #[ORM\Column(length: 20)]
    private Kind $kind;

    // Kind::Synced: LRC, « [01:02.50]words » on each line. Kind::Text: the words alone.
    #[ORM\Column(type: Types::TEXT)]
    private string $words;

    // The title they were looked for with: corrected since, they may be another song's.
    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column]
    private \DateTimeImmutable $searchedAt;

    public function __construct(Track $track, Found $found)
    {
        $this->track = $track;
        $this->update($found);
    }

    public function update(Found $found): void
    {
        $this->kind = $found->kind;
        $this->words = $found->words;
        $this->title = $this->track->getTitle();
        $this->searchedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTrack(): Track
    {
        return $this->track;
    }

    public function getKind(): Kind
    {
        return $this->kind;
    }

    public function getWords(): string
    {
        return $this->words;
    }

    // The title changed, or somebody may have written the missing words since.
    public function isOld(\DateTimeImmutable $before): bool
    {
        return $this->title !== $this->track->getTitle()
            || (\in_array($this->kind, [Kind::None, Kind::Text], true) && $this->searchedAt < $before);
    }
}
