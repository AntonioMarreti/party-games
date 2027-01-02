const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const ROOT = path.resolve(__dirname, '..');

function createHarness() {
    let now = 1_700_000_000_000;
    let nextTimerId = 1;
    const timers = new Map();
    const docListeners = new Map();
    const winListeners = new Map();
    const tgListeners = new Map();

    const toasts = [];
    const shownScreens = [];
    const renderedGames = [];
    const voiceDisconnects = [];
    const voiceSyncCalls = [];
    let hideReactionCalls = 0;
    let startPollingCalls = 0;
    let stopPollingCalls = 0;
    let apiQueue = [];
    let apiCalls = [];
    const sockets = [];

    function scheduleTimer(fn, delay, isInterval = false) {
        const id = nextTimerId++;
        timers.set(id, {
            id,
            fn,
            delay: Number(delay || 0),
            runAt: now + Math.max(0, Number(delay || 0)),
            isInterval
        });
        return id;
    }

    function cancelTimer(id) {
        timers.delete(id);
    }

    async function flushMicrotasks(rounds = 8) {
        for (let i = 0; i < rounds; i++) {
            await Promise.resolve();
        }
    }

    async function advanceTime(ms) {
        const target = now + ms;
        while (true) {
            let next = null;
            for (const entry of timers.values()) {
                if (entry.runAt <= target && (!next || entry.runAt < next.runAt)) {
                    next = entry;
                }
            }
            if (!next) break;
            now = next.runAt;
            if (next.isInterval) {
                next.runAt = now + Math.max(1, next.delay);
            } else {
                timers.delete(next.id);
            }
            next.fn();
            await flushMicrotasks();
        }
        now = target;
        await flushMicrotasks();
    }

    function addListener(map, type, fn) {
        if (!map.has(type)) map.set(type, []);
        map.get(type).push(fn);
    }

    function emit(map, type, event = {}) {
        const list = map.get(type) || [];
        for (const fn of list.slice()) {
            fn(event);
        }
    }

    class MockWebSocket {
        constructor(url) {
            this.url = url;
            this.readyState = 0; // CONNECTING
            this.sent = [];
            this.closed = false;
            sockets.push(this);
        }
        send(data) {
            this.sent.push(data);
        }
        close() {
            this.closed = true;
            this.readyState = 3; // CLOSED
        }
        open() {
            this.readyState = 1; // OPEN
            if (typeof this.onopen === 'function') this.onopen();
        }
        receive(data) {
            if (typeof this.onmessage === 'function') this.onmessage({ data });
        }
        drop() {
            this.readyState = 3;
            if (typeof this.onclose === 'function') this.onclose();
        }
    }

    const storage = new Map([['pg_token', 'test-token']]);
    const localStorage = {
        getItem: (k) => (storage.has(k) ? storage.get(k) : null),
        setItem: (k, v) => storage.set(k, String(v)),
        removeItem: (k) => storage.delete(k)
    };

    const FakeDate = class extends Date {
        constructor(...args) {
            super(...(args.length ? args : [now]));
        }
        static now() {
            return now;
        }
    };

    const document = {
        hidden: false,
        visibilityState: 'visible',
        addEventListener: (type, fn) => addListener(docListeners, type, fn),
        removeEventListener: () => {},
        querySelector: () => null,
        querySelectorAll: () => [],
        getElementsByTagName: () => [],
        getElementById: () => null,
        head: { appendChild: () => {} },
        body: { classList: { add() {}, remove() {}, contains: () => false } }
    };

    const location = {
        origin: 'https://moodon.top',
        host: 'moodon.top',
        href: 'https://moodon.top/#game',
        hash: '#game',
        search: '',
        pathname: '/'
    };

    const context = {
        console,
        Date: FakeDate,
        Math,
        Set,
        Map,
        Promise,
        Error,
        Number,
        String,
        Boolean,
        Array,
        Object,
        JSON,
        AbortController,
        Element: function Element() {},
        setTimeout: (fn, delay) => scheduleTimer(fn, delay, false),
        clearTimeout: cancelTimer,
        setInterval: (fn, delay) => scheduleTimer(fn, delay, true),
        clearInterval: cancelTimer,
        document,
        location,
        localStorage,
        navigator: { userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)' },
        WebSocket: MockWebSocket,
        addEventListener: (type, fn) => addListener(winListeners, type, fn),
        removeEventListener: () => {},
        showToast: (msg, type) => toasts.push({ msg, type }),
        showScreen: (name) => shownScreens.push(name),
        isScreenActive: (name) => location.hash === `#${name}`,
        hideReactionToolbar: () => { hideReactionCalls++; },
        updateReactionToolbarVisibility: () => {},
        handleReactions: () => {},
        renderPopularGames: () => {},
        updateNotificationBadge: () => {},
        AVAILABLE_GAMES: [{ id: 'durak', renderFunction: 'render_durak' }],
        render_durak: (res) => renderedGames.push(res),
        GameManager: {
            loadGameScript: async () => {}
        },
        RoomManager: {
            getIsLeavingProcess: () => false,
            startPolling: () => { startPollingCalls++; },
            stopPolling: () => {
                stopPollingCalls++;
                context.RoomRealtime?.stop();
            }
        },
        VoiceDock: {
            syncRoomLifecycle: () => {
                voiceSyncCalls.push({
                    roomState: context.currentRoomState ? { ...context.currentRoomState } : null
                });
            },
            disconnectLive: (reason) => voiceDisconnects.push(reason)
        },
        APIManager: {
            getAuthToken: () => 'test-token'
        },
        Telegram: {
            WebApp: {
                onEvent: (event, fn) => addListener(tgListeners, event, fn)
            }
        },
        apiRequest: async (payload, opts) => {
            apiCalls.push({ payload, opts, at: now });
            if (apiQueue.length > 0) {
                const next = apiQueue.shift();
                return typeof next === 'function' ? next(payload, opts) : next;
            }
            return { status: 'error', is_timeout: false, is_network_error: true, message: 'Load failed' };
        }
    };

    context.window = context;
    context.self = context;
    context.globalThis = context;

    vm.createContext(context);

    const realtimeSrc = fs.readFileSync(path.join(ROOT, 'js/modules/room-realtime.js'), 'utf8');
    vm.runInContext(realtimeSrc, context, { filename: 'js/modules/room-realtime.js' });

    const appSrc = fs.readFileSync(path.join(ROOT, 'js/app.js'), 'utf8');
    vm.runInContext(appSrc, context, { filename: 'js/app.js' });

    // Clear startup timers created by DOMContentLoaded/etc., keep state clean
    timers.clear();

    return {
        context,
        sockets,
        timers,
        toasts,
        shownScreens,
        renderedGames,
        voiceDisconnects,
        voiceSyncCalls,
        apiCalls,
        getCounters: () => ({
            hideReactionCalls,
            startPollingCalls,
            stopPollingCalls
        }),
        resetCounters: () => {
            hideReactionCalls = 0;
            startPollingCalls = 0;
            stopPollingCalls = 0;
            toasts.length = 0;
            shownScreens.length = 0;
            renderedGames.length = 0;
            voiceDisconnects.length = 0;
            voiceSyncCalls.length = 0;
            apiCalls.length = 0;
        },
        queueApi: (...responses) => {
            apiQueue.push(...responses);
        },
        emitDoc: (type, ev) => emit(docListeners, type, ev),
        emitWin: (type, ev) => emit(winListeners, type, ev),
        emitTg: (type, ev) => emit(tgListeners, type, ev),
        advanceTime,
        flushMicrotasks,
        getNow: () => now
    };
}

