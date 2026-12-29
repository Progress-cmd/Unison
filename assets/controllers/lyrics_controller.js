import { Controller } from '@hotwired/stimulus';
import lyricsOf from '../player/lyrics.js';

// A line lights up a little before it is sung: time to read its first word.
const AHEAD = 0.2;
const MESSAGES = {
    loading: 'Recherche des paroles…',
    none: 'Pas de paroles pour ce titre.',
    instrumental: 'Titre instrumental : rien à chanter.',
    failed: 'Paroles indisponibles pour l\'instant. Réessaie un peu plus tard.',
};

// « Paroles », on the same element as the player: the words over the whole screen, following the music.
export default class extends Controller
{
    static targets = ['dialog', 'cover', 'title', 'artists', 'scroll', 'follow', 'progress', 'elapsed', 'duration', 'openText'];

    // The line being sung, and those shown.
    current = -1;
    lines = [];
    // Scrolled by hand: the words no longer follow the music.
    wandering = false;

    get player()
    {
        return this.application.getControllerForElementAndIdentifier(this.element, 'player');
    }

    get isOpen()
    {
        return this.dialogTarget.open;
    }

    disconnect()
    {
        this.closed();
    }

    open()
    {
        if (!this.player.currentTrack || this.isOpen) {
            return;
        }

        this.dialogTarget.showModal();
        this.show();
        this.frame = requestAnimationFrame(() => this.tick());
    }

    close()
    {
        this.dialogTarget.close();
    }

    closed()
    {
        cancelAnimationFrame(this.frame);
        this.keepAwake(false);
    }

    // Another track, or the detailed player opens: its button says whether there are lyrics. The small
    // player asks for nothing.
    async changed()
    {
        if (this.isOpen) {
            this.show();

            return;
        }

        const track = this.player.currentTrack;

        this.label();

        if (track && this.element.classList.contains('is-expanded')) {
            const lyrics = await lyricsOf(track);

            if (track === this.player.currentTrack) {
                this.label(lyrics?.kind);
            }
        }
    }

    label(kind = null)
    {
        const without = { none: 'Pas de paroles', instrumental: 'Instrumental' }[kind];

        const button = this.openTextTarget.closest('button');

        this.openTextTarget.textContent = without ?? 'Paroles';
        button.title = this.openTextTarget.textContent;
        button.disabled = Boolean(without);
    }

    async show()
    {
        const track = this.player.currentTrack;

        this.titleTarget.textContent = track.title;
        this.artistsTarget.textContent = track.artists;
        this.coverTargets.forEach(image => {
            image.hidden = !track.cover;
            image.src = track.cover ?? '';
        });
        this.fill('loading');

        const lyrics = await lyricsOf(track);

        // Another track meanwhile.
        if (track !== this.player?.currentTrack) {
            return;
        }

        this.fill(lyrics?.kind ?? 'failed', lyrics?.lines);
        this.label(lyrics?.kind);
    }

    fill(kind, lines = [])
    {
        const synced = kind === 'synced';

        this.lines = synced ? lines : [];
        this.current = -1;
        this.setWandering(false);
        this.scrollTarget.dataset.kind = kind;
        this.scrollTarget.scrollTop = 0;

        const rows = kind === 'text' ? [{ note: 'Ces paroles ne défilent pas avec la musique.' }, ...lines] : lines;

        this.scrollTarget.replaceChildren(...(rows.length ? rows : [{ note: MESSAGES[kind] }]).map(({ text, note }, index) => {
            const row = document.createElement(synced ? 'button' : 'p');

            row.textContent = note ?? text;
            row.classList.toggle('lyrics-note', note !== undefined);

            if (synced) {
                row.type = 'button';
                row.dataset.action = 'lyrics#jump';
                row.dataset.lyricsIndexParam = index;
            }

            return row;
        }));
    }

    // Several times a second while open; the screen off, the browser stops it by itself.
    tick()
    {
        const { audio } = this.player;
        const { currentTime, duration } = audio;

        this.progressTarget.max = duration || 100;
        this.progressTarget.value = currentTime;
        this.progressTarget.style.setProperty('--played', `${100 * currentTime / (duration || 1)}%`);
        this.elapsedTarget.textContent = this.player.formatTime(currentTime);
        this.durationTarget.textContent = this.player.formatTime(duration || 0);
        this.keepAwake(!audio.paused);

        const line = this.lines.findLastIndex(({ at }) => at <= currentTime + AHEAD);

        if (line !== this.current) {
            this.light(line);
        }

        this.frame = requestAnimationFrame(() => this.tick());
    }

    light(line)
    {
        // Straight to its place when opened in the middle of a track.
        const smooth = this.current !== -1;

        this.current = line;
        [...this.scrollTarget.children].forEach((row, index) => {
            row.classList.toggle('is-sung', index < line);
            row.toggleAttribute('aria-current', index === line);
        });

        if (!this.wandering) {
            this.center(smooth);
        }
    }

    center(smooth = true)
    {
        const row = this.scrollTarget.children[Math.max(0, this.current)];

        if (!row || !this.lines.length) {
            return;
        }

        const moves = smooth && !matchMedia('(prefers-reduced-motion: reduce)').matches;

        // A little above the middle: what comes next matters more than what was sung.
        this.scrollTarget.scrollTo({
            top: row.offsetTop + row.offsetHeight / 2 - this.scrollTarget.clientHeight * 0.42,
            behavior: moves ? 'smooth' : 'instant',
        });
    }

    wander()
    {
        if (this.lines.length) {
            this.setWandering(true);
        }
    }

    follow()
    {
        this.setWandering(false);
        this.center();
    }

    setWandering(wandering)
    {
        this.wandering = wandering;
        this.followTarget.hidden = !wandering;
    }

    // A line touched: the music goes there.
    jump(event)
    {
        this.player.audio.currentTime = this.lines[event.params.index].at;
        this.follow();
    }

    seek()
    {
        this.player.audio.currentTime = this.progressTarget.value;
        this.follow();
    }

    // The screen stays on while the words go by; where the browser can't, it turns off as usual.
    async keepAwake(awake)
    {
        if (awake === Boolean(this.awake) || !navigator.wakeLock) {
            return;
        }

        if (!awake) {
            const lock = await this.awake;

            this.awake = null;
            lock?.release().catch(() => {});

            return;
        }

        const asked = navigator.wakeLock.request('screen').catch(() => null);

        this.awake = asked;
        // Taken back by the browser when the page is hidden: asked again once it is seen.
        (await asked)?.addEventListener('release', () => {
            if (this.awake === asked) {
                this.awake = null;
            }
        });
    }
}
