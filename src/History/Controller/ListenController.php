<?php

namespace App\History\Controller;

use App\Account\Entity\User;
use App\History\Entity\Listen;
use App\History\Repository\ListenRepository;
use App\Library\Repository\TrackRepository;
use App\Playback\Outside\OutsideTracks;
use Doctrine\ORM\EntityManagerInterface;
use App\Library\Passing\WithPassingTracks;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class ListenController extends AbstractController
{
    // Every hundred hours of listening, a cloud of butterflies (butterflies_controller.js).
    private const MILESTONE_HOURS = 100;
    // A listen sent again, its first answer lost on the way: the same one.
    private const SAME_LISTEN_SECONDS = 20;

    #[WithPassingTracks]
    #[Route('/listens', name: 'app_listen_record', methods: ['POST'])]
    public function record(Request $request, #[CurrentUser] User $user, TrackRepository $trackRepository, ListenRepository $listenRepository, EntityManagerInterface $em): Response
    {
        $data = $request->toArray();

        if (!$this->isCsrfTokenValid('listen_record', $data['_token'] ?? '')) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $track = $trackRepository->find((int) ($data['track'] ?? 0));

        if (null === $track) {
            throw $this->createNotFoundException();
        }

        // Made without a network, and sent once it is back (assets/offline/listens.js).
        $at = $this->listenedAt((int) ($data['at'] ?? 0));

        if ($at && $listenRepository->existsAround($user, $track, $at, self::SAME_LISTEN_SECONDS)) {
            return new Response(null, 204);
        }

        $listen = new Listen($at);

        $listen->setUser($user);
        $listen->setTrack($track);

        $em->persist($listen);
        $em->flush();

        // This listen crosses a new hundred hours (time counted as on « Mes écoutes »): the player
        // is told, once, and celebrates.
        $hours = intdiv($listenRepository->listenedSeconds(null, $user), 3600);
        $milestone = intdiv($hours, self::MILESTONE_HOURS) * self::MILESTONE_HOURS;

        if ($milestone > $user->getListeningMilestone()) {
            $user->setListeningMilestone($milestone);
            $em->flush();

            return $this->json(['milestone' => $milestone]);
        }

        return new Response(null, 204);
    }

    // Null: now, also for a device whose clock is ahead.
    private function listenedAt(int $seconds): ?\DateTimeImmutable
    {
        $now = new \DateTimeImmutable();

        return $seconds > 0 && $seconds < $now->getTimestamp() ? $now->setTimestamp($seconds) : null;
    }

    // A track from outside the library, listened to in full or skipped at once: whether it stays,
    // and whether it is offered again (OutsideTracks).
    #[WithPassingTracks]
    #[Route('/listens/outside', name: 'app_listen_outside', methods: ['POST'])]
    public function outside(Request $request, #[CurrentUser] User $user, TrackRepository $trackRepository, OutsideTracks $outsideTracks): Response
    {
        $data = $request->toArray();

        if (!$this->isCsrfTokenValid('listen_record', $data['_token'] ?? '')) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $track = $trackRepository->find((int) ($data['track'] ?? 0));

        if (null === $track) {
            throw $this->createNotFoundException();
        }

        return $this->json(['kept' => $outsideTracks->heard($user, $track, (bool) ($data['inFull'] ?? false))]);
    }
}
