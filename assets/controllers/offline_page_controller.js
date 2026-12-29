import { Controller } from '@hotwired/stimulus';
import device from '../offline/device.js';
import network from '../offline/network.js';

// The page « Hors ligne »: what this device keeps, and how much room is left. Everything comes from
// the device, the page also opens without a network.
export default class extends Controller
{
    static targets = ['summary', 'size', 'gauge', 'room', 'lists', 'empty', 'unsupported', 'panel', 'list', 'track', 'icon'];

    async connect()
    {
        this.unsupportedTarget.hidden = device.supported;
        this.panelTarget.hidden = !device.supported;

        if (!device.supported) {
            return;
        }

        network.check();
        await device.ready;
        this.render();
    }

    render()
    {
        // A dozen tracks can arrive in the same moment.
        cancelAnimationFrame(this.frame);
        this.frame = requestAnimationFrame(() => this.draw());
    }

    disconnect()
    {
        cancelAnimationFrame(this.frame);
    }

    async draw()
    {
        const { tracks } = device;
        const size = tracks.reduce((sum, track) => sum + track.size, 0);
        const { room } = await device.space();

        this.summaryTarget.textContent = `${tracks.length || 'Aucun'} titre${tracks.length > 1 ? 's' : ''} sur cet appareil`;
        this.sizeTarget.textContent = tracks.length ? this.weight(size) : '';
        this.gaugeTarget.style.width = room === Infinity ? 0 : `${100 * size / (size + room)}%`;
        this.roomTarget.textContent = this.roomLeft(room, tracks.length ? size / tracks.length : 3.8e6);
        this.emptyTarget.hidden = device.lists.size > 0;

        // The lists already there stay: one may be open.
        const rows = new Map([...this.listsTarget.children].map(row => [row.dataset.key, row]));

        for (const list of device.lists.values()) {
            const row = rows.get(list.key) ?? this.addList(list);

            rows.delete(list.key);
            this.fillList(row, list);
        }

        rows.forEach(row => row.remove());
        // Their pages may be here too (assets/offline/pages.js).
        window.dispatchEvent(new CustomEvent('unison:rows'));
    }

    addList(list)
    {
        const row = this.listTarget.content.firstElementChild.cloneNode(true);
        const icon = this.iconTargets.find(template => template.dataset.icon === list.icon);
        const cover = list.icon === 'album' && list.tracks[0]?.cover;

        row.dataset.key = list.key;

        if (cover) {
            const image = document.createElement('img');

            image.src = cover;
            image.alt = '';
            row.querySelector('.offline-list-picture').append(image);
        } else {
            row.querySelector('.offline-list-picture').append(icon.content.cloneNode(true));
        }

        row.querySelector('details').addEventListener('toggle', () => this.fillTracks(row));
        this.listsTarget.append(row);

        return row;
    }

    fillList(row, list)
    {
        const { total, done, size, complete, running } = device.status(list.key);
        const titles = `titre${total > 1 ? 's' : ''}`;

        row.querySelector('.offline-list-name').textContent = list.name;
        row.querySelector('.offline-list-note').textContent = complete
            ? [list.kind, `${total} ${titles}`, this.weight(size)].filter(Boolean).join(' · ')
            : `${running ? 'Téléchargement' : 'Incomplet'} · ${done} / ${total} ${titles}`;
        row.querySelector('.offline-list-remove').setAttribute('aria-label', `Retirer « ${list.name} » de cet appareil`);
        row.querySelector('.offline-list-resume').hidden = complete || running;
        // The tracks downloaded one by one have no page.
        row.querySelector('.offline-list-page').hidden = !list.page;
        row.querySelector('.offline-list-page').href = list.page ?? '';
        this.fillTracks(row);
    }

    // Only when open: a list can be long.
    fillTracks(row)
    {
        const list = device.lists.get(row.dataset.key);

        if (!list || !row.querySelector('details').open) {
            return;
        }

        const tracks = list.tracks.filter(track => device.has(track.url));
        const shown = tracks.map(track => track.id).join();

        if (row.dataset.shown === shown) {
            return;
        }

        row.dataset.shown = shown;
        row.querySelector('.track-list').replaceChildren(...tracks.map(track => this.track(track)));
    }

    // As templates/library/_track.html.twig, for track_list_controller.js.
    track(track)
    {
        const row = this.trackTarget.content.firstElementChild.cloneNode(true);
        const cover = row.querySelector('.track-cover');

        row.classList.add(`track-${track.id}`);
        row.dataset.url = track.url;
        row.dataset.track = JSON.stringify(track);
        row.querySelector('[data-action="track-list#play"]').setAttribute('aria-label', `Lire ${track.title}`);
        row.querySelector('[data-action="track-options#open"]').setAttribute('aria-label', `Options de « ${track.title} »`);
        row.querySelector('.track-title').textContent = track.title;
        row.querySelector('.track-artists').textContent = track.artists;
        row.querySelector('.track-duration').textContent = this.time(track.duration);

        if (track.cover) {
            cover.src = track.cover;
        } else {
            cover.removeAttribute('src');
        }

        return row;
    }

    shuffle(event)
    {
        const list = device.lists.get(this.keyOf(event));
        const tracks = list.tracks.filter(track => device.has(track.url));

        for (let i = tracks.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));

            [tracks[i], tracks[j]] = [tracks[j], tracks[i]];
        }

        if (tracks.length) {
            this.dispatch('play', { prefix: 'track-list', detail: { tracks, index: 0 } });
        }
    }

    async resume(event)
    {
        try {
            await device.download(this.keyOf(event));
        } catch (error) {
            window.dispatchEvent(new CustomEvent('unison:notice', { detail: { message: error.message } }));
        }
    }

    remove(event)
    {
        const key = this.keyOf(event);

        if (window.confirm(`Retirer « ${device.lists.get(key).name} » de cet appareil ? Rien ne change dans Unison.`)) {
            device.remove(key);
        }
    }

    // --- Internal helpers ---

    keyOf(event)
    {
        return event.currentTarget.closest('[data-key]').dataset.key;
    }

    weight(bytes)
    {
        return bytes >= 1e9
            ? `${(bytes / 1e9).toFixed(1).replace('.', ',')} Go`
            : `${Math.max(1, Math.round(bytes / 1e6))} Mo`;
    }

    roomLeft(room, each)
    {
        if (room === Infinity) {
            return '';
        }

        const count = Math.floor(room / each);
        // An estimate: two figures are enough.
        const step = 10 ** Math.max(0, String(count).length - 2);

        return count > 10000
            ? 'Il reste largement de la place.'
            : `Il reste de la place pour environ ${(Math.floor(count / step) * step).toLocaleString('fr-FR')} titres.`;
    }

    time(seconds)
    {
        const minutes = Math.floor(seconds / 60);

        return `${minutes}:${String(seconds % 60).padStart(2, '0')}`;
    }
}
