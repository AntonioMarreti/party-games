const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const ROOT = path.resolve(__dirname, '..');
const THEME_MGR_SRC = fs.readFileSync(path.join(ROOT, 'js/modules/theme-manager.js'), 'utf8');
const BG_LOGIC_SRC = fs.readFileSync(path.join(ROOT, 'js/games/backgammon/logic.js'), 'utf8');
const BG_UI_SRC = fs.readFileSync(path.join(ROOT, 'js/games/backgammon/ui.js'), 'utf8');
const BG_DICE3D_SRC = fs.readFileSync(path.join(ROOT, 'js/games/backgammon/dice3d.js'), 'utf8');
const BG_CSS_SRC = fs.readFileSync(path.join(ROOT, 'css/games/backgammon.css'), 'utf8');
const BASE_CSS_SRC = fs.readFileSync(path.join(ROOT, 'css/base.css'), 'utf8');
const COMPONENTS_CSS_SRC = fs.readFileSync(path.join(ROOT, 'css/components.css'), 'utf8');
const SETTINGS_PHP_SRC = fs.readFileSync(path.join(ROOT, 'layout/screens/settings.php'), 'utf8');

function createClassList() {
    const set = new Set();
    return {
        add(...cls) { cls.filter(Boolean).forEach(c => set.add(c)); },
        remove(...cls) { cls.filter(Boolean).forEach(c => set.delete(c)); },
        contains(c) { return set.has(c); },
        toggle(c, force) {
            if (force === undefined) {
                if (set.has(c)) { set.delete(c); return false; }
                set.add(c); return true;
            }
            if (force) set.add(c);
            else set.delete(c);
            return Boolean(force);
        },
        toArray() { return Array.from(set); }
    };
}

function createMockElement(tag = 'div', id = '') {
    const cl = createClassList();
    const attrs = {};
    const children = [];
    const el = {
        tagName: String(tag).toUpperCase(),
        id,
        type: tag === 'input' ? 'checkbox' : '',
        checked: false,
        style: {},
        dataset: {},
        attributes: attrs,
        children,
        parentNode: null,
        classList: cl,
        textContent: '',
        _innerHTML: '',
        get className() { return cl.toArray().join(' '); },
        set className(val) {
            cl.toArray().forEach(c => cl.remove(c));
            String(val || '').split(/\s+/).filter(Boolean).forEach(c => cl.add(c));
        },
        get innerHTML() { return this._innerHTML; },
        set innerHTML(val) { this._innerHTML = String(val || ''); },
        getAttribute(k) { return Object.prototype.hasOwnProperty.call(attrs, k) ? attrs[k] : null; },
        setAttribute(k, v) { attrs[k] = String(v); },
        appendChild(child) { child.parentNode = this; children.push(child); return child; },
        remove() {
            if (this.parentNode) {
                const idx = this.parentNode.children.indexOf(this);
                if (idx !== -1) this.parentNode.children.splice(idx, 1);
            }
        },
        addEventListener() {},
        removeEventListener() {},
        querySelector() { return null; },
        querySelectorAll() { return []; },
        getBoundingClientRect() { return { left: 10, top: 20, width: 320, height: 380 }; }
    };
    return el;
}

