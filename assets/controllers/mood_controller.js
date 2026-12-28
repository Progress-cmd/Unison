import { Controller } from '@hotwired/stimulus';

// The mood last listened to, kept from one page to the next (Turbo keeps this file loaded): its page,
// settings and tracks. Null once the player at the bottom has been given something else.
let listening = null;

['discover:play', 'track-list:play', 'track-options:radio'].forEach((type) => {
    window.addEventListener(type, () => listening = null);
});

// The mood page (templates/playlist/smart_form.html.twig): each change asks for the tracks that fit.
// Its player shows them, to choose where to start; once listening, it follows the player at the
// bottom, and a change leaves the current track alone: only what comes next is replaced.
export default class extends Controller
{
    static targets = ['dial', 'listen', 'cover', 'title', 'artists', 'elapsed', 'progress', 'duration', 'play', 'next', 'count', 'draw'];
    static outlets = ['player'];
    static values = { url: String };

    connect()
    {
        this.tracks = [];
        this.start = 0;
        this.seed = this.newSeed();

        // Back on this page while its mood is playing: as it was left. Not isLive: Turbo may not have
        // put the player back in the page yet (playerOutletConnected() will follow it).
        const isBack = listening?.page === this.page;

        if (isBack) {
            this.restore();
        }

        this.dialTargets.forEach((dial) => this.paint(dial));

        if (isBack) {
            this.show(listening.found);
        } else {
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

    draw()
    {
        this.seed = this.newSeed();
        this.search();
    }

    allGenres(event)
    {
        this.element.querySelectorAll('.smart-chip--extra').forEach((chip) => chip.classList.remove('smart-chip--extra'));
        event.currentTarget.remove();
    }

    // « Écouter »: these tracks, now.
    listen()
    {
        const current = this.isLive ? this.playerOutlet.playing.track : null;
        const others = this.tracks.filter((track) => track.id !== current?.id);

        this.playFrom(others.length ? others : this.tracks, this.isLive ? 0 : this.start);
    }

    playFrom(tracks, index)
    {
        if (!tracks.length) {
            return;
        }

        // As discover_controller.js does: the player already listens to it.
        this.dispatch('play', { prefix: 'discover', detail: { tracks: [...tracks], index } });
        listening = { page: this.page, fields: this.fields(), found: this.found };
        this.render();
    }

    toggle()
    {
        if (this.isLive) {
            this.playerOutlet.toggle();
        } else {
            this.playFrom(this.tracks, this.start);
        }
    }

    // Before listening, they only choose the track to start with.
    previous()
    {
        if (this.isLive) {
            this.playerOutlet.previous();
        } else {
            this.start = Math.max(0, this.start - 1);
            this.render();
        }
    }

    next()
    {
        if (this.isLive) {
            this.playerOutlet.next();
        } else {
            this.start = Math.max(0, Math.min(this.tracks.length - 1, this.start + 1));
            this.render();
        }
    }

    seek(event)
    {
        if (this.isLive) {
            this.playerOutlet.seekTo(Number(event.target.value));
        }
    }

    // The player at the bottom moved on, or was given something else.
    follow()
    {
        if (this.isLive || this.wasLive) {
            this.render();
        }
    }

    playerOutletConnected()
    {
        this.follow();
    }

    get isLive()
    {
        return listening?.page === this.page && this.hasPlayerOutlet;
    }

    get page()
    {
        return window.location.pathname + window.location.search;
    }

    searchSoon()
    {
        // What was found no longer fits: not to be played in the meantime.
        this.listenTarget.disabled = true;
        this.playTarget.disabled = !this.isLive;
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.search(), 200);
    }

    async search()
    {
        clearTimeout(this.timer);
        this.request?.abort();
        const request = this.request = new AbortController();
        const query = new URLSearchParams(this.fields());

        query.set('draw', this.seed);
        this.listenTarget.disabled = true;

        try {
            const response = await fetch(`${this.urlValue}?${query}`, { signal: request.signal });

            if (!response.ok) {
                throw new Error(response.status);
            }

            this.show(await response.json());

            if (this.isLive) {
                this.replaceNext();
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                this.show({ tracks: [], matching: 0, unmeasured: 0 }, 'La recherche a échoué. Réessaie.');
            }
        }
    }

    show(found, problem = null)
    {
        const { tracks, matching, unmeasured } = found;

        this.found = found;
        this.tracks = tracks;
        this.start = 0;
        this.listenTarget.disabled = !tracks.length;
        // Any other order always gives the same tracks.
        this.drawTarget.hidden = this.element.elements['smart_playlist[sort]'].value !== 'random';

        const count = tracks.length
            ? `${tracks.length} titre${tracks.length > 1 ? 's' : ''}${matching > tracks.length ? ` parmi ${matching}` : ''}`
            : 'Aucun titre ne correspond. Enlève un genre ou un réglage.';
        const waiting = unmeasured ? ` · ${unmeasured} pas encore mesuré${unmeasured > 1 ? 's' : ''}` : '';

        this.countTarget.textContent = problem ?? count + waiting;
        this.render();
    }

    // While listening: the current track goes on, then come the tracks just found.
    replaceNext()
    {
        const { track } = this.playerOutlet.playing;

        if (track && this.tracks.length) {
            const tracks = [track, ...this.tracks.filter((other) => other.id !== track.id)];

            this.dispatch('queue', { prefix: 'track-list', detail: { tracks, index: 0 } });
        }

        listening = { page: this.page, fields: this.fields(), found: this.found };
        this.render();
    }

    render()
    {
        this.wasLive = this.isLive;

        const { track, next, paused, time, duration } = this.isLive
            ? this.playerOutlet.playing
            : { track: this.tracks[this.start], next: this.tracks.slice(this.start + 1), paused: true, time: 0, duration: 0 };

        // Several times a second while playing: the track itself is only drawn when it changes.
        const shown = [track, ...next.slice(0, 4)].filter(Boolean);
        const key = shown.map(({ id }) => id).join();

        if (key !== this.shownKey) {
            this.shownKey = key;
            this.renderTracks(shown);
        }

        this.playTarget.disabled = !track;
        this.playTarget.classList.toggle('is-playing', !paused);
        this.playTarget.setAttribute('aria-label', paused ? 'Lecture' : 'Pause');
        this.progressTarget.disabled = !duration;
        this.progressTarget.max = duration || 1;
        this.progressTarget.value = time;
        this.elapsedTarget.textContent = this.clock(time);
        this.durationTarget.textContent = duration ? this.clock(duration) : '-:--';
    }

    renderTracks([track, ...next])
    {
        this.coverTarget.hidden = !track?.cover;

        if (track?.cover) {
            this.coverTarget.src = track.cover;
        }

        this.titleTarget.textContent = track?.title ?? '';
        this.artistsTarget.textContent = track?.artists ?? '';
        this.nextTarget.replaceChildren(...next.map((other) => {
            const item = document.createElement('li');
            item.textContent = `${other.title} · ${other.artists}`;

            return item;
        }));
    }

    clock(seconds)
    {
        return `${Math.floor(seconds / 60)}:${String(Math.floor(seconds % 60)).padStart(2, '0')}`;
    }

    // The settings as they are, without what belongs to this very page.
    fields()
    {
        return [...new FormData(this.element)].filter(([name]) => !/\[(_token|name)\]$/.test(name));
    }

    restore()
    {
        const { fields } = listening;

        this.element.querySelectorAll('[name]').forEach((field) => {
            if (/\[(_token|name)\]$/.test(field.name)) {
                return;
            }

            if (field.type === 'checkbox') {
                field.checked = fields.some(([name, value]) => name === field.name && value === field.value);

                if (field.checked) {
                    field.closest('.smart-chip').classList.remove('smart-chip--extra');
                }
            } else {
                field.value = fields.find(([name]) => name === field.name)?.[1] ?? '';
            }
        });

        this.dialTargets.forEach((dial) => this.slider(dial).value = this.sent(dial).value === '' ? 50 : this.sent(dial).value);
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
