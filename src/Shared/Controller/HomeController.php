<?php

namespace App\Shared\Controller;

use App\Account\Entity\User;
use App\Library\Repository\FavoriteTrackRepository;
use App\Library\Repository\AlbumRepository;
use App\Library\Repository\ArtistRepository;
use App\Library\Repository\TrackRepository;
use App\Playback\Station\Stations;
use App\Playlist\Repository\PlaylistRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home')]
    public function index(PlaylistRepository $playlistRepository, #[CurrentUser] User $user, FavoriteTrackRepository $favoriteTrackRepository, TrackRepository $trackRepository, AlbumRepository $albumRepository, ArtistRepository $artistRepository, Stations $stations): Response
    {
        $tiles = $stations->tiles($user);

        return $this->render('shared/home.html.twig', [
            'recentPlaylists' => $playlistRepository->findBy(['createdBy' => $user], ['updatedAt' => 'DESC'], 4),
            'favoriteIds' => $favoriteTrackRepository->findTrackIds($user),
            'tracks' => $trackRepository->findFavorites($user, 5),
            'recentAlbums' => $albumRepository->findAllAlbum(6),
            'tiles' => $tiles,
            // Only without any tile.
            'discoverTracks' => $tiles ? [] : $trackRepository->findRandom(8),
            'topArtists' => $topArtists = $artistRepository->findTop(6),
            'trackCounts' => $artistRepository->countTracks($topArtists),
        ]);
    }
}