function makePlayingState(turn, extra = {}) {
    return {
        status: 'in_room',
        is_host: 1,
        ws_ticket: `1700000045:42:101:sig_${turn}`,
        mixed_clients: false,
        room: {
            id: 42,
            room_code: 'ABCD',
            status: 'playing',
            game_type: 'durak',
            game_state: JSON.stringify({ turn })
        },
        players: extra.players || [
            { id: 101, username: 'Alice', is_bot: 0 },
            { id: 102, username: 'Bob', is_bot: 0 }
        ],
        ...extra
    };
}

async function testTransientNetworkAndServerErrors() {
    const h = createHarness();
    const { context } = h;

    // 1) Establish active game on #game
    context.location.hash = '#game';
    h.queueApi(makePlayingState(1));
    await context.checkState();
    assert.strictEqual(context.currentRoomId, 42);
    assert.strictEqual(context.currentRoomCode, 'ABCD');
    assert.strictEqual(context.currentRoomState.status, 'playing');
    assert.strictEqual(h.renderedGames.length, 1);

    h.resetCounters();

    // 2) First failure: iOS WKWebView "TypeError: Load failed" (is_network_error: true, is_timeout: false)
    h.queueApi({
        status: 'error',
        is_timeout: false,
        is_network_error: true,
        message: 'Load failed'
    });
    const errRes1 = await context.checkState();
    assert.strictEqual(errRes1.status, 'error');
    assert.ok(context.currentRoomState !== null, 'currentRoomState must NOT be cleared on Load failed');
    assert.strictEqual(context.currentRoomId, 42, 'currentRoomId must remain intact');
    assert.strictEqual(context.currentRoomCode, 'ABCD', 'currentRoomCode must remain intact');
    assert.strictEqual(h.getCounters().stopPollingCalls, 0, 'stopPolling must NOT be called');
    assert.strictEqual(h.getCounters().startPollingCalls, 1, 'startPolling must be kept active');
    assert.strictEqual(h.voiceDisconnects.length, 0, 'VoiceDock must NOT disconnect LiveKit');
    assert.strictEqual(h.voiceSyncCalls.length, 0, 'VoiceDock.syncRoomLifecycle must NOT be called with broken state');
    assert.strictEqual(h.getCounters().hideReactionCalls, 0, 'Reaction toolbar must NOT be hidden');
    assert.strictEqual(h.toasts.length, 0, 'Toast should not appear on 1st transient error');

    // 3) Retry automatically fires after ~1200ms and gets HTTP 500 error
    h.queueApi({
        status: 'error',
        http_status: 500,
        is_timeout: false,
        is_network_error: false,
        message: 'Internal Server Error'
    });
    await h.advanceTime(1199);
    assert.strictEqual(h.apiCalls.length, 1, 'Retry should not fire before 1200ms');

    await h.advanceTime(1);
    assert.strictEqual(h.apiCalls.length, 2, '1st auto-retry should fire at 1200ms');
    assert.ok(context.currentRoomState !== null, 'currentRoomState must survive HTTP 500');
    assert.strictEqual(h.getCounters().stopPollingCalls, 0, 'stopPolling must NOT be called on HTTP 500');
    assert.strictEqual(h.voiceDisconnects.length, 0, 'VoiceDock must NOT disconnect on HTTP 500');
    assert.strictEqual(h.toasts.length, 0, 'Toast should not appear on 2nd error');

    // 4) 2nd auto-retry fires at +2500ms -> 3rd consecutive error triggers ONE toast
    h.queueApi({
        status: 'error',
        is_timeout: false,
        is_network_error: false,
        message: 'Temporary DB error'
    });
    await h.advanceTime(2500);
    assert.strictEqual(h.apiCalls.length, 3, '2nd auto-retry should fire at 2500ms');
    assert.strictEqual(h.toasts.length, 1, 'Unstable connection toast must show once at 3rd error');
    assert.strictEqual(h.toasts[0].msg, 'Связь нестабильна, переподключаемся…');
    assert.ok(context.currentRoomState !== null, 'Room state must still be intact after 3 errors');

    // 5) 4th consecutive error must NOT spam toast
    h.queueApi({ status: 'unexpected_gateway_garbage' });
    await context.checkState();
    assert.strictEqual(h.toasts.length, 1, 'Toast must NOT spam on 4th error');
    assert.strictEqual(h.getCounters().stopPollingCalls, 0, 'Unknown status must NOT kill room');

    // 6) Recovery: next checkState succeeds with opponent's new move (turn 2)
    h.queueApi(makePlayingState(2));
    await context.checkState();
    assert.strictEqual(h.renderedGames.length, 1, 'Game must re-render with updated state on recovery');
    assert.strictEqual(JSON.parse(h.renderedGames[0].room.game_state).turn, 2);

    // 7) Verify retry error counter reset after successful in_room:
    // A new Load failed should immediately schedule the 1200ms fast retry and apply turn 3
    h.queueApi(
        { status: 'error', is_timeout: false, is_network_error: true, message: 'Load failed' },
        makePlayingState(3)
    );
    await context.checkState();
    await h.advanceTime(1200);
    assert.strictEqual(h.renderedGames.length, 2, 'Fast 1200ms retry after recovery must apply opponent move');
    assert.strictEqual(JSON.parse(h.renderedGames[1].room.game_state).turn, 3);
    assert.strictEqual(h.toasts.length, 1, 'Toast must not re-fire on single fresh error');

    console.log('PASS: transient Load failed / HTTP 500 / unknown errors preserve room, voice, and auto-recover');
}

