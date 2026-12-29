import device from '../offline/device.js';

// The lyrics of the tracks (LyricsController.php): { kind, lines: [{ at, text }] }. Asked for once per
// visit; a track kept on this device has its own copy.
const known = new Map();

// Null when they can't be had for now: asked again next time.
export default async function lyricsOf(track)
{
    if (!known.has(track.id)) {
        known.set(track.id, find(track));
    }

    const lyrics = await known.get(track.id);

    if (!lyrics) {
        known.delete(track.id);
    }

    return lyrics;
}

async function find(track)
{
    const response = await device.fetchLyrics(track.url) ?? await device.lyrics(track.url);

    return response?.json().catch(() => null) ?? null;
}
