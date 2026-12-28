<?php

namespace App\Library\EventListener;

use App\Library\Entity\FavoriteTrack;
use App\Playlist\Entity\PlaylistTrack;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;

// A track passing through that someone puts in the favourites or in a playlist, from anywhere
// (site, music app): it joins the library, saved along with the favourite.
#[AsEntityListener(event: Events::prePersist, method: 'favorite', entity: FavoriteTrack::class)]
#[AsEntityListener(event: Events::prePersist, method: 'playlist', entity: PlaylistTrack::class)]
final class KeepPassingTrackListener
{
    public function favorite(FavoriteTrack $favorite): void
    {
        $favorite->getTrack()->keep($favorite->getUser());
    }

    public function playlist(PlaylistTrack $playlistTrack): void
    {
        $playlistTrack->getTrack()?->keep($playlistTrack->getAddedBy());
    }
}
