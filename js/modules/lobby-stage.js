/**
 * LobbyStage Module
 * Modular waiting-table stage for #screen-room with extension hook for future
 * synchronized WebSocket / 2D / 3D WebGL mini-scenes.
 */
(function () {
    'use strict';

    const LOBBY_EMOJIS = ['🔥', '😂', '👀', '⚡', '🎉'];

    const GAME_BOT_LIMITS = {
        bunker: 12,
        partybattle: 16,
        brainbattle: 16,
        wordclash: 8,
        wordclash_party: 8,
        durak: 5,
        blokus: 4,
        minesweeper_br: 8,
        backgammon_game: 2,
        tictactoe: 2,
        tictactoe_ultimate: 2
    };

    const GAME_BOT_DIFFICULTY_FALLBACK = {
        bunker: false,
        partybattle: false,
        brainbattle: true,
        wordclash: true,
        wordclash_party: true,
        durak: true,
        blokus: true,
        minesweeper_br: true,
        backgammon_game: true,
        tictactoe: true,
        tictactoe_ultimate: true,
        spyfall: false
    };

    const GAME_MIN_PLAYERS_FALLBACK = {
        bunker: 4,
        brainbattle: 1,
        partybattle: 3,
        tictactoe_ultimate: 2,
        blokus: 2,
        wordclash: 1,
        wordclash_party: 2,
        tictactoe: 2,
        spyfall: 3,
        minesweeper_br: 1,
        backgammon_game: 2,
        durak: 2
    };

    let _container = null;
    let _lastSignature = '';
    let _lastState = null;
    let _lastReactionSentAt = 0;
    const _reactionTimers = new Map();
    const _activeReactions = new Map();
    const _customRenderers = new Map();

    function escapeHtml(value) {
        if (typeof window.safeHTML === 'function') {
            return window.safeHTML(value);
        }
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function parseGameBounds(gameId) {
        const games = Array.isArray(window.AVAILABLE_GAMES) ? window.AVAILABLE_GAMES : [];
        const game = games.find(g => g && g.id === gameId) || null;
        let minPlayers = GAME_MIN_PLAYERS_FALLBACK[gameId] || 2;
        let maxPlayers = 8;

        const rangeStr = String(game?.stats?.players || '').trim();
        if (rangeStr) {
            const parts = rangeStr.split(/[-–]/).map(p => parseInt(p.trim(), 10)).filter(n => !Number.isNaN(n) && n > 0);
            if (parts.length === 1) {
                minPlayers = parts[0];
                maxPlayers = parts[0];
            } else if (parts.length >= 2) {
                minPlayers = parts[0];
                maxPlayers = parts[1];
            }
        }

        const botConfig = game?.botConfig || null;
        const supportsBots = botConfig
            ? Boolean(botConfig.supported)
            : Number(GAME_BOT_LIMITS[gameId] || 0) > 0;
        const botLimit = supportsBots
            ? Number(botConfig?.maxTotalPlayers || GAME_BOT_LIMITS[gameId] || 0)
            : 0;
        const supportsDifficulty = botConfig
            ? Boolean(botConfig.supportsDifficulty)
            : Boolean(GAME_BOT_DIFFICULTY_FALLBACK[gameId]);
        if (supportsBots && botLimit > maxPlayers) {
            maxPlayers = botLimit;
        }

        return { minPlayers, maxPlayers, botLimit, supportsBots, supportsDifficulty, game };
    }

    function formatNeededPill(needed) {
        const n = Math.max(0, Number(needed || 0));
        if (n === 0) return 'Можно начинать';
        if (n === 1) return 'Нужен ещё 1';
        return `Нужно ещё ${n}`;
    }

    function getStatusBadgeHtml(player, isMe = false) {
        if (Number(player.is_host) === 1) {
            return '<span class="lobby-seat-badge lobby-seat-badge--host">Ведущий</span>';
        }
        if (Number(player.is_bot) === 1) {
            const diff = String(player.bot_difficulty || 'medium').toLowerCase();
            const map = { easy: 'Бот · лёгк.', medium: 'Бот', hard: 'Бот · сложн.' };
            return `<span class="lobby-seat-badge lobby-seat-badge--bot">${map[diff] || 'Бот'}</span>`;
        }
        if (Number(player.is_ready) === 1) {
            return `<span class="lobby-seat-badge lobby-seat-badge--ready">${isMe ? 'Вы · Готов ✓' : 'Готов ✓'}</span>`;
        }
        return `<span class="lobby-seat-badge lobby-seat-badge--wait">${isMe ? 'Вы · Ждём' : 'Ждём'}</span>`;
    }

    function buildSignature(state) {
        const players = Array.isArray(state?.players) ? state.players : [];
        const compact = players.map(p => [
            p.id,
            p.custom_name || p.first_name || '',
            p.photo_url || p.custom_avatar || '',
            Number(p.is_host) || 0,
            Number(p.is_bot) || 0,
            p.bot_difficulty || '',
            Number(p.is_ready) || 0
        ]);
        return JSON.stringify({
            gameId: state?.gameId || '',
            isHost: Boolean(state?.isHost),
            myUserId: state?.myUserId || 0,
            isTester: Boolean(state?.isTester),
            players: compact
        });
    }

    function applyBubbleToSeat(userId, emoji) {
        if (!_container) return;
        const seat = _container.querySelector(`[data-seat-user-id="${String(userId)}"]`);
        if (!seat) return;
        const slot = seat.querySelector('.lobby-seat-reaction-anchor');
        if (!slot) return;

        slot.innerHTML = `<span class="lobby-seat-reaction-bubble" role="status">${escapeHtml(emoji)}</span>`;
        slot.classList.add('is-visible');
    }

    function showPlayerReaction(userId, emoji) {
        const uid = String(userId || '');
        const cleanEmoji = String(emoji || '').trim();
        if (!uid || !cleanEmoji) return;

        _activeReactions.set(uid, cleanEmoji);
        applyBubbleToSeat(uid, cleanEmoji);

        if (_reactionTimers.has(uid)) {
            clearTimeout(_reactionTimers.get(uid));
        }
        const timer = setTimeout(() => {
            _activeReactions.delete(uid);
            _reactionTimers.delete(uid);
            if (_container) {
                const seat = _container.querySelector(`[data-seat-user-id="${uid}"] .lobby-seat-reaction-anchor`);
                if (seat) {
                    seat.classList.remove('is-visible');
                    seat.innerHTML = '';
                }
            }
        }, 2800);
        _reactionTimers.set(uid, timer);
    }

    async function sendLobbyReaction(emoji) {
        const now = Date.now();
        if (now - _lastReactionSentAt < 400) return;
        _lastReactionSentAt = now;

        const myId = window.globalUser?.id || _lastState?.myUserId || 0;
        if (myId) {
            showPlayerReaction(myId, emoji);
        }
        if (window.ThemeManager?.triggerHaptic) {
            window.ThemeManager.triggerHaptic('impact', 'light');
        }
        if (typeof window.apiRequest === 'function') {
            try {
                await window.apiRequest({
                    action: 'send_reaction',
                    type: 'emoji',
                    payload: JSON.stringify({ emoji, count: 1, context: 'lobby' })
                });
            } catch (e) {
                // Silent fail for ephemeral reactions
            }
        }
    }

    function renderDefaultTable(container, state) {
        const players = Array.isArray(state?.players) ? state.players : [];
        const isHost = Boolean(state?.isHost);
        const myUserId = Number(state?.myUserId || window.globalUser?.id || 0);
        const gameId = String(state?.gameId || window.selectedGameId || 'lobby');
        const bounds = parseGameBounds(gameId);

        const needed = Math.max(0, bounds.minPlayers - players.length);
        const freeSeats = Math.max(0, bounds.maxPlayers - players.length);
        const isReadyToStart = players.length >= bounds.minPlayers;

        container.dataset.lobbyStage = 'table';
        container.dataset.testerHook = state?.isTester ? '1' : '0';

        const seatsHtml = [];

        players.forEach(p => {
            const isBot = Number(p.is_bot) === 1;
            const isPlayerHost = Number(p.is_host) === 1;
            const isReady = isPlayerHost || isBot || Number(p.is_ready) === 1;
            const isMe = myUserId > 0 && Number(p.id) === myUserId;
            const displayName = escapeHtml(p.custom_name || p.first_name || 'Игрок');
            const avatarHtml = typeof window.renderAvatar === 'function'
                ? window.renderAvatar(p, 'sm', false, true)
                : `<div class="avatar-sm">${displayName.charAt(0).toUpperCase()}</div>`;

            let kickBtnHtml = '';
            if (isHost && !isPlayerHost) {
                const kickTitle = isBot ? 'Удалить бота' : 'Исключить игрока';
                const kickAction = isBot
                    ? `event.stopPropagation(); if (typeof window.removeBot === 'function') window.removeBot(${Number(p.id)});`
                    : `event.stopPropagation(); if (typeof window.kickPlayer === 'function') window.kickPlayer(${Number(p.id)}, '${escapeHtml(p.first_name || p.custom_name || '')}');`;
                kickBtnHtml = `
                    <button type="button" class="btn-unstyled lobby-seat-kick"
                        onclick="${kickAction}" title="${kickTitle}" aria-label="${kickTitle}">
                        <i class="bi bi-x" aria-hidden="true"></i>
                    </button>
                `;
            }

            const clickAttr = !isBot
                ? `onclick="if (typeof window.openUserProfile === 'function') window.openUserProfile(${Number(p.id)})"`
                : (isHost ? `onclick="if (typeof window.removeBot === 'function') window.removeBot(${Number(p.id)})"` : '');

            const seatClasses = [
                'lobby-seat-card',
                isReady && !isPlayerHost && !isBot ? 'is-ready' : '',
                isPlayerHost ? 'is-host' : '',
                isMe ? 'is-me' : ''
            ].filter(Boolean).join(' ');

            seatsHtml.push(`
                <div class="${seatClasses}" data-seat-user-id="${Number(p.id)}" ${clickAttr ? `role="button" tabindex="0" ${clickAttr}` : ''}>
                    <span class="lobby-seat-reaction-anchor" aria-live="polite"></span>
                    <div class="lobby-seat-avatar-wrap">
                        ${avatarHtml}
                    </div>
                    <div class="lobby-seat-info">
                        <div class="lobby-seat-name">${displayName}</div>
                        <div class="lobby-seat-meta">${getStatusBadgeHtml(p, isMe)}</div>
                    </div>
                    ${kickBtnHtml}
                </div>
            `);
        });

        // Empty action slots: always expose "+ Позвать" and (for Host) "+ Бот" while free seats exist;
        // add extra "Свободно" placeholders only while still short of minPlayers (max 3 empty cards total).
        if (freeSeats > 0) {
            let renderedSlots = 0;

            // 1. "+ Позвать" — available to BOTH Host and Guest whenever players.length < bounds.maxPlayers
            seatsHtml.push(`
                <button type="button" class="btn-unstyled lobby-seat-card lobby-seat-empty lobby-seat-invite"
                    onclick="if (typeof window.openQrModal === 'function') window.openQrModal()">
                    <span class="lobby-seat-empty-icon"><i class="bi bi-person-plus" aria-hidden="true"></i></span>
                    <span class="lobby-seat-empty-label">+ Позвать</span>
                </button>
            `);
            renderedSlots++;

            // 2. "+ Бот" — always shown for Host while game supports bots and room is below botLimit & maxPlayers
            if (isHost && bounds.supportsBots && players.length < bounds.botLimit && players.length < bounds.maxPlayers) {
                seatsHtml.push(`
                    <button type="button" class="btn-unstyled lobby-seat-card lobby-seat-empty lobby-seat-bot"
                        onclick="if (typeof window.showAddBotModal === 'function') window.showAddBotModal()">
                        <span class="lobby-seat-empty-icon"><i class="bi bi-robot" aria-hidden="true"></i></span>
                        <span class="lobby-seat-empty-label">+ Бот</span>
                    </button>
                `);
                renderedSlots++;
            }

            // 3. Extra missing seat placeholders (only while short of minPlayers, capped at 3 empty cards total)
            const placeholderTarget = Math.min(freeSeats, 3, needed);
            while (needed > 0 && renderedSlots < placeholderTarget) {
                seatsHtml.push(`
                    <button type="button" class="btn-unstyled lobby-seat-card lobby-seat-empty lobby-seat-invite"
                        onclick="if (typeof window.openQrModal === 'function') window.openQrModal()">
                        <span class="lobby-seat-empty-icon"><i class="bi bi-plus-lg" aria-hidden="true"></i></span>
                        <span class="lobby-seat-empty-label">Свободно</span>
                    </button>
                `);
                renderedSlots++;
            }
        }

        const reactionsHtml = LOBBY_EMOJIS.map(emoji => `
            <button type="button" class="btn-unstyled lobby-reaction-btn"
                data-lobby-emoji="${emoji}"
                aria-label="Реакция ${emoji}">
                <span>${emoji}</span>
            </button>
        `).join('');

        container.innerHTML = `
            <div class="lobby-table-header">
                <div class="lobby-table-title-wrap">
                    <h6 class="lobby-table-title">За столом</h6>
                    <span class="lobby-table-counter"><span id="players-count">${players.length}</span><span id="players-max-count">/${bounds.maxPlayers}</span></span>
                </div>
                <span class="lobby-table-status ${isReadyToStart ? 'is-ready' : ''}" id="lobby-table-status-pill">${formatNeededPill(needed)}</span>
            </div>
            <div class="lobby-table-grid" id="players-list">
                ${seatsHtml.join('')}
            </div>
            <div class="lobby-reaction-bar" role="group" aria-label="Быстрые реакции">
                ${reactionsHtml}
            </div>
        `;

        container.querySelectorAll('.lobby-reaction-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const emoji = btn.getAttribute('data-lobby-emoji');
                if (emoji) sendLobbyReaction(emoji);
            });
        });

        // Re-apply any currently active reaction bubbles after DOM re-render
        _activeReactions.forEach((emoji, uid) => {
            applyBubbleToSeat(uid, emoji);
        });
    }

    const LobbyStage = {
        parseGameBounds,

        registerRenderer(name, renderer) {
            if (name && renderer && typeof renderer.render === 'function') {
                _customRenderers.set(String(name), renderer);
            }
        },

        mount(container, state) {
            if (!container) return;
            _container = container;
            _lastSignature = '';
            this.update(state);
        },

        update(state) {
            if (!_container) {
                _container = document.getElementById('lobby-stage-root');
            }
            if (!_container) return;

            _lastState = state || {};
            const sig = buildSignature(_lastState);
            if (sig === _lastSignature) return;
            _lastSignature = sig;

            const requestedRenderer = _lastState.isTester && _container.dataset.lobbyStageRenderer
                ? _customRenderers.get(_container.dataset.lobbyStageRenderer)
                : null;

            if (requestedRenderer) {
                requestedRenderer.render(_container, _lastState);
            } else {
                renderDefaultTable(_container, _lastState);
            }
        },

        unmount() {
            _reactionTimers.forEach(t => clearTimeout(t));
            _reactionTimers.clear();
            _activeReactions.clear();
            _lastSignature = '';
            _lastState = null;
            if (_container) {
                _container.innerHTML = '';
            }
            _container = null;
        },

        showPlayerReaction,
        sendLobbyReaction
    };

    window.LobbyStage = LobbyStage;
})();
