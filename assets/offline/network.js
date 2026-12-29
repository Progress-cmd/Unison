// Whether Unison can be reached. The browser alone doesn't know: it says « online » as soon as there is
// a Wi-Fi, even without anything behind it, and sometimes « offline » behind a VPN. So it is asked.
const PATIENCE = 6000;
const RETRY = 15000;

class Network
{
    online = true;

    constructor()
    {
        window.addEventListener('online', () => this.check());
        window.addEventListener('offline', () => this.check());
        document.addEventListener('visibilitychange', () => !document.hidden && !this.online && this.check());

        if (!navigator.onLine) {
            this.check();
        }
    }

    // One question at a time, whoever asks.
    check()
    {
        this.checking ??= this.ask().then(online => {
            this.checking = null;
            this.set(online);

            return online;
        });

        return this.checking;
    }

    async ask()
    {
        const stop = new AbortController();
        const timer = setTimeout(() => stop.abort(), PATIENCE);

        try {
            // A small file, served without starting Unison.
            return (await fetch('/sw.js', { method: 'HEAD', cache: 'no-store', signal: stop.signal })).ok;
        } catch {
            return false;
        } finally {
            clearTimeout(timer);
        }
    }

    set(online)
    {
        clearTimeout(this.timer);

        if (!online) {
            this.timer = setTimeout(() => this.check(), RETRY);
        }

        if (online === this.online) {
            return;
        }

        this.online = online;
        document.documentElement.classList.toggle('is-offline', !online);
        window.dispatchEvent(new CustomEvent('unison:network', { detail: { online } }));
    }
}

export default new Network();
