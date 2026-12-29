import exclusively from './exclusively.js';
import { forgetQueue } from './last_queue.js';
import network from './network.js';

// What this device keeps, to listen without a network: the tracks and their covers, under their
// own address, and the lists downloaded, under the address that describes them (OfflineController.php).
// Shared with public/sw.js, which opens the page.
const TRACKS = 'offline-tracks';
const PAGES = 'offline-pages';
const VISITED = 'offline-visited';
const LISTS = '/offline-lists/';
// The tracks downloaded one by one: a list this device makes by itself, unknown to Unison.
const SINGLES = 'singles';
const OWNER = 'unison.offline.owner';
const FORGET = 'unison.offline.forget';

const isTrack = path => path.endsWith('/stream');
// Where the lyrics of a track are, from the address of its sound (LyricsController.php).
const lyricsOf = url => url.replace(/stream$/, 'lyrics');
const isLyrics = path => path.endsWith('/lyrics');

function remember(key, value)
{
    try {
        if (value === null) {
            localStorage.removeItem(key);
        } else {
            localStorage.setItem(key, value);
        }
    } catch {
        // Storage blocked.
    }
}

function recall(key)
{
    try {
        return localStorage.getItem(key);
    } catch {
        return null;
    }
}

class Device
{
    supported = 'caches' in window && 'serviceWorker' in navigator;
    // Address → { key, kind, name, icon, page, tracks, paused, fixed, at }, the oldest first.
    lists = new Map();
    // The addresses of the tracks here.
    here = new Set();
    // Those of their lyrics.
    lyricsHere = new Set();
    // Those that couldn't be downloaded: not tried again until Unison is opened again.
    failed = new Set();
    // The list being downloaded.
    current = null;
    ready = Promise.resolve();

