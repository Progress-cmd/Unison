<?php

namespace App\Playlist\Controller;

use App\Account\Entity\User;
use App\Library\Entity\Artist;
use App\Library\Entity\Genre;
use App\Library\Entity\Track;
use App\Library\Repository\FavoriteTrackRepository;
use App\Library\Repository\TrackRepository;
use App\Playback\Service\ListQueue;
use App\Playback\Service\QueueItems;
use App\Playlist\Mix\Mixes;
use App\Playlist\Repository\MixExclusionRepository;
use App\Shared\Pagination\ListPage;
use Doctrine\ORM\Tools\Pagination\Window;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

// « 100 % Gorillaz », « 100 % Électronique »: every track of an artist or of a genre, as a playlist
// nobody has to keep up (Mixes). Each account can still take tracks out of one, or hide it
// (MixExclusion): only for itself.
#[Route('/mixes/{kind}/{id}', requirements: ['kind' => 'artist|genre', 'id' => '[0-9]+'])]
final class MixController extends AbstractController
{
    public function __construct(
        private readonly Mixes $mixes,
        private readonly TrackRepository $trackRepository,
        private readonly MixExclusionRepository $exclusions,
    ) {}

    #[Route('', name: 'app_mix', methods: ['GET'])]
    public function show(Request $request, string $kind, int $id, #[CurrentUser] User $user, FavoriteTrackRepository $favoriteTrackRepository, ListQueue $listQueue): Response
    {
        $subject = $this->subject($kind, $id);
        $removed = $this->exclusions->removedTracks($user, $kind, $id);
        $removedIds = array_map(fn (Track $track) => $track->getId(), $removed);

        // Playing a track: the whole list as a queue (JSON for the player).
        $queue = $listQueue->response($request, fn (Window $window) => $this->trackRepository->paginateMix($subject, $window, $removedIds)->getItems());

        if ($queue) {
            return $queue;
        }

        $page = $this->trackRepository->paginateMix($subject, ListPage::window($request), $removedIds);

        // Counted with the removed tracks: taking tracks out never makes the page disappear.
        if (!$this->mixes->hasMix($page->getTotalCount() + count($removed))) {
            throw $this->createNotFoundException(sprintf('Pas de « 100 %% » sous %d titres.', Mixes::MIN_TRACKS));
        }

        $parameters = [
            'kind' => $kind,
            'subject' => $subject,
            'page' => $page,
            'favoriteIds' => $favoriteTrackRepository->findTrackIds($user),
            // Each row gets its « Retirer de ce 100 % » button (library/_track.html.twig).
            'mixRemove' => true,
        ];

        // The next 50, while scrolling: the rows alone.
        if (ListPage::isNextRows($request)) {
            return $this->render('library/_track_rows.html.twig', $parameters);
        }

        return $this->render('playlist/mix.html.twig', $parameters + [
            'covers' => $subject instanceof Artist ? [] : $this->mixes->coversOf($subject),
            'seconds' => $this->trackRepository->durationOfMix($subject, $removedIds),
            'removed' => $removed,
            'hidden' => $this->exclusions->isHidden($user, $kind, $id),
        ]);
    }

    // « Lecture aléatoire »: every track of the mix (but those removed), mixed, for the player.
    #[Route('/play', name: 'app_mix_play', methods: ['GET'])]
    public function play(string $kind, int $id, #[CurrentUser] User $user, QueueItems $queueItems): Response
    {
        $subject = $this->subject($kind, $id);
        $removedIds = array_map(fn (Track $track) => $track->getId(), $this->exclusions->removedTracks($user, $kind, $id));
        $tracks = $this->trackRepository->paginateMix($subject, new Window(0, 500), $removedIds)->getItems();
        shuffle($tracks);

        return $this->json($queueItems->fromTracks($tracks));
    }

    // Out of the « 100 % » rows of the Playlists tab (its page stays, to show it again).
    #[Route('/hide', name: 'app_mix_hide', methods: ['POST'])]
    public function hide(Request $request, string $kind, int $id, #[CurrentUser] User $user): Response
    {
        $subject = $this->subject($kind, $id);
        $this->checkToken($request);
        $this->exclusions->setHidden($user, $kind, $id, true);
        $this->addFlash('success', sprintf('« 100 %% %s » masqué. Il reste dans « Masqués », sous les 100 %%.', $subject->getName()));

        return $this->redirectToRoute('app_playlists');
    }

    #[Route('/show', name: 'app_mix_unhide', methods: ['POST'])]
    public function unhide(Request $request, string $kind, int $id, #[CurrentUser] User $user): Response
    {
        $subject = $this->subject($kind, $id);
        $this->checkToken($request);
        $this->exclusions->setHidden($user, $kind, $id, false);
        $this->addFlash('success', sprintf('« 100 %% %s » est de retour.', $subject->getName()));

        return $this->back($request, $kind, $id);
    }

    #[Route('/tracks/remove', name: 'app_mix_remove_track', methods: ['POST'])]
    public function removeTrack(Request $request, string $kind, int $id, #[CurrentUser] User $user): Response
    {
        $subject = $this->subject($kind, $id);
        $this->checkToken($request);
        $track = $this->trackRepository->find($request->request->getInt('track')) ?? throw $this->createNotFoundException();
        $this->exclusions->removeTrack($user, $kind, $id, $track);
        $this->addFlash('success', sprintf('« %s » retiré de 100 %% %s.', $track->getTitle(), $subject->getName()));

        return $this->redirectToRoute('app_mix', ['kind' => $kind, 'id' => $id]);
    }

    // One track back (« track »), or all of them.
    #[Route('/tracks/restore', name: 'app_mix_restore_tracks', methods: ['POST'])]
    public function restoreTracks(Request $request, string $kind, int $id, #[CurrentUser] User $user): Response
    {
        $this->subject($kind, $id);
        $this->checkToken($request);
        $track = $request->request->has('track') ? $this->trackRepository->find($request->request->getInt('track')) : null;
        $this->exclusions->restoreTracks($user, $kind, $id, $track);

        return $this->redirectToRoute('app_mix', ['kind' => $kind, 'id' => $id]);
    }

    private function subject(string $kind, int $id): Artist|Genre
    {
        return $this->mixes->subject($kind, $id) ?? throw $this->createNotFoundException();
    }

    // Back to the Playlists tab when shown again from there, to the mix's page otherwise.
    private function back(Request $request, string $kind, int $id): Response
    {
        return 'playlists' === $request->request->getString('back')
            ? $this->redirectToRoute('app_playlists')
            : $this->redirectToRoute('app_mix', ['kind' => $kind, 'id' => $id]);
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('mix', $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }
    }
}
