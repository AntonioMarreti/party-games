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
    let _lastTableSignature = '';
    let _lastVoiceSignature = '';
    let _lastState = null;
    let _lastReactionSentAt = 0;
    let _voiceDraftMode = null;
    let _voiceDraftUrl = '';
    let _voiceTgError = '';
    let _voiceSaving = false;
    let _activeSpeakerIds = new Set();
    let _liveUnsubscribe = null;
    const _reactionTimers = new Map();
    const _activeReactions = new Map();
    const _customRenderers = new Map();

    const TG_CALL_URL_RE = /^https:\/\/t\.me\/call\/[A-Za-z0-9_-]{3,64}$/;

    function normalizeVoiceMode(raw) {
        const mode = String(raw || '').trim().toLowerCase();
        return (mode === 'ptt' || mode === 'live' || mode === 'tg' || mode === 'off') ? mode : 'ptt';
    }

    function isValidTgCallUrl(raw) {
        return TG_CALL_URL_RE.test(String(raw || '').trim());
    }

    function countHumanPlayers(state) {
        const players = Array.isArray(state?.players)
            ? state.players
            : (Array.isArray(window.currentGamePlayers) ? window.currentGamePlayers : []);
        return players.filter(p => Number(p?.is_bot || 0) !== 1).length;
    }

    function getLiveSnapshot() {
        if (window.VoiceDock && typeof window.VoiceDock.getLiveState === 'function') {
            return window.VoiceDock.getLiveState();
        }
        return {
            status: 'disconnected',
            connected: false,
            connecting: false,
            micEnabled: false,
            audioMuted: false,
            participantCount: 0,
            activeSpeakerIds: []
        };
    }

    function getVoiceHintText(mode, hasSavedUrl, humanCount = 0) {
        if (mode === 'live') {
            return humanCount >= 2
                ? 'Живой голосовой канал — не прервётся при старте игры'
                : 'Живой эфир заработает, когда за столом будет минимум 2 игрока';
        }
        if (mode === 'tg') {
            return hasSavedUrl
                ? 'В игре появится кнопка быстрого входа в звонок Telegram'
                : 'Вставьте ссылку вида https://t.me/call/... и нажмите «Сохранить»';
        }
        if (mode === 'off') {
            return 'Голосовое общение выключено — в игре останутся только реакции';
        }
        return 'Удерживайте микрофон в игре, чтобы отправить реплику до 8 сек';
    }

    function openTelegramVoiceCall(url) {
        const clean = String(url || '').trim();
        if (!isValidTgCallUrl(clean)) {
            if (typeof window.showToast === 'function') {
                window.showToast('Некорректная ссылка звонка Telegram', 'warning');
            }
            return false;
        }
        const tg = window.Telegram?.WebApp;
        if (tg && tg.__PGB_MOCK !== true && typeof tg.openTelegramLink === 'function') {
            tg.openTelegramLink(clean);
            return true;
        }
        const opened = window.open(clean, '_blank', 'noopener,noreferrer');
        if (!opened) {
            window.location.href = clean;
        }
        return true;
    }

    window.openTelegramVoiceCall = openTelegramVoiceCall;
    window.isValidTelegramVoiceCallUrl = isValidTgCallUrl;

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

    function buildTableSignature(state) {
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

    function buildVoiceSignature(state) {
        const room = state?.room || window.currentRoomState || {};
        const live = getLiveSnapshot();
        return JSON.stringify({
            isHost: Boolean(state?.isHost),
            voiceMode: normalizeVoiceMode(room?.voice_mode),
            voiceCallUrl: String(room?.voice_call_url || '').trim(),
            humans: countHumanPlayers(state),
            live: [live.status, live.micEnabled ? 1 : 0, live.audioMuted ? 1 : 0, Number(live.participantCount || 0)]
        });
    }

    function buildSignature(state) {
        const room = state?.room || window.currentRoomState || {};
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
            voice_mode: normalizeVoiceMode(room?.voice_mode),
            voice_call_url: String(room?.voice_call_url || '').trim(),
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

    async function commitLobbyVoiceMode(mode, callUrl = null) {
        if (_voiceSaving || typeof window.apiRequest !== 'function') return;
        const normalized = normalizeVoiceMode(mode);
        const room = _lastState?.room || window.currentRoomState || {};
        const currentMode = normalizeVoiceMode(room?.voice_mode);
        const currentUrl = String(room?.voice_call_url || '').trim();
        const nextUrl = callUrl !== null ? String(callUrl).trim() : currentUrl;

        if (normalized === currentMode && (normalized !== 'tg' || nextUrl === currentUrl)) {
            _voiceDraftMode = currentMode;
            _voiceDraftUrl = currentUrl;
            _voiceTgError = '';
            updateVoiceSection(_container, _lastState, { force: true });
            return;
        }

        const payload = {
            action: 'set_room_voice_mode',
            voice_mode: normalized
        };
        if (callUrl !== null) {
            payload.voice_call_url = String(callUrl).trim();
        }

        _voiceSaving = true;
        _voiceTgError = '';
        updateVoiceSection(_container, _lastState, { force: true });

        try {
            const res = await window.apiRequest(payload);
            if (res && res.status === 'ok') {
                const nextMode = normalizeVoiceMode(res.voice_mode || normalized);
                const nextUrl = res.voice_call_url ? String(res.voice_call_url).trim() : '';
                _voiceDraftMode = nextMode;
                _voiceDraftUrl = nextUrl;
                _voiceTgError = '';

                if (window.currentRoomState && typeof window.currentRoomState === 'object') {
                    window.currentRoomState.voice_mode = nextMode;
                    window.currentRoomState.voice_call_url = nextUrl || null;
                }
                if (_lastState && _lastState.room && typeof _lastState.room === 'object') {
                    _lastState.room.voice_mode = nextMode;
                    _lastState.room.voice_call_url = nextUrl || null;
                }
                if (window.VoiceDock && typeof window.VoiceDock.syncRoomLifecycle === 'function') {
                    window.VoiceDock.syncRoomLifecycle();
                }
                if (typeof window.updateReactionToolbarVisibility === 'function') {
                    window.updateReactionToolbarVisibility();
                }
                if (window.ThemeManager?.triggerHaptic) {
                    window.ThemeManager.triggerHaptic('impact', 'light');
                }
                if (normalized === 'tg' && typeof window.showToast === 'function') {
                    window.showToast('Ссылка звонка Telegram сохранена', 'success');
                }
            } else {
                const errMsg = res?.message || 'Не удалось обновить режим общения';
                if (normalized === 'tg') {
                    _voiceTgError = errMsg;
                } else if (typeof window.showToast === 'function') {
                    window.showToast(errMsg, 'warning');
                }
            }
        } catch (e) {
            if (normalized === 'tg') {
                _voiceTgError = 'Ошибка сети при сохранении ссылки';
            }
        } finally {
            _voiceSaving = false;
            _lastVoiceSignature = '';
            updateVoiceSection(_container, _lastState, { force: true });
        }
    }

    function renderHostLiveControlBar(live) {
        if (live.connected) {
            const count = Math.max(1, Number(live.participantCount || 1));
            const sub = live.audioMuted
                ? 'Звук эфира выкл'
                : (live.micEnabled ? 'Микрофон включён' : 'Слушатель · мик выкл');
            return `
                <div class="lobby-voice-live-bar is-connected" data-live-status="connected">
                    <div class="lobby-voice-live-copy">
                        <span class="lobby-voice-live-dot is-live" aria-hidden="true"></span>
                        <div class="lobby-voice-live-text">
                            <div class="lobby-voice-live-title">В эфире · ${count} чел.</div>
                            <div class="lobby-voice-live-sub">${sub}</div>
                        </div>
                    </div>
                    <div class="lobby-voice-live-actions">
                        <button type="button"
                            class="btn-unstyled lobby-voice-live-icon-btn lobby-voice-live-mic-btn ${live.micEnabled ? 'is-mic-on' : ''}"
                            data-live-action="toggle-mic"
                            aria-pressed="${live.micEnabled ? 'true' : 'false'}"
                            aria-label="${live.micEnabled ? 'Выключить микрофон' : 'Включить микрофон'}">
                            <i class="bi ${live.micEnabled ? 'bi-mic-fill' : 'bi-mic-mute'}" aria-hidden="true"></i>
                        </button>
                        <button type="button"
                            class="btn-unstyled lobby-voice-live-icon-btn lobby-voice-live-leave-btn"
                            data-live-action="disconnect"
                            aria-label="Выйти из эфира">
                            <i class="bi bi-telephone-x" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
            `;
        }

        if (live.connecting) {
            const title = live.status === 'reconnecting' ? 'Переподключение…' : 'Подключаем эфир…';
            return `
                <div class="lobby-voice-live-bar is-connecting" data-live-status="${escapeHtml(live.status)}">
                    <div class="lobby-voice-live-copy">
                        <span class="lobby-voice-live-dot is-connecting" aria-hidden="true"></span>
                        <div class="lobby-voice-live-text">
                            <div class="lobby-voice-live-title">${title}</div>
                            <div class="lobby-voice-live-sub">Вход слушателем без микрофона</div>
                        </div>
                    </div>
                    <button type="button"
                        class="btn-unstyled lobby-voice-live-icon-btn lobby-voice-live-leave-btn"
                        data-live-action="disconnect"
                        aria-label="Отменить подключение">
                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                    </button>
                </div>
            `;
        }

        return `
            <div class="lobby-voice-live-bar" data-live-status="disconnected">
                <div class="lobby-voice-live-copy">
                    <span class="lobby-voice-live-dot" aria-hidden="true"></span>
                    <div class="lobby-voice-live-text">
                        <div class="lobby-voice-live-title">Живой эфир готов</div>
                        <div class="lobby-voice-live-sub">Слушатель · не прервётся в игре</div>
                    </div>
                </div>
                <button type="button" class="btn-unstyled lobby-voice-live-join-btn" data-live-action="connect">
                    <i class="bi bi-headphones" aria-hidden="true"></i>
                    <span>В эфир</span>
                </button>
            </div>
        `;
    }

    function renderVoiceSectionMarkup(state) {
        const isHost = Boolean(state?.isHost);
        const room = state?.room || window.currentRoomState || {};
        const serverMode = normalizeVoiceMode(room?.voice_mode);
        const serverUrl = String(room?.voice_call_url || '').trim();
        const humanCount = countHumanPlayers(state);
        const live = getLiveSnapshot();
        const activeMode = isHost && _voiceDraftMode ? _voiceDraftMode : serverMode;
        const inputVal = isHost
            ? (_voiceDraftUrl !== '' || activeMode === 'tg' ? _voiceDraftUrl : serverUrl)
            : serverUrl;
        const hasValidServerUrl = isValidTgCallUrl(serverUrl);
        const isTgSaved = serverMode === 'tg' && hasValidServerUrl && inputVal.trim() === serverUrl;

        if (!isHost) {
            let icon = 'bi-mic';
            let title = 'Рация (PTT)';
            let subtitle = 'Удерживайте микрофон в игре';
            let toneClass = 'is-active';
            let ctaHtml = '';

            if (serverMode === 'live') {
                icon = 'bi-headphones';
                if (humanCount < 2) {
                    title = 'Живой эфир';
                    subtitle = 'Доступен от 2 живых игроков';
                } else if (live.connected) {
                    const count = Math.max(1, Number(live.participantCount || 1));
                    toneClass = 'is-live-connected';
                    title = `В эфире · ${count} чел.`;
                    subtitle = live.audioMuted
                        ? 'Звук эфира выкл'
                        : (live.micEnabled ? 'Микрофон включён' : 'Слушатель · мик выкл');
                    ctaHtml = `
                        <div class="lobby-voice-live-actions">
                            <button type="button"
                                class="btn-unstyled lobby-voice-live-icon-btn lobby-voice-live-mic-btn ${live.micEnabled ? 'is-mic-on' : ''}"
                                data-live-action="toggle-mic"
                                aria-pressed="${live.micEnabled ? 'true' : 'false'}"
                                aria-label="${live.micEnabled ? 'Выключить микрофон' : 'Включить микрофон'}">
                                <i class="bi ${live.micEnabled ? 'bi-mic-fill' : 'bi-mic-mute'}" aria-hidden="true"></i>
                            </button>
                            <button type="button"
                                class="btn-unstyled lobby-voice-live-icon-btn lobby-voice-live-leave-btn"
                                data-live-action="disconnect"
                                aria-label="Выйти из эфира">
                                <i class="bi bi-telephone-x" aria-hidden="true"></i>
                            </button>
                        </div>
                    `;
                } else if (live.connecting) {
                    toneClass = 'is-live-connecting';
                    title = 'Живой эфир';
                    subtitle = live.status === 'reconnecting' ? 'Переподключение…' : 'Подключаем эфир…';
                    ctaHtml = `
                        <button type="button"
                            class="btn-unstyled lobby-voice-live-icon-btn lobby-voice-live-leave-btn"
                            data-live-action="disconnect"
                            aria-label="Отменить подключение">
                            <i class="bi bi-x-lg" aria-hidden="true"></i>
                        </button>
                    `;
                } else {
                    title = 'Живой эфир';
                    subtitle = 'Вход слушателем без микрофона';
                    ctaHtml = `
                        <button type="button" class="btn-unstyled lobby-voice-join-btn lobby-voice-live-join-btn" data-live-action="connect">
                            <i class="bi bi-headphones" aria-hidden="true"></i>
                            <span>В эфир</span>
                        </button>
                    `;
                }
            } else if (serverMode === 'tg') {
                icon = 'bi-telephone';
                title = 'Звонок Telegram';
                if (hasValidServerUrl) {
                    subtitle = 'Групповой звонок комнаты';
                    ctaHtml = `
                        <button type="button" class="btn-unstyled lobby-voice-join-btn" data-voice-join-url="${escapeHtml(serverUrl)}">
                            <i class="bi bi-telephone-fill" aria-hidden="true"></i>
                            <span>Войти в звонок</span>
                        </button>
                    `;
                } else {
                    subtitle = 'Ведущий ещё настраивает ссылку';
                }
            } else if (serverMode === 'off') {
                icon = 'bi-mic-mute';
                title = 'Голос выключен';
                subtitle = 'Только быстрые реакции за столом';
                toneClass = 'is-muted';
            }

            return `
                <div class="lobby-voice-card lobby-voice-card--guest ${toneClass}" data-voice-mode="${escapeHtml(serverMode)}">
                    <div class="lobby-voice-card-head">
                        <span class="lobby-voice-card-title">Общение в игре</span>
                    </div>
                    <div class="lobby-voice-guest-row">
                        <span class="lobby-voice-guest-icon" aria-hidden="true">
                            <i class="bi ${icon}"></i>
                        </span>
                        <div class="lobby-voice-guest-copy">
                            <div class="lobby-voice-guest-mode">${title}</div>
                            <div class="lobby-voice-guest-sub">${subtitle}</div>
                        </div>
                        ${ctaHtml}
                    </div>
                </div>
            `;
        }

        const segments = [
            { id: 'ptt', label: 'Рация', icon: 'bi-mic' },
            { id: 'live', label: 'Эфир', icon: 'bi-headphones' },
            { id: 'tg', label: 'Звонок', icon: 'bi-telephone' },
            { id: 'off', label: 'Выкл', icon: 'bi-mic-mute' }
        ];

        const segHtml = segments.map(seg => {
            const isSelected = activeMode === seg.id;
            const classes = [
                'btn-unstyled',
                'lobby-voice-seg',
                isSelected ? 'is-active' : ''
            ].filter(Boolean).join(' ');
            return `
                <button type="button"
                    class="${classes}"
                    data-voice-select="${seg.id}"
                    role="radio"
                    aria-checked="${isSelected ? 'true' : 'false'}"
                    ${_voiceSaving ? 'disabled' : ''}>
                    <i class="bi ${seg.icon}" aria-hidden="true"></i>
                    <span class="lobby-voice-seg-label">${seg.label}</span>
                </button>
            `;
        }).join('');

        const showTgPanel = activeMode === 'tg';
        const showLiveBar = activeMode === 'live' && serverMode === 'live' && humanCount >= 2;
        const hintText = getVoiceHintText(activeMode, hasValidServerUrl, humanCount);

        return `
            <div class="lobby-voice-card lobby-voice-card--host" data-voice-mode="${escapeHtml(activeMode)}">
                <div class="lobby-voice-card-head">
                    <span class="lobby-voice-card-title">Общение в игре</span>
                </div>
                <div class="lobby-voice-segments" role="radiogroup" aria-label="Режим общения в игре">
                    ${segHtml}
                </div>
                ${showLiveBar ? renderHostLiveControlBar(live) : `<div class="lobby-voice-hint" id="lobby-voice-mode-hint">${escapeHtml(hintText)}</div>`}
                <div class="lobby-voice-tg-collapse ${showTgPanel ? 'is-open' : ''}" aria-hidden="${showTgPanel ? 'false' : 'true'}">
                    <div class="lobby-voice-tg-inner">
                        <div class="lobby-voice-tg-row">
                            <input type="url"
                                id="lobby-voice-tg-url"
                                class="form-control lobby-voice-tg-input ${_voiceTgError ? 'is-invalid' : ''}"
                                value="${escapeHtml(inputVal)}"
                                placeholder="https://t.me/call/..."
                                autocomplete="off"
                                spellcheck="false"
                                inputmode="url"
                                aria-label="Ссылка звонка Telegram">
                            <button type="button"
                                id="lobby-voice-tg-save"
                                class="btn-unstyled lobby-voice-tg-save-btn ${isTgSaved ? 'is-saved' : ''}"
                                ${_voiceSaving ? 'disabled' : ''}>
                                ${isTgSaved ? '<i class="bi bi-check-lg" aria-hidden="true"></i><span>Готово</span>' : '<span>Сохранить</span>'}
                            </button>
                        </div>
                        <div class="lobby-voice-tg-error" id="lobby-voice-tg-error" role="alert" ${_voiceTgError ? '' : 'hidden'}>${escapeHtml(_voiceTgError)}</div>
                    </div>
                </div>
            </div>
        `;
    }

    function bindVoiceSectionEvents(voiceRoot) {
        if (!voiceRoot) return;

        const joinBtn = voiceRoot.querySelector('.lobby-voice-join-btn[data-voice-join-url]');
        if (joinBtn) {
            joinBtn.addEventListener('click', () => {
                const url = joinBtn.getAttribute('data-voice-join-url') || '';
                openTelegramVoiceCall(url);
            });
        }

        voiceRoot.querySelectorAll('[data-live-action]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                const action = btn.getAttribute('data-live-action');
                if (!window.VoiceDock) return;
                if (action === 'connect' && typeof window.VoiceDock.connectLive === 'function') {
                    window.VoiceDock.connectLive({ auto: false });
                } else if (action === 'toggle-mic' && typeof window.VoiceDock.toggleLiveMic === 'function') {
                    window.VoiceDock.toggleLiveMic();
                } else if (action === 'disconnect' && typeof window.VoiceDock.disconnectLive === 'function') {
                    window.VoiceDock.disconnectLive('user_leave');
                }
            });
        });

        voiceRoot.querySelectorAll('[data-voice-select]').forEach(btn => {
            btn.addEventListener('click', () => {
                const chosen = btn.getAttribute('data-voice-select');
                if (!chosen) return;

                const room = _lastState?.room || window.currentRoomState || {};
                const serverMode = normalizeVoiceMode(room?.voice_mode);
                const serverUrl = String(room?.voice_call_url || '').trim();
                _voiceTgError = '';

                if (chosen === 'tg') {
                    _voiceDraftMode = 'tg';
                    if (_voiceDraftUrl === '' && serverUrl !== '') {
                        _voiceDraftUrl = serverUrl;
                    }
                    updateVoiceSection(_container, _lastState, { force: true });
                    const cardEl = _container?.querySelector?.('.lobby-voice-card');
                    if (cardEl && typeof cardEl.scrollIntoView === 'function') {
                        setTimeout(() => {
                            try { cardEl.scrollIntoView({ behavior: 'smooth', block: 'end' }); } catch (e) {}
                        }, 240);
                    }
                    if (isValidTgCallUrl(_voiceDraftUrl)) {
                        if (serverMode !== 'tg' || _voiceDraftUrl.trim() !== serverUrl) {
                            commitLobbyVoiceMode('tg', _voiceDraftUrl);
                        }
                    } else {
                        const input = _container?.querySelector?.('#lobby-voice-tg-url');
                        if (input) setTimeout(() => input.focus(), 100);
                    }
                    return;
                }

                const normalizedChosen = normalizeVoiceMode(chosen);
                _voiceDraftMode = normalizedChosen;
                if (normalizedChosen === serverMode) {
                    updateVoiceSection(_container, _lastState, { force: true });
                    return;
                }
                commitLobbyVoiceMode(normalizedChosen);
            });
        });

        const urlInput = voiceRoot.querySelector('#lobby-voice-tg-url');
        const saveBtn = voiceRoot.querySelector('#lobby-voice-tg-save');
        const submitTgUrl = () => {
            if (!urlInput) return;
            const val = urlInput.value.trim();
            _voiceDraftUrl = val;
            if (!isValidTgCallUrl(val)) {
                _voiceTgError = 'Нужна ссылка вида https://t.me/call/...';
                urlInput.classList.add('is-invalid');
                const errEl = voiceRoot.querySelector('#lobby-voice-tg-error');
                if (errEl) {
                    errEl.textContent = _voiceTgError;
                    errEl.hidden = false;
                }
                urlInput.focus();
                return;
            }
            _voiceTgError = '';
            commitLobbyVoiceMode('tg', val);
        };

        if (urlInput) {
            urlInput.addEventListener('input', () => {
                _voiceDraftUrl = urlInput.value;
                if (_voiceTgError) {
                    _voiceTgError = '';
                    urlInput.classList.remove('is-invalid');
                    const errEl = voiceRoot.querySelector('#lobby-voice-tg-error');
                    if (errEl) {
                        errEl.textContent = '';
                        errEl.hidden = true;
                    }
                }
                if (saveBtn && saveBtn.classList.contains('is-saved')) {
                    saveBtn.classList.remove('is-saved');
                    saveBtn.innerHTML = '<span>Сохранить</span>';
                }
            });
            urlInput.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    submitTgUrl();
                }
            });
        }

        if (saveBtn) {
            saveBtn.addEventListener('click', submitTgUrl);
        }
    }

    function updateVoiceSection(container, state, options = {}) {
        if (!container) return;
        let voiceRoot = container.querySelector('#lobby-voice-section');
        if (!voiceRoot) {
            voiceRoot = document.createElement('div');
            voiceRoot.id = 'lobby-voice-section';
            voiceRoot.className = 'lobby-voice-section';
            container.appendChild(voiceRoot);
        }

        // Never destroy/reset the TG URL input while host is actively typing into it
        const activeEl = document.activeElement;
        const isEditingTgInput = Boolean(activeEl && activeEl.id === 'lobby-voice-tg-url' && voiceRoot.contains(activeEl));
        if (isEditingTgInput && !options.force) {
            return;
        }

        const room = state?.room || window.currentRoomState || {};
        const serverMode = normalizeVoiceMode(room?.voice_mode);
        const serverUrl = String(room?.voice_call_url || '').trim();
        const sig = buildVoiceSignature(state);

        if (!options.force && sig === _lastVoiceSignature && voiceRoot.innerHTML !== '') {
            return;
        }

        // Sync local draft from server only when not actively editing a pending TG draft
        if (!options.force) {
            const keepUnsavedTgDraft = Boolean(state?.isHost) && _voiceDraftMode === 'tg' && serverMode !== 'tg' && !isValidTgCallUrl(serverUrl);
            if (!keepUnsavedTgDraft) {
                _voiceDraftMode = serverMode;
                _voiceDraftUrl = serverUrl;
            }
        }

        _lastVoiceSignature = sig;
        voiceRoot.innerHTML = renderVoiceSectionMarkup(state);
        bindVoiceSectionEvents(voiceRoot);
    }

    function renderDefaultTable(container, state, options = {}) {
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

        let tableRoot = container.querySelector('#lobby-table-section');
        let voiceRoot = container.querySelector('#lobby-voice-section');
        if (!tableRoot) {
            container.innerHTML = '<div id="lobby-table-section" class="lobby-table-section"></div><div id="lobby-voice-section" class="lobby-voice-section"></div>';
            tableRoot = container.querySelector('#lobby-table-section');
            voiceRoot = container.querySelector('#lobby-voice-section');
        } else if (!voiceRoot) {
            voiceRoot = document.createElement('div');
            voiceRoot.id = 'lobby-voice-section';
            voiceRoot.className = 'lobby-voice-section';
            container.appendChild(voiceRoot);
        }

        const tableSig = buildTableSignature(state);
        if (options.force || tableSig !== _lastTableSignature || tableRoot.innerHTML === '') {
            _lastTableSignature = tableSig;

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

            if (freeSeats > 0) {
                let renderedSlots = 0;

                seatsHtml.push(`
                    <button type="button" class="btn-unstyled lobby-seat-card lobby-seat-empty lobby-seat-invite"
                        onclick="if (typeof window.openQrModal === 'function') window.openQrModal()">
                        <span class="lobby-seat-empty-icon"><i class="bi bi-person-plus" aria-hidden="true"></i></span>
                        <span class="lobby-seat-empty-label">+ Позвать</span>
                    </button>
                `);
                renderedSlots++;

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

            tableRoot.innerHTML = `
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

            tableRoot.querySelectorAll('.lobby-reaction-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    const emoji = btn.getAttribute('data-lobby-emoji');
                    if (emoji) sendLobbyReaction(emoji);
                });
            });

            _activeReactions.forEach((emoji, uid) => {
                applyBubbleToSeat(uid, emoji);
            });
            applyActiveSpeakersToSeats();
        }

        updateVoiceSection(container, state, options);
    }

    function applyActiveSpeakersToSeats() {
        if (!_container) return;
        _container.querySelectorAll('.lobby-seat-card[data-seat-user-id]').forEach(seat => {
            const uid = String(seat.getAttribute('data-seat-user-id') || '');
            seat.classList.toggle('is-live-speaking', Boolean(uid) && _activeSpeakerIds.has(uid));
        });
    }

    function setActiveSpeakers(ids) {
        _activeSpeakerIds = new Set(Array.isArray(ids) ? ids.map(v => String(v)) : []);
        applyActiveSpeakersToSeats();
    }

    function ensureLiveSubscription() {
        if (_liveUnsubscribe || !window.VoiceDock || typeof window.VoiceDock.onLiveStateChange !== 'function') {
            return;
        }
        _liveUnsubscribe = window.VoiceDock.onLiveStateChange((liveSnapshot) => {
            if (liveSnapshot && Array.isArray(liveSnapshot.activeSpeakerIds)) {
                setActiveSpeakers(liveSnapshot.activeSpeakerIds);
            }
            if (_container && _lastState) {
                updateVoiceSection(_container, _lastState, { force: true });
            }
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
            _lastTableSignature = '';
            _lastVoiceSignature = '';
            _voiceDraftMode = null;
            _voiceDraftUrl = '';
            _voiceTgError = '';
            ensureLiveSubscription();
            const live = getLiveSnapshot();
            _activeSpeakerIds = new Set(Array.isArray(live.activeSpeakerIds) ? live.activeSpeakerIds.map(String) : []);
            this.update(state);
        },

        update(state) {
            if (!_container) {
                _container = document.getElementById('lobby-stage-root');
            }
            if (!_container) return;

            ensureLiveSubscription();
            _lastState = state || {};
            const sig = buildSignature(_lastState);
            if (sig === _lastSignature) {
                updateVoiceSection(_container, _lastState);
                return;
            }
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
            if (_liveUnsubscribe) {
                try { _liveUnsubscribe(); } catch (e) {}
                _liveUnsubscribe = null;
            }
            _reactionTimers.forEach(t => clearTimeout(t));
            _reactionTimers.clear();
            _activeReactions.clear();
            _activeSpeakerIds.clear();
            _lastSignature = '';
            _lastTableSignature = '';
            _lastVoiceSignature = '';
            _voiceDraftMode = null;
            _voiceDraftUrl = '';
            _voiceTgError = '';
            _lastState = null;
            if (_container) {
                _container.innerHTML = '';
            }
            _container = null;
        },

        showPlayerReaction,
        sendLobbyReaction,
        openTelegramVoiceCall,
        setActiveSpeakers,
        buildSignature
    };

    window.LobbyStage = LobbyStage;
})();
