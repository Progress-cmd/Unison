<?php

namespace App\Library\Controller;

use App\Account\Entity\User;
use App\Library\Entity\Album;
use App\Library\Repository\AlbumRepository;
use App\Library\Repository\FavoriteTrackRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use App\Shared\Pagination\ListPage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class AlbumController extends AbstractController
{
    #[Route('/library/albums', name: 'app_albums')]
    public function index(Request $request, AlbumRepository $albumRepository): Response
    {
        $page = $albumRepository->paginate(ListPage::window($request));

        // The next 50, while scrolling: the cards alone.
        return $this->render(ListPage::isNextRows($request) ? 'library/_album_rows.html.twig' : 'library/albums.html.twig', [
            'page' => $page,
        ]);
    }

    #[Route('/albums/{id}', name: 'app_albums_show', requirements: ['id' => '[0-9]+'])]
    public function show(Album $album, #[CurrentUser] User $user, FavoriteTrackRepository $favoriteTrackRepository): Response
    {
        return $this->render('library/album.html.twig', [
            'album' => $album,
            'tracks' => $album->getTracks(),
            'favoriteIds' => $favoriteTrackRepository->findTrackIds($user),
        ]);
    }
}
