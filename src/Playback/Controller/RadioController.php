<?php

namespace App\Playback\Controller;

use App\Account\Entity\User;
use App\Playback\Radio\Radio;
use App\Playback\Service\QueueItems;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class RadioController extends AbstractController
{
    // The player keeps 500 tracks at most (PlaybackStateController): enough not to repeat itself.
    private const MAX = 500;

    // The next tracks of a radio, or of a queue that goes on by itself (player_controller.js):
    // ?seeds=12,45, the tracks to look like; &queued=…, those already in the queue.
    #[Route('/radio', name: 'app_radio', methods: ['GET'])]
    public function __invoke(Request $request, Radio $radio, QueueItems $queueItems, #[CurrentUser] User $user): Response
    {
        $seeds = array_slice($this->ids($request, 'seeds'), 0, 5);

        return $this->json($seeds ? $queueItems->fromTracks($radio->tracks($user, $seeds, $this->ids($request, 'queued'))) : []);
    }

    /** @return list<int> */
    private function ids(Request $request, string $name): array
    {
        return array_slice(array_values(array_filter(array_map(intval(...), explode(',', $request->query->getString($name))))), -self::MAX);
    }
}
