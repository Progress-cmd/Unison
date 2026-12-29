<?php

namespace App\Playback\Controller;

use App\Account\Entity\User;
use App\Library\Repository\TrackRepository;
use App\Playback\Entity\PlaybackState;
use App\Playback\Repository\PlaybackStateRepository;
use App\Playback\Service\QueueItems;
use App\Playback\Station\Station;
use Doctrine\ORM\EntityManagerInterface;
use App\Library\Passing\WithPassingTracks;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class PlaybackStateController extends AbstractController
{
    // Of a longer queue: the tracks around the one playing, a few before it for « previous ».
    private const MAX = 500;
    private const BEFORE = 50;

    #[WithPassingTracks]
    #[Route('/playback/state', name: 'app_playback_state_load', methods: ['GET'])]
    public function load(#[CurrentUser] User $user, PlaybackStateRepository $playbackStateRepository, TrackRepository $trackRepository, QueueItems $queueItems): Response
    {
        $state = $playbackStateRepository->findOneBy(['user' => $user]);

        if (null === $state) {
            return new Response(null, 204);
        }

        $queue = $trackRepository->findByIdsInOrder($state->getQueue());

        if (!$queue) {
            return new Response(null, 204);
        }

        $currentIndex = $state->getCurrentIndex();
        if ($currentIndex >= count($queue)) {
            $currentIndex = 0;
        }

        $radio = $state->getRadio() ? $trackRepository->find($state->getRadio()) : null;

        return $this->json([
            'queue' => $queueItems->fromTracks($queue),
            'sourceQueue' => $queueItems->fromTracks($trackRepository->findByIdsInOrder($state->getSourceQueue())),
            'currentIndex' => $currentIndex,
            'position' => $state->getPosition(),
            'shuffle' => $state->isShuffle(),
            'repeatMode' => $state->getRepeatMode(),
            // Its title too, shown above the queue. Deleted since: an ordinary queue again.
            'radio' => $radio ? ['id' => $radio->getId(), 'title' => $radio->getTitle()] : null,
            'station' => $state->getStation()?->origin(),
        ]);
    }

    #[WithPassingTracks]
    #[Route('/playback/state', name: 'app_playback_state_save', methods: ['POST'])]
    public function save(Request $request, #[CurrentUser] User $user, PlaybackStateRepository $playbackStateRepository, EntityManagerInterface $em): Response
    {
        $data = $request->toArray();

        if (!$this->isCsrfTokenValid('playback_state', $data['_token'] ?? '')) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $queue = $this->cleanIds($data['queue'] ?? []);
        $sourceQueue = $this->cleanIds($data['sourceQueue'] ?? []);

        $currentIndex = (int) ($data['currentIndex'] ?? 0);
        if ($currentIndex < 0 || $currentIndex >= count($queue)) {
            $currentIndex = 0;
        }

        if (count($queue) > self::MAX) {
            $first = min(max(0, $currentIndex - self::BEFORE), count($queue) - self::MAX);
            $queue = array_slice($queue, $first, self::MAX);
            $currentIndex -= $first;
        }

        // The same tracks in both orders, the one playing among them.
        $sourceQueue = array_slice(array_values(array_intersect($sourceQueue, $queue)), 0, self::MAX);

        $position = max(0, (int) ($data['position'] ?? 0));
        $shuffle = (bool) ($data['shuffle'] ?? false);

        $repeatMode = $data['repeatMode'] ?? 'off';
        if (!in_array($repeatMode, ['off', 'all', 'one'], true)) {
            $repeatMode = 'off';
        }

        $state = $playbackStateRepository->findOneBy(['user' => $user]);

        if (null === $state) {
            $state = new PlaybackState($user);
            $em->persist($state);
        }

        $state->update($queue, $sourceQueue, $currentIndex, $position, $shuffle, $repeatMode, ((int) ($data['radio'] ?? 0)) ?: null, Station::tryFrom((string) ($data['station'] ?? '')));
        $em->flush();

        return new Response(null, 204);
    }

    private function cleanIds(mixed $ids): array
    {
        $ids = array_map(intval(...), (array) $ids);

        return array_values(array_filter($ids, fn (int $id) => $id > 0));
    }
}
