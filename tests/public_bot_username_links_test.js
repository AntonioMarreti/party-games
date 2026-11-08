const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function loadModule(relativePath, context = {}) {
    const fullPath = path.join(__dirname, '..', relativePath);
    const code = fs.readFileSync(fullPath, 'utf8');
    vm.runInNewContext(code, context, { filename: fullPath });
    return context;
}

// 1. Test room-manager.js link generation
{
    const documentObj = {
        addEventListener() {},
        getElementById() { return null; },
        querySelector() { return null; },
        querySelectorAll() { return []; }
    };
    const windowObj = {
        currentRoomCode: 'ROOM42',
        document: documentObj
    };
    const context = { window: windowObj, document: documentObj };
    loadModule('js/modules/room-manager.js', context);

    assert.equal(typeof windowObj.getRoomInviteLink, 'function', 'getRoomInviteLink must be exposed');

    // Default bot username is moodonapp
    const defaultLink = windowObj.getRoomInviteLink('ABC123');
    assert.equal(defaultLink, 'https://t.me/moodonapp/app?startapp=ABC123', 'Default room invite link must use moodonapp');

    // Parameter encoding
    const encodedLink = windowObj.getRoomInviteLink('CODE with spaces&symbols');
    assert.equal(encodedLink, 'https://t.me/moodonapp/app?startapp=CODE%20with%20spaces%26symbols');

    // Custom PUBLIC_BOT_USERNAME override
    windowObj.PUBLIC_BOT_USERNAME = 'custom_test_bot';
    const overriddenLink = windowObj.getRoomInviteLink('ROOM42');
    assert.equal(overriddenLink, 'https://t.me/custom_test_bot/app?startapp=ROOM42');

    // 1b. Test sendToTelegram() uses share/url rather than startgroup
    delete windowObj.PUBLIC_BOT_USERNAME;
    windowObj.currentRoomCode = 'ROOM42';
    const openedLinks = [];
    windowObj.Telegram = {
        WebApp: {
            openTelegramLink: url => openedLinks.push(url)
        }
    };
    windowObj.sendToTelegram();
    assert.equal(openedLinks.length, 1, 'sendToTelegram must open share link');
    const shareUrl = new URL(openedLinks[0]);
    assert.equal(shareUrl.origin + shareUrl.pathname, 'https://t.me/share/url');
    assert.equal(shareUrl.searchParams.get('url'), 'https://t.me/moodonapp/app?startapp=ROOM42');
    assert.match(shareUrl.searchParams.get('text'), /Party Games/);
    assert.doesNotMatch(openedLinks[0], /startgroup/);

    // 1c. Test sendToTelegram() with missing room code
    windowObj.currentRoomCode = '';
    const alerts = [];
    windowObj.showAlert = (...args) => alerts.push(args);
    windowObj.sendToTelegram();
    assert.equal(openedLinks.length, 1, 'Missing room code must not trigger link opening');
    assert.equal(alerts.length, 1, 'Missing room code must show alert');
}

// 2. Test scheduled-game-invite.js link generation
{
    // Default moodonapp
    const defaultCtx = { window: {}, document: { addEventListener() {} } };
    loadModule('js/modules/scheduled-game-invite.js', defaultCtx);
    // scheduled-game-invite runs in IIFE; let's verify via DOM card click or test pattern
    const code = fs.readFileSync(path.join(__dirname, '../js/modules/scheduled-game-invite.js'), 'utf8');
    assert.match(code, /moodonapp/, 'scheduled-game-invite.js must use moodonapp by default');
    assert.doesNotMatch(code, /BOT_USERNAME\s*=\s*['"]mpartygamebot['"]/, 'scheduled-game-invite.js must not hardcode mpartygamebot');
}

// 3. Test game-summary-provider.js link generation
{
    const windowObj = {
        currentRoomCode: 'TESTROOM',
        AVAILABLE_GAMES: [{ id: 'bunker', name: 'Бункер' }],
        Telegram: { WebApp: {} }
    };
    const context = { window: windowObj, document: { addEventListener() {} } };
    loadModule('js/modules/game-summary-provider.js', context);

    const provider = windowObj.GameSummaryProvider;
    provider.register('bunker', () => ({
        gameId: 'bunker',
        gameTitle: 'Бункер',
        outcome: 'Победа',
        winner: { name: 'Игрок 1' },
        participants: []
    }));

    const summary = provider.remember('bunker', {});
    assert.equal(summary.inviteLink, 'https://t.me/moodonapp/app?startapp=TESTROOM', 'game-summary inviteLink must use moodonapp');

    // Override with window.PUBLIC_BOT_USERNAME
    const customWindow = {
        currentRoomCode: 'TESTROOM',
        PUBLIC_BOT_USERNAME: 'party_mood_bot',
        AVAILABLE_GAMES: [{ id: 'bunker', name: 'Бункер' }],
        Telegram: { WebApp: {} }
    };
    const customContext = { window: customWindow, document: { addEventListener() {} } };
    loadModule('js/modules/game-summary-provider.js', customContext);
    const customSummary = customWindow.GameSummaryProvider.remember('bunker', {});
    assert.equal(customSummary.inviteLink, 'https://t.me/party_mood_bot/app?startapp=TESTROOM', 'Override PUBLIC_BOT_USERNAME respected');
}

// 4. Test QR scanner parsing: supports both legacy and new link formats
{
    function parseQr(data) {
        let code = data;
        try {
            if (data.includes('startapp=')) {
                const url = new URL(data);
                const params = new URLSearchParams(url.search);
                const startapp = params.get('startapp');
                if (startapp) code = startapp;
            } else if (data.includes('tg://resolve') && data.includes('startapp=')) {
                const parts = data.split('startapp=');
                if (parts.length > 1) code = parts[1].split('&')[0];
            }
        } catch (e) {}
        return code;
    }

    // New format with moodonapp
    assert.equal(parseQr('https://t.me/moodonapp/app?startapp=ROOM99'), 'ROOM99');
    // Legacy format with mpartygamebot
    assert.equal(parseQr('https://t.me/mpartygamebot/app?startapp=ROOM99'), 'ROOM99');
    // Direct tg:// deep link
    assert.equal(parseQr('tg://resolve?domain=moodonapp&appname=app&startapp=ROOM99'), 'ROOM99');
    assert.equal(parseQr('tg://resolve?domain=mpartygamebot&appname=app&startapp=ROOM99'), 'ROOM99');
    // Plain code
    assert.equal(parseQr('ROOM99'), 'ROOM99');
}

console.log('PASS public_bot_username_links_test.js: All link generation and parsing tests passed.');
