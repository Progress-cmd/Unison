<?php

namespace App\Tests\Functional;

use App\Account\Entity\User;
use App\Admin\Entity\ErrorReport;
use App\Import\Entity\ImportJob;
use App\Import\Enum\ImportStatus;
use App\Import\Message\ImportSpotifySong;
use App\Import\MessageHandler\ImportSpotifySongHandler;
use App\Import\Service\TrackImporter;
use App\Import\Service\YouTubeMusicSearch;
use App\Import\Spotify\SpotifyEmbed;
use App\Playlist\Entity\Playlist;
use App\Playlist\Entity\PlaylistTrack;
use App\Tests\Support\AppTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SpotifyTest extends AppTestCase
{
    private const CODE = '37i9dQZF1DX4UtSsGT1Sbe';
    private const PAGE = '/import/spotify/playlist/'.self::CODE;

    public function testALinkInTheSearchOrSharedLeadsToThePlaylist(): void
    {
        $this->browser->loginUser($this->user());

        foreach (['q', 'share_text'] as $field) {
            $this->browser->request('GET', '/import', [$field => 'https://open.spotify.com/intl-fr/playlist/'.self::CODE.'?si=1']);
            self::assertResponseRedirects(self::PAGE);
        }
    }

    public function testATrackIsSearchedByItsName(): void
    {
        $this->browser->loginUser($this->user());
        $this->spotify(['name' => 'Get Lucky', 'artists' => [['name' => 'Daft Punk'], ['name' => 'Pharrell Williams']]]);
        $this->browser->request('GET', '/import', ['q' => 'https://open.spotify.com/track/'.self::CODE]);
        $this->browser->followRedirect();

        self::assertResponseRedirects('/import?q=Get%20Lucky%20Daft%20Punk');
    }

    public function testShowsWhatIsMissing(): void
    {
        $user = $this->user();
        $this->track($user, 'Hurt', $this->artist('Queen'));
        $this->browser->loginUser($user);
        $this->spotify($this->threeSongs());
        $this->browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Ma liste');
        self::assertSelectorTextContains('.spotify-count', '2 titres à importer, 1 déjà dans la bibliothèque');
        self::assertSelectorTextContains('.spotify-songs', 'Alpha');
    }

    public function testFillsThePlaylistInTheOrderOfSpotify(): void
    {
        $user = $this->user();
        $this->track($user, 'Hurt', $this->artist('Queen'));
        $this->browser->loginUser($user);
        $this->spotify($this->threeSongs());
        $youTube = $this->createStub(YouTubeMusicSearch::class);
        $youTube->method('search')->willReturnCallback(fn (string $query) => [
            ['id' => 'x', 'url' => 'https://www.youtube.com/watch?v='.strtok($query, ' '), 'title' => strtok($query, ' '), 'artist' => 'Queen', 'duration' => 201],
        ]);
        $importer = $this->createStub(TrackImporter::class);
        $importer->method('import')->willReturnCallback(fn (string $url, User $by) => $this->track($by, substr($url, -5)));
        self::getContainer()->set(YouTubeMusicSearch::class, $youTube);
        self::getContainer()->set(TrackImporter::class, $importer);

        $this->browser->request('GET', self::PAGE);
        $this->browser->submitForm('Importer');

        $playlist = $this->em()->getRepository(Playlist::class)->findOneBy(['name' => 'Ma liste']);
        self::assertResponseRedirects('/playlists/'.$playlist->getId());
        self::assertSame(['Hurt'], $this->titles($playlist));

        // The last one first: each has its place already.
        $messages = $this->waiting();
        self::assertCount(2, $messages);

        foreach (array_reverse($messages) as $message) {
            self::getContainer()->get(ImportSpotifySongHandler::class)($message);
        }

        self::assertSame(['Alpha', 'Hurt', 'Gamma'], $this->titles($playlist));
        self::assertSame(2, $this->howMany(ImportJob::class, ['status' => ImportStatus::Done]));
    }

    public function testAddsToAPlaylistWithoutRepeating(): void
    {
        $user = $this->user();
        $hurt = $this->track($user, 'Hurt', $this->artist('Queen'));
        $playlist = $this->playlist($user, 'Ma liste', $this->track($user, 'Avant'), $hurt);
        $this->browser->loginUser($user);
        $this->spotify($this->threeSongs());
        $crawler = $this->browser->request('GET', self::PAGE);

        // The one of the same name is proposed.
        self::assertSame((string) $playlist->getId(), $crawler->filter('option[selected]')->attr('value'));
        $this->browser->submitForm('Importer');

        self::assertSame(1, $this->howMany(Playlist::class));
        self::assertSame(['Hurt', 'Avant'], $this->titles($playlist));
        self::assertGreaterThan(2, $this->waiting()[0]->position);
    }

    public function testThePlaylistOfSomeoneElseIsRefused(): void
    {
        $theirs = $this->playlist($this->user('Sam'), 'La sienne');
        $this->browser->loginUser($this->user());
        $this->spotify($this->threeSongs());
        $token = $this->browser->request('GET', self::PAGE)->filter('.spotify-import [name=_csrf_token]')->attr('value');
        $this->browser->request('POST', self::PAGE, ['playlist' => $theirs->getId(), '_csrf_token' => $token]);

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->titles($theirs));
    }

    public function testASongNotFoundIsSaidWithoutAnError(): void
    {
        $user = $this->user();
        $playlist = $this->playlist($user, 'Ma liste');
        $this->browser->loginUser($user);
        $this->spotify($this->threeSongs());
        $youTube = $this->createStub(YouTubeMusicSearch::class);
        $youTube->method('search')->willReturn([]);
        self::getContainer()->set(YouTubeMusicSearch::class, $youTube);
        $this->browser->request('GET', self::PAGE);
        $this->browser->submitForm('Importer');
        self::getContainer()->get(ImportSpotifySongHandler::class)($this->waiting()[0]);

        self::assertSame('Introuvable sur YouTube Music.', $this->em()->getRepository(ImportJob::class)->findOneBy(['status' => ImportStatus::Failed])->getError());
        self::assertSame(0, $this->howMany(ErrorReport::class));
        self::assertNotContains('Alpha', $this->titles($playlist));
    }

    public function testAPrivatePlaylistIsExplained(): void
    {
        $this->browser->loginUser($this->user());
        $this->answer(['status' => 404]);
        $this->browser->request('GET', self::PAGE);

        self::assertResponseRedirects('/import');
        $this->browser->followRedirect();
        self::assertStringContainsString('rends-la publique', $this->browser->getResponse()->getContent());
        self::assertSame(0, $this->howMany(ErrorReport::class));
    }

    // The day Spotify changes its page.
    public function testAnUnknownPageIsReported(): void
    {
        $this->browser->loginUser($this->user());
        $this->answer([]);
        $this->browser->request('GET', self::PAGE);

        self::assertResponseRedirects('/import');
        self::assertSame(1, $this->howMany(ErrorReport::class));
    }

    private function threeSongs(): array
    {
        $song = fn (string $title, string $type = 'track') => ['uri' => 'spotify:track:'.$title, 'title' => $title, 'subtitle' => "Queen,\u{a0}Autre", 'duration' => 200400, 'entityType' => $type];

        return ['name' => 'Ma liste', 'subtitle' => 'Alex', 'trackList' => [$song('Alpha'), $song('Hurt'), $song('Podcast', 'episode'), $song('Gamma')]];
    }

    private function spotify(array $entity): void
    {
        $this->answer(['state' => ['data' => ['entity' => $entity]]]);
    }

    private function answer(array $props): void
    {
        $page = '<html><script id="__NEXT_DATA__" type="application/json">'.json_encode(['props' => ['pageProps' => $props]]).'</script></html>';
        $this->browser->disableReboot();
        self::getContainer()->set(SpotifyEmbed::class, new SpotifyEmbed(new MockHttpClient(fn () => new MockResponse($page))));
    }

    /** @return list<ImportSpotifySong> */
    private function waiting(): array
    {
        $messages = array_map(fn ($envelope) => $envelope->getMessage(), self::getContainer()->get('messenger.transport.async')->getSent());

        return array_values(array_filter($messages, fn ($message) => $message instanceof ImportSpotifySong));
    }

    /** @return list<string> from the top */
    private function titles(Playlist $playlist): array
    {
        $rows = $this->em()->getRepository(PlaylistTrack::class)->findBy(['playlist' => $playlist->getId()], ['position' => 'DESC']);

        return array_map(fn (PlaylistTrack $row) => $row->getTrack()->getTitle(), $rows);
    }
}
