const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const ROOT = path.resolve(__dirname, '..');
const LOGIC_SRC = fs.readFileSync(path.join(ROOT, 'js/games/backgammon/logic.js'), 'utf8');
const UI_SRC = fs.readFileSync(path.join(ROOT, 'js/games/backgammon/ui.js'), 'utf8');

function createMockDOM(timeline, events, clientLabel) {
    let activeAnimations = 0;

    function parsePointsHtml(node) {
        node.children = [];
        const html = String(node._innerHTML || '');
        const tokenRe = /<(div|span|button|i|b|label|input)([^>]*)>|<\/(div|span|button|i|b|label)>/gi;
        const stack = [node];
        let m;
        while ((m = tokenRe.exec(html)) !== null) {
            if (m[3]) {
                if (stack.length > 1) stack.pop();
                continue;
            }
            const tag = m[1].toLowerCase();
            const attrsStr = m[2] || '';
            const selfClosing = tag === 'input' || /\s*\/\s*$/.test(attrsStr);
            const el = createEl(tag);
            const attrRe = /([a-zA-Z0-9_-]+)(?:="([^"]*)")?/g;
            let am;
            while ((am = attrRe.exec(attrsStr)) !== null) {
                const k = am[1];
                const v = am[2] !== undefined ? am[2] : '';
                if (k === 'class') el.className = v;
                else if (k === 'id') el.id = v;
                else el.attributes[k] = v;
                if (k.startsWith('data-')) {
                    const camel = k.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                    el.dataset[camel] = v;
                }
            }
            stack[stack.length - 1].children.push(el);
            el.parentNode = stack[stack.length - 1];
            if (!selfClosing) stack.push(el);
        }
    }

    function createEl(tag) {
        const classes = new Set();
        const el = {
            tagName: String(tag || 'div').toUpperCase(),
            id: '',
            children: [],
            parentNode: null,
            dataset: {},
            style: {},
            attributes: {},
            _innerHTML: '',
            textContent: '',
            classList: {
                add(c) { if (c) classes.add(c); },
                remove(c) { classes.delete(c); },
                contains(c) { return classes.has(c); },
                toggle(c, f) {
                    if (f === undefined) {
                        if (classes.has(c)) classes.delete(c);
                        else classes.add(c);
                    } else if (f) classes.add(c);
                    else classes.delete(c);
                }
            },
            get className() { return Array.from(classes).join(' '); },
            set className(val) {
                classes.clear();
                if (val) String(val).split(/\s+/).filter(Boolean).forEach(c => classes.add(c));
            },
            get innerHTML() { return this._innerHTML; },
            set innerHTML(val) {
                this._innerHTML = String(val || '');
                parsePointsHtml(this);
            },
            getAttribute(name) {
                if (name === 'id') return this.id || null;
                if (name === 'class') return this.className || null;
                return Object.prototype.hasOwnProperty.call(this.attributes, name) ? this.attributes[name] : null;
            },
            setAttribute(name, val) {
                this.attributes[name] = String(val);
            },
            appendChild(child) {
                child.parentNode = this;
                this.children.push(child);
                return child;
            },
            remove() {
                if (this.parentNode && Array.isArray(this.parentNode.children)) {
                    const idx = this.parentNode.children.indexOf(this);
                    if (idx !== -1) this.parentNode.children.splice(idx, 1);
                }
                this.parentNode = null;
            },
            addEventListener() {},
            closest() { return null; },
            getBoundingClientRect() {
                const pt = this.attributes['data-bg-point'];
                if (pt !== undefined && pt !== 'off') {
                    const idx = Number(pt);
                    const row = idx >= 12 ? 0 : 1;
                    const col = idx >= 12 ? (idx - 12) : (11 - idx);
                    return { left: 20 + col * 28, top: 20 + row * 140, width: 26, height: 110 };
                }
                if (this.classList.contains('bg-tray-slot') || pt === 'off') {
                    const trayColor = this.attributes['data-bg-tray-color'] || 'white';
                    return { left: 370, top: trayColor === 'black' ? 40 : 170, width: 32, height: 120 };
                }
                if (this.classList.contains('bg-board')) {
                    return { left: 0, top: 0, width: 360, height: 300 };
                }
                if (this.classList.contains('bg-checker') || this.classList.contains('bg-tray-disc')) {
                    const pRect = this.parentNode?.parentNode?.getBoundingClientRect?.() || { left: 20, top: 20 };
                    return { left: pRect.left + 2, top: pRect.top + 8, width: 22, height: 22 };
                }
                return { left: 0, top: 0, width: 360, height: 300 };
            },
            animate(keyframes, opts) {
                const duration = Number(opts?.duration || 210);
                const startedAt = timeline.now;
                const overlapping = activeAnimations > 0;
                activeAnimations += 1;
                const animObj = {
                    onfinish: null,
                    oncancel: null,
                    cancel() {
                        activeAnimations = Math.max(0, activeAnimations - 1);
                        if (typeof this.oncancel === 'function') this.oncancel();
                    }
                };
                events.push({
                    client: clientLabel,
                    type: 'checker_anim',
                    from: this.dataset?.from ?? null,
                    to: this.dataset?.to ?? null,
                    duration,
                    startedAt,
                    overlapping
                });
                timeline.setTimeout(() => {
                    activeAnimations = Math.max(0, activeAnimations - 1);
                    events[events.length - 1].endedAt = timeline.now;
                    if (typeof animObj.onfinish === 'function') animObj.onfinish();
                }, duration);
                return animObj;
            },
            querySelectorAll(selector) {
                const parts = selector.trim().split(/\s+/);
                function matchesSimple(node, sel) {
                    if (!node || !node.tagName) return false;
                    let rest = sel;
                    const attrMatches = [];
                    rest = rest.replace(/\[([^\]=]+)="([^"]*)"\]/g, (_, k, v) => {
                        attrMatches.push([k, v]);
                        return '';
                    });
                    if (rest.startsWith('#')) {
                        if (node.id !== rest.slice(1)) return false;
                    } else if (rest.startsWith('.')) {
                        const clsList = rest.slice(1).split('.').filter(Boolean);
                        for (const c of clsList) {
                            if (!node.classList.contains(c)) return false;
                        }
                    } else if (rest) {
                        if (node.tagName.toLowerCase() !== rest.toLowerCase()) return false;
                    }
                    for (const [k, v] of attrMatches) {
                        if (node.getAttribute(k) !== v) return false;
                    }
                    return true;
                }
                function collect(node, selIdx, out) {
                    if (!node || !node.children) return;
                    for (const c of node.children) {
                        if (matchesSimple(c, parts[selIdx])) {
                            if (selIdx === parts.length - 1) out.push(c);
                            else collect(c, selIdx + 1, out);
                        }
                        collect(c, selIdx, out);
                    }
                }
                const out = [];
                collect(this, 0, out);
                return out;
            },
            querySelector(selector) {
                const sub = selector.split(',')[0].trim();
                const isLastChild = sub.endsWith(':last-child');
                const clean = isLastChild ? sub.slice(0, -11) : sub;
                const list = this.querySelectorAll(clean);
                if (list.length === 0) return null;
                return isLastChild ? list[list.length - 1] : list[0];
            }
        };
        return el;
    }

    const gameArea = createEl('div');
    gameArea.id = 'game-area';
    const body = createEl('body');

    const document = {
        body,
        head: createEl('head'),
        createElement: (tag) => createEl(tag),
        getElementById(id) {
            if (id === 'game-area') return gameArea;
            function find(node) {
                if (!node) return null;
                if (node.id === id) return node;
                for (const c of (node.children || [])) {
                    const hit = find(c);
                    if (hit) return hit;
                }
                return null;
            }
            return find(gameArea);
        },
        querySelector(sel) {
            return gameArea.querySelector(sel);
        }
    };

    return { document, gameArea, getActiveAnimations: () => activeAnimations };
}

