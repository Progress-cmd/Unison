import { Controller } from '@hotwired/stimulus';
import Crossfade from '../player/crossfade.js';
import playable from '../player/playable.js';
import QueueDrag from '../player/queue_drag.js';
import Radio from '../player/radio.js';
import SleepTimer from '../player/sleep_timer.js';
import SoundAnalyser from '../player/sound_analyser.js';
import TrackCache from '../player/track_cache.js';
import Volume from '../player/volume.js';
import device from '../offline/device.js';
import { keepQueue, lastQueue } from '../offline/last_queue.js';
import { recordListen, sendWaitingListens } from '../offline/listens.js';
import network from '../offline/network.js';
import { reportError } from '../error_reporter.js';
import { doubleSubmitToken } from '../csrf_token.js';

// The network back sooner than this: the music it stopped goes on by itself. Later, it would start in
// somebody's pocket.
const TUNNEL = 5 * 60 * 1000;

// The look of the player, kept on this device like the light or dark theme.
// Where the queue comes from (pageOf()), kept on this device.
const SOURCE_KEY = 'unison.source';
// How long « suivant » is held down, or under the mouse, before it says what comes next.
const HOLD = 400;

export default class extends Controller
{
    static targets = [
        'audio',
        'cover',
        'title',
        'artists',
        'toggle',
        'elapsed',
        'duration',
        'progress',
        'bars',
        'expand',
        'repeat',
        'shuffle',
        'queueScroll',
        'queueTitle',
        'queueList',
        'queueRow',
        'queuePosition',
        'queueLocate',
        'favorite',
        'favoriteTrack',
        'tip',
        'tipBrowser',
        'tool',
        'settings',
        'sleepBadge',
        'sleepValue',
        'sleepChoice',
        'sleepCancel',
        'toast',
        'toastText',
        'add',
        'albumLink',
        'artistLinks',
        'sourceLabel',
        'sourceName',
        'next',
        'peek',
        'peekCover',
        'peekTitle',
        'peekArtists',
        'radio',
        'volume',
        'volumeValue',
        'leveling',
        'autoplay',
        'discoveries',
        'crossfadeValue',
        'crossfadeChoice',
        'outside',
    ];

    static values = {
        saveUrl: String,
        saveToken: String,
        loadUrl: String,
        randomUrl: String,
        radioUrl: String,
        discoveriesUrl: String,
        favoriteUrl: String,
        listenUrl: String,
        outsideUrl: String,
        listenToken: String,
    };

    queue = [];
    listenedTime = 0;
    lastTime = 0;
    listenSent = false;
    heardSent = false;
    lastSave = 0;
    index = 0;
    repeat = 'off';
    shuffle = false;
    sourceQueue = [];
    cache = new TrackCache();
    lastPrepare = 0;
    sleep = new SleepTimer();
    // When the <audio> fails (network lost): where it was, and how many reloads in a row.
    errorPosition = null;
    failures = 0;
    // When the music stopped for want of a network.
    lostAt = null;

    initialize()
    {
        // Two of them, for the crossfade: this.audio is the one playing, all the rest is about it.
        [this.audio] = this.audioTargets;
        this.listenToAudio();
        this.crossfade = new Crossfade(!Volume.isFixed());
        this.renderCrossfade();

        // Screen off in the middle of a fade: the page may be put to sleep before its end.
        document.addEventListener('visibilitychange', () => {
            if (!Crossfade.canRun()) {
                this.endCrossfade();
            }
        });

        this.volume = new Volume(this.audio);
        this.volume.restore();
        this.renderVolume();
        this.element.classList.toggle('has-fixed-volume', Volume.isFixed());

        this.radio = new Radio(this.radioUrlValue);
        this.autoplayTarget.checked = this.radio.autoplay;

        this.sound = new SoundAnalyser(this.audioTargets, 120);
        this.drag = new QueueDrag(
            this.queueScrollTarget,
            this.queueListTarget,
            () => this.queueViewTop(),
            (from, to) => this.moveTrack(from, to),
        );
        this.restoreState();
        window.addEventListener('unison:network', ({ detail }) => this.networkChanged(detail.online));
        sendWaitingListens(this.listenUrlValue, this.listenTokenValue);

        if ('mediaSession' in navigator) {
            navigator.mediaSession.setActionHandler('play', () => this.resume());
            navigator.mediaSession.setActionHandler('pause', () => this.audio.pause());
            navigator.mediaSession.setActionHandler('previoustrack', () => this.previous());
            navigator.mediaSession.setActionHandler('nexttrack', () => this.next());

            navigator.mediaSession.setActionHandler('seekto', (details) => {
                this.audio.currentTime = details.seekTime;
            });
        }
    }

    // The other <audio>, loading the next track or going out, says nothing.
    listenToAudio()
    {
        const reactions = {
            play: () => this.showPlaying(),
            pause: () => this.showPaused(),
            loadedmetadata: () => this.updateDuration(),
            timeupdate: () => this.updateProgress(),
            ended: () => this.trackEnded(),
            seeked: () => this.updatePositionState(),
            error: () => this.recover(),
        };

        this.audioTargets.forEach(audio => Object.entries(reactions).forEach(([type, react]) => {
            audio.addEventListener(type, () => audio === this.audio && react());
        }));
    }

    // --- Actions, called from the HTML ---

    play(event)
    {
        this.radio.origin = null;
        this.source = this.pageOf(event);
        const { tracks, index } = playable(event.detail.tracks, event.detail.index);

        this.sourceQueue = tracks;
        this.queue = tracks;
        this.index = index;

        // « Lire » or « Lecture aléatoire », at the top of a list.
        if (typeof event.detail.shuffle === 'boolean') {
            this.setShuffle(event.detail.shuffle);
        }

        this.arrangeQueue();

        this.loadCurrent();

        this.showBackgroundTip();
    }

    // The page the music is started from, by its title: « Unison - Favoris »…
    pageOf({ target })
    {
        if (this.element.contains(target)) {
            return 'Ambiance';
        }

        return document.title.replace(/^Unison( - )?/, '') || 'Accueil';
    }

    // From the queue.
    radioFromHere()
    {
        if (this.currentTrack) {
            this.startRadio({ detail: { track: this.currentTrack } });
        }
    }

    // « Lancer la radio »: this track, then others like it, without end.
    startRadio(event)
    {
        const { track } = event.detail;
        const playing = this.queue[this.index];

        // Already playing: it goes on, only what follows changes.
        const goesOn = playing?.id === track.id && !this.audio.paused;
        const first = goesOn ? playing : { ...track };

        this.radio.origin = { id: track.id, title: track.title };
        this.queue = [first];
        this.sourceQueue = this.queue;
        this.index = 0;

        // The order of a radio is thought out, and it doesn't start again.
        this.setShuffle(false);
        this.setRepeat('off');

        if (goesOn) {
            this.queueEdited(first);
        } else {
            // At once: a phone only lets the sound start right after the tap.
            this.loadCurrent();
            this.showBackgroundTip();
        }

        this.notify(`Radio « ${track.title} » lancée.`);
        this.refill();
    }

    // A tile of the home page (stations_controller.js).
    playStation(event)
    {
        const { tracks, origin } = event.detail;

        this.radio.origin = origin;
        this.queue = tracks;
        this.sourceQueue = tracks;
        this.index = 0;

        // As for a radio: its order is thought out (« Ça monte »…), and it doesn't start again.
        this.setShuffle(false);
        this.setRepeat('off');
        this.loadCurrent();
        this.showBackgroundTip();
        this.notify(`« ${origin.title} » lancé.`);
    }

