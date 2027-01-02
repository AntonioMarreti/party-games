/**
 * Game Manager Module
 * Handles game state, synchronization events (reactions, pings), and game-specific UI effects.
 */

// === STATE ===
let reactionBuffer = { emoji: null, count: 0 };
let reactionThrottleTimer = null;
const lastSourceShowTime = new Map(); // Track when we last showed a user's nameplate
let seenReactionIds = new Map(); // Prevent duplicate event processing (TTL based)
const loadedGameScripts = new Set(); // Track loaded scripts to prevent duplicates
let isStartGamePending = false;
let gameShowcaseBackTarget = 'lobby';
let gameShowcaseBackButtonHandler = null;

// === DYNAMIC LOADING ===
async function loadGameScript(gameType) {
    const gameConfig = window.AVAILABLE_GAMES
        ? window.AVAILABLE_GAMES.find(g => g.id === gameType)
        : null;
    const renderFnName = gameConfig?.renderFunction || `render_${gameType}`;

    if (loadedGameScripts.has(gameType) || window[renderFnName]) {
        return Promise.resolve();
    }

    // 2. Determine files to load
    let filesToLoad = [];

    if (gameConfig) {
        if (Array.isArray(gameConfig.files) && gameConfig.files.length > 0) {
            filesToLoad = gameConfig.files.slice();
        } else {
            if (Array.isArray(gameConfig.css) && gameConfig.css.length > 0) {
                filesToLoad.push(...gameConfig.css);
            }
            if (Array.isArray(gameConfig.scripts) && gameConfig.scripts.length > 0) {
                filesToLoad.push(...gameConfig.scripts);
            }
        }
    } else {
        // Fallback for legacy/simple games
        const complexGames = ['bunker', 'wordclash'];
        const isComplex = complexGames.includes(gameType);

        if (isComplex) {
            filesToLoad = [`js/games/${gameType}/index.js`];
            // Also try to load CSS if not implicitly handled? 
            // Better to just rely on files array for complex games. 
            // But let's keep fallback logic just in case.
        } else {
            filesToLoad = [`js/games/${gameType}.js`];
        }
    }

    // 3. Helper to load a single script
    const loadScript = (src) => {
        return new Promise((resolve, reject) => {
            // Check if CSS
            if (src.endsWith('.css')) {
                if (!document.querySelector(`link[href^="${src}"]`)) {
                    const link = document.createElement('link');
                    link.rel = 'stylesheet';
                    link.href = `${src}?v=${window.APP_ASSET_VERSION || '1'}`;
                    document.head.appendChild(link);
                }
                resolve(); // CSS doesn't block
                return;
            }

            // Check if already loaded
            const existingScript = document.querySelector(`script[src^="${src}"]`);
            if (existingScript) {
                if (existingScript.dataset.loaded === '1') {
                    resolve();
                    return;
                }
                existingScript.remove();
            }

            const script = document.createElement('script');
            script.src = `${src}?v=${window.APP_ASSET_VERSION || '1'}`;
            script.async = false; // Important: Load in order!

            script.onload = () => {
                script.dataset.loaded = '1';
                resolve();
            };
            script.onerror = (e) => {
                script.remove();
                reject(new Error(`Failed to load ${src}`));
            };
            document.body.appendChild(script);
        });
    };

    // 4. Load all files sequentially
    try {
        for (const file of filesToLoad) {
            await loadScript(file);
        }
        loadedGameScripts.add(gameType);
    } catch (e) {
        console.error("Failed to load game scripts:", e);
        throw e;
    }
}


// === SYNC & REACTION SYSTEM ===

async function flushReactionBuffer() {
    if (!reactionBuffer.emoji || reactionBuffer.count === 0) return;
    const { emoji, count } = reactionBuffer;
    reactionBuffer = { emoji: null, count: 0 };
    reactionThrottleTimer = null;

    try {
        if (window.apiRequest) {
            await window.apiRequest({
                action: 'send_reaction',
                type: 'emoji',
                payload: JSON.stringify({ emoji, count })
            });
        }
    } catch (e) { console.error("Flush reactions failed", e); }
}

