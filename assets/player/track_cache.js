import device from '../offline/device.js';

// Downloads whole tracks ahead of time, so they play from the phone's memory.
// With the screen off, Android cuts the network of background apps: a track streamed
// piece by piece then fails half-way. A track already in memory doesn't need the network.
// Those kept on the device (offline/device.js) come from there.
export default class TrackCache
{
    // url → { controller, objectUrl }: objectUrl stays null until the download is complete.
    entries = new Map();

    // The local copy of url, or null if it isn't completely downloaded yet.
    get(url)
    {
        return this.entries.get(url)?.objectUrl ?? null;
    }

    // Starts downloading url, unless it is already downloaded or on its way.
    // A failed download is forgotten, so the next call tries again.
    prefetch(url)
    {
        if (this.entries.has(url)) {
            return;
        }

        const entry = { controller: new AbortController(), objectUrl: null };

        this.entries.set(url, entry);

        entry.ready = device.blob(url)
            .then(blob => blob ?? this.download(url, entry.controller.signal))
            .then(blob => {
                // No longer wanted.
                if (this.entries.get(url) !== entry) {
                    return;
                }

                entry.objectUrl = URL.createObjectURL(blob);
            })
            .catch(() => {
                if (this.entries.get(url) === entry) {
                    this.entries.delete(url);
                }
            });
    }

    // The same, for a track that is about to play: once done, get() has it, unless it failed.
    async open(url)
    {
        this.prefetch(url);
        await this.entries.get(url)?.ready;
    }

    async download(url, signal)
    {
        const response = await fetch(url, { signal });

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        return response.blob();
    }

    // Keeps only these urls (the current track and the next one): the others are
    // stopped if still downloading, and their memory is given back.
    keep(urls)
    {
        for (const [url, entry] of this.entries) {
            if (urls.includes(url)) {
                continue;
            }

            entry.controller.abort();

            if (entry.objectUrl) {
                URL.revokeObjectURL(entry.objectUrl);
            }

            this.entries.delete(url);
        }
    }
}
