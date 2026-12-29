const KEY = 'unison.autoplay';

// How many tracks are left when more are asked for. Early: with the screen off, a phone may cut
// the network, and the next tries come with the next tracks.
const LEFT = { radio: 6, autoplay: 3 };
const SEEDS = 5;
// Tracks of the library between two discoveries (OutsideTracks::ONE_IN).
const OURS = 2;

// The music that goes on by itself: the radio of a track, some tiles of the home page, or, when « À la
// fin de la file, continuer » is on, a queue that ends. It says when more tracks are needed and fetches
// them (RadioController.php, StationController.php); the player puts them in its queue.
export default class Radio
{
    // Where the queue comes from, null for an ordinary one:
    // the track of a radio, { id, title };
    // a tile of the home page, { station, title, url, endless, mixed } (Station::origin()).
    origin = null;
    autoplay = false;
    loading = false;

    constructor(url)
    {
        this.url = url;

        try {
            this.autoplay = localStorage.getItem(KEY) === 'on';
        } catch {
            // Storage blocked: off.
        }
    }

    setAutoplay(autoplay)
    {
        this.autoplay = autoplay;

        try {
            localStorage.setItem(KEY, autoplay ? 'on' : 'off');
        } catch {
            // Storage blocked: for this visit only.
        }
    }

    // More tracks come as it goes, without end.
    get endless()
    {
        return this.origin !== null && (!this.origin.station || this.origin.endless);
    }

    // One track in three comes from outside the library.
    get mixed()
    {
        return this.origin !== null && (!this.origin.station || this.origin.mixed);
    }

    needsMore(queue, index)
    {
        const left = queue.length - 1 - index;

        return !this.loading && queue.length > 0 && (this.endless ? left < LEFT.radio : this.autoplay && left < LEFT.autoplay);
    }

    // The next tracks, none if the network fails: asked again a little later.
    async more(queue)
    {
        if (this.endless && this.origin.station) {
            return this.ask(this.origin.url, [], queue);
        }

        // A queue goes on like its last tracks. Those added here don't count: from one to the
        // next, the music would drift far from what was chosen.
        const chosen = queue.filter(track => !track.suggested);
        const seeds = this.endless ? [this.origin] : (chosen.length ? chosen : queue).slice(-SEEDS);

        return this.ask(this.url, seeds, queue);
    }

    // Where discoveries (tracks from outside the library) are missing in what is left of a radio: the
    // tracks to put them after, one in three. Never before the next track, already downloaded.
    gaps(queue, index)
    {
        const gaps = [];
        let ours = 0;

        for (let i = index; i >= 0 && !queue[i].outside; i--) {
            ours++;
        }

        for (let i = index + 1; i < queue.length - 1; i++) {
            ours = queue[i].outside ? 0 : ours + 1;

            if (ours >= OURS && !queue[i + 1].outside) {
                gaps.push(queue[i]);
                ours = 0;
            }
        }

        return gaps;
    }

    // The discoveries ready for this radio, $count at most.
    discoveries(queue, count)
    {
        return this.origin.station
            ? this.ask(this.origin.url, [], queue, `&outside=${count}`)
            : this.ask(`${this.url}/outside`, [this.origin], queue, `&count=${count}`);
    }

    async ask(url, seeds, queue, more = '')
    {
        const ids = tracks => tracks.map(track => track.id).join(',');

        this.loading = true;

        try {
            const response = await fetch(`${url}?seeds=${ids(seeds)}&queued=${ids(queue)}${more}`);
            const tracks = response.ok && !response.redirected ? await response.json() : [];

            return tracks.map(track => ({ ...track, suggested: true }));
        } catch {
            return [];
        } finally {
            this.loading = false;
        }
    }
}