const GameManager = {
    // === PUBLIC API ===

    /**
     * Load game resources dynamically.
     * @param {string} gameType 
     */
    async loadGameScript(gameType) {
        return loadGameScript(gameType);
    },

    /**
     * Send a synchronization event to all players in the room.
     * @param {string} type - Event type (e.g. 'emoji', 'audio_ping')
     * @param {object} payload - Data payload
     */
    async sendSyncEvent(type, payload = {}) {
        try {
            if (window.apiRequest) {
                await window.apiRequest({
                    action: 'send_reaction',
                    type: type,
                    payload: JSON.stringify(payload)
                });
            }
        } catch (e) { console.error("Sync event failed", e); }
    },

    /**
     * Handle incoming sync events from the server (poll response).
     * @param {Array} events - List of event objects
     */
    handleReactions(events) {
        if (!events || !Array.isArray(events)) return;

        events.forEach(ev => {
            // Unique ID check (prefer DB event id when available for 12s voice_ptt window)
            const key = ev.id ? ('id_' + ev.id) : (ev.created_at + '_' + ev.user_id + '_' + ev.type);
            if (seenReactionIds.has(key)) return;
            seenReactionIds.set(key, Date.now());

            // Memory Leak Fix: Cleanup old entries by TTL (e.g., 30 seconds) instead of Set array shifting
            if (seenReactionIds.size > 500) {
                const now = Date.now();
                for (const [k, timestamp] of seenReactionIds.entries()) {
                    if (now - timestamp > 30000) {
                        seenReactionIds.delete(k);
                    }
                }
            }

            // Skip our own events (already shown/played locally)
            if (window.globalUser && ev.user_id == window.globalUser.id) return;

            let payload = {};
            try {
                payload = typeof ev.payload === 'string' ? JSON.parse(ev.payload || '{}') : (ev.payload || {});
            } catch (e) {
                payload = {};
            }

            // Voice PTT clips are independent of showReactions (hiding reactions must NOT mute voice)
            if (ev.type === 'voice_ptt') {
                if (window.VoiceDock && typeof window.VoiceDock.handleVoiceEvent === 'function') {
                    window.VoiceDock.handleVoiceEvent(ev, payload);
                }
                return;
            }

            // Suppress incoming reactions if user disabled them
            if (typeof isReactionsEnabled === 'function' && !isReactionsEnabled()) return;

            // Special: Audio Pings
            if (ev.type === 'audio_ping' || ev.type === 'catastrophe_audio') {
                this.handleAudioPing(ev, payload);
                return;
            }

            // Special: Chat / Text Bubbles
            if (ev.type === 'chat') {
                const text = payload.text || '...';
                const players = window.currentGamePlayers || [];
                const player = players.find(p => p.id == ev.user_id);
                const name = player ? (window.safeHTML(player.custom_name) || window.safeHTML(player.first_name)) : 'Bot';
                const avatar = player ? (player.photo_url || player.avatar_emoji) : '🤖';

                this.showFloatingText(text, { name, avatar });
                return;
            }

            const emoji = payload.emoji || '👍';
            const count = payload.count || 1;

            // If currently in waiting room lobby, show bubble directly over player's seat card
            if (window.currentRoomStatus === 'waiting' && window.LobbyStage?.showPlayerReaction) {
                window.LobbyStage.showPlayerReaction(ev.user_id, emoji);
                return;
            }

            // ... (rest of emoji logic) ...

            // Find player info for attribution
            const players = window.currentGamePlayers || [];
            const player = players.find(p => p.id == ev.user_id);
            const name = player ? (window.safeHTML(player.custom_name) || window.safeHTML(player.first_name)) : 'Игрок';
            const avatar = player ? (window.safeHTML(player.photo_url) || window.safeHTML(player.avatar_emoji)) : '👤';

            // Rate limit the "Source Bubble" (nameplate) to avoid stacking during continuous bursts
            const sourceKey = ev.user_id + '_' + emoji;
            const lastTime = lastSourceShowTime.get(sourceKey) || 0;
            const now = Date.now();
            let showSource = false;

            if (now - lastTime > 3000) {
                showSource = true;
                lastSourceShowTime.set(sourceKey, now);
            }

            const effectiveProducer = showSource ? { name, avatar } : null;

            if (count > 1) {
                this.showFloatingEmojiBurst(emoji, count, effectiveProducer);
            } else {
                this.showFloatingEmoji(emoji, effectiveProducer);
            }
        });
    },

    handleAudioPing(ev, payload) {
        // ... (existing code) ...
        const sound = payload.sound || payload.emoji;
        const playAt = payload.playAt; // Shared target timestamp (ms)
        const serverTimeOffset = window.serverTimeOffset || 0;

        if (window.audioManager) {
            if (playAt) {
                const nowOnServer = Date.now() + serverTimeOffset;
                const wait = playAt - nowOnServer;

                if (wait > 0) {
                    setTimeout(() => window.audioManager.play(sound), wait);
                    console.log(`[Sync] Scheduled ${sound} in ${Math.round(wait)}ms`);
                } else if (wait > -3000) {
                    window.audioManager.play(sound);
                }
            } else {
                window.audioManager.play(sound);
            }
        }
    },

    showFloatingText(text, producer) {
        const el = document.createElement('div');
        el.className = 'floating-chat-bubble';

        const avatarHtml = this.renderSafeReactionAvatar(producer.avatar);

        el.innerHTML = `
            <div class="chat-bubble-content">
                <div class="chat-avatar">${avatarHtml}</div>
                <div class="chat-text">
                    <div class="chat-name">${window.safeHTML(producer.name)}</div>
                    <div class="chat-message">${window.safeHTML(text)}</div>
                </div>
            </div>
        `;

        // Style
        // Random position near top/center
        const startX = 10 + Math.random() * 60; // 10% to 70% left
        const startY = 10 + Math.random() * 20; // 10% to 30% top

        el.style.left = startX + '%';
        el.style.top = startY + '%';

        const container = document.querySelector('.device-wrapper') || document.body;
        container.appendChild(el);

        // Sound
        if (window.audioManager) window.audioManager.play('pop');

        // Cleanup
        setTimeout(() => {
            el.classList.add('fading-out');
            setTimeout(() => el.remove(), 500);
        }, 5000); // Show for 5 seconds
    },

    /**
     * Show a single floating emoji.
     */
    showFloatingEmoji(emoji, producer = null, isBurstMember = false) {
        const el = document.createElement('div');
        el.className = 'floating-emoji' + (isBurstMember ? ' burst-member' : '');

        if (producer) {
            const avatarHtml = this.renderSafeReactionAvatar(producer.avatar);

            el.innerHTML = `
                <div class="reaction-bubble">
                    <span class="reaction-avatar">${avatarHtml}</span>
                    <span class="reaction-name">${window.safeHTML(producer.name)}</span>
                    <span class="reaction-symbol">${window.safeHTML(emoji)}</span>
                </div>
        `;
        } else {
            el.innerText = emoji;
        }

        // ROTATION FIX: Ensure --rotation is set for the animation
        const rotation = (Math.random() - 0.5) * 40; // +/- 20 deg
        el.style.setProperty('--rotation', rotation + 'deg');

        // Always append to DEVICE WRAPPER to ensure clipping (overflow: hidden) works
        // and reactions stay "inside the phone"
        const container = document.querySelector('.device-wrapper') || document.body;

        // Random Position logic
        const startX = 10 + Math.random() * 80;
        el.style.left = startX + '%';
        // Randomize sway
        el.style.setProperty('--sway', (Math.random() - 0.5) * 50 + 'px');

        container.appendChild(el);

        // Haptic Feedback for local user (if this function is called directly) or sync
        // Usually local user calls this directly for their own taps.
        // Sync events call this for others.

        // Cleanup
        setTimeout(() => el.remove(), 4000);
    },

    renderSafeReactionAvatar(avatar) {
        const value = String(avatar || '').trim();
        try {
            const url = new URL(value, window.location.href);
            if (url.protocol === 'http:' || url.protocol === 'https:') {
                const safeUrl = window.safeHTML ? window.safeHTML(url.href) : url.href;
                return `<img src="${safeUrl}" class="reaction-avatar-img" onerror="this.remove();">`;
            }
        } catch (e) {
            // plain emoji/text fallback
        }
        return window.safeHTML ? (window.safeHTML(value) || '👤') : (value || '👤');
    },

    showFloatingEmojiBurst(emoji, count, producer = null) {
        // Show one "main" bubble with attribution
        if (producer) {
            this.showFloatingEmoji(emoji, producer);
            count--; // The main one counts
        }

        // Show the rest as simple particles
        let spawned = 0;
        const interval = setInterval(() => {
            if (spawned >= count) {
                clearInterval(interval);
                return;
            }
            this.showFloatingEmoji(emoji, null, true);
            spawned++;
        }, 50); // Stagger by 50ms
    },

    /**
     * Send a local reaction (tapped by user).
     * Buffers requests to avoid hitting server too hard.
     */
    triggerReaction(emoji) {
        if (isSoloGame() || !isReactionsEnabled()) return;

        // 1. Show locally immediately
        this.showFloatingEmoji(emoji);

        // 2. Buffer for Network
        if (reactionBuffer.emoji === emoji) {
            reactionBuffer.count++;
        } else {
            // Flush previous if different emoji
            if (reactionBuffer.count > 0) flushReactionBuffer();
            reactionBuffer = { emoji: emoji, count: 1 };
        }

        // 3. Reset/Start Timer
        if (reactionThrottleTimer) clearTimeout(reactionThrottleTimer);
        reactionThrottleTimer = setTimeout(flushReactionBuffer, 1000); // 1 sec throttle

        // 4. Haptic
        if (window.triggerHaptic) window.triggerHaptic('impact', 'light');
    }
};

