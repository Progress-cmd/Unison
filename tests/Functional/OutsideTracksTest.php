<?php

namespace App\Tests\Functional;

use App\Account\Entity\User;
use App\Account\Service\AccountRemover;
use App\Admin\Maintenance\MediaCheck;
use App\History\Entity\Listen;
use App\Import\Exception\VideoUnavailableException;
use App\Import\Message\RepairTrack;
use App\Import\Service\TrackImporter;
use App\Import\Service\YouTubeMusicSearch;
use App\Library\Entity\Artist;
use App\Library\Entity\Track;
use App\Library\Message\FindArtistPicture;
use App\Library\Message\MeasureMood;
use App\Library\Passing\PassingTracks;
use App\Library\Repository\ArtistRepository;
use App\Playback\Entity\OutsideHearing;
use App\Playback\Entity\OutsideSuggestion;
use App\Playback\Message\FindOutsideTracks;
use App\Playback\MessageHandler\FindOutsideTracksHandler;
use App\Playback\Outside\OutsideCleaner;
use App\Tests\Support\AppTestCase;

// The tracks from outside the library that the radio brings.
final class OutsideTracksTest extends AppTestCase
{
    public function testAreInTheRadioOnly(): void
    {
        $user = $this->user(admin: true);
        $genre = $this->genre('Rock');
        $seed = $this->track($user, 'Départ', genre: $genre);

        for ($i = 1; $i <= 10; ++$i) {
            $this->track($user, "Nôtre $i", genre: $genre);
        }

        $outside = $this->outside($user, $seed, 'Inconnue', $this->artist('Nouveau Groupe'));
        $this->browser->loginUser($user);
        $this->forgetSent();

        // Two of ours, then it.
        $radio = $this->radio($seed);
        self::assertCount(9, $radio);
        self::assertSame(['Inconnue'], array_column(array_filter($radio, fn (array $track) => $track['outside']), 'title'));
        self::assertSame('Inconnue', $radio[2]['title']);
        self::assertSame([], $radio[2]['artistLinks']);
        self::assertSame([FindOutsideTracks::class], $this->sent('background'));

        // Already queued: not twice.
        self::assertNotContains('Inconnue', array_column($this->radio($seed, $outside), 'title'));

        // Nowhere else, nor its artist.
        foreach (['/library', '/library/artists', '/import?q=Inconnue', '/admin/content', '/admin/content?q=Nouveau'] as $page) {
            $this->browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            self::assertStringNotContainsString('Nouveau Groupe', (string) $this->browser->getResponse()->getContent(), $page);
        }

        self::assertSame(11, $this->howMany(Track::class));
        $this->browser->request('GET', '/artists/'.$outside->getArtists()->first()->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testComeAloneForTheQueueAlreadyThere(): void
    {
        $user = $this->user();
        $seed = $this->track($user);
        $this->browser->loginUser($user);
        $ask = function (int $count, string $queued = '') use ($seed): array {
            $this->browser->request('GET', "/radio/outside?seeds={$seed->getId()}&queued=$queued&count=$count");

            return array_column($this->json(), 'title');
        };

        // None yet, already asked for.
        $this->forgetSent();
        self::assertSame([], $ask(3));
        self::assertSame([], $this->sent('background'));

        $first = $this->outside($user, $seed, 'Première');
        $this->outside($user, $seed, 'Deuxième');
        self::assertSame([], $ask(0));
        self::assertSame(['Première'], $ask(1));
        self::assertContains(FindOutsideTracks::class, $this->sent('background'));
        self::assertSame(['Deuxième'], $ask(3, (string) $first->getId()));
    }

    public function testStayOutWhenTheAccountDoesntWantThem(): void
    {
        [$user, $other] = [$this->user(), $this->user('Camille')];
        $seed = $this->track($user);
        $this->track($user, 'Nôtre');
        $this->outside($user, $seed, 'Inconnue');
        $this->browser->loginUser($user);
        self::assertSame(204, $this->postJson('/radio/discoveries', ['on' => false, '_token' => $this->playerToken()]));

        $this->browser->loginUser($this->em()->find(User::class, $user->getId()));
        self::assertSame(['Nôtre'], array_column($this->radio($seed), 'title'));
        self::assertNotContains(FindOutsideTracks::class, $this->sent('background'));

        $this->browser->loginUser($this->em()->find(User::class, $other->getId()));
        self::assertContains('Inconnue', array_column($this->radio($seed), 'title'));
    }

    public function testKeepTheirPlaceInTheQueueAndTheListens(): void
    {
        $user = $this->user();
        $outside = $this->outside($user, $this->track($user), 'Inconnue');
        $this->browser->loginUser($user);

        self::assertSame(204, $this->postJson('/playback/state', ['queue' => [$outside->getId()], 'sourceQueue' => [$outside->getId()], '_token' => $this->playerToken()]));
        $this->browser->request('GET', '/playback/state');
        self::assertTrue($this->json()['queue'][0]['outside']);

        self::assertSame(204, $this->postJson('/listens', ['track' => $outside->getId(), '_token' => $this->playerToken()]));
        $this->browser->request('GET', '/history');
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('.track-title', 'Inconnue');
        self::assertAnySelectorTextContains('.track-outside', 'Découverte');
    }

    public function testStaysOnceListenedToInFullOnTwoDays(): void
    {
        [$user, $other] = [$this->user(), $this->user('Camille')];
        $outside = $this->outside($user, $this->track($user), 'Inconnue');
        $this->browser->loginUser($user);

        // Twice the same day is once.
        self::assertFalse($this->hear($outside, true));
        self::assertFalse($this->hear($outside, true));
        self::assertSame(1, $this->howMany(OutsideHearing::class));
        self::assertSame(1, $this->howMany(Track::class));

        $this->em()->getConnection()->executeStatement('UPDATE outside_hearing SET heard_on = heard_on - INTERVAL 5 DAY');
        $this->browser->loginUser($other);
        self::assertTrue($this->hear($outside, true));

        self::assertSame(2, $this->howMany(Track::class));
        self::assertSame($other->getId(), $this->em()->find(Track::class, $outside->getId())->getAddedBy()->getId());
    }

    public function testIsNoLongerOfferedOnceSkipped(): void
    {
        [$user, $other] = [$this->user(), $this->user('Camille')];
        $seed = $this->track($user);
        $outside = $this->outside($user, $seed, 'Inconnue');

        $this->browser->loginUser($user);
        self::assertFalse($this->hear($outside, false));
        self::assertSame([], $this->radio($seed));

        // To that account only.
        $this->browser->loginUser($other);
        self::assertSame(['Inconnue'], array_column($this->radio($seed), 'title'));
    }

    public function testStaysAsAFavouriteOrInAPlaylist(): void
    {
        $user = $this->user();
        $seed = $this->track($user);
        [$loved, $listed] = [$this->outside($user, $seed, 'Aimée'), $this->outside($user, $seed, 'Rangée')];
        $playlist = $this->playlist($user, 'Voiture');
        $this->browser->loginUser($user);
        $this->forgetSent();

        $this->browser->request('POST', '/favorites/toggle', ['track' => $loved->getId(), '_csrf_token' => $this->playerToken()]);
        self::assertResponseRedirects();
        self::assertEqualsCanonicalizing([MeasureMood::class, FindArtistPicture::class], $this->sent('background'));
        $this->browser->request('GET', '/favorites/state?track='.$loved->getId());
        self::assertSame(['favorite' => true, 'outside' => false], $this->json());

        // From its sheet, as the player does.
        $sheet = $this->browser->request('GET', "/tracks/{$listed->getId()}/playlists");
        $this->browser->request('POST', "/playlists/{$playlist->getId()}/tracks", ['track' => $listed->getId(), '_csrf_token' => $sheet->filter('[action="/playlists/'.$playlist->getId().'/tracks"] [name=_csrf_token]')->attr('value')]);
        self::assertResponseRedirects();
        $this->browser->request('GET', "/playlists/{$playlist->getId()}");
        self::assertAnySelectorTextContains('.track-title', 'Rangée');
        self::assertSame(3, $this->howMany(Track::class));
    }

    public function testLosesItsFileButNotItsTrace(): void
    {
        $user = $this->user();
        $outside = $this->outside($user, $seed = $this->track($user), 'Inconnue', until: '-1 day');
        $fresh = $this->outside($user, $seed, 'Récente');
        $this->save((new Listen())->setUser($user)->setTrack($outside));

        self::assertSame(1, self::getContainer()->get(OutsideCleaner::class)->clean());
        self::assertFalse($outside->isPlayable());
        self::assertTrue($fresh->isPlayable());

        $this->browser->loginUser($user);
        $this->browser->request('GET', '/history');
        self::assertSelectorExists('.track > .icon-btn[disabled]');

        // Kept all the same: its file is downloaded again.
        $this->browser->request('POST', '/favorites/toggle', ['track' => $outside->getId(), '_csrf_token' => $this->playerToken()]);
        self::assertContains(RepairTrack::class, $this->sent('async'));
    }

    public function testArentLostWithWhatSurroundsThem(): void
    {
        [$user, $heir] = [$this->user(), $this->user('Camille')];
        $outside = $this->outside($user, $this->track($user), 'Inconnue', $this->artist('Nouveau Groupe'));

        // Neither orphans, nor to repair.
        self::assertSame(1, self::getContainer()->get(MediaCheck::class)->report()['passing']);
        self::assertNotContains('Inconnue', array_map(fn (Track $track) => $track->getTitle(), self::getContainer()->get(MediaCheck::class)->report()['missingAudio']));

        $artists = self::getContainer()->get(ArtistRepository::class);
        $artists->removeOrphans();
        self::assertSame($outside->getArtists()->first(), $artists->findOrCreate('Nouveau Groupe'));

        self::getContainer()->get(AccountRemover::class)->remove($user, $heir);
        $this->em()->clear();
        $all = self::getContainer()->get(PassingTracks::class)->including(fn () => $this->em()->getRepository(Track::class)->findAll());
        self::assertSame([$heir->getId(), $heir->getId()], array_map(fn (Track $track) => $track->getAddedBy()->getId(), $all));
        self::assertSame(1, $this->howMany(Artist::class));
    }

    public function testTheWorkerBringsOnesWeDontHave(): void
    {
        $user = $this->user();
        $seed = $this->track($user, 'Départ', $this->artist('Linkin Park'));
        $seed->setSourceUrl('https://www.youtube.com/watch?v=seed-seed-1');
        $this->track($user, 'Chop Suey!', $this->artist('System Of A Down'));
        $refused = $this->outside($user, $seed, 'Refusée')->setSourceUrl('https://www.youtube.com/watch?v=refused-001');
        $this->save(new OutsideHearing($refused, $user, new \DateTimeImmutable('-3 days'), false));

        $song = fn (string $id, string $title, string $artist, int $duration = 200) => ['id' => $id, 'url' => 'https://www.youtube.com/watch?v='.$id, 'title' => $title, 'artist' => $artist, 'duration' => $duration];
        $music = $this->createStub(YouTubeMusicSearch::class);
        $music->method('similar')->willReturn([
            $song('same-artist', 'Runaway', 'Linkin Park'),
            $song('other-video', 'Chop suey', 'System of a Down & Someone'),
            $song('refused-001', 'Refusée', 'Quelqu\'un'),
            $song('whole-gig-1', 'Le concert', 'Autre', 5000),
            $song('unavailable', 'Bloquée', 'Bloqués'),
            $song('refused-403', 'Refusée une fois', 'Un autre'),
            $song('the-good-01', 'Last Resort', 'Papa Roach'),
        ]);
        $asked = [];
        $importer = $this->createStub(TrackImporter::class);
        $importer->method('importPassing')->willReturnCallback(function (string $url) use (&$asked, $user): Track {
            $asked[] = substr($url, -11);

            if (str_ends_with($url, 'unavailable')) {
                throw new VideoUnavailableException('Vidéo bloquée dans ce pays');
            }

            if (str_ends_with($url, 'refused-403')) {
                throw new \RuntimeException('YouTube a refusé le téléchargement (403)');
            }

            return $this->track($user, 'Last Resort', $this->artist('Papa Roach'))->passThrough(new \DateTimeImmutable('+30 days'));
        });
        self::getContainer()->set(YouTubeMusicSearch::class, $music);
        self::getContainer()->set(TrackImporter::class, $importer);
        self::getContainer()->get('cache.app')->clear();
        $this->forgetSent();

        self::getContainer()->get(FindOutsideTracksHandler::class)(new FindOutsideTracks($user->getId(), [$seed->getId()]));

        self::assertSame(['unavailable', 'refused-403', 'the-good-01'], $asked);
        // More are missing: once more, after the imports.
        self::assertContains(FindOutsideTracks::class, $this->sent('background'));
        $this->browser->loginUser($user);
        self::assertContains('Last Resort', array_column($this->radio($seed), 'title'));
    }

    private function outside(User $user, Track $seed, string $title, ?Artist $artist = null, string $until = '+30 days'): Track
    {
        $track = $this->track($user, $title, $artist);
        $track->passThrough(new \DateTimeImmutable($until));
        $this->save(new OutsideSuggestion($seed, $track));

        return $track;
    }

    private function hear(Track $track, bool $inFull): bool
    {
        self::assertSame(200, $this->postJson('/listens/outside', ['track' => $track->getId(), 'inFull' => $inFull, '_token' => $this->playerToken()]));

        return $this->json()['kept'];
    }

    private function radio(Track $seed, Track ...$queued): array
    {
        $this->browser->request('GET', "/radio?seeds={$seed->getId()}&queued=".implode(',', array_map(fn (Track $track) => $track->getId(), $queued)));

        return $this->json();
    }

    private function json(): array
    {
        return json_decode((string) $this->browser->getResponse()->getContent(), true);
    }

    // What setting the test up sent to the worker.
    private function forgetSent(): void
    {
        self::getContainer()->get('messenger.transport.background')->reset();
    }

    /** @return list<class-string> what the last request sent to the worker */
    private function sent(string $transport): array
    {
        return array_map(fn ($envelope) => $envelope->getMessage()::class, self::getContainer()->get("messenger.transport.$transport")->getSent());
    }
}
