const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function createTmaTestEnvironment({
    initialToken = 'initial_valid_token_123',
    initData = 'query_id=AAHd&user=%7B%22id%22%3A101%2C%22first_name%22%3A%22Alex%22%7D&auth_date=1700000000&hash=mockhash',
    isTma = true,
    isMockWebApp = false,
    platform = 'ios'
} = {}) {
    const storage = new Map();
    if (initialToken) {
        storage.set('pg_token', initialToken);
    }

    const localStorage = {
        getItem: (k) => storage.has(k) ? storage.get(k) : null,
        setItem: (k, v) => storage.set(k, String(v)),
        removeItem: (k) => storage.delete(k),
        clear: () => storage.clear()
    };

    const cloudStorageData = new Map();
    if (initialToken) {
        cloudStorageData.set('pg_token', initialToken);
    }

    const eventListeners = new Map();
    const documentListeners = new Map();
    const screens = [];

    const apiCalls = [];
    let apiMockHandler = null;

    let visibilityState = 'visible';

    const window = {
        APP_BASE_PATH: '/',
        localStorage,
        addEventListener(ev, fn) {
            if (!eventListeners.has(ev)) eventListeners.set(ev, []);
            eventListeners.get(ev).push(fn);
        },
        removeEventListener(ev, fn) {
            if (eventListeners.has(ev)) {
                eventListeners.set(ev, eventListeners.get(ev).filter(f => f !== fn));
            }
        },
        document: {
            visibilityState: 'visible',
            hidden: false,
            addEventListener(ev, fn) {
                if (!documentListeners.has(ev)) documentListeners.set(ev, []);
                documentListeners.get(ev).push(fn);
            },
            removeEventListener(ev, fn) {
                if (documentListeners.has(ev)) {
                    documentListeners.set(ev, documentListeners.get(ev).filter(f => f !== fn));
                }
            },
            body: {
                classList: {
                    add() {},
                    remove() {},
                    contains: () => false
                }
            },
            getElementById: () => null,
            getElementsByTagName: () => [],
            createElement: () => ({ style: {}, setAttribute() {}, appendChild() {} }),
            querySelector: () => null,
            querySelectorAll: () => []
        },
        Telegram: isTma ? {
            WebApp: {
                initData: initData,
                initDataUnsafe: { user: { id: 101, first_name: 'Alex' } },
                platform: platform,
                isVersionAtLeast: () => true,
                CloudStorage: {
                    getItem(k, cb) {
                        const val = cloudStorageData.get(k) || null;
                        setTimeout(() => cb(null, val), 0);
                    },
                    setItem(k, v, cb) {
                        cloudStorageData.set(k, String(v));
                        setTimeout(() => cb(null, true), 0);
                    },
                    removeItem(k, cb) {
                        cloudStorageData.delete(k);
                        setTimeout(() => cb(null, true), 0);
                    }
                },
                __PGB_MOCK: isMockWebApp
            }
        } : null,
        navigator: {
            userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15',
            onLine: true
        },
        location: {
            hash: '',
            pathname: '/',
            search: '',
            replace() {},
            reload() {}
        },
        history: {
            replaceState() {}
        },
        showScreen(name) {
            screens.push(name);
        },
        isScreenActive: (name) => screens[screens.length - 1] === name,
        renderLobby: () => {},
        RoomManager: {
            pollingStarted: false,
            pollingStopped: false,
            startPolling() { this.pollingStarted = true; this.pollingStopped = false; },
            stopPolling() { this.pollingStopped = true; this.pollingStarted = false; },
            getIsLeavingProcess: () => false
        },
        stopGameBackgroundWorkExcept: () => {},
        handleReactions: () => {},
        updateReactionToolbarVisibility: () => {},
        setTimeout,
        clearTimeout,
        setInterval,
        clearInterval,
        console,
        Date
    };

    window.window = window;

    // Load modules in order
    const storageManagerCode = fs.readFileSync(path.join(__dirname, '../js/modules/storage-manager.js'), 'utf8');
    const apiManagerCode = fs.readFileSync(path.join(__dirname, '../js/modules/api-manager.js'), 'utf8');
    const authManagerCode = fs.readFileSync(path.join(__dirname, '../js/modules/auth-manager.js'), 'utf8');
    const appJsCode = fs.readFileSync(path.join(__dirname, '../js/app.js'), 'utf8');

    const context = vm.createContext(window);

    vm.runInContext(storageManagerCode, context);
    vm.runInContext(apiManagerCode, context);
    vm.runInContext(authManagerCode, context);

    // Mock apiRequest so tests can define response behaviors
    context.window.apiRequest = async (data, options = {}) => {
        apiCalls.push({ data, options });
        if (typeof apiMockHandler === 'function') {
            return apiMockHandler(data, options);
        }
        return { status: 'ok' };
    };
    context.window.APIManager.apiRequest = context.window.apiRequest;

    vm.runInContext(appJsCode, context);

    return {
        context,
        window: context.window,
        storage,
        cloudStorageData,
        screens,
        apiCalls,
        setApiHandler: (fn) => { apiMockHandler = fn; },
        triggerVisibilityChange: (newState) => {
            context.window.document.visibilityState = newState;
            context.window.document.hidden = (newState === 'hidden');
            const fns = documentListeners.get('visibilitychange') || [];
            for (const fn of fns) fn();
        }
    };
}