async function testExplicitNoRoomOnGameScreen() {
    const h = createHarness();
    const { context } = h;

    context.location.hash = '#game';
    h.queueApi(makePlayingState(1));
    await context.checkState();
    assert.strictEqual(context.currentRoomId, 42);

    h.resetCounters();
    h.queueApi({ status: 'no_room' });
    await context.checkState();

    assert.strictEqual(context.currentRoomState, null, 'currentRoomState must be null on explicit no_room');
    assert.strictEqual(context.currentRoomCode, null, 'currentRoomCode must be cleared on no_room');
    assert.strictEqual(context.currentRoomId, null, 'currentRoomId must be cleared on no_room');
    assert.strictEqual(h.getCounters().stopPollingCalls, 1, 'stopPolling must be called on no_room');
    assert.deepStrictEqual(h.voiceDisconnects, ['no_room'], 'VoiceDock.disconnectLive("no_room") must be called');
    assert.strictEqual(h.getCounters().hideReactionCalls, 1, 'Reaction toolbar must be hidden on no_room');
    assert.ok(h.voiceSyncCalls.some(c => c.roomState === null), 'VoiceDock lifecycle synced with null room');
    assert.deepStrictEqual(h.shownScreens, ['lobby'], 'User on #game must be routed to lobby on no_room');

    console.log('PASS: explicit no_room on #game stops polling, hides voice/reactions, and routes to lobby');
}

