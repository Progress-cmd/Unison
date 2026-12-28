const KEY = 'unison.crossfade';
// A track has to be this many times longer than the fade: no jingle eaten up by it.
const SHORTEST = 4;

// The end of a track under the beginning of the next one: when to start, and how far it has got.
// The player owns the two <audio> it takes; Volume turns the progress into sound.
export default class Crossfade
{
    // Length in seconds; 0: off.
    seconds = 0;
    // The <audio> going out, while a fade is on.
    outgoing = null;

    // allowed: false where a page can't change the volume (iPhone): there is no fading there.
    constructor(allowed)
    {
        this.allowed = allowed;

        try {
            this.seconds = Number(localStorage.getItem(KEY)) || 0;
        } catch {
            // Storage blocked: off.
        }
    }

    setSeconds(seconds)
    {
        this.seconds = seconds;

        try {
            localStorage.setItem(KEY, String(seconds));
        } catch {
            // Storage blocked: for this visit only.
        }
    }

    // Phone with the screen off: starting a second <audio> there may be refused, or stop the
    // music. The next track then starts in the usual way.
    static canRun()
    {
        return !document.hidden || matchMedia('(pointer: fine)').matches;
    }

    isTime(audio)
    {
        return this.allowed
            && this.seconds > 0
            && !this.outgoing
            && !audio.paused
            && audio.duration >= this.seconds * SHORTEST
            && audio.duration - audio.currentTime <= this.seconds
            && Crossfade.canRun();
    }

    start(outgoing)
    {
        this.outgoing = outgoing;
        this.startedAt = Date.now();
        // What is left of it, when the next one took a moment to start.
        this.length = Math.max(0.5, Math.min(this.seconds, outgoing.duration - outgoing.currentTime)) * 1000;
    }

    stop()
    {
        const { outgoing } = this;

        this.outgoing = null;

        return outgoing;
    }

    // From 0 to 1.
    get progress()
    {
        return Math.min(1, (Date.now() - this.startedAt) / this.length);
    }
}
