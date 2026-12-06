<?php

namespace App\Library\Twig;

use App\Library\Repository\AlbumRepository;
use App\Library\Repository\ArtistRepository;
use App\Library\Repository\FavoriteTrackRepository;
use App\Library\Repository\GenreRepository;
use App\Library\Repository\TrackRepository;
use App\Playlist\Repository\PlaylistRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Attribute\AsTwigFunction;

// The size of the library: under its title, and on each of its tabs.
final class LibraryStatsExtension
{
    private ?array $stats = null;

    public function __construct(
        private readonly TrackRepository $tracks,
        private readonly ArtistRepository $artists,
        private readonly AlbumRepository $albums,
        private readonly PlaylistRepository $playlists,
        private readonly GenreRepository $genres,
        private readonly FavoriteTrackRepository $favorites,
        private readonly Security $security,
    ) {}

    // Counted once per page: the title and the tabs both ask.
    #[AsTwigFunction('library_stats')]
    public function libraryStats(): array
    {
        return $this->stats ??= [
            'tracks' => $this->tracks->count(),
            'artists' => $this->artists->count(),
            'albums' => $this->albums->count(),
            'playlists' => $this->playlists->count(),
            'genres' => $this->genres->countUsed(),
            // The favourites are the account's own.
            'favorites' => $this->favorites->count(['user' => $this->security->getUser()]),
        ];
    }
}