async function testRealtimeBackoffResetAndAdaptiveSkipPoll() {
    const h = createHarness();
    const { context } = h;

    context.location.hash = '#game';
    const playingNoBots = makePlayingState(1);

    // 1) Initial sync opens WebSocket #0
    h.queueApi(makePlayingState(1));
    await context.checkState();
    assert.strictEqual(h.sockets.length, 1, 'Initial sync should open WebSocket');
    const ws0 = h.sockets[0];

    // 2) Socket drops -> enters backoff window (retryAt > now)
    ws0.drop();
    assert.strictEqual(context.RoomRealtime.isHealthy(), false);
    assert.strictEqual(context.RoomRealtime.skipPoll(), false);

    // Immediate sync during backoff should NOT open a new socket yet
    context.RoomRealtime.sync(makePlayingState(1));
    assert.strictEqual(h.sockets.length, 1, 'Backoff should defer immediate reconnect before resetBackoff');

    // 3) Browser fires 'online' event -> triggerRoomResumeSync resets backoff & runs checkState -> immediate WS #1!
    h.queueApi(makePlayingState(1));
    h.emitWin('online');
    await h.flushMicrotasks();
    assert.strictEqual(h.sockets.length, 2, 'online event must resetBackoff and reconnect WebSocket immediately');

    // 4) WS #1 becomes ready
    const ws1 = h.sockets[1];
    ws1.open();
    ws1.receive('ready');
    assert.strictEqual(context.RoomRealtime.isHealthy(), true, 'isHealthy must be true after ready');

    // 5) Playing WITHOUT bots: skipPoll true for < 6000ms, false at >= 6000ms
    assert.strictEqual(context.RoomRealtime.skipPoll(), true, 'Playing without bots should skip poll right after ready');
    await h.advanceTime(3000);
    assert.strictEqual(context.RoomRealtime.skipPoll(), true, 'Playing without bots should still skip 3s poll');
    await h.advanceTime(3000);
    assert.strictEqual(context.RoomRealtime.skipPoll(), false, 'Playing without bots must poll at 6s');

    // 6) Playing WITH bots: skipPoll MUST be false so bot timers never slow down
    const playingWithBot = makePlayingState(2, {
        players: [
            { id: 101, username: 'Alice', is_bot: 0 },
            { id: 901, username: 'Bot', is_bot: 1 }
        ]
    });
    context.RoomRealtime.sync(playingWithBot);
    assert.strictEqual(context.RoomRealtime.isHealthy(), true);
    assert.strictEqual(context.RoomRealtime.skipPoll(), false, 'Playing WITH bots must NOT skip polling');

    // 7) Waiting room without mixed_clients: skipPoll true up to 8000ms
    const waitingRoom = {
        ...makePlayingState(2),
        room: { ...playingNoBots.room, status: 'waiting' }
    };
    context.RoomRealtime.sync(waitingRoom);
    await h.advanceTime(5000);
    assert.strictEqual(context.RoomRealtime.skipPoll(), true, 'Waiting room should skip poll up to 8000ms');
    await h.advanceTime(3000);
    assert.strictEqual(context.RoomRealtime.skipPoll(), false, 'Waiting room must poll at 8000ms');

    // 8) Visibility hidden -> visible & Telegram activated resume sync
    h.resetCounters();
    context.document.hidden = true;
    context.document.visibilityState = 'hidden';
    h.emitDoc('visibilitychange');
    assert.strictEqual(h.getCounters().stopPollingCalls, 1, 'Hiding document stops polling');

    context.document.hidden = false;
    context.document.visibilityState = 'visible';
    h.queueApi(makePlayingState(3));
    h.emitDoc('visibilitychange');
    await h.flushMicrotasks();
    assert.strictEqual(h.getCounters().startPollingCalls >= 1, true, 'Returning visible restarts polling');
    assert.strictEqual(h.apiCalls.length, 1, 'Returning visible triggers forced checkState');

    // Focus right after visibilitychange (< 1500ms) is throttled
    h.emitWin('focus');
    await h.flushMicrotasks();
    assert.strictEqual(h.apiCalls.length, 1, 'Immediate focus after resume must be throttled');

    // After 1500ms, pageshow works
    await h.advanceTime(1500);
    h.queueApi(makePlayingState(4));
    h.emitWin('pageshow');
    await h.flushMicrotasks();
    assert.strictEqual(h.apiCalls.length, 2, 'pageshow after 1500ms triggers resume sync');

    // Telegram WebApp activated triggers resume sync
    h.queueApi(makePlayingState(5));
    h.emitTg('activated');
    await h.flushMicrotasks();
    assert.strictEqual(h.apiCalls.length, 3, 'Telegram WebApp activated triggers resume sync');

    console.log('PASS: RoomRealtime resetBackoff, adaptive skipPoll (bots vs no bots), and resume events work');
}

