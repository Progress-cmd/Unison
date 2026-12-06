import { Controller } from '@hotwired/stimulus';

// The year recap (templates/history/recap.html.twig): one slide at a time, like stories. A touch on
// the right goes on, on the left goes back; arrows and swipes too; Escape leaves. The numbers of
// a slide count up when it appears (not when the system asks for less motion).
export default class extends Controller
{
    static targets = ['slide', 'progress'];
    static values = { closeUrl: String };

    connect()
    {
        this.progressTarget.replaceChildren(...this.slideTargets.map(() => document.createElement('span')));
        this.show(0);
    }

    show(index)
    {
        this.index = Math.max(0, Math.min(index, this.slideTargets.length - 1));

        this.slideTargets.forEach((slide, i) => {
            slide.classList.toggle('is-active', i === this.index);
            slide.setAttribute('aria-hidden', String(i !== this.index));
            slide.inert = i !== this.index;
        });

        [...this.progressTarget.children].forEach((bar, i) => bar.classList.toggle('is-done', i <= this.index));

        this.countUp(this.slideTargets[this.index]);
    }

    next()
    {
        this.show(this.index + 1);
    }

    previous()
    {
        this.show(this.index - 1);
    }

    restart()
    {
        this.show(0);
    }

    // A third of the width on the left goes back, the rest goes on. Buttons and links keep their job.
    tap(event)
    {
        if (event.target.closest('a, button') || this.swiped) {
            this.swiped = false;
            return;
        }

        const box = this.element.querySelector('.recap-stage').getBoundingClientRect();

        if (event.clientX - box.left < box.width / 3) {
            this.previous();
        } else {
            this.next();
        }
    }

    key(event)
    {
        if (event.target.closest?.('input, textarea') || document.querySelector('dialog[open]')) {
            return;
        }

        if ('ArrowRight' === event.key) {
            this.next();
        } else if ('ArrowLeft' === event.key) {
            this.previous();
        } else if ('Escape' === event.key) {
            window.Turbo ? Turbo.visit(this.closeUrlValue) : window.location.assign(this.closeUrlValue);
            return;
        } else {
            return;
        }

        event.preventDefault();
        // The player's shortcuts (←/→ seek) stay out of the way while here.
        event.stopImmediatePropagation();
    }

    swipeStart(event)
    {
        this.startX = event.clientX;
    }

    swipeEnd(event)
    {
        const dx = event.clientX - (this.startX ?? event.clientX);

        if (Math.abs(dx) > 50) {
            this.swiped = true;
            dx < 0 ? this.next() : this.previous();
        }
    }

    countUp(slide)
    {
        const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;

        slide.querySelectorAll('[data-recap-count]').forEach(element => {
            const target = Number(element.dataset.recapCount);
            const decimals = Number(element.dataset.recapDecimals || 0);
            const format = value => value.toLocaleString('fr-FR', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });

            if (reduce || target === 0) {
                element.textContent = format(target);
                return;
            }

            const start = performance.now();
            const duration = 1100;
            const step = now => {
                const t = Math.min(1, (now - start) / duration);
                // Fast first, then slowing down onto the real number.
                element.textContent = format(target * (1 - Math.pow(1 - t, 3)));

                if (t < 1 && slide.classList.contains('is-active')) {
                    requestAnimationFrame(step);
                } else {
                    element.textContent = format(target);
                }
            };

            requestAnimationFrame(step);
        });
    }
}