async function runTests() {
    console.log(">>> TMA SESSION RECOVERY & RESILIENCE TESTS <<<\n");

    // -------------------------------------------------------------
    // Test 1: Valid session works normally without triggering re-auth
    // -------------------------------------------------------------
    console.log("[*] Test 1: Valid session operates without re-auth");
    {
        const env = createTmaTestEnvironment({ initialToken: 'valid_token_1' });
        env.setApiHandler(async (data) => {
            if (data.action === 'get_state') {
                return {
                    status: 'in_room',
                    room: { id: 10, room_code: 'ROOM10', status: 'playing', game_type: 'minesweeper_br' },
                    user: { id: 101, first_name: 'Alex' }
                };
            }
            return { status: 'ok' };
        });

        const res = await env.window.checkState();
        assert.equal(res.status, 'in_room', 'checkState should return in_room');
        assert.equal(env.window.APIManager.getAuthToken(), 'valid_token_1', 'Token must remain intact');
        assert.equal(env.storage.get('pg_token'), 'valid_token_1', 'LocalStorage token unchanged');
        assert.equal(env.screens.length, 0, 'No screen transition triggered');
        const loginCalls = env.apiCalls.filter(c => c.data.action === 'login_tma');
        assert.equal(loginCalls.length, 0, 'No login_tma requests should be made');
        console.log("    -> PASS: Valid session preserved, no re-auth triggered");
    }

    // -------------------------------------------------------------
    // Test 2: Invalid token cleanly clears memory and storage
    // -------------------------------------------------------------
    console.log("[*] Test 2: clearAuthSession cleans memory, localStorage, and StorageManager");
    {
        const env = createTmaTestEnvironment({ initialToken: 'dead_token_2' });
        env.window.AuthManager.setGlobalUser({ id: 101, first_name: 'Alex' });

        env.window.AuthManager.clearAuthSession();

        assert.equal(env.window.APIManager.getAuthToken(), null, 'In-memory token in APIManager must be null');
        assert.equal(env.window.AuthManager.getAuthToken(), null, 'In-memory token in AuthManager must be null');
        assert.equal(env.window.authToken, null, 'window.authToken must be null');
        assert.equal(env.storage.has('pg_token'), false, 'LocalStorage pg_token must be removed');
        assert.equal(env.window.localStorage.getItem('pg_token'), null, 'pg_token must not be string "null"');
        assert.equal(env.cloudStorageData.has('pg_token'), false, 'CloudStorage pg_token must be removed');
        assert.equal(env.window.globalUser, null, 'window.globalUser must be null');
        console.log("    -> PASS: Memory, localStorage, and CloudStorage fully synchronized on clear");
    }

    // -------------------------------------------------------------
    // Test 3: TMA session expiration triggers silent recovery via login_tma
    // -------------------------------------------------------------
    console.log("[*] Test 3: TMA session recovery via login_tma succeeds and restores state");
    {
        const env = createTmaTestEnvironment({ initialToken: 'expired_tma_token' });
        let loginTmaCalled = false;
        let getStateCallCount = 0;

        env.setApiHandler(async (data) => {
            if (data.action === 'get_state') {
                getStateCallCount++;
                if (getStateCallCount === 1) {
                    // First call: token is expired on server
                    return { status: 'auth_error' };
                }
                // Second call (after recovery): fresh token succeeds
                return {
                    status: 'in_room',
                    room: { id: 42, room_code: 'ROOM42', status: 'waiting', game_type: 'lobby' },
                    user: { id: 101, first_name: 'Alex' }
                };
            }
            if (data.action === 'login_tma') {
                loginTmaCalled = true;
                return {
                    status: 'ok',
                    token: 'new_fresh_token_999',
                    user: { id: 101, first_name: 'Alex' }
                };
            }
            return { status: 'ok' };
        });

        const res = await env.window.checkState();

        assert.equal(loginTmaCalled, true, 'login_tma must be called during recovery');
        assert.equal(env.window.APIManager.getAuthToken(), 'new_fresh_token_999', 'APIManager should have new token');
        assert.equal(env.window.AuthManager.getAuthToken(), 'new_fresh_token_999', 'AuthManager should have new token');
        assert.equal(env.storage.get('pg_token'), 'new_fresh_token_999', 'LocalStorage should have new token');
        assert.equal(env.window.currentRoomCode, 'ROOM42', 'Room state should be restored');
        assert.equal(env.screens.includes('login'), false, 'Should NOT be redirected to login screen');
        console.log("    -> PASS: TMA session recovered silently without showing login screen");
    }

    // -------------------------------------------------------------
    // Test 4: Web browser with expired token (no TMA credentials) -> login screen
    // -------------------------------------------------------------
    console.log("[*] Test 4: Non-TMA browser session expiration navigates to login");
    {
        const env = createTmaTestEnvironment({ initialToken: 'expired_web_token', isTma: false });
        env.setApiHandler(async (data) => {
            if (data.action === 'get_state') {
                return { status: 'auth_error' };
            }
            return { status: 'ok' };
        });

        await env.window.checkState();

        assert.equal(env.window.APIManager.getAuthToken(), null, 'Token should be cleared');
        assert.equal(env.storage.has('pg_token'), false, 'LocalStorage token should be cleared');
        assert.equal(env.screens.includes('login'), true, 'Should navigate to login screen');
        assert.equal(env.window.RoomManager.pollingStopped, true, 'Polling must be stopped');
        console.log("    -> PASS: Non-TMA session safely navigated to login screen");
    }

    // -------------------------------------------------------------
    // Test 5: Temporary network error / timeout does NOT log the user out
    // -------------------------------------------------------------
    console.log("[*] Test 5: Network timeout does NOT trigger logout or recovery");
    {
        const env = createTmaTestEnvironment({ initialToken: 'token_network_test' });
        env.setApiHandler(async (data) => {
            if (data.action === 'get_state') {
                return { status: 'error', message: 'timeout', is_timeout: true };
            }
            return { status: 'ok' };
        });

        const res = await env.window.checkState();

        assert.equal(res.status, 'error', 'checkState should return error');
        assert.equal(env.window.APIManager.getAuthToken(), 'token_network_test', 'Token must NOT be cleared on timeout');
        assert.equal(env.storage.get('pg_token'), 'token_network_test', 'LocalStorage must NOT be cleared');
        assert.equal(env.screens.length, 0, 'No screen navigation on network error');
        const loginCalls = env.apiCalls.filter(c => c.data.action === 'login_tma');
        assert.equal(loginCalls.length, 0, 'No login_tma call on network timeout');
        console.log("    -> PASS: Network error preserves session and does not log out");
    }

    // -------------------------------------------------------------
    // Test 6: Concurrent polling requests trigger only 1 login_tma request
    // -------------------------------------------------------------
    console.log("[*] Test 6: Concurrent requests deduplicate recovery (no race)");
    {
        const env = createTmaTestEnvironment({ initialToken: 'expired_parallel_token' });
        let loginTmaCount = 0;
        let recovered = false;

        env.setApiHandler(async (data) => {
            if (data.action === 'get_state') {
                if (!recovered) {
                    return { status: 'auth_error' };
                }
                return { status: 'in_room', room: { id: 5, room_code: 'ROOM5', status: 'waiting', game_type: 'lobby' } };
            }
            if (data.action === 'login_tma') {
                loginTmaCount++;
                recovered = true;
                // Small delay to simulate async network
                await new Promise(r => setTimeout(r, 10));
                return {
                    status: 'ok',
                    token: 'recovered_dedup_token',
                    user: { id: 101, first_name: 'Alex' }
                };
            }
            return { status: 'ok' };
        });

        // Trigger 3 parallel recoveries
        const p1 = env.window.AuthManager.recoverSession();
        const p2 = env.window.AuthManager.recoverSession();
        const p3 = env.window.AuthManager.recoverSession();

        const [r1, r2, r3] = await Promise.all([p1, p2, p3]);

        assert.equal(loginTmaCount, 1, 'Exactly 1 login_tma request should be dispatched');
        assert.equal(r1.status, 'ok', 'Promise 1 resolved with ok');
        assert.equal(r2.status, 'ok', 'Promise 2 resolved with ok');
        assert.equal(r3.status, 'ok', 'Promise 3 resolved with ok');
        assert.equal(env.window.APIManager.getAuthToken(), 'recovered_dedup_token', 'New token saved');
        console.log("    -> PASS: Parallel recoveries cleanly deduplicated into 1 request");
    }

    // -------------------------------------------------------------
    // Test 7: Visibility change (return from background) triggers recovery if session expired
    // -------------------------------------------------------------
    console.log("[*] Test 7: App returns from background on iOS and recovers expired session");
    {
        const env = createTmaTestEnvironment({ initialToken: 'background_expired_token' });
        env.window.currentRoomCode = 'ROOM_BG';
        let recovered = false;

        env.setApiHandler(async (data) => {
            if (data.action === 'get_state') {
                if (!recovered) {
                    return { status: 'auth_error' };
                }
                return {
                    status: 'in_room',
                    room: { id: 88, room_code: 'ROOM_BG', status: 'playing', game_type: 'spyfall' },
                    user: { id: 101, first_name: 'Alex' }
                };
            }
            if (data.action === 'login_tma') {
                recovered = true;
                return {
                    status: 'ok',
                    token: 'fresh_bg_token',
                    user: { id: 101, first_name: 'Alex' }
                };
            }
            return { status: 'ok' };
        });

        // App was in background
        env.triggerVisibilityChange('hidden');
        assert.equal(env.window.RoomManager.pollingStopped, true, 'Polling must stop in background');

        // App returns to foreground
        env.triggerVisibilityChange('visible');
        assert.equal(env.window.RoomManager.pollingStarted, true, 'Polling restarted on foreground');

        // Wait for visibilitySyncPromise to complete
        await new Promise(r => setTimeout(r, 20));

        assert.equal(env.window.APIManager.getAuthToken(), 'fresh_bg_token', 'Session token updated');
        assert.equal(env.window.currentRoomCode, 'ROOM_BG', 'Room code preserved');
        assert.equal(env.screens.includes('login'), false, 'Must not be kicked to login screen');
        console.log("    -> PASS: Return from background recovered session and resumed room");
    }

    // -------------------------------------------------------------
    // Test 8: Expired TMA initData (server rejects signature) -> safe fallback to login
    // -------------------------------------------------------------
    console.log("[*] Test 8: Expired/invalid Telegram initData safely falls back to login");
    {
        const env = createTmaTestEnvironment({ initialToken: 'old_token_rejected_initdata' });
        env.setApiHandler(async (data) => {
            if (data.action === 'get_state') {
                return { status: 'auth_error' };
            }
            if (data.action === 'login_tma') {
                return { status: 'error', message: 'Invalid TMA signature' };
            }
            return { status: 'ok' };
        });

        await env.window.checkState();

        assert.equal(env.window.APIManager.getAuthToken(), null, 'Token cleared on failed recovery');
        assert.equal(env.screens.includes('login'), true, 'Must display login screen if TMA rejects initData');
        assert.equal(env.window.RoomManager.pollingStopped, true, 'Polling stopped');
        console.log("    -> PASS: Rejected TMA initData safely navigated to login");
    }

    // -------------------------------------------------------------
    // Test 9: DevLogin and manual setAuthToken work without regression
    // -------------------------------------------------------------
    console.log("[*] Test 9: DevLogin and setAuthToken maintain cross-module synchronization");
    {
        const env = createTmaTestEnvironment({ initialToken: null });
        env.window.AuthManager.setAuthToken('dev_token_test_123');

        assert.equal(env.window.APIManager.getAuthToken(), 'dev_token_test_123', 'APIManager token synced');
        assert.equal(env.window.AuthManager.getAuthToken(), 'dev_token_test_123', 'AuthManager token synced');
        assert.equal(env.window.authToken, 'dev_token_test_123', 'window.authToken synced');
        assert.equal(env.storage.get('pg_token'), 'dev_token_test_123', 'LocalStorage synced');

        env.window.APIManager.setAuthToken('dev_token_test_456');
        assert.equal(env.window.APIManager.getAuthToken(), 'dev_token_test_456', 'APIManager token updated');
        assert.equal(env.window.AuthManager.getAuthToken(), 'dev_token_test_456', 'AuthManager token updated');
        assert.equal(env.window.authToken, 'dev_token_test_456', 'window.authToken updated');
        assert.equal(env.storage.get('pg_token'), 'dev_token_test_456', 'LocalStorage updated');
        console.log("    -> PASS: DevLogin and setAuthToken maintain perfect synchronization");
    }

    // -------------------------------------------------------------
    // Test 10: Logout clears everything and resets state
    // -------------------------------------------------------------
    console.log("[*] Test 10: Logout clears token and resets user state");
    {
        const env = createTmaTestEnvironment({ initialToken: 'user_active_token', isTma: false });
        env.window.AuthManager.setGlobalUser({ id: 101, first_name: 'Alex' });

        env.window.AuthManager.logout();

        assert.equal(env.window.APIManager.getAuthToken(), null, 'APIManager token cleared');
        assert.equal(env.window.AuthManager.getAuthToken(), null, 'AuthManager token cleared');
        assert.equal(env.window.authToken, null, 'window.authToken cleared');
        assert.equal(env.storage.has('pg_token'), false, 'LocalStorage pg_token removed');
        assert.equal(env.window.globalUser, null, 'globalUser cleared');
        console.log("    -> PASS: Logout thoroughly clears in-memory and persistent state");
    }

    console.log("\n>>> ALL 10 TMA SESSION RECOVERY TESTS PASSED <<<\n");
}

runTests().catch(err => {
    console.error("Test failed with error:", err);
    process.exit(1);
});
