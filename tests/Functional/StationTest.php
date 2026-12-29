<?php

namespace App\Tests\Functional;

use App\Account\Entity\User;
use App\History\Entity\Listen;
use App\Library\Entity\FavoriteTrack;
use App\Library\Entity\Track;
use App\Playback\Entity\OutsideSuggestion;
use App\Playback\Outside\OutsideTracks;
use App\Tests\Support\AppTestCase;

// The tiles of the home page, and what each plays.
final class StationTest extends AppTestCase
{
    public function testPlaysTheWholeLibraryAtRandomWithoutEnd(): void
    {
        $user = $this->user();
        $tracks = $this->tracks($user, 'Titre', 30);
        $this->browser->loginUser($user);

        $start = $this->play('random');
        self::assertCount(20, $start['tracks']);
        self::assertTrue($start['origin']['endless']);

        $queued = array_column($start['tracks'], 'id');
        $next = array_column($this->get('/stations/random/more?queued='.implode(',', $queued)), 'id');
        self::assertCount(9, $next);
        // Half the library before a track comes back.
        self::assertSame([], array_intersect($next, array_slice($queued, -15)));
        self::assertCount(9, $this->get('/stations/random/more?queued='.implode(',', array_map(fn (Track $track) => $track->getId(), $tracks))));
    }

    public function testMixesDiscoveriesUnlessTheAccountDoesntWantThem(): void
    {
        $user = $this->user();
        $tracks = $this->tracks($user, 'Nôtre', 10);
        $this->outside($user, $tracks[9], 'Inconnue');
        $this->browser->loginUser($user);

        self::assertSame('Inconnue', $this->titles('mixed')[2]);
        self::assertSame(['Inconnue'], $this->titles('fresh'));
        self::assertNotContains('Inconnue', $this->titles('random'));
        self::assertSame(['Inconnue'], array_column($this->get('/stations/mixed/more?queued=&outside=2'), 'title'));
        self::assertSame([], $this->get('/stations/mixed/more?queued=&outside=0'));
        self::assertContains('Que des découvertes', $this->tiles());

        $user = $this->em()->find(User::class, $user->getId());
        $user->setDiscoveries(false);
        $this->em()->flush();
        $this->browser->loginUser($user);

        self::assertNotContains('Inconnue', $this->titles('mixed'));
        self::assertSame([], $this->titles('fresh'));
        self::assertNotContains('Que des découvertes', $this->tiles());
        self::assertNotContains('Hasard et découvertes', $this->tiles());
    }

    public function testKnowsWhatWasLeftAsideNeverHeardAndLovedByOthers(): void
    {
        [$user, $other] = [$this->user(), $this->user('Camille')];
        $old = $this->tracks($user, 'Vieux', 5);
        $recent = $this->tracks($user, 'Récent', 5);
        $loved = $this->tracks($user, 'Aimé', 5);
        $once = $this->track($user, 'Une fois');

        foreach ($old as $track) {
            $this->listen($user, $track, '-100 days', '-90 days');
        }

        foreach ($recent as $track) {
            $this->listen($user, $track, '-100 days', '-90 days', '-3 days');
            $this->save(new FavoriteTrack($other, $track));
        }

        foreach ($loved as $track) {
            $this->save(new FavoriteTrack($other, $track));
        }

        $this->listen($user, $once, '-90 days');
        $this->browser->loginUser($user);

        self::assertEqualsCanonicalizing(['Vieux 1', 'Vieux 2', 'Vieux 3', 'Vieux 4', 'Vieux 5'], $this->titles('long-ago'));
        self::assertEqualsCanonicalizing(['Aimé 1', 'Aimé 2', 'Aimé 3', 'Aimé 4', 'Aimé 5'], $this->titles('never'));
        self::assertEqualsCanonicalizing(['Aimé 1', 'Aimé 2', 'Aimé 3', 'Aimé 4', 'Aimé 5'], $this->titles('others'));
        // A list, with an end.
        self::assertSame([], $this->get('/stations/never/more?queued='));
    }