function createThemeSandbox(opts = {}) {
    const storageMap = new Map();
    if (opts.storedSettings) {
        storageMap.set('pgb_settings', JSON.stringify(opts.storedSettings));
    }
    const body = createMockElement('body');
    const docEl = createMockElement('html');
    const gameScreen = createMockElement('div', 'screen-game');
    if (opts.gameScreenActive !== false) {
        gameScreen.classList.add('screen', 'active-screen');
    } else {
        gameScreen.classList.add('screen');
    }

    const settingInputs = {
        'setting-lowEndMode': createMockElement('input', 'setting-lowEndMode'),
        'setting-thermalSafe': createMockElement('input', 'setting-thermalSafe'),
        'setting-noAnimations': createMockElement('input', 'setting-noAnimations'),
        'screen-game': gameScreen
    };

    const webglStats = {
        getContextCalls: 0,
        loseContextCalls: 0
    };

    const listeners = new Map();
    const toasts = [];

    const document = {
        documentElement: docEl,
        body,
        head: createMockElement('head'),
        getElementById(id) { return settingInputs[id] || null; },
        querySelector(sel) {
            if (sel === '.screen.active-screen') {
                return gameScreen.classList.contains('active-screen') ? gameScreen : null;
            }
            return null;
        },
        querySelectorAll() { return []; },
        createElement(tag) {
            const el = createMockElement(tag);
            if (String(tag).toLowerCase() === 'canvas') {
                el.getContext = (type) => {
                    if (type === 'webgl' || type === 'experimental-webgl') {
                        webglStats.getContextCalls += 1;
                        if (opts.webglRenderer === null) return null;
                        return {
                            getExtension(name) {
                                if (name === 'WEBGL_debug_renderer_info') {
                                    return { UNMASKED_RENDERER_WEBGL: 0x9246 };
                                }
                                if (name === 'WEBGL_lose_context') {
                                    return {
                                        loseContext() { webglStats.loseContextCalls += 1; }
                                    };
                                }
                                return null;
                            },
                            getParameter(param) {
                                if (param === 0x9246) return opts.webglRenderer || 'Apple GPU';
                                return '';
                            }
                        };
                    }
                    return null;
                };
            }
            return el;
        }
    };

    const windowObj = {
        document,
        navigator: {
            userAgent: opts.userAgent || 'Mozilla/5.0 (Linux; Android 14; Redmi 13) AppleWebKit/537.36 Chrome/126.0 Mobile Safari/537.36',
            deviceMemory: opts.deviceMemory,
            hardwareConcurrency: opts.hardwareConcurrency,
            connection: opts.connection || undefined
        },
        localStorage: {
            getItem(k) { return storageMap.has(k) ? storageMap.get(k) : null; },
            setItem(k, v) { storageMap.set(k, String(v)); },
            removeItem(k) { storageMap.delete(k); }
        },
        matchMedia() {
            return { matches: false, addEventListener() {} };
        },
        getComputedStyle() {
            return { color: 'rgb(15, 23, 42)', getPropertyValue() { return '#F4F6F9'; } };
        },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(fn);
        },
        dispatchEvent(ev) {
            const list = listeners.get(ev.type) || [];
            list.forEach(fn => fn(ev));
            return true;
        },
        CustomEvent: class CustomEvent {
            constructor(type, init = {}) {
                this.type = type;
                this.detail = init.detail;
            }
        },
        showToast(msg, type) {
            toasts.push({ msg, type });
        },
        console,
        setTimeout,
        clearTimeout,
        setInterval,
        clearInterval,
        performance: { now: () => Date.now() },
        devicePixelRatio: opts.dpr || 2
    };
    windowObj.window = windowObj;
    windowObj.globalThis = windowObj;

    const ctx = vm.createContext(windowObj);
    vm.runInContext(THEME_MGR_SRC, ctx, { filename: 'theme-manager.js' });

    return { ctx, windowObj, document, body, settingInputs, storageMap, webglStats, toasts, gameScreen };
}

