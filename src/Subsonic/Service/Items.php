<?php

namespace App\Subsonic\Service;

use App\Library\Entity\Album;
use App\Library\Entity\Artist;
use App\Library\Entity\Track;
use App\Playlist\Entity\Playlist;
use App\Playlist\Entity\SmartPlaylist;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Tracks, albums, artists and playlists as the API describes them. Their ids say what they are
// (« tr-21 », « al-4 »): the API asks for a cover, or opens a folder, with an id and nothing else.
final class Items
{
    // How loud the player of the site plays every track (assets/player/volume.js): the same here.
    private const LOUDNESS = -14;

    public function __construct(
        private readonly Catalog $catalog,
        #[Autowire('%env(resolve:MUSIC_DIR)%')]
        private readonly string $musicDir,
    ) {}

    /**
     * @param iterable<Track>                 $tracks
     * @param array<int, \DateTimeImmutable> $favorites when each favourite was added, by track id
     *
     * @return list<array>
     */
    public function songs(iterable $tracks, array $favorites): array
    {
        $songs = [];

        foreach ($tracks as $track) {
            $songs[] = $this->song($track, $favorites[$track->getId()] ?? null);
        }

        return $songs;
    }

    private function song(Track $track, ?\DateTimeImmutable $favoriteSince): array
    {
        $album = $track->getAlbum();
        $artist = $track->getArtists()->first() ?: null;
        $genre = $track->getGenres()->first() ?: null;
        $size = @filesize($this->musicDir.'/'.$track->getFileName()) ?: 0;

        return $this->known([
            'id' => 'tr-'.$track->getId(),
            'parent' => $album ? 'al-'.$album->getId() : null,
            'isDir' => false,
            'title' => $track->getTitle(),
            // From outside the library: the only line of the app where it can be said.
            'album' => $track->isPassing() ? 'Découverte' : $album?->getTitle(),
            'albumId' => $album ? 'al-'.$album->getId() : null,
            'artist' => $this->names($track->getArtists()),
            // An artist nobody has a track of has no page.
            'artistId' => $artist && !$track->isPassing() ? 'ar-'.$artist->getId() : null,
            'track' => $track->getTrackNumber(),
            'year' => $album?->getYear(),
            'genre' => $genre?->getName(),
            'coverArt' => 'tr-'.$track->getId(),
            'size' => $size,
            'contentType' => 'audio/mp4',
            'suffix' => pathinfo((string) $track->getFileName(), PATHINFO_EXTENSION) ?: 'm4a',
            'duration' => $track->getDuration(),
            'bitRate' => $track->getDuration() ? (int) round($size * 8 / $track->getDuration() / 1000) : null,
            'created' => $this->date($track->getCreatedAt()),
            'starred' => $this->date($favoriteSince),
            'type' => 'music',
            'isVideo' => false,
            'replayGain' => null === $track->getLoudness() ? null : ['trackGain' => round(self::LOUDNESS - $track->getLoudness(), 1)],
        ]);
    }

    /**
     * @param iterable<Album> $albums
     *
     * @return list<array>
     */
    public function albums(iterable $albums): array
    {
        $albums = [...$albums];
        $figures = $this->catalog->albumFigures(array_map(fn (Album $album) => $album->getId(), $albums));

        return array_map(function (Album $album) use ($figures): array {
            $artist = $album->getArtists()->first() ?: null;

            return $this->known([
                'id' => 'al-'.$album->getId(),
                'name' => $album->getTitle(),
                'artist' => $this->names($album->getArtists()),
                'artistId' => $artist ? 'ar-'.$artist->getId() : null,
                'coverArt' => 'al-'.$album->getId(),
                'songCount' => $figures[$album->getId()]['tracks'] ?? 0,
                'duration' => $figures[$album->getId()]['seconds'] ?? 0,
                'created' => $this->date($album->getCreatedAt()),
                'year' => $album->getYear(),
            ]);
        }, $albums);
    }

    /**
     * The artist's tracks without album, as an album of theirs.
     *
     * @param list<Track> $tracks
     */
    public function singles(Artist $artist, array $tracks): array
    {
        return $this->known([
            'id' => 'si-'.$artist->getId(),
            'name' => 'Titres seuls',
            'artist' => $artist->getName(),
            'artistId' => 'ar-'.$artist->getId(),
            'coverArt' => 'ar-'.$artist->getId(),
            'songCount' => count($tracks),
            'duration' => array_sum(array_map(fn (Track $track) => $track->getDuration(), $tracks)),
            'created' => $this->date($tracks ? max(array_map(fn (Track $track) => $track->getCreatedAt(), $tracks)) : null),
        ]);
    }

    /**
     * @param iterable<Artist> $artists
     *
     * @return list<array>
     */
    public function artists(iterable $artists): array
    {
        $counts = $this->catalog->albumCounts();
        $items = [];

        foreach ($artists as $artist) {
            $items[] = [
                'id' => 'ar-'.$artist->getId(),
                'name' => $artist->getName(),
                'coverArt' => 'ar-'.$artist->getId(),
                'albumCount' => $counts[$artist->getId()] ?? 0,
            ];
        }

        return $items;
    }

    /** @param array{tracks: int, seconds: int} $figures */
    public function playlist(Playlist $playlist, array $figures): array
    {
        return $this->known([
            'id' => 'pl-'.$playlist->getId(),
            'name' => $playlist->getName(),
            'owner' => $playlist->getCreatedBy()->getUsername(),
            // Everyone sees every playlist, as on the site.
            'public' => true,
            'songCount' => $figures['tracks'],
            'duration' => $figures['seconds'],
            'created' => $this->date($playlist->getCreatedAt()),
            'changed' => $this->date($playlist->getUpdatedAt() ?? $playlist->getCreatedAt()),
            'coverArt' => 'pl-'.$playlist->getId(),
        ]);
    }

    /** @param array{tracks: int, seconds: int} $figures */
    public function smartPlaylist(SmartPlaylist $playlist, array $figures): array
    {
        return $this->known([
            'id' => 'sp-'.$playlist->getId(),
            'name' => $playlist->getName(),
            'owner' => $playlist->getOwner()->getUsername(),
            'public' => false,
            'songCount' => $figures['tracks'],
            'duration' => $figures['seconds'],
            'created' => $this->date($playlist->getCreatedAt()),
            // Its tracks may have changed since the last time: the app asks for them again.
            'changed' => $this->date(new \DateTimeImmutable()),
            'coverArt' => 'sp-'.$playlist->getId(),
        ]);
    }

    /** @param iterable<Artist> $artists */
    private function names(iterable $artists): string
    {
        return implode(', ', array_map(fn (Artist $artist) => $artist->getName(), [...$artists]));
    }

    private function date(?\DateTimeImmutable $date): ?string
    {
        return $date?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    // What isn't known is left out rather than sent empty.
    private function known(array $item): array
    {
        return array_filter($item, fn (mixed $value) => null !== $value);
    }
}
