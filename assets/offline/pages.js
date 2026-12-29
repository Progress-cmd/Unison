import network from './network.js';

// The pages this device can open without a network: those already opened, which the service worker keeps
// (public/sw.js). Here: the links to the others are greyed, and say why instead of leading elsewhere.
const VISITED = 'offline-visited';
const OFFLINE = '/library/offline';

// Address → kept. Known beforehand, so that a page is drawn right at once.
let kept = new Set();

const address = ({ pathname, search }) => pathname + search;

async function read()
{
    try {
        // open() would create it, on a device that keeps nothing.
        const keys = await caches.has(VISITED) ? await (await caches.open(VISITED)).keys() : [];

        kept = new Set([...keys.map(request => address(new URL(request.url))), OFFLINE]);
    } catch {
        kept = new Set();
    }
}

function mark(root = document)
{
    root.querySelectorAll('a[href^="/"]').forEach(link => {
        link.toggleAttribute('data-kept', kept.has(address(new URL(link.href, window.location.href))));
    });
}

async function update()
{
    if (!network.online) {
        await read();
        mark();
    }
}

// The date of a copy: the service worker writes it in the page.
async function showCopy()
{
    const at = Number(document.querySelector('meta[name="kept-at"]')?.content);
    const date = document.querySelector('[data-kept-date]');

    if (date) {
        date.textContent = at ? `Page gardée le ${new Date(at).toLocaleDateString('fr-FR', { day: 'numeric', month: 'long' })}.` : '';
    }

    // Opened from its copy: nobody may have noticed yet that the network is gone.
    if (at) {
        await network.check();
    }

    await update();
}

document.addEventListener('turbo:load', showCopy);
document.addEventListener('turbo:frame-load', () => !network.online && mark());
document.addEventListener('turbo:before-render', event => !network.online && mark(event.detail.newBody));
window.addEventListener('unison:network', update);
// More rows in a long list, or the lists of the page « Hors ligne ».
window.addEventListener('unison:rows', () => !network.online && mark());

document.addEventListener('turbo:before-visit', event => {
    const url = new URL(event.detail.url);

    if (network.online || !kept.size || kept.has(address(url))) {
        return;
    }

    event.preventDefault();
    // The network may just be back.
    network.check().then(online => {
        if (online) {
            window.Turbo.visit(url.href);
        } else {
            window.dispatchEvent(new CustomEvent('unison:notice', { detail: { message: 'Pas de connexion : cette page n\'est pas sur cet appareil.' } }));
        }
    });
});
