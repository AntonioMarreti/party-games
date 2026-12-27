'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.resolve(__dirname, '..');

function loadScriptInContext(relPath, context) {
    const code = fs.readFileSync(path.join(ROOT, relPath), 'utf8');
    vm.runInContext(code, context, { filename: relPath });
}

function createStorage() {
    const map = new Map();
    return {
        getItem: (k) => (map.has(k) ? map.get(k) : null),
        setItem: (k, v) => map.set(String(k), String(v)),
        removeItem: (k) => map.delete(k),
        clear: () => map.clear()
    };
}

// 1. SessionManager SQL date parsing (iOS Invalid Date fix)
async function testSessionDateParsing() {
    const windowObj = {
        addEventListener: () => {},
        Telegram: { WebApp: {} }
    };
    const context = vm.createContext({
        window: windowObj,
        document: { getElementById: () => null },
        console,
        Date,
        Number,
        String,
        Math
    });
    loadScriptInContext('js/modules/session-manager.js', context);
    const fmt = windowObj.SessionManager.formatRelativeDate;

    const now = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    const fiveMinAgo = new Date(now.getTime() - 5 * 60 * 1000);
    const sqlStr = `${fiveMinAgo.getFullYear()}-${pad(fiveMinAgo.getMonth() + 1)}-${pad(fiveMinAgo.getDate())} ${pad(fiveMinAgo.getHours())}:${pad(fiveMinAgo.getMinutes())}:${pad(fiveMinAgo.getSeconds())}`;

    const formattedSql = fmt(sqlStr);
    assert.strictEqual(formattedSql.includes('Invalid'), false, `SQL date must not produce Invalid Date: ${formattedSql}`);
    assert.ok(formattedSql.includes('мин. назад') || formattedSql === 'только что', `Unexpected SQL date format: ${formattedSql}`);
    assert.strictEqual(fmt('not-a-date'), '—');
    assert.strictEqual(fmt(''), '—');
    assert.strictEqual(fmt(null), '—');
}

// 2. GameManager.loadGameScript retry after network failure
async function testLoadScriptRetry() {
    const scripts = [];
    const doc = {
        querySelector: (sel) => {
            const match = sel.match(/^script\[src\^="(.+)"\]$/);
            if (!match) return null;
            const prefix = match[1];
            return scripts.find((s) => s.src.startsWith(prefix)) || null;
        },
        createElement: (tag) => {
            const el = {
                tagName: tag.toUpperCase(),
                src: '',
                async: true,
                dataset: {},
                onload: null,
                onerror: null,
                remove() {
                    const idx = scripts.indexOf(el);
                    if (idx !== -1) scripts.splice(idx, 1);
                }
            };
            return el;
        },
        head: { appendChild: () => {} },
        body: {
            appendChild: (el) => {
                scripts.push(el);
                setTimeout(() => {
                    if (attempt === 1) {
                        el.onerror(new Error('network down'));
                    } else {
                        el.onload();
                    }
                }, 0);
            }
        }
    };

    let attempt = 0;
    const windowObj = {
        appVersion: 'test',
        AVAILABLE_GAMES: [{ id: 'testgame', scripts: ['js/games/testgame.js'] }],
        addEventListener: () => {}
    };
    const context = vm.createContext({
        window: windowObj,
        document: doc,
        console,
        setTimeout,
        clearTimeout,
        Date,
        Set,
        Map,
        Promise,
        Error,
        Array,
        Object
    });
    loadScriptInContext('js/modules/game-manager.js', context);

    attempt = 1;
    let failed = false;
    try {
        await windowObj.GameManager.loadGameScript('testgame');
    } catch (e) {
        failed = true;
    }
    assert.strictEqual(failed, true, 'First load attempt must reject');
    assert.strictEqual(scripts.length, 0, 'Failed <script> must be removed from DOM');

    attempt = 2;
    await windowObj.GameManager.loadGameScript('testgame');
    assert.strictEqual(scripts.length, 1, 'Retry must append fresh <script>');
    assert.strictEqual(scripts[0].dataset.loaded, '1', 'Loaded <script> must be marked dataset.loaded = "1"');
}