    // A tile that has nothing to play yet, a download that stops: something to say.
    stationEmpty(event)
    {
        this.notify(event.detail.message);
    }

    // « À la fin de la file, continuer », in « Réglages ».
    setAutoplay(event)
    {
        this.radio.setAutoplay(event.target.checked);
        this.refill();
    }

    // « Des découvertes dans la radio »: kept with the account. Without, those still to come leave
    // the queue at once.
    async setDiscoveries(event)
    {
        const on = event.target.checked;
        const response = await fetch(this.discoveriesUrlValue, {
            method: 'POST',
            body: JSON.stringify({ on, _token: doubleSubmitToken(this.saveTokenValue) }),
        }).catch(() => null);

        // Not saved: the box says what is.
        if (!response?.ok || response.redirected) {
            this.discoveriesTarget.checked = !on;
            this.notify('Réglage non enregistré : pas de connexion.');

            return;
        }

        if (on || !this.queue.length) {
            this.slipDiscoveries();

            return;
        }

        const current = this.queue[this.index];
        const gone = new Set(this.queue.slice(this.index + 1).filter(track => track.outside));

        if (gone.size) {
            const without = list => list.filter(track => !gone.has(track));

            this.sourceQueue = without(this.sourceQueue);
            this.queue = this.shuffle ? without(this.queue) : this.sourceQueue;
            this.queueEdited(current);
            this.refill();
        }
    }

    // The discoveries of a radio come after it starts, one by one: each goes into the queue as soon as
    // it is ready, not at its end, half an hour away.
    async slipDiscoveries()
    {
        const { origin } = this.radio;

        // One request at a time: two could bring the same track.
        if (!this.radio.mixed || !this.discoveriesTarget.checked || this.radio.loading || this.repeat === 'all') {
            return;
        }

        const wanted = this.radio.gaps(this.queue, this.index).length;
        const tracks = wanted ? await this.radio.discoveries(this.queue, wanted) : [];

        // Another list was started meanwhile, or a row is being moved: next time.
        if (!tracks.length || origin !== this.radio.origin || this.drag.active) {
            return;
        }

        // Looked for again: the track may have changed while waiting.
        const after = new Map(this.radio.gaps(this.queue, this.index).slice(0, tracks.length).map((track, i) => [track, tracks[i]]));
        const slip = list => list.flatMap(track => after.has(track) ? [track, after.get(track)] : [track]);
        const current = this.queue[this.index];

        this.sourceQueue = slip(this.sourceQueue);
        this.queue = this.shuffle ? slip(this.queue) : this.sourceQueue;
        this.queueEdited(current);
    }

    // More tracks, when the radio (or a queue that goes on by itself) is about to run out.
    async refill()
    {
        // On repeat, a queue never ends.
        if (this.repeat === 'all' || !this.radio.needsMore(this.queue, this.index)) {
            return;
        }

        const { queue } = this;
        const { origin } = this.radio;
        const tracks = await this.radio.more(queue);

        // Another list, or another radio, was started meanwhile: that one asks for its own.
        if (origin !== this.radio.origin || !this.queue.includes(queue[0])) {
            this.refill();

            return;
        }

        if (!tracks.length || this.repeat === 'all') {
            return;
        }

        const current = this.queue[this.index];
        // It could go on for days: only the last tracks played are kept.
        const old = new Set(this.queue.slice(0, Math.max(0, this.index - 50)));
        const extend = list => [...list.filter(track => !old.has(track)), ...tracks];

        this.sourceQueue = extend(this.sourceQueue);
        this.queue = this.shuffle ? extend(this.queue) : this.sourceQueue;
        this.queueEdited(current);
    }

    toggle()
    {
        if (!this.audio.src) {
            return;
        }

        if (this.audio.paused) {
            this.resume();
        } else {
            this.audio.pause();
        }
    }

    next()
    {
        if (!this.queue.length) {
            return;
        }

        const next = this.upcomingIndex(this.repeat !== 'off');

        if (next === -1) {
            return;
        }

        // Gone after a few seconds: not to this account's taste. Not even started, it says nothing.
        if (!this.listenSent && this.listenedTime >= 2) {
            this.judgeOutside(false);
        }

        this.index = next;
        this.loadCurrent();
    }

    // --- « Suivant » held down (phone) or under the mouse: what comes next ---

    holdNext(event)
    {
        this.peeked = false;

        if (event.pointerType !== 'mouse') {
            this.peekSoon();
        }
    }

    hoverNext(event)
    {
        if (event.pointerType === 'mouse') {
            this.peekSoon();
        }
    }

    peekSoon()
    {
        clearTimeout(this.peekTimer);
        this.peekTimer = setTimeout(() => {
            this.peeked = true;
            this.showPeek();
        }, HOLD);
    }

    leaveNext(event)
    {
        // The mouse button is up, but the mouse still there.
        if (event.type === 'pointerup' && event.pointerType === 'mouse') {
            return;
        }

        clearTimeout(this.peekTimer);
        this.peekTarget.hidden = true;
    }

    // Held down to look, not to skip.
    nextClicked(event)
    {
        if (this.peeked && event.pointerType && event.pointerType !== 'mouse') {
            this.peeked = false;

            return;
        }

        this.next();
    }

    // No menu of the browser on a button held down.
    keepNext(event)
    {
        event.preventDefault();
    }

    showPeek()
    {
        const next = this.queue[this.upcomingIndex(this.repeat !== 'off')];

        this.peekCoverTarget.hidden = !next?.cover;
        this.peekCoverTarget.src = next?.cover ?? '';
        this.peekTitleTarget.textContent = next?.title ?? 'Rien après ce titre';
        this.peekArtistsTarget.textContent = next?.artists ?? '';
        this.peekTarget.hidden = false;

        // Above the button, inside the screen.
        const button = this.nextTarget.getBoundingClientRect();
        const { offsetWidth: width, offsetHeight: height } = this.peekTarget;
        const middle = button.left + button.width / 2 - width / 2;

        this.peekTarget.style.left = `${Math.max(12, Math.min(middle, document.documentElement.clientWidth - width - 12))}px`;
        this.peekTarget.style.top = `${button.top - height - 20}px`;
    }

    previous()
    {
        const before = this.queue.slice(0, this.index).findLastIndex(track => this.canPlay(track));

        if (this.audio.currentTime > 3 || before === -1) {
            this.audio.currentTime = 0;
            return;
        }

        this.index = before;
        this.loadCurrent();
    }

    // For the mood, which changes what comes after it.
    get currentTrack()
    {
        return this.queue[this.index] ?? null;
    }

    seek()
    {
        this.audio.currentTime = this.progressTarget.value;
    }

    // From the slider of « Réglages ».
    setVolume(event)
    {
        this.volume.setLevel(Number(event.target.value));
        this.renderVolume();
    }

    // « Égaliser le volume des titres », in « Réglages ».
    setLeveling(event)
    {
        this.volume.setLeveling(event.target.checked);
    }

    // --- Crossfade, in « Réglages » ---

    setCrossfade(event)
    {
        this.crossfade.setSeconds(event.params.seconds);
        this.renderCrossfade();
    }

    renderCrossfade()
    {
        const { seconds } = this.crossfade;

        this.crossfadeValueTarget.textContent = seconds ? `${seconds} s` : 'Désactivé';
        this.crossfadeChoiceTargets.forEach(button => {
            button.setAttribute('aria-pressed', Number(button.dataset.playerSecondsParam) === seconds);
        });
    }

