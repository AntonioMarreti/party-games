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
        // Lightweight HTML parser for data-bg-point, bg-checker, bg-tray-slot, bg-tray-disc, bg-board, bg-dice-roll-stage, bg-dice-surface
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
                    return { left: 370, top: 40, width: 32, height: 120 };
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
                if (parts.length === 1) {
                    collect(this, 0, out);
                } else {
                    // Support simple 2-part selector like `.bg-tray-slot[data-bg-tray-color="white"]` (single token) or `.a .b`
                    collect(this, 0, out);
                }
                return out;
            },
            querySelector(selector) {
                // Handle comma-separated or `:last-child`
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
    let now = 0;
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
        async drain(maxSteps = 200) {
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

function createClient({ color, userId, server, timeline, events }) {
    const { document, gameArea, getActiveAnimations } = createMockDOM(timeline, events, color);
    const storage = new Map();
    const win = {
        innerWidth: 420,
        innerHeight: 800,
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
            clear() {}
            dispose() {}
            renderSettled() { return true; }
            startRoll(opts) {
                const startedAt = timeline.now;
                const overlapping = getActiveAnimations() > 0;
                const ev = {
                    client: color,
                    type: 'dice3d_roll',
                    values: opts.initialValues ? opts.initialValues.slice() : [],
                    fromSide: opts.fromSide,
                    startedAt,
                    overlapping
                };
                events.push(ev);
                let resolveFinished;
                const finished = new Promise(r => { resolveFinished = r; });
                let resolved = false;
                const finishAt = (delay) => {
                    timeline.setTimeout(() => {
                        ev.endedAt = timeline.now;
                        resolveFinished();
                    }, delay);
                };
                if (opts.initialValues && opts.initialValues.length > 0) {
                    finishAt(260);
                }
                return {
                    resolve: (vals) => {
                        if (resolved) return;
                        resolved = true;
                        ev.values = vals.slice();
                        finishAt(240);
                    },
                    cancel: () => {
                        ev.cancelled = true;
                        resolveFinished();
                    },
                    finished
                };
            }
        },
        apiRequest: async (payload) => server.handleAction(color, payload),
        checkState: async () => {}
    };
    win.window = win;

    const sandbox = {
        window: win,
        document,
        localStorage: win.localStorage,
        setTimeout: (fn, d) => timeline.setTimeout(fn, d),
        clearTimeout: (id) => timeline.clearTimeout(id),
        setInterval: () => 0,
        clearInterval: () => {},
        Date,
        Math,
        Number,
        String,
        Array,
        Object,
        Map,
        Set,
        JSON,
        Promise,
        Error,
        console
    };

    vm.createContext(sandbox);
    vm.runInContext(LOGIC_SRC, sandbox, { filename: 'logic.js' });
    vm.runInContext(UI_SRC, sandbox, { filename: 'ui.js' });

    return {
        color,
        userId,
        win,
        gameArea,
        poll() {
            const res = server.buildPollResponse(color);
            win.render_backgammon(res);
            return res;
        },
        reload() {
            win._bgEngine = null;
            win._bgLastRes = null;
            win._bgVisualAnimActive = false;
            win._bgVisualQueue = [];
            win._bgOppRenderedTurn = null;
            win._bgOppPreview = null;
            win._bgLastAnimatedMoveVersion = 0;
            win._bgLastAnimatedRollKey = '';
            win._bgLastAnimatedStartRollKey = '';
            const res = server.buildPollResponse(color);
            win.render_backgammon(res);
        }
    };
}

function createServer(EngineClass) {
    const engine = new EngineClass();
    engine.matchId = 'test-match-1';
    engine.status = 'playing';
    engine.turn = 'white';
    engine.version = 1;
    engine.rollId = 0;
    engine.dice = [];
    engine.movesLeft = [];
    engine.draft = null;
    engine.lastMove = null;
    engine.lastRollBy = null;

    let nextDiceQueue = [];

    function exportState() {
        return {
            matchId: engine.matchId,
            board: engine._cloneBoard(engine.board),
            turn: engine.turn,
            dice: engine.dice.slice(),
            movesLeft: engine.movesLeft.slice(),
            status: engine.status,
            whiteOff: engine.whiteOff,
            blackOff: engine.blackOff,
            headMoved: engine.headMoved,
            isFirstTurn: { ...engine.isFirstTurn },
            winner: engine.winner,
            version: engine.version,
            rollId: engine.rollId,
            startRollId: engine.startRollId,
            lastRollBy: engine.lastRollBy,
            lastStartRollBy: engine.lastStartRollBy,
            startingRolls: { ...engine.startingRolls },
            readyToStart: { ...engine.readyToStart },
            lastMove: engine.lastMove ? JSON.parse(JSON.stringify(engine.lastMove)) : null,
            turnMoves: engine.turnMoves.slice(),
            draft: engine.draft ? JSON.parse(JSON.stringify(engine.draft)) : null
        };
    }

    return {
        engine,
        queueDice(d1, d2) {
            nextDiceQueue.push([d1, d2]);
        },
        buildPollResponse(forColor) {
            return {
                status: 'ok',
                is_host: forColor === 'white',
                user: { id: forColor === 'white' ? 101 : 202 },
                room: {
                    players: [
                        { id: 101, first_name: 'WhiteTest' },
                        { id: 202, first_name: 'BlackTest' }
                    ],
                    game_state: exportState()
                }
            };
        },
        handleAction(playerColor, payload) {
            const type = payload?.type;
            if (type === 'roll_dice') {
                const pair = nextDiceQueue.shift() || [3, 4];
                engine.dice = pair[0] === pair[1] ? [pair[0], pair[0], pair[0], pair[0]] : [pair[0], pair[1]];
                engine.movesLeft = engine.dice.slice();
                engine.headMoved = 0;
                engine.turnMoves = [];
                engine.rollId += 1;
                engine.lastRollBy = playerColor;
                engine.version += 1;
                engine.draft = null;
                return { status: 'ok', state: exportState() };
            }
            if (type === 'sync_draft') {
                const steps = typeof payload.steps === 'string' ? JSON.parse(payload.steps) : (payload.steps || []);
                engine.draft = {
                    player: playerColor,
                    rollId: Number(payload.rollId),
                    rev: Number(payload.rev),
                    steps
                };
                return { status: 'ok', state: exportState() };
            }
            if (type === 'commit_turn') {
                const steps = typeof payload.steps === 'string' ? JSON.parse(payload.steps) : (payload.steps || []);
                for (const s of steps) {
                    engine.applyLocalStep(s.from, s.to);
                }
                engine.lastMove = {
                    player: playerColor,
                    from: steps[steps.length - 1].from,
                    to: steps[steps.length - 1].to,
                    dice: [],
                    rolledDice: engine.dice.slice(),
                    steps: engine.turnMoves.slice(),
                    version: engine.version + 1
                };
                engine.isFirstTurn[playerColor] = false;
                engine.turn = playerColor === 'white' ? 'black' : 'white';
                engine.dice = [];
                engine.movesLeft = [];
                engine.headMoved = 0;
                engine.turnMoves = [];
                engine.draft = null;
                engine.version += 2;
                return { status: 'ok', state: exportState() };
            }
            return { status: 'error', message: 'Unknown action' };
        },
        simulateBotStep(botColor, from, to, endTurn = false) {
            engine.applyLocalStep(from, to);
            engine.lastMove = {
                player: botColor,
                from,
                to,
                dice: [],
                rolledDice: engine.dice.slice(),
                steps: engine.turnMoves.slice(),
                version: engine.version + 1
            };
            engine.version += 1;
            if (endTurn) {
                engine.isFirstTurn[botColor] = false;
                engine.turn = botColor === 'white' ? 'black' : 'white';
                engine.dice = [];
                engine.movesLeft = [];
                engine.headMoved = 0;
                engine.turnMoves = [];
                engine.version += 1;
            }
        }
    };
}

async function run() {
    const timeline = createFakeTimeline();
    const events = [];

    // Load BackgammonEngine for the shared in-memory server
    const serverSandbox = { window: {} };
    vm.createContext(serverSandbox);
    vm.runInContext(LOGIC_SRC, serverSandbox);
    const server = createServer(serverSandbox.window.BackgammonEngine);

    const white = createClient({ color: 'white', userId: 101, server, timeline, events });
    const black = createClient({ color: 'black', userId: 202, server, timeline, events });
    black.win._bgAutoRoll = true; // Enable auto-roll on Black!

    // Initial sync
    white.poll();
    black.poll();
    assert.strictEqual(events.length, 0, 'Initial sync should not trigger animations');

    // 1. White rolls [3, 4], plays step 1 (23 -> 20), Black polls mid-turn, then White commits step 2 (20 -> 16) + Black auto-roll
    server.queueDice(3, 4);
    {
        const p = white.win.bgRollDice();
        await timeline.drain();
        await p;
    }
    black.poll();
    await timeline.drain();

    // Local responsiveness check: bgExecuteMove updates White's board synchronously before network settles
    const movePromise1 = white.win.bgExecuteMove(23, 20);
    assert.strictEqual(white.win._bgEngine.board[23].count, 14, 'Local player move must update board immediately');
    assert.strictEqual(white.win._bgEngine.board[20].count, 1, 'Local player target must update immediately');
    await timeline.drain();
    await movePromise1;

    events.length = 0;
    black.poll(); // Black sees draft step 23 -> 20
    // Mid-animation poll while step 1 is flying: must be deferred without destroying animation
    await timeline.stepMs(100);
    assert.strictEqual(black.win._bgVisualAnimActive, true, 'Black should be animating draft step 1');
    black.poll();
    assert.strictEqual(black.win._bgVisualAnimActive, true, 'Polling during playback must not abort active animation');
    await timeline.drain();

    const step1Anims = events.filter(e => e.client === 'black' && e.type === 'checker_anim');
    assert.strictEqual(step1Anims.length, 1, 'Step 1 should animate once');
    assert.ok(step1Anims[0].duration >= 450 && step1Anims[0].duration <= 750, `Expected 450-750ms, got ${step1Anims[0].duration}`);

    // White plays step 2 (20 -> 16, same checker) and commits turn
    events.length = 0;
    server.queueDice(2, 5); // Black's upcoming auto-roll
    {
        const p = white.win.bgExecuteMove(20, 16);
        await timeline.drain();
        await p;
    }

    black.poll();
    await timeline.drain();

    const blackEvents1 = events.filter(e => e.client === 'black');
    const blackMoves1 = blackEvents1.filter(e => e.type === 'checker_anim');
    const blackRolls1 = blackEvents1.filter(e => e.type === 'dice3d_roll');
    assert.strictEqual(blackMoves1.length, 1, 'Commit after draft must animate ONLY step 2 (not replay step 1)');
    assert.strictEqual(blackRolls1.length, 1, 'Black auto-roll must fire after step 2 finishes');
    assert.ok(blackRolls1[0].startedAt >= blackMoves1[0].endedAt, 'Auto-roll must start strictly AFTER opponent last move finishes');
    assert.ok(!blackEvents1.some(e => e.overlapping), 'No animations may overlap');

    // Black finishes its turn so it's White's turn again
    {
        const p1 = black.win.bgExecuteMove(11, 9);
        await timeline.drain();
        await p1;
        const p2 = black.win.bgExecuteMove(9, 4);
        await timeline.drain();
        await p2;
    }
    white.poll();
    await timeline.drain();

    // 2. Doubles (4 steps) on White + simultaneous poll on Black with auto-roll ON
    events.length = 0;
    server.queueDice(3, 3);
    {
        const p = white.win.bgRollDice();
        await timeline.drain();
        await p;
    }
    black.poll();
    await timeline.drain();

    events.length = 0;
    server.queueDice(1, 6); // Black's auto-roll
    // White plays 4 steps: 23->20 (1 from head), 16->13, 13->10, 10->7
    for (const [f, t] of [[23, 20], [16, 13], [13, 10], [10, 7]]) {
        const ok = await (() => {
            const p = white.win.bgExecuteMove(f, t);
            return timeline.drain().then(() => p);
        })();
        assert.strictEqual(ok, true, `White move ${f}->${t} must be legal`);
    }

    black.poll();
    await timeline.drain();

    const blackEvents2 = events.filter(e => e.client === 'black');
    const blackMoves2 = blackEvents2.filter(e => e.type === 'checker_anim');
    const blackRolls2 = blackEvents2.filter(e => e.type === 'dice3d_roll');
    assert.strictEqual(blackMoves2.length, 4, 'All 4 double steps must animate sequentially');
    assert.strictEqual(blackRolls2.length, 1, 'Auto-roll must play once after all 4 double steps');
    for (let i = 1; i < blackMoves2.length; i++) {
        assert.ok(blackMoves2[i].startedAt >= blackMoves2[i - 1].endedAt, `Move ${i} must start after move ${i - 1} ends`);
    }
    assert.ok(blackRolls2[0].startedAt >= blackMoves2[3].endedAt, 'Auto-roll must start strictly after 4th double step');
    assert.ok(!blackEvents2.some(e => e.overlapping), 'No overlapping animations in doubles');

    // 3. Undo intermediate step: Black rolls [1, 6], moves 11->10, undoes 11->10, White sees undo animation
    events.length = 0;
    {
        const p = black.win.bgExecuteMove(11, 10);
        await timeline.drain();
        await p;
    }
    white.poll();
    await timeline.drain();

    events.length = 0;
    black.win.bgUndoLastStep();
    await timeline.drain();
    white.poll();
    await timeline.drain();

    const whiteUndoAnims = events.filter(e => e.client === 'white' && e.type === 'checker_anim');
    assert.strictEqual(whiteUndoAnims.length, 1, 'White must animate Black undo step');
    assert.strictEqual(white.win._bgEngine.board[11].count, 14, 'White board must match Black undo');

    // Black finishes turn (11->5, 5->4)
    for (const [f, t] of [[11, 5], [5, 4]]) {
        const p = black.win.bgExecuteMove(f, t);
        await timeline.drain();
        await p;
    }
    white.poll();
    await timeline.drain();

    // 4. Bot incremental move_checker: step 1 then step 2 must NOT replay step 1
    events.length = 0;
    server.queueDice(2, 1);
    {
        const p = white.win.bgRollDice();
        await timeline.drain();
        await p;
    }
    black.poll();
    await timeline.drain();

    events.length = 0;
    server.simulateBotStep('white', 20, 18, false);
    black.poll();
    await timeline.drain();
    assert.strictEqual(events.filter(e => e.client === 'black' && e.type === 'checker_anim').length, 1, 'Bot step 1 animates once');

    events.length = 0;
    server.simulateBotStep('white', 18, 17, true);
    black.poll();
    await timeline.drain();
    assert.strictEqual(events.filter(e => e.client === 'black' && e.type === 'checker_anim').length, 1, 'Bot step 2 animates once without replaying step 1');

    // 5. Client reload: must NOT replay old animations
    events.length = 0;
    black.reload();
    await timeline.drain();
    assert.strictEqual(events.filter(e => e.client === 'black').length, 0, 'Reloaded client must not replay old move or roll animations');

    // 6. Compound move (one checker by sum of two dice [2, 6] => 23 -> 21 -> 15) + commit_turn + Black auto-roll
    // Reset to clean board where White has open path 23 -> 21 -> 15
    server.engine.reset();
    server.engine.matchId = 'test-match-compound';
    server.engine.status = 'playing';
    server.engine.turn = 'white';
    server.engine.version = 10;
    server.engine.rollId = 0;
    white.poll();
    black.poll();
    await timeline.drain();

    server.queueDice(2, 6);
    {
        const p = white.win.bgRollDice();
        await timeline.drain();
        await p;
    }
    black.poll();
    await timeline.drain();

    events.length = 0;
    server.queueDice(1, 3); // Black's auto-roll after White's compound commit_turn
    {
        const p = white.win.bgExecuteMove(23, 15);
        await timeline.drain();
        const ok = await p;
        assert.strictEqual(ok, true, 'White compound move 23->15 must succeed');
    }

    const whiteCompoundMoves = events.filter(e => e.client === 'white' && e.type === 'checker_anim');
    assert.strictEqual(whiteCompoundMoves.length, 0, 'Own compound move must place immediately without flight animation');

    // Black polls and sees opponent's compound move followed by Black's own auto-roll
    events.length = 0;
    black.poll();
    await timeline.drain();

    const blackCompoundEvents = events.filter(e => e.client === 'black');
    const blackCompoundMoves = blackCompoundEvents.filter(e => e.type === 'checker_anim');
    const blackCompoundRolls = blackCompoundEvents.filter(e => e.type === 'dice3d_roll');
    assert.strictEqual(blackCompoundMoves.length, 2, 'Opponent must see both stages of compound move');
    assert.strictEqual(blackCompoundMoves[0].from, '23');
    assert.strictEqual(blackCompoundMoves[0].to, '21');
    assert.strictEqual(blackCompoundMoves[1].from, '21');
    assert.strictEqual(blackCompoundMoves[1].to, '15');
    assert.ok(blackCompoundMoves[1].startedAt >= blackCompoundMoves[0].endedAt + 110, 'Must pause briefly between compound stages');
    assert.ok(blackCompoundMoves[0].duration >= 420 && blackCompoundMoves[0].duration <= 650, 'Stage 1 duration 420-650ms');
    assert.ok(blackCompoundMoves[1].duration >= 420 && blackCompoundMoves[1].duration <= 650, 'Stage 2 duration 420-650ms');
    assert.strictEqual(blackCompoundRolls.length, 1, 'Auto-roll must play once after compound move finishes');
    assert.ok(blackCompoundRolls[0].startedAt >= blackCompoundMoves[1].endedAt, 'Auto-roll must wait for second compound stage');
    assert.ok(!blackCompoundEvents.some(e => e.overlapping), 'No overlapping animations on opponent compound move');

    // Black finishes turn (two separate checkers: 11->10, 10->7 or 11->8)
    for (const [f, t] of [[11, 10], [11, 8]]) {
        // 11 is head: only 1 from head! Move 11->10, then 10->7
    }
    {
        const p1 = black.win.bgExecuteMove(11, 10);
        await timeline.drain();
        assert.strictEqual(await p1, true);
        const p2 = black.win.bgExecuteMove(10, 7);
        await timeline.drain();
        assert.strictEqual(await p2, true);
    }
    white.poll();
    await timeline.drain();

    // 7. Alternative dice order (+6, +2): place Black blocker at 21 so 23-2=21 is blocked, forcing 23 -> 17 -> 15
    server.engine.board[21] = { player: 'black', count: 1 };
    server.engine.board[11].count -= 1;
    white.poll();
    black.poll();
    await timeline.drain();

    server.queueDice(2, 6);
    {
        const p = white.win.bgRollDice();
        await timeline.drain();
        await p;
    }
    black.poll();
    await timeline.drain();

    events.length = 0;
    {
        const p = white.win.bgExecuteMove(23, 15);
        await timeline.drain();
        assert.strictEqual(await p, true, 'Alternative compound order 23->17->15 must succeed');
    }
    const whiteAltMoves = events.filter(e => e.client === 'white' && e.type === 'checker_anim');
    assert.strictEqual(whiteAltMoves.length, 0, 'Own alternative compound move must place immediately without flight');

    events.length = 0;
    black.win._bgAutoRoll = false;
    black.poll();
    await timeline.drain();
    const blackAltMoves = events.filter(e => e.client === 'black' && e.type === 'checker_anim');
    assert.strictEqual(blackAltMoves.length, 2);
    assert.strictEqual(blackAltMoves[0].from, '23');
    assert.strictEqual(blackAltMoves[0].to, '17');
    assert.strictEqual(blackAltMoves[1].from, '17');
    assert.strictEqual(blackAltMoves[1].to, '15');

    // 8. Bot compound move: simulateBotStep with compound move 15 -> 9 (with dice [4, 2], 11 is occupied by Black => legal path 15 -> 13 -> 9)
    // Black rolls [1, 1] -> move 7->6, 6->5, 5->4, 4->3
    server.queueDice(1, 1);
    {
        const p = black.win.bgRollDice();
        await timeline.drain();
        await p;
    }
    for (const [f, t] of [[7, 6], [6, 5], [5, 4], [4, 3]]) {
        const p = black.win.bgExecuteMove(f, t);
        await timeline.drain();
        await p;
    }
    white.poll();
    await timeline.drain();

    server.queueDice(4, 2);
    {
        const p = white.win.bgRollDice();
        await timeline.drain();
        await p;
    }
    black.poll();
    await timeline.drain();

    events.length = 0;
    server.simulateBotStep('white', 15, 9, true);
    black.poll();
    await timeline.drain();
    const botCompoundMoves = events.filter(e => e.client === 'black' && e.type === 'checker_anim');
    assert.strictEqual(botCompoundMoves.length, 2, 'Bot compound move must animate in 2 stages');
    assert.strictEqual(botCompoundMoves[0].from, '15');
    assert.strictEqual(botCompoundMoves[0].to, '13');
    assert.strictEqual(botCompoundMoves[1].from, '13');
    assert.strictEqual(botCompoundMoves[1].to, '9');
    assert.strictEqual(black.win._bgEngine.board[9].count, 1, 'Final board position must match server after bot compound move');

    completed = true;
    console.log('Backgammon two-client animation sequence & compound move tests passed (all 8 scenarios verified, 0 overlaps).');
}

let completed = false;
process.on('exit', (code) => {
    if (code === 0 && !completed) {
        console.error('Test exited before completing!');
        process.exit(1);
    }
});

run().catch((err) => {
    console.error(err);
    process.exit(1);
});