    public function testKnowsTheHabitsOfTheMoment(): void
    {
        $user = $this->user();
        $now = $this->tracks($user, 'Maintenant', 5);
        $this->tracks($user, 'Autre', 5);

        foreach ($now as $track) {
            $this->listen($user, $track, '-7 days', '-3 days');
        }

        $this->listen($user, $this->track($user, 'Plus tard'), '-7 days +8 hours');
        $this->browser->loginUser($user);

        self::assertEqualsCanonicalizing(['Maintenant 1', 'Maintenant 2', 'Maintenant 3', 'Maintenant 4', 'Maintenant 5'], $this->titles('habits'));
    }

    public function testRisesFromTheCalmestToTheLoudest(): void
    {
        $user = $this->user();

        foreach ($this->tracks($user, 'Titre', 40) as $i => $track) {
            $track->setMood(new \App\Library\Mood\Mood(($i * 37) % 100, null));
        }

        $this->em()->flush();
        $this->track($user, 'Pas mesuré');
        $this->browser->loginUser($user);
        $ids = array_column($this->play('rising')['tracks'], 'id');
        $energies = array_map(fn (int $id) => $this->em()->find(Track::class, $id)->getEnergy(), $ids);
        $sorted = $energies;
        sort($sorted);

        self::assertCount(18, $ids); // of 200 s: an hour
        self::assertSame($sorted, $energies);
        self::assertGreaterThan(80, end($energies) - $energies[0]);
    }

    public function testEachAccountCanDoWithoutThem(): void
    {
        [$user, $other] = [$this->user(), $this->user('Camille')];
        $this->tracks($user, 'Titre', 12);
        $this->browser->loginUser($user);

        self::assertSame(['Au hasard', 'Hasard et découvertes', 'Que des découvertes', 'Jamais écoutés'], $this->tiles());
        self::assertSelectorNotExists('[data-controller=discover]');

        // The tracks at random are back.
        $this->switch(false);
        self::assertSame([], $this->tiles());
        self::assertSelectorCount(8, '[data-controller=discover] .track-card');

        $this->browser->request('POST', '/stations', ['on' => '1']);
        self::assertResponseStatusCodeSame(403);

        $this->browser->loginUser($this->em()->find(User::class, $other->getId()));
        self::assertCount(4, $this->tiles());

        $this->browser->loginUser($this->em()->find(User::class, $user->getId()));
        $this->switch(true);
        self::assertCount(4, $this->tiles());
    }

    public function testIsKeptWithTheQueue(): void
    {
        $user = $this->user();
        $track = $this->track($user);
        $this->browser->loginUser($user);
        $state = ['queue' => [$track->getId()], 'sourceQueue' => [$track->getId()], 'radio' => null];

        foreach (['random' => 'Au hasard', 'habits' => 'Tes habitudes', 'inconnue' => null] as $station => $title) {
            self::assertSame(204, $this->postJson('/playback/state', ['station' => $station, '_token' => $this->playerToken()] + $state));
            self::assertSame($title, $this->get('/playback/state')['station']['title'] ?? null);
        }

        $this->browser->request('GET', '/stations/inconnue');
        self::assertResponseStatusCodeSame(404);
    }

    /** @return list<Track> */
    private function tracks(User $user, string $title, int $count): array
    {
        return array_map(fn (int $i) => $this->track($user, "$title $i"), range(1, $count));
    }

    private function listen(User $user, Track $track, string ...$dates): void
    {
        foreach ($dates as $date) {
            $this->save((new Listen(new \DateTimeImmutable($date)))->setUser($user)->setTrack($track));
        }
    }

    private function outside(User $user, Track $seed, string $title): void
    {
        $track = $this->track($user, $title)->passThrough(OutsideTracks::fileUntil());
        $this->save(new OutsideSuggestion($seed, $track));
    }

    private function switch(bool $on): void
    {
        $token = $this->browser->request('GET', '/')->filter('#stations [name=_csrf_token]')->attr('value');
        $this->browser->request('POST', '/stations', ['_csrf_token' => $token] + ($on ? ['on' => '1'] : []));
        self::assertResponseRedirects('/');
    }

    /** @return list<string> */
    private function tiles(): array
    {
        return $this->browser->request('GET', '/')->filter('.station-grid .track-title')->each(fn ($title) => $title->text());
    }

    private function play(string $station): array
    {
        return $this->get("/stations/$station");
    }

    /** @return list<string> */
    private function titles(string $station): array
    {
        return array_column($this->play($station)['tracks'], 'title');
    }

    private function get(string $url): array
    {
        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return json_decode($this->browser->getResponse()->getContent(), true);
    }
}
