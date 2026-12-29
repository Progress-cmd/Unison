<?php

namespace App\Tests\Functional;

use App\History\Entity\Listen;
use App\Library\Entity\FavoriteTrack;
use App\Playback\Entity\PlaybackState;
use App\Tests\Support\AppTestCase;

final class PlayerTest extends AppTestCase
{
    public function testSendsTheSoundInParts(): void
    {
        $user = $this->user();
        $track = $this->track($user);
        $dir = self::getContainer()->getParameter('kernel.project_dir').'/var/test-music';
        @mkdir($dir);
        file_put_contents("$dir/{$track->getFileName()}", str_repeat('x', 5000));

        $this->browser->loginUser($user);
        $this->browser->request('GET', "/tracks/{$track->getId()}/stream", server: ['HTTP_RANGE' => 'bytes=0-999']);

        self::assertResponseStatusCodeSame(206);
        self::assertResponseHeaderSame('Content-Range', 'bytes 0-999/5000');
        self::assertResponseHeaderSame('Content-Type', 'audio/mp4');
    }

    // The bug of v2.36.0: once any form had been sent (the login itself), the listens and the saved
    // position were refused, without a word.
    public function testCountsAListenAfterAForm(): void
    {
        $user = $this->user();
        $track = $this->track($user);
        $this->browser->request('GET', '/login');
        $this->browser->submitForm('Se connecter', ['_username' => $user->getEmail(), '_password' => self::PASSWORD, '_csrf_token' => $this->playerToken()]);
        self::assertResponseRedirects('/');

        // Without the double proof, Symfony now refuses: why the player sends it (assets/csrf_token.js).
        self::assertSame(403, $this->postJson('/listens', ['track' => $track->getId(), '_token' => 'csrf-token']));
        self::assertSame(204, $this->postJson('/listens', ['track' => $track->getId(), '_token' => $this->playerToken()]));
        self::assertSame(1, $this->howMany(Listen::class, ['user' => $user->getId()]));
    }

    public function testRefusesARequestFromAnotherSite(): void
    {
        $user = $this->user();
        $track = $this->track($user);
        $this->browser->loginUser($user);
        $this->browser->setServerParameter('HTTP_ORIGIN', 'https://ailleurs.example');

        self::assertSame(403, $this->postJson('/listens', ['track' => $track->getId(), '_token' => 'csrf-token']));
        self::assertSame(0, $this->howMany(Listen::class));
    }

    public function testCelebratesAHundredHours(): void
    {
        $user = $this->user();
        $track = $this->track($user, duration: 100 * 3600);
        $this->browser->loginUser($user);

        $this->postJson('/listens', ['track' => $track->getId(), '_token' => $this->playerToken()]);
        self::assertSame('{"milestone":100}', $this->browser->getResponse()->getContent());
    }

    public function testComesBackWhereItStopped(): void
    {
        $user = $this->user();
        $ids = [$this->track($user, 'Un')->getId(), $this->track($user, 'Deux')->getId()];
        $this->browser->loginUser($user);

        self::assertSame(204, $this->postJson('/playback/state', [
            'queue' => $ids, 'sourceQueue' => array_reverse($ids), 'currentIndex' => 1, 'position' => 42, 'shuffle' => true, 'repeatMode' => 'all',
            '_token' => $this->playerToken(),
        ]));

        $this->browser->request('GET', '/playback/state');
        $state = json_decode($this->browser->getResponse()->getContent(), true);

        self::assertSame($ids, array_column($state['queue'], 'id'));
        self::assertSame(array_reverse($ids), array_column($state['sourceQueue'], 'id'));
        self::assertSame([1, 42, true, 'all'], [$state['currentIndex'], $state['position'], $state['shuffle'], $state['repeatMode']]);
    }

    // Only 500 tracks are kept: those around the one playing, not the first ones.
    public function testALongQueueIsKeptAroundItsTrack(): void
    {
        $user = $this->user();
        $playing = $this->track($user, 'En cours')->getId();
        $next = $this->track($user, 'Suivant')->getId();
        $this->browser->loginUser($user);
        $queue = [...range(100001, 100600), $playing, $next];

        $this->postJson('/playback/state', [
            'queue' => $queue, 'sourceQueue' => array_reverse($queue), 'currentIndex' => 600, 'shuffle' => true,
            '_token' => $this->playerToken(),
        ]);

        $state = $this->em()->getRepository(PlaybackState::class)->findOneBy([]);
        self::assertCount(500, $state->getQueue());
        self::assertSame($playing, $state->getQueue()[$state->getCurrentIndex()]);
        self::assertSame([$next, $playing], array_slice($state->getSourceQueue(), 0, 2));
    }

    public function testTheHeartAddsThenRemoves(): void
    {
        $user = $this->user();
        $track = $this->track($user);
        $this->browser->loginUser($user);

        foreach ([1, 0] as $expected) {
            $this->browser->request('POST', '/favorites/toggle', ['track' => $track->getId(), '_csrf_token' => $this->playerToken()]);
            self::assertResponseRedirects();
            self::assertSame($expected, $this->howMany(FavoriteTrack::class, ['user' => $user->getId()]));
        }
    }
}