// === REACTION UI ===

const EMOJI_OPTIONS = ['😎', '👻', '🤖', '🐱', '💀', '👽', '🦊', '🐯', '🤴', '🥷', '🦁', '🦄', '🐼', '🐵', '🐸'];

function isReactionsEnabled() {
    if (window.ThemeManager && window.ThemeManager.settings && typeof window.ThemeManager.settings.showReactions !== 'undefined') {
        return Boolean(window.ThemeManager.settings.showReactions);
    }
    try {
        const stored = JSON.parse(localStorage.getItem('pgb_settings') || '{}');
        if (typeof stored.showReactions !== 'undefined') {
            return Boolean(stored.showReactions);
        }
    } catch (e) {}
    return true;
}

function setReactionsEnabled(enabled) {
    if (typeof window.toggleSetting === 'function') {
        window.toggleSetting('showReactions', Boolean(enabled));
    } else {
        try {
            const stored = JSON.parse(localStorage.getItem('pgb_settings') || '{}');
            stored.showReactions = Boolean(enabled);
            localStorage.setItem('pgb_settings', JSON.stringify(stored));
        } catch (e) {}
        if (window.ThemeManager && window.ThemeManager.settings) {
            window.ThemeManager.settings.showReactions = Boolean(enabled);
        }
    }
}

function getAuthoritativeGamePlayers() {
    if (Array.isArray(window.currentGamePlayers) && window.currentGamePlayers.length > 0) {
        return window.currentGamePlayers;
    }
    if (Array.isArray(window.currentRoomPlayers) && window.currentRoomPlayers.length > 0) {
        return window.currentRoomPlayers;
    }
    return [];
}

function getHumanGamePlayers() {
    const players = getAuthoritativeGamePlayers();
    return players.filter(p => Number(p?.is_bot || 0) !== 1);
}

function isSoloGame() {
    return getHumanGamePlayers().length <= 1;
}

function shouldShowReactionToolbar() {
    if (window.VoiceDock && typeof window.VoiceDock.computeDockVisibility === 'function') {
        const cfg = window.VoiceDock.getRoomVoiceConfig();
        return window.VoiceDock.computeDockVisibility({
            isSolo: isSoloGame(),
            showReactions: isReactionsEnabled(),
            voiceMode: cfg.mode,
            voiceCallUrl: cfg.callUrl
        }).visible;
    }
    if (!isReactionsEnabled()) {
        return false;
    }
    if (isSoloGame()) {
        return false;
    }
    return true;
}

function updateReactionToolbarVisibility() {
    if (window.VoiceDock && typeof window.VoiceDock.syncVisibility === 'function') {
        window.VoiceDock.syncVisibility();
        return;
    }
    const container = document.getElementById('reaction-container');
    const screen = document.getElementById('screen-game');
    const isGameActive = screen && (screen.classList.contains('active') || screen.style.display !== 'none');

    if (shouldShowReactionToolbar() && isGameActive) {
        if (!container) {
            renderReactionToolbar();
        } else {
            container.style.display = 'block';
        }
    } else if (container) {
        container.style.display = 'none';
        container.classList.remove('expanded');
    }
}

