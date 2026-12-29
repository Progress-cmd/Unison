import { Controller } from '@hotwired/stimulus';

// « Lire » and « Lecture aléatoire » at the top of a page: they start its list of tracks
// (track_list_controller.js), as a click on one of its rows does.
export default class extends Controller
{
    play({ params: { shuffle } })
    {
        const list = document.querySelector('main .track-list[data-controller~="track-list"]');

        this.application.getControllerForElementAndIdentifier(list, 'track-list')?.playAll(shuffle);
    }
}
