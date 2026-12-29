<?php

namespace App\Tests\Functional;

use App\Account\Entity\User;
use App\History\Entity\Listen;
use App\Library\Entity\FavoriteTrack;
use App\Playlist\Smart\Preset;
use App\Tests\Support\AppTestCase;
use Symfony\Component\Routing\RouterInterface;

// Every page of the site answers. The list comes from the routes: a new page is checked without
// adding it here, and one that needs a parameter unknown to this test makes it fail.
final class PagesTest extends AppTestCase
{
    private const LEFT_OUT = [
        '_preview_error', // Symfony's
        'app_login', 'app_logout', // LoginTest
        'app_reset_password', 'app_reset_password_token', // need the link of an email
        'app_track_stream', // PlayerTest
        'app_import_spotify', 'app_import_spotify_search', // SpotifyTest
        'app_offline_track', // OfflineTest: needs a file
        'app_subsonic', // SubsonicTest
        'app_import_youtube', 'app_admin_maintenance_ytdlp', // start yt-dlp
    ];

    public function testEveryPageOfAFullLibrary(): void
    {
        $user = $this->user(admin: true);
        $artist = $this->artist('Daft Punk');
        $genre = $this->genre('Électro');
        $album = $this->album($user, 'Discovery', $artist);
        $tracks = [];

        // Enough for a « 100 % » of the artist and of the genre.
        for ($i = 1; $i <= 6; ++$i) {
            $tracks[] = $track = $this->track($user, "Titre $i", $artist, $album, $genre);
            $this->save((new Listen())->setUser($user)->setTrack($track));
        }

        // Last year too: its recap is always open.
        $year = (int) date('Y') - 1;
        $this->save((new Listen(new \DateTimeImmutable("$year-05-12 18:00")))->setUser($user)->setTrack($track));
        $this->save(new FavoriteTrack($user, $track));
        $playlist = $this->playlist($user, 'Voiture', ...$tracks);
        $smart = $this->save(Preset::Top->playlist($user)->addGenre($genre));

        $this->checkPages($user, [
            'app_albums_show' => $album, 'app_admin_content_album' => $album,
            'app_artists_show' => $artist, 'app_admin_content_artist' => $artist,
            'app_genres_show' => $genre, 'app_genres_play' => $genre,
            'app_mix' => $artist, 'app_mix_play' => $artist,
            'app_playlist_show' => $playlist, 'app_playlist_edit' => $playlist,
            'app_smart_playlist' => $smart, 'app_smart_playlist_play' => $smart, 'app_smart_playlist_edit' => $smart,
            'app_track_mix' => $track, 'app_track_lyrics' => $track, 'app_track_playlists' => $track, 'app_offline_list' => $artist, 'app_admin_content_edit' => $track,
            'app_admin_account' => $this->user('Camille'),
        ], ['year' => $year, 'kind' => 'artist', 'station' => 'random']);
    }

    // The day an account opens an Unison with nothing in it.
    public function testEveryPageOfAnEmptyLibrary(): void
    {
        $this->checkPages($this->user(admin: true));
    }

    /** @param array<string, object>|null $subjects what the {id} of each route stands for; null: those pages are skipped */
    private function checkPages(User $user, ?array $subjects = null, array $known = []): void
    {
        $this->browser->loginUser($user);
        $checked = 0;

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            if (in_array($name, self::LEFT_OUT, true) || ($route->getMethods() && !in_array('GET', $route->getMethods(), true))) {
                continue;
            }

            $names = $route->compile()->getPathVariables();

            if ($names && null === $subjects) {
                continue;
            }

            $parameters = array_intersect_key($known, array_flip($names));

            if (in_array('id', $names, true)) {
                self::assertArrayHasKey($name, $subjects, "Nouvelle page « $name » : dire ici ce qu'est son {id}, ou la mettre dans LEFT_OUT.");
                $parameters['id'] = $subjects[$name]->getId();
            }

            $url = self::getContainer()->get(RouterInterface::class)->generate($name, $parameters);
            $this->browser->request('GET', $url);
            $status = $this->browser->getResponse()->getStatusCode();

            self::assertContains($status, [200, 204], "$url répond $status : ".$this->browser->getCrawler()->filter('title')->text(''));
            ++$checked;
        }

        self::assertGreaterThan(15, $checked);
    }
}