function renderReactionToolbar() {
    if (window.VoiceDock && typeof window.VoiceDock.render === 'function') {
        window.VoiceDock.render();
        return;
    }
    const screen = document.getElementById('screen-game');
    if (!screen) return;

    let container = document.getElementById('reaction-container');
    if (!container) {
        container = document.createElement('div');
        container.id = 'reaction-container';
        container.className = 'reaction-floating-wrapper';

        // Desktop Close Delay Logic (to cross the 12px gap safely)
        let hoverTimeout = null;
        container.addEventListener('mouseenter', () => {
            if (window.matchMedia('(hover: hover)').matches) {
                if (hoverTimeout) clearTimeout(hoverTimeout);
            }
        });
        container.addEventListener('mouseleave', () => {
            if (window.matchMedia('(hover: hover)').matches && container.classList.contains('expanded')) {
                hoverTimeout = setTimeout(() => {
                    container.classList.remove('expanded');
                }, 250);
            }
        });

        // 1. Trigger Button
        const trigger = document.createElement('button');
        trigger.className = 'reaction-trigger';
        trigger.innerHTML = '😊';
        trigger.onclick = (e) => {
            e.stopPropagation();
            container.classList.toggle('expanded');
        };

        // 2. Emoji Palette
        const palette = document.createElement('div');
        palette.className = 'reaction-palette';

        // 2a. Emojis row
        const emojisRow = document.createElement('div');
        emojisRow.className = 'reaction-palette-emojis';

        // Palette: Approval, Fun, Wow, Shock, Thinking, Waiting/Hurry
        const emojis = ['👍', '😂', '🔥', '😱', '🤔', '⏳'];
        emojis.forEach(e => {
            const btn = document.createElement('button');
            btn.className = 'reaction-palette-btn';

            let pressTimer = null;
            let pressInterval = null;
            let isHolding = false;
            let isPressed = false; // Protection against accidental mouseleave triggers

            const startPress = (ev) => {
                ev.preventDefault();
                ev.stopPropagation();
                isHolding = false;
                isPressed = true;

                pressTimer = setTimeout(() => {
                    isHolding = true;
                    pressInterval = setInterval(() => {
                        GameManager.triggerReaction(e);
                        btn.style.transform = `scale(${1.2 + Math.random() * 0.1})`;
                    }, 150);
                }, 350);
            };

            const endPress = (ev) => {
                ev.preventDefault();
                ev.stopPropagation();

                if (!isPressed) return;
                isPressed = false;

                const isCancel = ev.type === 'mouseleave';

                if (pressTimer) {
                    clearTimeout(pressTimer);
                    pressTimer = null;
                }
                if (pressInterval) {
                    clearInterval(pressInterval);
                    pressInterval = null;
                    btn.style.transform = '';
                    container.classList.remove('expanded');
                } else if (!isHolding && !isCancel) {
                    // Just a regular tap
                    GameManager.triggerReaction(e);
                    container.classList.remove('expanded');
                }
            };

            btn.addEventListener('mousedown', startPress);
            btn.addEventListener('touchstart', startPress, { passive: false });

            btn.addEventListener('mouseup', endPress);
            btn.addEventListener('touchend', endPress, { passive: false });
            btn.addEventListener('mouseleave', endPress);

            btn.innerText = e;
            emojisRow.appendChild(btn);
        });
        palette.appendChild(emojisRow);

        // 2b. Compact "Hide reactions" button
        const hideActionBtn = document.createElement('button');
        hideActionBtn.type = 'button';
        hideActionBtn.className = 'reaction-hide-action-btn';
        hideActionBtn.innerHTML = '<i class="bi bi-eye-slash"></i> <span>Скрыть реакции</span>';
        hideActionBtn.setAttribute('aria-label', 'Скрыть реакции');
        hideActionBtn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            container.classList.remove('expanded');
            setReactionsEnabled(false);
            updateReactionToolbarVisibility();
            if (typeof window.showToast === 'function') {
                window.showToast('Реакции скрыты. Вернуть их можно в настройках', 'info');
            }
        });
        palette.appendChild(hideActionBtn);

        // 3. Drag Logic (Vertical Only for edge reachability)
        let isDragging = false;
        let startY, startBottom;

        const onStart = (e) => {
            isDragging = true;
            startY = e.touches ? e.touches[0].clientY : e.clientY;
            startBottom = parseInt(getComputedStyle(container).bottom);
            container.classList.add('dragging');
        };

        const onMove = (e) => {
            if (!isDragging) return;
            const currentY = e.touches ? e.touches[0].clientY : e.clientY;
            const deltaY = startY - currentY; // Moving up reduces Y, so deltaY is positive
            let newBottom = startBottom + deltaY;

            // Constrain
            const threshold = 80;
            const max = window.innerHeight - 150;
            newBottom = Math.max(threshold, Math.min(max, newBottom));

            container.style.bottom = newBottom + 'px';
        };

        const onEnd = () => {
            if (isDragging) {
                isDragging = false;
                container.classList.remove('dragging');
                // Save position
                localStorage.setItem('reaction_pos_bottom', container.style.bottom);
            }
        };

        trigger.addEventListener('touchstart', onStart, { passive: true });
        window.addEventListener('touchmove', onMove, { passive: false });
        window.addEventListener('touchend', onEnd);

        trigger.addEventListener('mousedown', onStart);
        window.addEventListener('mousemove', onMove);
        window.addEventListener('mouseup', onEnd);

        container.appendChild(palette);
        container.appendChild(trigger);
        screen.appendChild(container);

        // Restore position
        const savedPos = localStorage.getItem('reaction_pos_bottom');
        if (savedPos) container.style.bottom = savedPos;

        // Close on outside click
        document.addEventListener('click', () => {
            container.classList.remove('expanded');
        });
    }

    if (!shouldShowReactionToolbar()) {
        container.style.display = 'none';
        container.classList.remove('expanded');
        return;
    }

    container.style.display = 'block';
}

function hideReactionToolbar() {
    if (window.VoiceDock && typeof window.VoiceDock.hide === 'function') {
        window.VoiceDock.hide();
        return;
    }
    const container = document.getElementById('reaction-container');
    if (container) {
        container.style.display = 'none';
        container.classList.remove('expanded');
    }
}

// === GAME DISCOVERY & SESSION ===

function renderLibrary() {
    const list = document.getElementById('library-list');
    if (!list) return;
    list.innerHTML = '';

    if (!window.AVAILABLE_GAMES) return;

    window.AVAILABLE_GAMES.forEach(game => {
        const card = document.createElement('div');
        card.className = 'game-list-card d-flex align-items-center mb-2 p-3 bg-white shadow-sm';
        card.style.borderRadius = '20px';

        const minPlayers = getCatalogMinPlayers(game);
        const minPlayersLabel = minPlayers === 1 ? 'Мин. 1 игрок' : `Мин. ${minPlayers} игрока`;

        card.innerHTML = `
            <div class="rounded-3 d-flex align-items-center justify-content-center text-white me-3" 
                 style="width: 50px; height: 50px; background: ${game.color || '#2E1A5B'}; font-size: 24px;">
                <i class="bi ${game.icon || 'bi-controller'}"></i>
            </div>
            <div class="flex-grow-1">
                <h6 class="mb-0 fw-bold text-dark">${game.name}</h6>
                <div class="text-muted small">${minPlayersLabel}</div>
            </div>
            <button class="btn btn-sm btn-light rounded-pill px-3 fw-bold text-primary" 
                    onclick="if (typeof quickCreateRoom === 'function') { quickCreateRoom({ gameType: '${game.id}', triggerEl: this }); }">
                Играть
            </button>
        `;
        list.appendChild(card);
    });
}

const HOME_GAME_RECOMMENDATIONS = {
    company: ['bunker', 'partybattle', 'wordclash_party', 'brainbattle', 'spyfall'],
    duo: ['tictactoe_ultimate', 'tictactoe', 'blokus', 'wordclash', 'backgammon_game'],
    solo: ['brainbattle', 'minesweeper_br', 'wordclash']
};

const HOME_GAME_COPY = {
    bunker: {
        description: 'Роли, споры и выживание'
    },
    partybattle: {
        description: 'Голосования и смешные вопросы'
    },
    brainbattle: {
        description: 'Быстрые вопросы на эрудицию'
    },
    tictactoe_ultimate: {
        description: 'Стратегическая дуэль на поле 9x9'
    },
    tictactoe: {
        description: 'Классическая быстрая дуэль'
    },
    blokus: {
        description: 'Настольная стратегия на двоих'
    },
    wordclash: {
        description: 'Словесная дуэль на скорость'
    },
    wordclash_party: {
        description: 'Один загадывает, остальные угадывают'
    },
    backgammon_game: {
        description: 'Классическая партия на двоих'
    },
    minesweeper_br: {
        description: 'Быстрый режим на внимательность'
    },
    spyfall: {
        description: 'Найди шпиона среди своих'
    }
};