function createFakeTimeline() {
    let now = 10000;
    let nextId = 1;
    const tasks = [];
    return {
        get now() { return now; },
        setTimeout(fn, delay = 0) {
            const id = nextId++;
            tasks.push({ id, at: now + Math.max(0, Number(delay || 0)), fn });
            return id;
        },
        clearTimeout(id) {
            const idx = tasks.findIndex(t => t.id === id);
            if (idx !== -1) tasks.splice(idx, 1);
        },
        async stepMs(ms) {
            const target = now + ms;
            while (true) {
                tasks.sort((a, b) => a.at - b.at || a.id - b.id);
                const next = tasks[0];
                if (!next || next.at > target) break;
                tasks.shift();
                now = next.at;
                next.fn();
                await Promise.resolve();
                await Promise.resolve();
            }
            now = target;
        },
        async drain(maxSteps = 300) {
            for (let i = 0; i < 6; i++) await Promise.resolve();
            let count = 0;
            while (tasks.length > 0 && count < maxSteps) {
                tasks.sort((a, b) => a.at - b.at || a.id - b.id);
                const next = tasks.shift();
                now = next.at;
                next.fn();
                for (let i = 0; i < 6; i++) await Promise.resolve();
                count++;
            }
        }
    };
}

function createClient({ color, userId, storageMap, timeline, events, apiHandler }) {
    const { document, gameArea, getActiveAnimations } = createMockDOM(timeline, events, color);
    const storage = storageMap || new Map();

    const FakeDate = class extends Date {
        constructor(...args) {
            if (args.length === 0) super(timeline.now);
            else super(...args);
        }
        static now() { return timeline.now; }
    };

    const win = {
        innerWidth: 390,
        innerHeight: 844,
        Date: FakeDate,
        localStorage: {
            getItem: (k) => (storage.has(k) ? storage.get(k) : null),
            setItem: (k, v) => storage.set(k, String(v))
        },
        matchMedia: () => ({ matches: false }),
        addEventListener: () => {},
        CANNON: {},
        BackgammonDice3D: class MockDice3D {
            constructor() { this.canvas = null; }
            isReady() { return true; }
            attachTo() {}
            setContextLostCallback() {}
            renderSettled() { return true; }
            clear() {}
            dispose() {}
            startRoll(opts) {
                let resolveFn;
                const startedAt = timeline.now;
                const finished = new Promise(r => { resolveFn = r; });
                events.push({ client: color, type: 'dice_anim_start', mode: opts.mode, startedAt });
                return {
                    resolve: (vals) => {
                        timeline.setTimeout(() => {
                            events.push({ client: color, type: 'dice_anim_end', mode: opts.mode, vals, endedAt: timeline.now });
                            resolveFn();
                        }, 180);
                    },
                    cancel: () => { resolveFn(); },
                    finished
                };
            }
        },
        apiRequest: apiHandler,
        setTimeout: timeline.setTimeout.bind(timeline),
        clearTimeout: timeline.clearTimeout.bind(timeline),
        document,
        console,
        Math,
        Array,
        Object,
        Number,
        String,
        Boolean,
        JSON,
        Promise,
        Set,
        Map,
        Error,
        RegExp
    };
    win.window = win;

    const ctx = vm.createContext(win);
    vm.runInContext(LOGIC_SRC, ctx);
    vm.runInContext(UI_SRC, ctx);

    return { win, gameArea, storage, getActiveAnimations };
}

