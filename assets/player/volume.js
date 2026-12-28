const LEVEL_KEY = 'unison.volumeLevel';
// Before the curve below: the raw volume of the <audio>.
const OLD_KEY = 'unison.volume';
const LEVELING_KEY = 'unison.volumeLeveling';

// The loudness every track is brought down to, in LUFS: what streaming services aim at.
const TARGET = -14;

// The volume of the player: the position of the slider, turned into the volume of the <audio>.
//
// The ear doesn't hear the raw volume evenly: half of it still sounds loud, and everything quiet
// was squeezed in the first hundredths of the slider. The cube spreads it: halfway sounds about
// half as loud, and the bottom of the slider goes down to a whisper.
//
// Leveling: a track louder than TARGET is turned down by the difference (measured by the server,
// LoudnessMeter.php). Quieter ones stay as they are: an <audio> can't go above its full volume,
// and an audio graph that could makes phones crackle in background (see sound_analyser.js).
export default class Volume
{
    // The position of the slider, 0 to 1.
    level = 1;
    leveling = true;
    // How loud the current track is; null when it isn't measured (yet): played as it is.
    loudness = null;
    // The end of the sleep timer (sleep_timer.js): 1, untouched; 0, silent.
    fade = 1;
    // During a crossfade (crossfade.js): the track going out, { audio, loudness }, and how far it has got.
    outgoing = null;
    progress = 1;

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
        const volume = this.level ** 3 * this.fade;
        const angle = this.progress * Math.PI / 2;

        // Sine and cosine: together they sound as loud all along (two straight lines would dip
        // in the middle).
        this.audio.volume = volume * this.gain(this.loudness) * (this.outgoing ? Math.sin(angle) : 1);

        if (this.outgoing) {
            this.outgoing.audio.volume = volume * this.gain(this.outgoing.loudness) * Math.max(0, Math.cos(angle));
        }
    }

    // What a track is turned down by: 1, nothing; 0.5, 6 dB.
    gain(loudness)
    {
        if (!this.leveling || loudness === null) {
            return 1;
        }

        return Math.min(1, 10 ** ((TARGET - loudness) / 20));
    }

    // The next track comes in on another <audio>, the current one goes out.
    startCrossfade(audio, track)
    {
        this.outgoing = { audio: this.audio, loudness: this.loudness };
        this.audio = audio;
        this.progress = 0;
        this.setTrack(track);
    }

    setProgress(progress)
    {
        this.progress = progress;
        this.apply();
    }

    endCrossfade()
    {
        this.outgoing = null;
        this.apply();
    }

    setFade(fade)
    {
        if (fade !== this.fade) {
            this.fade = fade;
            this.apply();
        }
    }

    setTrack(track)
    {
        this.loudness = track.loudness ?? null;
        this.apply();
    }

    setLeveling(leveling)
    {
        this.leveling = leveling;
        this.apply();

        try {
            localStorage.setItem(LEVELING_KEY, leveling ? 'on' : 'off');
        } catch {
            // Storage blocked: for this visit only.
        }
    }

    // The volume of last time. One kept before the curve moves the slider, not the sound.
    restore()
    {
        try {
            const saved = parseFloat(localStorage.getItem(LEVEL_KEY));
            const old = Math.cbrt(parseFloat(localStorage.getItem(OLD_KEY)));
            const level = [saved, old].find(value => value >= 0 && value <= 1);

            this.level = level ?? 1;
            this.leveling = localStorage.getItem(LEVELING_KEY) !== 'off';
        } catch {
            // Storage blocked: full volume.
        }

        this.apply();
    }
}
