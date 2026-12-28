const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const gamesConfigSrc = fs.readFileSync(path.join(__dirname, '../js/config/games-config.js'), 'utf8');
const roomManagerSrc = fs.readFileSync(path.join(__dirname, '../js/modules/room-manager.js'), 'utf8');

const win = {
    globalUser: { id: 1 },
    safeHTML: v => String(v ?? ''),
};
const doc = {
    readyState: 'complete',
    addEventListener() {},
    getElementById: () => null,
    querySelectorAll: () => [],
};

const ctx = vm.createContext({ window: win, document: doc, console, setTimeout: () => 1, clearTimeout() {} });
vm.runInContext(gamesConfigSrc, ctx);
vm.runInContext(roomManagerSrc, ctx);

// 1. Verify all 12 games exist in AVAILABLE_GAMES
assert.equal(win.AVAILABLE_GAMES.length, 12, 'AVAILABLE_GAMES must contain all 12 games');

// 2. Verify buildScheduledTimePresets never returns a time in the past
const testCases = [
    { label: '15:00 local', now: new Date(2026, 11, 28, 15, 0, 0), expectedEvening: 'Сегодня 20:00' },
    { label: '19:50 local', now: new Date(2026, 11, 28, 19, 50, 0), expectedEvening: 'Сегодня 22:00' },
    { label: '22:00 local', now: new Date(2026, 11, 28, 22, 0, 0), expectedEvening: 'Завтра 19:00' },
];

for (const tc of testCases) {
    const presets = win.buildScheduledTimePresets(tc.now);
    assert.equal(presets.length, 4, `${tc.label}: should return 4 presets`);
    const evening = presets.find(p => p.key === 'evening');
    assert.equal(evening.label, tc.expectedEvening, `${tc.label}: evening preset label`);
    for (const p of presets) {
        if (p.date) {
            assert.ok(p.date.getTime() > tc.now.getTime(), `${tc.label}: preset "${p.label}" must be strictly in the future`);
        }
    }
}

console.log('PASS phase2_scheduled_presets_test: 12 games + future-only smart presets verified');
