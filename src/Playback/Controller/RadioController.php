<?php

namespace App\Playback\Controller;

use App\Account\Entity\User;
use App\Library\Entity\Track;
use App\Library\Passing\WithPassingTracks;
use App\Library\Repository\TrackRepository;
use App\Playback\Message\FindOutsideTracks;
use App\Playback\Outside\OutsideTracks;
use App\Playback\Radio\Radio;
use App\Playback\Service\QueueItems;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class RadioController extends AbstractController
{
    // The player keeps 500 tracks at most (PlaybackStateController): enough not to repeat itself.
    private const MAX = 500;
    // Few at a time: the tracks from outside the library take a minute or two to come the first
    // time, and only the next batch can have them.
    private const BATCH = 9;
    // Two of ours, then one from outside.
    private const OUTSIDE = 3;

    // The next tracks of a radio, or of a queue that goes on by itself (player_controller.js):
    // ?seeds=12,45, the tracks to look like; &queued=…, those already in the queue.
    #[WithPassingTracks]
    #[Route('/radio', name: 'app_radio', methods: ['GET'])]
    public function __invoke(Request $request, Radio $radio, OutsideTracks $outsideTracks, TrackRepository $trackRepository, QueueItems $queueItems, MessageBusInterface $bus, #[CurrentUser] User $user): Response
    {
        $seeds = array_slice($this->ids($request, 'seeds'), 0, 5);

        $queued = $this->ids($request, 'queued');
        $outside = $trackRepository->findByIdsInOrder($outsideTracks->pick($user, $seeds, $queued, intdiv(self::BATCH, self::OUTSIDE)));
        // More of ours when there aren't enough of the others.
        $ours = $seeds ? $radio->tracks($user, $seeds, $queued, self::BATCH - count($outside)) : [];

        if (!$ours && !$outside) {
            return $this->json([]);
        }

        // For the next batch.
        $taken = [...$queued, ...array_map(fn (Track $track) => $track->getId(), $outside)];

        if (count($outsideTracks->ready($user, $seeds, $taken)['new']) < OutsideTracks::STOCK) {
            $bus->dispatch(new FindOutsideTracks($user->getId(), $seeds, $taken));
        }

        return $this->json($queueItems->fromTracks($this->mix($ours, $outside)));
    }

    /**
     * @param list<Track> $ours
     * @param list<Track> $outside
     *
     * @return list<Track>
     */
    private function mix(array $ours, array $outside): array
    {
        $mixed = [];

        while ($ours || $outside) {
            array_push($mixed, ...array_splice($ours, 0, self::OUTSIDE - 1), ...array_splice($outside, 0, 1));
        }

        return $mixed;
    }

    /** @return list<int> */
    private function ids(Request $request, string $name): array
    {
        return array_slice(array_values(array_filter(array_map(intval(...), explode(',', $request->query->getString($name))))), -self::MAX);
    }
}
