import { Controller } from '@hotwired/stimulus';

// The mood page (templates/playlist/smart_form.html.twig): each change asks for the tracks that fit,
// shows the first ones, and « Écouter » plays exactly those.
export default class extends Controller
{
    static targets = ['dial', 'listen', 'preview', 'cover', 'title', 'artists', 'next', 'count', 'draw'];
    static values = { url: String };

    connect()
    {
        this.tracks = [];
        this.seed = this.newSeed();
        this.dialTargets.forEach((dial) => this.paint(dial));
        this.search();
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

    listen()
    {
        if (this.tracks.length) {
            // As discover_controller.js does: the player already listens to it.
            this.dispatch('play', { prefix: 'discover', detail: { tracks: this.tracks, index: 0 } });
        }
    }

    searchSoon()
    {
        // What is shown no longer fits: not to be played in the meantime.
        this.listenTarget.disabled = true;
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.search(), 200);
    }

    async search()
    {
        clearTimeout(this.timer);
        this.request?.abort();
        const request = this.request = new AbortController();
        const query = new URLSearchParams(new FormData(this.element));

        [...query.keys()].filter((key) => key.endsWith('[_token]')).forEach((key) => query.delete(key));
        query.set('draw', this.seed);
        this.listenTarget.disabled = true;
        // Any other order always gives the same tracks.
        this.drawTarget.hidden = query.get('smart_playlist[sort]') !== 'random';

        try {
            const response = await fetch(`${this.urlValue}?${query}`, { signal: request.signal });

            if (!response.ok) {
                throw new Error(response.status);
            }

            this.show(await response.json());
        } catch (error) {
            if (error.name !== 'AbortError') {
                this.show({ tracks: [], matching: 0, unmeasured: 0 }, 'La recherche a échoué. Réessaie.');
            }
        }
    }

    show({ tracks, matching, unmeasured }, problem = null)
    {
        const [first, ...others] = tracks;

        this.tracks = tracks;
        this.listenTarget.disabled = !first;
        this.coverTarget.hidden = !first?.cover;

        if (first?.cover) {
            this.coverTarget.src = first.cover;
        }

        this.titleTarget.textContent = first?.title ?? '';
        this.artistsTarget.textContent = first?.artists ?? '';
        this.nextTarget.replaceChildren(...others.slice(0, 4).map((track) => {
            const item = document.createElement('li');
            item.textContent = `${track.title} · ${track.artists}`;

            return item;
        }));

        const count = first
            ? `${tracks.length} titre${tracks.length > 1 ? 's' : ''}${matching > tracks.length ? ` parmi ${matching}` : ''}`
            : 'Aucun titre ne correspond. Enlève un genre ou un réglage.';
        const waiting = unmeasured ? ` · ${unmeasured} pas encore mesuré${unmeasured > 1 ? 's' : ''}` : '';

        this.countTarget.textContent = problem ?? count + waiting;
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
