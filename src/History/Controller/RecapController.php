<?php

namespace App\History\Controller;

use App\Account\Entity\User;
use App\History\Recap\YearRecap;
use App\Library\Repository\TrackRepository;
use App\Playback\Service\QueueItems;
use App\Library\Passing\WithPassingTracks;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

// The year recap: the account's year in music, as full-screen stories. Open from 1 December.
final class RecapController extends AbstractController
{
    // Every year, the open recaps and the one on its way (from « Mes écoutes »).
    #[WithPassingTracks]
    #[Route('/recap', name: 'app_recaps', methods: ['GET'])]
    public function index(#[CurrentUser] User $user, YearRecap $yearRecap): Response
    {
        return $this->render('history/recaps.html.twig', [
            'years' => $yearRecap->overview($user),
        ]);
    }

    #[WithPassingTracks]
    #[Route('/recap/{year}', name: 'app_recap', requirements: ['year' => '\d{4}'], methods: ['GET'])]
    public function show(int $year, #[CurrentUser] User $user, YearRecap $yearRecap): Response
    {
        if (!$yearRecap->isOpen($year)) {
            throw $this->createNotFoundException('Ce récap ouvre le 1er décembre.');
        }

        return $this->render('history/recap.html.twig', [
            'recap' => $yearRecap->build($user, $year),
            'minListens' => YearRecap::MIN_LISTENS,
        ]);
    }

    // « Écouter ton top » at the end: the year's 50 most listened tracks, for the player.
    #[WithPassingTracks]
    #[Route('/recap/{year}/top', name: 'app_recap_top', requirements: ['year' => '\d{4}'], methods: ['GET'])]
    public function top(int $year, #[CurrentUser] User $user, YearRecap $yearRecap, TrackRepository $trackRepository, QueueItems $queueItems): Response
    {
        if (!$yearRecap->isOpen($year)) {
            throw $this->createNotFoundException();
        }

        return $this->json($queueItems->fromTracks($trackRepository->findByIdsInOrder($yearRecap->topTrackIds($user, $year, 50))));
    }
}
