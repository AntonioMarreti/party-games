const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const ROOT = path.resolve(__dirname, '..');

function resolvePlaywright() {
    const candidates = [
        'playwright',
        path.resolve(path.dirname(process.execPath), '../lib/node_modules/@playwright/cli/node_modules/playwright'),
        path.resolve(path.dirname(process.execPath), '../lib/node_modules/playwright'),
    ];
    for (const candidate of candidates) {
        try {
            return require(candidate);
        } catch (_) {}
    }
    return null;
}

function createReactionMockEnv() {
    const storage = {};
    const elements = new Map();

    function createElement(tag) {
        const el = {
            tagName: tag.toUpperCase(),
            id: '',
            classList: {
                set: new Set(),
                add(c) { this.set.add(c); },
                remove(c) { this.set.delete(c); },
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
            set className(v) {
                this.classList.set.clear();
                if (v) String(v).split(/\s+/).filter(Boolean).forEach(c => this.classList.set.add(c));
            },
            style: { display: '', bottom: '', transform: '', setProperty() {} },
            attributes: {},
            setAttribute(k, v) { this.attributes[k] = String(v); },
            getAttribute(k) { return this.attributes[k] || null; },
            children: [],
            innerHTML: '',
            innerText: '',
            addEventListener() {},
            appendChild(child) {
                this.children.push(child);
                if (child.id) elements.set(child.id, child);
                return child;
            },
            querySelector() { return null; },
            querySelectorAll() { return []; },
            remove() {}
        };
        return el;
    }

    const screenGame = createElement('div');
    screenGame.id = 'screen-game';
    screenGame.classList.add('active');
    elements.set('screen-game', screenGame);

    const sandbox = {
        window: null,
        document: {
            documentElement: createElement('html'),
            body: createElement('body'),
            getElementById(id) { return elements.get(id) || null; },
            querySelector(sel) {
                if (sel === '#screen-game') return screenGame;
                return null;
            },
            querySelectorAll() { return []; },
            createElement,
            addEventListener() {}
        },
        localStorage: {
            getItem: (k) => (Object.prototype.hasOwnProperty.call(storage, k) ? storage[k] : null),
            setItem: (k, v) => { storage[k] = String(v); },
            removeItem: (k) => { delete storage[k]; }
        },
        console,
        setTimeout,
        clearTimeout,
        requestAnimationFrame: (fn) => fn(),
        matchMedia: () => ({ matches: false }),
        addEventListener() {},
        removeEventListener() {}
    };

    sandbox.window = sandbox;
    sandbox.window.globalUser = { id: 101, first_name: 'Alice' };
    sandbox.window.currentRoomPlayers = [];
    sandbox.window.lastStateData = null;

    const code = fs.readFileSync(path.join(ROOT, 'js/modules/game-manager.js'), 'utf8');
    vm.runInNewContext(code, sandbox, { filename: 'game-manager.js' });
    return { sandbox, elements };
}

function testReactionsHumanVsBots() {
    const { sandbox, elements } = createReactionMockEnv();

    // 1. Single human player -> hidden
    sandbox.window.currentGamePlayers = [{ id: 101, first_name: 'Alice', is_bot: 0 }];
    sandbox.window.updateReactionToolbarVisibility();
    assert.strictEqual(sandbox.window.isSoloGame(), true, '1 human must be solo');
    assert.strictEqual(sandbox.window.shouldShowReactionToolbar(), false, 'Reactions must be hidden for 1 human');
    assert.strictEqual(elements.get('reaction-container'), undefined, 'Container must not be created for 1 human');

    // 2. 1 human + 2 bots -> hidden (QA #53 / #55)
    sandbox.window.currentGamePlayers = [
        { id: 101, first_name: 'Alice', is_bot: 0 },
        { id: 901, first_name: 'Bot 1', is_bot: 1 },
        { id: 902, first_name: 'Bot 2', is_bot: '1' }
    ];
    sandbox.window.updateReactionToolbarVisibility();
    assert.strictEqual(sandbox.window.isSoloGame(), true, '1 human + 2 bots must be treated as solo for reactions');
    assert.strictEqual(sandbox.window.shouldShowReactionToolbar(), false, 'Reactions must stay hidden against bots');

    // 3. 2 humans -> visible
    sandbox.window.currentGamePlayers = [
        { id: 101, first_name: 'Alice', is_bot: 0 },
        { id: 102, first_name: 'Bob', is_bot: 0 }
    ];
    sandbox.window.updateReactionToolbarVisibility();
    assert.strictEqual(sandbox.window.isSoloGame(), false, '2 humans must not be solo');
    assert.strictEqual(sandbox.window.shouldShowReactionToolbar(), true, 'Reactions must show for 2+ humans');
    const container = elements.get('reaction-container');
    assert.ok(container, 'Reaction container must be created for 2+ humans');
    assert.notStrictEqual(container.style.display, 'none', 'Reaction container must be visible for 2+ humans');

    // 4. Transition back to 1 human + 1 bot -> hidden again
    sandbox.window.currentGamePlayers = [
        { id: 101, first_name: 'Alice', is_bot: 0 },
        { id: 901, first_name: 'Bot 1', is_bot: 1 }
    ];
    sandbox.window.updateReactionToolbarVisibility();
    assert.strictEqual(sandbox.window.shouldShowReactionToolbar(), false, 'Reactions must hide when only 1 human remains');
    assert.strictEqual(container.style.display, 'none', 'Reaction container must be display:none when 1 human + bot');

    console.log('✓ Unit: #reaction-container hidden for 1 human and 1 human + bots, visible for 2+ humans');
}

function testStaticGuards() {
    const roomManagerJs = fs.readFileSync(path.join(ROOT, 'js/modules/room-manager.js'), 'utf8');
    const refreshIdx = roomManagerJs.indexOf('function _refreshGameList');
    assert.ok(refreshIdx !== -1, '_refreshGameList must exist in room-manager.js');
    const refreshSnippet = roomManagerJs.slice(refreshIdx, refreshIdx + 4500);
    assert.ok(!refreshSnippet.includes('text-dark'), '_refreshGameList must not contain Bootstrap .text-dark');

    const minesweeperUiJs = fs.readFileSync(path.join(ROOT, 'js/games/minesweeper/ui.js'), 'utf8');
    const minesweeperIdxJs = fs.readFileSync(path.join(ROOT, 'js/games/minesweeper/index.js'), 'utf8');
    assert.ok(minesweeperUiJs.includes('window._msCanFlag = canFlag'), 'Minesweeper UI must guard flagging before first reveal');
    assert.ok(minesweeperIdxJs.includes("Сначала откройте клетку"), 'Minesweeper setMode must show calm toast before first reveal');

    console.log('✓ Static: no .text-dark in _refreshGameList & Minesweeper first-move flag guard verified');
}

async function testWebKitVisuals() {
    const pw = resolvePlaywright();
    assert.ok(pw, 'Playwright must be available for WebKit verification');

    const cssFiles = [
        'css/variables.css',
        'css/dark-mode.css',
        'css/components.css',
        'css/modules/room.css',
        'css/modules/modals.css',
        'css/modules/profile.css',
        'css/games/minesweeper.css'
    ];
    const combinedCss = cssFiles.map(f => fs.readFileSync(path.join(ROOT, f), 'utf8')).join('\n\n');

    const palettes = [
        'Янтарный сапфир',
        'Лавандовый графит',
        'Бордовый крем',
        'Нефритовый бисквит',
        'Лазурный кварц',
        'Графитовый лимон',
        'Бежево-оливковая',
        'Тиффани-графит',
        'Розовый импульс',
        'Кибер-фиалка',
        'Куркума и солод',
        'Вулканическая ночь'
    ];

    const html = `<!doctype html>
<html lang="ru" data-palette="amber-sapphire">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
* { box-sizing: border-box; transition: none !important; animation: none !important; }
body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: var(--app-bg, #f8fafc); color: var(--app-text, #0f172a); }
${combinedCss}
.test-section { padding: 12px 16px; position: relative; }
.test-ms-stage { position: relative; min-height: 460px; }
</style>
</head>
<body>
  <div class="test-section" id="sec-room-header">
    <div class="room-top-bar">
      <div class="room-top-bar-left">
        <button type="button" class="btn-back" id="t-btn-back">&lt;</button>
        <div class="room-title-group"><h1 class="room-title">Комната #1</h1></div>
      </div>
      <div class="room-top-bar-actions">
        <button type="button" class="room-settings-btn" id="t-btn-settings">⚙</button>
        <button type="button" class="room-leave-btn" id="t-btn-leave">Выйти</button>
      </div>
    </div>
  </div>

  <div class="test-section" id="gameSelectorModal">
    <div id="game-list-container" class="game-grid-container">
      <div class="game-grid-card">
        <div class="game-grid-info">
          <div class="game-grid-name" id="t-game-name">Крестики-нолики Ultimate</div>
          <div class="game-grid-meta" id="t-game-meta"><span class="game-grid-players">2 игрока</span></div>
        </div>
      </div>
    </div>
  </div>

  <div class="test-section" id="sec-scheduled">
    <div class="scheduled-game-card">
      <div class="scheduled-game-main">
        <div class="min-w-0 flex-grow-1">
          <div class="scheduled-game-title" id="t-sched-title">Вечерняя Мафия</div>
          <div class="scheduled-game-meta-stack">
            <div class="scheduled-game-meta-line" id="t-sched-meta">
              <span><i id="t-sched-icon">●</i>Сегодня, 20:00</span>
            </div>
            <div class="scheduled-game-meta-line scheduled-game-meta-host" id="t-sched-host">
              <span>Хост: Антон</span>
            </div>
          </div>
          <div class="scheduled-game-actions">
            <span class="scheduled-game-disabled-action" id="t-sched-disabled">Откроется после 19:55</span>
            <button type="button" class="scheduled-game-text-action" id="t-sched-cancel">Отменить запись</button>
          </div>
        </div>
      </div>
    </div>
  </div>

  <div class="test-section" id="sec-palettes">
    <div class="palette-grid">
      ${palettes.map((name, i) => `
        <div class="palette-tile" id="t-pal-${i}">
          <div class="palette-preview">
            <span class="palette-preview-tone palette-preview-tone-a"></span>
            <span class="palette-preview-tone palette-preview-tone-b"></span>
          </div>
          <span class="palette-name">${name}</span>
        </div>
      `).join('')}
    </div>
  </div>

  <div class="test-ms-stage" id="sec-minesweeper">
    <div id="ms-wrapper">
      <div class="ms-stats is-solo" id="t-ms-stats">
        <div class="ms-stat-item"><div class="ms-stat-value">42</div><div class="ms-stat-label">Осталось</div></div>
        <div class="ms-stat-item timer-item"><div class="ms-stat-value">01:23</div><div class="ms-stat-label">Время</div></div>
        <div class="ms-stat-item"><div class="ms-stat-value">5</div><div class="ms-stat-label">Флаги</div></div>
      </div>
      <div class="ms-results-overlay" id="t-ms-overlay">
        <div style="width:100%; padding:20px; text-align:center;">
          <div class="small text-muted" id="t-ms-sub">Все мины успешно обезврежены</div>
          <div class="small text-muted" id="t-ms-time-lbl">Ваше время:</div>
          <div class="game-summary-card" id="t-ms-summary" style="padding:12px; border-radius:12px;">
            <div class="game-summary-title" id="t-ms-sum-title">Итоги партии</div>
            <div class="game-summary-outcome" id="t-ms-sum-outcome">Победа без ошибок</div>
          </div>
          <button type="button" class="btn btn-outline-secondary" id="t-ms-btn" style="margin-top:10px; padding:8px 14px;">В лобби</button>
        </div>
      </div>
    </div>
  </div>
</body>
</html>`;

    let browser;
    try {
        browser = await pw.webkit.launch();
    } catch (_) {
        const cacheDir = path.join(process.env.HOME || '', 'Library/Caches/ms-playwright');
        const webkitDir = fs.existsSync(cacheDir)
            ? fs.readdirSync(cacheDir).filter(d => d.startsWith('webkit-')).sort().pop()
            : null;
        assert.ok(webkitDir, 'No installed WebKit binary found in ms-playwright cache');
        browser = await pw.webkit.launch({
            executablePath: path.join(cacheDir, webkitDir, 'pw_run.sh')
        });
    }
    try {
        const page = await browser.newPage({ viewport: { width: 393, height: 852 } });
        await page.setContent(html, { waitUntil: 'load' });

        const modes = [
            { name: 'light', dark: false, thermal: false, largeFont: false },
            { name: 'dark[data-theme]', dark: 'attr', thermal: false, largeFont: false },
            { name: 'dark[data-theme+body.dark-mode]', dark: 'both', thermal: false, largeFont: false },
            { name: 'dark+thermal-safe', dark: 'both', thermal: true, largeFont: false },
            { name: 'light+large-font', dark: false, thermal: false, largeFont: true }
        ];

        for (const mode of modes) {
            await page.evaluate((m) => {
                document.documentElement.removeAttribute('data-theme');
                document.body.removeAttribute('data-theme');
                document.body.classList.remove('dark-mode', 'tg-dark-theme', 'thermal-safe', 'large-font');
                if (m.dark === 'attr') {
                    document.documentElement.setAttribute('data-theme', 'dark');
                } else if (m.dark === 'class') {
                    document.body.classList.add('dark-mode');
                } else if (m.dark === 'both') {
                    document.documentElement.setAttribute('data-theme', 'dark');
                    document.body.classList.add('dark-mode');
                }
                if (m.thermal) document.body.classList.add('thermal-safe');
                if (m.largeFont) document.body.classList.add('large-font');
            }, mode);

            const metrics = await page.evaluate(() => {
                function parseRgba(str) {
                    const s = String(str);
                    const m = s.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/);
                    if (m) return { r: +m[1], g: +m[2], b: +m[3], a: m[4] === undefined ? 1 : +m[4] };
                    const sm = s.match(/color\(srgb\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)(?:\s*\/\s*([\d.]+))?\)/);
                    if (sm) return {
                        r: Math.round(+sm[1] * 255),
                        g: Math.round(+sm[2] * 255),
                        b: Math.round(+sm[3] * 255),
                        a: sm[4] === undefined ? 1 : +sm[4]
                    };
                    return { r: 0, g: 0, b: 0, a: 0 };
                }
                function blend(fg, bg) {
                    const a = fg.a;
                    return {
                        r: Math.round(fg.r * a + bg.r * (1 - a)),
                        g: Math.round(fg.g * a + bg.g * (1 - a)),
                        b: Math.round(fg.b * a + bg.b * (1 - a)),
                        a: 1
                    };
                }
                function relLum(c) {
                    const f = (v) => {
                        const s = v / 255;
                        return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
                    };
                    return 0.2126 * f(c.r) + 0.7152 * f(c.g) + 0.0722 * f(c.b);
                }
                function effectiveBg(el) {
                    const chain = [];
                    let cur = el;
                    while (cur && cur.nodeType === 1) {
                        const bg = parseRgba(getComputedStyle(cur).backgroundColor);
                        if (bg.a > 0) chain.push(bg);
                        cur = cur.parentElement;
                    }
                    let base = { r: 255, g: 255, b: 255, a: 1 };
                    for (let i = chain.length - 1; i >= 0; i--) {
                        base = blend(chain[i], base);
                    }
                    return base;
                }
                function contrastOf(id) {
                    const el = document.getElementById(id);
                    const cs = getComputedStyle(el);
                    const bg = effectiveBg(el);
                    const fgRaw = parseRgba(cs.color);
                    const opacity = parseFloat(cs.opacity || '1');
                    const fg = blend({ ...fgRaw, a: fgRaw.a * opacity }, bg);
                    const l1 = Math.max(relLum(fg), relLum(bg));
                    const l2 = Math.min(relLum(fg), relLum(bg));
                    return {
                        ratio: Number(((l1 + 0.05) / (l2 + 0.05)).toFixed(2)),
                        color: cs.color,
                        bg: `rgb(${bg.r},${bg.g},${bg.b})`,
                        elBg: cs.backgroundColor,
                        parentBg: el.parentElement ? getComputedStyle(el.parentElement).backgroundColor : '',
                        opacity
                    };
                }

                const btnIds = ['t-btn-back', 't-btn-settings', 't-btn-leave'];
                const buttons = {};
                for (const id of btnIds) {
                    const el = document.getElementById(id);
                    const cs = getComputedStyle(el);
                    const rect = el.getBoundingClientRect();
                    buttons[id] = {
                        height: Math.round(rect.height),
                        borderRadius: cs.borderRadius
                    };
                }

                const msStatsRect = document.getElementById('t-ms-stats').getBoundingClientRect();
                const paletteChecks = Array.from(document.querySelectorAll('.palette-tile')).map(tile => {
                    const nameEl = tile.querySelector('.palette-name');
                    const cs = getComputedStyle(nameEl);
                    return {
                        text: nameEl.textContent.trim(),
                        overflowX: nameEl.scrollWidth > tile.clientWidth + 1,
                        overflowWrap: cs.overflowWrap,
                        wordBreak: cs.wordBreak
                    };
                });

                return {
                    buttons,
                    msStats: { left: Math.round(msStatsRect.left), right: Math.round(msStatsRect.right) },
                    paletteChecks,
                    contrasts: {
                        gameName: contrastOf('t-game-name'),
                        gameMeta: contrastOf('t-game-meta'),
                        schedMeta: contrastOf('t-sched-meta'),
                        schedIcon: contrastOf('t-sched-icon'),
                        schedHost: contrastOf('t-sched-host'),
                        schedDisabled: contrastOf('t-sched-disabled'),
                        schedCancel: contrastOf('t-sched-cancel'),
                        msSub: contrastOf('t-ms-sub'),
                        msTimeLbl: contrastOf('t-ms-time-lbl'),
                        msSumTitle: contrastOf('t-ms-sum-title'),
                        msSumOutcome: contrastOf('t-ms-sum-outcome'),
                        msBtn: contrastOf('t-ms-btn')
                    }
                };
            });

            // QA #56: Unified 40px height and 13px border-radius
            for (const [id, b] of Object.entries(metrics.buttons)) {
                assert.strictEqual(b.height, 40, `[${mode.name}] ${id} height must be 40px, got ${b.height}`);
                assert.strictEqual(b.borderRadius, '13px', `[${mode.name}] ${id} border-radius must be 13px, got ${b.borderRadius}`);
            }

            // QA #50: Minesweeper solo stats bar has horizontal margin on 393px
            assert.ok(metrics.msStats.left >= 15, `[${mode.name}] .ms-stats.is-solo left margin >= 15px, got ${metrics.msStats.left}`);
            assert.ok(metrics.msStats.right <= 378, `[${mode.name}] .ms-stats.is-solo right <= 378px, got ${metrics.msStats.right}`);

            // QA #46: Palette tiles do not overflow or break mid-word with overflow-wrap: anywhere
            for (const p of metrics.paletteChecks) {
                assert.strictEqual(p.overflowX, false, `[${mode.name}] Palette "${p.text}" overflows tile`);
                assert.notStrictEqual(p.overflowWrap, 'anywhere', `[${mode.name}] Palette "${p.text}" must not use overflow-wrap: anywhere`);
            }

            // QA #42-#45, #47-#49, #51-#52: WCAG >= 4.5:1 contrast across Light and Dark
            for (const [key, info] of Object.entries(metrics.contrasts)) {
                assert.ok(
                    info.ratio >= 4.5,
                    `[${mode.name}] Contrast for ${key} must be >= 4.5:1, got ${info.ratio}:1 (color=${info.color}, bg=${info.bg}, elBg=${info.elBg}, parentBg=${info.parentBg}, opacity=${info.opacity})`
                );
            }

            console.log(`✓ WebKit 393×852 [${mode.name}]: geometry, palettes, and all 12 WCAG contrasts >= 4.5:1 passed`);
        }
    } finally {
        await browser.close();
    }
}

(async () => {
    try {
        testReactionsHumanVsBots();
        testStaticGuards();
        await testWebKitVisuals();
        console.log('ALL QA #42–#56 REGRESSION CHECKS PASSED!');
    } catch (err) {
        console.error('TEST FAILED:', err);
        process.exit(1);
    }
})();
