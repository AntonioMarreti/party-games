// === ГЛОБАЛЬНЫЙ ПЕРЕХВАТЧИК ОШИБОК ===
document.addEventListener('click', (e) => {
    if (window.audioManager && !window.audioManager.unlocked) {
        window.audioManager.unlock();
    }
    if (window.audioManager && (e.target.closest('button') || e.target.closest('a') || e.target.closest('.btn') || e.target.closest('.clickable'))) {
        window.audioManager.play('click');
    }
}, { once: false });

window.__lastModalInteraction = null;

document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) return;

    const modalControl = target.closest(
        '[data-bs-toggle="modal"], [data-bs-dismiss="modal"], [data-bs-target], [data-profile-badge-trigger]'
    );
    const modalContainer = target.closest('.modal, .custom-modal-overlay');
    if (!modalControl && !modalContainer) return;

    const element = modalControl || target;
    const safeToken = (value, maxLength = 80) => {
        const normalized = String(value || '').replace(/[^a-zA-Z0-9_:#.-]/g, '').slice(0, maxLength);
        return normalized || null;
    };
    const classNames = Array.from(element.classList || [])
        .map(name => safeToken(name, 48))
        .filter(Boolean)
        .slice(0, 8);
    const shownModalIds = Array.from(document.querySelectorAll('.modal.show'))
        .map(modal => safeToken(modal.id, 80))
        .filter(Boolean)
        .slice(0, 8);

    window.__lastModalInteraction = {
        tag: String(element.tagName || '').toLowerCase().slice(0, 16) || null,
        id: safeToken(element.id),
        classes: classNames,
        data_bs_toggle: safeToken(element.getAttribute('data-bs-toggle')),
        data_bs_target: safeToken(element.getAttribute('data-bs-target')),
        data_bs_dismiss: safeToken(element.getAttribute('data-bs-dismiss')),
        data_profile_badge_trigger: safeToken(element.getAttribute('data-profile-badge-trigger')),
        closest_modal_id: safeToken(element.closest('.modal')?.id),
        shown_modal_ids: shownModalIds,
        timestamp: new Date().toISOString()
    };
}, true);

window.onerror = function (msg, url, line, col, error) {
    if (!window.logClientError) return false;

    const activeScreen = document.querySelector('.screen.active-screen')?.id || null;
    const hash = window.location.hash || '';
    const message = error?.message || msg || 'Unknown JS Error';
    const stack = error?.stack || `${url || 'unknown'}:${line || 0}:${col || 0}`;

    window.logClientError('Global JS Error', stack, {
        message: String(message),
        href: window.location.href,
        hash,
        current_screen: activeScreen,
        user_agent: navigator.userAgent,
        room_code: window.currentRoomCode || null,
        room_id: window.currentRoomId || null,
        action: window.__lastApiAction || window.__lastUiAction || null,
        source_url: url || null,
        line: line || null,
        column: col || null,
        last_modal_interaction: window.__lastModalInteraction || null
    });
    return false;
};

window.addEventListener('unhandledrejection', (event) => {
    if (!window.logClientError) return;

    const reason = event?.reason;
    const activeScreen = document.querySelector('.screen.active-screen')?.id || null;
    const hash = window.location.hash || '';
    const message = reason?.message || String(reason || 'Unknown promise rejection');
    const stack = reason?.stack || message;

    window.logClientError('Unhandled Promise Rejection', stack, {
        message,
        href: window.location.href,
        hash,
        current_screen: activeScreen,
        user_agent: navigator.userAgent,
        room_code: window.currentRoomCode || null,
        room_id: window.currentRoomId || null,
        action: window.__lastApiAction || window.__lastUiAction || null
    });
});

// === CONFIGURATION ===
window.__pgb_tma_marker_saved = window.location.hash.includes('tgWebAppData=') || window.location.hash.includes('tgWebAppPlatform=');
let loadedGames = {};
const APP_REPO = 'AntonioMarreti/party-games';
window.pendingScheduledGameDeepLinkId = window.pendingScheduledGameDeepLinkId || null;
window.pendingScheduledGameDeepLinkHandled = window.pendingScheduledGameDeepLinkHandled || false;
window.pendingRoomInviteDeepLink = window.pendingRoomInviteDeepLink || null;
window.pendingRoomInviteDeepLinkHandled = window.pendingRoomInviteDeepLinkHandled || false;

function extractStartAppParam(tg) {
    const telegramParam = tg?.initDataUnsafe?.start_param;
    if (telegramParam) return String(telegramParam);

    if (window.AuthManager?.getTelegramUrlStartParam) {
        const urlStartParam = window.AuthManager.getTelegramUrlStartParam(window.AuthManager.getTelegramInitDataFallback?.() || '');
        if (urlStartParam) return String(urlStartParam);
    }

    try {
        const url = new URL(window.location.href);
        const queryParam = url.searchParams.get('startapp') || url.searchParams.get('start_param');
        if (queryParam) return queryParam;
    } catch (e) {
        // noop
    }

    return '';
}

function parseScheduledDeepLinkId(rawParam) {
    const match = String(rawParam || '').match(/^scheduled_(\d+)$/);
    return match ? Number(match[1]) : 0;
}