    // Near the end of the track, with one that follows: asked several times a second.
    checkCrossfade()
    {
        if (this.crossfade.outgoing) {
            this.advanceCrossfade();

            return;
        }

        const current = this.queue[this.index];
        const next = this.upcomingTrack();

        if (current === this.crossfadeTried || !this.crossfade.isTime(this.audio) || !this.canCrossfade(current, next)) {
            return;
        }

        // Once: refused by the browser, the track ends in the usual way.
        this.crossfadeTried = current;
        this.startCrossfade(current, next);
    }

    // An album goes from one track to the next as it was made to.
    canCrossfade(current, next)
    {
        const sameAlbum = current?.album && current.album.url === next?.album?.url && !this.shuffle;

        return next && !sameAlbum && this.repeat !== 'one' && !this.sleep.atTrackEnd;
    }

    async startCrossfade(current, next)
    {
        const outgoing = this.audio;
        const incoming = this.audioTargets.find(audio => audio !== outgoing);

        incoming.volume = 0;
        incoming.src = this.sourceOf(next);

        const started = await incoming.play().then(() => true, () => false);

        // Paused, over, or another track chosen while it was loading.
        if (!started || outgoing !== this.audio || outgoing.paused || current !== this.queue[this.index]
            || next !== this.upcomingTrack() || !this.canCrossfade(current, next)) {
            this.release(incoming);

            return;
        }

        this.crossfade.start(outgoing);
        this.outgoingUrl = current.url;
        this.audio = incoming;
        this.volume.startCrossfade(incoming, next);
        this.sound.use(incoming);
        this.index = this.upcomingIndex();
        this.showTrack();
        this.updateDuration();
        this.showPlaying();
        this.welcome(next);
        this.saveState();

        this.crossfadeInterval = setInterval(() => this.advanceCrossfade(), 50);
    }

    advanceCrossfade()
    {
        const { progress } = this.crossfade;

        this.volume.setProgress(progress);

        if (progress === 1) {
            this.endCrossfade();
        }
    }

    // Over, or cut short (pause, another track…): the new track alone, at its full volume.
    endCrossfade()
    {
        const outgoing = this.crossfade.stop();

        if (!outgoing) {
            return;
        }

        clearInterval(this.crossfadeInterval);
        this.volume.endCrossfade();
        this.release(outgoing);
        this.outgoingUrl = null;
        this.cache.keep(this.aheadUrls());
    }

    release(audio)
    {
        audio.pause();
        audio.removeAttribute('src');
        audio.load();
    }

    // --- Sleep timer, in « Réglages » ---

    // A number of minutes, or « track »: at the end of the one playing.
    setSleep(event)
    {
        const { sleep } = event.params;

        if (sleep === 'track') {
            this.sleep.startTrackEnd();
        } else {
            this.sleep.start(sleep);
        }

        this.sleepChanged();
    }

    cancelSleep()
    {
        this.sleep.cancel();
        this.sleepChanged();
    }

    sleepChanged()
    {
        this.volume.setFade(1);
        this.renderSleep();

        // Keeps the time left up to date, and ends a timer that ran out with the music paused.
        clearInterval(this.sleepInterval);

        if (this.sleep.active) {
            this.sleepInterval = setInterval(() => this.checkSleep(), 1000);
        }
    }

    checkSleep()
    {
        // Paused, or between two tracks (a moment, that's why it waits): nothing to stop.
        if (this.audio.paused) {
            if (this.sleep.isLate) {
                this.cancelSleep();
            } else {
                this.renderSleep();
            }

            return;
        }

        if (!this.sleep.isDue) {
            this.volume.setFade(this.sleep.fade);
            this.renderSleep();

            return;
        }

        this.audio.pause();
        this.sleep.cancel();
        // The volume comes back once the last of the sound is out.
        setTimeout(() => this.sleepChanged(), 500);
    }

    renderSleep()
    {
        const { label } = this.sleep;

        // Called every second: the page is only touched when something changes.
        if (label === this.renderedSleep) {
            return;
        }

        this.renderedSleep = label;
        this.sleepBadgeTarget.textContent = this.sleep.atTrackEnd ? 'fin' : label;
        this.sleepBadgeTarget.hidden = !label;
        this.settingsTarget.setAttribute('aria-label', label ? `Réglages, minuteur de veille : ${label}` : 'Réglages');
        this.sleepValueTarget.textContent = label ? (this.sleep.atTrackEnd ? 'À la fin du titre' : `Dans ${label}`) : 'Désactivé';
        this.sleepCancelTarget.hidden = !label;
        this.sleepChoiceTargets.forEach(button => {
            button.setAttribute('aria-pressed', this.sleep.atTrackEnd && button.dataset.playerSleepParam === 'track');
        });
    }

    renderVolume()
    {
        this.levelingTarget.checked = this.volume.leveling;
        this.volumeTargets.forEach(slider => { slider.value = this.volume.level; });
        this.volumeValueTarget.textContent = `${Math.round(this.volume.level * 100)} %`;
    }

    toggleExpanded()
    {
        this.setExpanded(!this.element.classList.contains('is-expanded'));
    }

    // What shows in place of the cover: 'lyrics', 'queue', 'mood', 'settings', or null.
    get panel()
    {
        return this.element.dataset.panel ?? null;
    }

    togglePanel({ params: { panel } })
    {
        if (!this.element.classList.contains('is-expanded')) {
            this.setExpanded(true, true, panel);
        } else {
            this.setPanel(panel === this.panel ? null : panel);
        }
    }

    closePanel()
    {
        this.setPanel(null);
    }

    // Escape, one step back at a time: the window open over the page, the panel, then the player.
    escape(event)
    {
        const dialog = [...document.querySelectorAll('dialog[open]')].at(-1);

        if (dialog) {
            // As the browser does by itself, but whatever has the focus.
            if (dialog.requestClose) {
                event.preventDefault();
                dialog.requestClose();
            }
        } else if (this.panel) {
            this.closePanel();
        } else {
            this.collapse();
        }
    }

    collapse()
    {
        this.setExpanded(false);
    }

    // Phone: the new page (an artist in the options sheet…) must not stay hidden under the detailed
    // player. No animation, Turbo is already changing the page. On a computer, it stays beside the page.
    collapseOnVisit()
    {
        if (!window.matchMedia('(min-width: 1024px)').matches) {
            this.setExpanded(false, false);
        }
    }

    // Out of the page and back in the next one, what was scrolled is back at its top.
    backOnPage()
    {
        if (this.panel === 'queue') {
            this.scrollToCurrent();
        }
    }

    // --- Swipe down to close the full-screen player (phone) ---

    swipeStart(event)
    {
        if (!this.element.classList.contains('is-expanded') || window.matchMedia('(min-width: 1024px)').matches) {
            return;
        }

        // The sliders and the handles of the queue follow the finger; a scrolled panel scrolls back up first; a window
        // over the player isn't the player.
        const panel = event.target.closest('.lyrics-scroll, .player-queue-scroll, .player-panel');

        if (event.target.closest('input[type="range"], dialog, .player-queue-move') || (panel && panel.scrollTop > 0)) {
            return;
        }

        const touch = event.touches[0];

        this.swipe = { x: touch.clientX, y: touch.clientY, time: Date.now(), distance: 0 };
        this.element.style.transition = 'none';
    }

    swipeMove(event)
    {
        if (!this.swipe) {
            return;
        }

        const touch = event.touches[0];
        const dx = touch.clientX - this.swipe.x;
        const dy = touch.clientY - this.swipe.y;

        // Mostly sideways at the start: not a swipe down, let it be.
        if (this.swipe.distance === 0 && Math.abs(dx) > Math.abs(dy)) {
            this.swipeCancel();
            return;
        }

        this.swipe.distance = Math.max(0, dy);
        this.element.style.transform = `translateY(${this.swipe.distance}px)`;
    }