function formatPlayersCountLabel(playersRaw) {
    const raw = String(playersRaw || '').trim();
    if (!raw) return '2+ игроков';
    if (/игрок/i.test(raw)) return raw;
    const matches = raw.match(/\d+/g);
    if (!matches || matches.length === 0) return raw;
    const lastNum = Number(matches[matches.length - 1]);
    const mod100 = lastNum % 100;
    const mod10 = lastNum % 10;
    let noun = 'игроков';
    if (mod100 < 11 || mod100 > 14) {
        if (mod10 === 1) noun = 'игрок';
        else if (mod10 >= 2 && mod10 <= 4) noun = 'игрока';
    }
    return `${raw} ${noun}`;
}

let homeGameFilter = 'company';

function getHomeRecommendedGames() {
    if (!window.AVAILABLE_GAMES) return [];

    const ids = HOME_GAME_RECOMMENDATIONS[homeGameFilter] || HOME_GAME_RECOMMENDATIONS.company;
    const selected = ids
        .map(id => window.AVAILABLE_GAMES.find(game => game.id === id))
        .filter(Boolean);

    if (selected.length > 0) return selected;
    return window.AVAILABLE_GAMES.slice(0, 4);
}

function bindHomeGameFilters() {
    const filters = document.querySelectorAll('[data-home-game-filter]');
    filters.forEach(btn => {
        if (btn.dataset.bound === 'true') return;
        btn.dataset.bound = 'true';
        btn.addEventListener('click', () => {
            homeGameFilter = btn.getAttribute('data-home-game-filter') || 'company';
            filters.forEach(item => item.classList.toggle('active', item === btn));
            renderPopularGames();
            if (window.ThemeManager) window.ThemeManager.triggerHaptic('selection', 'light');
        });
    });
}

function renderPopularGames() {
    const list = document.getElementById('popular-games-list');
    if (!list) return;

    list.innerHTML = '';
    bindHomeGameFilters();

    if (!window.AVAILABLE_GAMES) {
        console.warn('renderPopularGames: No games available');
        return;
    }

    const gamesToShow = getHomeRecommendedGames().slice(0, 2);

    gamesToShow.forEach(game => {
        const card = document.createElement('div');
        card.className = 'recommended-game-card clickable';
        card.setAttribute('role', 'button');
        card.setAttribute('tabindex', '0');
        card.onclick = () => openGameShowcase(game.id);
        card.onkeydown = (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                openGameShowcase(game.id);
            }
        };

        const iconColor = game.color || '#6c757d';
        const safeName = window.safeHTML ? window.safeHTML(game.name) : game.name;
        const display = HOME_GAME_COPY[game.id] || {};
        const safeDescription = window.safeHTML
            ? window.safeHTML(display.description || game.description || '')
            : (display.description || game.description || '');
        const players = formatPlayersCountLabel(game.stats && game.stats.players ? game.stats.players : '2+');
        const time = (game.stats && game.stats.time) ? game.stats.time : '10-20 мин';

        card.innerHTML = `
            <div class="recommended-game-icon" style="background-color: ${iconColor};">
                <i class="bi ${game.icon || 'bi-controller'}"></i>
            </div>
            <div class="recommended-game-body">
                <div class="recommended-game-name">${safeName}</div>
                <div class="recommended-game-desc">${safeDescription}</div>
                <div class="recommended-game-meta">
                    <span>${players}</span>
                    <span class="recommended-game-meta-dot" aria-hidden="true">·</span>
                    <span>${time}</span>
                </div>
            </div>
            <button type="button" class="btn-unstyled recommended-game-play-btn"
                onclick="event.stopPropagation(); if (typeof quickCreateRoom === 'function') quickCreateRoom({ gameType: '${game.id}', triggerEl: this });"
                aria-label="Играть в ${safeName}">
                Играть
            </button>
        `;
        list.appendChild(card);
    });

}

function getCatalogGameMeta(game) {
    const players = game?.stats?.players || '2+';
    const time = game?.stats?.time || '10-20 мин';
    const difficulty = game?.stats?.difficulty || '';
    return { players, time, difficulty };
}

function getCatalogCategoryLabel(game) {
    const labels = {
        party: 'Для компании',
        logic: 'Логика',
        strategy: 'Стратегия'
    };
    return labels[game?.category] || 'Игра';
}

function getCatalogMinPlayers(game) {
    const raw = String(game?.stats?.players || '');
    const match = raw.match(/\d+/);
    return match ? Number(match[0]) : 2;
}

function getCatalogMaxPlayers(game) {
    const raw = String(game?.stats?.players || '');
    const matches = raw.match(/\d+/g);
    if (!matches || matches.length === 0) return 2;
    return Number(matches[matches.length - 1]);
}

function getCatalogMinTime(game) {
    const raw = String(game?.stats?.time || '');
    const match = raw.match(/\d+/);
    return match ? Number(match[0]) : 999;
}

const gameCatalogState = {
    category: 'all',
    query: ''
};

function filterCatalogGames(games, category) {
    switch (category) {
        case 'favorites':
            return games.filter(game => window.userFavorites && window.userFavorites.includes(game.id));
        case 'company':
            return games.filter(game => game.category === 'party' || getCatalogMaxPlayers(game) >= 3);
        case 'duo':
            return games.filter(game => getCatalogMinPlayers(game) <= 2 && getCatalogMaxPlayers(game) >= 2);
        case 'solo':
            return games.filter(game => getCatalogMinPlayers(game) <= 1);
        case 'party':
        case 'logic':
        case 'strategy':
            return games.filter(game => game.category === category);
        default:
            return games;
    }
}

function filterCatalogGamesByQuery(games, query) {
    const needle = String(query || '').trim().toLowerCase();
    if (!needle) return games;

    return games.filter(game => {
        const haystack = [
            game.name,
            game.description,
            game.category,
            game.stats?.players,
            game.stats?.time,
            game.stats?.difficulty
        ].filter(Boolean).join(' ').toLowerCase();

        return haystack.includes(needle);
    });
}

