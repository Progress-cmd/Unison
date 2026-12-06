<?php

namespace App\Playlist\Controller;

use App\Account\Entity\User;
use App\Library\Entity\Artist;
use App\Library\Repository\FavoriteTrackRepository;
use App\Library\Repository\TrackRepository;
use App\Playback\Service\ListQueue;
use App\Playback\Service\QueueItems;
use App\Playlist\Mix\Mixes;
use App\Shared\Pagination\ListPage;
use Doctrine\ORM\Tools\Pagination\Window;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

// « 100 % Gorillaz », « 100 % Électronique »: every track of an artist or of a genre, as a playlist
// nobody has to keep up (Mixes).
#[Route('/mixes/{kind}/{id}', requirements: ['kind' => 'artist|genre', 'id' => '[0-9]+'])]
final class MixController extends AbstractController
{
    public function __construct(
        private readonly Mixes $mixes,
        private readonly TrackRepository $trackRepository,
    ) {}

    #[Route('', name: 'app_mix', methods: ['GET'])]
    public function show(Request $request, string $kind, int $id, #[CurrentUser] User $user, FavoriteTrackRepository $favoriteTrackRepository, ListQueue $listQueue): Response
    {
        $subject = $this->mixes->subject($kind, $id) ?? throw $this->createNotFoundException();

        // Playing a track: the whole list as a queue (JSON for the player).
        $queue = $listQueue->response($request, fn (Window $window) => $this->trackRepository->paginateMix($subject, $window)->getItems());

        if ($queue) {
            return $queue;
        }

        $page = $this->trackRepository->paginateMix($subject, ListPage::window($request));

        if (!$this->mixes->hasMix($page->getTotalCount())) {
            throw $this->createNotFoundException(sprintf('Pas de « 100 %% » sous %d titres.', Mixes::MIN_TRACKS));
        }

        // The next 50, while scrolling: the rows alone.
        return $this->render(ListPage::isNextRows($request) ? 'library/_track_rows.html.twig' : 'playlist/mix.html.twig', [
            'kind' => $kind,
            'subject' => $subject,
            'covers' => $subject instanceof Artist ? [] : $this->mixes->coversOf($subject),
            'page' => $page,
            'favoriteIds' => $favoriteTrackRepository->findTrackIds($user),
            'seconds' => $this->trackRepository->durationOfMix($subject),
        ]);
    }

    // « Lecture aléatoire »: every track of the mix, mixed, for the player.
    #[Route('/play', name: 'app_mix_play', methods: ['GET'])]
    public function play(string $kind, int $id, QueueItems $queueItems): Response
    {
        $subject = $this->mixes->subject($kind, $id) ?? throw $this->createNotFoundException();
        $tracks = $this->trackRepository->paginateMix($subject, new Window(0, 500))->getItems();
        shuffle($tracks);

        return $this->json($queueItems->fromTracks($tracks));
    }
}
