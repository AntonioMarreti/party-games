const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function createSpyfallClientEnvironment({ serverTimeOffset = 0, initialNow = 1700000000000 } = {}) {
    let currentTimeMs = initialNow;
    const intervals = new Map();
    let nextIntervalId = 1;
    const apiCalls = [];
    let checkStateCalls = 0;

    let apiResponse = { status: 'ok' };

    const nodes = new Map();
    nodes.set('spyGuessModal', { style: {} });
    const makeNode = (id = '') => {
        const node = {
            id,
            innerText: '',
            className: '',
            classList: {
                classes: new Set(),
                add(c) { this.classes.add(c); },
                remove(c) { this.classes.delete(c); },
                contains(c) { return this.classes.has(c); },
                toggle(c) { this.classes.has(c) ? this.classes.delete(c) : this.classes.add(c); }
            },
            style: {},
            dataset: {},
            querySelectorAll: () => [],
            querySelector: () => null
        };
        Object.defineProperty(node, 'innerHTML', {
            get() { return this._innerHTML || ''; },
            set(value) {
                this._innerHTML = value;
                for (const [, elId] of String(value).matchAll(/\bid="([^"]+)"/g)) {
                    if (!nodes.has(elId)) nodes.set(elId, makeNode(elId));
                }
            }
        });
        return node;
    };

    const container = {
        id: 'game-area',
        innerHTML: '',
        appendChild(n) { if (n.id) nodes.set(n.id, n); }
    };

    const window = {
        location: { href: 'https://example.test/' },
        APIManager: {
            getServerTimeOffset: () => serverTimeOffset
        },
        apiRequest: async (params) => {
            apiCalls.push({ ...params, timestamp: currentTimeMs });
            return typeof apiResponse === 'function' ? apiResponse(params) : apiResponse;
        },
        checkState: () => { checkStateCalls++; },
        safeHTML: v => String(v ?? ''),
        lastSpyfallResponse: null
    };

    const document = {
        getElementById(id) {
            if (id === 'game-area') return container;
            return nodes.get(id) || null;
        },
        createElement(tag) {
            const node = makeNode();
            return node;
        }
    };

    const mockDate = {
        now() { return currentTimeMs; }
    };

    const mockSetInterval = (fn, ms) => {
        const id = nextIntervalId++;
        intervals.set(id, { fn, ms });
        return id;
    };

    const mockClearInterval = (id) => {
        intervals.delete(id);
    };

    const context = vm.createContext({
        window,
        document,
        console,
        Date: { now: () => currentTimeMs },
        setInterval: mockSetInterval,
        clearInterval: mockClearInterval,
        setTimeout,
        clearTimeout
    });
    context.window = context;
    Object.assign(context, window);

    const code = fs.readFileSync(path.join(__dirname, '..', 'js/games/spyfall/ui.js'), 'utf8');
    vm.runInContext(code, context, { filename: 'ui.js' });

    return {
        context,
        nodes,
        intervals,
        apiCalls,
        getCheckStateCalls: () => checkStateCalls,
        setApiResponse: (resp) => { apiResponse = resp; },
        advanceTimeMs: (ms) => {
            currentTimeMs += ms;
            // Execute any active intervals
            for (const item of Array.from(intervals.values())) {
                item.fn();
            }
        },
        setTimeMs: (ms) => { currentTimeMs = ms; },
        getTimeMs: () => currentTimeMs,
        render(state, isHost = true) {
            context.render_spyfall({
                room: { game_state: JSON.stringify(state) },
                user: { id: 1 },
                is_host: isHost,
                players: [
                    { id: 1, first_name: 'Host' },
                    { id: 2, first_name: 'Player 2' },
                    { id: 3, first_name: 'Player 3' }
                ]
            });
        }
    };
}

