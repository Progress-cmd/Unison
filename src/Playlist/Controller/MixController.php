<?php

namespace App\Playlist\Controller;

use App\Account\Entity\User;
use App\Library\Entity\Artist;
use App\Library\Repository\FavoriteTrackRepository;
use App\Library\Repository\TrackRepository;
use App\Playback\Service\ListQueue;
use App\Playback\Service\QueueItems;
use App\Playlist\Mix\ArtistMixes;
use App\Shared\Pagination\ListPage;
use Doctrine\ORM\Tools\Pagination\Window;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

// « 100 % Gorillaz »: every track of an artist, as a playlist nobody has to keep up (ArtistMixes).
final class MixController extends AbstractController
{
    #[Route('/mixes/artist/{id}', name: 'app_mix_artist', requirements: ['id' => '[0-9]+'], methods: ['GET'])]
    public function show(Request $request, Artist $artist, #[CurrentUser] User $user, ArtistMixes $artistMixes, TrackRepository $trackRepository, FavoriteTrackRepository $favoriteTrackRepository, ListQueue $listQueue): Response
    {
        // Playing a track: the whole list as a queue (JSON for the player).
        $queue = $listQueue->response($request, fn (Window $window) => $trackRepository->paginateByArtist($artist, $window)->getItems());

        if ($queue) {
            return $queue;
        }

        $page = $trackRepository->paginateByArtist($artist, ListPage::window($request));

        if (!$artistMixes->hasMix($page->getTotalCount())) {
            throw $this->createNotFoundException(sprintf('Pas de « 100 %% » sous %d titres.', ArtistMixes::MIN_TRACKS));
        }

        // The next 50, while scrolling: the rows alone.
        return $this->render(ListPage::isNextRows($request) ? 'library/_track_rows.html.twig' : 'playlist/mix.html.twig', [
            'artist' => $artist,
            'page' => $page,
            'favoriteIds' => $favoriteTrackRepository->findTrackIds($user),
            'seconds' => $trackRepository->durationByArtist($artist),
        ]);
    }

    // « Lecture aléatoire »: every track of the artist, mixed, for the player.
    #[Route('/mixes/artist/{id}/play', name: 'app_mix_artist_play', requirements: ['id' => '[0-9]+'], methods: ['GET'])]
    public function play(Artist $artist, TrackRepository $trackRepository, QueueItems $queueItems): Response
    {
        $tracks = $trackRepository->paginateByArtist($artist, new Window(0, 500))->getItems();
        shuffle($tracks);

        return $this->json($queueItems->fromTracks($tracks));
    }
}