function testIOSKeepsThermalSafeAnd3DDice() {
    const sb = createThemeSandbox({
        userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148',
        deviceMemory: 4,
        hardwareConcurrency: 4,
        webglRenderer: 'Apple GPU'
    });
    sb.windowObj.ThemeManager.loadSettings();

    assert.strictEqual(sb.windowObj.ThemeManager.settings.thermalSafe, true, 'iPhone must keep thermalSafe = true');
    assert.strictEqual(sb.windowObj.ThemeManager.settings.lowEndMode, false, 'iPhone must NOT auto-enable lowEndMode');
    assert.strictEqual(sb.body.classList.contains('thermal-safe'), true, 'iPhone must have body.thermal-safe');
    assert.strictEqual(sb.body.classList.contains('low-end-mode'), false, 'iPhone must NOT have body.low-end-mode');
    assert.strictEqual(sb.settingInputs['setting-thermalSafe'].checked, true, 'thermalSafe checkbox synced');
    assert.strictEqual(sb.settingInputs['setting-lowEndMode'].checked, false, 'lowEndMode checkbox unchecked on iPhone');
    assert.strictEqual(sb.webglStats.getContextCalls, 0, 'iPhone must skip WebGL low-end GPU probe');

    // Verify 3D dice are NOT disabled on iPhone with thermal-safe
    vm.runInContext(BG_LOGIC_SRC, sb.ctx, { filename: 'logic.js' });
    vm.runInContext(BG_UI_SRC, sb.ctx, { filename: 'ui.js' });

    let created3D = 0;
    let renderedSettled = 0;
    sb.windowObj.BackgammonDice3D = class FakeDice3D {
        constructor(stage) { created3D += 1; this.stage = stage; this.canvas = {}; }
        isReady() { return true; }
        attachTo() {}
        setContextLostCallback() {}
        renderSettled() { renderedSettled += 1; return true; }
        clear() {}
        dispose() {}
    };

    const stage = createMockElement('div');
    const surface = createMockElement('div');
    const wrapper = createMockElement('div');
    wrapper.querySelector = (sel) => {
        if (sel === '.bg-dice-roll-stage') return stage;
        if (sel === '.bg-dice-surface') return surface;
        return null;
    };

    const ok = vm.runInContext(
        `bgSyncSettledWebGLDice(__w, { status: 'playing' }, [{ value: 5, used: false, color: 'white' }, { value: 3, used: false, color: 'white' }])`,
        Object.assign(sb.ctx, { __w: wrapper })
    );
    assert.strictEqual(ok, true, 'iPhone thermal-safe must still render 3D WebGL dice');
    assert.strictEqual(created3D, 1, 'BackgammonDice3D must be instantiated on iPhone thermal-safe');
    assert.strictEqual(renderedSettled, 1, '3D settled dice must render on iPhone thermal-safe');

    // FPS watchdog must NOT trigger on iOS
    for (let i = 0; i < 40; i++) {
        sb.windowObj.ThemeManager.recordGameAnimationFrame(1000 + i * 100); // 10 FPS for 4s
    }
    assert.strictEqual(sb.windowObj.ThemeManager.settings.lowEndMode, false, 'FPS watchdog must not activate lowEndMode on iPhone');
}

