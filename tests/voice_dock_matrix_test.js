const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const ROOT = path.resolve(__dirname, '..');

function createEnv(initialStorage = {}) {
    const storage = { ...initialStorage };
    const toasts = [];
    const openedLinks = [];
    const apiCalls = [];

    function createElement(tag) {
        const el = {
            tagName: tag.toUpperCase(),
            id: '',
            hidden: false,
            dataset: {},
            classList: {
                set: new Set(),
                add(...cs) { cs.forEach(c => this.set.add(c)); },
                remove(...cs) { cs.forEach(c => this.set.delete(c)); },
                contains(c) { return this.set.has(c); },
                toggle(c, force) {
                    if (force === undefined) {
                        if (this.set.has(c)) this.set.delete(c);
                        else this.set.add(c);
                    } else if (force) this.set.add(c);
                    else this.set.delete(c);
                }
            },
            get className() { return Array.from(this.classList.set).join(' '); },
            set className(val) {
                this.classList.set.clear();
                if (val) String(val).split(/\s+/).filter(Boolean).forEach(c => this.classList.set.add(c));
            },
            style: {
                display: '',
                left: '',
                right: '',
                bottom: '',
                transform: '',
                strokeDasharray: '',
                strokeDashoffset: '',
                setProperty() {}
            },
            attributes: {},
            setAttribute(k, v) { this.attributes[k] = String(v); },
            getAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attributes, k) ? this.attributes[k] : null; },
            children: [],
            _innerHTML: '',
            get innerHTML() { return this._innerHTML; },
            set innerHTML(val) {
                this._innerHTML = String(val);
            },
            innerText: '',
            textContent: '',
            listeners: {},
            addEventListener(type, fn) {
                if (!this.listeners[type]) this.listeners[type] = [];
                this.listeners[type].push(fn);
            },
            removeEventListener(type, fn) {
                if (!this.listeners[type]) return;
                this.listeners[type] = this.listeners[type].filter(f => f !== fn);
            },
            appendChild(child) {
                this.children.push(child);
                child.parentNode = this;
                return child;
            },
            contains(node) {
                if (node === this) return true;
                return this.children.some(c => c.contains && c.contains(node));
            },
            getBoundingClientRect() {
                return { left: 270, top: 600, right: 378, bottom: 642, width: 108, height: 42 };
            },
            querySelector(sel) {
                function walk(node) {
                    if (!node) return null;
                    if (sel.startsWith('.') && node.classList && node.classList.contains(sel.slice(1))) return node;
                    if (sel.startsWith('#') && node.id === sel.slice(1)) return node;
                    if (node.children) {
                        for (const c of node.children) {
                            const found = walk(c);
                            if (found) return found;
                        }
                    }
                    return null;
                }
                return walk(this);
            },
            querySelectorAll(sel) {
                const res = [];
                function walk(node) {
                    if (!node) return;
                    if (sel.startsWith('.') && node.classList && node.classList.contains(sel.slice(1))) res.push(node);
                    if (node.children) node.children.forEach(walk);
                }
                walk(this);
                return res;
            },
            click() {
                const ev = { preventDefault() {}, stopPropagation() {}, type: 'click' };
                (this.listeners.click || []).forEach(fn => fn(ev));
                if (typeof this.onclick === 'function') this.onclick(ev);
            },
            remove() {}
        };
        return el;
    }

    const body = createElement('body');
    const deviceWrapper = createElement('div');
    deviceWrapper.classList.add('device-wrapper');
    const screenGame = createElement('div');
    screenGame.id = 'screen-game';
    screenGame.classList.add('active');
    deviceWrapper.appendChild(screenGame);
    body.appendChild(deviceWrapper);

    const doc = {
        head: createElement('head'),
        documentElement: createElement('html'),
        body,
        hidden: false,
        activeElement: null,
        createElement,
        getElementById(id) {
            return body.querySelector('#' + id);
        },
        querySelector(sel) {
            return body.querySelector(sel) || this.head.querySelector(sel);
        },
        querySelectorAll(sel) {
            return body.querySelectorAll(sel);
        },
        addEventListener() {},
        removeEventListener() {}
    };

    const windowListeners = {};
    const sandbox = {
        window: null,
        document: doc,
        innerWidth: 393,
        innerHeight: 852,
        localStorage: {
            getItem(k) { return Object.prototype.hasOwnProperty.call(storage, k) ? storage[k] : null; },
            setItem(k, v) { storage[k] = String(v); },
            removeItem(k) { delete storage[k]; }
        },
        navigator: { userAgent: 'NodeVoiceTest' },
        matchMedia: () => ({ matches: false, addEventListener() {} }),
        getComputedStyle: () => ({
            bottom: '180px',
            getPropertyValue: () => ''
        }),
        safeHTML: (s) => String(s || ''),
        showToast: (msg, type) => toasts.push({ msg, type }),
        apiRequest: async (payload) => {
            apiCalls.push(payload);
            if (payload && payload.action === 'get_live_voice_token') {
                return {
                    status: 'ok',
                    ws_url: 'wss://moodon.top/livekit',
                    token: 'mock.jwt.token',
                    room_name: 'prod_room_10',
                    participant_identity: 'u_1'
                };
            }
            return { status: 'ok' };
        },
        Telegram: {
            WebApp: {
                openTelegramLink(url) { openedLinks.push(url); }
            }
        },
        open(url) { openedLinks.push(url); return {}; },
        setTimeout,
        clearTimeout,
        setInterval,
        clearInterval,
        requestAnimationFrame: (fn) => setTimeout(fn, 0),
        cancelAnimationFrame: clearTimeout,
        addEventListener(type, fn) {
            if (!windowListeners[type]) windowListeners[type] = [];
            windowListeners[type].push(fn);
        },
        removeEventListener(type, fn) {
            if (!windowListeners[type]) return;
            windowListeners[type] = windowListeners[type].filter(f => f !== fn);
        },
        dispatchEvent(ev) {
            const type = ev && ev.type ? ev.type : String(ev || '');
            (windowListeners[type] || []).forEach(fn => fn(ev));
        },
        windowListeners,
        console: { ...console, log: () => {}, warn: () => {} },
        toasts,
        openedLinks,
        apiCalls,
        storage
    };
    sandbox.window = sandbox;
    sandbox.global = sandbox;

    vm.createContext(sandbox);
    vm.runInContext(fs.readFileSync(path.join(ROOT, 'js/modules/theme-manager.js'), 'utf8'), sandbox, { filename: 'theme-manager.js' });
    vm.runInContext(fs.readFileSync(path.join(ROOT, 'js/modules/voice-dock.js'), 'utf8'), sandbox, { filename: 'voice-dock.js' });
    vm.runInContext(fs.readFileSync(path.join(ROOT, 'js/modules/game-manager.js'), 'utf8'), sandbox, { filename: 'game-manager.js' });
    vm.runInContext(fs.readFileSync(path.join(ROOT, 'js/modules/lobby-stage.js'), 'utf8'), sandbox, { filename: 'lobby-stage.js' });

    if (sandbox.window.ThemeManager?.loadSettings) {
        sandbox.window.ThemeManager.loadSettings();
    }

    return sandbox;
}

