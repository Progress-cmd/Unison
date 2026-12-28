<?php

namespace App\Tests\Unit;

use App\Playback\Radio\Candidate;
use App\Playback\Radio\RadioPicker;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class RadioPickerTest extends TestCase
{
    private const ROCK = 1;
    private const JAZZ = 2;
    private const POP = 3;

    public function testCloseTracksComeBeforeTheOthers(): void
    {
        $library = [1 => new Candidate([self::ROCK], [1])];

        for ($id = 2; $id <= 41; ++$id) {
            $library[$id] = new Candidate([$id % 2 ? self::JAZZ : self::ROCK], [$id]);
        }

        $picked = $this->pick($library, [1], count: 30);

        self::assertCount(30, array_unique($picked));
        self::assertNotContains(1, $picked);
        self::assertSame(array_fill(0, 20, 0), array_map(fn (int $id) => $id % 2, array_slice($picked, 0, 20)), 'Le rock d\'abord.');
    }

    public function testTheSameTrackDoesNotGiveTheSameRadio(): void
    {
        $library = array_map(fn (int $id) => new Candidate([self::ROCK], [$id]), array_combine(range(1, 40), range(1, 40)));

        self::assertNotSame($this->pick($library, [1], random: 1), $this->pick($library, [1], random: 2));
    }

    public function testAnArtistDoesNotComeBackAtOnce(): void
    {
        $library = [];

        for ($id = 1; $id <= 40; ++$id) {
            $library[$id] = new Candidate([self::ROCK], [$id % 5]);
        }

        $artists = array_map(fn (int $id) => $id % 5, [1, ...$this->pick($library, [1], count: 20)]);

        foreach ($artists as $i => $artist) {
            self::assertNotContains($artist, array_slice($artists, max(0, $i - 3), min($i, 3)));
        }
    }

    // Linkin Park alone has « Hard rock » here, but its other tracks are « Alternative », as are others'.
    public function testAGenreOfOneArtistOpensOnTheirOthers(): void
    {
        $library = [1 => new Candidate([self::ROCK], [1])];

        for ($id = 2; $id <= 30; ++$id) {
            $library[$id] = match (true) {
                $id <= 7 => new Candidate([self::ROCK], [1]),
                $id <= 12 => new Candidate([self::POP], [1]),
                $id <= 22 => new Candidate([self::POP], [$id]),
                default => new Candidate([self::JAZZ], [$id]),
            };
        }

        $first = array_slice($this->pick($library, [1]), 0, 12);
        self::assertLessThanOrEqual(22, max($first), 'Pas de jazz au début.');
        self::assertLessThan(6, count(array_filter($first, fn (int $id) => $id <= 12)));
    }

    public function testNeverThreeTimesTheSameArtistInARow(): void
    {
        $library = [];

        for ($id = 1; $id <= 20; ++$id) {
            $library[$id] = $id <= 12 ? new Candidate([self::ROCK], [1]) : new Candidate([self::JAZZ], [$id]);
        }

        $artists = array_map(fn (int $id) => $library[$id]->artists[0], $this->pick($library, [1], count: 12));

        for ($i = 2; $i < 12; ++$i) {
            self::assertNotSame([1, 1, 1], array_slice($artists, $i - 2, 3));
        }

        // Nobody else: nothing to do about it.
        self::assertCount(11, $this->pick(array_slice($library, 0, 12, true), [1]));
    }

    public function testWithoutGenreItAsksTheArtistsOtherTracks(): void
    {
        $library = [1 => new Candidate([], [1]), 2 => new Candidate([self::JAZZ], [1]), 3 => new Candidate([self::JAZZ], [3]), 4 => new Candidate([self::ROCK], [4])];

        self::assertSame(4, $this->pick($library, [1])[2]);
    }

    public function testListenedToTogetherIsClose(): void
    {
        $library = [1 => new Candidate([self::ROCK], [1]), 2 => new Candidate([self::JAZZ], [2]), 3 => new Candidate([self::POP], [3])];

        self::assertSame([3, 2], $this->pick($library, [1], together: [3 => 2]));
    }

    public function testLeavesOutTheQueueUntilNothingIsLeft(): void
    {
        $library = array_map(fn (int $id) => new Candidate([self::ROCK], [$id]), array_combine(range(1, 40), range(1, 40)));

        self::assertEqualsCanonicalizing(range(21, 40), $this->pick($library, [1], excluded: range(1, 20), count: 25));

        // Everything was in the queue: it starts again, without the last ten.
        $again = $this->pick($library, [1], excluded: range(1, 40), count: 25);
        self::assertCount(25, $again);
        self::assertSame([], array_intersect($again, range(31, 40)));
    }

    public function testNothingToStartFrom(): void
    {
        self::assertSame([], $this->pick([], [1]));
        self::assertSame([], $this->pick([1 => new Candidate([], [])], [1]));
        self::assertSame([2], $this->pick([1 => new Candidate([], []), 2 => new Candidate([], [])], [1]));
    }

    private function pick(array $library, array $seeds, array $together = [], array $excluded = [], int $count = 25, int $random = 7): array
    {
        return new RadioPicker(new Randomizer(new Mt19937($random)))->pick($library, $seeds, $together, $excluded, $count);
    }
}