function testAndroidLowEndAutoDetection() {
    // Case 1: Redmi 13 with deviceMemory <= 4
    const sbMem = createThemeSandbox({
        userAgent: 'Mozilla/5.0 (Linux; Android 14; 24049RN28L Build/UP1A.231005.007) AppleWebKit/537.36 Chrome/126.0 Mobile Safari/537.36',
        deviceMemory: 4,
        hardwareConcurrency: 8,
        webglRenderer: 'Mali-G52 MC2'
    });
    sbMem.windowObj.ThemeManager.loadSettings();
    assert.strictEqual(sbMem.windowObj.ThemeManager.settings.lowEndMode, true, 'Redmi 13 / deviceMemory=4 must auto-enable lowEndMode');
    assert.strictEqual(sbMem.windowObj.ThemeManager.settings.thermalSafe, false, 'Android must not auto-enable iOS thermalSafe');
    assert.strictEqual(sbMem.body.classList.contains('low-end-mode'), true, 'body.low-end-mode class must be applied');
    assert.strictEqual(sbMem.settingInputs['setting-lowEndMode'].checked, true, '#setting-lowEndMode checkbox must be checked');

    // Case 2: High memory/cores but Mali-G52 GPU -> detected via one-shot WebGL probe and context immediately lost
    const sbGpu = createThemeSandbox({
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Redmi 13) AppleWebKit/537.36 Chrome/126.0 Mobile Safari/537.36',
        deviceMemory: 8,
        hardwareConcurrency: 8,
        webglRenderer: 'ANGLE (ARM, Mali-G52 MC2, OpenGL ES 3.2)'
    });
    sbGpu.windowObj.ThemeManager.loadSettings();
    assert.strictEqual(sbGpu.windowObj.ThemeManager.settings.lowEndMode, true, 'Mali-G52 GPU must auto-enable lowEndMode');
    assert.strictEqual(sbGpu.webglStats.getContextCalls, 1, 'WebGL GPU probe must run once');
    assert.strictEqual(sbGpu.webglStats.loseContextCalls, 1, 'WebGL GPU probe must immediately release context via WEBGL_lose_context');

    // Case 3: Flagship Android stays full graphics until FPS drops >= 1.5s below 23 FPS
    const sbFast = createThemeSandbox({
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8 Pro) AppleWebKit/537.36 Chrome/126.0 Mobile Safari/537.36',
        deviceMemory: 12,
        hardwareConcurrency: 8,
        webglRenderer: 'Mali-G715'
    });
    sbFast.windowObj.ThemeManager.loadSettings();
    assert.strictEqual(sbFast.windowObj.ThemeManager.settings.lowEndMode, false, 'Flagship Android should default to lowEndMode=false');
    assert.strictEqual(sbFast.webglStats.loseContextCalls, 1, 'Probe context released on flagship too');

    // Simulate ~14 FPS during active #screen-game animation for 2.2s (e.g., PiP video call active)
    let triggered = false;
    for (let i = 0; i < 35; i++) {
        if (sbFast.windowObj.ThemeManager.recordGameAnimationFrame(1000 + i * 70)) {
            triggered = true;
        }
    }
    assert.strictEqual(triggered, true, 'FPS watchdog must trigger after >=1.5s below 23 FPS on #screen-game');
    assert.strictEqual(sbFast.body.classList.contains('low-end-mode'), true, 'FPS watchdog must enable body.low-end-mode');
    assert.strictEqual(sbFast.toasts.length, 1, 'FPS watchdog must show one-time toast');
    assert.strictEqual(sbFast.toasts[0].msg, 'Включена лёгкая графика для плавности');

    // Case 4: User explicitly opted out (stored.lowEndMode === false) -> neither auto-detect nor FPS watchdog overrides it
    const sbOptOut = createThemeSandbox({
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Redmi 13) AppleWebKit/537.36 Chrome/126.0 Mobile Safari/537.36',
        deviceMemory: 4,
        hardwareConcurrency: 4,
        webglRenderer: 'Mali-G52 MC2',
        storedSettings: { lowEndMode: false }
    });
    sbOptOut.windowObj.ThemeManager.loadSettings();
    assert.strictEqual(sbOptOut.windowObj.ThemeManager.settings.lowEndMode, false, 'Explicit stored lowEndMode=false must be respected');
    for (let i = 0; i < 40; i++) {
        sbOptOut.windowObj.ThemeManager.recordGameAnimationFrame(1000 + i * 80);
    }
    assert.strictEqual(sbOptOut.windowObj.ThemeManager.settings.lowEndMode, false, 'FPS watchdog must respect explicit user opt-out');
}

