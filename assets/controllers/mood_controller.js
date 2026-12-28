import { Controller } from '@hotwired/stimulus';

const KEY = 'unison.mood';

// The sliders of the mood (templates/playlist/_mood_fields.html.twig): each change asks for the tracks
// that fit. In the player, « Écouter » plays them; from then on, a change leaves the current track
// alone and only replaces what comes next. In the form of a smart playlist, they are only counted.
export default class extends Controller
{
    static targets = ['dial', 'listen', 'count'];
    static outlets = ['player'];
    static values = { url: String, remember: Boolean };

    // The tracks found, and whether they were already played: « Écouter » then draws others.
    tracks = [];
    played = false;
    upToDate = false;
    // The player's queue comes from here.
    listening = false;

    connect()
    {
        if (!this.seed) {
            this.seed = this.newSeed();

            if (this.rememberValue) {
                this.restore();
            }

            this.dialTargets.forEach((dial) => this.paint(dial));
        }

        // Turbo takes the player out and back at each page: what was found still holds, and searching
        // again would change the queue.
        if (!this.upToDate) {
            this.search();
        }
    }

    disconnect()
    {
        clearTimeout(this.timer);
        this.request?.abort();
    }

    changed(event)
    {
        const dial = event.target.closest('[data-mood-target="dial"]');

        if (dial) {
            this.sent(dial).value = event.target.value;
            this.paint(dial);
        } else if (event.target.name?.endsWith('[name]')) {
            return;
        }

        this.searchSoon();
    }

    // Its cross: this slider doesn't count any more.
    release(event)
    {
        const dial = event.currentTarget.closest('[data-mood-target="dial"]');

        this.sent(dial).value = '';
        this.slider(dial).value = 50;
        this.paint(dial);
        this.slider(dial).focus();
        this.searchSoon();
    }

    allGenres(event)
    {
        this.element.querySelectorAll('.smart-chip--extra').forEach((chip) => chip.classList.remove('smart-chip--extra'));
        event.currentTarget.remove();
    }

    // These tracks, now.
    async listen()
    {
        if (this.played) {
            this.seed = this.newSeed();
            await this.search(false);
        }

        // Not the one already playing: something must change.
        const others = this.tracks.filter((track) => track.id !== this.playerOutlet.currentTrack?.id);
        const tracks = others.length ? others : [...this.tracks];

        if (tracks.length) {
            // As discover_controller.js does: the player already listens to it.
            this.dispatch('play', { prefix: 'discover', detail: { tracks, index: 0 } });
            this.listening = true;
            this.played = true;
        }
    }

    // Something else was started, from anywhere.
    leave()
    {
        this.listening = false;
    }

    searchSoon()
    {
        this.upToDate = false;
        this.setReady(false);
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.search(), 200);
    }

    async search(follow = true)
    {
        clearTimeout(this.timer);
        this.request?.abort();
        const request = this.request = new AbortController();
        const query = new URLSearchParams(this.fields());

        query.set('draw', this.seed);
        this.upToDate = false;
        this.setReady(false);

        try {
            const response = await fetch(`${this.urlValue}?${query}`, { signal: request.signal });

            if (!response.ok) {
                throw new Error(response.status);
            }

            const { tracks, matching, unmeasured } = await response.json();

            this.tracks = tracks;
            this.played = false;
            this.upToDate = true;
            this.countTarget.textContent = this.describe(tracks.length, matching, unmeasured);
            this.remember();

            if (follow && this.listening) {
                this.replaceNext();
            }
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }

            this.tracks = [];
            this.countTarget.textContent = 'La recherche a échoué. Réessaie.';
        }

        this.setReady(this.tracks.length > 0);
    }

    // The current track goes on, then come the tracks just found.
    replaceNext()
    {
        const current = this.playerOutlet.currentTrack;

        if (current && this.tracks.length) {
            const tracks = [current, ...this.tracks.filter((track) => track.id !== current.id)];

            // As track_list_controller.js does.
            this.dispatch('queue', { prefix: 'track-list', detail: { tracks, index: 0 } });
        }
    }

    describe(count, matching, unmeasured)
    {
        const found = count
            ? `${count} titre${count > 1 ? 's' : ''}${matching > count ? ` parmi ${matching}` : ''}`
            : 'Aucun titre ne correspond. Enlève un genre ou un réglage.';

        return found + (unmeasured ? ` · ${unmeasured} pas encore mesuré${unmeasured > 1 ? 's' : ''}` : '');
    }

    setReady(ready)
    {
        if (this.hasListenTarget) {
            this.listenTarget.disabled = !ready;
        }
    }

    // Its color up to the thumb, and its position in words (Dial::word()).
    paint(dial)
    {
        const value = this.sent(dial).value;
        const off = value === '';
        const word = off ? 'peu importe' : JSON.parse(dial.dataset.words)[Math.min(4, Math.floor(value / 20))];

        dial.classList.toggle('mood-dial--off', off);
        dial.style.setProperty('--fill', `${off ? 50 : value}%`);
        dial.querySelector('.mood-word').textContent = word[0].toUpperCase() + word.slice(1);
        this.slider(dial).setAttribute('aria-valuetext', word);
    }

    // --- The settings, kept on this device ---

    fields()
    {
        return [...new FormData(this.element)].filter(([name]) => !/\[(_token|name)\]$/.test(name));
    }

    remember()
    {
        if (!this.rememberValue) {
            return;
        }

        try {
            localStorage.setItem(KEY, JSON.stringify(this.fields()));
        } catch {
            // Storage blocked: for this visit only.
        }
    }

    restore()
    {
        let fields;

        try {
            fields = JSON.parse(localStorage.getItem(KEY)) ?? [];
        } catch {
            return;
        }

        this.dialTargets.forEach((dial) => {
            const value = fields.find(([name]) => name === this.sent(dial).name)?.[1] ?? '';

            this.sent(dial).value = value;
            this.slider(dial).value = value === '' ? 50 : value;
        });

        this.element.querySelectorAll('.smart-genres input').forEach((genre) => {
            genre.checked = fields.some(([name, value]) => name === genre.name && value === genre.value);

            if (genre.checked) {
                genre.closest('.smart-chip').classList.remove('smart-chip--extra');
            }
        });
    }

    slider(dial)
    {
        return dial.querySelector('input[type="range"]');
    }

    sent(dial)
    {
        return dial.querySelector('input[type="hidden"]');
    }

    newSeed()
    {
        return Math.random().toString(36).slice(2, 10);
    }
}
