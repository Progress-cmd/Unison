<?php

namespace App\Playlist\Controller;

use App\Account\Entity\User;
use App\Library\Repository\FavoriteTrackRepository;
use App\Library\Repository\TrackRepository;
use App\Playback\Service\QueueItems;
use App\Playlist\Entity\SmartPlaylist;
use App\Playlist\Form\SmartPlaylistType;
use App\Playlist\Smart\Dial;
use App\Playlist\Smart\Preset;
use App\Playlist\Smart\SmartSort;
use App\Playlist\Smart\SmartTracks;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

// The playlists that fill themselves (SmartPlaylist): each account has its own, and only sees those.
#[Route('/playlists/smart')]
final class SmartPlaylistController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SmartTracks $smartTracks,
        private readonly TrackRepository $trackRepository,
    ) {}

    #[Route('/new', name: 'app_smart_playlist_new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[CurrentUser] User $user): Response
    {
        $preset = Preset::tryFrom($request->query->getString('preset'));

        return $this->form($request, $preset?->playlist($user) ?? (new SmartPlaylist($user))->setSort(SmartSort::Random), $preset);
    }

    // The sliders of the player, in its mode « Ambiance ».
    #[Route('/mood', name: 'app_mood', methods: ['GET'])]
    public function mood(#[CurrentUser] User $user): Response
    {
        return $this->render('playback/_mood.html.twig', [
            'form' => $this->createForm(SmartPlaylistType::class, new SmartPlaylist($user)),
            'dials' => Dial::cases(),
        ]);
    }

    // What the form gives as it stands, saved or not: the player plays it, the form counts it.
    #[Route('/preview', name: 'app_smart_playlist_preview', methods: ['GET'])]
    public function preview(Request $request, #[CurrentUser] User $user, QueueItems $queueItems): Response
    {
        $playlist = (new SmartPlaylist($user))->setSort(SmartSort::Random);
        // Nothing is saved: a missing name doesn't matter, a rule that makes no sense is left out.
        $this->createForm(SmartPlaylistType::class, $playlist, ['method' => 'GET', 'csrf_protection' => false])->handleRequest($request);
        $list = $this->smartTracks->list($playlist, $request->query->getString('draw'));

        return $this->json([
            'tracks' => $queueItems->fromTracks($this->trackRepository->findByIdsInOrder($list->ids)),
            'matching' => $list->matching,
            'unmeasured' => $playlist->needsMeasures() ? $this->smartTracks->unmeasured() : 0,
        ]);
    }

    #[Route('/{id}', name: 'app_smart_playlist', requirements: ['id' => '[0-9]+'], methods: ['GET'])]
    public function show(int $id, #[CurrentUser] User $user, FavoriteTrackRepository $favoriteTrackRepository): Response
    {
        $playlist = $this->playlist($id, $user);
        $list = $this->smartTracks->list($playlist);

        return $this->render('playlist/smart.html.twig', [
            'playlist' => $playlist,
            'list' => $list,
            'unmeasured' => $playlist->needsMeasures() ? $this->smartTracks->unmeasured() : 0,
            // All at once: a track listened to may leave the list, and pages would shift.
            'tracks' => $this->trackRepository->findByIdsInOrder($list->ids),
            'favoriteIds' => $favoriteTrackRepository->findTrackIds($user),
        ]);
    }

    // « Lecture aléatoire », for the player.
    #[Route('/{id}/play', name: 'app_smart_playlist_play', requirements: ['id' => '[0-9]+'], methods: ['GET'])]
    public function play(int $id, #[CurrentUser] User $user, QueueItems $queueItems): Response
    {
        $tracks = $this->trackRepository->findByIdsInOrder($this->smartTracks->list($this->playlist($id, $user))->ids);
        shuffle($tracks);

        return $this->json($queueItems->fromTracks($tracks));
    }

    #[Route('/{id}/edit', name: 'app_smart_playlist_edit', requirements: ['id' => '[0-9]+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, int $id, #[CurrentUser] User $user): Response
    {
        return $this->form($request, $this->playlist($id, $user));
    }

    #[Route('/{id}/delete', name: 'app_smart_playlist_delete', requirements: ['id' => '[0-9]+'], methods: ['POST'])]
    public function delete(Request $request, int $id, #[CurrentUser] User $user): Response
    {
        $playlist = $this->playlist($id, $user);

        if (!$this->isCsrfTokenValid('playlist_delete', $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $this->em->remove($playlist);
        $this->em->flush();
        $this->addFlash('success', sprintf('« %s » supprimée. Les titres restent dans la bibliothèque.', $playlist->getName()));

        return $this->redirectToRoute('app_playlists');
    }

    private function form(Request $request, SmartPlaylist $playlist, ?Preset $preset = null): Response
    {
        $form = $this->createForm(SmartPlaylistType::class, $playlist);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->em->persist($playlist);
            $this->em->flush();

            return $this->redirectToRoute('app_smart_playlist', ['id' => $playlist->getId()]);
        }

        return $this->render('playlist/smart_form.html.twig', [
            'form' => $form,
            'playlist' => $playlist,
            'preset' => $preset,
            'presets' => Preset::cases(),
            'dials' => Dial::cases(),
        ]);
    }

    // Somebody else's doesn't exist, rather than being forbidden.
    private function playlist(int $id, User $user): SmartPlaylist
    {
        return $this->em->getRepository(SmartPlaylist::class)->findOneBy(['id' => $id, 'owner' => $user]) ?? throw $this->createNotFoundException();
    }
}