async function testLowEndModeDisablesWebGLAndSyncsControls() {
    const sb = createThemeSandbox({
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/126.0 Mobile Safari/537.36',
        deviceMemory: 8,
        hardwareConcurrency: 8,
        webglRenderer: 'Mali-G715'
    });
    sb.windowObj.ThemeManager.loadSettings();
    vm.runInContext(BG_LOGIC_SRC, sb.ctx, { filename: 'logic.js' });
    vm.runInContext(BG_UI_SRC, sb.ctx, { filename: 'ui.js' });

    let created3D = 0;
    let disposed3D = 0;
    sb.windowObj.BackgammonDice3D = class FakeDice3D {
        constructor(stage) { created3D += 1; this.stage = stage; this.canvas = {}; this.disposed = false; }
        isReady() { return !this.disposed; }
        attachTo() {}
        setContextLostCallback() {}
        renderSettled() { return true; }
        clear() {}
        dispose() { this.disposed = true; disposed3D += 1; }
    };

    const stage = createMockElement('div');
    const surface = createMockElement('div');
    surface.classList.add('bg-dice-surface', 'visible');
    const wrapper = createMockElement('div');
    wrapper.querySelector = (sel) => {
        if (sel === '.bg-dice-roll-stage') return stage;
        if (sel === '.bg-dice-surface') return surface;
        if (sel === '.bg-board') return { getBoundingClientRect: () => ({ width: 340, height: 300 }) };
        return null;
    };

    // Start in normal mode -> creates 3D dice
    const okBefore = vm.runInContext(
        `bgSyncSettledWebGLDice(__w, { status: 'playing' }, [{ value: 4, used: false, color: 'white' }, { value: 2, used: false, color: 'white' }])`,
        Object.assign(sb.ctx, { __w: wrapper })
    );
    assert.strictEqual(okBefore, true);
    assert.strictEqual(created3D, 1);

    // Toggle lowEndMode via Backgammon menu handler -> disposes 3D dice & syncs settings.php switch
    sb.windowObj.bgToggleLowEndMode(true);
    assert.strictEqual(disposed3D, 1, 'Enabling lowEndMode must dispose existing BackgammonDice3D instance');
    assert.strictEqual(sb.body.classList.contains('low-end-mode'), true, 'body.low-end-mode toggled on');
    assert.strictEqual(sb.settingInputs['setting-lowEndMode'].checked, true, 'settings.php switch synced from Backgammon menu');

    // Menu display screen renders checked switch for Лёгкая графика
    sb.windowObj._bgMenuScreen = 'display';
    sb.windowObj._bgRulesOpen = false;
    const menuHtml = vm.runInContext(`renderBgMenuOverlayContent({ is_host: true }, 'Белые')`, sb.ctx);
    assert.ok(menuHtml.includes('id="bg-setting-lowEndMode"'), 'Backgammon display menu has lowEndMode switch');
    assert.ok(menuHtml.includes('Лёгкая графика'), 'Backgammon display menu has Лёгкая графика label');
    assert.ok(menuHtml.includes('bgToggleLowEndMode(this.checked)'), 'Backgammon display menu invokes bgToggleLowEndMode');
    assert.ok(/id="bg-setting-lowEndMode"[^>]*checked/.test(menuHtml), 'Backgammon display menu switch reflects checked state');

    // In low-end-mode, bgSyncSettledWebGLDice must NOT recreate BackgammonDice3D and keeps 2D surface visible
    const okAfter = vm.runInContext(
        `bgSyncSettledWebGLDice(__w, { status: 'playing' }, [{ value: 6, used: false, color: 'white' }, { value: 1, used: false, color: 'white' }])`,
        sb.ctx
    );
    assert.strictEqual(okAfter, false, 'WebGL dice must stay disabled in low-end-mode');
    assert.strictEqual(created3D, 1, 'No new BackgammonDice3D created in low-end-mode');
    assert.strictEqual(surface.classList.contains('is-animating-hidden'), false, '2D dice surface must remain visible in low-end-mode');

    // Rolling dice in low-end-mode uses 2D surface without spawning WebGL or CSS 3D cubes
    const rollCtrl = vm.runInContext(
        `bgStartContinuousDiceRoll(__w, { count: 2, mode: 'playing', dieColors: ['white', 'white'], initialValues: [6, 3], skipDeferredFlush: true })`,
        sb.ctx
    );
    assert.strictEqual(created3D, 1, '2D roll in low-end-mode must not instantiate WebGL BackgammonDice3D');
    assert.ok(surface.innerHTML.includes('bg-die'), '2D roll renders .bg-die inside .bg-dice-surface');
    assert.strictEqual(stage.innerHTML, '', '2D roll does not build 3D stage elements');
    await rollCtrl.finished;
    assert.ok(surface.innerHTML.includes('die-6') && surface.innerHTML.includes('die-3'), '2D roll settles onto rolled dice values');

    // Toggling off via global toggleSetting syncs back
    sb.windowObj.toggleSetting('lowEndMode', false);
    assert.strictEqual(sb.body.classList.contains('low-end-mode'), false);
    assert.strictEqual(sb.settingInputs['setting-lowEndMode'].checked, false);
}

