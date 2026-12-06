<?php

namespace App\Library\Controller;

use App\Account\Entity\User;
use App\Library\Entity\Genre;
use App\Library\Repository\ArtistRepository;
use App\Library\Repository\FavoriteTrackRepository;
use App\Library\Repository\GenreRepository;
use App\Library\Repository\TrackRepository;
use App\Playback\Service\ListQueue;
use App\Playback\Service\QueueItems;
use App\Shared\Pagination\ListPage;
use Doctrine\ORM\Tools\Pagination\Window;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

// The Genres tab of the library: the genres of the tracks (from iTunes), then each one with its
// artists and its tracks.
final class GenreController extends AbstractController
{
    #[Route('/library/genres', name: 'app_genres', methods: ['GET'])]
    public function index(GenreRepository $genreRepository): Response
    {
        $genres = $genreRepository->findWithCounts();

        return $this->render('library/genres.html.twig', [
            'genres' => $genres,
            'covers' => $genreRepository->covers(array_map(fn (array $row) => $row['genre']->getId(), $genres)),
        ]);
    }

    #[Route('/genres/{id}', name: 'app_genres_show', requirements: ['id' => '[0-9]+'], methods: ['GET'])]
    public function show(Request $request, Genre $genre, #[CurrentUser] User $user, GenreRepository $genreRepository, ArtistRepository $artistRepository, TrackRepository $trackRepository, FavoriteTrackRepository $favoriteTrackRepository, ListQueue $listQueue): Response
    {
        // Playing a track: the whole list as a queue (JSON for the player).
        $queue = $listQueue->response($request, fn (Window $window) => $trackRepository->paginateMix($genre, $window)->getItems());

        if ($queue) {
            return $queue;
        }

        $page = $trackRepository->paginateMix($genre, ListPage::window($request));
        $parameters = [
            'genre' => $genre,
            'page' => $page,
            'favoriteIds' => $favoriteTrackRepository->findTrackIds($user),
        ];

        // The next 50, while scrolling: the rows alone.
        if (ListPage::isNextRows($request)) {
            return $this->render('library/_track_rows.html.twig', $parameters);
        }

        $artists = $artistRepository->findByGenre($genre, 12);

        return $this->render('library/genre.html.twig', $parameters + [
            'covers' => $genreRepository->covers([$genre->getId()])[$genre->getId()] ?? [],
            'seconds' => $trackRepository->durationOfMix($genre),
            'artists' => array_column($artists, 0),
            'trackCounts' => array_column($artists, 'tracks', 'id'),
        ]);
    }

    // « Lecture aléatoire »: every track of the genre, mixed, for the player.
    #[Route('/genres/{id}/play', name: 'app_genres_play', requirements: ['id' => '[0-9]+'], methods: ['GET'])]
    public function play(Genre $genre, TrackRepository $trackRepository, QueueItems $queueItems): Response
    {
        $tracks = $trackRepository->paginateMix($genre, new Window(0, 500))->getItems();
        shuffle($tracks);

        return $this->json($queueItems->fromTracks($tracks));
    }
}