    swipeEnd()
    {
        if (!this.swipe) {
            return;
        }

        const { distance, time } = this.swipe;
        const speed = distance / Math.max(1, Date.now() - time);

        this.swipe = null;

        // Far enough, or a quick flick: close. Otherwise the card slides back up.
        if (distance > 140 || (distance > 50 && speed > 0.6)) {
            this.setExpanded(false);
        } else {
            this.swipeCancel();
        }
    }

    swipeCancel()
    {
        this.swipe = null;
        this.element.style.transition = 'transform 0.2s ease';
        this.element.style.transform = '';
    }

    toggleRepeat()
    {
        const nextMode = { off: 'all', all: 'one', one: 'off' };

        this.setRepeat(nextMode[this.repeat]);

        this.prepareAhead();

        this.saveState();
    }

    toggleShuffle()
    {
        this.setShuffle(!this.shuffle);

        this.arrangeQueue();

        this.renderQueue();

        this.prepareAhead();

        this.saveState();
    }

    jumpTo(event)
    {
        this.index = event.params.index;

        // The row clicked is in view: the list stays where it is.
        this.loadCurrent(true, false);
    }

    // A long list is only partly on the page: once fetched (track-list:queue), the whole
    // list, around the track clicked, replaces the queue made of the rows shown.
    // The track playing goes on, untouched.
    extendQueue(event)
    {
        const { tracks, index } = playable(event.detail.tracks, event.detail.index);
        const current = this.queue[this.index];

        // Another track was started meanwhile: this list is no longer the one playing.
        if (!current || tracks[index]?.id !== current.id) {
            return;
        }

        tracks[index] = current;
        this.sourceQueue = tracks;

        // Not shuffled: the same list. Shuffled: the current track first, the rest mixed.
        this.queue = tracks;
        this.index = index;
        this.arrangeQueue();

        this.renderQueue();

        this.cache.keep(this.aheadUrls());
        this.lastPrepare = Date.now() - 10000;

        this.saveState();
    }

    // --- Queue, filled from a track's options (track-options:play-next / add-to-queue) ---

    playNext(event)
    {
        const { track } = event.detail;

        this.insertTrack(track, true);
        this.notify(`« ${track.title} » sera joué juste après.`);
    }

    addToQueue(event)
    {
        const { track } = event.detail;

        this.insertTrack(track, false);
        this.notify(`« ${track.title} » ajouté à la file d'attente.`);
    }

    // Right after the current track, or at the end. Inserted in both orders, the one played
    // (queue) and the original one (sourceQueue), so turning shuffle on or off keeps it.
    insertTrack(track, afterCurrent)
    {
        // A copy: the same track can be queued twice, and the queue tells its rows apart by object.
        const item = { ...track };

        // Nothing loaded yet: the track becomes the queue. "Juste après" plays it at once.
        if (!this.queue.length) {
            this.queue = [item];
            this.sourceQueue = this.queue;
            this.index = 0;
            this.loadCurrent(afterCurrent);

            return;
        }

        const current = this.queue[this.index];
        const insert = (list, position) => [...list.slice(0, position), item, ...list.slice(position)];

        this.sourceQueue = insert(
            this.sourceQueue,
            afterCurrent ? this.sourceQueue.indexOf(current) + 1 : this.sourceQueue.length,
        );

        // Not shuffled, both orders are the same list.
        this.queue = this.shuffle
            ? insert(this.queue, afterCurrent ? this.index + 1 : this.queue.length)
            : this.sourceQueue;

        this.queueEdited(current);
    }

    // The queue was changed around the track playing, which goes on.
    queueEdited(current)
    {
        this.index = this.queue.indexOf(current);

        this.renderQueue(false);

        // The next track may have changed: free the old one, download the new one in about 10 s.
        this.cache.keep(this.aheadUrls());
        this.lastPrepare = Date.now() - 10000;

        this.saveState();
    }

    // The ✕ of a row of the queue. The track playing has none.
    removeFromQueue(event)
    {
        const removed = this.queue[event.params.index];

        if (!removed || event.params.index === this.index) {
            return;
        }

        const current = this.queue[this.index];
        const without = list => list.filter(track => track !== removed);

        this.sourceQueue = without(this.sourceQueue);
        this.queue = this.shuffle ? without(this.queue) : this.sourceQueue;

        this.queueEdited(current);
    }

    // The handle of a row: dragged with the mouse or a finger…
    grabTrack(event)
    {
        this.drag.start(event);
    }

    // … or moved with the arrows of the keyboard. The focus follows the track.
    nudgeTrack(event)
    {
        const to = event.params.index + (event.key === 'ArrowUp' ? -1 : 1);

        event.preventDefault();

        if (to < 0 || to >= this.queue.length) {
            return;
        }

        this.moveTrack(event.params.index, to);
        this.queueListTarget.children[to].querySelector('.player-queue-move').focus();
    }

    // Shuffled, only the order played changes: turning shuffle off finds the list as it was.
    moveTrack(from, to)
    {
        if (from === to) {
            return;
        }

        const current = this.queue[this.index];
        const queue = [...this.queue];

        queue.splice(to, 0, ...queue.splice(from, 1));

        this.queue = queue;

        if (!this.shuffle) {
            this.sourceQueue = queue;
        }

        this.queueEdited(current);
    }

    // A short message above the player, for actions that change nothing visible on the page.
    notify(message)
    {
        this.toastTextTarget.textContent = message;
        this.toastTarget.hidden = false;

        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(() => { this.toastTarget.hidden = true; }, 3000);
    }

    wakeSound()
    {
        this.sound.wake();
    }

    // --- Reactions to the <audio> element ---

    showPlaying()
    {
        // Started again long after the time to stop: that timer was for last night.
        if (this.sleep.isLate) {
            this.cancelSleep();
        }

        this.element.classList.add('is-playing');
        this.toggleTarget.setAttribute('aria-label', 'Pause');

        this.startAnimation();

        this.updatePositionState();

        if ('mediaSession' in navigator) {
            navigator.mediaSession.playbackState = 'playing';
        }
    }

    showPaused()
    {
        this.endCrossfade();
        this.element.classList.remove('is-playing');
        this.toggleTarget.setAttribute('aria-label', 'Lecture');

        this.stopAnimation();

        this.saveState();

        this.updatePositionState();

        // Between two tracks the <audio> pauses for a moment: the notification must stay.
        if ('mediaSession' in navigator && !this.audio.ended) {
            navigator.mediaSession.playbackState = 'paused';
        }
    }

    updateDuration()
    {
        this.progressTarget.max = this.audio.duration;
        this.durationTarget.textContent = this.formatTime(this.audio.duration);

        this.updatePositionState();
    }

