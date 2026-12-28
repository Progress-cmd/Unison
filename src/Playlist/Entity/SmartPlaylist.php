<?php

namespace App\Playlist\Entity;

use App\Account\Entity\User;
use App\Library\Entity\Genre;
use App\Playlist\Smart\AddedPeriod;
use App\Playlist\Smart\SmartSort;
use App\Playlist\Smart\TrackLength;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

// A playlist that fills itself: only its rules are saved, SmartTracks finds the tracks each time.
// They are about one account's favourites and listens, so nobody else sees it. A rule left null
// doesn't count.
#[ORM\Entity]
class SmartPlaylist
{
    public const SIZES = [25, 50, 100, 200];
    // Of a track listened to: the fewest times. 0: never.
    public const LISTENS = [0, 1, 5, 10, 20];
    public const UNHEARD_DAYS = [30, 90, 180, 365];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    #[ORM\Column(length: 50)]
    private ?string $name = null;

    #[ORM\Column(nullable: true)]
    private ?bool $favorite = null;

    /**
     * One of them is enough; none: any genre.
     *
     * @var Collection<int, Genre>
     */
    #[ORM\ManyToMany(targetEntity: Genre::class)]
    private Collection $genres;

    #[ORM\Column(length: 10, nullable: true)]
    private ?AddedPeriod $added = null;

    #[ORM\Column(nullable: true)]
    private ?int $minListens = null;

    // Not listened to for so many days, or never.
    #[ORM\Column(nullable: true)]
    private ?int $unheardDays = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?TrackLength $length = null;

    #[ORM\Column(length: 20)]
    private SmartSort $sort = SmartSort::Newest;

    #[ORM\Column]
    private int $size = 50;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(User $owner)
    {
        $this->owner = $owner;
        $this->genres = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    /** @return list<string> its rules in words, for its page */
    public function describe(): array
    {
        return array_values(array_filter([
            match ($this->favorite) { true => 'mes favoris', false => 'hors favoris', null => null },
            $this->genres->isEmpty() ? null : implode(' ou ', $this->genres->map(fn (Genre $genre) => $genre->getName())->toArray()),
            $this->added ? 'ajoutés '.$this->added->label() : null,
            null === $this->minListens ? null : self::listensLabel($this->minListens),
            $this->unheardDays ? 'pas écoutés '.self::unheardLabel($this->unheardDays) : null,
            $this->length?->label(),
        ])) ?: ['toute la bibliothèque'];
    }

    public static function listensLabel(int $listens): string
    {
        return match ($listens) {
            0 => 'jamais écoutés',
            1 => 'déjà écoutés',
            default => "écoutés au moins $listens fois",
        };
    }

    public static function unheardLabel(int $days): string
    {
        return 365 === $days ? 'depuis un an' : sprintf('depuis %d mois', $days / 30);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getFavorite(): ?bool
    {
        return $this->favorite;
    }

    public function setFavorite(?bool $favorite): static
    {
        $this->favorite = $favorite;

        return $this;
    }

    /** @return Collection<int, Genre> */
    public function getGenres(): Collection
    {
        return $this->genres;
    }

    public function addGenre(Genre $genre): static
    {
        if (!$this->genres->contains($genre)) {
            $this->genres->add($genre);
        }

        return $this;
    }

    public function removeGenre(Genre $genre): static
    {
        $this->genres->removeElement($genre);

        return $this;
    }

    public function getAdded(): ?AddedPeriod
    {
        return $this->added;
    }

    public function setAdded(?AddedPeriod $added): static
    {
        $this->added = $added;

        return $this;
    }

    public function getMinListens(): ?int
    {
        return $this->minListens;
    }

    public function setMinListens(?int $minListens): static
    {
        $this->minListens = $minListens;

        return $this;
    }

    public function getUnheardDays(): ?int
    {
        return $this->unheardDays;
    }

    public function setUnheardDays(?int $unheardDays): static
    {
        $this->unheardDays = $unheardDays;

        return $this;
    }

    public function getLength(): ?TrackLength
    {
        return $this->length;
    }

    public function setLength(?TrackLength $length): static
    {
        $this->length = $length;

        return $this;
    }

    public function getSort(): SmartSort
    {
        return $this->sort;
    }

    public function setSort(SmartSort $sort): static
    {
        $this->sort = $sort;

        return $this;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function setSize(int $size): static
    {
        $this->size = $size;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
