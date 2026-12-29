import { Controller } from '@hotwired/stimulus';
import device from '../offline/device.js';

// « Télécharger » on a playlist, an album or the favourites (library/_download.html.twig). The same
// button then follows the download, stops it, and at the end takes the list off the device.
export default class extends Controller
{
    static targets = ['button', 'label', 'bar'];
    static values = { key: String, name: String, size: String };

    connect()
    {
        this.element.hidden = !device.supported;
        this.render();

        // The list may have changed since it was downloaded.
        device.ready.then(() => device.lists.has(this.keyValue) && device.update(this.keyValue));
    }

    get state()
    {
        const status = device.status(this.keyValue);

        if (!status) {
            return this.starting ? 'running' : 'none';
        }

        return status.complete ? 'done' : (status.running ? 'running' : 'stopped');
    }

    render()
    {
        const { state } = this;
        const status = device.status(this.keyValue);
        const count = status ? `${status.done} / ${status.total}` : '';

        this.buttonTarget.dataset.state = state;
        this.buttonTarget.title = { running: 'Arrêter le téléchargement', done: 'Retirer de cet appareil' }[state] ?? '';
        this.barTarget.style.width = status?.total ? `${100 * status.done / status.total}%` : 0;
        this.labelTarget.textContent = {
            none: `Télécharger · ${this.sizeValue}`,
            running: status ? `${count} titres` : 'Préparation…',
            stopped: `Reprendre · ${count}`,
            done: 'Sur cet appareil',
        }[state];
    }

    async press()
    {
        const { state } = this;

        if (state === 'running') {
            device.pause(this.keyValue);

            return;
        }

        if (state === 'done') {
            if (window.confirm(`Retirer « ${this.nameValue} » de cet appareil ? Rien ne change dans Unison.`)) {
                await device.remove(this.keyValue);
            }

            return;
        }

        this.starting = true;
        this.render();

        try {
            await device.download(this.keyValue);
        } catch (error) {
            window.dispatchEvent(new CustomEvent('unison:notice', { detail: { message: error.message } }));
        } finally {
            this.starting = false;
            this.render();
        }
    }
}