    updateProgress()
    {
        // Screen off or app in background: nobody sees the player, the phone keeps its strength for the sound.
        if (!document.hidden) {
            this.progressTarget.value = this.audio.currentTime;
            this.elapsedTarget.textContent = this.formatTime(this.audio.currentTime);

            const bars = Array.from(this.barsTarget.children);
            const played = bars.length * this.audio.currentTime / this.audio.duration;

            bars.forEach((bar, index) => bar.classList.toggle('is-played', index < played));
        }

        if (!this.audio.paused && Date.now() - this.lastSave > 15000) {
            this.saveState();
        }

        if (this.sleep.active) {
            this.checkSleep();
        }

        this.checkCrossfade();

        const gap = this.audio.currentTime - this.lastTime;

        if (gap > 0 && gap < 2) {
            this.listenedTime += gap;
        }

        this.lastTime = this.audio.currentTime;

        const threshold = this.audio.duration < 30 ? this.audio.duration * 0.8 : 30;

        if (!this.listenSent && this.listenedTime >= threshold) {
            this.listenSent = true;
            this.recordListen();
        }

        // In full, or nearly: a fade starts before the end.
        if (!this.heardSent && this.listenedTime >= this.audio.duration * 0.8) {
            this.heardSent = true;
            this.judgeOutside(true);
        }

        // Playing well again 5 s past the failure: the next failure starts a new count.
        if (this.errorPosition !== null && this.audio.currentTime > this.errorPosition + 5) {
            this.errorPosition = null;
            this.failures = 0;
        }

        // Downloads the next track, then tries again now and then if the network was asleep.
        if (Date.now() - this.lastPrepare > 20000) {
            this.prepareAhead();
        }
    }

    trackEnded()
    {
        // Sleep timer: the next track is ready, for tomorrow. A track on repeat stays.
        if (this.sleep.atTrackEnd) {
            const next = this.queue.indexOf(this.upcomingTrack());

            this.cancelSleep();
            this.waitAt(this.repeat === 'one' ? this.index : Math.max(0, next));

            return;
        }

        if (this.repeat === 'one') {
            this.setRepeat('off');

            this.audio.currentTime = 0;
            this.audio.play();

            this.resetListen();

            return;
        }

        if (this.upcomingTrack()) {
            this.next();
        } else {
            // Over, and it doesn't repeat: back to the first track.
            this.waitAt(Math.max(0, this.queue.findIndex(track => this.canPlay(track))));
        }
    }

    // The music stops with this track ready, paused.
    waitAt(index)
    {
        this.index = index;
        const ready = this.loadCurrent(false);

        // showPaused() leaves the notification on "playing" when a track ends: here nothing follows.
        if ('mediaSession' in navigator) {
            navigator.mediaSession.playbackState = 'paused';
        }

        ready.then(() => this.saveState());
    }

    // The <audio> failed, most often because the network was cut while it was fetching
    // the rest of the track. It never skips to the next track: it reloads this one where
    // it stopped, a few times with a growing delay, then waits for the play button.
    recover()
    {
        if (this.errorPosition === null) {
            this.errorPosition = this.audio.currentTime;
        }

        this.failures++;

        clearTimeout(this.retryTimer);

        // Known by the next try. Without a network, no try: networkChanged() goes on.
        network.check();

        if (!network.online) {
            this.lostAt ??= Date.now();
            this.showPaused();

            return;
        }

        if (this.failures > 5) {
            this.showPaused();

            // Given up: worth knowing on the Erreurs page (which track, which browser error).
            const failed = this.queue[this.index];
            const mediaError = this.audio.error;

            reportError(`Lecture abandonnée après 5 essais : « ${failed?.title} » (titre ${failed?.id})`, {
                stack: mediaError ? `MediaError ${mediaError.code} ${mediaError.message}` : null,
            });

            return;
        }

        const track = this.queue[this.index];

        this.retryTimer = setTimeout(() => {
            if (track === this.queue[this.index]) {
                this.reload();
            }
        }, Math.min(2000 * this.failures, 15000));
    }

    networkChanged(online)
    {
        if (!online) {
            // The next track may change: one that is here.
            this.prepareAhead();
            this.markOutOfReach();

            return;
        }

        this.markOutOfReach();

        // Where the music went meanwhile: the server still has the place it left it at.
        if (this.unsaved) {
            this.saveState();
        }

        sendWaitingListens(this.listenUrlValue, this.listenTokenValue);

        if (this.lostAt && this.audio.error && Date.now() - this.lostAt < TUNNEL) {
            this.failures = 0;
            this.reload();
        }

        this.lostAt = null;
    }

    // --- Internal helpers ---

    // The first time a track is started on an Android browser other than Firefox, explains the
    // battery setting without which music stops with the screen off. Once per device.
    showBackgroundTip()
    {
        const agent = navigator.userAgent;

        if (!/Android/i.test(agent) || /Firefox/i.test(agent)) {
            return;
        }

        try {
            if (localStorage.getItem('unison.backgroundTip')) {
                return;
            }

            localStorage.setItem('unison.backgroundTip', 'seen');
        } catch {
            // No storage (private browsing…): show it once per visit at most.
            if (this.tipShown) {
                return;
            }
        }

        this.tipShown = true;

        const browsers = [['SamsungBrowser', 'Samsung Internet'], ['EdgA', 'Edge'], ['OPR', 'Opera'], ['Chrome', 'Chrome']];
        const name = browsers.find(([token]) => agent.includes(token))?.[1] ?? 'ton navigateur';

        this.tipBrowserTargets.forEach(target => { target.textContent = name; });

        this.tipTarget.showModal();
    }

    // Play, or after a failure, reload the track where it stopped.
    resume()
    {
        if (this.audio.error) {
            this.failures = 0;
            this.reload();
            return;
        }

        this.audio.play().catch(() => {});
    }

    async reload()
    {
        const track = this.queue[this.index];
        const position = this.errorPosition ?? this.audio.currentTime;

        if (device.has(track.url)) {
            await this.cache.open(track.url);

            if (track !== this.queue[this.index]) {
                return;
            }
        }

        this.audio.src = this.sourceOf(track);

        this.audio.addEventListener('loadedmetadata', () => {
            this.audio.currentTime = position;
        }, { once: true });

        this.audio.play().catch(() => {});
    }

    // Without a network, only what is on this device, or already in memory.
    canPlay(track)
    {
        return network.online || device.has(track.url) || this.cache.get(track.url) !== null;
    }

    // Where the track after the current one is in the queue; -1 at its end.
    upcomingIndex(wrap = this.repeat === 'all')
    {
        for (let i = this.index + 1; i <= this.index + this.queue.length; i++) {
            if (i >= this.queue.length && !wrap) {
                break;
            }

            if (this.canPlay(this.queue[i % this.queue.length])) {
                return i % this.queue.length;
            }
        }

        return -1;
    }

    // The track after the current one, as next() would pick it; null at the end of the queue.
    upcomingTrack()
    {
        return this.queue[this.upcomingIndex()] ?? null;
    }

    // The local copy of a track when playing from memory, else its stream address.
    sourceOf(track)
    {
        return this.cache.get(track.url) ?? track.url;
    }

    // The tracks worth keeping in memory: the current one (if it came from there) and the next one.
    aheadUrls()
    {
        const urls = [this.queue[this.index], this.upcomingTrack()].filter(Boolean).map(track => track.url);

        // Still heard, during a crossfade.
        return this.outgoingUrl ? [...urls, this.outgoingUrl] : urls;
    }

    // Downloads the next track in full, and frees the others. The current one isn't downloaded
    // a second time: the <audio> is already streaming it.
    prepareAhead()
    {
        this.lastPrepare = Date.now();
        this.refill();
        this.slipDiscoveries();

        this.cache.keep(this.aheadUrls());

        const next = this.upcomingTrack();

        if (next) {
            this.cache.prefetch(next.url);
        }
    }

