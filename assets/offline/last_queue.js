// The queue as it was left, on this device: Unison opens with it without a network, instead of any
// tracks. The server has its own (PlaybackStateController.php), the one used the rest of the time.
const TRACKS = 'unison.queue.tracks';
const STATE = 'unison.queue.state';

let written = null;

// tracks: the queue. It is long and seldom changes: only written again when it does.
export function keepQueue(tracks, state)
{
    try {
        if (tracks !== written) {
            // Without the drawing of the sound, by far the heaviest: those on this device have theirs.
            localStorage.setItem(TRACKS, JSON.stringify(tracks.map(track => ({ ...track, waveform: null }))));
            written = tracks;
        }

        localStorage.setItem(STATE, JSON.stringify(state));
    } catch {
        // Blocked, or full: half a queue is worse than none.
        forgetQueue();
    }
}

// As the server gives it, null when there is none.
export function lastQueue()
{
    try {
        const queue = JSON.parse(localStorage.getItem(TRACKS));
        const state = JSON.parse(localStorage.getItem(STATE));

        if (!queue?.length || !state) {
            return null;
        }

        const byId = new Map(queue.map(track => [track.id, track]));

        return { ...state, queue, sourceQueue: state.sourceQueue.map(id => byId.get(id)).filter(Boolean) };
    } catch {
        return null;
    }
}

export function forgetQueue()
{
    written = null;

    try {
        localStorage.removeItem(TRACKS);
        localStorage.removeItem(STATE);
    } catch {
        // Storage blocked: nothing there.
    }
}
