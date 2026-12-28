<?php

namespace App\Tests\Functional;

use App\History\Entity\Listen;
use App\Library\Service\TrackMerger;
use App\Playback\Entity\PlaybackState;
use App\Tests\Support\AppTestCase;

final class RadioTest extends AppTestCase
{
    public function testStartsWithWhatLooksLikeTheTrack(): void
    {
        $user = $this->user();
        [$rock, $jazz] = [$this->genre('Rock'), $this->genre('Jazz')];
        $seed = $this->track($user, 'Départ', genre: $rock);
        $far = $this->track($user, 'Loin', genre: $jazz);
        $close = $this->track($user, 'Proche', genre: $rock);
        $together = $this->track($user, 'Même soirée', genre: $jazz);

        foreach ([[$seed, '-10 days'], [$together, '-10 days +5 minutes'], [$far, '-5 days']] as [$track, $date]) {
            $this->save((new Listen(new \DateTimeImmutable($date)))->setUser($user)->setTrack($track));
        }

        $this->browser->loginUser($user);
        $titles = $this->radio("seeds={$seed->getId()}");
        self::assertSame('Loin', array_pop($titles));
        self::assertEqualsCanonicalizing(['Proche', 'Même soirée'], $titles);
        self::assertSame([], $this->radio('seeds='));
        self::assertSame([], $this->radio('seeds=999999'));
        self::assertSame([], $this->radio('seeds=x&queued=x'));
    }

    public function testIsKeptWithTheQueue(): void
    {
        $user = $this->user();
        [$kept, $duplicate] = [$this->track($user, 'Faint'), $this->track($user, 'Faint')];
        $this->browser->loginUser($user);
        $state = ['queue' => [$kept->getId()], 'sourceQueue' => [$kept->getId()], 'radio' => $duplicate->getId(), '_token' => $this->playerToken()];

        self::assertSame(204, $this->postJson('/playback/state', $state));
        self::assertSame(['id' => $duplicate->getId(), 'title' => 'Faint'], $this->loaded()['radio']);

        // Merged with another: the radio goes on from the one kept.
        self::getContainer()->get(TrackMerger::class)->merge($this->em()->find($duplicate::class, $duplicate->getId()), $this->em()->find($kept::class, $kept->getId()));
        self::assertSame($kept->getId(), $this->loaded()['radio']['id']);

        self::assertSame(204, $this->postJson('/playback/state', ['radio' => null, '_token' => $this->playerToken()] + $state));
        self::assertNull($this->loaded()['radio']);
        self::assertSame(1, $this->howMany(PlaybackState::class));
    }

    private function loaded(): array
    {
        $this->browser->request('GET', '/playback/state');

        return json_decode($this->browser->getResponse()->getContent(), true);
    }

    /** @return list<string> */
    private function radio(string $query): array
    {
        $this->browser->request('GET', "/radio?$query");
        self::assertResponseIsSuccessful();

        return array_column(json_decode($this->browser->getResponse()->getContent(), true), 'title');
    }
}