function renderAllGames(category = gameCatalogState.category, query = gameCatalogState.query) {
    const list = document.getElementById('all-games-list');
    if (!list) return;

    list.innerHTML = '';
    if (!window.AVAILABLE_GAMES) return;

    gameCatalogState.category = category || 'all';
    gameCatalogState.query = query || '';

    const filteredByCategory = filterCatalogGames(window.AVAILABLE_GAMES, gameCatalogState.category);
    const filteredGames = filterCatalogGamesByQuery(filteredByCategory, gameCatalogState.query);
    const count = document.getElementById('game-catalog-count');
    if (count) count.innerText = String(filteredGames.length);

    if (filteredGames.length === 0) {
        const isFav = gameCatalogState.category === 'favorites';
        list.innerHTML = `
            <div class="catalog-empty-state text-center py-5">
                <i class="bi ${isFav ? 'bi-heart' : 'bi-controller'} mb-2 d-block text-muted opacity-50" style="font-size: 40px;" aria-hidden="true"></i>
                <div class="catalog-empty-title fw-bold fs-6 mb-1">${isFav ? 'В избранном пока пусто' : 'Игр не найдено'}</div>
                <div class="catalog-empty-text text-muted small">${isFav ? 'Нажмите на сердечко у любой игры, чтобы добавить её сюда.' : 'Попробуйте другой формат или измените поиск.'}</div>
            </div>
        `;
        return;
    }

    filteredGames.forEach(game => {
        const card = document.createElement('button');
        card.type = 'button';
        card.className = 'catalog-game-card';
        card.onclick = () => openGameShowcase(game.id);

        const iconColor = game.color || '#6c757d';
        const isLiked = window.userFavorites && window.userFavorites.includes(game.id);
        const heartIcon = isLiked ? 'bi-heart-fill' : 'bi-heart';
        const heartColor = isLiked
            ? '#dc3545'
            : 'color-mix(in srgb, var(--status-warning), var(--text-main) 48%)';
        const safeName = window.safeHTML ? window.safeHTML(game.name) : game.name;
        const safeDescription = window.safeHTML ? window.safeHTML(game.description || '') : (game.description || '');
        const meta = getCatalogGameMeta(game);
        const safePlayers = window.safeHTML ? window.safeHTML(meta.players) : meta.players;
        const safeTime = window.safeHTML ? window.safeHTML(meta.time) : meta.time;
        const safeDifficulty = window.safeHTML ? window.safeHTML(meta.difficulty) : meta.difficulty;
        const safeLabel = window.safeHTML ? window.safeHTML(getCatalogCategoryLabel(game)) : getCatalogCategoryLabel(game);

        const thumbHtml = game.promoImage
            ? `<img src="${game.promoImage}?v=3559" alt="${safeName}" class="catalog-game-thumb-img" loading="lazy">`
            : `<i class="bi ${game.icon || 'bi-controller'}" style="color: white; font-size: 24px;"></i>`;

        card.innerHTML = `
            <div class="catalog-game-thumb" style="${game.promoImage ? '' : `background-color: ${iconColor};`}">
                ${thumbHtml}
            </div>
            <div class="catalog-game-info">
                <div class="catalog-game-topline">
                    <div class="catalog-game-name">${safeName}</div>
                    <div class="catalog-game-category">${safeLabel}</div>
                </div>
                <div class="catalog-game-desc">${safeDescription}</div>
                <div class="catalog-game-meta">
                    <span><i class="bi bi-people-fill" aria-hidden="true"></i>${safePlayers}</span>
                    <span><i class="bi bi-clock-fill" aria-hidden="true"></i>${safeTime}</span>
                    ${safeDifficulty ? `<span><i class="bi bi-bar-chart-fill" aria-hidden="true"></i>${safeDifficulty}</span>` : ''}
                </div>
            </div>
            <div class="catalog-game-like" onclick="event.stopPropagation(); toggleGameLike('${game.id}', this)" data-like-game-id="${game.id}" role="button" aria-label="В избранное">
                <i class="bi ${heartIcon}" style="color: ${heartColor}"></i>
            </div>
        `;
        list.appendChild(card);
    });
}

function bindGameCatalogControls() {
    const searchInput = document.getElementById('game-catalog-search-input');
    if (searchInput && searchInput.dataset.bound !== 'true') {
        searchInput.dataset.bound = 'true';
        searchInput.addEventListener('input', () => {
            renderAllGames(gameCatalogState.category, searchInput.value);
        });
    }

    // Bind Filter Tabs for Catalog
    const catalogFilters = document.querySelectorAll('#game-cat-filters-catalog .catalog-filter-pill');
    catalogFilters.forEach(btn => {
        if (btn.dataset.bound === 'true') return;
        btn.dataset.bound = 'true';

        btn.addEventListener('click', () => {
            catalogFilters.forEach(item => item.classList.toggle('active', item === btn));

            const cat = btn.getAttribute('data-cat') || 'all';
            const query = document.getElementById('game-catalog-search-input')?.value || '';
            renderAllGames(cat, query);
            if (window.ThemeManager) window.ThemeManager.triggerHaptic('selection', 'light');
        });
    });
}

function openGameCatalog(initialCategory = 'all') {
    gameCatalogState.category = initialCategory || 'all';
    gameCatalogState.query = '';

    document.querySelectorAll('#game-cat-filters-catalog .catalog-filter-pill').forEach(btn => {
        btn.classList.toggle('active', btn.getAttribute('data-cat') === gameCatalogState.category);
    });

    const searchInput = document.getElementById('game-catalog-search-input');
    if (searchInput) searchInput.value = '';

    bindGameCatalogControls();
    renderAllGames(gameCatalogState.category, gameCatalogState.query);
    showScreen('game-catalog');

    if (window.ThemeManager) window.ThemeManager.triggerHaptic('impact', 'light');
}

function getGameShowcaseBackTarget() {
    const catalog = document.getElementById('screen-game-catalog');
    if (catalog?.classList.contains('active-screen')) return 'game-catalog';
    return 'lobby';
}

function hideGameShowcaseBackButton() {
    const tgBackButton = window.Telegram?.WebApp?.BackButton;
    if (!tgBackButton) return;

    if (gameShowcaseBackButtonHandler && typeof tgBackButton.offClick === 'function') {
        tgBackButton.offClick(gameShowcaseBackButtonHandler);
    }
    gameShowcaseBackButtonHandler = null;
    tgBackButton.hide();
}

function closeGameShowcase() {
    hideGameShowcaseBackButton();

    const target = gameShowcaseBackTarget || 'lobby';
    if (target === 'game-catalog' && document.getElementById('screen-game-catalog')) {
        window.showScreen('game-catalog');
        return;
    }

    if (window.showScreen) window.showScreen('lobby');
}

