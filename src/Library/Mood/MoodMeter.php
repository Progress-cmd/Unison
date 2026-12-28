<?php

namespace App\Library\Mood;

use App\Library\Entity\Track;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

// Listens to a track for its mood. ffmpeg does the heavy part (four frequency bands, their level
// over time), PHP only reads a few hundred numbers a second: light enough for the Raspberry Pi.
final class MoodMeter
{
    private const FORMAT = 'aformat=sample_fmts=fltp:sample_rates=22050:channel_layouts=mono';
    // Of a very long track (a mix), the beginning is enough, and keeps the memory in check.
    private const LONGEST = 600;

    public function __construct(
        private readonly MoodAnalyser $analyser,
        #[Autowire('%env(resolve:MUSIC_DIR)%')]
        private readonly string $musicDir,
    ) {}

    // Null when the file is missing, unreadable or too short.
    public function measure(Track $track): ?Mood
    {
        $process = new Process([
            'ffmpeg', '-v', 'error',
            '-t', (string) self::LONGEST,
            '-i', $this->musicDir.'/'.$track->getFileName(),
            '-filter_complex', $this->filters(),
            '-map', '[levels]', '-f', 'f32le', '-',
        ]);
        $process->setTimeout(300);
        $process->run();

        return $process->isSuccessful() ? $this->analyser->analyse($this->bands($process->getOutput())) : null;
    }

    // [the track] → one channel for each band → its level: the wave made positive, then smoothed by
    // the very low sample rate. Twice the analyser's, as much as ffmpeg needs to follow a drum hit.
    private function filters(): string
    {
        [$bass, $low, $high] = MoodAnalyser::BANDS;
        $format = self::FORMAT;

        return "[0:a:0]aresample=22050,$format,asplit=4[a][b][c][d];"
            ."[a]lowpass=f=$bass,{$format}[bass];"
            ."[b]highpass=f=$bass,lowpass=f=$low,{$format}[low];"
            ."[c]highpass=f=$low,lowpass=f=$high,{$format}[high];"
            ."[d]highpass=f=$high,{$format}[top];"
            .'[bass][low][high][top]amerge=inputs=4,'
            .'aeval=abs(val(0))|abs(val(1))|abs(val(2))|abs(val(3)):c=same,'
            .sprintf('aresample=%d,aformat=sample_fmts=flt[levels]', 2 * MoodAnalyser::RATE);
    }

    /** @return list<list<float>> */
    private function bands(string $output): array
    {
        $bands = [[], [], [], []];

        // Two moments of four bands, 4 bytes each: one level for each band.
        for ($at = 0, $end = strlen($output) - 32; $at <= $end; $at += 32) {
            $values = unpack('g8', $output, $at);

            for ($band = 0; $band < 4; ++$band) {
                $bands[$band][] = ($values[$band + 1] + $values[$band + 5]) / 2;
            }
        }

        return $bands;
    }
}
