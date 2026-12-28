// A track the radio brought from outside the library loses its file after a while (App\Playback\Outside\
// OutsideCleaner), but stays in « Mes écoutes » and perhaps in an old queue. Without them, and with the
// position moved to match.
export default function playable(tracks, index = 0)
{
    const kept = tracks.filter(track => track.playable !== false);
    const before = tracks.slice(0, index).filter(track => track.playable !== false).length;

    return { tracks: kept, index: Math.min(before, Math.max(0, kept.length - 1)) };
}
