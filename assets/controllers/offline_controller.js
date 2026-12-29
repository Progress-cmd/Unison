import { Controller } from '@hotwired/stimulus';
import device from '../offline/device.js';

// On every page of a logged-in visitor (base.html.twig): wakes up what this device keeps, and says
// when there is no network.
export default class extends Controller
{
    static targets = ['kept'];
    static values = { account: String };

    connect()
    {
        device.start(this.accountValue);
        this.render();
    }

    render()
    {
        this.keptTarget.hidden = !device.here.size;
        document.querySelectorAll('[data-offline-count]').forEach(count => {
            count.textContent = device.tracks.length || '';
        });
    }

    // « Déconnexion »: the music of this account leaves the device with it.
    forget(event)
    {
        if (device.supported && event.target.matches('[data-offline-forget]')) {
            device.forget().catch(() => {});
        }
    }
}
