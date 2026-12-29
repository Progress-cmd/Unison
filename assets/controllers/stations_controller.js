import { Controller } from '@hotwired/stimulus';

// The tiles of the home page (templates/shared/_stations.html.twig): each starts a queue, played by
// player_controller. And the switch that turns them all on or off.
export default class extends Controller
{
    async play({ currentTarget: tile, params })
    {
        // One tap, one queue: the first notes may take a second to come.
        if (tile.ariaBusy === 'true') {
            return;
        }

        tile.ariaBusy = 'true';

        try {
            const response = await fetch(params.url);

            if (!response.ok || response.redirected) {
                throw new Error();
            }

            const { tracks, origin, message } = await response.json();

            if (!tracks.length) {
                this.dispatch('empty', { detail: { message } });

                return;
            }

            this.dispatch('play', { detail: { tracks, origin } });
        } catch {
            this.dispatch('empty', { detail: { message: 'Lecture impossible : pas de connexion.' } });
        } finally {
            tile.ariaBusy = null;
        }
    }

    // The switch, sent as soon as it's moved.
    save({ target })
    {
        target.form.requestSubmit();
    }
}
