import { Controller } from '@hotwired/stimulus';

// The cross of the year recap's banner (templates/shared/home.html.twig): the banner goes, and a
// cookie keeps it away for that year on this browser (the page no longer draws it). The recap
// itself stays in « Mes écoutes ».
export default class extends Controller
{
    static values = { year: Number };

    close()
    {
        document.cookie = `recap_banner_closed=${this.yearValue}; path=/; max-age=${60 * 60 * 24 * 400}; SameSite=Lax`;

        if (matchMedia('(prefers-reduced-motion: reduce)').matches) {
            this.element.remove();

            return;
        }

        this.element.classList.add('is-closing');
        this.element.addEventListener('transitionend', () => this.element.remove(), { once: true });
    }
}
