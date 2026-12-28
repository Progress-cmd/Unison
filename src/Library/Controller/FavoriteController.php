<?php

namespace App\Library\Controller;

use App\Account\Entity\User;
use App\Library\Entity\FavoriteTrack;
use App\Library\Repository\FavoriteTrackRepository;
use App\Library\Repository\TrackRepository;
use App\Playback\Service\ListQueue;
use App\Shared\Pagination\ListPage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Window;
use App\Library\Passing\WithPassingTracks;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\UX\Turbo\TurboBundle;

final class FavoriteController extends AbstractController
{
    #[Route('/library/favorites', name: 'app_favorites')]
    public function index(Request $request, #[CurrentUser] User $user, TrackRepository $trackRepository, FavoriteTrackRepository $favoriteTrackRepository, ListQueue $listQueue): Response
    {
        // Playing a track: the whole list as a queue (JSON for the player).
        $queue = $listQueue->response($request, fn (Window $window) => $trackRepository->paginateFavorites($user, $window)->getItems());

        if ($queue) {
            return $queue;
        }

        $page = $trackRepository->paginateFavorites($user, ListPage::window($request));

        // The next 50, while scrolling: the rows alone.
        return $this->render(ListPage::isNextRows($request) ? 'library/_track_rows.html.twig' : 'library/favorites.html.twig', [
            'page' => $page,
            'favoriteIds' => $favoriteTrackRepository->findTrackIds($user),
            'summary' => $favoriteTrackRepository->summary($user),
        ]);
    }

    #[WithPassingTracks]
    #[Route('/favorites/toggle', name: 'app_favorite_toggle', methods: ['POST'])]
    public function toggle(Request $request, #[CurrentUser] User $user, TrackRepository $trackRepository, FavoriteTrackRepository $favoriteTrackRepository, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('favorite_toggle', $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $trackId = $request->request->getInt('track');

        $track = $trackRepository->find($trackId);

        if (null === $track) {
            throw $this->createNotFoundException();
        }

        $favoriteTrack = $favoriteTrackRepository->findOneBy(['track' => $track, 'user' => $user]);

        if (null === $favoriteTrack) {
            $favoriteTrack = new FavoriteTrack($user, $track);

            $em->persist($favoriteTrack);
        } else {
            $em->remove($favoriteTrack);
        }

        $em->flush();

        // From the page (Turbo): only the hearts of this track change, the page stays where it is.
        // Reloading it would lose the rows loaded while scrolling.
        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('library/favorite_toggle.stream.html.twig', [
                'track' => $track,
                'isFavorite' => $em->contains($favoriteTrack),
                // For the summary at the top of the favourites page, when the heart is clicked there.
                'summary' => $favoriteTrackRepository->summary($user),
            ]);
        }

        return $this->redirect($request->headers->get('referer') ?? $this->generateUrl('app_home'));
    }

    #[WithPassingTracks]
    #[Route('/favorites/state', name: 'app_favorite_state', methods: ['GET'])]
    public function state(#[CurrentUser] User $user, Request $request, TrackRepository $trackRepository, FavoriteTrackRepository $favoriteTrackRepository): Response
    {
        $trackId = $request->query->getInt('track');

        $isFavorite = null !== $favoriteTrackRepository->findOneBy(['track' => $trackId, 'user' => $user]);

        return $this->json([
            'favorite' => $isFavorite,
            // False once kept, from a favourite or a playlist: the player drops its mark.
            'outside' => $trackRepository->find($trackId)?->isPassing() ?? false,
        ]);
    }
}