function openGameShowcase(gameId) {
    const game = window.AVAILABLE_GAMES.find(g => g.id === gameId);
    if (!game) return;
    gameShowcaseBackTarget = getGameShowcaseBackTarget();

    const detailScreen = document.getElementById('screen-game-detail');
    if (detailScreen) {
        detailScreen.style.zIndex = '1000';
    }

    // Elements
    const headerTitle = document.getElementById('game-detail-header-title');
    const loreArea = document.getElementById('game-detail-lore');
    const demoArea = document.getElementById('game-detail-demo-area');
    const rulesList = document.getElementById('game-detail-rules');
    const heroImg = document.getElementById('game-detail-image-container');
    const iconWrap = document.getElementById('game-detail-icon-wrap');
    const icon = document.getElementById('game-detail-icon');
    const subtitle = document.getElementById('game-detail-subtitle');
    const likeBtn = document.getElementById('game-detail-like-btn');

    // Stats
    const statPlayers = document.getElementById('stat-players');
    const statTime = document.getElementById('stat-time');
    const statDifficulty = document.getElementById('stat-difficulty');

    // Populate Data
    if (headerTitle) headerTitle.innerText = game.name;
    if (subtitle) {
        const catLabel = getCatalogCategoryLabel(game);
        const playersLabel = game.stats?.players ? `${game.stats.players} игроков` : '';
        subtitle.innerText = [catLabel, playersLabel].filter(Boolean).join(' • ');
    }
    if (loreArea) loreArea.innerHTML = game.longDescription || game.description || 'Описание скоро появится!';
    if (icon) icon.className = `bi ${game.icon || 'bi-controller'}`;
    if (iconWrap) {
        const color = game.color || '#666';
        iconWrap.style.background = color;
        iconWrap.style.backgroundImage = 'linear-gradient(135deg, rgba(255,255,255,0.3) 0%, rgba(255,255,255,0) 50%, rgba(0,0,0,0.1) 100%)';
        iconWrap.style.boxShadow = '0 8px 16px rgba(0,0,0,0.1)';
    }

    // Like Button Logic (Scalable SVG Animation)
    if (likeBtn) {
        const isLiked = window.userFavorites && window.userFavorites.includes(game.id);

        // Initial State
        if (isLiked) {
            likeBtn.classList.add('active');
        } else {
            likeBtn.classList.remove('active');
        }

        likeBtn.onclick = (e) => {
            e.stopPropagation();
            if (window.toggleGameLike) {
                // Optimistic UI update for SVG
                const isActive = likeBtn.classList.contains("active"); likeBtn.classList.add("animating"); setTimeout(() => likeBtn.classList.remove("animating"), 1000);

                if (isActive) {
                    likeBtn.classList.remove('active');
                } else {
                    likeBtn.classList.add('active');
                }

                window.toggleGameLike(game.id, likeBtn).catch((err) => {
                    // Revert on error
                    if (isActive) likeBtn.classList.add('active');
                    else likeBtn.classList.remove('active');
                });
            } else {
            }
        };
    }

    // Populate Gallery
    if (demoArea) {
        demoArea.innerHTML = '';
        if (game.gallery && game.gallery.length > 0) {
            const galleryHeader = document.createElement('h2');
            galleryHeader.className = 'fw-bold mb-4';
            galleryHeader.style.cssText = 'font-size: 22px; letter-spacing: -0.5px; color: var(--text-main);';
            galleryHeader.innerText = 'Примеры игры';
            demoArea.appendChild(galleryHeader);

            game.gallery.forEach(item => {
                if (item.type === 'html') {
                    const blockWrap = document.createElement('div');
                    blockWrap.className = 'mb-4';
                    const label = item.label || 'Игровой процесс';
                    blockWrap.innerHTML = `
                        <div class="text-muted small fw-bold text-uppercase mb-3" style="letter-spacing: 1px; font-size: 10px;">${label}</div>
                        ${item.content}
                    `;
                    demoArea.appendChild(blockWrap);
                }
            });
        }
    }

    // Rules
    if (rulesList) {
        rulesList.innerHTML = '';
        if (game.rules) {
            game.rules.forEach((rule, idx) => {
                const item = document.createElement('div');
                item.className = 'rule-v3-item d-flex align-items-start py-3';
                if (idx < game.rules.length - 1) {
                    item.style.borderBottom = '1px solid var(--divider)';
                }

                item.innerHTML = `
                    <div class="rule-icon-box me-3 d-flex align-items-center justify-content-center" 
                         style="width: 28px; height: 28px; background: transparent; color: ${game.color}; font-size: 18px; flex-shrink: 0;">
                        <i class="bi ${rule.icon}"></i>
                    </div>
                    <div class="rule-text" style="color: var(--text-main); font-size: 16px; font-weight: 500; line-height: 1.4; flex: 1; padding-top: 2px;">
                        ${rule.text}
                    </div>
                `;
                rulesList.appendChild(item);
            });
        }
    }

    if (statPlayers) statPlayers.innerText = game.stats ? game.stats.players : '-';
    if (statTime) statTime.innerText = game.stats ? game.stats.time : '-';
    if (statDifficulty) statDifficulty.innerText = game.stats ? game.stats.difficulty : '-';

    // Hero Image
    const heroFixed = document.getElementById('game-detail-hero-fixed');
    if (heroFixed) {
        heroFixed.style.setProperty('--game-hero-accent', game.color || 'var(--app-accent)');
    }
    if (heroImg) {
        if (game.promoImage) {
            heroImg.innerHTML = `
                <img src="${game.promoImage}?v=3559" class="h-100 w-100 game-detail-hero-img" style="object-fit: cover; object-position: center; display: block; border: none;">
                <div class="game-detail-hero-tint" aria-hidden="true"></div>
                <!-- Gradient Overlay for Header Readability -->
                <div class="game-detail-hero-scrim-top" style="position:absolute; top:0; left:0; width:100%; height:120px; background: linear-gradient(to bottom, rgba(0,0,0,0.65) 0%, transparent 100%); z-index: 2;"></div>
                <!-- Bottom Gradient into card -->
                <div class="game-detail-hero-scrim-bottom" style="position:absolute; bottom:0; left:0; width:100%; height:90px; background: linear-gradient(to top, rgba(0,0,0,0.45) 0%, transparent 100%); z-index: 2;"></div>
            `;
        } else {
            heroImg.innerHTML = `
                <div class="game-detail-hero-fallback" style="width:100%; height:100%; background: linear-gradient(135deg, ${game.color || '#2563eb'} 0%, var(--primary-color) 100%); display: flex; align-items: center; justify-content: center; font-size: 100px; color: rgba(255,255,255,0.25);">
                    <i class="bi ${game.icon || 'bi-controller'}"></i>
                </div>
            `;
        }
    }

    // Button Logic - Direct assignment for maximum reliability
    const tryBtn = document.getElementById('btn-try-game-now');
    const headerBtn = document.getElementById('btn-header-try-now');

    const tryHandler = (e) => {
        if (e) e.stopPropagation();

        // 1. Force hide the detail screen immediately from the handler
        const detail = document.getElementById('screen-game-detail');
        if (detail) {
            detail.style.setProperty('display', 'none', 'important');
            detail.style.zIndex = '-1'; // Push to back
            detail.classList.remove('active-screen');
        }

        // 2. Clear Telegram BackButton
        hideGameShowcaseBackButton();

        // 3. Navigation
        if (window.switchTab) window.switchTab('home');
        else if (window.showScreen) window.showScreen('lobby');

        // 4. Create Room
        if (window.ThemeManager) window.ThemeManager.triggerHaptic('impact', 'light');
        tryGameNow(gameId);
    };

    if (tryBtn) {
        tryBtn.onclick = tryHandler;
        // Visual feedback
        tryBtn.onmousedown = () => tryBtn.style.transform = 'scale(0.98)';
        tryBtn.onmouseup = () => tryBtn.style.transform = '';
        tryBtn.ontouchstart = () => tryBtn.style.transform = 'scale(0.98)';
        tryBtn.ontouchend = () => tryBtn.style.transform = '';
    }

    if (headerBtn) {
        headerBtn.onclick = tryHandler;
    }

    // Telegram Native BackButton
    if (window.Telegram && window.Telegram.WebApp) {
        const tg = window.Telegram.WebApp;
        if (tg.BackButton) {
            hideGameShowcaseBackButton();
            gameShowcaseBackButtonHandler = () => {
                closeGameShowcase();
            };
            tg.BackButton.show();
            tg.BackButton.onClick(gameShowcaseBackButtonHandler);
        }
    }
    window.showScreen('game-detail');
}