    async loadCurrent(autoplay = true, follow = true)
    {
        const track = this.queue[this.index];

        this.endCrossfade();

        if (!this.audio.paused) {
            this.audio.pause();

            await new Promise(resolve => setTimeout(resolve, 250));

            if (track !== this.queue[this.index]) {
                return;
            }
        }

        // Kept on this device: read first, which takes a moment. Otherwise the sound is asked for at
        // once, as a phone only lets it start right after the tap.
        if (!this.cache.get(track.url) && device.has(track.url)) {
            await this.cache.open(track.url);

            if (track !== this.queue[this.index]) {
                return;
            }
        }

        if (autoplay && !this.canPlay(track)) {
            this.notify(`Pas de connexion : « ${track.title} » n'est pas sur cet appareil.`);
        }

        // From memory when downloaded ahead, else streamed (the first track starts at once).
        this.audio.src = this.sourceOf(track);
        this.volume.setTrack(track);
        this.showTrack(follow);

        if (autoplay) {
            this.audio.play().catch(() => {});
            this.welcome(track);
            this.saveState();
        }
    }

    // A song a little tree dances to: the sapling comes and dances (groot_controller.js).
    welcome(track)
    {
        if (/^(i want you back|mr\.? blue sky)\b/i.test(track.title)) {
            window.dispatchEvent(new CustomEvent('unison:groot', { detail: { dance: true } }));
        }
    }

    // The title to its album, each name to its artist. A discovery has no page: plain text.
    renderLinks(track)
    {
        this.albumLinkTarget.textContent = track.title;
        this.albumLinkTarget.title = track.album ? `Voir l'album « ${track.album.title} »` : '';

        if (track.album) {
            this.albumLinkTarget.href = track.album.url;
        } else {
            this.albumLinkTarget.removeAttribute('href');
        }

        const links = (track.artistLinks ?? []).flatMap(({ name, url }, index) => {
            const link = document.createElement('a');

            link.href = url;
            link.textContent = name;

            return index ? [', ', link] : [link];
        });

        this.artistLinksTarget.replaceChildren(...(links.length ? links : [track.artists]));
    }

    // The top of the detailed player.
    renderSource()
    {
        const { origin } = this.radio;
        const open = this.toolTargets.find(button => button.dataset.playerPanelParam === this.panel);
        let label = '';
        let name = 'Lecture en cours';

        if (open) {
            name = open.querySelector('.player-tool-name').textContent;
        } else if (origin) {
            label = origin.station ? 'Lecture depuis' : 'Radio';
            name = origin.title;
        } else if (this.source) {
            label = 'Lecture depuis';
            name = this.source;
        }

        this.sourceLabelTarget.textContent = label;
        this.sourceNameTarget.textContent = name;
    }

    // The track at the current index, everywhere but in the <audio>.
    showTrack(follow = true)
    {
        const track = this.queue[this.index];

        clearTimeout(this.retryTimer);
        this.errorPosition = null;
        this.failures = 0;
        this.lostAt = null;
        this.crossfadeTried = null;

        document.documentElement.dataset.currentUrl = track.url;
        // A new track: the cover stops spinning (see vinyl()).
        this.element.classList.remove('is-vinyl');
        this.coverTargets.forEach(image => { image.src = track.cover; });
        this.titleTarget.textContent = track.title;
        this.artistsTarget.textContent = track.artists;
        this.renderLinks(track);

        this.renderWaveform(track.waveform);

        this.renderQueue(follow);

        // Frees what is no longer needed at once, but waits about 10 s of listening before
        // downloading the next track: the start of this one keeps the network and the phone for itself,
        // and a page just opened (track loaded but not played) downloads nothing.
        this.cache.keep(this.aheadUrls());
        // What it freed may be out of reach now.
        this.markOutOfReach();
        this.lastPrepare = Date.now() - 10000;

        this.dispatch('change', { detail: { url: track.url } });

        this.refreshFavorite();

        this.updateMediaSession(track);

        this.resetListen();
    }

    renderWaveform(waveform)
    {
        const peaks = waveform
            ? Array.from(atob(waveform), char => char.charCodeAt(0))
            : new Array(120).fill(0);

        this.barsTarget.replaceChildren(...peaks.map(peak => this.createBar(peak)));
    }

    createBar(peak)
    {
        const bar = document.createElement('span');
        const level = Math.pow(peak / 255, 1.5);
        const height = `${Math.max(level * 100, 6)}%`;

        bar.style.height = height;
        bar.dataset.height = height;

        return bar;
    }

    formatTime(seconds)
    {
        const minutes = Math.floor(seconds / 60);
        const rest = Math.floor(seconds % 60);

        return `${minutes}:${String(rest).padStart(2, '0')}`;
    }

    setExpanded(expanded, animate = true, panel = null)
    {
        // A page change collapses the player even when it is already small: nothing to animate.
        if (expanded === this.element.classList.contains('is-expanded')) {
            return;
        }

        const apply = () => {
            this.element.classList.toggle('is-expanded', expanded);
            this.expandTarget.setAttribute('aria-expanded', expanded);

            // Back to the cover next time, and no leftover of a swipe.
            this.setPanel(panel);
            this.element.style.transform = '';
            this.element.style.transition = '';

            // From here: an animation calls apply() a little later, and the player must be open by then.
            if (expanded) {
                this.dispatch('expand');
            }
        };

        if (animate) {
            this.animate(apply);
        } else {
            apply();
        }
    }

    // The browser pictures the player before and after apply(), then animates
    // between the two (see "view-transition-name: player" in player.css).
    animate(apply)
    {
        const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        if (document.startViewTransition && !reduceMotion) {
            document.startViewTransition(apply);
        } else {
            apply();
        }
    }

    setPanel(panel)
    {
        if (panel === this.panel) {
            return;
        }

        if (panel) {
            this.element.dataset.panel = panel;
        } else {
            delete this.element.dataset.panel;
        }

        this.toolTargets.forEach(button => {
            button.setAttribute('aria-pressed', button.dataset.playerPanelParam === panel);
        });

        if (panel === 'queue') {
            this.scrollToCurrent();
        }

        this.renderSource();
        this.dispatch('panel', { detail: { panel } });
    }

    setShuffle(shuffle)
    {
        this.shuffle = shuffle;
        this.shuffleTarget.setAttribute('aria-pressed', shuffle);
    }

    setRepeat(mode)
    {
        const labels = { off: 'Répéter', all: 'Répéter tous les morceaux', one: 'Répéter ce morceau une fois' };

        this.repeat = mode;
        this.repeatTarget.dataset.mode = mode;

        this.repeatTarget.setAttribute('aria-pressed', mode !== 'off');
        this.repeatTarget.setAttribute('aria-label', labels[mode]);
    }

    arrangeQueue()
    {
        if (!this.queue.length) {
            return;
        }
        const current = this.queue[this.index];

        if (this.shuffle) {
            const others = this.sourceQueue.filter(track => track !== current);

            this.queue = [current, ...this.shuffled(others)];
            this.index = 0;
        } else {
            this.queue = this.sourceQueue;
            this.index = this.sourceQueue.indexOf(current);
        }
    }

