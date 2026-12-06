<?php

namespace App\Library\Controller;

use App\Account\Entity\User;
use App\Library\Repository\FavoriteTrackRepository;
use App\Library\Repository\GenreRepository;
use App\Library\Repository\TrackRepository;
use App\Playback\Service\ListQueue;
use App\Shared\Pagination\ListPage;
use Doctrine\ORM\Tools\Pagination\Window;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class LibraryController extends AbstractController
{
    #[Route('/library', name: 'app_library')]
    public function index(Request $request, FavoriteTrackRepository $favoriteTrackRepository, #[CurrentUser] User $user, TrackRepository $trackRepository, GenreRepository $genreRepository, ListQueue $listQueue): Response
    {
        // ?genre=12: only the tracks of that genre (an unknown one shows them all).
        $genre = $request->query->has('genre') ? $genreRepository->find($request->query->getInt('genre')) : null;

        // Playing a track: the whole list as a queue (JSON for the player).
        $queue = $listQueue->response($request, fn (Window $window) => $trackRepository->paginateLatest($window, $genre)->getItems());

        if ($queue) {
            return $queue;
        }

        $page = $trackRepository->paginateLatest(ListPage::window($request), $genre);
        $parameters = [
            'page' => $page,
            'favoriteIds' => $favoriteTrackRepository->findTrackIds($user),
            // The genre stays in the address of the next rows and of the queue.
            'nextParams' => $genre ? ['genre' => $genre->getId()] : [],
        ];

        // The next 50, while scrolling: the rows alone.
        if (ListPage::isNextRows($request)) {
            return $this->render('library/_track_rows.html.twig', $parameters);
        }

        return $this->render('library/index.html.twig', $parameters + [
            'genres' => $genreRepository->findWithCounts(),
            'genre' => $genre,
        ]);
    }
}