async function testCheckerFlightNoStyleWidthHeightMutationAndLowEndDuration() {
    const sb = createThemeSandbox({
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Redmi 13) AppleWebKit/537.36 Chrome/126.0 Mobile Safari/537.36',
        deviceMemory: 4
    });
    sb.windowObj.ThemeManager.loadSettings();
    vm.runInContext(BG_LOGIC_SRC, sb.ctx, { filename: 'logic.js' });
    vm.runInContext(BG_UI_SRC, sb.ctx, { filename: 'ui.js' });

    const rafQueue = [];
    sb.windowObj.requestAnimationFrame = (cb) => {
        rafQueue.push(cb);
        return rafQueue.length;
    };

    const animLayer = createMockElement('div');
    let widthMutations = 0;
    let heightMutations = 0;
    let lastFlyer = null;

    const origCreate = sb.document.createElement.bind(sb.document);
    sb.document.createElement = (tag) => {
        const el = origCreate(tag);
        let _w = '';
        let _h = '';
        let _t = '';
        el.style = {
            get width() { return _w; },
            set width(v) { widthMutations += 1; _w = v; },
            get height() { return _h; },
            set height(v) { heightMutations += 1; _h = v; },
            get transform() { return _t; },
            set transform(v) { _t = v; }
        };
        lastFlyer = el;
        return el;
    };

    const wrapper = createMockElement('div');
    wrapper.querySelector = (sel) => {
        if (sel === '.bg-anim-layer') return animLayer;
        if (sel === '.bg-board') return { getBoundingClientRect: () => ({ width: 340, height: 300 }) };
        return null;
    };

    // Start flight with different start & target dimensions (like bear-off)
    const flightPromise = vm.runInContext(
        `bgAnimateCheckerFlight(__w, { from: 0, to: 'off', player: 'white' }, { left: 40, top: 220, width: 28, height: 28 }, { left: 310, top: 60, width: 22, height: 8 }, null, {})`,
        Object.assign(sb.ctx, { __w: wrapper })
    );

    const dur = Number(lastFlyer.dataset.animDuration);
    assert.ok(dur >= 200 && dur <= 240, `Low-end checker flight duration should be 200..240ms, got ${dur}`);
    assert.strictEqual(widthMutations, 1, 'flyer.style.width should be set once before rAF');
    assert.strictEqual(heightMutations, 1, 'flyer.style.height should be set once before rAF');

    // Step through frames
    const times = [100, 160, 220, 360];
    for (const t of times) {
        const cb = rafQueue.shift();
        if (cb) cb(t);
    }
    await flightPromise;

    assert.strictEqual(widthMutations, 1, 'flyer.style.width must NOT mutate inside requestAnimationFrame');
    assert.strictEqual(heightMutations, 1, 'flyer.style.height must NOT mutate inside requestAnimationFrame');
    assert.ok(/translate3d\([^)]+\)\s+scale\([^,]+,\s*[^)]+\)/.test(lastFlyer.style.transform), `Expected translate3d + scale(sx, sy), got ${lastFlyer.style.transform}`);
}

