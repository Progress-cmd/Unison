<?php

namespace App\Import\Controller;

use App\Account\Entity\User;
use App\Admin\Entity\ErrorReport;
use App\Admin\Enum\ErrorSource;
use App\Import\Spotify\NotFoundOnSpotify;
use App\Import\Spotify\SongFinder;
use App\Import\Spotify\SpotifyEmbed;
use App\Import\Spotify\SpotifyImporter;
use App\Import\Spotify\SpotifyList;
use App\Playlist\Entity\Playlist;
use App\Playlist\Repository\PlaylistRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

// A Spotify link typed in the search of the import page, or shared (ImportController sends here).
#[Route('/import/spotify', requirements: ['code' => '[A-Za-z0-9]{22}'])]
final class SpotifyController extends AbstractController
{
    public function __construct(
        private readonly SpotifyEmbed $spotify,
        private readonly EntityManagerInterface $em,
    ) {}

    // What the playlist holds, and what is missing here. Opened again later, it tells what wasn't found.
    #[Route('/playlist/{code}', name: 'app_import_spotify', methods: ['GET'])]
    public function show(string $code, #[CurrentUser] User $user, SongFinder $finder, PlaylistRepository $playlists): Response
    {
        $list = $this->read('playlist', $code);

        if (!$list instanceof SpotifyList) {
            return $list;
        }

        $own = $playlists->findBy(['createdBy' => $user], ['name' => 'ASC']);

        return $this->render('import/spotify.html.twig', [
            'code' => $code,
            'list' => $list,
            'here' => $finder->inLibrary($list->songs),
            'playlists' => $own,
            // Imported before, or the next part of a long one.
            'same' => array_find($own, fn (Playlist $playlist) => $playlist->getName() === $this->nameFor($list)),
        ]);
    }

    #[Route('/playlist/{code}', name: 'app_import_spotify_start', methods: ['POST'])]
    public function start(string $code, Request $request, #[CurrentUser] User $user, SpotifyImporter $importer, PlaylistRepository $playlists): Response
    {
        if (!$this->isCsrfTokenValid('import_spotify', $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $list = $this->read('playlist', $code);

        if (!$list instanceof SpotifyList) {
            return $list;
        }

        $into = $request->request->getInt('playlist');

        if ($into) {
            $playlist = $playlists->findOneBy(['id' => $into, 'createdBy' => $user]) ?? throw $this->createNotFoundException();
        } else {
            $playlist = (new Playlist($user))->setName($this->nameFor($list));
            $this->em->persist($playlist);
            $this->em->flush();
        }

        $waiting = $importer->import($list, $playlist, $user);

        $this->addFlash('success', match ($waiting) {
            0 => 'Playlist importée : tous ses titres étaient déjà dans la bibliothèque.',
            1 => 'Playlist importée. Il reste 1 titre à télécharger, il arrivera ici tout seul.',
            default => "Playlist importée. Il reste $waiting titres à télécharger, ils arriveront ici un par un.",
        });

        return $this->redirectToRoute('app_playlist_show', ['id' => $playlist->getId()]);
    }

    // One song or one album: the usual search, with its name.
    #[Route('/{kind}/{code}', name: 'app_import_spotify_search', requirements: ['kind' => 'track|album'], methods: ['GET'])]
    public function search(string $kind, string $code): Response
    {
        $list = $this->read($kind, $code);

        return $list instanceof SpotifyList
            ? $this->redirectToRoute('app_import', ['q' => trim($list->name.' '.explode(',', $list->by)[0])])
            : $list;
    }

    // Or the way back to the import page, with the reason.
    private function read(string $kind, string $code): SpotifyList|Response
    {
        try {
            return $this->spotify->read($kind, $code);
        } catch (NotFoundOnSpotify) {
            $this->addFlash('warning', 'Spotify ne montre pas ce lien : il est privé ou supprimé. Pour une playlist à toi, touche « ⋯ » dans Spotify, rends-la publique, puis réessaie.');
        } catch (\RuntimeException $e) {
            $this->em->persist(new ErrorReport(ErrorSource::Import, $e->getPrevious()?->getMessage() ?? $e->getMessage(), "https://open.spotify.com/$kind/$code", null));
            $this->em->flush();
            $this->addFlash('warning', $e->getMessage().' Réessaie dans un moment.');
        }

        return $this->redirectToRoute('app_import');
    }

    // The length a name can have here.
    private function nameFor(SpotifyList $list): string
    {
        return mb_substr($list->name, 0, 50);
    }
}