// 3. apiRequest auto-recovery on auth_error (single retry, excludes login_tma/get_state)
async function testApiRequestAuthErrorRetry() {
    const storage = createStorage();
    storage.setItem('pg_token', 'old_token');

    const calls = [];
    let recoverCount = 0;

    const windowObj = {
        APP_BASE_PATH: '/',
        location: { pathname: '/', hash: '', origin: 'https://moodon.top' },
        AuthManager: {
            recoverSession: async () => {
                recoverCount++;
                windowObj.APIManager.setAuthTokenDirect('fresh_token');
                storage.setItem('pg_token', 'fresh_token');
                return { status: 'ok', recovered: true, token: 'fresh_token' };
            }
        }
    };

    const mockFetch = async (_url, opts) => {
        const action = opts.body.get('action');
        const token = opts.body.get('token');
        calls.push({ action, token });

        let payload;
        if (action === 'join_room' && token === 'old_token') {
            payload = { status: 'auth_error', message: 'expired' };
        } else if (action === 'join_room' && token === 'fresh_token') {
            payload = { status: 'ok', joined: true };
        } else if (action === 'always_auth_error') {
            payload = { status: 'auth_error' };
        } else {
            payload = { status: 'auth_error' };
        }

        return {
            ok: true,
            headers: { get: () => null },
            json: async () => payload
        };
    };

    class MockFormData {
        constructor() { this._m = new Map(); }
        append(k, v) { this._m.set(k, String(v)); }
        set(k, v) { this._m.set(k, String(v)); }
        delete(k) { this._m.delete(k); }
        has(k) { return this._m.has(k); }
        get(k) { return this._m.has(k) ? this._m.get(k) : null; }
    }

    const context = vm.createContext({
        window: windowObj,
        localStorage: storage,
        navigator: { userAgent: 'test', onLine: true },
        fetch: mockFetch,
        FormData: MockFormData,
        AbortController,
        setTimeout,
        clearTimeout,
        Date,
        Map,
        Set,
        Object,
        Array,
        String,
        Error,
        console
    });
    loadScriptInContext('js/modules/api-manager.js', context);

    const res = await windowObj.apiRequest({ action: 'join_room', code: 'ABC' });
    assert.strictEqual(res.status, 'ok');
    assert.strictEqual(res.joined, true);
    assert.strictEqual(recoverCount, 1);
    assert.deepStrictEqual(calls.map(c => c.token), ['old_token', 'fresh_token']);

    // Excluded actions must not trigger recoverSession
    await windowObj.apiRequest({ action: 'get_state' });
    await windowObj.apiRequest({ action: 'login_tma' });
    assert.strictEqual(recoverCount, 1, 'get_state and login_tma must not trigger apiRequest recovery');

    // Persistent auth_error must retry at most once (no infinite loop)
    const loopRes = await windowObj.apiRequest({ action: 'always_auth_error' });
    assert.strictEqual(loopRes.status, 'auth_error');
    assert.strictEqual(recoverCount, 2, 'Should recover once and stop after single retry');
}

// 4. checkState seq + AbortController drops stale responses & returns fresh state on recovery
async function testCheckStateSeqAndRecovery() {
    const listeners = {};
    const doc = {
        hidden: false,
        visibilityState: 'visible',
        documentElement: { dataset: {}, clientHeight: 800, style: { setProperty: () => {} } },
        body: { dataset: {} },
        getElementById: () => null,
        querySelector: () => null,
        addEventListener: (ev, fn) => { listeners[ev] = fn; }
    };
    const storage = createStorage();
    storage.setItem('pg_token', 'tok1');

    let resolvers = [];
    let apiCalls = 0;
    const shownScreens = [];

    const windowObj = {
        location: { hash: '', search: '', pathname: '/', href: 'https://moodon.top/' },
        innerHeight: 800,
        innerWidth: 400,
        addEventListener: () => {},
        showScreen: (s) => shownScreens.push(s),
        RoomManager: {
            getIsLeavingProcess: () => false,
            startPolling: () => {},
            stopPolling: () => {}
        },
        AuthManager: {
            recoverSession: async () => ({
                status: 'ok',
                recovered: true,
                token: 'tok2',
                state: { status: 'no_room', user: { id: 42 } }
            })
        },
        apiRequest: (_data, opts = {}) => {
            apiCalls++;
            return new Promise((resolve) => {
                const entry = { resolve, signal: opts.signal, call: apiCalls };
                if (opts.signal) {
                    opts.signal.addEventListener('abort', () => {
                        resolve({ status: 'aborted', is_aborted: true });
                    }, { once: true });
                }
                resolvers.push(entry);
            });
        }
    };

    const context = vm.createContext({
        window: windowObj,
        document: doc,
        localStorage: storage,
        navigator: { userAgent: 'test' },
        AbortController,
        URLSearchParams,
        setTimeout,
        clearTimeout,
        setInterval,
        clearInterval,
        Promise,
        Date,
        Array,
        Object,
        String,
        Number,
        Boolean,
        console,
        apiRequest: windowObj.apiRequest,
        showScreen: windowObj.showScreen,
        isScreenActive: () => false
    });
    loadScriptInContext('js/app.js', context);

    // Start first checkState, then abort via visibilitychange -> hidden
    const p1 = windowObj.checkState();
    assert.strictEqual(resolvers.length, 1);
    assert.strictEqual(resolvers[0].signal.aborted, false);

    doc.visibilityState = 'hidden';
    doc.hidden = true;
    listeners.visibilitychange();
    assert.strictEqual(resolvers[0].signal.aborted, true, 'Active checkState must be aborted on visibilitychange -> hidden');

    const r1 = await p1;
    assert.strictEqual(r1.status, 'aborted', 'Aborted checkState must return aborted status and not re-enter room');
    assert.strictEqual(shownScreens.length, 0, 'Stale aborted response must not change screen');

    // Recovery must return fresh get_state instead of { status: 'recovered' }
    doc.visibilityState = 'visible';
    doc.hidden = false;
    const p2 = windowObj.checkState({ force: true });
    assert.strictEqual(resolvers.length, 2);
    resolvers[1].resolve({ status: 'auth_error' });
    const r2 = await p2;
    assert.strictEqual(r2.status, 'no_room', 'checkState must return real fresh get_state after recovery');
    assert.strictEqual(r2.user.id, 42);
}

(async () => {
    await testSessionDateParsing();
    await testLoadScriptRetry();
    await testApiRequestAuthErrorRetry();
    await testCheckStateSeqAndRecovery();
    console.log('PASS: wave_b2_client_lifecycle_test.js (4/4)');
})().catch((err) => {
    console.error('FAIL:', err);
    process.exit(1);
});
