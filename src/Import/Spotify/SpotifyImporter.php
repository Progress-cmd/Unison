<?php

namespace App\Import\Spotify;

use App\Account\Entity\User;
use App\Import\Entity\ImportJob;
use App\Import\Message\ImportSpotifySong;
use App\Library\Entity\Track;
use App\Playlist\Entity\Playlist;
use App\Playlist\Entity\PlaylistTrack;
use App\Playlist\Repository\PlaylistTrackRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

// Copies a Spotify playlist into one of Unison: the tracks of the library at once, the others by the
// worker, one after the other.
final class SpotifyImporter
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PlaylistTrackRepository $playlistTracks,
        private readonly SongFinder $finder,
        private readonly MessageBusInterface $messageBus,
    ) {}

    /** @return int how many the worker has to import */
    public function import(SpotifyList $list, Playlist $playlist, User $user): int
    {
        $here = $this->finder->inLibrary($list->songs);
        // The first song is at the top, where the highest position is (Playlist::$playlistTracks). Each
        // place is kept from now on: the worker fills them in any order.
        $top = $this->playlistTracks->findPositionMax($playlist) + count($list->songs);
        $messages = [];

        foreach ($list->songs as $i => $song) {
            if (isset($here[$i])) {
                $this->place($this->em->find(Track::class, $here[$i]), $playlist, $top - $i, $user);

                continue;
            }

            $job = (new ImportJob($song->url, $user))->setTitle(mb_substr($song->artists.' - '.$song->title, 0, 255));
            $this->em->persist($job);
            $messages[] = [$song, $top - $i, $job];
        }

        $playlist->setUpdatedAt(new \DateTimeImmutable());
        $this->em->flush();

        foreach ($messages as [$song, $position, $job]) {
            $this->messageBus->dispatch(new ImportSpotifySong($song, $user->getId(), $playlist->getId(), $position, $job->getId()));
        }

        return count($messages);
    }

    // Once in a playlist, a track stays where it is.
    public function place(Track $track, Playlist $playlist, int $position, User $user): void
    {
        if ($this->playlistTracks->findOneBy(['playlist' => $playlist, 'track' => $track])) {
            return;
        }

        $this->em->persist((new PlaylistTrack($user))->setPlaylist($playlist)->setTrack($track)->setPosition($position));
        // Two songs of Spotify may be one track here.
        $this->em->flush();
    }
}
