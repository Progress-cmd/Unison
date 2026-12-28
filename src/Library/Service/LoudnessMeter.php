<?php

namespace App\Library\Service;

use App\Library\Entity\Track;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

// How loud a track sounds as a whole, in LUFS (EBU R128: -14 is what streaming services aim at,
// a loud rock track is around -7). The player turns the loud ones down (assets/player/volume.js):
// the files themselves are never changed.
final class LoudnessMeter
{
    public function __construct(
        #[Autowire('%env(resolve:MUSIC_DIR)%')]
        private readonly string $musicDir,
    ) {}

    // Null when the file is missing or unreadable.
    public function measure(Track $track): ?float
    {
        $process = new Process([
            'ffmpeg', '-hide_banner', '-nostats',
            '-i', $this->musicDir.'/'.$track->getFileName(),
            '-map', '0:a:0',
            '-af', 'ebur128=framelog=quiet',
            '-f', 'null', '-',
        ]);
        $process->setTimeout(300);
        $process->run();

        // The summary, at the end of the log: « I:         -10.7 LUFS ».
        if (!$process->isSuccessful() || !preg_match_all('/^\s*I:\s+(-?[\d.]+) LUFS/m', $process->getErrorOutput(), $matches)) {
            return null;
        }

        return (float) end($matches[1]);
    }
}
