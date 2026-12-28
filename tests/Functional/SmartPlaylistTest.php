<?php

namespace App\Tests\Functional;

use App\Account\Entity\User;
use App\History\Entity\Listen;
use App\Library\Entity\FavoriteTrack;
use App\Library\Entity\Track;
use App\Library\Mood\Mood;
use App\Playlist\Entity\SmartPlaylist;
use App\Playlist\Smart\AddedPeriod;
use App\Playlist\Smart\MoodFilter;
use App\Playlist\Smart\Preset;
use App\Playlist\Smart\SmartSort;
use App\Playlist\Smart\SmartTracks;
use App\Playlist\Smart\TrackLength;
use App\Subsonic\Security\AppPassword;
use App\Tests\Support\AppTestCase;

final class SmartPlaylistTest extends AppTestCase
{
    private User $user;
    /** @var array<int, string> of the music apps, by account */
    private array $passwords = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->user();
    }

    public function testFollowsTheFavouritesAndTheListensOfItsOwner(): void
    {
        $other = $this->user('Camille');
        [$old, $never, $recent, $notMine] = [$this->track($this->user, 'Vieux'), $this->track($this->user, 'Jamais'), $this->track($this->user, 'Récent'), $this->track($this->user, 'Pas à moi')];

        foreach ([$old, $never, $recent] as $track) {
            $this->save(new FavoriteTrack($this->user, $track));
        }

        $this->save(new FavoriteTrack($other, $notMine));
        $this->listen($this->user, $old, '-100 days');
        $this->listen($this->user, $recent, '-100 days', '-2 days');
        $this->listen($other, $old, 'now');

        self::assertSame(['Jamais', 'Vieux'], $this->titles(Preset::Forgotten->playlist($this->user)));
        self::assertSame(['Récent', 'Vieux'], $this->titles(Preset::Top->playlist($this->user)));
        self::assertSame(['Pas à moi'], $this->titles((new SmartPlaylist($this->user))->setFavorite(false)));

        $unheard = $this->titles(Preset::Unheard->playlist($this->user));
        sort($unheard);
        self::assertSame(['Jamais', 'Pas à moi'], $unheard);
        self::assertSame(['Récent'], $this->titles((new SmartPlaylist($this->user))->setMinListens(2)));
    }

    public function testFollowsTheGenreTheLengthAndTheDate(): void
    {
        [$rock, $pop, $jazz] = [$this->genre('Rock'), $this->genre('Pop'), $this->genre('Jazz')];
        $this->track($this->user, 'A rock court', genre: $rock, duration: 179);
        $both = $this->track($this->user, 'B rock pop', genre: $rock, duration: 180);
        $both->addGenre($pop);
        $this->track($this->user, 'C jazz', genre: $jazz, duration: 301);
        $old = $this->track($this->user, 'D sans genre', duration: 300);
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement('UPDATE track SET created_at = ? WHERE id = ?', [(new \DateTimeImmutable('-2 years'))->format('Y-m-d'), $old->getId()]);

        $by = fn () => (new SmartPlaylist($this->user))->setSort(SmartSort::Title);

        self::assertSame(['A rock court', 'B rock pop'], $this->titles($by()->addGenre($rock)->addGenre($pop)));
        self::assertSame(['A rock court'], $this->titles($by()->setLength(TrackLength::Short)));
        self::assertSame(['B rock pop', 'D sans genre'], $this->titles($by()->setLength(TrackLength::Medium)));
        self::assertSame(['C jazz'], $this->titles($by()->setLength(TrackLength::Long)));

        foreach (AddedPeriod::cases() as $period) {
            self::assertSame(['A rock court', 'B rock pop', 'C jazz'], $this->titles($by()->setAdded($period)));
        }

        // Every rule counts, not one of them.
        self::assertSame(['B rock pop'], $this->titles($by()->addGenre($rock)->setLength(TrackLength::Medium)));
    }

    public function testFollowsTheSliders(): void
    {
        // From the calmest and slowest to the most energetic and fastest; the last one isn't measured.
        for ($i = 0; $i <= 100; ++$i) {
            $this->track($this->user, sprintf('T%03d', $i))->setMood(new Mood(intdiv($i, 2) + 20, 60 + $i));
        }

        $loved = $this->track($this->user, 'Z pas mesuré');
        $this->em()->flush();
        $this->listen($this->user, $loved, '-3 days', '-2 days');
        $this->listen($this->user('Camille'), $loved, '-1 day');
        $by = fn () => (new SmartPlaylist($this->user))->setSort(SmartSort::Title)->setSize(200);

        $calm = $this->titles($by()->setEnergy(0));
        self::assertSame(['T000', 'T021'], [$calm[0], end($calm)]);
        self::assertSame(['T080', 'T100'], [($fast = $this->titles($by()->setPace(100)))[0], end($fast)]);
        self::assertSame(['T030', 'T070'], [($middle = $this->titles($by()->setPace(50)))[0], end($middle)]);
        // Nothing is both: the nearest ones.
        self::assertCount(MoodFilter::FEWEST, $this->titles($by()->setEnergy(0)->setPace(100)));

        self::assertNotContains('Z pas mesuré', $this->titles($by()->setDiscovery(100)));
        self::assertContains('Z pas mesuré', $this->titles($by()->setDiscovery(0)));
    }

    public function testFindsAndKeepsAMood(): void
    {
        $rock = $this->genre('Rock');
        $this->track($this->user, 'Calme', genre: $rock)->setMood(new Mood(10, 80));
        $this->track($this->user, 'Fort', genre: $rock)->setMood(new Mood(90, 80));
        $this->track($this->user, 'Ailleurs')->setMood(new Mood(10, 80));
        $this->track($this->user, 'Pas mesuré', genre: $rock);
        $this->em()->flush();
        $this->browser->loginUser($this->user);

        $rules = ['name' => '', 'energy' => '0', 'pace' => '', 'discovery' => '', 'genres' => [$rock->getId()], 'sort' => 'title', 'size' => '50'];
        $preview = $this->preview($rules);
        self::assertSame([['Calme', 'Fort'], 2, 1], [array_column($preview['tracks'], 'title'), $preview['matching'], $preview['unmeasured']]);
        self::assertSame(0, $this->preview(['energy' => ''] + $rules)['unmeasured']);
        self::assertCount(2, $this->preview(['sort' => 'nimporte', 'pace' => 'abc'] + $rules)['tracks']);
        self::assertSame(0, $this->howMany(SmartPlaylist::class));

        // The sliders of the player.
        $form = $this->browser->request('GET', '/playlists/smart/mood')->selectButton('Garder')->form();
        $form['smart_playlist[name]'] = 'Tranquille';
        $form['smart_playlist[energy]'] = '30';
        $this->browser->submit($form);
        $page = $this->browser->followRedirect();
        self::assertStringContainsString('Plutôt calmes. Ordre : au hasard', $page->text());
        self::assertStringContainsString('1 titre pas encore mesuré', $page->text());
        $form = $this->browser->click($page->selectLink('Régler')->link())->selectButton('Enregistrer')->form();
        self::assertSame(['30', ''], [$form['smart_playlist[energy]']->getValue(), $form['smart_playlist[pace]']->getValue()]);
    }

    private function preview(array $rules): array
    {
        $this->browser->request('GET', '/playlists/smart/preview?'.http_build_query(['smart_playlist' => $rules, 'draw' => 'a']));

        return json_decode($this->browser->getResponse()->getContent(), true);
    }

    public function testStopsAtItsSizeAndKeepsTheOrderOfTheDay(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            $this->track($this->user, "Titre $i");
        }

        $playlist = $this->save((new SmartPlaylist($this->user))->setName('Hasard')->setSort(SmartSort::Random)->setSize(25));
        $list = $this->service()->list($playlist);

        self::assertSame([25, 30, 25 * 200], [count($list->ids), $list->matching, $list->seconds]);
        self::assertEquals($list, $this->service()->list($playlist));
        $sorted = $list->ids;
        sort($sorted);
        self::assertNotSame($sorted, $list->ids);
    }

    public function testCreatesEditsAndDeletesOne(): void
    {
        $genre = $this->genre('Rock');
        $this->track($this->user, 'Faint', genre: $genre);
        $this->browser->loginUser($this->user);

        $form = $this->browser->request('GET', '/playlists/smart/new?preset=forgotten')->selectButton('Créer')->form();
        self::assertSame(['Favoris oubliés', '1', '90'], [$form['smart_playlist[name]']->getValue(), $form['smart_playlist[favorite]']->getValue(), $form['smart_playlist[unheardDays]']->getValue()]);

        $form['smart_playlist[favorite]'] = '';
        $form['smart_playlist[genres]'][0]->tick();
        $this->browser->submit($form);
        $page = $this->browser->followRedirect();
        self::assertStringContainsString('Rock · pas écoutés depuis 3 mois. Ordre', $page->text());
        self::assertStringContainsString('Faint', $page->filter('.track-list')->text());
        self::assertStringContainsString('Favoris oubliés', $this->browser->request('GET', '/playlists')->filter('.mix-row')->text());

        $edit = $this->browser->click($page->selectLink('Régler')->link())->selectButton('Enregistrer')->form(['smart_playlist[name]' => '', 'smart_playlist[favorite]' => '0']);
        $this->browser->submit($edit);
        self::assertResponseStatusCodeSame(422);
        $edit['smart_playlist[name]'] = 'Autre nom';
        $this->browser->submit($edit);
        $page = $this->browser->followRedirect();
        self::assertStringContainsString('Hors favoris', $page->text());

        $this->browser->submit($page->selectButton('Supprimer')->form());
        self::assertResponseRedirects('/playlists');
        self::assertSame([0, 1], [$this->howMany(SmartPlaylist::class), $this->howMany(Track::class)]);
    }

    public function testNobodyElseSeesIt(): void
    {
        $playlist = $this->save(Preset::Fresh->playlist($this->user));
        $this->browser->loginUser($this->user('Camille', true));

        self::assertCount(0, $this->browser->request('GET', '/playlists')->filter('a[href="/playlists/smart/'.$playlist->getId().'"]'));

        foreach (['', '/edit', '/play'] as $page) {
            $this->browser->request('GET', '/playlists/smart/'.$playlist->getId().$page);
            self::assertResponseStatusCodeSame(404);
        }

        $this->browser->request('POST', '/playlists/smart/'.$playlist->getId().'/delete');
        self::assertResponseStatusCodeSame(404);
    }

    public function testIsInTheMusicApps(): void
    {
        $this->track($this->user, 'Faint');
        $playlist = $this->save(Preset::Fresh->playlist($this->user));
        $other = $this->user('Camille');
        $id = 'sp-'.$playlist->getId();

        foreach ([$this->user, $other] as $user) {
            $this->passwords[$user->getId()] = self::getContainer()->get(AppPassword::class)->renew($user);
        }

        $this->em()->flush();

        self::assertSame([$id], array_column($this->call($this->user, 'getPlaylists')['playlists']['playlist'], 'id'));
        self::assertSame(['Faint'], array_column($this->call($this->user, 'getPlaylist', $id)['playlist']['entry'], 'title'));
        self::assertSame('ok', $this->call($other, 'ping')['status']);
        self::assertSame([], $this->call($other, 'getPlaylists')['playlists']['playlist'] ?? []);
        self::assertSame(70, $this->call($other, 'getPlaylist', $id)['error']['code']);
    }

    private function call(User $user, string $method, string $id = ''): array
    {
        $this->browser->request('GET', "/rest/$method?".http_build_query(['u' => $user->getEmail(), 'p' => $this->passwords[$user->getId()], 'v' => '1.16.1', 'c' => 'test', 'f' => 'json', 'id' => $id]));

        return json_decode($this->browser->getResponse()->getContent(), true)['subsonic-response'];
    }

    private function listen(User $user, Track $track, string ...$dates): void
    {
        foreach ($dates as $date) {
            $this->save((new Listen(new \DateTimeImmutable($date)))->setUser($user)->setTrack($track));
        }
    }

    /** @return list<string> */
    private function titles(SmartPlaylist $playlist): array
    {
        return array_map(fn (int $id) => $this->em()->find(Track::class, $id)->getTitle(), $this->service()->list($playlist)->ids);
    }

    private function service(): SmartTracks
    {
        return self::getContainer()->get(SmartTracks::class);
    }
}
