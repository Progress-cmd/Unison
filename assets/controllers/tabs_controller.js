import { Controller } from '@hotwired/stimulus';

// A row of tabs wider than the phone (templates/library/_tabs.html.twig) scrolls sideways: it opens
// on the current tab, even when it is one of the last.
export default class extends Controller
{
    connect()
    {
        // Once the fonts are there: they widen the tabs.
        document.fonts.ready.then(() => this.centre());
    }

    centre()
    {
        const current = this.element.querySelector('[aria-current="page"]');

        if (!current || this.element.scrollWidth <= this.element.clientWidth) {
            return;
        }

        // Centred in the row (as far as the row goes).
        const tab = current.getBoundingClientRect();
        const row = this.element.getBoundingClientRect();

        this.element.scrollLeft += tab.left - row.left - (row.width - tab.width) / 2;
    }
}