function run() {
    console.log('--- Running Voice Wave 1 Capsule 2x2 Matrix & Lobby Tests ---');

    // 1. Pure 2x2 matrix + solo + invalid TG URL
    {
        const env = createEnv();
        const compute = (opts) => ({ ...env.window.VoiceDock.computeDockVisibility(opts) });

        // Cell (1,1): showReactions=true, voice=ptt -> full (emoji + grip + mic)
        assert.deepStrictEqual(
            compute({ isSolo: false, showReactions: true, voiceMode: 'ptt', voiceCallUrl: '' }),
            { visible: true, showEmoji: true, showVoice: true, voiceKind: 'ptt', layout: 'full' }
        );

        // Cell (1,1b): showReactions=true, voice=tg (valid URL) -> full (emoji + grip + phone)
        assert.deepStrictEqual(
            compute({ isSolo: false, showReactions: true, voiceMode: 'tg', voiceCallUrl: 'https://t.me/call/abc_123' }),
            { visible: true, showEmoji: true, showVoice: true, voiceKind: 'tg', layout: 'full' }
        );

        // Cell (1,1c): showReactions=true, voice=live -> full (emoji + grip + live headphones/mic)
        assert.deepStrictEqual(
            compute({ isSolo: false, showReactions: true, voiceMode: 'live', voiceCallUrl: '' }),
            { visible: true, showEmoji: true, showVoice: true, voiceKind: 'live', layout: 'full' }
        );

        // Cell (0,1): showReactions=false, voice=ptt -> voice-only (grip + mic)
        assert.deepStrictEqual(
            compute({ isSolo: false, showReactions: false, voiceMode: 'ptt', voiceCallUrl: '' }),
            { visible: true, showEmoji: false, showVoice: true, voiceKind: 'ptt', layout: 'voice-only' }
        );

        // Cell (0,1c): showReactions=false, voice=live -> voice-only (grip + live)
        assert.deepStrictEqual(
            compute({ isSolo: false, showReactions: false, voiceMode: 'live', voiceCallUrl: '' }),
            { visible: true, showEmoji: false, showVoice: true, voiceKind: 'live', layout: 'voice-only' }
        );

        // Cell (0,1b): showReactions=false, voice=tg (valid URL) -> voice-only (grip + phone)
        assert.deepStrictEqual(
            compute({ isSolo: false, showReactions: false, voiceMode: 'tg', voiceCallUrl: 'https://t.me/call/Room_99' }),
            { visible: true, showEmoji: false, showVoice: true, voiceKind: 'tg', layout: 'voice-only' }
        );

        // Cell (1,0): showReactions=true, voice=off -> emoji-only (emoji + grip)
        assert.deepStrictEqual(
            compute({ isSolo: false, showReactions: true, voiceMode: 'off', voiceCallUrl: '' }),
            { visible: true, showEmoji: true, showVoice: false, voiceKind: null, layout: 'emoji-only' }
        );

        // Cell (1,0b): showReactions=true, voice=tg with invalid/missing URL -> emoji-only
        assert.deepStrictEqual(
            compute({ isSolo: false, showReactions: true, voiceMode: 'tg', voiceCallUrl: 'https://evil.com/call/abc' }),
            { visible: true, showEmoji: true, showVoice: false, voiceKind: null, layout: 'emoji-only' }
        );

        // Cell (0,0): showReactions=false, voice=off -> completely hidden
        assert.deepStrictEqual(
            compute({ isSolo: false, showReactions: false, voiceMode: 'off', voiceCallUrl: '' }),
            { visible: false, showEmoji: false, showVoice: false, voiceKind: null, layout: 'hidden' }
        );

        // Cell (0,0b): showReactions=false, voice=tg with missing URL -> completely hidden
        assert.deepStrictEqual(
            compute({ isSolo: false, showReactions: false, voiceMode: 'tg', voiceCallUrl: '' }),
            { visible: false, showEmoji: false, showVoice: false, voiceKind: null, layout: 'hidden' }
        );

        // Solo immunity: always hidden regardless of showReactions and voiceMode (including live)
        assert.deepStrictEqual(
            compute({ isSolo: true, showReactions: true, voiceMode: 'ptt', voiceCallUrl: '' }),
            { visible: false, showEmoji: false, showVoice: false, voiceKind: null, layout: 'hidden' }
        );
        assert.deepStrictEqual(
            compute({ isSolo: true, showReactions: true, voiceMode: 'live', voiceCallUrl: '' }),
            { visible: false, showEmoji: false, showVoice: false, voiceKind: null, layout: 'hidden' }
        );
        console.log('✓ 1. Pure 2x2 visibility matrix + live + solo & TG URL guards');
    }

    // 2. DOM integration across all 4 matrix states + hiding reactions preserves voice
    {
        const env = createEnv();
        env.window.globalUser = { id: 1, first_name: 'Host' };
        env.window.currentGamePlayers = [
            { id: 1, first_name: 'Host', is_bot: 0 },
            { id: 2, first_name: 'Guest', is_bot: 0 }
        ];
        env.window.currentRoomState = { id: 10, voice_mode: 'ptt', voice_call_url: null };

        // State 1: Full (108x42)
        env.window.updateReactionToolbarVisibility();
        const container = env.document.getElementById('reaction-container');
        assert.ok(container, '#reaction-container created');
        assert.strictEqual(container.style.display, 'block');
        assert.strictEqual(container.dataset.dockLayout, 'full');
        const emojiBtn = container.querySelector('.voice-dock-btn--emoji');
        const voiceBtn = container.querySelector('.voice-dock-btn--voice');
        assert.strictEqual(emojiBtn.hidden, false);
        assert.strictEqual(voiceBtn.hidden, false);

        // Click "Скрыть реакции" while voice_mode='ptt' -> transitions to State 2 (voice-only, 70x42)
        const hideBtn = container.querySelector('.reaction-hide-action-btn');
        assert.ok(hideBtn, 'hide reactions button present');
        hideBtn.click();

        assert.strictEqual(env.window.isReactionsEnabled(), false, 'showReactions turned off');
        assert.strictEqual(container.style.display, 'block', 'capsule stays visible for active PTT voice');
        assert.strictEqual(container.dataset.dockLayout, 'voice-only');
        assert.strictEqual(emojiBtn.hidden, true, 'emoji button hidden');
        assert.strictEqual(voiceBtn.hidden, false, 'voice button stays visible');

        // Incoming voice_ptt still handled while reactions are hidden; emoji reaction still suppressed
        let receivedVoiceEvent = null;
        let receivedEmoji = false;
        env.window.VoiceDock.handleVoiceEvent = (ev, payload) => { receivedVoiceEvent = { ev, payload }; };
        env.window.GameManager.showFloatingEmoji = () => { receivedEmoji = true; };

        env.window.handleReactions([
            { id: 101, user_id: 2, type: 'emoji', payload: JSON.stringify({ emoji: '🔥', count: 1 }) },
            { id: 102, user_id: 2, type: 'voice_ptt', payload: JSON.stringify({ clip_id: 'ptt_abcdef0123456789abcdef01', mime: 'audio/webm', duration_ms: 1900 }) }
        ]);
        assert.strictEqual(receivedEmoji, false, 'emoji suppressed when showReactions=false');
        assert.ok(receivedVoiceEvent, 'voice_ptt still delivered when showReactions=false');
        assert.strictEqual(receivedVoiceEvent.payload.clip_id, 'ptt_abcdef0123456789abcdef01');

        // Switch room voice_mode to 'off' while showReactions=false -> State 4 (display: none)
        env.window.currentRoomState.voice_mode = 'off';
        env.window.updateReactionToolbarVisibility();
        assert.strictEqual(container.style.display, 'none', 'capsule completely hidden when both reactions and voice are off');
        assert.strictEqual(container.dataset.dockLayout, 'hidden');

        // Re-enable reactions while voice_mode='off' -> State 3 (emoji-only, 70x42)
        env.window.toggleSetting('showReactions', true);
        assert.strictEqual(container.style.display, 'block');
        assert.strictEqual(container.dataset.dockLayout, 'emoji-only');
        assert.strictEqual(emojiBtn.hidden, false);
        assert.strictEqual(voiceBtn.hidden, true);

        // Solo check: 1 human + 1 bot -> completely hidden even with ptt + showReactions=true
        env.window.currentRoomState.voice_mode = 'ptt';
        env.window.currentGamePlayers = [
            { id: 1, first_name: 'Host', is_bot: 0 },
            { id: 99, first_name: 'Bot', is_bot: 1 }
        ];
        env.window.updateReactionToolbarVisibility();
        assert.strictEqual(container.style.display, 'none', 'capsule completely hidden in 1 human + bot room');
        console.log('✓ 2. DOM 2x2 matrix transitions, reaction-hide independence & solo immunity');
    }

    // 3. Dock position persistence (side, bottom, parked) & Telegram link opening
    {
        const env = createEnv();
        env.window.currentGamePlayers = [
            { id: 1, first_name: 'Host', is_bot: 0 },
            { id: 2, first_name: 'Guest', is_bot: 0 }
        ];
        env.window.currentRoomState = { id: 10, voice_mode: 'tg', voice_call_url: 'https://t.me/call/Party_01' };
        env.window.updateReactionToolbarVisibility();

        env.window.VoiceDock.setSide('left');
        env.window.VoiceDock.setParked(true);

        const saved = JSON.parse(env.storage.moodon_voice_dock_pos_v1);
        assert.strictEqual(saved.side, 'left');
        assert.strictEqual(saved.parked, true);

        const container = env.document.getElementById('reaction-container');
        assert.strictEqual(container.classList.contains('is-parked'), true);
        assert.strictEqual(container.dataset.dockSide, 'left');

        // Reload in fresh env -> restores parked left state
        const env2 = createEnv(env.storage);
        env2.window.currentGamePlayers = env.window.currentGamePlayers;
        env2.window.currentRoomState = env.window.currentRoomState;
        env2.window.updateReactionToolbarVisibility();
        const st2 = env2.window.VoiceDock.getState();
        assert.strictEqual(st2.side, 'left');
        assert.strictEqual(st2.parked, true);

        // openTelegramVoiceCall uses Telegram.WebApp.openTelegramLink
        assert.strictEqual(env2.window.openTelegramVoiceCall('https://t.me/call/Party_01'), true);
        assert.deepStrictEqual(env2.openedLinks, ['https://t.me/call/Party_01']);
        assert.strictEqual(env2.window.openTelegramVoiceCall('https://evil.com/call/Party_01'), false);
        console.log('✓ 3. Dock side/parked persistence & Telegram call link validation');
    }

    // 4. LobbyStage.buildSignature tracks voice_mode & voice_call_url
    {
        const env = createEnv();
        const sig1 = env.window.LobbyStage.buildSignature({
            gameId: 'durak',
            isHost: true,
            myUserId: 1,
            players: [{ id: 1, first_name: 'Host', is_host: 1 }],
            room: { voice_mode: 'ptt', voice_call_url: null }
        });
        const sig2 = env.window.LobbyStage.buildSignature({
            gameId: 'durak',
            isHost: true,
            myUserId: 1,
            players: [{ id: 1, first_name: 'Host', is_host: 1 }],
            room: { voice_mode: 'tg', voice_call_url: 'https://t.me/call/Table_77' }
        });
        assert.notStrictEqual(sig1, sig2, 'LobbyStage.buildSignature must change when voice_mode/voice_call_url changes');
    console.log('✓ 4. LobbyStage.buildSignature includes voice_mode & voice_call_url');
    }

    // 5. Voice Wave 2 LiveKit: lazy-load guard, listener-first join, mic toggle, seamless screen switch, guaranteed cleanup
    return (async () => {
        const env = createEnv();
        env.window.globalUser = { id: 1, first_name: 'Host' };
        env.window.currentGamePlayers = [
            { id: 1, first_name: 'Host', is_bot: 0 },
            { id: 2, first_name: 'Maria', is_bot: 0 }
        ];
        env.window.currentRoomState = { id: 10, voice_mode: 'ptt', voice_call_url: null };
        env.window.updateReactionToolbarVisibility();

        // Lazy-load invariant: zero livekit script appended in PTT mode
        assert.strictEqual(env.document.head.children.length, 0, 'LiveKit SDK must NOT load in non-live modes');

        // Switch room to live
        env.window.currentRoomState.voice_mode = 'live';
        env.window.updateReactionToolbarVisibility();
        const container = env.document.getElementById('reaction-container');
        assert.strictEqual(container.dataset.voiceKind, 'live');
        assert.strictEqual(env.document.head.children.length, 0, 'LiveKit SDK must NOT load until user taps join');

        // Inject mock LivekitClient
        const mockEvents = {
            connectCalls: [],
            micCalls: [],
            disconnectCalls: 0,
            handlers: {}
        };
        class MockLiveKitRoom {
            constructor(opts) {
                this.opts = opts;
                this.remoteParticipants = new Map([['u_2', { identity: 'u_2', name: 'Maria' }]]);
                this.localParticipant = {
                    isMicrophoneEnabled: false,
                    audioTrackPublications: new Map(),
                    async setMicrophoneEnabled(enabled, captureOpts) {
                        mockEvents.micCalls.push({ enabled, captureOpts });
                        this.isMicrophoneEnabled = Boolean(enabled);
                    }
                };
            }
            on(ev, fn) { mockEvents.handlers[ev] = fn; }
            async connect(wsUrl, token, opts) { mockEvents.connectCalls.push({ wsUrl, token, opts }); }
            async startAudio() {}
            async disconnect() { mockEvents.disconnectCalls++; }
        }
        env.window.LivekitClient = {
            Room: MockLiveKitRoom,
            RoomEvent: {
                TrackSubscribed: 'trackSubscribed',
                TrackUnsubscribed: 'trackUnsubscribed',
                ParticipantConnected: 'participantConnected',
                ParticipantDisconnected: 'participantDisconnected',
                ActiveSpeakersChanged: 'activeSpeakersChanged',
                LocalTrackPublished: 'localTrackPublished',
                LocalTrackUnpublished: 'localTrackUnpublished',
                TrackMuted: 'trackMuted',
                TrackUnmuted: 'trackUnmuted',
                Reconnecting: 'reconnecting',
                Reconnected: 'reconnected',
                Disconnected: 'disconnected'
            },
            Track: { Kind: { Audio: 'audio' } }
        };

        // Step A: Connect strictly as listener (microphone: false, zero mic calls on connect)
        const connected = await env.window.VoiceDock.connectLive();
        assert.strictEqual(connected, true, 'connectLive succeeds');
        assert.strictEqual(mockEvents.connectCalls.length, 1);
        assert.strictEqual(mockEvents.connectCalls[0].wsUrl, 'wss://moodon.top/livekit');
        assert.strictEqual(mockEvents.micCalls.length, 0, 'join must NOT request microphone automatically');
        assert.strictEqual(env.window.VoiceDock.getLiveState().connected, true);
        assert.strictEqual(env.window.VoiceDock.getLiveState().micEnabled, false);
        assert.strictEqual(env.window.VoiceDock.getLiveState().participantCount, 2);
        assert.strictEqual(container.classList.contains('is-live-connected'), true);
        assert.strictEqual(container.classList.contains('is-live-mic-on'), false);

        // Step B: Single tap enables mic with echoCancellation/noiseSuppression/autoGainControl
        await env.window.VoiceDock.toggleLiveMic();
        assert.strictEqual(mockEvents.micCalls.length, 1);
        assert.strictEqual(mockEvents.micCalls[0].enabled, true);
        assert.deepStrictEqual({ ...mockEvents.micCalls[0].captureOpts }, {
            echoCancellation: true,
            noiseSuppression: true,
            autoGainControl: true
        });
        assert.strictEqual(env.window.VoiceDock.getLiveState().micEnabled, true);
        assert.strictEqual(container.classList.contains('is-live-mic-on'), true);

        // Step C: Seamless screen switch (#screen-game -> #screen-room calls VoiceDock.hide()) MUST NOT disconnect
        env.window.VoiceDock.hide();
        assert.strictEqual(mockEvents.disconnectCalls, 0, 'VoiceDock.hide() must NOT drop LiveKit session on screen transition');
        assert.strictEqual(env.window.VoiceDock.getLiveState().connected, true);

        // Step D: ActiveSpeakersChanged triggers speaker toast + LobbyStage.setActiveSpeakers
        let lobbySpeakers = null;
        env.window.LobbyStage.setActiveSpeakers = (ids) => { lobbySpeakers = ids; };
        mockEvents.handlers.activeSpeakersChanged([{ identity: 'u_2', name: 'Maria', isLocal: false }]);
        assert.deepStrictEqual([...lobbySpeakers], ['2'], 'LobbyStage receives speaking user ID');
        const toast = env.document.getElementById('voice-speaker-toast');
        assert.ok(toast && toast.classList.contains('is-visible'), 'speaker toast visible for active remote speaker');

        // Step E: Guaranteed cleanup on voice_mode change
        env.window.currentRoomState.voice_mode = 'off';
        env.window.VoiceDock.syncRoomLifecycle();
        assert.strictEqual(mockEvents.disconnectCalls, 1, 'mode switch disconnects LiveKit');
        assert.strictEqual(env.window.VoiceDock.getLiveState().connected, false);

        // Step F: Guaranteed cleanup on solo drop
        env.window.currentRoomState.voice_mode = 'live';
        await env.window.VoiceDock.connectLive();
        assert.strictEqual(env.window.VoiceDock.getLiveState().connected, true);
        env.window.currentGamePlayers = [
            { id: 1, first_name: 'Host', is_bot: 0 },
            { id: 99, first_name: 'Bot', is_bot: 1 }
        ];
        env.window.VoiceDock.syncRoomLifecycle();
        assert.strictEqual(mockEvents.disconnectCalls, 2, 'solo drop disconnects LiveKit');

        // Step G: Guaranteed cleanup on pagehide
        env.window.currentGamePlayers = [
            { id: 1, first_name: 'Host', is_bot: 0 },
            { id: 2, first_name: 'Maria', is_bot: 0 }
        ];
        await env.window.VoiceDock.connectLive();
        assert.strictEqual(env.window.VoiceDock.getLiveState().connected, true);
        env.window.dispatchEvent({ type: 'pagehide' });
        assert.strictEqual(mockEvents.disconnectCalls, 3, 'pagehide disconnects LiveKit');
        assert.strictEqual(env.window.VoiceDock.getLiveState().connected, false);

        console.log('✓ 5. LiveKit lazy-load, listener-first join, mic options, seamless hide(), speakers & cleanup');
        console.log('ALL VOICE WAVE 1 & 2 JS TESTS PASSED!');
    })();
}

Promise.resolve(run()).catch((err) => {
    console.error(err);
    process.exit(1);
});
