<?php

namespace App\Playlist\Controller;

use App\Account\Entity\User;
use App\Library\Repository\FavoriteTrackRepository;
use App\Library\Repository\TrackRepository;
use App\Playlist\Entity\Playlist;
use App\Playlist\Entity\PlaylistTrack;
use App\Playlist\Mix\Mixes;
use App\Playlist\Form\PlaylistType;
use App\Playlist\Repository\PlaylistRepository;
use App\Playlist\Smart\Preset;
use App\Playlist\Smart\SmartTracks;
use Doctrine\ORM\EntityManagerInterface;
use App\Library\Passing\WithPassingTracks;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class PlaylistController extends AbstractController
{
    #[Route('/playlists', name: 'app_playlists')]
    public function index(Request $request, EntityManagerInterface $em, PlaylistRepository $playlistRepository, Mixes $mixes, SmartTracks $smartTracks, #[CurrentUser] User $user): Response
    {
        $playlist = new Playlist($user);
        $form = $this->createForm(PlaylistType::class, $playlist);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($playlist);
            $em->flush();

            return $this->redirectToRoute('app_playlists');
        }

        return $this->render('playlist/index.html.twig', [
            'form' => $form,
            'playlists' => $playlistRepository->findBy([], ['updatedAt' => 'DESC']),
            'smartPlaylists' => $smartTracks->cards($user),
            'smartPresets' => Preset::cases(),
            // The « 100 % » of the artists and genres the account listens to most (not saved, not shared).
            'artistMixes' => $mixes->forUser($user, Mixes::ARTIST, 12),
            'genreMixes' => $mixes->forUser($user, Mixes::GENRE, 12),
            'hiddenMixes' => [...$mixes->forUser($user, Mixes::ARTIST, 100, hidden: true), ...$mixes->forUser($user, Mixes::GENRE, 100, hidden: true)],
        ]);
    }

    // The player's queue saved as a playlist, in its order (player_controller.js). A track queued
    // twice is there once: a playlist has no doubles.
    #[WithPassingTracks]
    #[Route('/playlists/from-queue', name: 'app_playlist_from_queue', methods: ['POST'])]
    public function fromQueue(Request $request, EntityManagerInterface $em, TrackRepository $trackRepository, #[CurrentUser] User $user): Response
    {
        $data = $request->toArray();

        if (!$this->isCsrfTokenValid('playlist_from_queue', $data['_token'] ?? '')) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $name = trim((string) ($data['name'] ?? ''));

        if ('' === $name || mb_strlen($name) > 50) {
            return $this->json(['error' => 'Donne-lui un nom, de 50 caractères au plus.'], 422);
        }

        // As many as the player keeps (Playback\PlaybackStateController).
        $ids = array_slice(array_values(array_unique(array_map(intval(...), (array) ($data['tracks'] ?? [])))), 0, 500);
        $tracks = $trackRepository->findByIdsInOrder($ids);

        if (!$tracks) {
            return $this->json(['error' => 'La file d\'attente est vide.'], 422);
        }

        $playlist = (new Playlist($user))->setName($name);
        $em->persist($playlist);

        // A playlist shows its highest position first (the last track added): the queue starts there.
        foreach (array_reverse($tracks) as $i => $track) {
            $em->persist((new PlaylistTrack($user))->setPlaylist($playlist)->setTrack($track)->setPosition($i + 1));
        }

        $em->flush();

        return $this->json(['url' => $this->generateUrl('app_playlist_show', ['id' => $playlist->getId()])], 201);
    }

    #[Route('/playlists/{id}', name: 'app_playlist_show', requirements: ['id' => '[0-9]+'])]
    public function show(Playlist $playlist, FavoriteTrackRepository $favoriteTrackRepository, #[CurrentUser] User $user): Response
    {
        return $this->render('playlist/show.html.twig', [
            'playlist' => $playlist,
            'favoriteIds' => $favoriteTrackRepository->findTrackIds($user),
        ]);
    }

    #[Route('/playlists/{id}/edit', name: 'app_playlist_edit', requirements: ['id' => '[0-9]+'])]
    public function edit(Request $request, EntityManagerInterface $em, #[CurrentUser] User $user, Playlist $playlist): Response
    {
        $owner = $playlist->getCreatedBy();

        if ($owner !== $user) {
            throw $this->createAccessDeniedException('Accès interdit');
        }

        $form = $this->createForm(PlaylistType::class, $playlist);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $playlist->setUpdatedAt(new \DateTimeImmutable);

            $em->flush();

            $this->addFlash('success', 'Playlist '.$playlist->getName().' modifiée');

            return $this->redirectToRoute('app_playlist_show', ['id' => $playlist->getId()]);
        }

        return $this->render('playlist/edit.html.twig', [
            'form' => $form,
            'playlist' => $playlist,
        ]);
    }

    #[Route('/playlists/{id}/delete', name: 'app_playlist_delete', requirements: ['id' => '[0-9]+'], methods: ['POST'])]
    public function delete(Request $request, EntityManagerInterface $em, Playlist $playlist, #[CurrentUser] User $user): Response
    {
        if (!$this->isCsrfTokenValid('playlist_delete', $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $owner = $playlist->getCreatedBy();

        if ($owner !== $user) {
            throw $this->createAccessDeniedException('Accès interdit');
        }

        $em->remove($playlist);
        $em->flush();

        $this->addFlash('success', 'Playlist supprimée');

        return $this->redirectToRoute('app_playlists');
    }
}
