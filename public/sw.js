// Opens Unison without a network, on the page « Hors ligne ». Only for the devices that keep music
// (assets/offline/device.js registers it). It never touches the sound: the player reads the tracks
// kept by itself, and those that aren't go straight to the network, seeking included.
//
// The first Unison (v1) also installed a service worker at this address. A browser that still has it
// gets this one in its place: it empties the caches of v1, then leaves if the device keeps no music.
const TRACKS = 'offline-tracks';
const PAGES = 'offline-pages';
const HOME = '/library/offline';
// Longer than the slowest page: beyond, the network is there but nothing gets through (a tunnel, a lift…).
const PATIENCE = 8000;

self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        const names = await caches.keys();

        await Promise.all(names.filter(name => ![TRACKS, PAGES].includes(name)).map(name => caches.delete(name)));
        await self.clients.claim();

        if (!names.includes(TRACKS)) {
            await self.registration.unregister();
        }
    })());
});

// Asked by the page each time Unison opens: its copy, and the files it needs, follow the updates.
self.addEventListener('message', event => {
    if (event.data === 'refresh') {
        event.waitUntil(refresh().catch(() => {}));
    }
});

self.addEventListener('fetch', event => {
    const { request } = event;
    const url = new URL(request.url);

    if (request.method !== 'GET') {
        return;
    }

    if (/^fonts\.(googleapis|gstatic)\.com$/.test(url.hostname)) {
        event.respondWith(font(request));
    } else if (url.origin !== self.location.origin) {
        return;
    } else if (url.pathname.startsWith('/assets/')) {
        // Their name changes with their content: the copy is always right.
        event.respondWith(kept(request).then(copy => copy ?? fetch(request)));
    } else if (url.pathname.startsWith('/covers/')) {
        event.respondWith(fetch(request).catch(async () => await kept(request) ?? Response.error()));
    } else if (isPage(request)) {
        event.respondWith(page(request, url));
    }
});

// Opened by the browser, or by Turbo (which fetches it). Not the frames nor the next rows of a list.
function isPage(request)
{
    return request.mode === 'navigate'
        || ((request.headers.get('Accept') ?? '').includes('text/html') && !request.headers.has('Turbo-Frame'));
}

function kept(request)
{
    return caches.match(request, { ignoreVary: true });
}

async function page(request, url)
{
    const home = await kept(HOME);

    if (!home) {
        return fetch(request);
    }

    try {
        const response = await Promise.race([
            fetch(request),
            new Promise((resolve, reject) => setTimeout(() => reject(new Error('Too slow')), PATIENCE)),
        ]);

        // The server is there, Unison isn't (restarting…).
        if (![502, 503, 504].includes(response.status)) {
            return response;
        }
    } catch {
        // No network.
    }

    // Sent there rather than given its content under another address.
    return url.pathname === HOME ? home : Response.redirect(HOME);
}

async function font(request)
{
    const copy = await kept(request);

    if (copy) {
        return copy;
    }

    const response = await fetch(request.url, { mode: 'cors', credentials: 'omit' });

    if (response.ok) {
        const cache = await caches.open(PAGES);

        // A cache that is full doesn't keep the font from showing.
        await cache.put(request.url, response.clone()).catch(() => {});
    }

    return response;
}

async function refresh()
{
    const response = await fetch(HOME, { cache: 'no-store', headers: { Accept: 'text/html' } });

    // Logged out: the answer is the login page.
    if (!response.ok || response.redirected) {
        return;
    }

    const html = await response.clone().text();
    // Not the names of the import map, before a colon: only the files they stand for.
    const files = new Set([...html.matchAll(/["'](\/assets\/[^"']+)["'](?!\s*:)/g)].map(match => match[1]));
    const cache = await caches.open(PAGES);
    const old = (await cache.keys()).map(request => new URL(request.url).pathname).filter(path => path.startsWith('/assets/'));

    // The files first: the page is never kept without them.
    await cache.addAll([...files].filter(file => !old.includes(file)));
    await cache.put(HOME, response);
    await Promise.all(old.filter(file => !files.has(file)).map(file => cache.delete(file)));
}
