// The last seconds, during which the sound goes down little by little.
const FADE = 20000;
// Past the time by more than this, nothing was playing: the timer is over, there's nothing to stop.
const LATE = 5000;

// When to stop the music: at a given time, or at the end of the track playing. It only answers
// questions; the player asks them (several times a second while a track plays, screen off included,
// when a timer of the page would be put to sleep by the phone).
export default class SleepTimer
{
    // The time to stop at, in milliseconds; null without one.
    deadline = null;
    atTrackEnd = false;

    start(minutes)
    {
        this.cancel();
        this.deadline = Date.now() + minutes * 60000;
    }

    startTrackEnd()
    {
        this.cancel();
        this.atTrackEnd = true;
    }

    cancel()
    {
        this.deadline = null;
        this.atTrackEnd = false;
    }

    get active()
    {
        return this.atTrackEnd || this.deadline !== null;
    }

    get isDue()
    {
        return this.deadline !== null && Date.now() >= this.deadline;
    }

    get isLate()
    {
        return this.deadline !== null && Date.now() > this.deadline + LATE;
    }

    // What the volume is multiplied by: 1 until the last seconds, then down to 0.
    get fade()
    {
        if (this.deadline === null) {
            return 1;
        }

        return Math.min(1, Math.max(0, (this.deadline - Date.now()) / FADE)) ** 2;
    }

    // « 24 min », « fin du titre »; null without a timer.
    get label()
    {
        if (this.atTrackEnd) {
            return 'fin du titre';
        }

        if (this.deadline === null) {
            return null;
        }

        return `${Math.max(1, Math.ceil((this.deadline - Date.now()) / 60000))} min`;
    }
}
