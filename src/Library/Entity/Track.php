<?php

namespace App\Library\Entity;

use App\Account\Entity\User;
use App\Library\Mood\Mood;
use App\Library\Repository\TrackRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: TrackRepository::class)]
class Track
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $title = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $originalTitle = null;

    #[ORM\Column]
    private ?int $duration = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $waveform = null;

    #[ORM\Column(length: 255, unique: true)]
    private ?string $fileName = null;

    #[ORM\Column(length: 255, unique: true)]
    private ?string $sourceUrl = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $cover = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $trackNumber = null;

    #[ORM\ManyToOne(inversedBy: 'tracks')]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Album $album = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Album $sourceAlbum = null;

    /**
     * @var Collection<int, Artist>
     */
    #[ORM\ManyToMany(targetEntity: Artist::class, inversedBy: 'tracks')]
    private Collection $artists;

    /**
     * @var Collection<int, Genre>
     */
    #[ORM\ManyToMany(targetEntity: Genre::class, inversedBy: 'tracks')]
    private Collection $genres;

    // When the genre was last looked for (TrackGenre): a track iTunes doesn't know stays without
    // genre, and isn't looked for again at each repair.
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $genreSearchedAt = null;

    // How loud the track sounds, in LUFS (LoudnessMeter); null until it's measured.
    #[ORM\Column(nullable: true)]
    private ?float $loudness = null;

    // From 0 (calm) to 100 (MoodMeter); null until it's measured.
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $energy = null;

    // Beats per minute; null until it's measured, or when no beat stands out.
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $tempo = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $addedBy = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    // Passing through: brought by the radio to be listened to, not in the library (LibraryFilter).
    #[ORM\Column(options: ['default' => false])]
    private bool $passing = false;

    // Passing through: its audio file is deleted that day. Null once it is; the rest stays, so that
    // its listens still count if it comes back.
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $fileUntil = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->artists = new ArrayCollection();
        $this->genres = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getOriginalTitle(): ?string
    {
        return $this->originalTitle;
    }

    public function setOriginalTitle(?string $originalTitle): static
    {
        $this->originalTitle = $originalTitle;

        return $this;
    }

    public function getDuration(): ?int
    {
        return $this->duration;
    }

    public function setDuration(int $duration): static
    {
        $this->duration = $duration;

        return $this;
    }

    public function getLoudness(): ?float
    {
        return $this->loudness;
    }

    public function setLoudness(?float $loudness): static
    {
        $this->loudness = $loudness;

        return $this;
    }

    public function getEnergy(): ?int
    {
        return $this->energy;
    }

    public function getTempo(): ?int
    {
        return $this->tempo;
    }

    public function setMood(?Mood $mood): static
    {
        $this->energy = $mood?->energy;
        $this->tempo = $mood?->tempo;

        return $this;
    }

    public function getWaveform(): ?string
    {
        return $this->waveform;
    }

    public function setWaveform(?string $waveform): static
    {
        $this->waveform = $waveform;

        return $this;
    }

    public function getFileName(): ?string
    {
        return $this->fileName;
    }

    public function setFileName(string $fileName): static
    {
        $this->fileName = $fileName;

        return $this;
    }

    public function getSourceUrl(): ?string
    {
        return $this->sourceUrl;
    }

    public function setSourceUrl(string $sourceUrl): static
    {
        $this->sourceUrl = $sourceUrl;

        return $this;
    }

    public function getCover(): ?string
    {
        return $this->cover;
    }

    public function setCover(?string $cover): static
    {
        $this->cover = $cover;

        return $this;
    }

    public function getTrackNumber(): ?int
    {
        return $this->trackNumber;
    }

    public function setTrackNumber(?int $trackNumber): static
    {
        $this->trackNumber = $trackNumber;

        return $this;
    }

    public function getAlbum(): ?Album
    {
        return $this->album;
    }

    public function setAlbum(?Album $album): static
    {
        $this->album = $album;

        return $this;
    }

    public function getSourceAlbum(): ?Album
    {
        return $this->sourceAlbum;
    }

    public function setSourceAlbum(?Album $sourceAlbum): static
    {
        $this->sourceAlbum = $sourceAlbum;

        return $this;
    }

    /**
     * @return Collection<int, Artist>
     */
    public function getArtists(): Collection
    {
        return $this->artists;
    }

    public function addArtist(Artist $artist): static
    {
        if (!$this->artists->contains($artist)) {
            $this->artists->add($artist);
        }

        return $this;
    }

    public function removeArtist(Artist $artist): static
    {
        $this->artists->removeElement($artist);

        return $this;
    }

    public function getGenreSearchedAt(): ?\DateTimeImmutable
    {
        return $this->genreSearchedAt;
    }

    public function setGenreSearchedAt(?\DateTimeImmutable $genreSearchedAt): static
    {
        $this->genreSearchedAt = $genreSearchedAt;

        return $this;
    }

    /**
     * @return Collection<int, Genre>
     */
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

    public function getAddedBy(): ?User
    {
        return $this->addedBy;
    }

    public function setAddedBy(?User $addedBy): static
    {
        $this->addedBy = $addedBy;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isPassing(): bool
    {
        return $this->passing;
    }

    public function getFileUntil(): ?\DateTimeImmutable
    {
        return $this->fileUntil;
    }

    // False: passing through, and its file is gone.
    public function isPlayable(): bool
    {
        return !$this->passing || null !== $this->fileUntil;
    }

    // Null: its file is gone.
    public function passThrough(?\DateTimeImmutable $fileUntil): static
    {
        $this->passing = true;
        $this->fileUntil = $fileUntil;

        return $this;
    }

    // From passing through to the library, as if $user had just imported it.
    public function keep(User $user): static
    {
        if ($this->passing) {
            $this->passing = false;
            $this->fileUntil = null;
            $this->addedBy = $user;
            $this->createdAt = new \DateTimeImmutable();
        }

        return $this;
    }
}
