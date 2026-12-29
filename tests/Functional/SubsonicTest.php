<?php

namespace App\Tests\Functional;

use App\Account\Entity\User;
use App\History\Entity\Listen;
use App\Library\Entity\FavoriteTrack;
use App\Library\Entity\Track;
use App\Playback\Entity\OutsideSuggestion;
use App\Playback\Outside\OutsideTracks;
use App\Subsonic\Security\AppPassword;
use App\Tests\Support\AppTestCase;

// The requests Tempus sends (Android Auto).
final class SubsonicTest extends AppTestCase
{
    private User $user;
    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->user();
        $this->password = self::getContainer()->get(AppPassword::class)->renew($this->user);
        $this->em()->flush();
    }

    public function testLogsInWithTheAppPasswordOnly(): void
    {
        self::assertSame('ok', $this->call('ping')['status']);

        $this->password = self::PASSWORD;
        self::assertSame(40, $this->call('ping')['error']['code']);
    }

    public function testRefusesADisabledAccount(): void
    {
        $this->user->disable();
        $this->em()->flush();

        self::assertSame('failed', $this->call('ping')['status']);
    }

    public function testFindsTheTracksByArtist(): void
    {
        $artist = $this->artist('Daft Punk');
        $album = $this->album($this->user, 'Discovery', $artist);
        $this->track($this->user, 'One More Time', $artist, $album);
        $this->track($this->user, 'Sans album', $artist);

        $found = $this->call('getArtist', 'id=ar-'.$artist->getId())['artist']['album'];

        self::assertSame(['al-'.$album->getId(), 'si-'.$artist->getId()], array_column($found, 'id'));
        self::assertSame(['One More Time'], array_column($this->call('getAlbum', 'id='.$found[0]['id'])['album']['song'], 'title'));
        self::assertSame(['Sans album'], array_column($this->call('getAlbum', 'id='.$found[1]['id'])['album']['song'], 'title'));
    }

    public function testCountsATrackListenedToOnce(): void
    {
        $id = 'id=tr-'.$this->track($this->user)->getId();

        $this->call('scrobble', $id.'&submission=false');
        self::assertSame(0, $this->howMany(Listen::class));

        $this->call('scrobble', $id.'&submission=true');
        $this->call('scrobble', $id.'&submission=true'); // sent again after a network failure
        self::assertSame(1, $this->howMany(Listen::class));
    }

    public function testKeepsTheTimeOfListensMadeOffline(): void
    {
        [$a, $b] = [$this->track($this->user), $this->track($this->user)];
        $time = strtotime('yesterday 10:00');

        $this->call('scrobble', "id=tr-{$a->getId()}&id=tr-{$b->getId()}&time={$time}000&time=".($time + 200).'000');

        $listens = $this->em()->getRepository(Listen::class)->findBy([], ['listenedAt' => 'ASC']);
        self::assertSame([$time, $time + 200], array_map(fn (Listen $l) => $l->getListenedAt()->getTimestamp(), $listens));
    }

    public function testKeepsTheFavouritesInStep(): void
    {
        [$a, $b] = [$this->track($this->user)->getId(), $this->track($this->user)->getId()];

        $this->call('star', "id=tr-$a&id=tr-$b");
        $this->call('star', "id=tr-$a"); // already one
        self::assertSame(2, $this->howMany(FavoriteTrack::class));

        $this->call('unstar', "id=tr-$a");
        self::assertSame(["tr-$b"], array_column($this->call('getStarred2')['starred2']['song'], 'id'));

        self::assertSame('failed', $this->call('star', 'albumId=al-1')['status']);
    }

    public function testSearchesDespiteAMistakeAndListsEverythingWithout(): void
    {
        $artist = $this->artist('Linkin Park');
        $this->track($this->user, 'Numb', $artist, $this->album($this->user, 'Meteora', $artist));
        $this->track($this->user, 'Autre titre');

        $found = $this->call('search3', 'query=linkin+prak')['searchResult3'];
        self::assertSame([['Numb'], ['Meteora'], ['Linkin Park']], [array_column($found['song'], 'title'), array_column($found['album'], 'name'), array_column($found['artist'], 'name')]);

        // How an app copies the whole library, page by page.
        self::assertSame(['Autre titre', 'Numb'], array_column($this->call('search3', 'query=%22%22&songCount=10')['searchResult3']['song'], 'title'));
        self::assertSame(['Numb'], array_column($this->call('search3', 'query=&songCount=1&songOffset=1')['searchResult3']['song'], 'title'));
    }

    public function testMakesAnInstantMix(): void
    {
        $artist = $this->artist('Daft Punk');
        $seed = $this->track($this->user, 'Départ', $artist);
        $this->track($this->user, 'Suite', $artist);

        self::assertSame(['Suite'], array_column($this->call('getSimilarSongs2', 'id=tr-'.$seed->getId())['similarSongs2']['song'], 'title'));
        self::assertSame('ok', $this->call('getSimilarSongs', 'id=ar-'.$artist->getId())['status']);
    }

    public function testMixesDiscoveriesIn(): void
    {
        $seed = $this->track($this->user, 'Départ');
        $other = $this->track($this->user, 'Autre');
        $this->track($this->user, 'Encore');
        $close = $this->outside($seed, 'Inconnue');
        $this->outside($other, 'À son goût');

        $mix = $this->call('getSimilarSongs2', "id=tr-{$seed->getId()}&count=6")['similarSongs2']['song'];
        self::assertSame(['Inconnue', 'À son goût'], [$mix[2]['title'], $mix[3]['title']]);
        self::assertSame('Découverte', $mix[2]['album']);
        self::assertArrayNotHasKey('artistId', $mix[2]);
        self::assertNotSame('', $mix[2]['artist']);

        // Known by its id, for the app's queue; not in the library.
        $id = "id=tr-{$close->getId()}";
        self::assertSame('Inconnue', $this->call('getSong', $id)['song']['title']);
        self::assertSame(['Autre', 'Départ', 'Encore'], array_column($this->call('search3', 'query=&songCount=10')['searchResult3']['song'], 'title'));

        // Listened to on two days, sent together by an app that was offline: it stays.
        $time = strtotime('yesterday 10:00');
        $this->call('scrobble', "$id&time={$time}000");
        self::assertSame(3, $this->howMany(Track::class));
        $this->call('scrobble', "$id&time=".($time - 2 * 86400).'000');
        self::assertSame(4, $this->howMany(Track::class));
    }

    public function testKeepsADiscoveryMadeAFavourite(): void
    {
        $outside = $this->outside($this->track($this->user), 'Inconnue');

        $this->call('star', "id=tr-{$outside->getId()}");
        self::assertSame(['Inconnue'], array_column($this->call('getStarred2')['starred2']['song'], 'title'));
    }

    public function testMakesAMixOfTheLibraryAloneWhenTheAccountPrefers(): void
    {
        $seed = $this->track($this->user, 'Départ');
        $this->track($this->user, 'Suite');
        $this->outside($seed, 'Inconnue');
        $this->user->setDiscoveries(false);
        $this->em()->flush();

        self::assertSame(['Suite'], array_column($this->call('getSimilarSongs2', 'id=tr-'.$seed->getId())['similarSongs2']['song'], 'title'));
    }

    // What the app asks for with the id alone.
    public function testPlaysADiscoveryAndShowsItsCover(): void
    {
        $outside = $this->outside($this->track($this->user), 'Inconnue');
        $outside->setCover('https://i.ytimg.com/vi/essai/hqdefault.jpg');
        $this->em()->flush();
        $dir = self::getContainer()->getParameter('kernel.project_dir').'/var/test-music';
        @mkdir($dir);
        file_put_contents("$dir/{$outside->getFileName()}", str_repeat('x', 5000));

        $this->request('stream', "id=tr-{$outside->getId()}");
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'audio/mp4');

        $this->request('getCoverArt', "id=tr-{$outside->getId()}");
        self::assertResponseRedirects('https://i.ytimg.com/vi/essai/hqdefault.jpg');
    }

    private function outside(Track $seed, string $title): Track
    {
        $track = $this->track($this->user, $title)->passThrough(OutsideTracks::fileUntil());
        $this->save(new OutsideSuggestion($seed, $track));

        return $track;
    }

    private function call(string $method, string $query = ''): array
    {
        $this->request($method, $query);
        self::assertResponseIsSuccessful();

        return json_decode($this->browser->getResponse()->getContent(), true)['subsonic-response'];
    }

    private function request(string $method, string $query): void
    {
        $salt = 'sel-de-test';
        $login = http_build_query(['u' => $this->user->getEmail(), 't' => md5($this->password.$salt), 's' => $salt, 'v' => '1.15.0', 'c' => 'Tempus', 'f' => 'json']);
        $this->browser->request('GET', "/rest/$method?$login&$query");
    }
}