async function testSuspendPollingFinallyGuard() {
    const src = fs.readFileSync(path.join(ROOT, 'js/modules/game-manager.js'), 'utf8');
    const fnStart = src.indexOf('async function startGame(');
    assert.ok(fnStart !== -1, 'startGame function must exist in js/modules/game-manager.js');
    const fnSlice = src.slice(fnStart, fnStart + 1600);
    assert.ok(fnSlice.includes('finally {'), 'startGame must have a finally block');
    assert.ok(fnSlice.includes('window.__pgSuspendPolling = false;'), 'startGame finally must reset __pgSuspendPolling');
    assert.ok(fnSlice.includes('setTimeout'), 'startGame must include a safety guard timeout for __pgSuspendPolling');

    const rmSrc = fs.readFileSync(path.join(ROOT, 'js/modules/room-manager.js'), 'utf8');
    assert.ok(rmSrc.includes('suspendPollingGuardTimer'), 'room-manager setPollingSuspended must include safety guard timeout');

    console.log('PASS: __pgSuspendPolling has guaranteed finally reset and safety timeout guard');
}

(async () => {
    await testTransientNetworkAndServerErrors();
    await testExplicitNoRoomOnGameScreen();
    await testRealtimeBackoffResetAndAdaptiveSkipPoll();
    await testSuspendPollingFinallyGuard();
    console.log('ALL ROOM SYNC RESILIENCE TESTS PASSED');
})().catch((err) => {
    console.error('TEST FAILED:', err);
    process.exit(1);
});
