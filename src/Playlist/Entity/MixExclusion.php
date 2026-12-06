<?php

namespace App\Playlist\Entity;

use App\Account\Entity\User;
use App\Library\Entity\Track;
use App\Playlist\Repository\MixExclusionRepository;
use Doctrine\ORM\Mapping as ORM;

// What an account took out of its « 100 % » playlists (App\Playlist\Mix\Mixes): a track removed
// from one of them, or, without track, the whole playlist hidden. Each account has its own.
#[ORM\Entity(repositoryClass: MixExclusionRepository::class)]
#[ORM\Index(name: 'mix_exclusion_mix', columns: ['user_id', 'kind', 'ref_id'])]
class MixExclusion
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    // « artist » or « genre » (Mixes::ARTIST, Mixes::GENRE).
    #[ORM\Column(length: 10)]
    private string $kind;

    // The artist's or the genre's id.
    #[ORM\Column]
    private int $refId;

    // Null: the whole playlist is hidden.
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Track $track;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(User $user, string $kind, int $refId, ?Track $track = null)
    {
        $this->user = $user;
        $this->kind = $kind;
        $this->refId = $refId;
        $this->track = $track;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTrack(): ?Track
    {
        return $this->track;
    }
}