    shuffled(tracks)
    {
        const result = [...tracks];

        for (let i = result.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));
            [result[i], result[j]] = [result[j], result[i]];
        }
        return result;
    }

    // The whole queue: the tracks before the current one, the current one, then the next ones.
    // The rows are only built again when the queue changes, not at every track.
    // follow: keeps the current track in view, unless the user is looking elsewhere in the list.
    renderQueue(follow = true)
    {
        // The next track starts while a row is held: the row goes back, the list is about to change.
        if (this.drag.active) {
            this.drag.cancel();
        }

        const changed = this.renderedQueue !== this.queue;
        const wasInView = this.isCurrentInView();
        const scroll = this.queueScrollTarget.scrollTop;

        if (changed) {
            this.queueListTarget.replaceChildren(...this.queue.map((track, index) => this.createQueueRow(track, index)));
            this.queueScrollTarget.scrollTop = scroll;
            this.renderedQueue = this.queue;
        }

        Array.from(this.queueListTarget.children).forEach((row, index) => {
            row.classList.toggle('is-previous', index < this.index);
            row.classList.toggle('is-current', index === this.index);
            row.querySelector('.player-queue-row').setAttribute('aria-current', index === this.index);
            row.querySelector('.track-outside').hidden = !this.queue[index].outside;
        });

        this.outsideTargets.forEach(mark => { mark.hidden = !this.queue[this.index]?.outside; });

        this.queueTitleTarget.textContent = this.queueName();
        this.renderSource();
        // Already one.
        this.radioTarget.hidden = Boolean(this.radio.origin && !this.radio.origin.station);
        // A radio has no end: no « 3 / 25 ».
        this.queuePositionTarget.textContent = this.radio.endless ? '' : `${this.index + 1} / ${this.queue.length}`;

        if (follow && (changed || wasInView)) {
            this.scrollToCurrent();
        }

        this.updateQueueLocate();
        this.markOutOfReach();
    }

    // Without a network, « suivant » goes past the tracks that aren't here: greyed, so the next one is
    // the first that isn't. The one playing goes on.
    markOutOfReach()
    {
        // The queue changes and its rows a little later: they are drawn, then marked.
        if (this.renderedQueue !== this.queue) {
            return;
        }

        Array.from(this.queueListTarget.children).forEach((row, index) => {
            row.classList.toggle('is-out-of-reach', index !== this.index && !this.canPlay(this.queue[index]));
        });
    }

    createQueueRow(track, index)
    {
        const row = this.queueRowTarget.content.cloneNode(true);

        row.querySelector('.player-queue-cover').src = track.cover;
        row.querySelector('.track-title').textContent = track.title;
        row.querySelector('.track-artists').textContent = track.artists;
        row.querySelectorAll('button').forEach(button => { button.dataset.playerIndexParam = index; });
        row.querySelector('.player-queue-move').setAttribute('aria-label', `Déplacer « ${track.title} », position ${index + 1} sur ${this.queue.length}`);
        row.querySelector('.player-queue-remove').setAttribute('aria-label', `Retirer « ${track.title} » de la file d'attente`);

        return row.firstElementChild;
    }

    // At the top of the list, with the previous track still showing: there is more above.
    scrollToCurrent()
    {
        const row = this.queueListTarget.querySelector('.is-current');

        if (!row) {
            return;
        }

        const first = row.previousElementSibling ?? row;

        this.queueScrollTarget.scrollTop += first.getBoundingClientRect().top - this.queueViewTop();
        // Not left to the scroll event: there is none when it was already there.
        this.updateQueueLocate();
    }

    // « Titre en cours », in the header of the queue: only useful once it's out of view.
    updateQueueLocate()
    {
        this.queueLocateTarget.hidden = this.isCurrentInView();
    }

    isCurrentInView()
    {
        const row = this.queueListTarget.querySelector('.is-current')?.getBoundingClientRect();

        // No row, or a closed panel (no size): nothing to look for.
        if (!row?.height) {
            return true;
        }

        return row.bottom > this.queueViewTop() && row.top < this.queueScrollTarget.getBoundingClientRect().bottom;
    }

    // Where the rows start to be visible.
    queueViewTop()
    {
        return this.queueScrollTarget.getBoundingClientRect().top;
    }

    startAnimation()
    {
        cancelAnimationFrame(this.frame);
        this.frame = requestAnimationFrame(() => this.drawLevels());
    }

    drawLevels()
    {
        const bars = this.barsTarget.children;

        this.sound.levels().forEach((level, index) => {
            bars[index].style.height = `${Math.max(level * 100, 6)}%`;
        });
        this.startAnimation();
    }

    stopAnimation()
    {
        cancelAnimationFrame(this.frame);

        Array.from(this.barsTarget.children).forEach(bar => { bar.style.height = bar.dataset.height; });
    }

    queueName()
    {
        const { origin } = this.radio;

        if (!origin) {
            return 'File d\'attente';
        }

        return origin.station ? origin.title : `Radio « ${origin.title} »`;
    }

    // The queue is kept by the server, its source by this device: forgotten if another one went on
    // with something else since.
    saveSource()
    {
        try {
            localStorage.setItem(SOURCE_KEY, JSON.stringify({ name: this.source ?? null, track: this.currentTrack?.id }));
        } catch {
            // Storage blocked: for this visit only.
        }
    }

    restoreSource()
    {
        try {
            const { name, track } = JSON.parse(localStorage.getItem(SOURCE_KEY)) ?? {};

            this.source = track === this.currentTrack?.id ? name : null;
        } catch {
            this.source = null;
        }
    }

    saveState()
    {
        if (!this.queue.length) {
            return;
        }

        this.lastSave = Date.now();
        this.saveSource();

        const state = {
            queue: this.queue.map(track => track.id),
            sourceQueue: this.sourceQueue.map(track => track.id),
            currentIndex: this.index,
            position: Math.floor(this.audio.currentTime),
            shuffle: this.shuffle,
            repeatMode: this.repeat,
            radio: this.radio.origin?.id ?? null,
            station: this.radio.origin?.station ?? null,
        };

        // Something to play without a network: the queue is kept here too.
        if (device.here.size) {
            keepQueue(this.queue, { ...state, radio: this.radio.origin?.station ? null : this.radio.origin, station: this.radio.origin?.station ? this.radio.origin : null });
        }

        const body = {
            ...state,
            _token: doubleSubmitToken(this.saveTokenValue),
        };

        fetch(this.saveUrlValue, {
            method: 'POST',
            body: JSON.stringify(body),
            keepalive: true,
        }).then(() => { this.unsaved = false; }, () => { this.unsaved = true; });
    }

    async restoreState()
    {
        await device.ready;

        const response = await fetch(this.loadUrlValue).catch(() => null);

        // A track was started while waiting.
        if (this.queue.length) {
            return;
        }

        if (!response) {
            this.loadFromDevice();

            return;
        }

        if (response.status === 204) {
            this.loadRandom();
            return;
        }

        if (!response.ok) {
            return;
        }

        if (!this.resumeFrom(await response.json())) {
            this.loadRandom();
        }
    }

    // The queue where it was left, ready to play. False when nothing is left of it.
    resumeFrom(state)
    {
        const { tracks, index } = playable(state.queue, state.currentIndex);

        if (!tracks.length) {
            return false;
        }

        this.queue = tracks;

        // Each saved entry takes its own object from the queue: a track queued twice stays two entries.
        const unused = [...this.queue];

        this.sourceQueue = playable(state.sourceQueue).tracks.map(item => {
            const position = unused.findIndex(track => track.id === item.id);

            return position === -1 ? item : unused.splice(position, 1)[0];
        });
        this.index = index;
        this.restoreSource();

        this.radio.origin = state.radio ?? state.station;
        this.setShuffle(state.shuffle);
        this.setRepeat(state.repeatMode);

        // Without a network, the first track that is here from there on, or from the start.
        if (!this.canPlay(this.queue[this.index])) {
            this.index = Math.max(this.upcomingIndex(true), 0);
        } else {
            this.audio.addEventListener('loadedmetadata', () => {
                this.audio.currentTime = state.position;
            }, { once: true });
        }

        this.loadCurrent(false);

        return true;
    }

    // Opened without a network: the last queue, or what this device keeps, in any order, if none of
    // it is here.
    async loadFromDevice()
    {
        // Known before the tracks are chosen.
        await network.check();

        // A track was started while waiting.
        if (this.queue.length) {
            return;
        }

        const last = lastQueue();

        if (last?.queue.some(track => this.canPlay(track))) {
            // Those here come with the drawing of their sound.
            const here = new Map(device.tracks.map(track => [track.id, track]));
            const known = track => ({ ...track, ...here.get(track.id) });

            this.resumeFrom({ ...last, queue: last.queue.map(known), sourceQueue: last.sourceQueue.map(known) });

            return;
        }

        const tracks = this.shuffled(device.tracks);

        if (tracks.length) {
            this.queue = tracks;
            this.sourceQueue = tracks;
            this.index = 0;
            this.loadCurrent(false);
        }
    }

    async loadRandom()
    {
        const response = await fetch(this.randomUrlValue).catch(() => null);

        if (response?.status !== 200 || this.queue.length) {
            return;
        }

        const tracks = await response.json();

        this.queue = tracks;
        this.sourceQueue = tracks;
        this.index = 0;

        this.loadCurrent(false);
    }

    async refreshFavorite()
    {
        if (this.queue.length === 0) {
            return;
        }

        const track = this.queue[this.index];

        this.favoriteTrackTarget.value = track.id;
        this.addTarget.dataset.playlistPickerUrlParam = track.playlistsUrl;
        this.addTarget.dataset.playlistPickerTitleParam = track.title;

        const response = await fetch(`${this.favoriteUrlValue}?track=${track.id}`).catch(() => null);

        // Logged out meanwhile (the logout form also triggers this): the answer is the login page.
        if (!response?.ok || response.redirected) {
            return;
        }

        const { favorite, outside } = await response.json().catch(() => ({}));

        if (favorite === undefined) {
            return;
        }

        // Kept by a favourite or a playlist.
        if (track.outside && outside === false) {
            this.keepOutside(track);
        }

        this.favoriteTarget.setAttribute('aria-pressed', favorite);
        this.favoriteTarget.setAttribute('aria-label', favorite ? 'Retirer des favoris' : 'Ajouter aux favoris');
    }

    shortcut(event)
    {
        if (event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }

        if (event.target.closest('input, textarea, select, .audio-settings')) {
            return;
        }

        if (this.queue.length === 0) {
            return;
        }

        // A window open, or the year recap (its arrows turn the slides).
        if (document.querySelector('dialog[open], [data-controller~="recap"]')) {
            return;
        }

        switch (event.key) {
            case ' ':
                this.toggle();
                break;

            case 'ArrowLeft':
                if (event.shiftKey) {
                    this.previous();
                } else {
                    this.seekBy(-10);
                }
                break;

            case 'ArrowRight':
                if (event.shiftKey) {
                    this.next();
                } else {
                    this.seekBy(10);
                }
                break;

            case 'f':
            case 'F':
                this.favoriteTarget.click();
                break;

            case 'e':
            case 'E':
                this.toggleExpanded();
                break;

            default:
                return;
        }

        event.preventDefault();
    }

    seekBy(seconds)
    {
        if (!this.audio.duration) {
            return;
        }

        this.audio.currentTime = Math.min(Math.max(this.audio.currentTime + seconds, 0), this.audio.duration);
    }

    async updateMediaSession(track)
    {
        if (!('mediaSession' in navigator)) {
            return;
        }

        // Title and artists at once, with the plain cover: in background, Firefox can take
        // a long time to decode the picture, and the notification would wait for it.
        this.setMetadata(track, track.cover);

        if (!track.cover) {
            return;
        }

        const square = await this.squareCover(track.cover);

        if (track === this.queue[this.index]) {
            this.setMetadata(track, square);
        }
    }

    setMetadata(track, cover)
    {
        navigator.mediaSession.metadata = new MediaMetadata({
            title: track.title,
            artist: track.artists,
            artwork: cover ? [{ src: cover }] : [],
        });
    }

    async squareCover(url)
    {
        const image = new Image();
        image.crossOrigin = 'anonymous';
        image.src = url;

        try {
            await image.decode();

            const size = Math.min(image.naturalWidth, image.naturalHeight);
            const canvas = document.createElement('canvas');
            canvas.width = size;
            canvas.height = size;

            canvas.getContext('2d').drawImage(
                image,
                (image.naturalWidth - size) / 2, (image.naturalHeight - size) / 2, size, size,
                0, 0, size, size,
            );

            return canvas.toDataURL('image/jpeg', 0.9);
        } catch {
            return url;
        }
    }

    updatePositionState()
    {
        if (!('mediaSession' in navigator) || !Number.isFinite(this.audio.duration)) {
            return;
        }

        navigator.mediaSession.setPositionState({
            duration: this.audio.duration,
            position: this.audio.currentTime,
            playbackRate: this.audio.playbackRate,
        });
    }

    resetListen()
    {
        this.listenedTime = 0;
        this.lastTime = 0;
        this.listenSent = false;
        this.heardSent = false;
    }

    // A track from outside the library: listened to in full, or skipped at once. The server decides
    // whether it stays, and whether the radio offers it again (OutsideTracks.php).
    async judgeOutside(inFull)
    {
        const track = this.queue[this.index];

        if (!track.outside) {
            return;
        }

        const response = await fetch(this.outsideUrlValue, {
            method: 'POST',
            body: JSON.stringify({ track: track.id, inFull, _token: doubleSubmitToken(this.listenTokenValue) }),
            keepalive: true,
        }).catch(() => null);

        // Logged out meanwhile: the answer is the login page.
        if (!response?.ok || response.redirected) {
            return;
        }

        if ((await response.json()).kept) {
            this.keepOutside(track);
            this.notify(`« ${track.title} » rejoint la bibliothèque.`);
        }
    }

    // In the library now: no longer a discovery.
    keepOutside({ id })
    {
        this.queue.filter(track => track.id === id).forEach(track => { track.outside = false; });
        this.renderQueue(false);
    }

    recordListen()
    {
        // The same track listened to five times in a row: the little character comes and nods
        // along (peekaboo_controller.js). Once per streak.
        const id = this.queue[this.index].id;

        this.streak = id === this.streakTrack ? this.streak + 1 : 1;
        this.streakTrack = id;

        if (this.streak === 5) {
            window.dispatchEvent(new CustomEvent('unison:groove'));
        }

        // Without a network, it waits on the device and leaves later.
        recordListen(this.listenUrlValue, this.listenTokenValue, id)
            .then(response => response?.status === 200 ? response.json() : null)
            .then(data => data?.milestone && this.celebrate(data.milestone))
            .catch(() => {});
    }

    // Secret word « vinyle » (magic_words_controller.js): the cover turns like a record while the
    // music plays, until the next track. Opens the player on a phone, where the mini-player
    // shows no cover.
    vinyl()
    {
        if (this.queue.length === 0 || matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        this.element.classList.add('is-vinyl');

        // The search sends the page away, which folds the player: open it once the results are there.
        if (!matchMedia('(min-width: 1024px)').matches) {
            document.addEventListener('turbo:load', () => this.setExpanded(true), { once: true });
        }
    }

    // A new hundred hours of listening: a word, and a cloud of butterflies (butterflies_controller.js).
    // With the tab hidden (music in the background), it waits to be seen.
    celebrate(hours)
    {
        if (document.hidden) {
            document.addEventListener('visibilitychange', () => this.celebrate(hours), { once: true });

            return;
        }

        this.notify(`${hours} heures d'écoute !`);
        window.dispatchEvent(new CustomEvent('unison:milestone', { detail: { hours } }));
    }
}
