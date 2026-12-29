import { doubleSubmitToken } from '../csrf_token.js';
import exclusively from './exclusively.js';

const KEY = 'unison.listens';
// Weeks without a network, and still far from filling the storage.
const MOST = 2000;

// The listens made without a network wait on the device, with their time, until it is back.
function waiting()
{
    try {
        return JSON.parse(localStorage.getItem(KEY)) ?? [];
    } catch {
        return [];
    }
}

function save(listens)
{
    try {
        localStorage.setItem(KEY, JSON.stringify(listens.slice(-MOST)));
    } catch {
        // Storage blocked or full: lost, the music goes on.
    }
}

const account = () => document.querySelector('meta[name="account"]')?.content;

function send(url, token, listen)
{
    return fetch(url, {
        method: 'POST',
        body: JSON.stringify({ track: listen.track, at: listen.at, _token: doubleSubmitToken(token) }),
        keepalive: true,
    });
}

// The answer of the server, or null when the listen waits for the network.
export async function recordListen(url, token, track)
{
    const listen = { track, at: Math.floor(Date.now() / 1000), account: account() };

    try {
        return await send(url, token, listen);
    } catch {
        save([...waiting(), listen]);

        return null;
    }
}

export function sendWaitingListens(url, token)
{
    return exclusively('listens', async () => {
        // Those of another account of this device wait for it.
        for (const listen of waiting().filter(listen => listen.account === account())) {
            const response = await send(url, token, listen).catch(() => null);

            // No network again, logged out, or a server in trouble: later.
            if (!response || response.redirected || (!response.ok && response.status !== 404)) {
                return;
            }

            // Read again: another may have been added meanwhile. 404: the track is gone.
            save(waiting().filter(other => other.track !== listen.track || other.at !== listen.at));
        }
    });
}