function testStaticCSSAndCodeContracts() {
    // No drop-shadow or mask on .bg-checker / .bg-point in backgammon.css
    assert.ok(!/filter\s*:\s*drop-shadow/i.test(BG_CSS_SRC), 'backgammon.css must not contain filter: drop-shadow');
    assert.ok(!/-webkit-mask\s*:/i.test(BG_CSS_SRC), 'backgammon.css must not contain -webkit-mask');
    assert.ok(!/\bmask\s*:/i.test(BG_CSS_SRC), 'backgammon.css must not contain mask:');
    assert.ok(!/clip-path\s*:\s*inset\(0\s+round\s+11px\)/i.test(BG_CSS_SRC), '.bg-board must not have clip-path: inset(0 round 11px)');
    assert.ok(!/transition-property\s*:\s*filter/i.test(BG_CSS_SRC), '.bg-point must not transition filter');

    // Low-end checker themes use radial-gradient for all 4 themes
    assert.ok(BG_CSS_SRC.includes('body.low-end-mode .bg-wrapper'), 'low-end-mode default classic theme CSS present');
    assert.ok(BG_CSS_SRC.includes('body.low-end-mode .bg-wrapper[data-checker-theme="ruby"]'), 'low-end-mode ruby theme CSS present');
    assert.ok(BG_CSS_SRC.includes('body.low-end-mode .bg-wrapper[data-checker-theme="amber"]'), 'low-end-mode amber theme CSS present');
    assert.ok(BG_CSS_SRC.includes('body.low-end-mode .bg-wrapper[data-checker-theme="emerald"]'), 'low-end-mode emerald theme CSS present');

    // Global low-end-mode CSS in base.css and components.css
    assert.ok(BASE_CSS_SRC.includes('body.low-end-mode'), 'base.css defines body.low-end-mode rules');
    assert.ok(COMPONENTS_CSS_SRC.includes('body.low-end-mode .voice-dock-capsule'), 'components.css defines VoiceDock low-end-mode rules');

    // bgAnimateCheckerFlight must not mutate style.width or style.height inside stepFrame
    const flightMatch = BG_UI_SRC.match(/function bgAnimateCheckerFlight[\s\S]*?^\}/m);
    assert.ok(flightMatch, 'bgAnimateCheckerFlight found in ui.js');
    const stepFrameMatch = flightMatch[0].match(/const stepFrame = \(now\) => \{[\s\S]*?\n\s*\};/);
    assert.ok(stepFrameMatch, 'stepFrame found in bgAnimateCheckerFlight');
    assert.ok(!/\.style\.width\s*=/.test(stepFrameMatch[0]), 'stepFrame must not mutate style.width');
    assert.ok(!/\.style\.height\s*=/.test(stepFrameMatch[0]), 'stepFrame must not mutate style.height');

    // dice3d.js perf settings
    assert.ok(BG_DICE3D_SRC.includes('preserveDrawingBuffer: false'), 'dice3d.js must set preserveDrawingBuffer: false');
    assert.ok(BG_DICE3D_SRC.includes('buildRoundedCubeGeometry(9, 0.25)'), 'dice3d.js must use subdiv=9');
    assert.ok(BG_DICE3D_SRC.includes('attempt < 4'), 'dice3d.js simulateCannonRoll must cap attempts at 4');
    assert.ok(BG_DICE3D_SRC.includes('1.75 : 2.0'), 'dice3d.js must cap DPR at 1.75 (Android) / 2.0');

    // settings.php switch
    assert.ok(SETTINGS_PHP_SRC.includes('id="setting-lowEndMode"'), 'settings.php must include #setting-lowEndMode');
    assert.ok(SETTINGS_PHP_SRC.includes('Лёгкая графика'), 'settings.php must include title Лёгкая графика');
    assert.ok(SETTINGS_PHP_SRC.includes("toggleSetting('lowEndMode', this.checked)"), 'settings.php must bind toggleSetting lowEndMode');
}

(async () => {
    testIOSKeepsThermalSafeAnd3DDice();
    testAndroidLowEndAutoDetection();
    await testLowEndModeDisablesWebGLAndSyncsControls();
    await testCheckerFlightNoStyleWidthHeightMutationAndLowEndDuration();
    testStaticCSSAndCodeContracts();
    console.log('ALL low_end_mode_and_backgammon_perf_test CHECKS PASSED');
})().catch((err) => {
    console.error(err);
    process.exit(1);
});
