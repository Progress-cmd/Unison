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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class RadioController extends AbstractController
{
    public function __construct(
        private readonly OutsideTracks $outsideTracks,
        private readonly TrackRepository $trackRepository,
        private readonly QueueItems $queueItems,
        private readonly MessageBusInterface $bus,
    ) {}

    // The player keeps 500 tracks at most (PlaybackStateController): enough not to repeat itself.
    private const MAX = 500;
    private const BATCH = 9;
    // Two of ours, then one from outside.
    private const OUTSIDE = 3;

    // The next tracks of a radio, or of a queue that goes on by itself (player_controller.js):
    // ?seeds=12,45, the tracks to look like; &queued=…, those already in the queue.
    #[WithPassingTracks]
    #[Route('/radio', name: 'app_radio', methods: ['GET'])]
    public function __invoke(Request $request, Radio $radio, #[CurrentUser] User $user): Response
    {
        $seeds = array_slice($this->ids($request, 'seeds'), 0, 5);

        $queued = $this->ids($request, 'queued');
        $outside = $this->pickOutside($user, $seeds, $queued, intdiv(self::BATCH, self::OUTSIDE));
        // More of ours when there aren't enough of the others.
        $ours = $seeds ? $radio->tracks($user, $seeds, $queued, self::BATCH - count($outside)) : [];

        if (!$ours && !$outside) {
            return $this->json([]);
        }

        $this->restock($user, $seeds, $queued, $outside);

        return $this->json($this->queueItems->fromTracks($this->mix($ours, $outside)));
    }

    // Those from outside the library alone, &count= of them at most: the first ones take a minute
    // each to come, and the player slips them into the queue it already has as soon as they are here.
    #[WithPassingTracks]
    #[Route('/radio/outside', name: 'app_radio_outside', methods: ['GET'])]
    public function outside(Request $request, #[CurrentUser] User $user): Response
    {
        $seeds = array_slice($this->ids($request, 'seeds'), 0, 5);
        $queued = $this->ids($request, 'queued');
        $count = max(0, min($request->query->getInt('count'), intdiv(self::BATCH, self::OUTSIDE)));
        $outside = $this->pickOutside($user, $seeds, $queued, $count);

        // None ready: they were already asked for, and this comes back every twenty seconds.
        if ($outside) {
            $this->restock($user, $seeds, $queued, $outside);
        }

        return $this->json($this->queueItems->fromTracks($outside));
    }

    // « Des découvertes dans la radio », in « Paramètres audio »: for the account, on all its devices.
    #[Route('/radio/discoveries', name: 'app_radio_discoveries', methods: ['POST'])]
    public function discoveries(Request $request, EntityManagerInterface $em, #[CurrentUser] User $user): Response
    {
        $data = $request->toArray();

        if (!$this->isCsrfTokenValid('playback_state', $data['_token'] ?? '')) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $user->setDiscoveries((bool) ($data['on'] ?? true));
        $em->flush();

        return new Response(null, 204);
    }

    /**
     * @param list<int> $seeds
     * @param list<int> $queued
     *
     * @return list<Track>
     */
    private function pickOutside(User $user, array $seeds, array $queued, int $count): array
    {
        return $user->hasDiscoveries() ? $this->trackRepository->findByIdsInOrder($this->outsideTracks->pick($user, $seeds, $queued, $count)) : [];
    }

    /**
     * Asks the worker for more, when what is left won't last.
     *
     * @param list<int>   $seeds
     * @param list<int>   $queued
     * @param list<Track> $outside just taken
     */
    private function restock(User $user, array $seeds, array $queued, array $outside): void
    {
        if (!$user->hasDiscoveries()) {
            return;
        }

        $taken = [...$queued, ...array_map(fn (Track $track) => $track->getId(), $outside)];

        if (count($this->outsideTracks->ready($user, $seeds, $taken)['new']) < OutsideTracks::STOCK) {
            $this->bus->dispatch(new FindOutsideTracks($user->getId(), $seeds, $taken));
        }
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