    constructor()
    {
        if (!this.supported) {
            return;
        }

        try {
            // Kept from page to page, unlike a <style>, which Turbo takes away.
            this.sheet = new CSSStyleSheet();
            document.adoptedStyleSheets = [...document.adoptedStyleSheets, this.sheet];
        } catch {
            // An old browser: no green ticks.
        }

        // Logged out: finishes what the page left didn't have time to.
        this.ready = (recall(FORGET) ? this.forget() : this.read()).catch(() => {});

        // Another tab may have downloaded, or removed.
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden && !this.current) {
                this.read().catch(() => {});
            }
        });
        window.addEventListener('unison:network', ({ detail }) => detail.online && this.account && this.update());
    }

    // On every page of a logged-in visitor.
    async start(account)
    {
        if (!this.supported || this.account === account) {
            return;
        }

        this.account = account;
        await this.ready;

        // Somebody else's music.
        if (recall(OWNER) !== account && this.lists.size) {
            await this.forget();
        }

        if (!this.lists.size) {
            return;
        }

        this.openWithoutNetwork();

        if (await network.check()) {
            // The page opens first.
            setTimeout(() => this.update(), 4000);
        }
    }

    async read()
    {
        // open() would create it, and the service worker would stay for nothing.
        if (!await caches.has(TRACKS)) {
            this.lists = new Map();
            this.here = new Set();
            this.lyricsHere = new Set();
            this.changed();

            return;
        }

        const cache = await caches.open(TRACKS);
        const paths = (await cache.keys()).map(request => new URL(request.url).pathname);
        const lists = await Promise.all(paths.filter(path => path.startsWith(LISTS)).map(async path => (await cache.match(path)).json()));

        this.lists = new Map(lists.sort((a, b) => a.at - b.at).map(list => [list.key, list]));
        this.here = new Set(paths.filter(isTrack));
        this.lyricsHere = new Set(paths.filter(isLyrics));
        this.changed();
    }

    has(url)
    {
        return this.here.has(url);
    }

    // The sound of a track, null if it isn't here (or if the system made room by itself).
    async blob(url)
    {
        if (!this.has(url)) {
            return null;
        }

        try {
            const copy = await caches.match(url, { cacheName: TRACKS, ignoreVary: true });

            return await copy.blob();
        } catch {
            this.here.delete(url);
            this.changed();

            return null;
        }
    }

    // The answer of the server, kept when the track is here. Null: none for now.
    async fetchLyrics(url)
    {
        try {
            const response = await fetch(lyricsOf(url));

            if (!response.ok || response.redirected) {
                return null;
            }

            if (this.has(url)) {
                const cache = await caches.open(TRACKS);

                await cache.put(lyricsOf(url), response.clone());
                this.lyricsHere.add(lyricsOf(url));
            }

            return response;
        } catch {
            return null;
        }
    }

    async lyrics(url)
    {
        return this.lyricsHere.has(lyricsOf(url))
            ? caches.match(lyricsOf(url), { cacheName: TRACKS, ignoreVary: true }).catch(() => null)
            : null;
    }

    // Every track here, once.
    get tracks()
    {
        const tracks = [...this.lists.values()].flatMap(list => list.tracks).filter(track => this.has(track.url));

        return [...new Map(tracks.map(track => [track.url, track])).values()];
    }

    // Null when the list isn't on this device.
    status(key)
    {
        const list = this.lists.get(key);

        if (!list) {
            return null;
        }

        const here = list.tracks.filter(track => this.has(track.url));

        return {
            total: list.tracks.length,
            done: here.length,
            size: here.reduce((size, track) => size + track.size, 0),
            complete: here.length === list.tracks.length,
            running: Boolean(this.current) && !list.paused && this.missing(list).length > 0,
        };
    }

    // The tracks still to download.
    missing(list)
    {
        return list.tracks.filter(track => !this.has(track.url) && !this.failed.has(track.url));
    }

    // Downloads a list, or goes on with it. Throws the message to show.
    async download(key)
    {
        this.failed.clear();

        const known = this.lists.get(key);
        const answer = (key === SINGLES ? null : await this.fetchList(key)) ?? known;

        if (!answer) {
            throw new Error('Pas de connexion : impossible de télécharger.');
        }

        const list = { ...answer, key, paused: false, at: known?.at ?? Date.now() };

        await this.checkRoom(this.missing(list));
        await this.keep(list);
    }

    // One track, by the address that describes it. Throws the message to show.
    async downloadTrack(address)
    {
        const track = await this.fetchList(address);

        if (!track) {
            throw new Error(await network.check() ? 'Ce titre ne peut pas être téléchargé.' : 'Pas de connexion : impossible de télécharger.');
        }

        await this.checkRoom([track]);
        this.failed.delete(track.url);

        // Read last, with nothing awaited before it's saved: two tracks may be asked for at once.
        const known = this.lists.get(SINGLES);

        await this.keep({
            name: 'Titres à l\'unité',
            icon: 'track',
            // Nothing to compare it with (see update()).
            fixed: true,
            key: SINGLES,
            paused: false,
            at: known?.at ?? Date.now(),
            tracks: [...(known?.tracks ?? []).filter(({ url }) => url !== track.url), track],
        });
    }

    async removeTrack(url)
    {
        const list = this.lists.get(SINGLES);
        const tracks = list?.tracks.filter(track => track.url !== url) ?? [];

        if (!tracks.length) {
            await this.remove(SINGLES);

            return;
        }

        // Being downloaded: stops, the next one follows.
        if (this.fetching === url) {
            this.abort?.abort();
        }

        await this.save({ ...list, tracks });
        await this.prune(await caches.open(TRACKS));
    }

    // What the options of a track offer. list: the playlist or the album that keeps it here.
    trackStatus(url)
    {
        const lists = [...this.lists.values()].filter(({ tracks }) => tracks.some(track => track.url === url));
        const single = lists.find(({ key }) => key === SINGLES);

        return {
            here: this.has(url),
            running: Boolean(single) && !single.paused && !this.has(url) && !this.failed.has(url),
            list: lists.find(({ key }) => key !== SINGLES)?.name ?? null,
        };
    }

    async checkRoom(tracks)
    {
        const { room } = await this.space();

        if (tracks.reduce((size, track) => size + track.size, 0) > room) {
            throw new Error('Pas assez de place sur cet appareil.');
        }
    }

    async keep(list)
    {
        remember(OWNER, this.account);
        await this.save(list);
        this.openWithoutNetwork();
        // The browser won't make room with it by itself (granted or not, it goes on).
        navigator.storage?.persist?.().catch(() => {});
        this.run();
    }

    // What is already here stays.
    async pause(key)
    {
        const list = this.lists.get(key);

        if (!list) {
            return;
        }

        list.paused = true;

        if (this.current === key) {
            this.abort?.abort();
        }

        await this.save(list);
    }

    async remove(key)
    {
        const list = this.lists.get(key);

        this.lists.delete(key);

        if (this.current === key) {
            this.abort?.abort();
        }

        // The last one: nothing of Unison stays on the device.
        if (!this.lists.size) {
            await this.forget();

            return;
        }

        if (list) {
            const cache = await caches.open(TRACKS);

            await cache.delete(LISTS + encodeURIComponent(key));
            await this.prune(cache);
        }

        this.changed();
    }

    // Everything, when the account leaves the device.
    async forget()
    {
        remember(FORGET, '1');
        forgetQueue();
        this.lists.clear();
        this.here.clear();
        this.lyricsHere.clear();
        this.abort?.abort();
        this.changed();

        await Promise.all([caches.delete(TRACKS), caches.delete(PAGES), caches.delete(VISITED)]);
        await (await navigator.serviceWorker.getRegistration('/'))?.unregister();

        remember(OWNER, null);
        remember(FORGET, null);
    }

    // The lists follow those of Unison, and what was interrupted goes on. By itself: not at the
    // expense of a mobile plan (a phone that says so: Chrome).
    async update(only = null)
    {
        const { type, saveData } = navigator.connection ?? {};

        if (type === 'cellular' || saveData || !network.online) {
            return;
        }

        for (const { key, fixed } of [...this.lists.values()]) {
            if (fixed || (only && key !== only)) {
                continue;
            }

            const answer = await this.fetchList(key);
            // Removed meanwhile.
            const list = this.lists.get(key);

            // Gone from Unison, or no network: the copy stays as it is.
            if (answer && list && JSON.stringify(answer.tracks) !== JSON.stringify(list.tracks)) {
                await this.save({ ...list, ...answer });
            }
        }

        if (this.lists.size && !this.current) {
            await this.prune(await caches.open(TRACKS));
        }

        this.run();
    }

    // { room, used, quota } in bytes.
    async space()
    {
        try {
            const { quota, usage } = await navigator.storage.estimate();

            return { room: Math.max(0, quota - usage), used: usage, quota };
        } catch {
            return { room: Infinity, used: 0, quota: Infinity };
        }
    }

    // --- Internal helpers ---

    async fetchList(key)
    {
        try {
            const response = await fetch(key, { headers: { Accept: 'application/json' } });

            return response.ok && !response.redirected ? await response.json() : null;
        } catch {
            return null;
        }
    }

    async save(list)
    {
        this.lists.set(list.key, list);

        const cache = await caches.open(TRACKS);

        await cache.put(LISTS + encodeURIComponent(list.key), new Response(JSON.stringify(list)));
        this.changed();
    }

    async openWithoutNetwork()
    {
        try {
            await navigator.serviceWorker.register('/sw.js');

            const { active } = await navigator.serviceWorker.ready;

            this.askForPages(active);
            // Another version of it takes over: it is asked too.
            navigator.serviceWorker.oncontrollerchange = () => this.askForPages(navigator.serviceWorker.controller);
        } catch {
            // Refused: the music kept still plays while a page is open.
        }
    }

    // Those of the lists open without a network, even if nobody has opened them since.
    askForPages(worker)
    {
        if (this.lists.size) {
            worker?.postMessage({ refresh: true, pages: [...this.lists.values()].map(list => list.page).filter(Boolean) });
        }
    }

    // What no list has any more.
    async prune(cache)
    {
        const wanted = new Set([...this.lists.values()].flatMap(list => list.tracks.flatMap(track => [track.url, track.cover, lyricsOf(track.url)])));

        for (const request of await cache.keys()) {
            const path = new URL(request.url).pathname;

            if (!path.startsWith(LISTS) && !wanted.has(path)) {
                await cache.delete(request);
                this.here.delete(path);
                this.lyricsHere.delete(path);
            }
        }

        this.changed();
    }

    run()
    {
        if (this.running) {
            return;
        }

        this.running = true;

        Promise.resolve(exclusively('download', async () => {
            await this.downloadAll();
            this.current = null;
            this.changed();
            await this.downloadLyrics();
        })).catch(() => {}).finally(() => {
            this.running = false;
            this.current = null;
            this.changed();
        });
    }

    next()
    {
        for (const list of this.lists.values()) {
            const track = list.paused ? null : this.missing(list)[0];

            if (track) {
                return { list, track };
            }
        }

        return null;
    }

    // One track at a time: the music playing goes first.
    async downloadAll()
    {
        let next;

        while ((next = this.next())) {
            const { list, track } = next;

            this.current = list.key;
            this.fetching = track.url;
            this.abort = new AbortController();
            this.changed();

            try {
                await this.fetchTrack(track, this.abort.signal);
            } catch (error) {
                if (error.name === 'AbortError') {
                    continue;
                }

                if (error.name === 'QuotaExceededError') {
                    this.lists.forEach(other => { other.paused = true; });
                    window.dispatchEvent(new CustomEvent('unison:notice', { detail: { message: 'Plus de place sur cet appareil : téléchargement arrêté.' } }));

                    return;
                }

                // Goes on when the network is back.
                if (!await network.check()) {
                    return;
                }

                this.failed.add(track.url);
            }
        }
    }

    // After the music, and slowly: the server may have to ask LRCLIB for each. Those missing come next time.
    async downloadLyrics()
    {
        for (const { url } of this.tracks) {
            // A list asked for meanwhile goes first.
            if (this.next()) {
                await this.downloadAll();
                this.current = null;
                this.changed();

                // Stopped half-way: no network, no lyrics either.
                return this.next() ? undefined : this.downloadLyrics();
            }

            if (this.has(url) && !this.lyricsHere.has(lyricsOf(url))) {
                if (!await this.fetchLyrics(url)) {
                    return;
                }

                await new Promise(resolve => setTimeout(resolve, 1000));
            }
        }
    }

    async fetchTrack(track, signal)
    {
        // no-store: not a second time in the browser's own cache.
        const response = await fetch(track.url, { signal, cache: 'no-store' });

        // Logged out: the answer is the login page.
        if (!response.ok || response.redirected) {
            throw new Error(`HTTP ${response.status}`);
        }

        const cache = await caches.open(TRACKS);

        if (track.cover && !await cache.match(track.cover)) {
            // Without its cover, a track still plays.
            await cache.add(track.cover).catch(() => {});
        }

        await cache.put(track.url, response);

        // The list left the device meanwhile.
        if (![...this.lists.values()].some(list => list.tracks.some(other => other.url === track.url))) {
            if (this.lists.size) {
                await cache.delete(track.url);
            } else {
                await caches.delete(TRACKS);
            }

            return;
        }

        this.here.add(track.url);
        this.changed();
    }

    changed()
    {
        this.mark();
        window.dispatchEvent(new CustomEvent('unison:offline'));
    }

    // The rows of these tracks, on any page and as soon as they appear: a tick, and not greyed
    // without a network (offline.css draws both).
    mark()
    {
        const rows = [...this.here].map(url => `.track-${url.match(/\d+/)[0]}`);

        this.sheet?.replaceSync(rows.length ? `:is(${rows.join()}) { --tick: inline-block; --without-network: 1; }` : '');
    }
}

export default new Device();