function makeBoard(entries) {
    const board = Array(24).fill(null);
    for (const [idx, player, count] of entries) {
        board[idx] = { player, count };
    }
    return board;
}

function makeRoomRes(userId, state) {
    return {
        status: 'in_room',
        is_host: userId === 101 ? 1 : 0,
        user: { id: userId, first_name: userId === 101 ? 'White' : 'Black' },
        room: {
            room_code: 'AUTO01',
            game_type: 'backgammon_game',
            status: 'playing',
            players: [
                { id: 101, first_name: 'White' },
                { id: 202, first_name: 'Black' }
            ],
            game_state: JSON.parse(JSON.stringify(state))
        }
    };
}

async function runTests() {
    // 1 & 2. Single and Multi-checker Auto Bear-Off (smooth animations, sequential, 0 overlap, opponent animates)
    {
        const timeline = createFakeTimeline();
        const events = [];
        const whiteStorage = new Map([['bg_auto_bearoff_v1', '1'], ['bg_auto_roll_v1', '0']]);
        const blackStorage = new Map([['bg_auto_bearoff_v1', '0'], ['bg_auto_roll_v1', '0']]);

        // White has 1 checker on point 0 (home) and 14 already borne off
        let serverState = {
            matchId: 'm_bear_1',
            board: makeBoard([[0, 'white', 1], [12, 'black', 2]]),
            turn: 'white',
            dice: [3, 5],
            movesLeft: [3, 5],
            status: 'playing',
            whiteOff: 14,
            blackOff: 13,
            headMoved: 0,
            isFirstTurn: { white: false, black: false },
            winner: null,
            version: 10,
            rollId: 5,
            startRollId: 2,
            lastRollBy: 'white',
            lastStartRollBy: 'white',
            startingRolls: { white: 6, black: 2 },
            readyToStart: { white: true, black: true },
            lastMove: null,
            turnMoves: []
        };

        const white = createClient({
            color: 'white',
            userId: 101,
            storageMap: whiteStorage,
            timeline,
            events,
            apiHandler: async (payload) => {
                if (payload.type === 'commit_turn') {
                    const steps = JSON.parse(payload.steps);
                    assert.strictEqual(steps.length, 1);
                    serverState = {
                        ...serverState,
                        board: makeBoard([[12, 'black', 2]]),
                        dice: [],
                        movesLeft: [],
                        status: 'finished',
                        winner: 'white',
                        whiteOff: 15,
                        version: 11,
                        lastMove: {
                            player: 'white',
                            from: steps[0].from,
                            to: 'off',
                            steps: [{ from: steps[0].from, to: 'off', dice: [3] }],
                            version: 11
                        }
                    };
                    return { status: 'ok', state: serverState };
                }
                return { status: 'error' };
            }
        });
        const black = createClient({
            color: 'black',
            userId: 202,
            storageMap: blackStorage,
            timeline,
            events,
            apiHandler: async () => ({ status: 'ok', state: serverState })
        });

        white.win.render_backgammon(makeRoomRes(101, serverState));
        black.win.render_backgammon(makeRoomRes(202, serverState));

        const bearOffPromise = white.win.bgTryAutoBearOff();
        await timeline.drain();
        const didBearOff = await bearOffPromise;
        assert.strictEqual(didBearOff, true, 'Scenario 1: single auto-bear-off should execute');

        const whiteAnims = events.filter(e => e.client === 'white' && e.type === 'checker_anim');
        assert.strictEqual(whiteAnims.length, 1, 'Scenario 1: white should see 1 smooth checker flight');
        assert.strictEqual(whiteAnims[0].to, 'off');
        assert.strictEqual(white.win._bgEngine.whiteOff, 15, 'Scenario 1: authoritative whiteOff=15');

        black.win.render_backgammon(makeRoomRes(202, serverState));
        await timeline.drain();
        const blackAnims = events.filter(e => e.client === 'black' && e.type === 'checker_anim');
        assert.strictEqual(blackAnims.length, 1, 'Scenario 1: opponent should see 1 animation');
    }

    // Scenario 2: Multi-checker auto-bear-off (sequential, 0 overlaps)
    {
        const timeline = createFakeTimeline();
        const events = [];
        const whiteStorage = new Map([['bg_auto_bearoff_v1', '1'], ['bg_auto_roll_v1', '0']]);
        let serverState = {
            matchId: 'm_bear_2',
            board: makeBoard([[0, 'white', 2], [2, 'white', 1], [12, 'black', 2]]),
            turn: 'white',
            dice: [1, 3],
            movesLeft: [1, 3],
            status: 'playing',
            whiteOff: 12,
            blackOff: 13,
            headMoved: 0,
            isFirstTurn: { white: false, black: false },
            winner: null,
            version: 10,
            rollId: 5,
            startRollId: 2,
            lastRollBy: 'white',
            lastStartRollBy: 'white',
            startingRolls: { white: 6, black: 2 },
            readyToStart: { white: true, black: true },
            lastMove: null,
            turnMoves: []
        };

        const white = createClient({
            color: 'white',
            userId: 101,
            storageMap: whiteStorage,
            timeline,
            events,
            apiHandler: async (payload) => {
                if (payload.type === 'commit_turn') {
                    const steps = JSON.parse(payload.steps);
                    assert.strictEqual(steps.length, 2, 'Scenario 2: should bear off 2 checkers');
                    serverState = {
                        ...serverState,
                        board: makeBoard([[0, 'white', 1], [12, 'black', 2]]),
                        turn: 'black',
                        dice: [],
                        movesLeft: [],
                        whiteOff: 14,
                        version: 11,
                        lastMove: {
                            player: 'white',
                            from: steps[0].from,
                            to: 'off',
                            steps: steps.map((s, idx) => ({ from: s.from, to: s.to, dice: [idx === 0 ? 3 : 1] })),
                            version: 11
                        }
                    };
                    return { status: 'ok', state: serverState };
                }
                return { status: 'error' };
            }
        });

        white.win.render_backgammon(makeRoomRes(101, serverState));
        const okPromise = white.win.bgTryAutoBearOff();
        await timeline.drain();
        const ok = await okPromise;
        assert.strictEqual(ok, true);

        const anims = events.filter(e => e.client === 'white' && e.type === 'checker_anim');
        assert.strictEqual(anims.length, 2, 'Scenario 2: 2 sequential checker animations');
        assert.strictEqual(anims.some(a => a.overlapping), false, 'Scenario 2: 0 overlaps');
        assert(anims[1].startedAt > anims[0].endedAt, 'Scenario 2: second animation starts after first + pause');
        assert.strictEqual(white.win._bgEngine.whiteOff, 14);
    }

    // Scenario 3: Manual move & manual bear-off stay instant (0 flying animations)
    {
        const timeline = createFakeTimeline();
        const events = [];
        const whiteStorage = new Map([['bg_auto_bearoff_v1', '0'], ['bg_auto_roll_v1', '0']]);
        let serverState = {
            matchId: 'm_manual_3',
            board: makeBoard([[0, 'white', 1], [2, 'white', 1], [12, 'black', 2]]),
            turn: 'white',
            dice: [3, 1],
            movesLeft: [3, 1],
            status: 'playing',
            whiteOff: 13,
            blackOff: 13,
            headMoved: 0,
            isFirstTurn: { white: false, black: false },
            winner: null,
            version: 10,
            rollId: 5,
            startRollId: 2,
            lastRollBy: 'white',
            lastStartRollBy: 'white',
            startingRolls: { white: 6, black: 2 },
            readyToStart: { white: true, black: true },
            lastMove: null,
            turnMoves: []
        };

        const white = createClient({
            color: 'white',
            userId: 101,
            storageMap: whiteStorage,
            timeline,
            events,
            apiHandler: async (payload) => {
                if (payload.type === 'commit_turn') {
                    serverState = {
                        ...serverState,
                        board: makeBoard([[12, 'black', 2]]),
                        dice: [],
                        movesLeft: [],
                        status: 'finished',
                        winner: 'white',
                        whiteOff: 15,
                        version: 11,
                        lastMove: { player: 'white', from: 0, to: 'off', steps: [], version: 11 }
                    };
                    return { status: 'ok', state: serverState };
                }
                return { status: 'ok' };
            }
        });

        white.win.render_backgammon(makeRoomRes(101, serverState));
        await white.win.bgExecuteMove(2, 'off');
        await white.win.bgExecuteMove(0, 'off');
        await timeline.drain();
        const anims = events.filter(e => e.client === 'white' && e.type === 'checker_anim');
        assert.strictEqual(anims.length, 0, 'Scenario 3: manual moves & manual bear-offs must stay instant');
    }

    // Scenario 4: Auto-roll after page reload at start of own turn
    {
        const timeline = createFakeTimeline();
        const events = [];
        const whiteStorage = new Map([['bg_auto_roll_v1', '1'], ['bg_auto_bearoff_v1', '0']]);
        let rollCalls = 0;
        let serverState = {
            matchId: 'm_reload_4',
            board: makeBoard([[23, 'white', 15], [11, 'black', 15]]),
            turn: 'white',
            dice: [],
            movesLeft: [],
            status: 'playing',
            whiteOff: 0,
            blackOff: 0,
            headMoved: 0,
            isFirstTurn: { white: true, black: true },
            winner: null,
            version: 4,
            rollId: 2,
            startRollId: 2,
            lastRollBy: 'black',
            lastStartRollBy: 'white',
            startingRolls: { white: 5, black: 2 },
            readyToStart: { white: true, black: true },
            lastMove: null,
            turnMoves: []
        };

        const reloadedWhite = createClient({
            color: 'white',
            userId: 101,
            storageMap: whiteStorage,
            timeline,
            events,
            apiHandler: async (payload) => {
                if (payload.type === 'roll_dice') {
                    rollCalls++;
                    serverState = {
                        ...serverState,
                        dice: [4, 2],
                        movesLeft: [4, 2],
                        version: 5,
                        rollId: 3,
                        lastRollBy: 'white'
                    };
                    return { status: 'ok', state: serverState };
                }
                return { status: 'ok', state: serverState };
            }
        });

        assert.strictEqual(reloadedWhite.win._bgAutoRoll, true, 'Scenario 4: _bgAutoRoll restored from localStorage');
        reloadedWhite.win.render_backgammon(makeRoomRes(101, serverState));
        await timeline.drain();
        assert.strictEqual(rollCalls, 1, 'Scenario 4: auto-roll fires once after reload on own turn');
    }

    // Scenario 5 & 9: Reload during opponent turn -> opponent finishes turn + poll arrives during animation (_bgDeferredRes) -> auto-roll fires after animation finishes
    {
        const timeline = createFakeTimeline();
        const events = [];
        const whiteStorage = new Map([['bg_auto_roll_v1', '1'], ['bg_auto_bearoff_v1', '0']]);
        let rollCalls = 0;

        const oppTurnState = {
            matchId: 'm_reload_5',
            board: makeBoard([[23, 'white', 15], [11, 'black', 15]]),
            turn: 'black',
            dice: [3, 2],
            movesLeft: [3, 2],
            status: 'playing',
            whiteOff: 0,
            blackOff: 0,
            headMoved: 0,
            isFirstTurn: { white: false, black: true },
            winner: null,
            version: 6,
            rollId: 4,
            startRollId: 2,
            lastRollBy: 'black',
            lastStartRollBy: 'black',
            startingRolls: { white: 2, black: 5 },
            readyToStart: { white: true, black: true },
            lastMove: null,
            turnMoves: []
        };

        let myTurnState = {
            ...oppTurnState,
            board: makeBoard([[23, 'white', 15], [11, 'black', 14], [6, 'black', 1]]),
            turn: 'white',
            dice: [],
            movesLeft: [],
            version: 7,
            lastMove: {
                player: 'black',
                from: 11,
                to: 6,
                steps: [{ from: 11, to: 6, dice: [3, 2] }],
                version: 7
            }
        };

        const white = createClient({
            color: 'white',
            userId: 101,
            storageMap: whiteStorage,
            timeline,
            events,
            apiHandler: async (payload) => {
                if (payload.type === 'roll_dice') {
                    rollCalls++;
                    myTurnState = {
                        ...myTurnState,
                        dice: [6, 1],
                        movesLeft: [6, 1],
                        version: 8,
                        rollId: 5,
                        lastRollBy: 'white'
                    };
                    return { status: 'ok', state: myTurnState };
                }
                return { status: 'ok', state: myTurnState };
            }
        });

        // Reload during opponent turn -> must NOT auto-roll
        white.win.render_backgammon(makeRoomRes(101, oppTurnState));
        await timeline.drain();
        assert.strictEqual(rollCalls, 0, 'Scenario 5: no auto-roll during opponent turn');

        // Opponent finishes turn -> white receives state and starts animating opponent's move
        white.win.render_backgammon(makeRoomRes(101, myTurnState));
        assert.strictEqual(white.win._bgVisualAnimActive, true, 'Scenario 5: visual animation is active');

        // Poll arrives while animation is in progress -> sets _bgDeferredRes (the exact bug trigger!)
        await timeline.stepMs(50);
        white.win.render_backgammon(makeRoomRes(101, myTurnState));
        assert.strictEqual(rollCalls, 0, 'Scenario 9: auto-roll must wait until opponent animation finishes');

        await timeline.drain();
        assert.strictEqual(rollCalls, 1, 'Scenario 5 & 9: auto-roll triggers once after deferred render + animation finish');
    }

    // Scenario 6: Reload after dice already rolled -> no duplicate roll
    {
        const timeline = createFakeTimeline();
        const events = [];
        const whiteStorage = new Map([['bg_auto_roll_v1', '1']]);
        let rollCalls = 0;
        const alreadyRolledState = {
            matchId: 'm_reload_6',
            board: makeBoard([[23, 'white', 15], [11, 'black', 15]]),
            turn: 'white',
            dice: [5, 3],
            movesLeft: [5, 3],
            status: 'playing',
            whiteOff: 0,
            blackOff: 0,
            headMoved: 0,
            isFirstTurn: { white: true, black: true },
            winner: null,
            version: 5,
            rollId: 3,
            startRollId: 2,
            lastRollBy: 'white',
            lastStartRollBy: 'white',
            startingRolls: { white: 5, black: 2 },
            readyToStart: { white: true, black: true },
            lastMove: null,
            turnMoves: []
        };

        const white = createClient({
            color: 'white',
            userId: 101,
            storageMap: whiteStorage,
            timeline,
            events,
            apiHandler: async () => {
                rollCalls++;
                return { status: 'ok', state: alreadyRolledState };
            }
        });

        white.win.render_backgammon(makeRoomRes(101, alreadyRolledState));
        await timeline.drain();
        assert.strictEqual(rollCalls, 0, 'Scenario 6: no roll when dice already rolled');
    }

    // Scenario 7: Rapid consecutive polls + transient network error -> no duplicates, recovers without permanent lockout
    {
        const timeline = createFakeTimeline();
        const events = [];
        const whiteStorage = new Map([['bg_auto_roll_v1', '1']]);
        let rollCalls = 0;
        let shouldFail = true;
        let state = {
            matchId: 'm_net_7',
            board: makeBoard([[23, 'white', 15], [11, 'black', 15]]),
            turn: 'white',
            dice: [],
            movesLeft: [],
            status: 'playing',
            whiteOff: 0,
            blackOff: 0,
            headMoved: 0,
            isFirstTurn: { white: false, black: false },
            winner: null,
            version: 9,
            rollId: 4,
            startRollId: 2,
            lastRollBy: 'black',
            lastStartRollBy: 'white',
            startingRolls: { white: 5, black: 2 },
            readyToStart: { white: true, black: true },
            lastMove: null,
            turnMoves: []
        };

        const white = createClient({
            color: 'white',
            userId: 101,
            storageMap: whiteStorage,
            timeline,
            events,
            apiHandler: async (payload) => {
                if (payload.type === 'roll_dice') {
                    rollCalls++;
                    if (shouldFail) {
                        throw new Error('Network timeout');
                    }
                    state = { ...state, dice: [2, 6], movesLeft: [2, 6], version: 10, rollId: 5, lastRollBy: 'white' };
                    return { status: 'ok', state };
                }
                return { status: 'ok', state };
            }
        });

        // Rapid consecutive polls before first roll attempt
        white.win.render_backgammon(makeRoomRes(101, state));
        white.win.render_backgammon(makeRoomRes(101, state));
        white.win.render_backgammon(makeRoomRes(101, state));
        await timeline.stepMs(300);
        assert.strictEqual(rollCalls, 1, 'Scenario 7: rapid polls only trigger 1 roll attempt');

        // Recover network and simulate subsequent poll after cooldown
        shouldFail = false;
        await timeline.stepMs(1300);
        white.win.render_backgammon(makeRoomRes(101, state));
        await timeline.drain();
        assert.strictEqual(rollCalls, 2, 'Scenario 7: recovers after transient network error without permanent lockout');

        // Further polls after successful roll must NOT roll again
        white.win.render_backgammon(makeRoomRes(101, state));
        await timeline.drain();
        assert.strictEqual(rollCalls, 2, 'Scenario 7: no duplicate roll after success');
    }

    // Scenario 8: Independent toggling & localStorage persistence of both settings
    {
        const timeline = createFakeTimeline();
        const events = [];
        const storage = new Map();
        const client = createClient({
            color: 'white',
            userId: 101,
            storageMap: storage,
            timeline,
            events,
            apiHandler: async () => ({ status: 'ok' })
        });

        assert.strictEqual(client.win._bgAutoRoll, false);
        assert.strictEqual(client.win._bgAutoBearOff, false);

        client.win.bgToggleAutoRoll();
        assert.strictEqual(client.win._bgAutoRoll, true);
        assert.strictEqual(client.win._bgAutoBearOff, false);
        assert.strictEqual(storage.get('bg_auto_roll_v1'), '1');
        assert.strictEqual(storage.get('bg_auto_bearoff_v1'), undefined);

        client.win.bgToggleAutoBearOff();
        assert.strictEqual(client.win._bgAutoRoll, true);
        assert.strictEqual(client.win._bgAutoBearOff, true);
        assert.strictEqual(storage.get('bg_auto_bearoff_v1'), '1');

        client.win.bgToggleAutoRoll();
        assert.strictEqual(client.win._bgAutoRoll, false);
        assert.strictEqual(client.win._bgAutoBearOff, true);
        assert.strictEqual(storage.get('bg_auto_roll_v1'), '0');
        assert.strictEqual(storage.get('bg_auto_bearoff_v1'), '1');
    }

    console.log('Backgammon auto-roll & auto-bear-off tests passed (all 9 scenarios verified).');
}

runTests().catch((err) => {
    console.error(err);
    process.exit(1);
});
