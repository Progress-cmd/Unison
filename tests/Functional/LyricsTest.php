<?php

namespace App\Tests\Functional;

use App\Library\Entity\Lyrics;
use App\Library\Entity\Track;
use App\Library\Lyrics\Lrclib;
use App\Library\Lyrics\TrackLyrics;
use App\Tests\Support\AppTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class LyricsTest extends AppTestCase
{
    public function testAreLookedForOnceThenKept(): void
    {
        $track = $this->track($this->user(), 'Chanson', $this->artist('Groupe'));
        $client = $this->answers(new JsonMockResponse(['syncedLyrics' => "[00:01.00]Bonjour\n[00:05.50]Bonsoir", 'plainLyrics' => 'Bonjour']));

        self::assertSame(['kind' => 'synced', 'lines' => [['at' => 1, 'text' => 'Bonjour'], ['at' => 5.5, 'text' => 'Bonsoir']]], $this->lyrics($track));
        self::assertSame('synced', $this->lyrics($track)['kind']);
        self::assertSame(1, $client->getRequestsCount());
    }

    public function testATitleCorrectedIsLookedForAgain(): void
    {
        $track = $this->track($this->user(), 'Chanson (clip)');
        // Nothing under the first title, then the words of the second.
        $this->answers(new MockResponse('', ['http_code' => 404]), new JsonMockResponse([]), new JsonMockResponse(['plainLyrics' => "La la\n\nLa"]), new JsonMockResponse([]));
        self::assertSame('none', $this->lyrics($track)['kind']);

        $track = $this->em()->find(Track::class, $track->getId())->setTitle('Chanson');
        $this->em()->flush();
        self::assertSame(['kind' => 'text', 'lines' => [['text' => 'La la'], ['text' => ''], ['text' => 'La']]], $this->lyrics($track));
        self::assertSame(1, $this->howMany(Lyrics::class));
    }

    // Another version (longer), and another song, have other words or other times.
    public function testTakesTheSameSongAmongOthers(): void
    {
        $track = $this->track($this->user(), 'Chanson', duration: 200);
        $row = fn (string $title, int $duration, string $words) => ['trackName' => $title, 'duration' => $duration, 'syncedLyrics' => "[00:01.00]$words"];
        $this->answers(new MockResponse('', ['http_code' => 404]), new JsonMockResponse([
            $row('Chanson', 320, 'longue'), $row('Chanson triste', 200, 'autre'), $row('CHANSON', 202, 'la bonne'),
        ]));

        self::assertSame('la bonne', $this->lyrics($track)['lines'][0]['text']);
    }

    public function testWaitsWhenLrclibRefuses(): void
    {
        $track = $this->track($this->user());
        $client = $this->answers(new MockResponse('', ['http_code' => 429]));

        foreach ([1, 2] as $try) {
            $this->browser->loginUser($track->getAddedBy());
            $this->browser->request('GET', '/tracks/'.$track->getId().'/lyrics');
            self::assertResponseStatusCodeSame(503);
        }

        // Nothing kept as « none », and not asked again at once.
        self::assertSame(0, $this->howMany(Lyrics::class));
        self::assertSame(1, $client->getRequestsCount());
    }

    private function answers(MockResponse ...$responses): MockHttpClient
    {
        $client = new MockHttpClient($responses);
        // The same service from one request to the next.
        $this->browser->disableReboot();
        self::getContainer()->set(TrackLyrics::class, new TrackLyrics($this->em(), new Lrclib($client, new ArrayAdapter())));

        return $client;
    }

    private function lyrics(Track $track): array
    {
        $this->browser->loginUser($track->getAddedBy());
        $this->browser->request('GET', '/tracks/'.$track->getId().'/lyrics');
        self::assertResponseIsSuccessful();

        return json_decode($this->browser->getResponse()->getContent(), true);
    }
}
