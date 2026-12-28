// How close to the edge of the list a dragged row makes it scroll, in pixels.
const EDGE = 48;

// A row of the queue dragged by its handle, with the mouse or a finger (pointer events: the HTML
// drag and drop doesn't exist on phones). The row follows the pointer, the others make room.
export default class QueueDrag
{
    row = null;

    // onDrop(from, to): positions in the list, before and after. viewTop(): where the rows start to
    // be visible, under the sticky header.
    constructor(panel, list, viewTop, onDrop)
    {
        this.panel = panel;
        this.list = list;
        this.viewTop = viewTop;
        this.onDrop = onDrop;
    }

    get active()
    {
        return this.row !== null;
    }

    start(event)
    {
        if (this.active || event.button !== 0) {
            return;
        }

        this.row = event.target.closest('li');
        this.from = this.position();
        this.y = event.clientY;
        this.grip = event.clientY - this.row.getBoundingClientRect().top;
        this.row.classList.add('is-dragged');

        // On the list, not the row: the pointer is followed even out of the window.
        this.list.setPointerCapture(event.pointerId);
        this.listeners = new AbortController();

        const options = { signal: this.listeners.signal };

        this.list.addEventListener('pointermove', move => { this.y = move.clientY; this.place(); }, options);
        this.list.addEventListener('pointerup', () => this.drop(), options);
        this.list.addEventListener('pointercancel', () => this.cancel(), options);

        this.frame = requestAnimationFrame(() => this.scroll());
    }

    // Puts the row where the pointer is. The others are the ones moved in the page, so the dragged
    // row never leaves it.
    place()
    {
        const wanted = this.y - this.grip;
        const middle = wanted + this.row.offsetHeight / 2;
        let next, previous;

        while ((next = this.row.nextElementSibling) && middle > this.top(next) + next.offsetHeight / 2) {
            this.row.before(next);
        }

        while ((previous = this.row.previousElementSibling) && middle < this.top(previous) + previous.offsetHeight / 2) {
            this.row.after(previous);
        }

        this.row.style.translate = `0 ${wanted - this.top(this.row)}px`;
    }

    // Held near the top or the bottom: the list scrolls, faster closer to the edge.
    scroll()
    {
        const above = this.viewTop() + EDGE - this.y;
        const below = this.y - (this.panel.getBoundingClientRect().bottom - EDGE);
        const speed = Math.min(Math.max(above, below, 0), EDGE) / 4;

        if (speed > 0) {
            this.panel.scrollTop += above > below ? -speed : speed;
            this.place();
        }

        this.frame = requestAnimationFrame(() => this.scroll());
    }

    // Where a row is on the screen, whatever its translate.
    top(row)
    {
        return this.list.getBoundingClientRect().top + row.offsetTop - this.list.offsetTop;
    }

    position()
    {
        return Array.from(this.list.children).indexOf(this.row);
    }

    drop()
    {
        const to = this.position();

        this.stop();
        this.onDrop(this.from, to);
    }

    // The row goes back where it was.
    cancel()
    {
        const row = this.row;
        const others = Array.from(this.list.children).filter(other => other !== row);

        others.slice(0, this.from).forEach(other => row.before(other));
        row.after(...others.slice(this.from));
        this.stop();
    }

    stop()
    {
        cancelAnimationFrame(this.frame);
        this.listeners.abort();
        this.row.classList.remove('is-dragged');
        this.row.style.translate = '';
        this.row = null;
    }
}
