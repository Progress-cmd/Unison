<?php

namespace App\Admin\Controller;

use App\Library\Duplicate\Duplicates;
use App\Library\Entity\Track;
use App\Library\Search\LibrarySearch;
use App\Library\Service\TrackMerger;
use App\Playback\Service\QueueItems;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

// The songs imported twice: merge them, or say they are two songs.
final class DuplicateController extends AbstractController
{
    // Groups on the page; the next ones come as these are dealt with.
    private const SHOWN = 30;

    #[Route('/admin/content/duplicates', name: 'app_admin_duplicates', methods: ['GET'])]
    public function index(Duplicates $duplicates, LibrarySearch $librarySearch, QueueItems $queueItems): Response
    {
        $all = $duplicates->groups();
        $shown = array_slice($all, 0, self::SHOWN);
        $ids = array_merge(...array_map(fn ($group) => $group->ids, $shown));
        $uses = $duplicates->uses($ids);
        $tracks = array_column(array_map(fn (Track $track) => ['id' => $track->getId(), 'track' => $track], $librarySearch->load(Track::class, $ids)), 'track', 'id');
        $sure = $unsure = [];

        foreach ($shown as $group) {
            $members = array_map(fn (int $id) => $tracks[$id], $group->ids);
            $best = $duplicates->best($members, $uses);
            $card = [
                'best' => $best,
                'doubts' => $group->doubts,
                'rows' => array_map(fn (Track $track, array $item) => ['track' => $track, 'item' => $item, ...$uses[$track->getId()]], $members, $queueItems->fromTracks($members)),
            ];

            if ($group->doubts) {
                $unsure[] = $card;
            } else {
                $sure[] = $card;
            }
        }

        return $this->render('admin/duplicates.html.twig', [
            'sections' => ['sure' => $sure, 'unsure' => $unsure],
            'total' => count($all),
            'hidden' => count($all) - count($shown),
        ]);
    }

    #[Route('/admin/content/duplicates/merge', name: 'app_admin_duplicates_merge', methods: ['POST'])]
    public function merge(Request $request, LibrarySearch $librarySearch, TrackMerger $trackMerger): Response
    {
        $kept = $librarySearch->load(Track::class, [$request->request->getInt('keep')])[0] ?? null;
        $others = array_filter($this->tracks($request, $librarySearch), fn (Track $track) => $track !== $kept);

        if (null === $kept || !$others) {
            $this->addFlash('error', 'Rien à fusionner : choisis le titre à garder et au moins un autre.');

            return $this->redirectToRoute('app_admin_duplicates');
        }

        foreach ($others as $track) {
            $trackMerger->merge($track, $kept);
        }

        $this->addFlash('success', sprintf('« %s » n\'est plus là qu\'une fois.', $kept->getTitle()));

        return $this->redirectToRoute('app_admin_duplicates');
    }

    #[Route('/admin/content/duplicates/dismiss', name: 'app_admin_duplicates_dismiss', methods: ['POST'])]
    public function dismiss(Request $request, LibrarySearch $librarySearch, Duplicates $duplicates): Response
    {
        $duplicates->dismiss($this->tracks($request, $librarySearch));

        $this->addFlash('success', 'Noté : ces titres ne seront plus proposés ensemble.');

        return $this->redirectToRoute('app_admin_duplicates');
    }

    /** @return list<Track> those of the form that still exist */
    private function tracks(Request $request, LibrarySearch $librarySearch): array
    {
        if (!$this->isCsrfTokenValid('duplicates', $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        return $librarySearch->load(Track::class, array_values(array_unique(array_map(intval(...), array_filter($request->request->all('tracks'), is_scalar(...))))));
    }
}
