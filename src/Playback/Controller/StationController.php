<?php

namespace App\Playback\Controller;

use App\Account\Entity\User;
use App\Library\Passing\WithPassingTracks;
use App\Playback\Service\QueueItems;
use App\Playback\Station\Station;
use App\Playback\Station\Stations;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

// The tiles of the home page.
final class StationController extends AbstractController
{
    // As many as the player keeps (PlaybackStateController).
    private const MAX = 500;

    public function __construct(
        private readonly Stations $stations,
        private readonly QueueItems $queueItems,
    ) {}

    #[WithPassingTracks]
    #[Route('/stations/{station}', name: 'app_station', methods: ['GET'])]
    public function play(Station $station, #[CurrentUser] User $user): Response
    {
        $tracks = $this->stations->queue($user, $station);

        return $this->json([
            'tracks' => $this->queueItems->fromTracks($tracks),
            'origin' => $station->origin(new \DateTimeImmutable()),
            'message' => Station::Fresh === $station && $user->hasDiscoveries()
                ? 'Tes premières découvertes se téléchargent : réessaie dans une minute ou deux.'
                : "« {$station->title()} » n'a rien à jouer pour l'instant.",
        ]);
    }

    // The next tracks, for the player: ?queued=12,45, those it has; &outside=2, only discoveries.
    #[WithPassingTracks]
    #[Route('/stations/{station}/more', name: 'app_station_more', methods: ['GET'])]
    public function more(Station $station, Request $request, #[CurrentUser] User $user): Response
    {
        $queued = array_slice(array_values(array_filter(array_map(intval(...), explode(',', $request->query->getString('queued'))))), -self::MAX);
        $outside = $request->query->has('outside') ? max(0, $request->query->getInt('outside')) : null;

        return $this->json($this->queueItems->fromTracks($this->stations->more($user, $station, $queued, $outside)));
    }

    // The switch above the tiles: all of them, or tracks at random.
    #[Route('/stations', name: 'app_stations_switch', methods: ['POST'])]
    public function switch(Request $request, EntityManagerInterface $em, #[CurrentUser] User $user): Response
    {
        if (!$this->isCsrfTokenValid('stations', $request->getPayload()->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $user->setStations($request->getPayload()->getBoolean('on'));
        $em->flush();

        return $this->redirectToRoute('app_home', status: Response::HTTP_SEE_OTHER);
    }
}