async function run() {
    console.log('Starting Spyfall Client Timer and Clock Skew Tests...\n');

    // --- TEST 1: Normal clocks (offset = 0) countdown and finish ---
    {
        const baseServerNow = 1700000000;
        const env = createSpyfallClientEnvironment({ serverTimeOffset: 0, initialNow: baseServerNow * 1000 });
        const endTime = baseServerNow + 60; // 60 seconds round remaining

        env.render({
            phase: 'playing',
            end_time: endTime,
            location: 'Кафе',
            spy_id: 2,
            roles: { '1': 'Официант', '2': 'Шпион', '3': 'Посетитель' },
            active_pair: { asker: '1', answerer: '2' }
        }, true);

        const timerEl = env.nodes.get('spyfall-timer');
        assert.ok(timerEl, 'Test 1: spyfall-timer must exist');
        assert.equal(timerEl.innerText, '01:00', 'Test 1: initial timer display 01:00');
        assert.equal(env.apiCalls.length, 0, 'Test 1: no api call while running');
        assert.equal(env.intervals.size, 1, 'Test 1: interval is active');

        // Advance 30 seconds
        env.advanceTimeMs(30 * 1000);
        assert.equal(timerEl.innerText, '00:30', 'Test 1: displays 00:30 after 30s');
        assert.equal(env.apiCalls.length, 0, 'Test 1: still no api call');

        // Advance 30 more seconds -> hits expiration
        env.advanceTimeMs(30 * 1000);
        assert.equal(timerEl.innerText, '00:00', 'Test 1: displays 00:00 at expiration');
        assert.ok(timerEl.classList.contains('danger'), 'Test 1: danger class applied');
        assert.equal(env.apiCalls.length, 1, 'Test 1: end_time api call dispatched');
        assert.equal(env.apiCalls[0].type, 'end_time');

        // Let the promise resolve
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(env.getCheckStateCalls(), 1, 'Test 1: checkState called after successful completion');
        assert.equal(env.intervals.size, 0, 'Test 1: timer interval cleaned up after ok response');
        console.log('[PASS] Test 1: Normal clock countdown cleanly finishes and stops');
    }

    // --- TEST 2: Client clock ahead of server by 15 seconds ---
    {
        const trueServerNow = 1700000000;
        const clientAheadMs = 15 * 1000; // Local device is 15s in future
        const offsetMs = -clientAheadMs; // Server is 15s behind local
        const localNow = (trueServerNow * 1000) + clientAheadMs;

        const env = createSpyfallClientEnvironment({ serverTimeOffset: offsetMs, initialNow: localNow });
        const endTime = trueServerNow + 60; // 60 true seconds remaining on server

        env.render({
            phase: 'playing',
            end_time: endTime,
            location: 'Кафе',
            spy_id: 2,
            roles: { '1': 'Официант', '2': 'Шпион', '3': 'Посетитель' },
            active_pair: { asker: '1', answerer: '2' }
        }, true);

        const timerEl = env.nodes.get('spyfall-timer');
        // Without offset, client would see 45s remaining (60 - 15).
        // With offset, client MUST see full 60s remaining!
        assert.equal(timerEl.innerText, '01:00', 'Test 2: Timer accurately uses offset to show 01:00 despite device clock being ahead');

        // Advance 45s: on device clock, time has reached endTime, but true server time still has 15s left!
        env.advanceTimeMs(45 * 1000);
        assert.equal(timerEl.innerText, '00:15', 'Test 2: Accurately displays 00:15; has not prematurely triggered');
        assert.equal(env.apiCalls.length, 0, 'Test 2: No premature end_time sent');

        // Advance remaining 15s -> now true server deadline is reached
        env.advanceTimeMs(15 * 1000);
        assert.equal(timerEl.innerText, '00:00', 'Test 2: Reaches 00:00 in lockstep with server');
        assert.equal(env.apiCalls.length, 1, 'Test 2: end_time sent exactly when server deadline expires');
        console.log('[PASS] Test 2: Fast client clock is correctly offset and does not finish prematurely');
    }

    // --- TEST 3: Client clock behind server by 20 seconds ---
    {
        const trueServerNow = 1700000000;
        const clientBehindMs = 20 * 1000; // Local device is 20s in past
        const offsetMs = +clientBehindMs; // Server is 20s ahead of local
        const localNow = (trueServerNow * 1000) - clientBehindMs;

        const env = createSpyfallClientEnvironment({ serverTimeOffset: offsetMs, initialNow: localNow });
        const endTime = trueServerNow + 40; // 40 true seconds remaining

        env.render({
            phase: 'playing',
            end_time: endTime,
            location: 'Кафе',
            spy_id: 2,
            roles: { '1': 'Официант', '2': 'Шпион', '3': 'Посетитель' },
            active_pair: { asker: '1', answerer: '2' }
        }, true);

        const timerEl = env.nodes.get('spyfall-timer');
        assert.equal(timerEl.innerText, '00:40', 'Test 3: Shows 00:40 correctly compensating for slow device clock');

        // Advance 40 seconds
        env.advanceTimeMs(40 * 1000);
        assert.equal(timerEl.innerText, '00:00', 'Test 3: Hits 00:00 right on time');
        assert.equal(env.apiCalls.length, 1, 'Test 3: end_time sent on schedule');
        console.log('[PASS] Test 3: Slow client clock is correctly offset and finishes on schedule');
    }

    // --- TEST 4: Early rejection handling and throttled retry ---
    {
        const baseServerNow = 1700000000;
        const env = createSpyfallClientEnvironment({ serverTimeOffset: 0, initialNow: baseServerNow * 1000 });
        const endTime = baseServerNow + 2;

        let attemptCount = 0;
        env.setApiResponse((params) => {
            attemptCount++;
            if (attemptCount === 1) {
                // First attempt rejected by server (e.g. slight 0.5s jitter)
                return { status: 'error', message: 'Время раунда ещё не истекло' };
            }
            // Second attempt succeeds
            return { status: 'ok' };
        });

        env.render({
            phase: 'playing',
            end_time: endTime,
            location: 'Кафе',
            spy_id: 2,
            roles: { '1': 'Официант', '2': 'Шпион', '3': 'Посетитель' },
            active_pair: { asker: '1', answerer: '2' }
        }, true);

        // Advance 2 seconds to expiration
        env.advanceTimeMs(2 * 1000);
        assert.equal(attemptCount, 1, 'Test 4: First attempt fired at expiration');
        await new Promise(resolve => setImmediate(resolve));

        // After error, interval MUST still be running to allow retry!
        assert.equal(env.intervals.size, 1, 'Test 4: Interval persists after rejected attempt');

        // Advance only 200ms: throttler (>= 1000ms) should prevent immediate spam
        env.advanceTimeMs(200);
        assert.equal(attemptCount, 1, 'Test 4: Throttled, no rapid spam under 1s');

        // Advance another 900ms (total > 1000ms elapsed since last attempt)
        env.advanceTimeMs(900);
        assert.equal(attemptCount, 2, 'Test 4: Second attempt fired after 1s throttle interval');

        await new Promise(resolve => setImmediate(resolve));
        assert.equal(env.getCheckStateCalls(), 1, 'Test 4: checkState called after second attempt succeeds');
        assert.equal(env.intervals.size, 0, 'Test 4: Interval cleanly cleared once ok');
        console.log('[PASS] Test 4: Rejection is throttled without spam and recovers smoothly on next tick');
    }

    // --- TEST 5: Non-host does not dispatch end_time ---
    {
        const baseServerNow = 1700000000;
        const env = createSpyfallClientEnvironment({ serverTimeOffset: 0, initialNow: baseServerNow * 1000 });
        const endTime = baseServerNow + 5;

        // Render as non-host (isHost = false)
        env.render({
            phase: 'playing',
            end_time: endTime,
            location: 'Кафе',
            spy_id: 2,
            roles: { '1': 'Официант', '2': 'Шпион', '3': 'Посетитель' },
            active_pair: { asker: '1', answerer: '2' }
        }, false);

        env.advanceTimeMs(5 * 1000);
        const timerEl = env.nodes.get('spyfall-timer');
        assert.equal(timerEl.innerText, '00:00');
        assert.ok(timerEl.classList.contains('danger'));
        assert.equal(env.apiCalls.length, 0, 'Test 5: Guest client does not dispatch end_time');
        console.log('[PASS] Test 5: Guest client observes timer expiration without dispatching end_time');
    }

    // --- TEST 6: Phase transition to results or setup stops timer ---
    {
        const baseServerNow = 1700000000;
        const env = createSpyfallClientEnvironment({ serverTimeOffset: 0, initialNow: baseServerNow * 1000 });
        const endTime = baseServerNow + 60;

        env.render({
            phase: 'playing',
            end_time: endTime,
            location: 'Кафе',
            spy_id: 2,
            roles: { '1': 'Официант', '2': 'Шпион', '3': 'Посетитель' },
            active_pair: { asker: '1', answerer: '2' }
        }, true);

        assert.equal(env.intervals.size, 1, 'Test 6: Timer active in playing phase');

        // Transition to results phase
        env.render({
            phase: 'results',
            winner: 'spy',
            location: 'Кафе',
            spy_id: 2
        }, true);

        assert.equal(env.intervals.size, 0, 'Test 6: Timer stopped on results transition');

        // Transition to setup phase
        env.render({
            phase: 'setup',
            available_packs: [],
            selected_packs: ['base'],
            time_limit: 8
        }, true);

        assert.equal(env.intervals.size, 0, 'Test 6: Timer stopped in setup phase');
        console.log('[PASS] Test 6: Phase transition cleanly disarms timer');
    }

    console.log('\nAll 6 Spyfall client timer clock skew tests PASSED successfully!\n');
}

run().catch(err => {
    console.error(err);
    process.exit(1);
});