async function tryGameNow(gameId) {
    window.selectedGameId = gameId;

    if (typeof window.quickCreateRoom === 'function') {
        await window.quickCreateRoom({ gameType: gameId });
        return;
    }

    // Fallback to legacy createRoom
    const passInput = document.getElementById('create-room-pass');
    if (passInput) passInput.value = '';
    if (window.createRoom) {
        await window.createRoom();
    }
}

async function startGame(gameName) {
    if (isStartGamePending) return { status: 'ignored' };

    if (gameName === 'durak') {
        const game = window.AVAILABLE_GAMES?.find(item => item.id === gameName);
        const maxPlayers = getCatalogMaxPlayers(game);
        const players = Array.isArray(window.currentGamePlayers) ? window.currentGamePlayers : [];
        if (players.length < 2 || players.length > maxPlayers) {
            const message = 'Дурак — для 2–5 игроков. Добавьте игроков или уберите лишних участников из комнаты.';
            if (window.showAlert) window.showAlert('Нельзя начать Дурака', message, 'warning');
            return { status: 'error', message };
        }
    }

    isStartGamePending = true;
    window.__pgSuspendPolling = true;
    const suspendPollingGuardTimer = setTimeout(() => {
        window.__pgSuspendPolling = false;
    }, 15000);
    try {
        if (typeof window.abortActiveCheckState === 'function') {
            window.abortActiveCheckState();
        }
        const res = await window.apiRequest({ action: 'start_game', game_name: gameName });
        if (res.status === 'ok') {
            if (window.checkState) await window.checkState();
            return res;
        }

        const message = res.message || 'Не удалось начать игру. Проверьте комнату и попробуйте ещё раз.';
        if (window.showAlert) {
            window.showAlert('Не получается начать', message, 'warning');
        }
        return res;
    } finally {
        clearTimeout(suspendPollingGuardTimer);
        window.__pgSuspendPolling = false;
        isStartGamePending = false;
    }
}

async function finishGameSession() {
    if (!window.showConfirmation) return;

    window.showConfirmation('Завершить игру', 'Завершить игру и вернуться в лобби?', async () => {
        if (typeof window.abortActiveCheckState === 'function') {
            window.abortActiveCheckState();
        }
        const res = await window.apiRequest({ action: 'finish_game_session' });
        if (res.status === 'ok') {
            if (window.checkState) await window.checkState();
        }
    }, { confirmText: 'Завершить' });
}

async function submitGameResults(playersData) {
    if (!playersData || playersData.length === 0) return;

    try {
        const res = await window.apiRequest({
            action: 'game_finished',
            players_data: JSON.stringify(playersData),
            duration: 0
        });

        if (res.status === 'ok') {
            console.log("✅ Rating and stats updated successfully");
        } else {
            console.error("❌ Failed to update rating:", res.message);
        }
    } catch (e) {
        console.error("❌ Error submitting game results:", e);
    }
}

async function sendGameAction(type, additionalData = {}) {
    if (typeof window.abortActiveCheckState === 'function') {
        window.abortActiveCheckState();
    }
    const res = await window.apiRequest({ action: 'game_action', type: type, ...additionalData });

    if (res.status === 'error') {
        if (window.selectedGameId === 'wordclash' && window.showInvalidWord) {
            window.showInvalidWord(res.message);
        } else {
            if (window.showAlert) window.showAlert("Ошибка", res.message, 'error');
        }
    }

    if (window.checkState) window.checkState();
    return res;
}

window.GameManager = GameManager;
// Aliases for backward compatibility or ease of use
window.sendSyncEvent = GameManager.sendSyncEvent.bind(GameManager);
window.handleReactions = GameManager.handleReactions.bind(GameManager);
window.showFloatingEmoji = GameManager.showFloatingEmoji.bind(GameManager);
window.triggerReaction = GameManager.triggerReaction.bind(GameManager);
window.sendReaction = GameManager.triggerReaction.bind(GameManager); // Legacy alias

// UI Exports
window.renderReactionToolbar = renderReactionToolbar;
window.hideReactionToolbar = hideReactionToolbar;
window.updateReactionToolbarVisibility = updateReactionToolbarVisibility;
window.isSoloGame = isSoloGame;
window.isReactionsEnabled = isReactionsEnabled;
window.setReactionsEnabled = setReactionsEnabled;
window.EMOJI_OPTIONS = EMOJI_OPTIONS;

// Game Discovery Exports
window.gameCatalogState = gameCatalogState;
window.renderLibrary = renderLibrary;
window.renderPopularGames = renderPopularGames;
window.renderAllGames = renderAllGames;
window.openGameCatalog = openGameCatalog;
window.openGameShowcase = openGameShowcase;
window.closeGameShowcase = closeGameShowcase;
window.tryGameNow = tryGameNow;
window.startGame = startGame;
window.finishGameSession = finishGameSession;
window.submitGameResults = submitGameResults;
window.sendGameAction = sendGameAction;
