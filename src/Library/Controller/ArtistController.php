<?php

namespace App\Library\Controller;

use App\Account\Entity\User;
use App\Library\Entity\Artist;
use App\Library\Repository\ArtistRepository;
use App\Library\Repository\FavoriteTrackRepository;
use App\Library\Repository\TrackRepository;
use App\Playback\Service\ListQueue;
use App\Shared\Pagination\ListPage;
use Doctrine\ORM\Tools\Pagination\Window;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class ArtistController extends AbstractController
{
    #[Route('/library/artists', name: 'app_artists')]
    public function index(Request $request, ArtistRepository $artistRepository): Response
    {
        $page = $artistRepository->paginateByName(ListPage::window($request));

        // The next 50, while scrolling: the cards alone.
        return $this->render(ListPage::isNextRows($request) ? 'library/_artist_rows.html.twig' : 'library/artists.html.twig', [
            'page' => $page,
            'trackCounts' => $artistRepository->countTracks($page),
        ]);
    }

    #[Route('/artists/{id}', name: 'app_artists_show', requirements: ['id' => '[0-9]+'])]
    public function show(Request $request, Artist $artist, #[CurrentUser] User $user, ArtistRepository $artistRepository, FavoriteTrackRepository $favoriteTrackRepository, TrackRepository $trackRepository, ListQueue $listQueue): Response
    {
        // Playing a track: the whole list as a queue (JSON for the player).
        $queue = $listQueue->response($request, fn (Window $window) => $trackRepository->paginateByArtist($artist, $window)->getItems());

        if ($queue) {
            return $queue;
        }

        $page = $trackRepository->paginateByArtist($artist, ListPage::window($request));

        // The next 50, while scrolling: the rows alone.
        return $this->render(ListPage::isNextRows($request) ? 'library/_track_rows.html.twig' : 'library/artist.html.twig', [
            'artist' => $artist,
            'page' => $page,
            'trackCount' => $page->getTotalCount(),
            'favoriteIds' => $favoriteTrackRepository->findTrackIds($user),
        ]);
    }
}
