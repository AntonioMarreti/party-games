const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ROOT = path.join(__dirname, '..');
const EXPECTED_COMMUNITY_CHAT_URL = 'https://t.me/+4fQTfBtAm8U0MGFi';
const EXPECTED_TESTER_CHAT_URL = 'https://t.me/+w6d97lbezTlmYzky';

function readProjectFile(relPath) {
    return fs.readFileSync(path.join(ROOT, relPath), 'utf8');
}

// 1. Verify runtime behavior of community chat helpers in js/app.js
{
    const storage = new Map();
    const section = { hidden: false };
    const haptics = [];
    const openedViaTg = [];
    const openedViaWindow = [];
    let domContentLoadedCount = 0;

    const documentObj = {
        addEventListener(eventName) {
            if (eventName === 'DOMContentLoaded') domContentLoadedCount += 1;
        },
        getElementById(id) {
            return id === 'home-community-chat-section' ? section : null;
        },
        getElementsByTagName() { return []; },
        querySelector() { return null; },
        querySelectorAll() { return []; },
        documentElement: { style: { setProperty() {} }, classList: { add() {}, remove() {}, toggle() {} } },
        body: { classList: { add() {}, remove() {}, toggle() {}, contains() { return false; } } }
    };

    const windowObj = {
        document: documentObj,
        localStorage: {
            getItem(key) { return storage.has(key) ? storage.get(key) : null; },
            setItem(key, val) { storage.set(key, String(val)); }
        },
        location: { href: 'https://moodon.top/', search: '', hash: '', origin: 'https://moodon.top' },
        triggerHaptic(...args) { haptics.push(args); },
        open(url, target, features) {
            openedViaWindow.push({ url, target, features });
            return { closed: false };
        },
        addEventListener() {},
        matchMedia() { return { matches: false, addEventListener() {} }; }
    };

    const context = {
        window: windowObj,
        document: documentObj,
        localStorage: windowObj.localStorage,
        navigator: { userAgent: 'node-test' },
        console,
        setTimeout,
        clearTimeout,
        setInterval,
        clearInterval,
        URL,
        URLSearchParams
    };
    windowObj.window = windowObj;

    const appCode = readProjectFile('js/app.js');
    vm.runInNewContext(appCode, context, { filename: path.join(ROOT, 'js/app.js') });

    assert.ok(domContentLoadedCount >= 1, 'app.js should register DOMContentLoaded handler');
    assert.equal(windowObj.MOODON_COMMUNITY_CHAT_URL, EXPECTED_COMMUNITY_CHAT_URL);
    assert.equal(typeof windowObj.openCommunityChat, 'function');
    assert.equal(typeof windowObj.dismissHomeCommunityBanner, 'function');
    assert.equal(typeof windowObj.syncHomeCommunityBannerVisibility, 'function');

    // 1a. Native Telegram WebApp openTelegramLink path
    let stopped = false;
    windowObj.Telegram = {
        WebApp: {
            openTelegramLink(url) { openedViaTg.push(url); }
        }
    };
    windowObj.openCommunityChat({ stopPropagation() { stopped = true; } });
    assert.equal(stopped, true, 'openCommunityChat must call event.stopPropagation');
    assert.deepEqual(haptics[0], ['impact', 'light']);
    assert.deepEqual(openedViaTg, [EXPECTED_COMMUNITY_CHAT_URL]);
    assert.equal(openedViaWindow.length, 0);

    // 1b. Mock Telegram WebApp falls back to window.open
    windowObj.Telegram = {
        WebApp: {
            __PGB_MOCK: true,
            openTelegramLink(url) { openedViaTg.push(url); }
        }
    };
    windowObj.openCommunityChat();
    assert.equal(openedViaTg.length, 1, 'Mock Telegram WebApp must not call openTelegramLink');
    assert.deepEqual(openedViaWindow, [{
        url: EXPECTED_COMMUNITY_CHAT_URL,
        target: '_blank',
        features: 'noopener'
    }]);

    // 1c. Popup-blocked fallback to location.href
    windowObj.open = () => null;
    windowObj.openCommunityChat();
    assert.equal(windowObj.location.href, EXPECTED_COMMUNITY_CHAT_URL);

    // 1d. Dismiss banner + sync visibility
    let dismissStopped = false;
    let dismissPrevented = false;
    windowObj.dismissHomeCommunityBanner({
        stopPropagation() { dismissStopped = true; },
        preventDefault() { dismissPrevented = true; }
    });
    assert.equal(dismissStopped, true);
    assert.equal(dismissPrevented, true);
    assert.equal(storage.get('moodon_hide_community_banner_v1'), '1');
    assert.equal(section.hidden, true);

    section.hidden = false;
    windowObj.syncHomeCommunityBannerVisibility();
    assert.equal(section.hidden, true, 'syncHomeCommunityBannerVisibility must hide dismissed banner');
}

// 2. Verify all 3 UI entry points exist and wire openCommunityChat
{
    const homePhp = readProjectFile('layout/screens/home.php');
    assert.match(homePhp, /id="home-community-chat-section"/, 'Home must contain #home-community-chat-section');
    assert.match(homePhp, /class="home-community-card"[^>]*onclick="openCommunityChat\(event\)"/, 'Home banner must invoke openCommunityChat(event)');
    assert.match(homePhp, /onclick="dismissHomeCommunityBanner\(event\)"/, 'Home banner must have dismiss button');
    assert.match(homePhp, /moodon_hide_community_banner_v1/, 'Home must include anti-flicker localStorage check');
    assert.match(homePhp, /Чат игроков Mood On/, 'Home banner title must be present');

    const roomManagerJs = readProjectFile('js/modules/room-manager.js');
    assert.match(roomManagerJs, /Загляните в общий чат — там легко позвать соперников на вечер\./, 'Empty rooms state must include community chat hint');
    assert.match(roomManagerJs, /onclick="openCommunityChat\(event\)"[\s\S]*?Найти компанию в чате/, 'Empty rooms state must include community chat CTA button');

    const profilePhp = readProjectFile('layout/screens/profile.php');
    const communityIdx = profilePhp.indexOf('id="profile-community-chat-row"');
    const donateIdx = profilePhp.indexOf("showScreen('donate')");
    assert.ok(communityIdx !== -1, 'Profile must contain #profile-community-chat-row');
    assert.ok(donateIdx !== -1 && communityIdx < donateIdx, 'Community chat row must appear above Donate in Profile');
    assert.match(profilePhp, /id="profile-community-chat-row"[^>]*onclick="openCommunityChat\(event\)"/, 'Profile row must invoke openCommunityChat(event)');
    assert.match(profilePhp, /profile-menu-icon-community/, 'Profile row must use .profile-menu-icon-community');
    assert.match(profilePhp, /Чат игроков/, 'Profile row label must be present');
}

// 3. Verify TESTER_CHAT_URL in js/modules/debug-scroll-qa.js remained untouched
{
    const debugQaJs = readProjectFile('js/modules/debug-scroll-qa.js');
    assert.match(
        debugQaJs,
        new RegExp(`const\\s+TESTER_CHAT_URL\\s*=\\s*'${EXPECTED_TESTER_CHAT_URL.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}'`),
        'TESTER_CHAT_URL in js/modules/debug-scroll-qa.js must remain unchanged'
    );
    assert.doesNotMatch(
        debugQaJs,
        new RegExp(EXPECTED_COMMUNITY_CHAT_URL.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')),
        'Community chat URL must not replace TESTER_CHAT_URL'
    );
}

console.log('community_chat_entry_points_test: OK');