function parseRoomInviteParam(rawParam) {
    const raw = String(rawParam || '').trim();
    if (!raw) return null;
    if (/^scheduled_\d+$/i.test(raw) || /^gameinfo_/i.test(raw)) return null;

    let candidate = raw;
    try {
        if (candidate.includes('startapp=')) {
            const url = new URL(candidate);
            const startapp = url.searchParams.get('startapp');
            if (startapp) candidate = startapp.trim();
        }
    } catch (e) {
        const m = candidate.match(/[?&]startapp=([^&#]+)/i);
        if (m && m[1]) {
            try {
                candidate = decodeURIComponent(m[1]).trim();
            } catch (_) {
                candidate = m[1].trim();
            }
        }
    }

    const tokenMatch = candidate.match(/^inv_([A-Za-z0-9]{6})_([a-fA-F0-9]{16})$/);
    if (tokenMatch) {
        const roomCode = tokenMatch[1].toUpperCase();
        const sig = tokenMatch[2].toLowerCase();
        return {
            roomCode,
            inviteToken: `inv_${roomCode}_${sig}`
        };
    }

    const codeMatch = candidate.match(/^(?:room_|join_)?([A-Za-z0-9]{6})$/i);
    if (codeMatch) {
        return {
            roomCode: codeMatch[1].toUpperCase(),
            inviteToken: ''
        };
    }

    return null;
}

window.parseRoomInviteParam = parseRoomInviteParam;

function getTelegramHashParam(name) {
    const rawHash = String(window.location.hash || '').replace(/^#/, '').replace(/\?/g, '&');
    if (!rawHash) return '';

    const prefix = `${name}=`;
    const part = rawHash.split('&').find(item => item.startsWith(prefix));
    if (!part) return '';

    try {
        return decodeURIComponent(part.slice(prefix.length));
    } catch (e) {
        return '';
    }
}

function isRealTelegramWebApp(tg) {
    return !!(tg && tg.__PGB_MOCK !== true);
}

function getTelegramPlatformFallback(tg = window.Telegram?.WebApp) {
    if (isRealTelegramWebApp(tg) && tg.platform) {
        return String(tg.platform);
    }

    const urlPlatform = getTelegramHashParam('tgWebAppPlatform');
    if (urlPlatform) {
        return urlPlatform;
    }

    return 'unknown';
}

function applyTelegramPlatformClass(tg) {
    const platform = String(getTelegramPlatformFallback(tg)).toLowerCase().replace(/[^a-z0-9_-]/g, '') || 'unknown';
    document.body.classList.forEach(className => {
        if (className.startsWith('tg-platform-')) {
            document.body.classList.remove(className);
        }
    });
    document.documentElement.classList.forEach(className => {
        if (className.startsWith('tg-platform-')) {
            document.documentElement.classList.remove(className);
        }
    });
    document.body.classList.add(`tg-platform-${platform}`);
    document.documentElement.classList.add(`tg-platform-${platform}`);
    document.documentElement.dataset.telegramPlatform = platform;
    document.body.dataset.telegramPlatform = platform;

    if (!isRealTelegramWebApp(tg) && getTelegramHashParam('tgWebAppPlatform') && typeof window.logAuthClientEvent === 'function') {
        window.logAuthClientEvent('tma_platform_from_url', { platform });
    }

    if (typeof window.updateDesktopFullscreenVisibility === 'function') {
        window.updateDesktopFullscreenVisibility();
    }
}

function waitForTelegramWebApp(timeoutMs = 3500) {
    if (isRealTelegramWebApp(window.Telegram?.WebApp)) {
        return Promise.resolve(window.Telegram.WebApp);
    }

    return new Promise(resolve => {
        const started = Date.now();
        const timer = setInterval(() => {
            if (isRealTelegramWebApp(window.Telegram?.WebApp)) {
                clearInterval(timer);
                resolve(window.Telegram.WebApp);
                return;
            }
            if (Date.now() - started >= timeoutMs) {
                clearInterval(timer);

                resolve(null);
            }
        }, 100);
    });
}

const telegramViewportLifecycle = {
    telegramWebApp: null,
    telegramListenerBound: false,
    windowResizeBound: false,
    visualResizeBound: false,
    visualScrollBound: false,
    rafId: 0
};

function applyTelegramViewportHeight() {
    const tg = telegramViewportLifecycle.telegramWebApp;
    const platform = String(getTelegramPlatformFallback(tg)).toLowerCase();
    const isMobile = platform === 'android' || platform === 'ios';
    const tmaHeight = isRealTelegramWebApp(tg) ? Number(tg.viewportStableHeight || tg.viewportHeight || 0) : 0;
    const visualHeight = Number(window.visualViewport?.height || 0);
    const browserHeight = visualHeight || Number(document.documentElement.clientHeight || window.innerHeight || 0);
    const height = isMobile && tmaHeight > 0 && browserHeight > 0
        ? Math.min(tmaHeight, browserHeight)
        : (isMobile ? (tmaHeight || browserHeight) : (browserHeight || tmaHeight));
    const roundedHeight = Math.round(height);

    if (roundedHeight > 0) {
        document.documentElement.style.setProperty('--app-viewport-height', `${roundedHeight}px`);
    }

    if (isRealTelegramWebApp(tg)) {
        if (tg.contentSafeAreaInset) {
            const cTop = Number(tg.contentSafeAreaInset.top || 0);
            const cBottom = Number(tg.contentSafeAreaInset.bottom || 0);
            const cLeft = Number(tg.contentSafeAreaInset.left || 0);
            const cRight = Number(tg.contentSafeAreaInset.right || 0);
            document.documentElement.style.setProperty('--tg-content-safe-area-inset-top', `${cTop}px`);
            document.documentElement.style.setProperty('--tg-content-safe-area-inset-bottom', `${cBottom}px`);
            document.documentElement.style.setProperty('--tg-content-safe-area-inset-left', `${cLeft}px`);
            document.documentElement.style.setProperty('--tg-content-safe-area-inset-right', `${cRight}px`);
        }
        if (tg.safeAreaInset) {
            const sTop = Number(tg.safeAreaInset.top || 0);
            const sBottom = Number(tg.safeAreaInset.bottom || 0);
            const sLeft = Number(tg.safeAreaInset.left || 0);
            const sRight = Number(tg.safeAreaInset.right || 0);
            document.documentElement.style.setProperty('--tg-safe-area-inset-top', `${sTop}px`);
            document.documentElement.style.setProperty('--tg-safe-area-inset-bottom', `${sBottom}px`);
            document.documentElement.style.setProperty('--tg-safe-area-inset-left', `${sLeft}px`);
            document.documentElement.style.setProperty('--tg-safe-area-inset-right', `${sRight}px`);
        }
    }
}

function scheduleTelegramViewportUpdate() {
    if (telegramViewportLifecycle.rafId) return;

    telegramViewportLifecycle.rafId = window.requestAnimationFrame(() => {
        telegramViewportLifecycle.rafId = 0;
        applyTelegramViewportHeight();
    });
}

const TELEGRAM_VIEWPORT_EVENTS = ['viewportChanged', 'safeAreaChanged', 'contentSafeAreaChanged'];

function updateTelegramViewportVars(tg) {
    const nextTelegramWebApp = isRealTelegramWebApp(tg) ? tg : null;
    if (nextTelegramWebApp !== telegramViewportLifecycle.telegramWebApp) {
        if (telegramViewportLifecycle.telegramListenerBound
            && telegramViewportLifecycle.telegramWebApp
            && typeof telegramViewportLifecycle.telegramWebApp.offEvent === 'function') {
            TELEGRAM_VIEWPORT_EVENTS.forEach(eventName => {
                try {
                    telegramViewportLifecycle.telegramWebApp.offEvent(eventName, scheduleTelegramViewportUpdate);
                } catch (e) {
                    // ignore
                }
            });
        }
        telegramViewportLifecycle.telegramWebApp = nextTelegramWebApp;
        telegramViewportLifecycle.telegramListenerBound = false;
    }

    if (!telegramViewportLifecycle.windowResizeBound) {
        window.addEventListener('resize', scheduleTelegramViewportUpdate, { passive: true });
        telegramViewportLifecycle.windowResizeBound = true;
    }

    if (window.visualViewport && !telegramViewportLifecycle.visualResizeBound) {
        window.visualViewport.addEventListener('resize', scheduleTelegramViewportUpdate, { passive: true });
        telegramViewportLifecycle.visualResizeBound = true;
    }

    const platform = String(getTelegramPlatformFallback(nextTelegramWebApp)).toLowerCase();
    const isMobile = platform === 'android' || platform === 'ios';
    if (window.visualViewport && isMobile && !telegramViewportLifecycle.visualScrollBound) {
        window.visualViewport.addEventListener('scroll', scheduleTelegramViewportUpdate, { passive: true });
        telegramViewportLifecycle.visualScrollBound = true;
    }

    if (nextTelegramWebApp
        && !telegramViewportLifecycle.telegramListenerBound
        && typeof nextTelegramWebApp.onEvent === 'function') {
        TELEGRAM_VIEWPORT_EVENTS.forEach(eventName => {
            try {
                nextTelegramWebApp.onEvent(eventName, scheduleTelegramViewportUpdate);
            } catch (e) {
                // ignore
            }
        });
        telegramViewportLifecycle.telegramListenerBound = true;
    }

    applyTelegramViewportHeight();
}

let telegramWebAppInitDone = false;
let lateTelegramWebAppInitScheduled = false;

let telegramDesktopFullscreenCloudSyncStarted = false;



window.syncTelegramDesktopFullscreenCloud = function() {
    if (telegramDesktopFullscreenCloudSyncStarted) return;

    const tg = window.Telegram?.WebApp;
    if (!tg || !tg.CloudStorage) return;

    telegramDesktopFullscreenCloudSyncStarted = true;

    try {
        tg.CloudStorage.getItem('pgb_telegram_desktop_fullscreen_enabled', (err, val) => {
            if (err) {
                console.debug('[Fullscreen] CloudStorage getItem error', err);
                return;
            }
            console.debug('[Fullscreen] CloudStorage getItem success', { value: val });

            if (val === '1' || val === '0') {
                const currentLocal = localStorage.getItem('pgb_telegram_desktop_fullscreen_enabled');
                if (currentLocal !== val) {
                    localStorage.setItem('pgb_telegram_desktop_fullscreen_enabled', val);
                    console.debug('[Fullscreen] Updated local setting from CloudStorage', { value: val });

                    const toggleEl = document.getElementById('setting-tdesktopFullscreen');
                    if (toggleEl) toggleEl.checked = (val === '1');

                    if (val === '1') {
                        const platform = String(window.getTelegramPlatformFallback ? window.getTelegramPlatformFallback(tg) : (tg.platform || '')).toLowerCase();
                        const isDesktop = window.isTelegramDesktopLikePlatform ? window.isTelegramDesktopLikePlatform(platform) : false;

                        if (isDesktop && tg.requestFullscreen && tg.isVersionAtLeast && tg.isVersionAtLeast('8.0')) {
                            try {
                                window.ThemeManager?.syncTelegramChromeForActiveScreen?.();
                                tg.requestFullscreen();
                                window.ThemeManager?.syncTelegramChromeForActiveScreen?.();
                            } catch (e) {
                                console.warn('CloudStorage requestFullscreen err', e);
                            }
                        }
                    }
                }
            }
        });
    } catch (e) {
        console.debug('[Fullscreen] CloudStorage get exception', e);
    }
};

function initTelegramWebAppShell(tg, context = 'startup') {
    if (!isRealTelegramWebApp(tg)) return false;



    try {
        if (tg.expand) {
            tg.expand();

        }

        window.ThemeManager?.syncTelegramChromeForActiveScreen?.();

        try {
            const platform = String(window.getTelegramPlatformFallback ? window.getTelegramPlatformFallback(tg) : (tg.platform || '')).toLowerCase();
            const isDesktop = window.isTelegramDesktopLikePlatform ? window.isTelegramDesktopLikePlatform(platform) : (platform === 'tdesktop' || platform === 'macos' || platform === 'mac');
            const isFullscreenEnabled = localStorage.getItem('pgb_telegram_desktop_fullscreen_enabled') === '1';

            if (!tg.requestFullscreen) {
                // api missing
            } else if (!tg.isVersionAtLeast || !tg.isVersionAtLeast('8.0')) {
                // version too low
            } else {
                if (!isDesktop || isFullscreenEnabled) {
                    try {
                        window.ThemeManager?.syncTelegramChromeForActiveScreen?.();
                        let res = tg.requestFullscreen();
                        if (res instanceof Promise) {
                            res
                                .then(() => window.ThemeManager?.syncTelegramChromeForActiveScreen?.())
                                .catch(e => console.warn('requestFullscreen rejected', e));
                        } else {
                            window.ThemeManager?.syncTelegramChromeForActiveScreen?.();
                        }
                    } catch (e) {
                        console.warn('requestFullscreen failed', e);
                    }
                }
            }
        } catch (e) {
        }

        if (tg.swipeBehavior && tg.swipeBehavior.disableVertical) {
            tg.swipeBehavior.disableVertical();
        } else if (tg.isVerticalSwipesEnabled !== undefined) {
            tg.isVerticalSwipesEnabled = false;
        }

        window.ThemeManager?.syncTelegramChromeForActiveScreen?.();
        if (tg.enableClosingConfirmation) tg.enableClosingConfirmation();
        if (tg.ready) tg.ready();
        document.body.classList.toggle('tg-dark-theme', tg.colorScheme === 'dark');
        applyTelegramPlatformClass(tg);
        updateTelegramViewportVars(tg);

        if (window.syncTelegramDesktopFullscreenCloud) {
            window.syncTelegramDesktopFullscreenCloud();
        }

        telegramWebAppInitDone = true;
        return true;
    } catch (e) {
        console.warn("Telegram WebApp init failed", e);
        return false;
    }
}

function scheduleLateTelegramWebAppInit(timeoutMs = 5000) {
    if (lateTelegramWebAppInitScheduled || telegramWebAppInitDone) return;
    lateTelegramWebAppInitScheduled = true;

    const started = Date.now();
    const timer = setInterval(() => {
        const tg = window.Telegram?.WebApp;
        if (isRealTelegramWebApp(tg)) {
            clearInterval(timer);
            initTelegramWebAppShell(tg, 'late');
            return;
        }

        if (Date.now() - started >= timeoutMs) {
            clearInterval(timer);
        }
    }, 250);
}

window.getTelegramPlatformFallback = getTelegramPlatformFallback;

window.isTelegramDesktopLikePlatform = function(platform) {
    const p = String(platform).toLowerCase();
    if (p === 'tdesktop' || p === 'macos' || p === 'mac') {
        return true;
    }

    if (p === 'unknown') {
        const ua = navigator.userAgent.toLowerCase();
        const isMobile = /iphone|ipad|ipod|android/i.test(ua);

        if (!isMobile) {
            const hasRealWebApp = !!(window.Telegram && window.Telegram.WebApp && window.Telegram.WebApp.__PGB_MOCK !== true);
            const hasHashMarker = window.location.hash.includes('tgWebAppData=') || window.location.hash.includes('tgWebAppPlatform=');
            const hasSavedMarker = window.__pgb_tma_marker_saved === true;
            const hasBodyClass = document.body.classList.contains('tg-platform-tdesktop') ||
                                 document.body.classList.contains('tg-platform-macos') ||
                                 document.body.classList.contains('tg-platform-mac');

            if (hasRealWebApp || hasHashMarker || hasSavedMarker || hasBodyClass) {
                return true;
            }
        }
    }

    return false;
};

window.toggleTdesktopFullscreen = function(enabled) {
    const val = enabled ? '1' : '0';
    localStorage.setItem('pgb_telegram_desktop_fullscreen_enabled', val);
    console.debug('[Fullscreen] Writing setting', { key: 'pgb_telegram_desktop_fullscreen_enabled', value: val, platform: window.getTelegramPlatformFallback ? window.getTelegramPlatformFallback() : 'unknown' });

    const tg = window.Telegram?.WebApp;
    if (tg && tg.CloudStorage) {
        try {
            tg.CloudStorage.setItem('pgb_telegram_desktop_fullscreen_enabled', val, (err, passed) => {
                if (err) console.debug('[Fullscreen] CloudStorage setItem error', err);
                else console.debug('[Fullscreen] CloudStorage setItem success', { value: val });
            });
        } catch (e) {
            console.debug('[Fullscreen] CloudStorage set exception', e);
        }
    }

    if (enabled) {
        if (tg && tg.requestFullscreen && tg.isVersionAtLeast && tg.isVersionAtLeast('8.0')) {
            try {
                window.ThemeManager?.syncTelegramChromeForActiveScreen?.();
                tg.requestFullscreen();
                window.ThemeManager?.syncTelegramChromeForActiveScreen?.();
            } catch (e) { console.warn('requestFullscreen error', e); }
        }
    } else {
        if (tg && typeof tg.exitFullscreen === 'function') {
            try { tg.exitFullscreen(); } catch (e) { console.warn('exitFullscreen error', e); }
        } else if (window.showAlert) {
            window.showAlert("Информация", "Изменение применится при следующем открытии Mini App.", "info");
        }
    }
};
function routePendingScheduledDeepLink() {
    const scheduledGameId = Number(window.pendingScheduledGameDeepLinkId || 0);
    if (!scheduledGameId) return;

    window.pendingScheduledGameDeepLinkHandled = true;

    if (typeof window.switchTab === 'function') {
        window.switchTab('games');
    }
    if (typeof window.switchRoomsMode === 'function') {
        window.switchRoomsMode('scheduled');
    } else if (typeof window.loadScheduledGames === 'function') {
        window.loadScheduledGames();
    }
}

window.routePendingScheduledDeepLink = routePendingScheduledDeepLink;

async function routePendingRoomInviteDeepLink(stateRes = null) {
    const pending = window.pendingRoomInviteDeepLink;
    if (!pending || window.pendingRoomInviteDeepLinkHandled) return false;

    // Mark consumed immediately so leaving the room can never trigger a re-join loop.
    window.pendingRoomInviteDeepLinkHandled = true;
    window.pendingRoomInviteDeepLink = null;

    const roomCode = String(pending.roomCode || '').trim().toUpperCase();
    const inviteToken = String(pending.inviteToken || '').trim();
    if (!roomCode) return false;

    const currentCode = String(stateRes?.room?.room_code || window.currentRoomCode || '').toUpperCase();
    const inRoom = (stateRes?.status === 'in_room') || Boolean(currentCode);

    if (inRoom && currentCode === roomCode) {
        window.roomMinimizedToHome = false;
        const isPlaying = (stateRes?.room?.status === 'playing' || window.currentRoomStatus === 'playing');
        if (typeof window.showScreen === 'function') {
            window.showScreen(isPlaying ? 'game' : 'room');
        }
        return true;
    }

    if (inRoom && currentCode && currentCode !== roomCode) {
        if (typeof window.showConfirmation === 'function') {
            window.showConfirmation(
                'Переход в комнату',
                `Выйти из текущей комнаты и перейти в ${roomCode}?`,
                async () => {
                    if (typeof window.joinRoom === 'function') {
                        await window.joinRoom(roomCode, '', { inviteToken });
                    }
                },
                { confirmText: 'Перейти' }
            );
            return true;
        }
    }

    if (typeof window.joinRoom === 'function') {
        await window.joinRoom(roomCode, '', { inviteToken });
        return true;
    }
    return false;
}

window.routePendingRoomInviteDeepLink = routePendingRoomInviteDeepLink;

function getAppVersionFromDOM() {
    try {
        const scripts = document.getElementsByTagName('script');
        for (let i = 0; i < scripts.length; i++) {
            const src = scripts[i].getAttribute('src');
            if (src && src.includes('js/app.js?v=')) {
                return src.split('v=')[1];
            }
        }
    } catch (e) {
        console.warn("Could not extract version from DOM:", e);
    }
    return 'Unknown';
}
const APP_VERSION_LOCAL = getAppVersionFromDOM();

function calculateLevel(xp) {
    if (!xp || xp < 0) return 1;
    return Math.floor(Math.sqrt(xp / 100)) + 1;
}

let isCheckingState = false;

function renderGameModuleLoadError(res, gameType, reason, details = '') {
    const gameArea = document.getElementById('game-area');
    if (!gameArea) return;

    window.__lastGameModuleLoadFailure = {
        res,
        gameType,
        reason,
        details
    };

    if (window.logClientError) {
        window.logClientError(
            'Game Module Load Failure',
            details || reason,
            {
                game_type: gameType,
                reason,
                room_status: res?.room?.status || null,
                room_id: res?.room?.id || null,
                room_code: res?.room?.room_code || null
            }
        );
    }

    gameArea.innerHTML = `
        <div class="p-4 d-flex flex-column align-items-center justify-content-center text-center h-100" style="padding-top: 24vh;">
            <div class="mb-3 text-danger opacity-75"><i class="bi bi-exclamation-octagon" style="font-size: 46px;"></i></div>
            <h3 class="mb-2" style="color: var(--text-main);">Не удалось загрузить игру</h3>
            <p class="text-muted mb-4" style="max-width: 320px;">Попробуйте обновить приложение или вернуться в комнату.</p>
            <div class="d-flex flex-wrap justify-content-center gap-2">
                <button type="button" class="btn btn-primary rounded-pill px-4" onclick="retryGameModuleLoad()">Повторить</button>
                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" onclick="returnToRoomFromGameError()">Вернуться в комнату</button>
            </div>
        </div>
    `;
}

window.retryGameModuleLoad = async function () {
    if (typeof window.checkState === 'function') {
        await window.checkState();
    }
};

window.returnToRoomFromGameError = async function () {
    const failure = window.__lastGameModuleLoadFailure || {};
    const res = failure.res;

    if (window.showScreen) {
        window.showScreen('room');
    }

    if (res?.room && typeof window.renderLobby === 'function') {
        window.renderLobby(res);
        return;
    }

    if (typeof window.leaveRoom === 'function') {
        await window.leaveRoom();
    }
};

function openSettingsScreen() {
    if (window.ThemeManager) window.ThemeManager.loadSettings();
    showScreen('settings');
    if (window.ScrollQA && typeof window.ScrollQA.refreshAccess === 'function') {
        window.ScrollQA.refreshAccess();
    }
    triggerHaptic('impact', 'medium');
}

function closeSettingsScreen() {
    showScreen('lobby');
    switchTab('profile');
    triggerHaptic('impact', 'light');
}

// === INITIALIZATION ===
document.addEventListener('DOMContentLoaded', async () => {
    // Splash Screen Failsafe: starts after DOMContentLoaded, so give slow networks time
    // to finish parsing before forcing a fallback screen.
    const splashTimeout = setTimeout(() => {
        const splash = document.getElementById('screen-splash');
        if (splash && splash.classList.contains('active-screen')) {
            console.warn("[App] Splash timeout reached. Forcing login screen.");
            if (window.logClientError) {
                const diag = {
                    tg_init: !!(window.Telegram && window.Telegram.WebApp),
                    tg_data_len: window.Telegram?.WebApp?.initData?.length || 0,
                    scripts: Array.from(document.scripts).map(s => s.src || 'inline').filter(s => s.includes('telegram') || s.includes('api-manager') || s.includes('auth-manager'))
                };
                window.logClientError("Splash Timeout (35s)", "App failed to load initial state within 35 seconds after DOMContentLoaded.", diag);
            }
            if (window.showScreen) window.showScreen('login');
            if (window.showAlert) window.showAlert("Медленное соединение", "Приложение загружается дольше обычного. Попробуйте войти вручную.", "warning");
        }
    }, 35000);

    const AVAILABLE_GAMES = window.AVAILABLE_GAMES;
    if (AVAILABLE_GAMES && AVAILABLE_GAMES.length > 0) {
        window.selectedGameId = AVAILABLE_GAMES[0].id;
    }

    if (typeof window.syncHomeCommunityBannerVisibility === 'function') {
        window.syncHomeCommunityBannerVisibility();
    }

    if (window.ThemeManager && window.ThemeManager.loadSettings) window.ThemeManager.loadSettings();
    if (window.UIManager && window.UIManager.setupModalClosing) window.UIManager.setupModalClosing();

    let tg = await waitForTelegramWebApp(3500);

    if (tg) {
        initTelegramWebAppShell(tg, 'startup');
    } else {
        console.warn("Telegram WebApp not found");

        scheduleLateTelegramWebAppInit();
    }
    applyTelegramPlatformClass(tg);
    updateTelegramViewportVars(tg);

    const startAppParam = extractStartAppParam(tg);
    const scheduledGameId = parseScheduledDeepLinkId(startAppParam);
    if (scheduledGameId > 0) {
        window.pendingScheduledGameDeepLinkId = scheduledGameId;
        window.pendingScheduledGameDeepLinkHandled = false;
    } else {
        const roomInviteDeepLink = parseRoomInviteParam(startAppParam);
        if (roomInviteDeepLink) {
            window.pendingRoomInviteDeepLink = roomInviteDeepLink;
            window.pendingRoomInviteDeepLinkHandled = false;
        }
    }

    fetchAppVersion();

    /* Main Application Logic
     */
    const hash = window.location.hash;
    if (hash.includes('auth_token=')) {
        const token = hash.split('auth_token=')[1].trim();
        if (window.AuthManager) window.AuthManager.setAuthToken(token);
        else if (window.StorageManager) await window.StorageManager.set('pg_token', token);
        else localStorage.setItem('pg_token', token);
        window.history.replaceState(null, null, window.location.pathname);
    }

    const logoutGroup = document.getElementById('logout-menu-item-group');
    safeStyle('login-loading', 'display', 'none');

    // Apply theme state safely without breaking startup
    if (window.ThemeManager && typeof window.ThemeManager.applyAccentColor === 'function') {
        window.ThemeManager.applyAccentColor();
    }

    // Load Token
    let currentToken;
    if (window.AuthManager && window.AuthManager.getAuthToken()) {
        currentToken = window.AuthManager.getAuthToken();
    } else {
        // Try StorageManager
        if (window.StorageManager) currentToken = await window.StorageManager.get('pg_token');
        else currentToken = localStorage.getItem('pg_token');
    }

    if (typeof currentToken === 'string') {
        currentToken = currentToken.trim();
    }

    // Sync back to AuthManager execution context if found
    if (currentToken && window.AuthManager && !window.AuthManager.getAuthToken()) {
        window.AuthManager.setAuthToken(currentToken);
    }

    const isMockWebApp = !!(tg?.__PGB_MOCK === true);
    if (isMockWebApp) tg = null;
    const hasTmaInitData = tg && typeof tg.initData === 'string' && tg.initData.trim().length > 0;
    const urlInitData = !hasTmaInitData && window.AuthManager?.getTelegramInitDataFallback
        ? window.AuthManager.getTelegramInitDataFallback()
        : '';
    const urlStartParam = urlInitData && window.AuthManager?.getTelegramUrlStartParam
        ? window.AuthManager.getTelegramUrlStartParam(urlInitData)
        : '';
    const urlPlatform = urlInitData && window.AuthManager?.getTelegramUrlPlatform
        ? window.AuthManager.getTelegramUrlPlatform()
        : 'unknown';
    const urlTg = urlInitData ? {
        initData: urlInitData,
        initDataUnsafe: urlStartParam ? { start_param: urlStartParam } : {},
        platform: urlPlatform,
        __PGB_URL_HASH_FALLBACK: true
    } : null;
    const authTg = hasTmaInitData ? tg : urlTg;
    const hasAuthInitData = !!(authTg && typeof authTg.initData === 'string' && authTg.initData.trim().length > 0);
    console.log('[Auth] token:', currentToken ? 'found' : 'missing', '| auth initData:', hasAuthInitData ? 'present' : 'empty');

    const loginStd = document.getElementById('login-methods-standard');
    const loginTma = document.getElementById('login-methods-tma');
    if (loginStd && loginTma) {
        if (hasAuthInitData) {
            loginStd.style.display = 'none';
            loginTma.style.display = 'block';
        } else {
            loginStd.style.display = 'block';
            loginTma.style.display = 'none';
        }
    }
    if (typeof updateDevLoginVisibility === 'function') updateDevLoginVisibility();
    if (!currentToken && typeof resumePendingBotAuth === 'function') resumePendingBotAuth();

    const hasRealWebApp = !!tg && tg.__PGB_MOCK !== true;
    if (!currentToken && !hasAuthInitData) {
        if (window.showScreen) window.showScreen('login');
        if (typeof showBotFallbackAvailable === 'function' && !hasRealWebApp) {
            showBotFallbackAvailable('auth_no_token_no_initdata_show_bot_fallback');
        }
    }

    if (currentToken) {

        if (window.AuthManager) await window.AuthManager.initApp(authTg || tg);
    } else if (hasAuthInitData) {
        if (window.AuthManager) await window.AuthManager.loginTMA(authTg, urlTg ? {
            source: 'url_hash',
            platform: urlPlatform
        } : {});
    } else {
        if (window.showScreen) window.showScreen('login');
    }

    const tmaInfoGroup = document.getElementById('tma-account-info-group');
    if (logoutGroup || tmaInfoGroup) {
        const isRealTMA = !!(window.Telegram && window.Telegram.WebApp && window.Telegram.WebApp.initData && window.Telegram.WebApp.initData.length > 0);
        const hashStr = window.location.hash || '';
        const hasHashTma = hashStr.includes('tgWebAppData=') || hashStr.includes('tgWebAppPlatform=');

        let isTMAFallback = false;
        if (window.AuthManager && typeof window.AuthManager.getTelegramUrlPlatform === 'function') {
            const plat = window.AuthManager.getTelegramUrlPlatform();
            if (['tdesktop', 'ios', 'android'].includes(plat)) isTMAFallback = true;
        }

        const bodyCls = document.body.className || '';
        const htmlCls = document.documentElement.className || '';
        const hasTmaClass = bodyCls.includes('tg-platform-tdesktop') || bodyCls.includes('tg-platform-ios') || bodyCls.includes('tg-platform-android') ||
                            htmlCls.includes('tg-platform-tdesktop') || htmlCls.includes('tg-platform-ios') || htmlCls.includes('tg-platform-android');

        const isTMA = isRealTMA || hasHashTma || isTMAFallback || hasTmaClass || (typeof hasAuthInitData !== 'undefined' && hasAuthInitData);

        if (logoutGroup) logoutGroup.style.display = isTMA ? 'none' : 'block';
        if (tmaInfoGroup) {
            tmaInfoGroup.style.display = isTMA ? 'block' : 'none';
        }
    }

    if (window.pendingScheduledGameDeepLinkId && !window.pendingScheduledGameDeepLinkHandled) {
        setTimeout(() => {
            routePendingScheduledDeepLink();
        }, 0);
    } else if (window.pendingRoomInviteDeepLink && !window.pendingRoomInviteDeepLinkHandled) {
        setTimeout(() => {
            routePendingRoomInviteDeepLink();
        }, 0);
    }

    // Success - Clear Splash Timeout
    clearTimeout(splashTimeout);
});

// === STATE MANAGEMENT ===
function stopGameBackgroundWorkExcept(activeGameType = null, reason = 'lifecycle') {
    const lifecycles = [
        ['bunker', 'stopBunkerTick'],
        ['wordclash_party', 'stopWordClashPartyTick'],
        ['brainbattle', 'stopBrainBattleAutoTick'],
        ['spyfall', 'clearSpyfallTimer'],
        ['minesweeper', 'stopMsTimer']
    ];

    lifecycles.forEach(([gameType, stopName]) => {
        if (activeGameType === gameType) return;
        if (typeof window[stopName] === 'function') {
            window[stopName](reason);
        }
    });
}

window.stopGameBackgroundWorkExcept = stopGameBackgroundWorkExcept;

window.addEventListener('screenChanged', (e) => {
    const id = e.detail.screenId;
    if (id === 'screen-game') {
        if (typeof updateReactionToolbarVisibility === 'function') {
            updateReactionToolbarVisibility();
        } else if (typeof renderReactionToolbar === 'function') {
            renderReactionToolbar();
        }
        if (!document.hidden && window.currentRoomCode && typeof window.checkState === 'function') {
            window.checkState();
        }
    } else {
        if (typeof hideReactionToolbar === 'function') hideReactionToolbar();
        stopGameBackgroundWorkExcept(null, 'screen_changed');
    }

    if (id === 'screen-settings' && window.syncColorButtonSelection) syncColorButtonSelection();

    const showcase = document.getElementById('screen-game-detail');
    if (id === 'screen-game-detail' && showcase && !showcase.dataset.swipeBound) {
        let touchStartX = 0;
        showcase.addEventListener('touchstart', e => { touchStartX = e.changedTouches[0].screenX; }, { passive: true });
        showcase.addEventListener('touchend', e => {
            const touchEndX = e.changedTouches[0].screenX;
            if (touchStartX < window.innerWidth * 0.2 && touchEndX - touchStartX > 100) window.showScreen('lobby');
        }, { passive: true });
        showcase.dataset.swipeBound = "true";
    }

    const catalog = document.getElementById('screen-game-catalog');
    if (id === 'screen-game-catalog' && catalog && !catalog.dataset.swipeBound) {
        let touchStartX = 0;
        catalog.addEventListener('touchstart', e => { touchStartX = e.changedTouches[0].screenX; }, { passive: true });
        catalog.addEventListener('touchend', e => {
            const touchEndX = e.changedTouches[0].screenX;
            if (touchStartX < window.innerWidth * 0.2 && touchEndX - touchStartX > 100) window.showScreen('lobby');
        }, { passive: true });
        catalog.dataset.swipeBound = "true";
    }
});

window.addEventListener('tabChanged', (e) => {
    const tabId = e.detail.tabId;
    if (tabId === 'leaderboard') {
        if (typeof loadLeaderboardList === 'function') loadLeaderboardList('friends');
    } else if (tabId === 'games') {
        if (window.renderLibrary) window.renderLibrary();
        const scheduledModeActive = document.querySelector('[data-rooms-mode="scheduled"]')?.classList.contains('active');
        if (scheduledModeActive && window.loadScheduledGames) {
            window.loadScheduledGames();
        } else if (window.loadPublicRooms) {
            window.loadPublicRooms();
        }
    }

    // Per user request, keep applying theme state to ensure header updates correctly.
    if (window.ThemeManager && typeof window.ThemeManager.applyAccentColor === 'function') {
        window.ThemeManager.applyAccentColor();
    }
});

let checkStatePromise = null;
let checkStateAbortController = null;
let checkStateSeq = 0;
let botNextDueTimer = null;
let roomSyncRetryTimer = null;
let consecutiveRoomSyncErrors = 0;
let roomSyncUnstableToastShown = false;

function clearRoomSyncRetryTimer() {
    if (roomSyncRetryTimer) {
        clearTimeout(roomSyncRetryTimer);
        roomSyncRetryTimer = null;
    }
}

function resetRoomSyncErrorState() {
    consecutiveRoomSyncErrors = 0;
    roomSyncUnstableToastShown = false;
    clearRoomSyncRetryTimer();
}

function scheduleRoomSyncRetry(attempt) {
    if (roomSyncRetryTimer) return;
    if (document.hidden || window.__pgSuspendPolling) return;
    if (window.RoomManager && window.RoomManager.getIsLeavingProcess()) return;
    if (!window.currentRoomId && !window.currentRoomCode) return;

    let delayMs = 0;
    if (attempt === 1) delayMs = 1200;
    else if (attempt === 2) delayMs = 2500;
    else return;

    roomSyncRetryTimer = setTimeout(() => {
        roomSyncRetryTimer = null;
        if (document.hidden || window.__pgSuspendPolling) return;
        if (window.RoomManager && window.RoomManager.getIsLeavingProcess()) return;
        if (!window.currentRoomId && !window.currentRoomCode) return;
        if (typeof window.checkState === 'function') {
            window.checkState({ isRetry: true });
        }
    }, delayMs);
}

function clearBotNextDueTimer() {
    if (botNextDueTimer) {
        clearTimeout(botNextDueTimer);
        botNextDueTimer = null;
    }
}

function scheduleBotNextDue(nextDueMs) {
    clearBotNextDueTimer();
    const delay = Number(nextDueMs || 0);
    if (!(delay > 0) || document.hidden || window.__pgSuspendPolling) return;
    const waitMs = Math.max(120, Math.min(delay + 80, 10000));
    botNextDueTimer = setTimeout(() => {
        botNextDueTimer = null;
        if (!document.hidden && !window.__pgSuspendPolling && window.currentRoomCode && typeof window.checkState === 'function') {
            window.checkState({ force: true });
        }
    }, waitMs);
}

window.clearBotNextDueTimer = clearBotNextDueTimer;
window.scheduleBotNextDue = scheduleBotNextDue;

function abortActiveCheckState() {
    checkStateSeq++;
    clearBotNextDueTimer();
    clearRoomSyncRetryTimer();
    if (checkStateAbortController) {
        try {
            checkStateAbortController.abort();
        } catch (e) {}
        checkStateAbortController = null;
    }
    checkStatePromise = null;
}

window.abortActiveCheckState = abortActiveCheckState;

window.checkState = async function (options = {}) {
    if (document.hidden && options.allowWhenHidden !== true) return;
    const isLeaving = window.RoomManager ? window.RoomManager.getIsLeavingProcess() : false;
    if (isLeaving) return;
    if (options.isRecovery || options.force) {
        abortActiveCheckState();
    }
    if (options.realtime && checkStatePromise) {
        await checkStatePromise;
        if (!options.valid() || document.hidden || window.__pgSuspendPolling) return;
    }
    if (checkStatePromise && !options.isRecovery && !options.force) return checkStatePromise;

    const reqSeq = ++checkStateSeq;
    const abortController = (typeof AbortController === 'function') ? new AbortController() : null;
    checkStateAbortController = abortController;

    const promise = (async () => {
        try {
            const res = await apiRequest(
                { action: 'get_state' },
                { timeoutMs: options.timeoutMs, startup: options.startup, signal: abortController ? abortController.signal : undefined }
            );

        if (reqSeq !== checkStateSeq || res?.status === 'aborted' || res?.is_aborted) {
            return { status: 'aborted', is_aborted: true };
        }
        if (!res) {
            return res;
        }

        if (window.RoomManager && window.RoomManager.getIsLeavingProcess()) return;

        // Protect active room/game/voice state from ANY transient network, timeout, HTTP 5xx, or unknown error.
        // Only explicit server statuses ('in_room', 'no_room', 'auth_error') may mutate room lifecycle.
        if (res.status !== 'in_room' && res.status !== 'no_room' && res.status !== 'auth_error') {
            if (Boolean(window.currentRoomId || window.currentRoomCode)) {
                if (window.RoomManager && typeof window.RoomManager.startPolling === 'function') {
                    window.RoomManager.startPolling();
                }
                consecutiveRoomSyncErrors++;
                if (consecutiveRoomSyncErrors >= 3 && !document.hidden && !roomSyncUnstableToastShown) {
                    roomSyncUnstableToastShown = true;
                    if (typeof window.showToast === 'function') {
                        window.showToast('Связь нестабильна, переподключаемся…', 'warning');
                    }
                }
                scheduleRoomSyncRetry(consecutiveRoomSyncErrors);
            }
            return res;
        }

        if (res.status === 'auth_error') {
            resetRoomSyncErrorState();
            window.RoomRealtime?.stop();
            if (window.VoiceDock && typeof window.VoiceDock.disconnectLive === 'function') {
                window.VoiceDock.disconnectLive('auth_error');
            }
            if (options.isRecovery) {
                if (window.AuthManager && typeof window.AuthManager.clearAuthSession === 'function') {
                    window.AuthManager.clearAuthSession();
                } else {
                    localStorage.removeItem('pg_token');
                }
                showScreen('login');
                return res;
            }

            if (window.AuthManager && typeof window.AuthManager.recoverSession === 'function') {
                const recoveryRes = await window.AuthManager.recoverSession();
                if (recoveryRes && recoveryRes.recovered) {
                    if (recoveryRes.state) {
                        return recoveryRes.state;
                    }
                    return window.checkState({ allowWhenHidden: true, isRecovery: true });
                }
            } else {
                if (window.AuthManager && typeof window.AuthManager.clearAuthSession === 'function') {
                    window.AuthManager.clearAuthSession();
                } else {
                    localStorage.removeItem('pg_token');
                }
                showScreen('login');
            }
            return res;
        }

        resetRoomSyncErrorState();

        if (res.players) window.currentGamePlayers = res.players;
        if (res.status === 'in_room' && res.room) {
            window.currentRoomState = res.room;
            window.currentRoomStatus = res.room.status || 'waiting';
        } else if (res.status === 'no_room') {
            window.currentRoomState = null;
        }
        if (window.VoiceDock && typeof window.VoiceDock.syncRoomLifecycle === 'function') {
            window.VoiceDock.syncRoomLifecycle();
        }
        if (typeof updateReactionToolbarVisibility === 'function') {
            updateReactionToolbarVisibility();
        }
        if (res.events && res.events.length > 0) handleReactions(res.events);

        // Handle Favorites
        if (res.favorites) window.userFavorites = res.favorites;
        else if (!window.userFavorites) window.userFavorites = []; // Default empty

        if (res.user) {
            if (window.SocialManager && window.SocialManager.renderCurrentUser) {
                window.SocialManager.renderCurrentUser(res.user);
            } else if (window.updateUserInfo) {
                window.updateUserInfo(res.user);
            }
        }

        if (res.new_achievements && res.new_achievements.length > 0) {
            if (typeof window.loadMyProfileStats === 'function') {
                window.loadMyProfileStats();
            }
        }

        if (res.status === 'in_room') {
            if (window.RoomManager) window.RoomManager.startPolling();

            window.currentRoomCode = res.room.room_code;
            window.currentRoomId = res.room.id;
            window.currentRoomState = res.room;
            window.currentRoomInviteToken = res.room.invite_token || '';
            window.currentRoomStatus = res.room.status || 'waiting';
            window.homeActiveInvite = null;
            window.RoomRealtime?.sync(res);
            delete res.ws_ticket;
            window.isHost = (res.is_host == 1);

            const isMenuScreen = ['settings', 'profile-edit', 'game-detail', 'game-catalog', 'friends', 'history', 'palettes', 'sessions', 'donate'].includes(window.location.hash.substring(1));
            const gameType = res.room.game_type; // Fix: Define gameType properly
            const roomStatus = res.room.status;
            const hasGameState = res.room.game_state !== null
                && res.room.game_state !== undefined
                && String(res.room.game_state).trim() !== '';
            const shouldRenderGame = gameType
                && gameType !== 'lobby'
                && roomStatus !== 'waiting'
                && (roomStatus === 'playing' || hasGameState);
            stopGameBackgroundWorkExcept(shouldRenderGame ? gameType : null, 'game_state_changed');
            if (gameType && gameType !== 'lobby') {
                window.selectedGameId = gameType;
            }
            if (gameType !== 'blokus' && typeof window.cleanupBlokusLifecycle === 'function') {
                window.cleanupBlokusLifecycle();
            }
            const gameConfig = Array.isArray(window.AVAILABLE_GAMES)
                ? window.AVAILABLE_GAMES.find(g => g.id === gameType)
                : null;
            const renderFnName = gameConfig?.renderFunction || `render_${gameType}`;

            if (!shouldRenderGame) {
                const gameArea = document.getElementById('game-area');
                if (gameArea && gameArea.innerHTML !== '') {
                    gameArea.innerHTML = '';
                }
                if (!isScreenActive('room') && !isMenuScreen && !window.roomMinimizedToHome) {
                    showScreen('room');
                }
                if (window.renderLobby) renderLobby(res);
                if (typeof window.renderHomePrimaryCta === 'function') window.renderHomePrimaryCta();
            } else {
                window.roomMinimizedToHome = false;
                if (typeof window.renderHomePrimaryCta === 'function') window.renderHomePrimaryCta();
                if (window.GameManager && window.GameManager.loadGameScript) {
                    try {
                        if (!window[renderFnName]) {
                            const gameArea = document.getElementById('game-area');
                            if (gameArea && !gameArea.querySelector('.spinner-border')) {
                                gameArea.innerHTML = `<div class="d-flex flex-column align-items-center justify-content-center h-100" style="padding-top: 30vh;"><div class="spinner-border text-primary mb-3"></div><div class="text-muted">Загрузка модуля игры...</div></div>`;
                            }
                        }
                        await window.GameManager.loadGameScript(gameType);
                    } catch (err) {
                        console.error("Failed to load game script:", err);
                        renderGameModuleLoadError(res, gameType, 'load_script_failed', err?.stack || err?.message || String(err));
                        return res;
                    }
                }

                let attempts = 0;
                while (!window[renderFnName] && attempts < 20) {
                    await new Promise(r => setTimeout(r, 100));
                    attempts++;
                }

                const renderFunc = window[renderFnName];
                if (typeof renderFunc === 'function') {
                    if (!isScreenActive('game') && !isMenuScreen) showScreen('game');
                    try {
                        renderFunc(res);
                    } catch (e) {
                        if (gameType === 'blokus' && typeof window.cleanupBlokusLifecycle === 'function') {
                            window.cleanupBlokusLifecycle();
                        }
                        console.error('Game Render Error:', e);
                        const gameArea = document.getElementById('game-area');
                        if (gameArea) gameArea.innerHTML = `<div class="p-5 text-center"><h3 class="mb-3 text-danger">Ошибка отображения</h3><p class="text-muted mb-4">${e.message}</p><button class="btn btn-outline-danger" onclick="leaveRoom()">Выйти</button></div>`;
                    }
                } else {
                    console.error(`Render function not found for ${gameType}: ${renderFnName}`);
                    renderGameModuleLoadError(
                        res,
                        gameType,
                        'render_function_missing',
                        `Render function not found: ${renderFnName}`
                    );
                }
            }

            const notifsCount = res.notifications ? res.notifications.length : 0;
            if (window.updateNotificationBadge) updateNotificationBadge(notifsCount);

            if (Number(res.bot_next_due_ms || 0) > 0) {
                scheduleBotNextDue(res.bot_next_due_ms);
            } else {
                clearBotNextDueTimer();
            }
        } else if (res.status === 'no_room') {
            clearBotNextDueTimer();
            if (window.RoomManager) window.RoomManager.stopPolling();
            stopGameBackgroundWorkExcept(null, 'left_room');
            window.currentRoomCode = null;
            window.currentRoomId = null;
            window.currentRoomState = null;
            window.currentRoomInviteToken = '';
            window.currentRoomStatus = null;
            window.roomMinimizedToHome = false;
            window.isHost = false;
            window.currentGamePlayers = [];
            const dismissedSet = window._dismissedInviteNotificationIds instanceof Set
                ? window._dismissedInviteNotificationIds
                : null;
            const incomingInvite = res.active_invite || null;
            window.homeActiveInvite = (incomingInvite && (!dismissedSet || !dismissedSet.has(Number(incomingInvite.notification_id))))
                ? incomingInvite
                : null;
            if (window.VoiceDock && typeof window.VoiceDock.disconnectLive === 'function') {
                window.VoiceDock.disconnectLive('no_room');
            }
            if (typeof hideReactionToolbar === 'function') hideReactionToolbar();
            if (typeof window.renderHomePrimaryCta === 'function') window.renderHomePrimaryCta();

            // Fix: Respect hash if present, otherwise fallback to lobby
            const hash = window.location.hash.substring(1);
            const isGarbage = hash.includes('tgWebAppData=') || hash.includes('tgWebAppVersion=');

            if (hash && !isGarbage && hash !== 'splash' && hash !== 'login' && hash !== 'room' && hash !== 'game') {
                if (window.handleRouting) window.handleRouting();
                else showScreen(hash);
            } else {
                showScreen('lobby');
            }

            if (window.renderPopularGames) {
                window.renderPopularGames();
            } else {
                setTimeout(() => { if (window.renderPopularGames) window.renderPopularGames(); }, 100);
            }
        }
        return res;
    } finally {
        if (checkStateAbortController === abortController) {
            checkStateAbortController = null;
        }
        if (checkStatePromise === promise) {
            checkStatePromise = null;
        }
    }
    })();
    checkStatePromise = promise;
    return promise;
}

// === DEBUG TOOLS ===
async function fetchAppVersion() {
    const el = document.getElementById('app-version-display');
    if (!el) return;

    try {
        const response = await fetch(`https://api.github.com/repos/${APP_REPO}/commits/main`);
        if (!response.ok) throw new Error('GitHub API Error');
        const data = await response.json();
        const shortSha = data.sha.substring(0, 7);
        const date = new Date(data.commit.author.date).toLocaleDateString();
        el.innerHTML = `v${APP_VERSION_LOCAL} <span class="opacity-50">•</span> ${shortSha} <span class="opacity-50">(${date})</span>`;
    } catch (e) {
        el.innerText = `v${APP_VERSION_LOCAL}`;
    }
}

async function loadGameScripts(files) {
    for (const file of files) {
        await new Promise((resolve, reject) => {
            const cleanPath = file.split('?')[0];
            if (file.endsWith('.css')) {
                const oldLink = document.querySelector(`link[href^="${cleanPath}"]`);
                if (oldLink && !file.includes('?')) return resolve();
                if (oldLink) oldLink.remove();
                const link = document.createElement('link');
                link.rel = 'stylesheet';
                link.href = `${file}${file.includes('?') ? '' : '?v=' + new Date().getTime()}`;
                link.onload = resolve;
                link.onerror = reject;
                document.head.appendChild(link);
            } else {
                const oldScript = document.querySelector(`script[src^="${cleanPath}"]`);
                if (oldScript && oldScript.dataset.loaded === '1' && !file.includes('?')) return resolve();
                if (oldScript) oldScript.remove();
                const script = document.createElement('script');
                script.src = `${file}${file.includes('?') ? '' : '?v=' + new Date().getTime()}`;
                script.onload = () => {
                    script.dataset.loaded = '1';
                    resolve();
                };
                script.onerror = (err) => {
                    script.remove();
                    reject(err);
                };
                document.head.appendChild(script);
            }
        });
    }
}

let visibilitySyncPromise = null;
let lastResumeSyncAt = 0;
const RESUME_THROTTLED_REASONS = new Set(['pageshow', 'focus']);

function triggerRoomResumeSync(reason = 'resume') {
    if (document.hidden || document.visibilityState === 'hidden') return null;

    const now = Date.now();
    if (RESUME_THROTTLED_REASONS.has(reason) && (now - lastResumeSyncAt) < 1500) {
        return visibilitySyncPromise;
    }
    lastResumeSyncAt = now;

    if (window.RoomRealtime && typeof window.RoomRealtime.resetBackoff === 'function') {
        window.RoomRealtime.resetBackoff();
    }

    const hasToken = !!(
        (window.APIManager && typeof window.APIManager.getAuthToken === 'function' && window.APIManager.getAuthToken()) ||
        localStorage.getItem('pg_token')
    );
    if (!hasToken) return null;

    if ((window.currentRoomCode || window.currentRoomId) && window.RoomManager && typeof window.RoomManager.startPolling === 'function') {
        window.RoomManager.startPolling();
    }

    if (!visibilitySyncPromise && typeof window.checkState === 'function') {
        visibilitySyncPromise = Promise.resolve(window.checkState({ visibilityResume: true, force: true, resumeReason: reason }))
            .finally(() => {
                visibilitySyncPromise = null;
            });
    }
    return visibilitySyncPromise;
}

window.triggerRoomResumeSync = triggerRoomResumeSync;

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') {
        abortActiveCheckState();
        clearRoomSyncRetryTimer();
        if (window.RoomManager) window.RoomManager.stopPolling();
        stopGameBackgroundWorkExcept(null, 'document_hidden');
    } else {
        triggerRoomResumeSync('visibilitychange');
    }
});

window.addEventListener('online', () => {
    triggerRoomResumeSync('online');
});

window.addEventListener('pageshow', () => {
    triggerRoomResumeSync('pageshow');
});

window.addEventListener('focus', () => {
    triggerRoomResumeSync('focus');
});

try {
    if (window.Telegram && window.Telegram.WebApp && typeof window.Telegram.WebApp.onEvent === 'function') {
        window.Telegram.WebApp.onEvent('activated', () => {
            triggerRoomResumeSync('tg_activated');
        });
    }
} catch (e) {}

document.addEventListener('DOMContentLoaded', () => {
    setTimeout(() => {
        try {
            const storedToken = localStorage.getItem('pg_token');
            const apiToken = (window.APIManager && typeof window.APIManager.getAuthToken === 'function') ? window.APIManager.getAuthToken() : null;
            const hasToken = !!(storedToken || apiToken);
            if (window.loadPublicRooms && hasToken) loadPublicRooms();
        } catch (e) {
            if (window.loadPublicRooms && localStorage.getItem('pg_token')) loadPublicRooms();
        }
    }, 1000);
});

// === DEBUG TOOLS ===
window.debugInterval = null;
window.toggleDebugHUD = function () {
    let hud = document.getElementById('debug-hud');
    if (hud) {
        hud.remove();
        if (window.debugInterval) clearInterval(window.debugInterval);
        return;
    }

    hud = document.createElement('div');
    hud.id = 'debug-hud';
    hud.style.cssText = 'position:fixed;top:0;left:0;background:rgba(0,0,0,0.8);color:#0f0;font-family:monospace;font-size:10px;padding:4px;z-index:99999;pointer-events:none;width:100px;';
    document.body.appendChild(hud);

    let frames = 0, lastTime = performance.now();
    function loop() {
        if (!document.getElementById('debug-hud')) return;
        frames++;
        const now = performance.now();
        if (now - lastTime >= 1000) {
            updateHUD(frames);
            frames = 0;
            lastTime = now;
        }
        requestAnimationFrame(loop);
    }
    requestAnimationFrame(loop);

    function updateHUD(currentFps) {
        const mem = window.performance && window.performance.memory ? Math.round(window.performance.memory.usedJSHeapSize / 1024 / 1024) : 'N/A';
        hud.innerHTML = `FPS: <span style="color:${currentFps < 30 ? 'red' : '#0f0'}">${currentFps}</span><br>DOM: ${document.getElementsByTagName('*').length}<br>MEM: ${mem} MB<br>Tick: ${window.bunkerTickInterval ? 'ON' : 'OFF'}<br>${window.innerWidth}x${window.innerHeight}`;
    }
};
window.startDebug = window.toggleDebugHUD;

window.tryGameNow = async function (gameId) {
    window.selectedGameId = gameId;
    if (window.triggerHaptic) triggerHaptic('impact', 'medium');
    if (typeof window.quickCreateRoom === 'function') {
        await window.quickCreateRoom({ gameType: gameId });
    } else if (window.createRoom) {
        await createRoom();
    }
};

window.MOODON_COMMUNITY_CHAT_URL = 'https://t.me/+4fQTfBtAm8U0MGFi';
const HOME_COMMUNITY_BANNER_STORAGE_KEY = 'moodon_hide_community_banner_v1';

window.syncHomeCommunityBannerVisibility = function () {
    const section = document.getElementById('home-community-chat-section');
    if (!section) return;
    let isHidden = false;
    try {
        isHidden = window.localStorage?.getItem(HOME_COMMUNITY_BANNER_STORAGE_KEY) === '1';
    } catch (_) {
        isHidden = false;
    }
    section.hidden = isHidden;
};

window.openCommunityChat = function (event) {
    if (event) {
        event.stopPropagation?.();
    }
    window.triggerHaptic?.('impact', 'light');
    const url = window.MOODON_COMMUNITY_CHAT_URL;
    const tg = window.Telegram?.WebApp;
    if (tg && tg.__PGB_MOCK !== true && typeof tg.openTelegramLink === 'function') {
        tg.openTelegramLink(url);
        return;
    }
    const opened = window.open(url, '_blank', 'noopener');
    if (!opened) {
        window.location.href = url;
    }
};

window.dismissHomeCommunityBanner = function (event) {
    event?.stopPropagation?.();
    event?.preventDefault?.();
    try {
        window.localStorage?.setItem(HOME_COMMUNITY_BANNER_STORAGE_KEY, '1');
    } catch (_) {
        // Ignore storage restrictions in private webviews
    }
    const section = document.getElementById('home-community-chat-section');
    if (section) {
        section.hidden = true;
    }
};
