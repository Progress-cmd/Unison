<?php

namespace App\Subsonic\Controller;

use App\Account\Entity\User;
use App\History\Entity\Listen;
use App\History\Repository\ListenRepository;
use App\Library\Entity\Album;
use App\Library\Entity\Artist;
use App\Library\Entity\FavoriteTrack;
use App\Library\Entity\Track;
use App\Library\Passing\PassingTracks;
use App\Library\Repository\GenreRepository;
use App\Playback\Outside\OutsideTracks;
use App\Playback\Radio\Radio;
use App\Playback\Station\Stations;
use App\Playlist\Entity\Playlist;
use App\Playlist\Entity\PlaylistTrack;
use App\Playlist\Entity\SmartPlaylist;
use App\Playlist\Smart\SmartTracks;
use App\Subsonic\Service\Catalog;
use App\Subsonic\Service\Envelope;
use App\Subsonic\Service\Items;
use App\Subsonic\SubsonicException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

// The OpenSubsonic API (https://opensubsonic.netlify.app), for the music apps: Tempus brings Unison
// to Android Auto. The library, the playlists and the sound are read only; the app sends back what was
// listened to, and the favourites.
// Login: Security\SubsonicAuthenticator.
final class SubsonicController extends AbstractController
{
    // The same track sent twice within this time is one listen: apps try again when the network drops.
    private const SAME_LISTEN_SECONDS = 20;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Catalog $catalog,
        private readonly Items $items,
        private readonly ListenRepository $listens,
        private readonly SmartTracks $smartTracks,
        private readonly Radio $radio,
        private readonly Stations $stations,
        private readonly OutsideTracks $outsideTracks,
        private readonly PassingTracks $passingTracks,
        #[Autowire('%env(resolve:MUSIC_DIR)%')]
        private readonly string $musicDir,
        #[Autowire('%kernel.project_dir%/public')]
        private readonly string $publicDir,
    ) {}

    // « /rest/ping » or « /rest/ping.view », in the address or in the body: apps do both.
    #[Route('/rest/{method}{view}', name: 'app_subsonic', requirements: ['method' => '[A-Za-z0-9]+', 'view' => '(\.view)?'], defaults: ['view' => ''], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $method, Request $request): Response
    {
        $input = new InputBag([...$request->request->all(), ...$request->query->all()]);

        try {
            return match ($method) {
                'ping' => Envelope::ok(),
                'getOpenSubsonicExtensions' => Envelope::ok(['openSubsonicExtensions' => [['name' => 'formPost', 'versions' => [1]]]]),
                'getLicense' => Envelope::ok(['license' => ['valid' => true]]),
                'getUser' => $this->user(),
                'getScanStatus' => Envelope::ok(['scanStatus' => ['scanning' => false, 'count' => $this->em->getRepository(Track::class)->count()]]),
                'getMusicFolders' => Envelope::ok(['musicFolders' => ['musicFolder' => [['id' => '1', 'name' => 'Unison']]]]),
                'getArtists' => Envelope::ok(['artists' => ['ignoredArticles' => '', 'index' => $this->artistIndex()]]),
                'getIndexes' => Envelope::ok(['indexes' => ['ignoredArticles' => '', 'lastModified' => 0, 'index' => $this->artistIndex()]]),
                'getArtist' => $this->artist($this->id($input)),
                'getAlbum' => $this->album($this->id($input)),
                'getSong' => $this->song($this->id($input)),
                'getMusicDirectory' => $this->directory($this->id($input)),
                'getGenres' => $this->genres(),
                'getAlbumList' => Envelope::ok(['albumList' => ['album' => $this->albumList($input)]]),
                'getAlbumList2' => Envelope::ok(['albumList2' => ['album' => $this->albumList($input)]]),
                'getRandomSongs' => Envelope::ok(['randomSongs' => ['song' => $this->songs($this->catalog->randomTracks(
                    $input->getInt('size', 10),
                    $input->get('genre'),
                    $this->year($input, 'fromYear'),
                    $this->year($input, 'toYear'),
                ))]]),
                'getSongsByGenre' => Envelope::ok(['songsByGenre' => ['song' => $this->songs(
                    $this->catalog->tracksOfGenre($this->required($input, 'genre'), $input->getInt('count', 10), $input->getInt('offset')),
                )]]),
                'getTopSongs' => Envelope::ok(['topSongs' => ['song' => $this->songs(
                    $this->catalog->topTracks($this->required($input, 'artist'), $input->getInt('count', 50)),
                )]]),
                // « Mix instantané »: the radio of the site.
                'getSimilarSongs' => Envelope::ok(['similarSongs' => ['song' => $this->similar($input)]]),
                'getSimilarSongs2' => Envelope::ok(['similarSongs2' => ['song' => $this->similar($input)]]),
                'getStarred' => Envelope::ok(['starred' => $this->starred()]),
                'getStarred2' => Envelope::ok(['starred2' => $this->starred()]),
                'search2' => Envelope::ok(['searchResult2' => $this->search($input)]),
                'search3' => Envelope::ok(['searchResult3' => $this->search($input)]),
                'getPlaylists' => $this->playlists(),
                'getPlaylist' => $this->playlist($this->id($input)),
                'stream', 'download' => $this->sound($this->id($input), 'download' === $method),
                'star' => $this->star($request),
                'unstar' => $this->unstar($request),
                'scrobble' => $this->scrobble($request, $input),
                'getCoverArt' => $this->cover($this->id($input)),
                // What Unison doesn't have: nothing in it, rather than an error on the app's screen.
                'getArtistInfo' => $this->nothing('artistInfo'),
                'getArtistInfo2' => $this->nothing('artistInfo2'),
                'getAlbumInfo', 'getAlbumInfo2' => $this->nothing('albumInfo'),
                'getNowPlaying' => $this->nothing('nowPlaying'),
                'getBookmarks' => $this->nothing('bookmarks'),
                'getShares' => $this->nothing('shares'),
                'getPodcasts' => $this->nothing('podcasts'),
                'getNewestPodcasts' => $this->nothing('newestPodcasts'),
                'getInternetRadioStations' => $this->nothing('internetRadioStations'),
                default => throw new SubsonicException('Fonction absente d\'Unison : '.$method.'.', SubsonicException::GENERIC),
            };
        } catch (SubsonicException $e) {
            return Envelope::error($e->getCode(), $e->getMessage());
        }
    }

    private function user(): Response
    {
        return Envelope::ok(['user' => [
            'username' => $this->account()->getUsername(),
            'scrobblingEnabled' => true,
            'adminRole' => false,
            'settingsRole' => false,
            'downloadRole' => true,
            'uploadRole' => false,
            'playlistRole' => false,
            'coverArtRole' => false,
            'commentRole' => false,
            'podcastRole' => false,
            'streamRole' => true,
            'jukeboxRole' => false,
            'shareRole' => false,
            'folder' => [1],
        ]]);
    }

    // The artists by first letter; those that start with anything else under « # ».
    private function artistIndex(): array
    {
        $index = [];

        foreach ($this->items->artists($this->em->getRepository(Artist::class)->findBy([], ['name' => 'ASC'])) as $artist) {
            $letter = (new \Symfony\Component\String\UnicodeString($artist['name']))->ascii()->slice(0, 1)->upper()->toString();
            $index[ctype_alpha($letter) ? $letter : '#'][] = $artist;
        }

        ksort($index);

        return array_map(fn (string|int $letter, array $artists) => ['name' => (string) $letter, 'artist' => $artists], array_keys($index), $index);
    }

    private function artist(string $id): Response
    {
        $artist = $this->find(Artist::class, 'ar', $id);

        return Envelope::ok(['artist' => [...$this->items->artists([$artist])[0], 'album' => $this->albumsOf($artist)]]);
    }

    private function albumsOf(Artist $artist): array
    {
        $albums = $this->items->albums($this->catalog->albums($this->catalog->artistAlbums($artist)));
        $singles = $this->catalog->tracks($this->catalog->singles($artist));

        return $singles ? [...$albums, $this->items->singles($artist, $singles)] : $albums;
    }

    private function album(string $id): Response
    {
        if (str_starts_with($id, 'si-')) {
            $artist = $this->find(Artist::class, 'si', $id);
            $tracks = $this->catalog->tracks($this->catalog->singles($artist));

            return Envelope::ok(['album' => [...$this->items->singles($artist, $tracks), 'song' => $this->items->songs($tracks, $this->favorites())]]);
        }

        $album = $this->find(Album::class, 'al', $id);

        return Envelope::ok(['album' => [
            ...$this->items->albums([$album])[0],
            'song' => $this->songs($this->catalog->albumTracks($album)),
        ]]);
    }

    private function song(string $id): Response
    {
        return $this->passingTracks->including(fn () => Envelope::ok(['song' => $this->songs([$this->track($id)->getId()])[0]]));
    }

    // Browsing « by folder »: an artist holds their albums, an album its tracks.
    private function directory(string $id): Response
    {
        if (str_starts_with($id, 'ar-')) {
            $artist = $this->find(Artist::class, 'ar', $id);

            return Envelope::ok(['directory' => ['id' => $id, 'name' => $artist->getName(), 'child' => array_map(
                fn (array $album) => [...$album, 'parent' => $id, 'isDir' => true, 'title' => $album['name']],
                $this->albumsOf($artist),
            )]]);
        }

        $album = json_decode($this->album($id)->getContent(), true)['subsonic-response']['album'];

        return Envelope::ok(['directory' => ['id' => $id, 'name' => $album['name'], 'child' => $album['song']]]);
    }

    private function genres(): Response
    {
        $repository = $this->em->getRepository(\App\Library\Entity\Genre::class);

        return Envelope::ok(['genres' => ['genre' => array_map(fn (array $row) => [
            'value' => $row['genre']->getName(),
            'songCount' => $row['tracks'],
            'albumCount' => count($this->catalog->albumList('byGenre', $this->account(), 500, 0, null, null, $row['genre']->getName())),
        ], $repository->findWithCounts())]]);
    }

    private function albumList(InputBag $input): array
    {
        return $this->items->albums($this->catalog->albums($this->catalog->albumList(
            $this->required($input, 'type'),
            $this->account(),
            $input->getInt('size', 10),
            $input->getInt('offset'),
            $this->year($input, 'fromYear'),
            $this->year($input, 'toYear'),
            $input->get('genre'),
        )));
    }

    private function starred(): array
    {
        // The last added first.
        return ['artist' => [], 'album' => [], 'song' => $this->songs(array_keys($this->favorites()))];
    }

    private function search(InputBag $input): array
    {
        $query = (string) $input->get('query');

        return [
            'artist' => $this->items->artists($this->catalog->searchArtists($query, $input->getInt('artistCount', 20), $input->getInt('artistOffset'))),
            'album' => $this->items->albums($this->catalog->albums($this->catalog->searchAlbums($query, $input->getInt('albumCount', 20), $input->getInt('albumOffset')))),
            'song' => $this->songs($this->catalog->searchTracks($query, $input->getInt('songCount', 20), $input->getInt('songOffset'))),
        ];
    }

    // From a track, or from a few tracks of an artist or of an album. One in three from outside the
    // library, as on the site, as far as some are ready.
    private function similar(InputBag $input): array
    {
        $id = $this->id($input);
        $tracks = match (substr($id, 0, 3)) {
            'ar-' => $this->find(Artist::class, 'ar', $id)->getTracks()->toArray(),
            'al-' => $this->find(Album::class, 'al', $id)->getTracks()->toArray(),
            default => [$this->track($id)],
        };
        shuffle($tracks);
        $seeds = array_map(fn (Track $track) => $track->getId(), array_slice($tracks, 0, 5));
        $count = min(200, max(1, $input->getInt('count', 50)));

        return $this->passingTracks->including(function () use ($seeds, $count): array {
            $outside = $this->stations->discoveriesFor($this->account(), $seeds, intdiv($count, OutsideTracks::ONE_IN));
            $ours = $this->radio->tracks($this->account(), $seeds, count: $count - count($outside));

            return $this->items->songs(OutsideTracks::mix($ours, $outside), $this->favorites());
        });
    }

    private function playlists(): Response
    {
        $rows = $this->em->createQueryBuilder()
            ->select('p AS playlist', 'COUNT(t.id) AS tracks', 'COALESCE(SUM(t.duration), 0) AS seconds')
            ->from(Playlist::class, 'p')
            ->leftJoin(PlaylistTrack::class, 'pt', 'WITH', 'pt.playlist = p')
            ->leftJoin('pt.track', 't')
            ->groupBy('p.id')
            ->orderBy('p.updatedAt', 'DESC')
            ->getQuery()
            ->getResult();

        // The account's own first: they fill themselves (SmartTracks).
        $smart = array_map(function (SmartPlaylist $playlist): array {
            $list = $this->smartTracks->list($playlist);

            return $this->items->smartPlaylist($playlist, ['tracks' => count($list->ids), 'seconds' => $list->seconds]);
        }, $this->smartTracks->playlists($this->account()));

        return Envelope::ok(['playlists' => ['playlist' => [...$smart, ...array_map(
            fn (array $row) => $this->items->playlist($row['playlist'], ['tracks' => (int) $row['tracks'], 'seconds' => (int) $row['seconds']]),
            $rows,
        )]]]);
    }

    private function playlist(string $id): Response
    {
        if (str_starts_with($id, 'sp-')) {
            $playlist = $this->smartPlaylist($id);
            $songs = $this->songs($this->smartTracks->list($playlist)->ids);

            return Envelope::ok(['playlist' => [
                ...$this->items->smartPlaylist($playlist, ['tracks' => count($songs), 'seconds' => array_sum(array_column($songs, 'duration'))]),
                'entry' => $songs,
            ]]);
        }

        $playlist = $this->find(Playlist::class, 'pl', $id);
        $songs = $this->songs($this->playlistTrackIds($playlist));

        return Envelope::ok(['playlist' => [
            ...$this->items->playlist($playlist, ['tracks' => count($songs), 'seconds' => array_sum(array_column($songs, 'duration'))]),
            'entry' => $songs,
        ]]);
    }

    // Only the account's own.
    private function smartPlaylist(string $id): SmartPlaylist
    {
        $playlist = $this->find(SmartPlaylist::class, 'sp', $id);

        return $playlist->getOwner() === $this->account() ? $playlist : throw SubsonicException::notFound($id);
    }

    /** @return list<int> in the order of the site */
    private function playlistTrackIds(Playlist $playlist): array
    {
        return $playlist->getPlaylistTracks()->map(fn (PlaylistTrack $item) => $item->getTrack()->getId())->getValues();
    }

    // The file as it is: always AAC, which every phone plays (the format the app asks for is ignored).
    private function sound(string $id, bool $download): Response
    {
        $track = $this->track($id);
        $path = $this->musicDir.'/'.$track->getFileName();

        if (!is_file($path)) {
            throw SubsonicException::notFound('Fichier audio');
        }

        return new BinaryFileResponse($path, headers: ['Content-Type' => 'audio/mp4'], public: false, contentDisposition: $download ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : null);
    }

    // Already a favourite, or already not: fine, unlike the site's heart, which toggles.
    private function star(Request $request): Response
    {
        $favorites = $this->favorites();

        foreach ($this->starrable($request) as $track) {
            if (!isset($favorites[$track->getId()])) {
                $this->em->persist(new FavoriteTrack($this->account(), $track));
                $favorites[$track->getId()] = true;
            }
        }

        $this->em->flush();

        return Envelope::ok();
    }

    private function unstar(Request $request): Response
    {
        foreach ($this->em->getRepository(FavoriteTrack::class)->findBy(['user' => $this->account(), 'track' => $this->starrable($request)]) as $favorite) {
            $this->em->remove($favorite);
        }

        $this->em->flush();

        return Envelope::ok();
    }

    /** @return non-empty-list<Track> */
    private function starrable(Request $request): array
    {
        // Refused, so that the app doesn't show a heart Unison wouldn't keep.
        if ($this->all($request, 'albumId') || $this->all($request, 'artistId')) {
            throw new SubsonicException('Dans Unison, seuls les titres peuvent être en favori.', SubsonicException::GENERIC);
        }

        return $this->tracks($request);
    }

    // The app says when a track starts (submission=false: nothing to keep), then that it was listened to.
    // The hundred hours (History\ListenController) are left to the site, which has the butterflies.
    private function scrobble(Request $request, InputBag $input): Response
    {
        $tracks = $this->tracks($request);

        if (!$input->getBoolean('submission', true)) {
            return Envelope::ok();
        }

        $times = $this->all($request, 'time');

        foreach ($tracks as $i => $track) {
            $at = $this->listenedAt($times[$i] ?? null);

            if ($this->listens->existsAround($this->account(), $track, $at, self::SAME_LISTEN_SECONDS)) {
                continue;
            }

            $this->em->persist((new Listen($at))->setUser($this->account())->setTrack($track));
            $this->em->flush();
            // A discovery may join the library. The app doesn't say when one is skipped.
            $this->outsideTracks->heard($this->account(), $track, true, $at);
        }

        return Envelope::ok();
    }

    // In milliseconds, for the listens an app kept while offline. Never in the future.
    private function listenedAt(?string $time): \DateTimeImmutable
    {
        $now = new \DateTimeImmutable();
        $seconds = intdiv((int) $time, 1000);

        return $seconds > 0 && $seconds < $now->getTimestamp() ? $now->setTimestamp($seconds) : $now;
    }

    private function cover(string $id): Response
    {
        $cover = match (substr($id, 0, 3)) {
            'tr-' => $this->track($id)->getCover(),
            'al-' => $this->find(Album::class, 'al', $id)->getCover(),
            'pl-' => $this->playlistCover($this->find(Playlist::class, 'pl', $id)),
            'sp-' => $this->smartTracks->covers($this->smartTracks->list($this->smartPlaylist($id))->ids)[0] ?? null,
            'ar-' => $this->artistCover($this->find(Artist::class, 'ar', $id)),
            default => null,
        };

        // Still at YouTube (app:covers:localize brings it back).
        if (null !== $cover && str_starts_with($cover, 'http')) {
            return $this->redirect($cover);
        }

        $path = $this->publicDir.parse_url((string) $cover, PHP_URL_PATH);

        // A real 404: the app expects a picture here, and shows its own in its place.
        if (null === $cover || !is_file($path)) {
            return new Response(status: Response::HTTP_NOT_FOUND);
        }

        return (new BinaryFileResponse($path, public: false))->setMaxAge(86400);
    }

    private function playlistCover(Playlist $playlist): ?string
    {
        return $playlist->getPlaylistTracks()->first() ? $playlist->getPlaylistTracks()->first()->getTrack()->getCover() : null;
    }

    // Their photo, or the cover of one of their tracks.
    private function artistCover(Artist $artist): ?string
    {
        return $artist->getImage() ?? ($artist->getTracks()->first() ? $artist->getTracks()->first()->getCover() : null);
    }

    /** @param list<int> $ids */
    private function songs(array $ids): array
    {
        return $this->items->songs($this->catalog->tracks($ids), $this->favorites());
    }

    /** @return array<int, \DateTimeImmutable> when each favourite was added, by track id, the last first */
    private function favorites(): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(f.track) AS id', 'f.addedAt')
            ->from(FavoriteTrack::class, 'f')
            ->andWhere('f.user = :user')
            ->setParameter('user', $this->account())
            ->orderBy('f.addedAt', 'DESC')
            ->addOrderBy('f.id', 'DESC')
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'addedAt', 'id');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function find(string $class, string $prefix, string $id): object
    {
        $number = preg_match('/^'.$prefix.'-(\d+)$/', $id, $matches) ? (int) $matches[1] : 0;

        return $this->em->find($class, $number) ?? throw SubsonicException::notFound($id);
    }

    // Passing through or not: an app keeps the discoveries of a mix in its queue.
    private function track(string $id): Track
    {
        return $this->passingTracks->including(fn () => $this->find(Track::class, 'tr', $id));
    }

    /** @return non-empty-list<Track> those of every « id » sent */
    private function tracks(Request $request): array
    {
        $ids = $this->all($request, 'id') ?: throw new SubsonicException('Il manque « id ».', SubsonicException::MISSING_PARAMETER);

        return array_map($this->track(...), $ids);
    }

    /**
     * The API repeats a parameter to send several (« id=tr-1&id=tr-2 »); PHP would keep only the last.
     *
     * @return list<string>
     */
    private function all(Request $request, string $name): array
    {
        $values = [];

        foreach (explode('&', $request->server->get('QUERY_STRING', '').'&'.$request->getContent()) as $pair) {
            [$key, $value] = [...explode('=', $pair, 2), ''];

            if (urldecode($key) === $name && '' !== $value) {
                $values[] = urldecode($value);
            }
        }

        return $values;
    }

    private function id(InputBag $input): string
    {
        return $this->required($input, 'id');
    }

    private function required(InputBag $input, string $name): string
    {
        return $input->get($name) ?: throw new SubsonicException('Il manque « '.$name.' ».', SubsonicException::MISSING_PARAMETER);
    }

    private function year(InputBag $input, string $name): ?int
    {
        return $input->has($name) ? $input->getInt($name) : null;
    }

    private function nothing(string $name): Response
    {
        // An object, not a list: an empty PHP array would be sent as [].
        return Envelope::ok([$name => new \stdClass()]);
    }

    private function account(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }
}
