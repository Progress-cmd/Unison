// Opens Unison without a network: the pages already opened, or else « Hors ligne ». Only for the devices
// that keep music (assets/offline/device.js registers it). It never touches the sound: the player reads
// the tracks kept by itself, and those that aren't go straight to the network, seeking included.
//
// The first Unison (v1) also installed a service worker at this address. A browser that still has it
// gets this one in its place: it empties the caches of v1, then leaves if the device keeps no music.
const TRACKS = 'offline-tracks';
const PAGES = 'offline-pages';
// Shared with assets/offline/pages.js.
const VISITED = 'offline-visited';
const HOME = '/library/offline';
// Kept without waiting for a visit: the ways to all the others.
const DOORS = ['/', '/library', '/playlists', '/library/favorites', '/library/albums', '/library/artists', '/library/genres'];
// The pages of music only: an import, a form or the administration are of no use without a network.
const KEPT = /^\/(|library(\/(albums|artists|favorites|genres))?|playlists(\/(smart\/)?\d+)?|(albums|artists|genres)\/\d+|mixes\/\w+\/\d+|history|recap(\/\d+)?)$/;
// Beyond, the oldest leave.
const MOST = 150;
// Instead of a cover that isn't here.
const NO_COVER = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="#8883" d="M0 0h24v24H0z"/><path fill="#888" d="M15 6v7.3a2.5 2.5 0 1 0 1.2 2.2V8.5H18V6z"/></svg>';
// Longer than the slowest page: beyond, the network is there but nothing gets through (a tunnel, a lift…).
const PATIENCE = 8000;

self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        const names = await caches.keys();

        await Promise.all(names.filter(name => ![TRACKS, PAGES, VISITED].includes(name)).map(name => caches.delete(name)));
        await self.clients.claim();

        if (!names.includes(TRACKS)) {
            await self.registration.unregister();
        }
    })());
});

// Asked by the page each time Unison opens: its copy, and the files it needs, follow the updates.
self.addEventListener('message', event => {
    if (event.data?.refresh) {
        event.waitUntil(refresh(event.data.pages).catch(() => {}));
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
        event.respondWith(fetch(request).catch(async () => await kept(request) ?? new Response(NO_COVER, { headers: { 'Content-Type': 'image/svg+xml' } })));
    } else if (request.headers.has('X-Next-Rows')) {
        event.respondWith(rows(event, url));
    } else if (isPage(request)) {
        event.respondWith(page(event, url));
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

async function page(event, url)
{
    const { request } = event;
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
            event.waitUntil(keep(url, response.clone()).catch(() => {}));

            return response;
        }
    } catch {
        // No network.
    }

    // Sent there rather than given its content under another address.
    return url.pathname === HOME ? home : await visited(url) ?? Response.redirect(HOME);
}

// The next rows of a long list (infinite_scroll_controller.js), under an address of their own: they
// aren't the page.
async function rows(event, url)
{
    const address = url.pathname + url.search + '&rows';

    try {
        const response = await fetch(event.request);

        if (response.ok && !response.redirected && KEPT.test(url.pathname) && await kept(HOME)) {
            event.waitUntil(store(address, response.clone()).catch(() => {}));
        }

        return response;
    } catch {
        return await visited(address) ?? Response.error();
    }
}

function visited(address)
{
    return caches.match(address.href ?? address, { cacheName: VISITED, ignoreVary: true });
}

// A page that has just been read, if it's one of those.
async function keep(url, response)
{
    if (!KEPT.test(url.pathname)) {
        return;
    }

    // Deleted from Unison.
    if (response.status === 404) {
        await (await caches.open(VISITED)).delete(url.pathname + url.search, { ignoreVary: true });
    }

    // Logged out: the answer is the login page.
    if (!response.ok || response.redirected) {
        return;
    }

    const html = await response.text();

    await addFiles(filesOf(html));
    // When, for pages.js; and without the messages that were for that moment.
    await store(url.pathname + url.search, new Response(
        html.replace('</head>', `<meta name="kept-at" content="${Date.now()}"></head>`).replace(/<p class="alert alert-[\s\S]*?<\/p>/g, ''),
        { headers: { 'Content-Type': 'text/html; charset=UTF-8' } },
    ));
}

async function store(address, response)
{
    // The account left the device meanwhile: nothing of it stays.
    if (!await kept(HOME)) {
        return;
    }

    const cache = await caches.open(VISITED);

    // Deleted first: the last read is the last one.
    await cache.delete(address);
    await cache.put(address, response);

    const keys = await cache.keys();

    await Promise.all(keys.slice(0, Math.max(0, keys.length - MOST)).map(key => cache.delete(key)));
}

// Not the names of the import map, before a colon: only the files they stand for.
function filesOf(html)
{
    return new Set([...html.matchAll(/["'](\/assets\/[^"']+)["'](?!\s*:)/g)].map(match => match[1]));
}

async function addFiles(files)
{
    const cache = await caches.open(PAGES);
    const here = new Set((await cache.keys()).map(request => new URL(request.url).pathname));

    await cache.addAll([...files].filter(file => !here.has(file)));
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

async function refresh(pages = [])
{
    const response = await fetch(HOME, { cache: 'no-store', headers: { Accept: 'text/html' } });

    // Logged out: the answer is the login page.
    if (!response.ok || response.redirected) {
        return;
    }

    const files = filesOf(await response.clone().text());
    const cache = await caches.open(PAGES);
    const before = await cache.match(HOME, { ignoreVary: true });
    // Unison was updated: the copies ask for files that are gone.
    const updated = before && [...filesOf(await before.text())].some(file => !files.has(file));

    // The files first: the page is never kept without them.
    await addFiles(files);

    // Last after an update: cut short, it all starts again the next time.
    if (!updated) {
        await cache.put(HOME, response);
    }

    const copies = await caches.open(VISITED);
    const here = (await copies.keys()).map(request => new URL(request.url)).map(url => url.pathname + url.search);
    const missing = [...DOORS, ...pages].filter(path => !here.includes(path));

    // The rows aren't read again: they come back with the next visit.
    if (updated) {
        await Promise.all(here.filter(isRows).map(path => copies.delete(path)));
    }

    // One at a time: somebody may be using Unison.
    for (const path of new Set([...missing, ...(updated ? here.filter(path => !isRows(path)) : [])])) {
        await keep(new URL(path, self.location.origin), await fetch(path, { cache: 'no-store', headers: { Accept: 'text/html' } }));
    }

    if (!updated) {
        return;
    }

    await cache.put(HOME, response);

    for (const request of await copies.keys()) {
        filesOf(await (await copies.match(request, { ignoreVary: true })).text()).forEach(file => files.add(file));
    }

    const old = (await cache.keys()).map(request => new URL(request.url).pathname);

    await Promise.all(old.filter(path => path.startsWith('/assets/') && !files.has(path)).map(path => cache.delete(path)));
}

function isRows(path)
{
    return path.endsWith('&rows');
}
