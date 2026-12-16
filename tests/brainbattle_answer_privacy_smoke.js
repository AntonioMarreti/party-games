const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function setup() {
    const calls = [];
    const timers = [];
    const elements = new Map();
    const node = () => ({ style: {}, classList: { add() {}, remove() {} } });
    const element = id => {
        if (!elements.has(id)) elements.set(id, node());
        return elements.get(id);
    };
    const window = { addEventListener() {}, lastBBState: { round_id: 'round-1' } };
    const context = vm.createContext({
        window, console, performance: { now: () => 750 },
        document: {
            getElementById: id => elements.get(id) || null,
            querySelectorAll: () => []
        },
        sendGameAction: async (type, data) => {
            calls.push({ type, data: JSON.parse(JSON.stringify(data)) });
            return { status: 'ok', correct: false, round_id: 'round-1' };
        }
    });
    for (const file of ['js/games/brainbattle.js', 'js/games/engines/memory.js']) {
        vm.runInContext(fs.readFileSync(path.join(__dirname, '..', file), 'utf8'), context, { filename: file });
    }
    const wrapper = { innerHTML: '', querySelector: element };
    element('sc-display');
    window.bbSetTimeout = (fn, ms) => { timers.push({ fn, ms }); return timers.length; };
    window.bbClearTimeout = () => {};
    window.bbSetInterval = () => 1;
    window.bbClearInterval = () => {};
    window.bbIsRoundActive = () => true;
    return { window, wrapper, calls, timers, node };
}

async function main() {
    const direct = setup();
    assert.equal(direct.window.bbBuildSubmitActionAttrs('A B', 'SECRET'),
        'data-bb-submit="1" data-bb-answer="A%20B"');
    await direct.window.bbSubmit('chosen', 'SECRET', 200, true);
    assert.deepEqual(direct.calls, [{
        type: 'submit_result', data: { round_id: 'round-1', time_ms: 200, answer: 'chosen' }
    }]);

    for (const colors of [['red', 'blue'], ['green']]) {
        const simon = setup();
        simon.window.BB_MECHANICS.simon_says(simon.wrapper, {
            title: 'Memory', sequence: ['red', 'blue']
        });
        for (const color of colors) simon.window.brainBattleRoundState.simonClick(color);
        assert.equal(simon.calls.length, 1);
        assert.equal(simon.calls[0].data.answer, colors.join(','));
        assert.equal(Object.hasOwn(simon.calls[0].data, 'correct'), false);
    }

    const secret = setup();
    secret.window.BB_MECHANICS.secret_code(secret.wrapper, {
        title: 'Code', question: 'Remember', pin: '0123',
        keypad: ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9']
    });
    secret.timers.find(timer => timer.ms === 3000).fn();
    for (const digit of '0423') secret.window.brainBattleRoundState.secretDigit(secret.node(), digit);
    secret.timers.find(timer => timer.ms === 200).fn();
    assert.equal(secret.calls.length, 1);
    assert.equal(secret.calls[0].data.answer, '0423');
    console.log('BrainBattle answer privacy smoke: PASS');
}

main().catch(error => { console.error(error); process.exitCode = 1; });
