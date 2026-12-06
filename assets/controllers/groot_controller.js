import { Controller } from '@hotwired/stimulus';

// « Groot » (templates/base.html.twig): branches grow up both sides of the screen, leaves open
// along them, and a little sapling in its pot pops up in a corner to say the only thing it knows.
// Called by a secret word of the search bar (magic_words_controller.js), or by a song a little tree
// would dance to (player_controller.js): then the sapling dances while it is there. Above
// everything for a few seconds, never clickable; nothing when the system asks for less motion.
const SVG = 'http://www.w3.org/2000/svg';
const WORDS = ['Je s\'appelle Groot.', 'Je s\'appelle Groot !', 'Je s\'appelle Groot ?', 'Je… s\'appelle… Groot.'];
const STAY = 6500;
const DANCE = 11000;

const random = (min, max) => min + Math.random() * (max - min);

export default class extends Controller
{
    static targets = ['branches', 'sapling', 'bubble'];

    grow(event)
    {
        if (matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        if (document.hidden) {
            document.addEventListener('visibilitychange', () => this.grow(event), { once: true });

            return;
        }

        const dance = Boolean(event?.detail?.dance);

        // Called again while it was going: it starts over.
        if (this.element.classList.contains('is-leaving')) {
            clearTimeout(this.goneTimer);
            this.element.classList.remove('is-here', 'is-leaving', 'is-dancing');
        }

        // Already there: the sapling just speaks again (and dances if a song asks).
        if (this.element.classList.contains('is-here')) {
            this.speak();
            this.element.classList.toggle('is-dancing', dance || this.element.classList.contains('is-dancing'));
            clearTimeout(this.leaveTimer);
            this.leaveTimer = setTimeout(() => this.leave(), dance ? DANCE : STAY);

            return;
        }

        this.element.classList.add('is-here');
        this.element.classList.toggle('is-dancing', dance);
        this.drawBranches();
        this.speak();
        this.leaveTimer = setTimeout(() => this.leave(), dance ? DANCE : STAY);
    }

    disconnect()
    {
        clearTimeout(this.leaveTimer);
        clearTimeout(this.goneTimer);
    }

    speak()
    {
        this.bubbleTarget.textContent = WORDS[Math.floor(Math.random() * WORDS.length)];
        // Starts the pop of the bubble again.
        this.bubbleTarget.classList.remove('is-speaking');
        void this.bubbleTarget.offsetWidth;
        this.bubbleTarget.classList.add('is-speaking');
    }

    // Three or four branches on each side, from the bottom edge, winding up to between a third and
    // two thirds of the screen; leaves open behind the tip as it passes.
    drawBranches()
    {
        const width = window.innerWidth;
        const height = window.innerHeight;
        const svg = this.branchesTarget;

        svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
        svg.replaceChildren();

        for (const side of [0, 1]) {
            const count = width < 700 ? 2 : 3 + Math.round(Math.random());

            for (let i = 0; i < count; i++) {
                // Close to the edges: the middle stays free for the sapling and the page.
                const baseX = side === 0 ? random(0, 0.09) * width : random(0.91, 1) * width;
                const lean = side === 0 ? 1 : -1;
                const top = height * random(0.3, 0.68);

                this.branch(svg, baseX, height + 10, top, lean, random(0, 500));
            }
        }
    }

    branch(svg, x, bottom, top, lean, delay)
    {
        // A wavy line upwards, leaning a little towards the middle of the screen.
        const steps = 4;
        const rise = (bottom - top) / steps;
        let d = `M${x.toFixed(1)} ${bottom}`;
        let cx = x;

        for (let s = 1; s <= steps; s++) {
            const y = bottom - rise * s;
            const nx = cx + lean * random(4, 22);
            const bend = (s % 2 ? 1 : -1) * random(14, 34);

            d += ` Q${(cx + bend).toFixed(1)} ${(y + rise / 2).toFixed(1)} ${nx.toFixed(1)} ${y.toFixed(1)}`;
            cx = nx;
        }

        const path = document.createElementNS(SVG, 'path');

        path.setAttribute('d', d);
        path.setAttribute('class', 'groot-branch');
        path.style.strokeWidth = random(5, 9).toFixed(1);
        svg.append(path);

        const length = path.getTotalLength();
        const duration = 1400 + length * 1.2;

        path.style.strokeDasharray = `${length}`;
        path.animate([{ strokeDashoffset: length }, { strokeDashoffset: 0 }], { duration, delay, easing: 'cubic-bezier(0.3, 0.7, 0.4, 1)', fill: 'both' });

        // Leaves every 40 px or so, alternately on each side, opening once the branch is there.
        for (let at = 40; at < length - 10; at += random(34, 52)) {
            const point = path.getPointAtLength(at);
            const leaf = document.createElementNS(SVG, 'path');
            const angle = (Math.random() < 0.5 ? -1 : 1) * random(30, 75) - 90;
            const size = random(0.7, 1.25);

            leaf.setAttribute('d', 'M0 0 C4 -5 12 -6 18 0 C12 6 4 5 0 0 Z');
            leaf.setAttribute('class', `groot-leaf groot-leaf--${1 + Math.floor(Math.random() * 3)}`);
            leaf.setAttribute('transform', `translate(${point.x.toFixed(1)} ${point.y.toFixed(1)}) rotate(${angle.toFixed(0)}) scale(${size.toFixed(2)})`);
            svg.append(leaf);

            leaf.animate([{ scale: 0, opacity: 0 }, { scale: 1, opacity: 1 }], {
                duration: 380,
                delay: delay + (at / length) * duration * 0.85,
                easing: 'cubic-bezier(0.3, 1.6, 0.5, 1)',
                fill: 'both',
            });
        }
    }

    // The leaves fall, the branches and the sapling go back down.
    leave()
    {
        this.element.classList.add('is-leaving');

        for (const leaf of this.branchesTarget.querySelectorAll('.groot-leaf')) {
            leaf.animate([{ translate: '0 0', opacity: 1 }, { translate: `${random(-30, 30).toFixed(0)}px ${random(80, 200).toFixed(0)}px`, opacity: 0 }], {
                duration: random(700, 1300),
                easing: 'ease-in',
                fill: 'forwards',
            });
        }

        for (const branch of this.branchesTarget.querySelectorAll('.groot-branch')) {
            const length = branch.getTotalLength();

            branch.animate([{ strokeDashoffset: 0 }, { strokeDashoffset: length }], { duration: 1100, delay: 400, easing: 'ease-in', fill: 'forwards' });
        }

        this.goneTimer = setTimeout(() => {
            this.element.classList.remove('is-here', 'is-leaving', 'is-dancing');
            this.bubbleTarget.classList.remove('is-speaking');
            this.branchesTarget.replaceChildren();
        }, 1600);
    }
}
