const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');
const { performance } = require('perf_hooks');

const ROOT = path.resolve(__dirname, '..');
const THEME_MGR_SRC = fs.readFileSync(path.join(ROOT, 'js/modules/theme-manager.js'), 'utf8');
const BG_LOGIC_SRC = fs.readFileSync(path.join(ROOT, 'js/games/backgammon/logic.js'), 'utf8');
const BG_UI_SRC = fs.readFileSync(path.join(ROOT, 'js/games/backgammon/ui.js'), 'utf8');
const BG_DICE3D_SRC = fs.readFileSync(path.join(ROOT, 'js/games/backgammon/dice3d.js'), 'utf8');
const CANNON_SRC = fs.readFileSync(path.join(ROOT, 'js/games/backgammon/cannon-es.min.js'), 'utf8');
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

function parseHtmlIntoNode(node, createElFn) {
    node.children = [];
    const html = String(node._innerHTML || '');
    const tokenRe = /<(div|span|button|i|b|label|input|canvas)([^>]*)>|<\/(div|span|button|i|b|label|canvas)>/gi;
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
        const el = createElFn(tag);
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

function createMockElement(tag = 'div', id = '', parseChildren = false) {
    const cl = createClassList();
    const attrs = {};
    const el = {
        tagName: String(tag).toUpperCase(),
        id,
        type: tag === 'input' ? 'checkbox' : '',
        checked: false,
        style: {},
        dataset: {},
        attributes: attrs,
        children: [],
        parentNode: null,
        classList: cl,
        textContent: '',
        _innerHTML: '',
        _innerHtmlWriteCount: 0,
        get className() { return cl.toArray().join(' '); },
        set className(val) {
            cl.toArray().forEach(c => cl.remove(c));
            String(val || '').split(/\s+/).filter(Boolean).forEach(c => cl.add(c));
        },
        get innerHTML() { return this._innerHTML; },
        set innerHTML(val) {
            this._innerHtmlWriteCount += 1;
            this._innerHTML = String(val || '');
            if (parseChildren) {
                parseHtmlIntoNode(this, (t) => createMockElement(t, '', true));
            }
        },
        getAttribute(k) {
            if (k === 'id') return this.id || null;
            if (k === 'class') return this.className || null;
            return Object.prototype.hasOwnProperty.call(attrs, k) ? attrs[k] : null;
        },
        setAttribute(k, v) { attrs[k] = String(v); },
        appendChild(child) {
            if (child.parentNode && Array.isArray(child.parentNode.children)) {
                const oldIdx = child.parentNode.children.indexOf(child);
                if (oldIdx !== -1) child.parentNode.children.splice(oldIdx, 1);
            }
            child.parentNode = this;
            this.children.push(child);
            return child;
        },
        removeChild(child) {
            const idx = this.children.indexOf(child);
            if (idx !== -1) {
                this.children.splice(idx, 1);
                child.parentNode = null;
            }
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
        removeEventListener() {},
        querySelectorAll(selector) {
            if (!parseChildren) return [];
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
            if (!parseChildren) return null;
            const sub = selector.split(',')[0].trim();
            const isLastChild = sub.endsWith(':last-child');
            const clean = isLastChild ? sub.slice(0, -11) : sub;
            const list = this.querySelectorAll(clean);
            if (list.length === 0) return null;
            return isLastChild ? list[list.length - 1] : list[0];
        },
        getBoundingClientRect() { return { left: 10, top: 20, width: 320, height: 380 }; }
    };
    return el;
}

function createThemeSandbox(opts = {}) {
    const parseChildren = Boolean(opts.parseChildren);
    const storageMap = new Map();
    if (opts.storedSettings) {
        storageMap.set('pgb_settings', JSON.stringify(opts.storedSettings));
    }
    const body = createMockElement('body', '', parseChildren);
    const docEl = createMockElement('html', '', parseChildren);
    const gameScreen = createMockElement('div', 'screen-game', parseChildren);
    const gameArea = createMockElement('div', 'game-area', parseChildren);
    if (opts.gameScreenActive !== false) {
        gameScreen.classList.add('screen', 'active-screen');
    } else {
        gameScreen.classList.add('screen');
    }

    const settingInputs = {
        'setting-lowEndMode': createMockElement('input', 'setting-lowEndMode', parseChildren),
        'setting-thermalSafe': createMockElement('input', 'setting-thermalSafe', parseChildren),
        'setting-noAnimations': createMockElement('input', 'setting-noAnimations', parseChildren),
        'screen-game': gameScreen,
        'game-area': gameArea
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
        head: createMockElement('head', '', parseChildren),
        getElementById(id) {
            if (settingInputs[id]) return settingInputs[id];
            if (parseChildren) return gameArea.querySelector(`#${id}`);
            return null;
        },
        querySelector(sel) {
            if (sel === '.screen.active-screen') {
                return gameScreen.classList.contains('active-screen') ? gameScreen : null;
            }
            if (parseChildren) return gameArea.querySelector(sel);
            return null;
        },
        querySelectorAll(sel) {
            if (parseChildren) return gameArea.querySelectorAll(sel);
            return [];
        },
        createElement(tag) {
            const el = createMockElement(tag, '', parseChildren);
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
        performance: { now: () => performance.now() },
        devicePixelRatio: opts.dpr || 2
    };
    windowObj.window = windowObj;
    windowObj.globalThis = windowObj;

    const ctx = vm.createContext(windowObj);
    vm.runInContext(THEME_MGR_SRC, ctx, { filename: 'theme-manager.js' });

    return { ctx, windowObj, document, body, gameArea, settingInputs, storageMap, webglStats, toasts, gameScreen };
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
    for (let i = 0; i < 50; i++) {
        sb.windowObj.ThemeManager.recordGameAnimationFrame(1000 + i * 100);
    }
    assert.strictEqual(sb.windowObj.ThemeManager.settings.lowEndMode, false, 'FPS watchdog must not activate lowEndMode on iPhone');
}

function testAndroidLowEndAutoDetection() {
    // Case 1: Redmi 13 (Mali-G52, 6 GB RAM, 8 cores) -> full 3D graphics (lowEndMode === false)
    const sbRedmi13 = createThemeSandbox({
        userAgent: 'Mozilla/5.0 (Linux; Android 14; 24049RN28L Build/UP1A.231005.007) AppleWebKit/537.36 Chrome/126.0 Mobile Safari/537.36',
        deviceMemory: 6,
        hardwareConcurrency: 8,
        webglRenderer: 'ANGLE (ARM, Mali-G52 MC2, OpenGL ES 3.2)'
    });
    sbRedmi13.windowObj.ThemeManager.loadSettings();
    assert.strictEqual(sbRedmi13.windowObj.ThemeManager.settings.lowEndMode, false, 'Redmi 13 (Mali-G52, 6GB, 8 cores) must keep lowEndMode=false');
    assert.strictEqual(sbRedmi13.windowObj.ThemeManager.settings.thermalSafe, false, 'Android must not auto-enable iOS thermalSafe');
    assert.strictEqual(sbRedmi13.body.classList.contains('low-end-mode'), false, 'Redmi 13 must NOT have body.low-end-mode');
    assert.strictEqual(sbRedmi13.webglStats.getContextCalls, 1, 'WebGL GPU probe runs once');
    assert.strictEqual(sbRedmi13.webglStats.loseContextCalls, 1, 'WebGL GPU probe immediately releases context');

    // Verify 3D dice (BackgammonDice3D) work on Redmi 13 profile
    vm.runInContext(BG_LOGIC_SRC, sbRedmi13.ctx, { filename: 'logic.js' });
    vm.runInContext(BG_UI_SRC, sbRedmi13.ctx, { filename: 'ui.js' });
    let redmi3DCreated = 0;
    let redmi3DRendered = 0;
    sbRedmi13.windowObj.BackgammonDice3D = class FakeDice3D {
        constructor(stage) { redmi3DCreated += 1; this.stage = stage; this.canvas = {}; }
        isReady() { return true; }
        attachTo() {}
        setContextLostCallback() {}
        renderSettled() { redmi3DRendered += 1; return true; }
        clear() {}
        dispose() {}
    };
    const rStage = createMockElement('div');
    const rSurface = createMockElement('div');
    const rWrapper = createMockElement('div');
    rWrapper.querySelector = (sel) => (sel === '.bg-dice-roll-stage' ? rStage : sel === '.bg-dice-surface' ? rSurface : null);
    const redmiOk = vm.runInContext(
        `bgSyncSettledWebGLDice(__rw, { status: 'playing' }, [{ value: 6, used: false, color: 'white' }, { value: 2, used: false, color: 'white' }])`,
        Object.assign(sbRedmi13.ctx, { __rw: rWrapper })
    );
    assert.strictEqual(redmiOk, true, 'Redmi 13 must render 3D WebGL dice');
    assert.strictEqual(redmi3DCreated, 1, 'BackgammonDice3D must be instantiated on Redmi 13');
    assert.strictEqual(redmi3DRendered, 1, '3D dice must render on Redmi 13');

    // Case 2: 4 GB RAM + Mali-G57, Adreno 61x, Mali-G310, PowerVR GE8320 also keep full 3D graphics
    for (const cfg of [
        { deviceMemory: 4, hardwareConcurrency: 8, webglRenderer: 'Mali-G52 MC2' },
        { deviceMemory: 4, hardwareConcurrency: 8, webglRenderer: 'Mali-G57 MC2' },
        { deviceMemory: 4, hardwareConcurrency: 8, webglRenderer: 'Mali-G310' },
        { deviceMemory: 4, hardwareConcurrency: 8, webglRenderer: 'PowerVR Rogue GE8320' },
        { deviceMemory: 4, hardwareConcurrency: 8, webglRenderer: 'Adreno (TM) 610' },
        { deviceMemory: 6, hardwareConcurrency: 8, webglRenderer: 'Adreno (TM) 618' }
    ]) {
        const sbMid = createThemeSandbox(cfg);
        sbMid.windowObj.ThemeManager.loadSettings();
        assert.strictEqual(
            sbMid.windowObj.ThemeManager.settings.lowEndMode,
            false,
            `Mid-range Android (${cfg.webglRenderer}, ${cfg.deviceMemory}GB) must keep lowEndMode=false`
        );
    }

    // Case 3: Truly weak/old hardware -> auto-enables lowEndMode = true
    for (const weakCfg of [
        { label: 'deviceMemory=2', deviceMemory: 2, hardwareConcurrency: 4, webglRenderer: 'Mali-G52 MC2' },
        { label: 'hardwareConcurrency=2', deviceMemory: 4, hardwareConcurrency: 2, webglRenderer: 'Mali-G52 MC2' },
        { label: 'saveData=true', deviceMemory: 6, hardwareConcurrency: 8, connection: { saveData: true }, webglRenderer: 'Mali-G715' },
        { label: 'Mali-T720', deviceMemory: 4, hardwareConcurrency: 4, webglRenderer: 'Mali-T720' },
        { label: 'Mali-T720MP2', deviceMemory: 4, hardwareConcurrency: 4, webglRenderer: 'Mali-T720MP2' },
        { label: 'Mali-400', deviceMemory: 4, hardwareConcurrency: 4, webglRenderer: 'Mali-400 MP' },
        { label: 'Mali-400MP2', deviceMemory: 4, hardwareConcurrency: 4, webglRenderer: 'Mali-400MP2' },
        { label: 'Mali-G31', deviceMemory: 4, hardwareConcurrency: 4, webglRenderer: 'Mali-G31' },
        { label: 'Mali-G31MP2', deviceMemory: 4, hardwareConcurrency: 4, webglRenderer: 'Mali-G31MP2' },
        { label: 'Adreno 505', deviceMemory: 4, hardwareConcurrency: 8, webglRenderer: 'Adreno (TM) 505' },
        { label: 'Adreno 405', deviceMemory: 4, hardwareConcurrency: 4, webglRenderer: 'Adreno (TM) 405' },
        { label: 'PowerVR GE8100', deviceMemory: 4, hardwareConcurrency: 4, webglRenderer: 'PowerVR GE8100' },
        { label: 'PowerVR Rogue GE8100', deviceMemory: 4, hardwareConcurrency: 4, webglRenderer: 'PowerVR Rogue GE8100' },
        { label: 'PowerVR SGX', deviceMemory: 4, hardwareConcurrency: 4, webglRenderer: 'PowerVR SGX 544MP2' },
        { label: 'SwiftShader', deviceMemory: 8, hardwareConcurrency: 8, webglRenderer: 'Google SwiftShader' }
    ]) {
        const sbWeak = createThemeSandbox(weakCfg);
        sbWeak.windowObj.ThemeManager.loadSettings();
        assert.strictEqual(
            sbWeak.windowObj.ThemeManager.settings.lowEndMode,
            true,
            `Weak hardware (${weakCfg.label}) must auto-enable lowEndMode=true`
        );
        assert.strictEqual(sbWeak.body.classList.contains('low-end-mode'), true, `body.low-end-mode applied for ${weakCfg.label}`);
    }

    // Case 4: FPS watchdog ignores isolated hitches (< 35 frames) and mild dips (>= 18 FPS),
    // and only triggers on sustained emergency lag (< 18 FPS for >= 2.5s AND >= 35 frames)
    const sbWatch = createThemeSandbox({
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Redmi 13) AppleWebKit/537.36 Chrome/126.0 Mobile Safari/537.36',
        deviceMemory: 6,
        hardwareConcurrency: 8,
        webglRenderer: 'Mali-G52 MC2'
    });
    sbWatch.windowObj.ThemeManager.loadSettings();
    assert.strictEqual(sbWatch.windowObj.ThemeManager.settings.lowEndMode, false);

    // 10 single-frame hitches of 380ms (3.8s total, but only 10 frames < 35) -> must NOT trigger
    for (let i = 0; i <= 10; i++) {
        sbWatch.windowObj.ThemeManager.recordGameAnimationFrame(1000 + i * 380);
    }
    assert.strictEqual(sbWatch.windowObj.ThemeManager.settings.lowEndMode, false, 'Isolated sparse hitches (<35 frames) must NOT trigger FPS watchdog');

    // Mild 20 FPS dip (50ms/frame for 3.0s = 60 frames, above 18 FPS) -> must NOT trigger
    for (let i = 0; i <= 60; i++) {
        sbWatch.windowObj.ThemeManager.recordGameAnimationFrame(10000 + i * 50);
    }
    assert.strictEqual(sbWatch.windowObj.ThemeManager.settings.lowEndMode, false, '20 FPS (>= 18 FPS) must NOT trigger FPS watchdog');

    // Sustained ~14 FPS emergency lag (72ms/frame): after 36 frames = 2592ms (>= 2.5s & >= 35 frames) -> triggers
    let triggered = false;
    for (let i = 0; i <= 40; i++) {
        if (sbWatch.windowObj.ThemeManager.recordGameAnimationFrame(20000 + i * 72)) {
            triggered = true;
            break;
        }
    }
    assert.strictEqual(triggered, true, 'FPS watchdog must trigger after >=2.5s and >=35 frames below 18 FPS');
    assert.strictEqual(sbWatch.body.classList.contains('low-end-mode'), true, 'FPS watchdog enables body.low-end-mode');
    assert.strictEqual(sbWatch.toasts.length, 1, 'FPS watchdog shows one-time toast');
    assert.strictEqual(sbWatch.toasts[0].msg, 'Включена лёгкая графика для плавности');

    // Case 5: User explicitly opted out (stored.lowEndMode === false) -> respected even on weak GPU + low FPS
    const sbOptOut = createThemeSandbox({
        userAgent: 'Mozilla/5.0 (Linux; Android 10; OldPhone) AppleWebKit/537.36 Chrome/110.0 Mobile Safari/537.36',
        deviceMemory: 2,
        hardwareConcurrency: 2,
        webglRenderer: 'Mali-T720',
        storedSettings: { lowEndMode: false }
    });
    sbOptOut.windowObj.ThemeManager.loadSettings();
    assert.strictEqual(sbOptOut.windowObj.ThemeManager.settings.lowEndMode, false, 'Explicit stored lowEndMode=false must be respected');
    for (let i = 0; i <= 45; i++) {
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

    const okBefore = vm.runInContext(
        `bgSyncSettledWebGLDice(__w, { status: 'playing' }, [{ value: 4, used: false, color: 'white' }, { value: 2, used: false, color: 'white' }])`,
        Object.assign(sb.ctx, { __w: wrapper })
    );
    assert.strictEqual(okBefore, true);
    assert.strictEqual(created3D, 1);

    sb.windowObj.bgToggleLowEndMode(true);
    assert.strictEqual(disposed3D, 1, 'Enabling lowEndMode must dispose existing BackgammonDice3D instance');
    assert.strictEqual(sb.body.classList.contains('low-end-mode'), true, 'body.low-end-mode toggled on');
    assert.strictEqual(sb.settingInputs['setting-lowEndMode'].checked, true, 'settings.php switch synced from Backgammon menu');

    sb.windowObj._bgMenuScreen = 'display';
    sb.windowObj._bgRulesOpen = false;
    const menuHtml = vm.runInContext(`renderBgMenuOverlayContent({ is_host: true }, 'Белые')`, sb.ctx);
    assert.ok(menuHtml.includes('id="bg-setting-lowEndMode"'), 'Backgammon display menu has lowEndMode switch');
    assert.ok(menuHtml.includes('Лёгкая графика'), 'Backgammon display menu has Лёгкая графика label');
    assert.ok(menuHtml.includes('bgToggleLowEndMode(this.checked)'), 'Backgammon display menu invokes bgToggleLowEndMode');
    assert.ok(/id="bg-setting-lowEndMode"[^>]*checked/.test(menuHtml), 'Backgammon display menu switch reflects checked state');

    const okAfter = vm.runInContext(
        `bgSyncSettledWebGLDice(__w, { status: 'playing' }, [{ value: 6, used: false, color: 'white' }, { value: 1, used: false, color: 'white' }])`,
        sb.ctx
    );
    assert.strictEqual(okAfter, false, 'WebGL dice must stay disabled in low-end-mode');
    assert.strictEqual(created3D, 1, 'No new BackgammonDice3D created in low-end-mode');
    assert.strictEqual(surface.classList.contains('is-animating-hidden'), false, '2D dice surface must remain visible in low-end-mode');

    const rollCtrl = vm.runInContext(
        `bgStartContinuousDiceRoll(__w, { count: 2, mode: 'playing', dieColors: ['white', 'white'], initialValues: [6, 3], skipDeferredFlush: true })`,
        sb.ctx
    );
    assert.strictEqual(created3D, 1, '2D roll in low-end-mode must not instantiate WebGL BackgammonDice3D');
    assert.ok(surface.innerHTML.includes('bg-die'), '2D roll renders .bg-die inside .bg-dice-surface');
    assert.strictEqual(stage.innerHTML, '', '2D roll does not build 3D stage elements');
    await rollCtrl.finished;
    assert.ok(surface.innerHTML.includes('die-6') && surface.innerHTML.includes('die-3'), '2D roll settles onto rolled dice values');

    sb.windowObj.toggleSetting('lowEndMode', false);
    assert.strictEqual(sb.body.classList.contains('low-end-mode'), false);
    assert.strictEqual(sb.settingInputs['setting-lowEndMode'].checked, false);
}

async function testCheckerFlightNoStyleWidthHeightMutationAndLowEndDuration() {
    const sb = createThemeSandbox({
        userAgent: 'Mozilla/5.0 (Linux; Android 11; Budget) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36',
        deviceMemory: 2,
        webglRenderer: 'Mali-T720'
    });
    sb.windowObj.ThemeManager.loadSettings();
    assert.strictEqual(sb.windowObj.ThemeManager.settings.lowEndMode, true);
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

    const flightPromise = vm.runInContext(
        `bgAnimateCheckerFlight(__w, { from: 0, to: 'off', player: 'white' }, { left: 40, top: 220, width: 28, height: 28 }, { left: 310, top: 60, width: 22, height: 8 }, null, {})`,
        Object.assign(sb.ctx, { __w: wrapper })
    );

    const dur = Number(lastFlyer.dataset.animDuration);
    assert.ok(dur >= 200 && dur <= 240, `Low-end checker flight duration should be 200..240ms, got ${dur}`);
    assert.strictEqual(widthMutations, 1, 'flyer.style.width should be set once before rAF');
    assert.strictEqual(heightMutations, 1, 'flyer.style.height should be set once before rAF');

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

async function testPersistentBoardDOMAndFastSelectionRender() {
    const sb = createThemeSandbox({
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Redmi 13) AppleWebKit/537.36 Chrome/126.0 Mobile Safari/537.36',
        deviceMemory: 6,
        hardwareConcurrency: 8,
        webglRenderer: 'ANGLE (ARM, Mali-G52 MC2, OpenGL ES 3.2)',
        parseChildren: true
    });
    sb.windowObj.ThemeManager.loadSettings();
    assert.strictEqual(sb.windowObj.ThemeManager.settings.lowEndMode, false, 'Redmi 13 runs full 3D mode');

    vm.runInContext(BG_LOGIC_SRC, sb.ctx, { filename: 'logic.js' });
    vm.runInContext(BG_UI_SRC, sb.ctx, { filename: 'ui.js' });

    let canvasCreated = 0;
    let attachMoves = 0;
    sb.windowObj.BackgammonDice3D = class PersistentFakeDice3D {
        constructor(stageEl) {
            canvasCreated += 1;
            this.stageEl = stageEl;
            this.canvas = sb.document.createElement('canvas');
            this.canvas.className = 'bg-dice-webgl-canvas';
            this.disposed = false;
            stageEl.innerHTML = '';
            stageEl.appendChild(this.canvas);
        }
        isReady() { return !this.disposed; }
        attachTo(stageEl) {
            this.stageEl = stageEl;
            if (this.canvas.parentNode !== stageEl) {
                attachMoves += 1;
                stageEl.innerHTML = '';
                stageEl.appendChild(this.canvas);
            }
        }
        setContextLostCallback() {}
        renderSettled() { return true; }
        schedulePrewarm() {}
        clear() {}
        dispose() { this.disposed = true; this.canvas.remove(); }
    };
    sb.windowObj.CANNON = { World: function () {} };
    sb.windowObj.apiRequest = async () => ({ status: 'ok' });

    const board = Array(24).fill(null);
    board[23] = { player: 'white', count: 15 };
    board[11] = { player: 'black', count: 15 };

    const state = {
        matchId: 'm-dom-persist',
        board,
        turn: 'white',
        dice: [5, 3],
        movesLeft: [5, 3],
        status: 'playing',
        whiteOff: 0,
        blackOff: 0,
        headMoved: 0,
        isFirstTurn: { white: true, black: true },
        winner: null,
        version: 2,
        rollId: 1,
        startRollId: 1,
        lastRollBy: 'white',
        startingRolls: { white: 6, black: 2 },
        readyToStart: { white: true, black: true }
    };

    const res = {
        is_host: true,
        user: { id: 101 },
        room: {
            players: [
                { id: 101, first_name: 'Игрок 1' },
                { id: 202, first_name: 'Игрок 2' }
            ],
            game_state: state
        }
    };

    // Initial render builds skeleton ONCE
    sb.windowObj.render_backgammon(res, { force: true });

    const boardContainer = sb.gameArea.querySelector('.bg-board-container');
    const boardElBefore = sb.gameArea.querySelector('.bg-board');
    const stageElBefore = sb.gameArea.querySelector('.bg-dice-roll-stage');
    const canvasElBefore = sb.windowObj._bgDice3DInstance.canvas;
    assert.ok(boardContainer && boardElBefore && stageElBefore && canvasElBefore, 'Initial board & WebGL canvas mounted');
    assert.strictEqual(canvasCreated, 1, 'One BackgammonDice3D instance created');
    assert.strictEqual(canvasElBefore.parentNode, stageElBefore, 'WebGL canvas attached inside .bg-dice-roll-stage');

    const pointElsBefore = [];
    const checkersBeforeWrites = [];
    for (let i = 0; i < 24; i++) {
        const ptEl = sb.gameArea.querySelector(`[data-bg-point="${i}"]`);
        assert.ok(ptEl, `Point ${i} exists`);
        pointElsBefore.push(ptEl);
        checkersBeforeWrites.push(ptEl.querySelector('.checkers-container')._innerHtmlWriteCount);
    }
    const headCheckersBefore = pointElsBefore[23].querySelectorAll('.bg-checker');
    assert.strictEqual(headCheckersBefore.length, 15, 'Point 23 has 15 white checkers');
    assert.strictEqual(pointElsBefore[23].getAttribute('data-player'), 'white', 'Point 23 caches data-player="white"');
    assert.strictEqual(pointElsBefore[23].getAttribute('data-count'), '15', 'Point 23 caches data-count="15"');

    const containerWritesBeforeClick = boardContainer._innerHtmlWriteCount;
    assert.strictEqual(containerWritesBeforeClick, 1, 'Skeleton built via single innerHTML write');

    // Tap checker on point 23 (bgPointClick) -> must NOT rebuild board DOM or detach WebGL canvas, and must take < 3ms
    const t0 = performance.now();
    await sb.windowObj.bgPointClick(23);
    const clickRenderMs = performance.now() - t0;

    assert.strictEqual(boardContainer._innerHtmlWriteCount, containerWritesBeforeClick, 'bgPointClick must NOT touch boardContainer.innerHTML');
    assert.strictEqual(sb.gameArea.querySelector('.bg-board'), boardElBefore, '.bg-board DOM reference must stay identical');
    assert.strictEqual(sb.gameArea.querySelector('.bg-dice-roll-stage'), stageElBefore, '.bg-dice-roll-stage DOM reference must stay identical');
    assert.strictEqual(canvasElBefore.parentNode, stageElBefore, 'WebGL <canvas> must stay attached without re-parenting');
    assert.strictEqual(attachMoves, 0, 'WebGL <canvas> must never be moved/reattached across selection clicks');

    for (let i = 0; i < 24; i++) {
        assert.strictEqual(
            sb.gameArea.querySelector(`[data-bg-point="${i}"]`),
            pointElsBefore[i],
            `Point ${i} .bg-point-wrapper DOM node must remain the exact same object`
        );
        assert.strictEqual(
            pointElsBefore[i].querySelector('.checkers-container')._innerHtmlWriteCount,
            checkersBeforeWrites[i],
            `Point ${i} .checkers-container must NOT rewrite innerHTML on selection click`
        );
    }

    const headCheckersAfter = pointElsBefore[23].querySelectorAll('.bg-checker');
    assert.strictEqual(headCheckersAfter[0], headCheckersBefore[0], 'Individual checker DOM nodes remain identical');
    assert.strictEqual(pointElsBefore[23].classList.contains('bg-selected-point-top'), true, 'Point 23 marked selected');
    assert.strictEqual(pointElsBefore[18].classList.contains('bg-is-target-point'), true, 'Point 18 marked legal target (23-5)');
    assert.ok(pointElsBefore[18].querySelector('.bg-legal-target'), 'Point 18 renders .bg-legal-target overlay');
    assert.strictEqual(pointElsBefore[20].classList.contains('bg-is-target-point'), true, 'Point 20 marked legal target (23-3)');
    assert.strictEqual(pointElsBefore[15].classList.contains('bg-is-target-point'), true, 'Point 15 marked legal target (23-5-3)');
    assert.ok(clickRenderMs < 3, `Pure selection re-render took ${clickRenderMs.toFixed(3)}ms, expected < 3ms`);

    // Deselect and re-select quickly to verify sustained < 3ms performance and clean overlay removal
    const tDeselect0 = performance.now();
    await sb.windowObj.bgPointClick(23);
    const deselectMs = performance.now() - tDeselect0;
    assert.strictEqual(pointElsBefore[23].classList.contains('bg-selected-point-top'), false, 'Point 23 deselected');
    assert.strictEqual(pointElsBefore[18].querySelector('.bg-legal-target'), null, 'Legal target overlay cleanly removed');
    assert.ok(deselectMs < 3, `Pure deselection re-render took ${deselectMs.toFixed(3)}ms, expected < 3ms`);

    // Draft move from 23 -> 20: ONLY points 23 and 20 should rewrite .checkers-container
    await sb.windowObj.bgPointClick(23);
    await sb.windowObj.bgPointClick(20);
    assert.strictEqual(boardContainer._innerHtmlWriteCount, containerWritesBeforeClick, 'Draft move must NOT touch boardContainer.innerHTML');
    assert.strictEqual(sb.gameArea.querySelector('.bg-board'), boardElBefore, '.bg-board stays same object after draft move');
    assert.strictEqual(canvasElBefore.parentNode, stageElBefore, 'WebGL <canvas> stays attached after draft move');
    assert.strictEqual(pointElsBefore[23].getAttribute('data-count'), '14', 'Point 23 count decremented to 14');
    assert.strictEqual(pointElsBefore[20].getAttribute('data-count'), '1', 'Point 20 count incremented to 1');
    assert.strictEqual(pointElsBefore[20].getAttribute('data-player'), 'white', 'Point 20 player updated to white');
    for (let i = 0; i < 24; i++) {
        const delta = pointElsBefore[i].querySelector('.checkers-container')._innerHtmlWriteCount - checkersBeforeWrites[i];
        if (i === 23 || i === 20) {
            assert.strictEqual(delta, 1, `Changed point ${i} should update .checkers-container exactly once`);
        } else {
            assert.strictEqual(delta, 0, `Unchanged point ${i} must NOT update .checkers-container on move`);
        }
    }

    // Rematch/restart (same orientation) reuses skeleton & WebGL canvas, resets trays/board cleanly
    const rematchState = {
        ...state,
        matchId: 'm-dom-rematch',
        status: 'starting',
        dice: [],
        movesLeft: [],
        whiteOff: 0,
        blackOff: 0,
        version: 0,
        rollId: 0,
        startRollId: 0,
        startingRolls: { white: null, black: null },
        readyToStart: { white: false, black: false },
        board: (() => {
            const b = Array(24).fill(null);
            b[23] = { player: 'white', count: 15 };
            b[11] = { player: 'black', count: 15 };
            return b;
        })()
    };
    sb.windowObj.render_backgammon({
        ...res,
        room: { ...res.room, game_state: rematchState }
    }, { force: true, fromAction: true });
    assert.strictEqual(boardContainer._innerHtmlWriteCount, containerWritesBeforeClick, 'Rematch with same orientation must reuse board skeleton');
    assert.strictEqual(sb.gameArea.querySelector('.bg-board'), boardElBefore, '.bg-board stays same object after rematch');
    assert.strictEqual(pointElsBefore[23].getAttribute('data-count'), '15', 'Rematch restores 15 white checkers to head');
    assert.strictEqual(pointElsBefore[20].getAttribute('data-count'), '0', 'Rematch clears moved point 20');

    // Non-forced poll with identical signature must short-circuit without reading boardContainer.innerHTML
    let innerHtmlReadCount = 0;
    const origInnerHtmlDesc = Object.getOwnPropertyDescriptor(boardContainer, 'innerHTML');
    Object.defineProperty(boardContainer, 'innerHTML', {
        configurable: true,
        get() { innerHtmlReadCount += 1; return origInnerHtmlDesc.get.call(this); },
        set(v) { return origInnerHtmlDesc.set.call(this, v); }
    });
    sb.windowObj.render_backgammon({
        ...res,
        room: { ...res.room, game_state: rematchState }
    });
    assert.strictEqual(innerHtmlReadCount, 0, 'Unchanged poll must not read boardContainer.innerHTML');
    Object.defineProperty(boardContainer, 'innerHTML', origInnerHtmlDesc);

    // Flipping orientation (white -> black) DOES recreate skeleton with data-bg-flipped="1"
    const blackRes = {
        ...res,
        is_host: false,
        user: { id: 202 }
    };
    sb.windowObj.render_backgammon(blackRes, { force: true, clearDraft: true });
    assert.strictEqual(boardContainer._innerHtmlWriteCount, containerWritesBeforeClick + 1, 'Orientation flip recreates skeleton once');
    assert.strictEqual(sb.gameArea.querySelector('.bg-board-stage').getAttribute('data-bg-flipped'), '1', 'Flipped stage attribute updated');
    sb.windowObj.bgDisposeDice3D();
}

async function testDice3DPrewarmQueueInstantStart() {
    const mockGL = {
        VERTEX_SHADER: 0x8b31,
        FRAGMENT_SHADER: 0x8b30,
        COMPILE_STATUS: 0x8b81,
        LINK_STATUS: 0x8b82,
        ARRAY_BUFFER: 0x8892,
        ELEMENT_ARRAY_BUFFER: 0x8893,
        STATIC_DRAW: 0x88e4,
        DEPTH_TEST: 0x0b71,
        LEQUAL: 0x0203,
        CULL_FACE: 0x0b44,
        BACK: 0x0405,
        BLEND: 0x0be2,
        SRC_ALPHA: 0x0302,
        ONE_MINUS_SRC_ALPHA: 0x0303,
        COLOR_BUFFER_BIT: 0x4000,
        DEPTH_BUFFER_BIT: 0x0100,
        FLOAT: 0x1406,
        TRIANGLES: 0x0004,
        UNSIGNED_SHORT: 0x1403,
        createShader() { return {}; },
        shaderSource() {},
        compileShader() {},
        getShaderParameter() { return true; },
        deleteShader() {},
        createProgram() { return {}; },
        attachShader() {},
        linkProgram() {},
        getProgramParameter() { return true; },
        deleteProgram() {},
        createBuffer() { return {}; },
        bindBuffer() {},
        bufferData() {},
        deleteBuffer() {},
        getAttribLocation() { return 0; },
        getUniformLocation() { return {}; },
        enable() {},
        disable() {},
        depthFunc() {},
        depthMask() {},
        cullFace() {},
        blendFunc() {},
        clearColor() {},
        clear() {},
        viewport() {},
        useProgram() {},
        enableVertexAttribArray() {},
        vertexAttribPointer() {},
        uniformMatrix4fv() {},
        uniform3f() {},
        uniform1f() {},
        drawArrays() {},
        drawElements() {},
        getExtension() { return { loseContext() {} }; }
    };

    const document = {
        createElement(tag) {
            const el = createMockElement(tag, '', false);
            if (String(tag).toLowerCase() === 'canvas') {
                el.width = 0;
                el.height = 0;
                el.getContext = () => mockGL;
            }
            return el;
        }
    };

    const windowObj = {
        document,
        navigator: { userAgent: 'Mozilla/5.0 (Linux; Android 14; Redmi 13)' },
        devicePixelRatio: 2,
        performance: { now: () => performance.now() },
        requestAnimationFrame: () => 1,
        cancelAnimationFrame: () => {},
        setTimeout,
        clearTimeout,
        console
    };
    windowObj.window = windowObj;
    windowObj.globalThis = windowObj;

    const ctx = vm.createContext(windowObj);
    vm.runInContext(CANNON_SRC, ctx, { filename: 'cannon-es.min.js' });
    vm.runInContext(BG_DICE3D_SRC, ctx, { filename: 'dice3d.js' });

    // Wrap CANNON.World via a shallow clone since cannon-es exports getter-only bindings
    const OrigCannon = windowObj.CANNON;
    const OrigWorld = OrigCannon.World;
    let worldInstantiations = 0;
    const observedIterations = [];
    function WrappedWorld(...args) {
        worldInstantiations += 1;
        const w = new OrigWorld(...args);
        const origStep = w.step.bind(w);
        let recorded = false;
        w.step = function (...stepArgs) {
            if (!recorded) {
                recorded = true;
                observedIterations.push(w.solver.iterations);
            }
            return origStep(...stepArgs);
        };
        return w;
    }
    WrappedWorld.prototype = OrigWorld.prototype;
    windowObj.CANNON = Object.assign({}, OrigCannon, { World: WrappedWorld });

    const stage = createMockElement('div');
    const dice3d = new windowObj.BackgammonDice3D(stage);
    assert.strictEqual(dice3d.isReady(), true, 'BackgammonDice3D initialized');

    // Wait for async prewarm queue to fill (4 slots * ~40ms + compute)
    await new Promise((resolve) => {
        const deadline = Date.now() + 3000;
        const poll = () => {
            if (dice3d._prewarmQueue.me.length >= 2 && dice3d._prewarmQueue.opponent.length >= 2) {
                resolve();
                return;
            }
            if (Date.now() > deadline) {
                resolve();
                return;
            }
            setTimeout(poll, 25);
        };
        setTimeout(poll, 45);
    });

    assert.strictEqual(dice3d._prewarmQueue.me.length, 2, '_prewarmQueue.me must asynchronously prefill 2 rolls');
    assert.strictEqual(dice3d._prewarmQueue.opponent.length, 2, '_prewarmQueue.opponent must asynchronously prefill 2 rolls');
    assert.ok(worldInstantiations >= 4, `Expected >= 4 background CANNON.World prewarm runs, got ${worldInstantiations}`);
    assert.ok(observedIterations.length >= 4 && observedIterations.every(n => n === 8), `Expected solver.iterations === 8, got ${observedIterations.join(',')}`);

    // Start player roll from warm cache -> ZERO synchronous CANNON.World instantiations!
    const worldsBeforeMe = worldInstantiations;
    const tMe0 = performance.now();
    const meCtrl = dice3d.startRoll({ count: 2, mode: 'playing', fromSide: 'me', initialValues: [6, 4] });
    const meStartMs = performance.now() - tMe0;
    assert.strictEqual(worldInstantiations, worldsBeforeMe, 'startRoll(me) must NOT synchronously run CANNON.World when warm cache is ready');
    assert.strictEqual(dice3d.lastRollTelemetry.fromPrewarm, true, 'lastRollTelemetry must report fromPrewarm=true for warm roll');
    assert.strictEqual(dice3d._prewarmQueue.me.length, 1, 'startRoll(me) consumes 1 entry from _prewarmQueue.me');
    assert.ok(meStartMs < 5, `Warm startRoll(me) took ${meStartMs.toFixed(3)}ms, expected < 5ms`);
    meCtrl.cancel();

    // Start opponent roll from warm cache -> ZERO synchronous CANNON.World instantiations!
    const worldsBeforeOpp = worldInstantiations;
    const oppCtrl = dice3d.startRoll({ count: 2, mode: 'playing', fromSide: 'opponent', initialValues: [5, 2] });
    assert.strictEqual(worldInstantiations, worldsBeforeOpp, 'startRoll(opponent) must NOT synchronously run CANNON.World when warm cache is ready');
    assert.strictEqual(dice3d.lastRollTelemetry.fromPrewarm, true, 'lastRollTelemetry must report fromPrewarm=true for opponent roll');
    assert.strictEqual(dice3d._prewarmQueue.opponent.length, 1, 'startRoll(opponent) consumes 1 entry from _prewarmQueue.opponent');
    oppCtrl.cancel();

    // Custom seed bypasses warm pool and computes on the fly with solver.iterations = 8
    const worldsBeforeSeed = worldInstantiations;
    const seedCtrl = dice3d.startRoll({ count: 2, mode: 'playing', fromSide: 'me', seed: 12345, initialValues: [3, 3] });
    assert.ok(worldInstantiations > worldsBeforeSeed, 'Custom seed must compute on the fly via CANNON.World');
    assert.strictEqual(dice3d.lastRollTelemetry.fromPrewarm, false, 'Custom seed must report fromPrewarm=false');
    assert.strictEqual(dice3d._prewarmQueue.me.length, 1, 'Custom seed must not consume _prewarmQueue.me');
    seedCtrl.cancel();

    dice3d.dispose();
}

function testStaticCSSAndCodeContracts() {
    assert.ok(!/filter\s*:\s*drop-shadow/i.test(BG_CSS_SRC), 'backgammon.css must not contain filter: drop-shadow');
    assert.ok(!/-webkit-mask\s*:/i.test(BG_CSS_SRC), 'backgammon.css must not contain -webkit-mask');
    assert.ok(!/\bmask\s*:/i.test(BG_CSS_SRC), 'backgammon.css must not contain mask:');
    assert.ok(!/clip-path\s*:\s*inset\(0\s+round\s+11px\)/i.test(BG_CSS_SRC), '.bg-board must not have clip-path: inset(0 round 11px)');
    assert.ok(!/transition-property\s*:\s*filter/i.test(BG_CSS_SRC), '.bg-point must not transition filter');

    assert.ok(BG_CSS_SRC.includes('body.low-end-mode .bg-wrapper'), 'low-end-mode default classic theme CSS present');
    assert.ok(BG_CSS_SRC.includes('body.low-end-mode .bg-wrapper[data-checker-theme="ruby"]'), 'low-end-mode ruby theme CSS present');
    assert.ok(BG_CSS_SRC.includes('body.low-end-mode .bg-wrapper[data-checker-theme="amber"]'), 'low-end-mode amber theme CSS present');
    assert.ok(BG_CSS_SRC.includes('body.low-end-mode .bg-wrapper[data-checker-theme="emerald"]'), 'low-end-mode emerald theme CSS present');

    assert.ok(BASE_CSS_SRC.includes('body.low-end-mode'), 'base.css defines body.low-end-mode rules');
    assert.ok(COMPONENTS_CSS_SRC.includes('body.low-end-mode .voice-dock-capsule'), 'components.css defines VoiceDock low-end-mode rules');

    const flightMatch = BG_UI_SRC.match(/function bgAnimateCheckerFlight[\s\S]*?^\}/m);
    assert.ok(flightMatch, 'bgAnimateCheckerFlight found in ui.js');
    const stepFrameMatch = flightMatch[0].match(/const stepFrame = \(now\) => \{[\s\S]*?\n\s*\};/);
    assert.ok(stepFrameMatch, 'stepFrame found in bgAnimateCheckerFlight');
    assert.ok(!/\.style\.width\s*=/.test(stepFrameMatch[0]), 'stepFrame must not mutate style.width');
    assert.ok(!/\.style\.height\s*=/.test(stepFrameMatch[0]), 'stepFrame must not mutate style.height');

    assert.ok(BG_DICE3D_SRC.includes('preserveDrawingBuffer: false'), 'dice3d.js must set preserveDrawingBuffer: false');
    assert.ok(BG_DICE3D_SRC.includes('buildRoundedCubeGeometry(9, 0.25)'), 'dice3d.js must use subdiv=9');
    assert.ok(BG_DICE3D_SRC.includes('attempt < 4'), 'dice3d.js simulateCannonRoll must cap attempts at 4');
    assert.ok(BG_DICE3D_SRC.includes('1.75 : 2.0'), 'dice3d.js must cap DPR at 1.75 (Android) / 2.0');
    assert.ok(BG_DICE3D_SRC.includes('world.solver.iterations = 8;'), 'dice3d.js must use solver.iterations = 8');
    assert.ok(BG_DICE3D_SRC.includes('this._prewarmQueue'), 'dice3d.js must include _prewarmQueue');

    assert.ok(SETTINGS_PHP_SRC.includes('id="setting-lowEndMode"'), 'settings.php must include #setting-lowEndMode');
    assert.ok(SETTINGS_PHP_SRC.includes('Лёгкая графика'), 'settings.php must include title Лёгкая графика');
    assert.ok(SETTINGS_PHP_SRC.includes("toggleSetting('lowEndMode', this.checked)"), 'settings.php must bind toggleSetting lowEndMode');
}

(async () => {
    testIOSKeepsThermalSafeAnd3DDice();
    testAndroidLowEndAutoDetection();
    await testLowEndModeDisablesWebGLAndSyncsControls();
    await testCheckerFlightNoStyleWidthHeightMutationAndLowEndDuration();
    await testPersistentBoardDOMAndFastSelectionRender();
    await testDice3DPrewarmQueueInstantStart();
    testStaticCSSAndCodeContracts();
    console.log('ALL low_end_mode_and_backgammon_perf_test CHECKS PASSED');
})().catch((err) => {
    console.error(err);
    process.exit(1);
});
