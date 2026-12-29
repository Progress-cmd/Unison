import { Controller } from '@hotwired/stimulus';
import device from '../offline/device.js';

// The "Options du titre" sheet (templates/shared/_track_options.html.twig), one for the whole page.
// Opened by the ⋮ button of a track: the button, or one of its parents, carries the track
// as JSON in data-track (same object as the player's queue items).
export default class extends Controller
{
    static targets = ['dialog', 'cover', 'title', 'artists', 'playlist', 'links', 'linkTemplate', 'download', 'downloadLabel'];

    open(event)
    {
        const source = event.currentTarget.closest('[data-track]');

        if (!source) {
            return;
        }

        this.track = JSON.parse(source.dataset.track);

        this.coverTarget.src = this.track.cover ?? '';
        this.coverTarget.hidden = !this.track.cover;
        this.titleTarget.textContent = this.track.title;
        this.artistsTarget.textContent = this.track.artists;

        // "Ajouter à une playlist" opens the existing playlist sheet with this track.
        this.playlistTarget.dataset.playlistPickerUrlParam = this.track.playlistsUrl;
        this.playlistTarget.dataset.playlistPickerTitleParam = this.track.title;

        this.renderLinks();
        this.renderDownload();

        this.dialogTarget.showModal();

        // showModal() focuses the first action, drawn with a ring as if chosen: the sheet takes
        // the focus instead. Tab still goes to the first action.
        this.dialogTarget.focus();
    }

    close()
    {
        this.dialogTarget.close();
    }

    // A tap on the dark area around the sheet closes it, like "Fermer".
    closeOnBackdrop(event)
    {
        if (event.target === this.dialogTarget) {
            this.close();
        }
    }

    playNext()
    {
        this.dispatch('play-next', { detail: { track: this.track } });
        this.close();
    }

    addToQueue()
    {
        this.dispatch('add-to-queue', { detail: { track: this.track } });
        this.close();
    }

    startRadio()
    {
        this.dispatch('radio', { detail: { track: this.track } });
        this.close();
    }

    // « Télécharger », then the way to stop it or to take it off the device. A track kept by a playlist
    // or an album downloaded leaves with it: here, only its name.
    renderDownload()
    {
        if (!this.track) {
            return;
        }

        const { here, running, list } = device.trackStatus(this.track.url);
        const state = list && here ? 'done' : (here ? 'remove' : (running ? 'running' : 'none'));
        const button = this.downloadTarget.querySelector('button');

        this.downloadTarget.hidden = !device.supported || (this.track.playable === false && !here);
        button.dataset.state = state;
        button.disabled = state === 'done';
        this.downloadLabelTarget.textContent = {
            none: 'Télécharger',
            running: 'Arrêter le téléchargement',
            remove: 'Retirer de cet appareil',
            done: `Sur cet appareil, avec « ${list} »`,
        }[state];
    }

    async download()
    {
        const { track } = this;
        const { state } = this.downloadTarget.querySelector('button').dataset;

        this.close();

        try {
            if (state === 'none') {
                await device.downloadTrack(this.downloadTarget.dataset.url.replace(/0$/, track.id));
                this.notice(`« ${track.title} » se télécharge sur cet appareil`);
            } else {
                await device.removeTrack(track.url);
                this.notice(state === 'running' ? 'Téléchargement arrêté' : `« ${track.title} » n'est plus sur cet appareil`);
            }
        } catch (error) {
            this.notice(error.message);
        }
    }

    // In the player's toast.
    notice(message)
    {
        window.dispatchEvent(new CustomEvent('unison:notice', { detail: { message } }));
    }

    // "Voir l'album" and one "Voir <artiste>" per artist.
    renderLinks()
    {
        const links = [];

        if (this.track.album) {
            links.push(this.createLink(this.track.album.url, `Voir l'album « ${this.track.album.title} »`, 'album'));
        }

        for (const artist of this.track.artistLinks ?? []) {
            links.push(this.createLink(artist.url, `Voir ${artist.name}`, 'artist'));
        }

        this.linksTarget.replaceChildren(...links);
        this.linksTarget.hidden = links.length === 0;
    }

    createLink(url, label, kind)
    {
        const item = this.linkTemplateTarget.content.cloneNode(true);
        const link = item.querySelector('a');

        link.href = url;
        link.querySelector('span').textContent = label;
        // An <svg> has no .hidden property: the attribute itself has to go.
        link.querySelector(`[data-icon="${kind}"]`).removeAttribute('hidden');

        return item;
    }
}
