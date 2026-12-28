const LEVEL_KEY = 'unison.volumeLevel';
// Before the curve below: the raw volume of the <audio>.
const OLD_KEY = 'unison.volume';

// The volume of the player: the position of the slider, turned into the volume of the <audio>.
//
// The ear doesn't hear the raw volume evenly: half of it still sounds loud, and everything quiet
// was squeezed in the first hundredths of the slider. The cube spreads it: halfway sounds about
// half as loud, and the bottom of the slider goes down to a whisper.
export default class Volume
{
    // The position of the slider, 0 to 1.
    level = 1;

    constructor(audio)
    {
        this.audio = audio;
    }

    // iPhone and iPad: a page can't change the volume (only the device's buttons do).
    static isFixed()
    {
        const probe = document.createElement('audio');
        probe.volume = 0.5;

        return probe.volume !== 0.5;
    }

    setLevel(level)
    {
        this.level = level;
        this.apply();

        try {
            localStorage.setItem(LEVEL_KEY, String(level));
        } catch {
            // Storage blocked: the volume lasts for this visit only.
        }
    }

    apply()
    {
        this.audio.volume = this.level ** 3;
    }

    // The volume of last time. One kept before the curve moves the slider, not the sound.
    restore()
    {
        try {
            const saved = parseFloat(localStorage.getItem(LEVEL_KEY));
            const old = Math.cbrt(parseFloat(localStorage.getItem(OLD_KEY)));
            const level = [saved, old].find(value => value >= 0 && value <= 1);

            this.level = level ?? 1;
        } catch {
            // Storage blocked: full volume.
        }

        this.apply();
    }
}
