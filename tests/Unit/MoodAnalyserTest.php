<?php

namespace App\Tests\Unit;

use App\Library\Entity\Track;
use App\Library\Mood\Mood;
use App\Library\Mood\MoodAnalyser;
use App\Library\Mood\MoodMeter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class MoodAnalyserTest extends TestCase
{
    #[DataProvider('tempos')]
    public function testFindsTheTempo(int $tempo): void
    {
        self::assertEqualsWithDelta($tempo, $this->analyse($this->drums($tempo, 0.3))->tempo, 1);
    }

    public static function tempos(): iterable
    {
        foreach ([75, 90, 100, 116, 128, 150] as $tempo) {
            yield "$tempo BPM" => [$tempo];
        }
    }

    // A light note between the beats, in the highs only, isn't a beat: 75, not 150.
    public function testDoesNotCountTheNotesBetweenTheBeats(): void
    {
        $all = $this->drums(150, 0.3);
        $everyOther = $this->drums(75, 0.3);

        self::assertEqualsWithDelta(75, $this->analyse([...array_slice($everyOther, 0, 3), $all[3]])->tempo, 1);
        // In half of the bands, as a snare between two kicks: they are beats.
        self::assertEqualsWithDelta(150, $this->analyse([...array_slice($everyOther, 0, 2), ...array_slice($all, 2)])->tempo, 1);
    }

    public function testALoudDrummedTrackHasMoreEnergyThanAQuietOne(): void
    {
        $loud = $this->analyse($this->drums(140, 0.5))->energy;
        $quiet = $this->analyse($this->drums(140, 0.02))->energy;
        $flat = $this->analyse(array_fill(0, 4, array_fill(0, 3000, 0.02)))->energy;

        self::assertGreaterThan($quiet, $loud);
        self::assertGreaterThan($flat, $quiet);
        self::assertGreaterThanOrEqual(0, $flat);
        self::assertLessThanOrEqual(100, $loud);
    }

    public function testHasNoTempoWithoutABeat(): void
    {
        self::assertNull($this->analyse(array_fill(0, 4, array_fill(0, 3000, 0.1)))->tempo);
        $silence = $this->analyse(array_fill(0, 4, array_fill(0, 3000, 0.0)));
        self::assertSame([0, null], [$silence->energy, $silence->tempo]);
    }

    public function testCannotTellFromAFewSeconds(): void
    {
        self::assertNull($this->analyse(array_fill(0, 4, array_fill(0, 200, 0.1))));
        self::assertNull($this->analyse([[], [], [], []]));
    }

    // A real file, through ffmpeg: a short beep every half second.
    public function testListensToAFile(): void
    {
        $dir = sys_get_temp_dir();
        $name = uniqid('mood-').'.wav';
        (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'aevalsrc=0.8*sin(2*PI*400*t)*lt(mod(t\,0.5)\,0.06):d=20', $dir.'/'.$name]))->mustRun();

        try {
            $mood = (new MoodMeter(new MoodAnalyser(), $dir))->measure((new Track())->setFileName($name));
        } finally {
            unlink($dir.'/'.$name);
        }

        self::assertEqualsWithDelta(120, $mood->tempo, 1);
        self::assertNull((new MoodMeter(new MoodAnalyser(), $dir))->measure((new Track())->setFileName('absent.m4a')));
    }

    /** @return list<list<float>> 30 seconds: a hit on each beat, that fades away */
    private function drums(int $tempo, float $level): array
    {
        $beat = 60 * MoodAnalyser::RATE / $tempo;
        $band = array_map(fn (int $t) => $level * exp(-fmod($t, $beat) / 8), range(0, 2999));

        return [$band, $band, $band, $band];
    }

    private function analyse(array $bands): ?Mood
    {
        return (new MoodAnalyser())->analyse($bands);
    }
}
