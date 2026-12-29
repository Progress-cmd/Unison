<?php

namespace App\Playback\Controller;

use App\Account\Entity\User;
use App\Library\Entity\Album;
use App\Library\Entity\Track;
use App\Library\Passing\WithPassingTracks;
use App\Library\Repository\TrackRepository;
use App\Playback\Service\QueueItems;
use App\Playlist\Entity\Playlist;
use App\Playlist\Entity\SmartPlaylist;
use App\Playlist\Mix\Mixes;
use App\Playlist\Repository\MixExclusionRepository;
use App\Playlist\Smart\SmartSort;
use App\Playlist\Smart\SmartTracks;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Window;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

// Listening without a network. What is downloaded belongs to the device: the server keeps no trace of
// it, and only says what there is to download (assets/offline/device.js does the rest).
final class OfflineController extends AbstractController
{
    // More than any list holds.
    private const ALL = 100000;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TrackRepository $tracks,
        private readonly Mixes $mixes,
        private readonly MixExclusionRepository $exclusions,
        private readonly SmartTracks $smartTracks,
        private readonly QueueItems $queueItems,
        #[Autowire('%env(resolve:MUSIC_DIR)%')] private readonly string $musicDir,
    ) {
    }

    // Empty: the page fills itself from the device. The service worker (public/sw.js) keeps a copy,
    // the one page that opens without a network.
    #[Route('/library/offline', name: 'app_offline', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('library/offline.html.twig');
    }

    // The tracks of a list, in its order. Its address is also its name on the device.
    #[Route('/library/offline/{kind}/{id}', name: 'app_offline_list', requirements: ['kind' => 'favorites|playlist|smart|album|artist|genre', 'id' => '\d+'], defaults: ['id' => 0], methods: ['GET'])]
    public function list(string $kind, int $id, #[CurrentUser] User $user): Response
    {
        return $this->json(match ($kind) {
            'favorites' => $this->describe('Favoris', 'Tes favoris', 'favorites', $this->generateUrl('app_favorites'), $this->tracks->paginateFavorites($user, new Window(0, self::ALL))->getItems()),
            'playlist' => $this->playlist($this->find(Playlist::class, ['id' => $id])),
            'smart' => $this->smart($this->find(SmartPlaylist::class, ['id' => $id, 'owner' => $user])),
            'album' => $this->album($this->find(Album::class, ['id' => $id])),
            default => $this->mix($kind, $id, $user),
        });
    }

    // One track, from its options. A discovery too: what is on the device stays there.
    #[WithPassingTracks]
    #[Route('/library/offline/track/{id}', name: 'app_offline_track', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function track(Track $track): Response
    {
        return $this->json($this->items([$track])[0] ?? throw $this->createNotFoundException());
    }

    private function playlist(Playlist $playlist): array
    {
        $tracks = array_map(fn ($row) => $row->getTrack(), $playlist->getPlaylistTracks()->toArray());

        return $this->describe('Playlist', $playlist->getName(), 'playlist', $this->generateUrl('app_playlist_show', ['id' => $playlist->getId()]), $tracks);
    }

    private function smart(SmartPlaylist $playlist): array
    {
        $tracks = $this->tracks->findByIdsInOrder($this->smartTracks->list($playlist)->ids);

        return $this->describe('Playlist', $playlist->getName(), 'smart', $this->generateUrl('app_smart_playlist', ['id' => $playlist->getId()]), $tracks)
            // Drawn again and again: the device keeps the draw it has, instead of downloading each new one.
            + ['fixed' => SmartSort::Random === $playlist->getSort()];
    }

    private function album(Album $album): array
    {
        return $this->describe('Album', $album->getTitle(), 'album', $this->generateUrl('app_albums_show', ['id' => $album->getId()]), $album->getTracks()->toArray());
    }

    private function mix(string $kind, int $id, User $user): array
    {
        $subject = $this->mixes->subject($kind, $id) ?? throw $this->createNotFoundException();
        $removed = array_map(fn (Track $track) => $track->getId(), $this->exclusions->removedTracks($user, $kind, $id));

        return $this->describe('100 %', '100 % '.$subject->getName(), 'smart', $this->generateUrl('app_mix', ['kind' => $kind, 'id' => $id]), $this->tracks->paginateMix($subject, new Window(0, self::ALL), $removed)->getItems());
    }

    /** @param iterable<Track> $tracks */
    private function describe(string $kind, string $name, string $icon, string $page, iterable $tracks): array
    {
        return ['kind' => $kind, 'name' => $name, 'icon' => $icon, 'page' => $page, 'tracks' => $this->items($tracks)];
    }

    /** @param iterable<Track> $tracks */
    private function items(iterable $tracks): array
    {
        $items = [];

        foreach ($tracks as $track) {
            $path = $this->musicDir.'/'.$track->getFileName();

            // Its file is missing: nothing to download.
            if (!$track->isPlayable() || !is_file($path)) {
                continue;
            }

            [$item] = $this->queueItems->fromTracks([$track]);
            $items[] = $item + ['duration' => $track->getDuration(), 'size' => filesize($path)];
        }

        return $items;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function find(string $class, array $criteria): object
    {
        return $this->em->getRepository($class)->findOneBy($criteria) ?? throw $this->createNotFoundException();
    }
}
