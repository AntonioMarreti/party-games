/**
 * VoiceDock Module (Voice Wave 1 & 2)
 * Compact 42px vector glass capsule unifying quick reactions + Walkie-Talkie (PTT) / LiveKit Audio / Telegram Call.
 * Features:
 * - Independent 2x2 visibility matrix (showReactions x voice_mode), always hidden in solo (<= 1 human)
 * - Pointer Events 2D drag (touch + mouse), 160ms PTT drag-disambiguation, 500ms Live popover long-press, edge magnet snap
 * - Swipe-off-edge or double-tap grip -> 24x46px parked edge tab (draggable vertically, tap/pull >26px to restore)
 * - PTT MediaRecorder (auto webm/ogg/mp4/aac @ 24kbps, max 8s with SVG ring, <300ms short-tap hint + mute toggle)
 * - LiveKit WebRTC live audio (lazy-loaded SDK, listener-first join, mic toggle, seamless lobby <-> game continuity)
 * - Sequential incoming PTT playback queue + live active-speaker indication in top safe-area speaker toast
 */
(function () {
    'use strict';

    const STORAGE_POS_KEY = 'moodon_voice_dock_pos_v1';
    const STORAGE_MUTE_KEY = 'moodon_voice_muted_v1';
    const TG_CALL_URL_RE = /^https:\/\/t\.me\/call\/[A-Za-z0-9_-]{3,64}$/;

    const DRAG_THRESHOLD_PX = 7;
    const PTT_HOLD_DELAY_MS = 160;
    const PTT_MIN_SEND_MS = 300;
    const PTT_MAX_DURATION_MS = 8000;
    const LIVE_LONG_PRESS_MS = 500;
    const UNPARK_PULL_PX = 26;
    const PARK_PUSH_PX = 26;
    const DOUBLE_TAP_MS = 320;
    const SVG_RING_RADIUS = 15.5;
    const SVG_RING_CIRCUMFERENCE = 2 * Math.PI * SVG_RING_RADIUS;
    const PALETTE_EMOJIS = ['👍', '😂', '🔥', '😱', '🤔', '⏳'];
    const LIVE_SDK_RELATIVE_PATH = 'js/vendor/livekit-client.umd.min.js';

    const PTT_MAX_BYTES = 393216; // 384 KB
    const PTT_TARGET_SAMPLE_RATE = 16000;
    const PTT_PERMISSION_PROMPT_MS = 350;
    const SILENT_WAV_DATA_URI = 'data:audio/wav;base64,UklGRiYAAABXQVZFZm10IBAAAAABAAEAQB8AAIA+AAACABAAZGF0YQIAAAAAAA==';

    const MIME_CANDIDATES = [
        'audio/mp4',
        'audio/aac',
        'audio/webm;codecs=opus',
        'audio/webm',
        'audio/ogg;codecs=opus',
        'audio/ogg'
    ];

    // Runtime state
    let _pos = { side: 'right', bottom: null, parked: false };
    let _posLoaded = false;
    let _muted = false;
    let _muteLoaded = false;

    let _container = null;
    let _hintDismissTimer = null;
    let _lastGripTapAt = 0;

    // PTT recording state
    let _pttDelayTimer = null;
    let _pttMaxTimer = null;
    let _pttRafId = null;
    let _pttStream = null;
    let _pttRecorder = null;
    let _pttChunks = [];
    let _pttUseWebAudio = false;
    let _pttAudioSource = null;
    let _pttProcessor = null;
    let _pttSilentGain = null;
    let _pttPcmChunks = [];
    let _pttSampleRate = 48000;
    let _pttPressStartAt = 0;
    let _pttRecordStartAt = 0;
    let _pttIsRecording = false;
    let _pttPendingStart = false;
    let _pttCancelled = false;
    let _pttActiveMime = 'audio/wav';

    // Incoming playback queue state
    let _audioCtx = null;
    let _audioEl = null;
    let _audioUnlocked = false;
    let _audioElPrimed = false;
    let _unlockBound = false;
    const _seenClipIds = new Map();
    const _playbackQueue = [];
    let _isPlayingQueue = false;
    let _activePlaybackAbort = null;
    let _activeBufferSource = null;
    let _activeObjectUrl = null;
    let _speakerToastEl = null;
    let _currentSpeakerClipId = null;

    // LiveKit (Voice Wave 2) unified session state (survives #screen-room <-> #screen-game transitions)
    const LIVE_AUTO_MAX_ATTEMPTS = 2;
    const LIVE_AUTO_BACKOFF_MS = 20000;
    let _liveSdkPromise = null;
    let _liveLongPressTimer = null;
    let _liveMicTogglePending = false;
    let _liveManualOptOutRoomId = null;
    let _liveObservedRoomId = null;
    let _liveObservedVoiceMode = null;
    let _liveAutoJoinTimer = null;
    const _liveAutoJoinState = {
        roomId: null,
        attempts: 0,
        lastAttemptAt: 0,
        toastShown: false
    };
    const _liveStateListeners = new Set();
    const _live = {
        status: 'disconnected', // 'disconnected' | 'connecting' | 'connected' | 'reconnecting'
        room: null,
        roomId: null,
        roomName: '',
        identity: '',
        micEnabled: false,
        audioMuted: false,
        playbackBlocked: false,
        playbackBlockedToastShown: false,
        participantCount: 0,
        activeSpeakerIds: [],
        activeSpeakerNames: [],
        localSpeaking: false,
        audioElements: new Map(),
        connectToken: 0
    };

    function isValidTgCallUrl(raw) {
        return TG_CALL_URL_RE.test(String(raw || '').trim());
    }

    function normalizeVoiceMode(raw) {
        const mode = String(raw || '').trim().toLowerCase();
        if (mode === 'ptt' || mode === 'live' || mode === 'tg' || mode === 'off') return mode;
        return 'ptt';
    }

    function getRoomVoiceConfig(roomOverride = null) {
        const room = roomOverride !== null ? roomOverride : window.currentRoomState;
        if (!room || typeof room !== 'object') {
            return { mode: 'off', callUrl: null, isVoiceActive: false };
        }
        const mode = normalizeVoiceMode(room.voice_mode);
        const rawUrl = String(room.voice_call_url || '').trim();
        const callUrl = isValidTgCallUrl(rawUrl) ? rawUrl : null;
        const isVoiceActive = (mode === 'ptt') || (mode === 'live') || (mode === 'tg' && Boolean(callUrl));
        return { mode, callUrl, isVoiceActive };
    }

    /**
     * Pure 2x2 visibility matrix helper (also directly unit-testable).
     */
    function computeDockVisibility(opts = {}) {
        const isSolo = Boolean(opts.isSolo);
        if (isSolo) {
            return {
                visible: false,
                showEmoji: false,
                showVoice: false,
                voiceKind: null,
                layout: 'hidden'
            };
        }

        const showReactions = Boolean(opts.showReactions);
        const mode = String(opts.voiceMode || 'off').trim().toLowerCase();
        const callUrl = String(opts.voiceCallUrl || '').trim();
        const voiceActive = (mode === 'ptt') || (mode === 'live') || (mode === 'tg' && isValidTgCallUrl(callUrl));

        if (!showReactions && !voiceActive) {
            return {
                visible: false,
                showEmoji: false,
                showVoice: false,
                voiceKind: null,
                layout: 'hidden'
            };
        }

        let layout = 'emoji-only';
        if (showReactions && voiceActive) layout = 'full';
        else if (!showReactions && voiceActive) layout = 'voice-only';

        return {
            visible: true,
            showEmoji: showReactions,
            showVoice: voiceActive,
            voiceKind: voiceActive ? mode : null,
            layout
        };
    }

    function loadPersistedPos() {
        if (_posLoaded) return _pos;
        _posLoaded = true;
        try {
            const raw = localStorage.getItem(STORAGE_POS_KEY);
            if (raw) {
                const parsed = JSON.parse(raw);
                if (parsed && typeof parsed === 'object') {
                    _pos.side = parsed.side === 'left' ? 'left' : 'right';
                    _pos.parked = Boolean(parsed.parked);
                    _pos.bottom = (typeof parsed.bottom === 'number' && Number.isFinite(parsed.bottom))
                        ? Math.round(parsed.bottom)
                        : null;
                    return _pos;
                }
            }
            const legacyBottom = localStorage.getItem('reaction_pos_bottom');
            if (legacyBottom) {
                const num = parseInt(legacyBottom, 10);
                if (Number.isFinite(num) && num > 0) {
                    _pos.bottom = num;
                }
            }
        } catch (e) {}
        return _pos;
    }

    function savePersistedPos() {
        try {
            localStorage.setItem(STORAGE_POS_KEY, JSON.stringify({
                side: _pos.side === 'left' ? 'left' : 'right',
                bottom: _pos.bottom,
                parked: Boolean(_pos.parked)
            }));
        } catch (e) {}
    }

    function isVoiceMuted() {
        if (!_muteLoaded) {
            _muteLoaded = true;
            try {
                _muted = localStorage.getItem(STORAGE_MUTE_KEY) === '1';
            } catch (e) {
                _muted = false;
            }
        }
        return _muted;
    }

    function setVoiceMuted(muted, { silent = false } = {}) {
        _muteLoaded = true;
        _muted = Boolean(muted);
        try {
            localStorage.setItem(STORAGE_MUTE_KEY, _muted ? '1' : '0');
        } catch (e) {}

        if (_muted) {
            stopCurrentPlaybackAndClearQueue();
        }
        updateMuteIndicators();

        if (!silent && typeof window.showToast === 'function') {
            window.showToast(_muted ? 'Звук рации выключен' : 'Звук рации включён', 'info');
        }
    }

    function getViewportMetrics() {
        const vw = Math.max(320, window.innerWidth || 393);
        const vh = Math.max(480, window.innerHeight || 852);
        let safeTop = 56;
        let safeBottom = 16;
        try {
            const rootStyle = getComputedStyle(document.documentElement);
            const parsedTop = parseFloat(rootStyle.getPropertyValue('--app-safe-top'));
            const parsedBottom = parseFloat(rootStyle.getPropertyValue('--app-safe-bottom'));
            if (Number.isFinite(parsedTop) && parsedTop > 0) safeTop = parsedTop;
            if (Number.isFinite(parsedBottom) && parsedBottom >= 0) safeBottom = parsedBottom;
        } catch (e) {}
        return { vw, vh, safeTop, safeBottom };
    }

    function clampBottom(bottomPx) {
        const { vh, safeTop, safeBottom } = getViewportMetrics();
        const minBottom = Math.max(72, Math.round(safeBottom + 60));
        const maxBottom = Math.max(minBottom + 40, Math.round(vh - safeTop - 76));
        return Math.max(minBottom, Math.min(maxBottom, Math.round(bottomPx)));
    }

    function applyDockPosition(container) {
        if (!container) return;
        loadPersistedPos();

        const side = _pos.side === 'left' ? 'left' : 'right';
        const parked = Boolean(_pos.parked);

        container.dataset.dockSide = side;
        container.classList.toggle('dock-left', side === 'left');
        container.classList.toggle('dock-right', side === 'right');
        container.classList.toggle('is-parked', parked);

        if (side === 'left') {
            container.style.left = parked ? '0px' : '12px';
            container.style.right = 'auto';
        } else {
            container.style.right = parked ? '0px' : '12px';
            container.style.left = 'auto';
        }

        if (typeof _pos.bottom === 'number' && Number.isFinite(_pos.bottom)) {
            const clamped = clampBottom(_pos.bottom);
            _pos.bottom = clamped;
            container.style.bottom = `${clamped}px`;
        } else {
            container.style.bottom = '';
        }

        const tabChevron = container.querySelector('.voice-dock-tab-chevron');
        if (tabChevron) {
            tabChevron.className = `bi ${side === 'left' ? 'bi-chevron-right' : 'bi-chevron-left'} voice-dock-tab-chevron`;
        }

        if (parked) {
            container.classList.remove('expanded');
            hidePttHintPopover();
            hideLivePopover();
        }

        updatePopoverPlacement(container);
    }

    function updatePopoverPlacement(container) {
        if (!container || typeof container.getBoundingClientRect !== 'function') return;
        try {
            const rect = container.getBoundingClientRect();
            const openBelow = rect.top > 0 && rect.top < 150;
            container.classList.toggle('palette-below', openBelow);
        } catch (e) {}
    }

    function updateMuteIndicators() {
        const muted = isVoiceMuted();
        if (_container) {
            _container.classList.toggle('is-voice-muted', muted);
            const muteBtn = _container.querySelector('.voice-ptt-mute-toggle');
            if (muteBtn) {
                muteBtn.setAttribute('aria-pressed', muted ? 'true' : 'false');
                muteBtn.innerHTML = muted
                    ? '<i class="bi bi-volume-mute" aria-hidden="true"></i><span>Звук выкл</span>'
                    : '<i class="bi bi-volume-up" aria-hidden="true"></i><span>Звук вкл</span>';
            }
        }
    }

    function hidePttHintPopover() {
        if (_hintDismissTimer) {
            clearTimeout(_hintDismissTimer);
            _hintDismissTimer = null;
        }
        if (_container) {
            _container.classList.remove('ptt-hint-open');
        }
    }

    function showPttHintPopover() {
        if (!_container) return;
        _container.classList.remove('expanded');
        hideLivePopover();
        updateMuteIndicators();
        updatePopoverPlacement(_container);
        _container.classList.add('ptt-hint-open');

        if (_hintDismissTimer) clearTimeout(_hintDismissTimer);
        _hintDismissTimer = setTimeout(() => {
            hidePttHintPopover();
        }, 4200);
    }

    // === LIVEKIT (VOICE WAVE 2) UNIFIED SESSION MANAGER ===

    function getLiveSdkUrl() {
        const base = window.APP_BASE_PATH ? String(window.APP_BASE_PATH).replace(/\/?$/, '/') : '';
        const ver = window.APP_ASSET_VERSION ? `?v=${encodeURIComponent(String(window.APP_ASSET_VERSION))}` : '';
        return `${base}${LIVE_SDK_RELATIVE_PATH}${ver}`;
    }

    function loadLiveKitSdk() {
        if (window.LivekitClient && typeof window.LivekitClient.Room === 'function') {
            return Promise.resolve(window.LivekitClient);
        }
        if (_liveSdkPromise) {
            return _liveSdkPromise;
        }
        if (typeof document === 'undefined') {
            return Promise.reject(new Error('DOM unavailable'));
        }

        _liveSdkPromise = new Promise((resolve, reject) => {
            const url = getLiveSdkUrl();
            const existing = document.querySelector(`script[data-livekit-sdk="1"]`);
            if (existing && window.LivekitClient && typeof window.LivekitClient.Room === 'function') {
                resolve(window.LivekitClient);
                return;
            }

            const script = document.createElement('script');
            script.src = url;
            script.async = true;
            script.dataset.livekitSdk = '1';

            script.onload = () => {
                if (window.LivekitClient && typeof window.LivekitClient.Room === 'function') {
                    resolve(window.LivekitClient);
                } else {
                    _liveSdkPromise = null;
                    reject(new Error('LiveKit SDK loaded without global export'));
                }
            };
            script.onerror = () => {
                _liveSdkPromise = null;
                script.remove();
                reject(new Error('Failed to load LiveKit SDK'));
            };

            (document.head || document.documentElement || document.body).appendChild(script);
        });

        return _liveSdkPromise;
    }

    function getRoomHumanCount() {
        const list = (Array.isArray(window.currentGamePlayers) && window.currentGamePlayers.length > 0)
            ? window.currentGamePlayers
            : (Array.isArray(window.currentRoomPlayers) ? window.currentRoomPlayers : []);
        if (list.length > 0) {
            return list.filter(p => Number(p?.is_bot || 0) !== 1).length;
        }
        if (typeof window.isSoloGame === 'function') {
            return window.isSoloGame() ? 1 : 2;
        }
        return 0;
    }

    function parseUserIdFromIdentity(identity) {
        const m = /^u_(\d+)$/.exec(String(identity || '').trim());
        return m ? m[1] : '';
    }

    function ensureLiveAudioSink() {
        if (typeof document === 'undefined' || !document.body) return null;
        let sink = document.getElementById('voice-live-audio-sink');
        if (!sink) {
            sink = document.createElement('div');
            sink.id = 'voice-live-audio-sink';
            sink.style.position = 'fixed';
            sink.style.left = '-9999px';
            sink.style.top = '0';
            sink.style.width = '1px';
            sink.style.height = '1px';
            sink.style.opacity = '0';
            sink.style.pointerEvents = 'none';
            sink.style.overflow = 'hidden';
            sink.setAttribute('aria-hidden', 'true');
            document.body.appendChild(sink);
        }
        return sink;
    }

    function clearPendingLiveAutoJoin() {
        if (_liveAutoJoinTimer) {
            clearTimeout(_liveAutoJoinTimer);
            _liveAutoJoinTimer = null;
        }
    }

    function resetLiveAutoJoinState(roomId = null) {
        _liveAutoJoinState.roomId = roomId;
        _liveAutoJoinState.attempts = 0;
        _liveAutoJoinState.lastAttemptAt = 0;
        _liveAutoJoinState.toastShown = false;
    }

    function getCurrentRoomKey(roomOverride = null) {
        const room = roomOverride !== null ? roomOverride : window.currentRoomState;
        const id = Number(room?.id || window.currentRoomId || 0);
        return id > 0 ? id : null;
    }

    function markLivePlaybackBlocked() {
        if (_live.audioMuted) return;
        const changed = !_live.playbackBlocked;
        _live.playbackBlocked = true;
        if (!_live.playbackBlockedToastShown) {
            _live.playbackBlockedToastShown = true;
            if (typeof window.showToast === 'function') {
                window.showToast('Коснитесь экрана, чтобы включить звук эфира', 'info');
            }
        }
        if (changed) {
            notifyLiveStateChange();
        }
    }

    function detachAllLiveAudioElements() {
        _live.audioElements.forEach((el) => {
            try {
                if (typeof el.pause === 'function') el.pause();
                if (typeof el.remove === 'function') el.remove();
            } catch (e) {}
        });
        _live.audioElements.clear();
    }

    function applyLiveAudioMutedToTracks() {
        const muted = Boolean(_live.audioMuted);
        _live.audioElements.forEach((el) => {
            try {
                el.muted = muted;
            } catch (e) {}
        });
    }

    function getLiveState() {
        return {
            status: _live.status,
            connected: _live.status === 'connected',
            connecting: _live.status === 'connecting' || _live.status === 'reconnecting',
            roomId: _live.roomId,
            roomName: _live.roomName,
            identity: _live.identity,
            micEnabled: Boolean(_live.micEnabled),
            audioMuted: Boolean(_live.audioMuted),
            playbackBlocked: Boolean(_live.playbackBlocked),
            participantCount: Number(_live.participantCount || 0),
            activeSpeakerIds: _live.activeSpeakerIds.slice(),
            activeSpeakerNames: _live.activeSpeakerNames.slice(),
            localSpeaking: Boolean(_live.localSpeaking)
        };
    }

    function syncLiveCapsuleVisuals() {
        if (!_container) return;
        const cfg = getRoomVoiceConfig();
        const isLive = cfg.mode === 'live';
        const isConnected = isLive && _live.status === 'connected';
        const isConnecting = isLive && (_live.status === 'connecting' || _live.status === 'reconnecting');
        const isMicOn = isConnected && _live.micEnabled;
        const isLocalSpeaking = isMicOn && _live.localSpeaking;
        const isAudioMuted = isConnected && _live.audioMuted;

        _container.dataset.liveStatus = isLive ? _live.status : 'disconnected';
        _container.classList.toggle('is-live-connected', isConnected);
        _container.classList.toggle('is-live-connecting', isConnecting);
        _container.classList.toggle('is-live-mic-on', isMicOn);
        _container.classList.toggle('is-live-local-speaking', isLocalSpeaking);
        _container.classList.toggle('is-live-audio-muted', isAudioMuted);

        if (isLive) {
            const voiceBtn = _container.querySelector('.voice-dock-btn--voice');
            const voiceIcon = _container.querySelector('.voice-dock-voice-icon');
            if (voiceIcon) {
                if (isConnected) {
                    voiceIcon.className = isMicOn
                        ? 'bi bi-mic-fill voice-dock-voice-icon'
                        : 'bi bi-mic-mute voice-dock-voice-icon';
                } else {
                    voiceIcon.className = 'bi bi-headphones voice-dock-voice-icon';
                }
            }
            if (voiceBtn) {
                if (isConnecting) {
                    voiceBtn.setAttribute('aria-label', 'Подключение к эфиру');
                } else if (isConnected) {
                    voiceBtn.setAttribute('aria-label', isMicOn
                        ? 'Выключить микрофон (удерживайте для меню эфира)'
                        : 'Включить микрофон (удерживайте для меню эфира)');
                } else {
                    voiceBtn.setAttribute('aria-label', 'Подключиться к эфиру (слушатель)');
                }
            }
        }

        updateLivePopoverContent();
    }

    function updateLivePopoverContent() {
        if (!_container) return;
        const statusEl = _container.querySelector('.voice-live-popover-status');
        const muteBtn = _container.querySelector('.voice-live-mute-btn');
        if (statusEl) {
            if (_live.status === 'connecting') {
                statusEl.textContent = 'Подключение к эфиру…';
            } else if (_live.status === 'reconnecting') {
                statusEl.textContent = 'Переподключение…';
            } else {
                const cnt = Math.max(1, Number(_live.participantCount || 1));
                statusEl.textContent = _live.audioMuted
                    ? `Эфир · ${cnt} чел. · звук выкл`
                    : `В эфире · ${cnt} чел.`;
            }
        }
        if (muteBtn) {
            const muted = Boolean(_live.audioMuted);
            muteBtn.setAttribute('aria-pressed', muted ? 'true' : 'false');
            muteBtn.innerHTML = muted
                ? '<i class="bi bi-volume-up" aria-hidden="true"></i><span>Включить звук эфира</span>'
                : '<i class="bi bi-volume-mute" aria-hidden="true"></i><span>Выключить звук эфира</span>';
        }
    }

    function hideLivePopover() {
        if (_container) {
            _container.classList.remove('live-popover-open');
        }
    }

    function showLivePopover() {
        if (!_container) return;
        _container.classList.remove('expanded');
        hidePttHintPopover();
        updateLivePopoverContent();
        updatePopoverPlacement(_container);
        _container.classList.add('live-popover-open');
    }

    function notifyLiveStateChange() {
        syncLiveCapsuleVisuals();
        const snapshot = getLiveState();
        if (window.LobbyStage && typeof window.LobbyStage.setActiveSpeakers === 'function') {
            window.LobbyStage.setActiveSpeakers(snapshot.activeSpeakerIds);
        }
        _liveStateListeners.forEach((fn) => {
            try { fn(snapshot); } catch (e) {}
        });
        if (typeof window.dispatchEvent === 'function' && typeof CustomEvent === 'function') {
            try {
                window.dispatchEvent(new CustomEvent('voiceLiveStateChanged', { detail: snapshot }));
            } catch (e) {}
        }
    }

    function onLiveStateChange(listener) {
        if (typeof listener !== 'function') return () => {};
        _liveStateListeners.add(listener);
        return () => _liveStateListeners.delete(listener);
    }

    function updateLiveSpeakers(speakers) {
        const list = Array.isArray(speakers) ? speakers : [];
        const myUserId = window.globalUser?.id ? String(window.globalUser.id) : parseUserIdFromIdentity(_live.identity);
        const allIds = [];
        const remotePlayers = [];
        let localSpeaking = false;

        list.forEach((sp) => {
            if (!sp) return;
            const identity = String(sp.identity || '');
            const uid = parseUserIdFromIdentity(identity);
            const isLocal = Boolean(sp.isLocal) || (Boolean(_live.identity) && identity === _live.identity) || (Boolean(myUserId) && uid === myUserId);

            if (uid && !allIds.includes(uid)) {
                allIds.push(uid);
            }
            if (isLocal) {
                localSpeaking = true;
            } else {
                const resolved = uid ? resolvePlayerForVoice(uid) : null;
                const fallbackName = String(sp.name || resolved?.custom_name || resolved?.first_name || 'Игрок').trim() || 'Игрок';
                remotePlayers.push(resolved ? { ...resolved, _liveName: resolved.custom_name || resolved.first_name || fallbackName } : { id: uid || identity, first_name: fallbackName, _liveName: fallbackName });
            }
        });

        _live.activeSpeakerIds = allIds;
        _live.activeSpeakerNames = remotePlayers.map(p => String(p._liveName || p.custom_name || p.first_name || 'Игрок'));
        _live.localSpeaking = localSpeaking;

        if (_live.status === 'connected' && !_live.audioMuted && remotePlayers.length > 0 && isGameScreenActive()) {
            showSpeakerToast(remotePlayers, { live: true });
        } else if (!_isPlayingQueue) {
            hideSpeakerToast();
        }

        notifyLiveStateChange();
    }

    function setLiveAudioMuted(muted, { silent = false } = {}) {
        _live.audioMuted = Boolean(muted);
        applyLiveAudioMutedToTracks();
        if (_live.audioMuted && !_isPlayingQueue) {
            hideSpeakerToast();
        }
        notifyLiveStateChange();
        if (!silent && typeof window.showToast === 'function') {
            window.showToast(_live.audioMuted ? 'Звук эфира выключен' : 'Звук эфира включён', 'info');
        }
    }

    function syncLiveParticipantCount() {
        if (!_live.room) {
            _live.participantCount = 0;
            return;
        }
        const remotes = _live.room.remoteParticipants;
        const remoteCount = remotes && typeof remotes.size === 'number' ? remotes.size : 0;
        _live.participantCount = 1 + remoteCount;
    }

    function disconnectLive(reason = '') {
        clearPendingLiveAutoJoin();
        if (reason === 'user_leave') {
            const optOutRoomId = _live.roomId || getCurrentRoomKey();
            _liveManualOptOutRoomId = optOutRoomId;
            _liveObservedRoomId = optOutRoomId;
            _liveObservedVoiceMode = getRoomVoiceConfig().mode;
        }
        _live.connectToken++;
        if (_liveLongPressTimer) {
            clearTimeout(_liveLongPressTimer);
            _liveLongPressTimer = null;
        }
        _liveMicTogglePending = false;

        const room = _live.room;
        _live.room = null;

        if (room) {
            try {
                const lp = room.localParticipant;
                if (lp && typeof lp.setMicrophoneEnabled === 'function') {
                    const p = lp.setMicrophoneEnabled(false);
                    if (p && typeof p.catch === 'function') p.catch(() => {});
                }
                if (lp && lp.audioTrackPublications && typeof lp.audioTrackPublications.forEach === 'function') {
                    lp.audioTrackPublications.forEach((pub) => {
                        try { pub?.track?.mediaStreamTrack?.stop(); } catch (e) {}
                        try { pub?.track?.stop(); } catch (e) {}
                    });
                }
            } catch (e) {}

            try {
                if (typeof room.disconnect === 'function') {
                    const dp = room.disconnect(true);
                    if (dp && typeof dp.catch === 'function') dp.catch(() => {});
                }
            } catch (e) {}
        }

        detachAllLiveAudioElements();
        const wasActive = _live.status !== 'disconnected' || _live.activeSpeakerIds.length > 0;
        _live.status = 'disconnected';
        _live.roomId = null;
        _live.roomName = '';
        _live.identity = '';
        _live.micEnabled = false;
        _live.audioMuted = false;
        _live.playbackBlocked = false;
        _live.playbackBlockedToastShown = false;
        _live.participantCount = 0;
        _live.activeSpeakerIds = [];
        _live.activeSpeakerNames = [];
        _live.localSpeaking = false;

        hideLivePopover();
        if (!_isPlayingQueue) {
            hideSpeakerToast();
        }
        if (wasActive || reason) {
            notifyLiveStateChange();
        }
    }

    async function connectLive(options = {}) {
        const isAuto = Boolean(options && options.auto);
        clearPendingLiveAutoJoin();

        const roomState = window.currentRoomState;
        const cfg = getRoomVoiceConfig(roomState);
        if (!roomState || cfg.mode !== 'live') {
            if (!isAuto && typeof window.showToast === 'function') {
                window.showToast('В этой комнате эфир не включён', 'warning');
            }
            return false;
        }

        const humansCount = getRoomHumanCount();
        if (humansCount < 2) {
            if (!isAuto && typeof window.showToast === 'function') {
                window.showToast('Эфир доступен, когда за столом минимум 2 игрока', 'warning');
            }
            return false;
        }

        const targetRoomId = Number(roomState.id || window.currentRoomId || 0);
        const roomKey = targetRoomId || null;
        _liveObservedRoomId = roomKey;
        _liveObservedVoiceMode = cfg.mode;

        if (!isAuto) {
            _liveManualOptOutRoomId = null;
            resetLiveAutoJoinState(roomKey);
        } else {
            if (_liveAutoJoinState.roomId !== roomKey) {
                resetLiveAutoJoinState(roomKey);
            }
            _liveAutoJoinState.attempts += 1;
            _liveAutoJoinState.lastAttemptAt = Date.now();
        }

        if (_live.status === 'connected' && _live.room && _live.roomId === targetRoomId) {
            return true;
        }
        if (_live.status === 'connecting') {
            return false;
        }

        // Stop any active PTT recording/playback so WebRTC and PTT never fight for iOS audio session
        if (_pttIsRecording || _pttPendingStart) {
            cancelPttRecording();
        }
        stopCurrentPlaybackAndClearQueue();

        unlockAudio();
        const myToken = ++_live.connectToken;
        _live.status = 'connecting';
        _live.roomId = roomKey;
        _live.micEnabled = false;
        _live.audioMuted = false;
        _live.playbackBlocked = false;
        _live.playbackBlockedToastShown = false;
        _live.localSpeaking = false;
        _live.activeSpeakerIds = [];
        _live.activeSpeakerNames = [];
        notifyLiveStateChange();

        try {
            const LK = await loadLiveKitSdk();
            if (myToken !== _live.connectToken) return false;

            if (typeof window.apiRequest !== 'function') {
                throw new Error('API недоступен');
            }
            const tokenRes = await window.apiRequest({ action: 'get_live_voice_token' }, { timeoutMs: 12000 });
            if (myToken !== _live.connectToken) return false;

            if (!tokenRes || tokenRes.status !== 'ok' || !tokenRes.ws_url || !tokenRes.token) {
                throw new Error(tokenRes?.message || 'Не удалось получить доступ к эфиру');
            }

            // Re-verify room didn't switch mode or drop to solo during token request
            const latestCfg = getRoomVoiceConfig();
            if (latestCfg.mode !== 'live' || getRoomHumanCount() < 2) {
                disconnectLive('precondition_lost');
                return false;
            }

            const RoomCtor = LK.Room;
            const RoomEvent = LK.RoomEvent || {};
            const Track = LK.Track || {};

            const lkRoom = new RoomCtor({
                adaptiveStream: false,
                dynacast: false,
                stopLocalTrackOnUnpublish: true,
                audioCaptureDefaults: {
                    echoCancellation: true,
                    noiseSuppression: true,
                    autoGainControl: true
                },
                publishDefaults: {
                    stopMicTrackOnMute: true,
                    dtx: true,
                    red: true
                }
            });

            const attachAudioTrack = (track, publication) => {
                if (!track) return;
                const audioKind = Track.Kind?.Audio || 'audio';
                if (track.kind !== audioKind) return;
                const key = String(track.sid || publication?.trackSid || `trk_${Date.now()}_${Math.random()}`);
                const existing = _live.audioElements.get(key);
                if (existing) {
                    try { existing.remove(); } catch (e) {}
                }
                const el = typeof track.attach === 'function' ? track.attach() : null;
                if (el) {
                    el.autoplay = true;
                    el.playsInline = true;
                    if (typeof el.setAttribute === 'function') {
                        el.setAttribute('playsinline', '');
                    }
                    el.muted = Boolean(_live.audioMuted);
                    const sink = ensureLiveAudioSink();
                    if (sink) sink.appendChild(el);
                    _live.audioElements.set(key, el);
                    if (typeof el.play === 'function') {
                        const p = el.play();
                        if (p && typeof p.catch === 'function') {
                            p.catch((err) => {
                                if (_live.room !== lkRoom) return;
                                if (!_live.audioMuted && (isAutoplayNotAllowedError(err) || lkRoom.canPlaybackAudio === false)) {
                                    markLivePlaybackBlocked();
                                }
                            });
                        }
                    }
                }
            };

            const detachAudioTrack = (track, publication) => {
                const key = String(track?.sid || publication?.trackSid || '');
                if (track && typeof track.detach === 'function') {
                    try {
                        const detached = track.detach();
                        if (Array.isArray(detached)) detached.forEach(el => { try { el.remove(); } catch (e) {} });
                    } catch (e) {}
                }
                if (key && _live.audioElements.has(key)) {
                    const el = _live.audioElements.get(key);
                    try { el?.remove?.(); } catch (e) {}
                    _live.audioElements.delete(key);
                }
            };

            if (typeof lkRoom.on === 'function') {
                if (RoomEvent.TrackSubscribed) {
                    lkRoom.on(RoomEvent.TrackSubscribed, (track, pub) => attachAudioTrack(track, pub));
                }
                if (RoomEvent.TrackUnsubscribed) {
                    lkRoom.on(RoomEvent.TrackUnsubscribed, (track, pub) => detachAudioTrack(track, pub));
                }
                if (RoomEvent.AudioPlaybackChanged) {
                    lkRoom.on(RoomEvent.AudioPlaybackChanged, () => {
                        if (_live.room !== lkRoom) return;
                        if (lkRoom.canPlaybackAudio === false) {
                            markLivePlaybackBlocked();
                        } else if (lkRoom.canPlaybackAudio === true && _live.playbackBlocked) {
                            _live.playbackBlocked = false;
                            notifyLiveStateChange();
                        }
                    });
                }
                if (RoomEvent.MediaDevicesError) {
                    lkRoom.on(RoomEvent.MediaDevicesError, (err) => {
                        if (_live.room !== lkRoom) return;
                        const denied = Boolean(err && (err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError'));
                        if (!denied) {
                            try {
                                window.logClientError?.('Voice Live Media Device Error', formatErrorReason(err), {
                                    room_id: _live.roomId
                                });
                            } catch (e) {}
                        }
                    });
                }
                if (RoomEvent.ParticipantConnected) {
                    lkRoom.on(RoomEvent.ParticipantConnected, () => {
                        if (_live.room !== lkRoom) return;
                        syncLiveParticipantCount();
                        notifyLiveStateChange();
                    });
                }
                if (RoomEvent.ParticipantDisconnected) {
                    lkRoom.on(RoomEvent.ParticipantDisconnected, () => {
                        if (_live.room !== lkRoom) return;
                        syncLiveParticipantCount();
                        notifyLiveStateChange();
                    });
                }
                if (RoomEvent.ActiveSpeakersChanged) {
                    lkRoom.on(RoomEvent.ActiveSpeakersChanged, (speakers) => {
                        if (_live.room !== lkRoom) return;
                        updateLiveSpeakers(speakers);
                    });
                }
                const syncLocalMic = () => {
                    if (_live.room !== lkRoom) return;
                    _live.micEnabled = Boolean(lkRoom.localParticipant?.isMicrophoneEnabled);
                    if (!_live.micEnabled) _live.localSpeaking = false;
                    notifyLiveStateChange();
                };
                if (RoomEvent.LocalTrackPublished) lkRoom.on(RoomEvent.LocalTrackPublished, syncLocalMic);
                if (RoomEvent.LocalTrackUnpublished) lkRoom.on(RoomEvent.LocalTrackUnpublished, syncLocalMic);
                if (RoomEvent.TrackMuted) lkRoom.on(RoomEvent.TrackMuted, syncLocalMic);
                if (RoomEvent.TrackUnmuted) lkRoom.on(RoomEvent.TrackUnmuted, syncLocalMic);
                if (RoomEvent.Reconnecting) {
                    lkRoom.on(RoomEvent.Reconnecting, () => {
                        if (_live.room !== lkRoom) return;
                        _live.status = 'reconnecting';
                        notifyLiveStateChange();
                    });
                }
                if (RoomEvent.Reconnected) {
                    lkRoom.on(RoomEvent.Reconnected, () => {
                        if (_live.room !== lkRoom) return;
                        _live.status = 'connected';
                        syncLiveParticipantCount();
                        notifyLiveStateChange();
                    });
                }
                if (RoomEvent.Disconnected) {
                    lkRoom.on(RoomEvent.Disconnected, (reason) => {
                        if (_live.room !== lkRoom) return;
                        const disconnectedRoomId = _live.roomId;
                        const roomNow = window.currentRoomState;
                        const cfgNow = getRoomVoiceConfig(roomNow);
                        const isSoloNow = typeof window.isSoloGame === 'function' ? window.isSoloGame() : (getRoomHumanCount() <= 1);
                        const unexpected = Boolean(roomNow) && cfgNow.mode === 'live' && !isSoloNow && getRoomHumanCount() >= 2;
                        if (unexpected) {
                            try {
                                window.logClientError?.('Voice Live Unexpected Disconnect', String(reason ?? 'unknown'), {
                                    room_id: disconnectedRoomId
                                });
                            } catch (e) {}
                        }
                        _live.room = null;
                        disconnectLive('remote_disconnect');
                    });
                }
            }

            // Privacy-first: connect strictly as listener (microphone: false, no getUserMedia!)
            await lkRoom.connect(tokenRes.ws_url, tokenRes.token, { autoSubscribe: true });
            if (myToken !== _live.connectToken) {
                try { lkRoom.disconnect(true); } catch (e) {}
                return false;
            }

            _live.room = lkRoom;
            _live.status = 'connected';
            _live.roomId = roomKey;
            _live.roomName = String(tokenRes.room_name || '');
            _live.identity = String(tokenRes.participant_identity || '');
            _live.micEnabled = false;
            syncLiveParticipantCount();

            if (typeof lkRoom.startAudio === 'function') {
                const startP = lkRoom.startAudio();
                if (startP && typeof startP.catch === 'function') {
                    startP.catch((err) => {
                        if (_live.room !== lkRoom) return;
                        if (!_live.audioMuted && (isAutoplayNotAllowedError(err) || lkRoom.canPlaybackAudio === false)) {
                            markLivePlaybackBlocked();
                        }
                    });
                }
            }
            if (lkRoom.canPlaybackAudio === false && !_live.audioMuted) {
                markLivePlaybackBlocked();
            }

            if (!isAuto && window.ThemeManager?.triggerHaptic) {
                window.ThemeManager.triggerHaptic('notification', 'success');
            }
            notifyLiveStateChange();
            return true;
        } catch (err) {
            if (myToken !== _live.connectToken) return false;
            try {
                window.logClientError?.('Voice Live Connect Failed', formatErrorReason(err), {
                    room_id: targetRoomId,
                    auto: isAuto
                });
            } catch (e) {}
            disconnectLive('connect_error');
            if (!isAuto) {
                if (typeof window.showToast === 'function') {
                    window.showToast(err?.message || 'Не удалось подключиться к эфиру', 'warning');
                }
            } else if (_liveAutoJoinState.attempts >= LIVE_AUTO_MAX_ATTEMPTS && !_liveAutoJoinState.toastShown) {
                _liveAutoJoinState.toastShown = true;
                if (typeof window.showToast === 'function') {
                    window.showToast('Эфир временно недоступен', 'info');
                }
            }
            return false;
        }
    }

    async function toggleLiveMic() {
        if (_liveMicTogglePending) return false;
        if (_live.status !== 'connected' || !_live.room || !_live.room.localParticipant) {
            return false;
        }

        unlockAudio();
        if (typeof _live.room.startAudio === 'function') {
            const p = _live.room.startAudio();
            if (p && typeof p.catch === 'function') p.catch(() => {});
        }

        const nextEnabled = !_live.micEnabled;
        _liveMicTogglePending = true;
        try {
            if (nextEnabled) {
                await _live.room.localParticipant.setMicrophoneEnabled(true, {
                    echoCancellation: true,
                    noiseSuppression: true,
                    autoGainControl: true
                });
            } else {
                await _live.room.localParticipant.setMicrophoneEnabled(false);
            }
            _live.micEnabled = Boolean(
                _live.room?.localParticipant?.isMicrophoneEnabled !== undefined
                    ? _live.room.localParticipant.isMicrophoneEnabled
                    : nextEnabled
            );
            if (!_live.micEnabled) {
                _live.localSpeaking = false;
            }
            if (window.ThemeManager?.triggerHaptic) {
                window.ThemeManager.triggerHaptic('impact', 'light');
            }
            notifyLiveStateChange();
            return true;
        } catch (err) {
            _live.micEnabled = false;
            _live.localSpeaking = false;
            notifyLiveStateChange();
            const denied = Boolean(err && (err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError'));
            if (!denied) {
                try {
                    window.logClientError?.('Voice Live Mic Failed', formatErrorReason(err), {
                        room_id: _live.roomId
                    });
                } catch (e) {}
            }
            if (typeof window.showToast === 'function') {
                window.showToast(
                    denied ? 'Разрешите доступ к микрофону для эфира' : 'Не удалось переключить микрофон',
                    'warning'
                );
            }
            return false;
        } finally {
            _liveMicTogglePending = false;
        }
    }

    function syncRoomLifecycle() {
        const room = window.currentRoomState;
        const hasRoom = Boolean(room && typeof room === 'object');
        const roomId = hasRoom ? getCurrentRoomKey(room) : null;
        const cfg = hasRoom ? getRoomVoiceConfig(room) : { mode: 'off' };

        if (roomId !== _liveObservedRoomId) {
            _liveObservedRoomId = roomId;
            _liveManualOptOutRoomId = null;
            resetLiveAutoJoinState(roomId);
            clearPendingLiveAutoJoin();
        }
        if (cfg.mode !== _liveObservedVoiceMode) {
            if (_liveObservedVoiceMode === 'live' || cfg.mode !== 'live') {
                _liveManualOptOutRoomId = null;
                resetLiveAutoJoinState(roomId);
                clearPendingLiveAutoJoin();
            }
            _liveObservedVoiceMode = cfg.mode;
        }

        if (_live.status === 'disconnected') {
            return;
        }
        if (!hasRoom) {
            disconnectLive('no_room');
            return;
        }
        if (_live.roomId && roomId && _live.roomId !== roomId) {
            disconnectLive('room_changed');
            return;
        }
        if (cfg.mode !== 'live') {
            disconnectLive('mode_changed');
            return;
        }
        const isSolo = typeof window.isSoloGame === 'function' ? window.isSoloGame() : (getRoomHumanCount() <= 1);
        if (isSolo || getRoomHumanCount() < 2) {
            disconnectLive('solo');
        }
    }

    function maybeAutoConnectLive() {
        if (window.__VOICE_DOCK_DISABLE_AUTO_JOIN) return;
        if (typeof window.apiRequest !== 'function') return;
        if (!isGameScreenActive()) {
            clearPendingLiveAutoJoin();
            return;
        }

        const room = window.currentRoomState;
        if (!room || typeof room !== 'object') return;
        const cfg = getRoomVoiceConfig(room);
        if (cfg.mode !== 'live') {
            clearPendingLiveAutoJoin();
            return;
        }

        const isSolo = typeof window.isSoloGame === 'function' ? window.isSoloGame() : (getRoomHumanCount() <= 1);
        if (isSolo || getRoomHumanCount() < 2) {
            clearPendingLiveAutoJoin();
            return;
        }

        if (_live.status !== 'disconnected') return;

        const roomKey = getCurrentRoomKey(room);
        if (roomKey !== null && _liveManualOptOutRoomId === roomKey) return;

        if (_liveAutoJoinState.roomId !== roomKey) {
            resetLiveAutoJoinState(roomKey);
        }
        if (_liveAutoJoinState.attempts >= LIVE_AUTO_MAX_ATTEMPTS) return;
        if (_liveAutoJoinState.lastAttemptAt > 0 && (Date.now() - _liveAutoJoinState.lastAttemptAt) < LIVE_AUTO_BACKOFF_MS) {
            return;
        }
        if (_liveAutoJoinTimer) return;

        _liveAutoJoinTimer = setTimeout(() => {
            _liveAutoJoinTimer = null;
            if (window.__VOICE_DOCK_DISABLE_AUTO_JOIN) return;
            if (typeof window.apiRequest !== 'function') return;
            if (!isGameScreenActive()) return;
            if (_live.status !== 'disconnected') return;
            const latestRoom = window.currentRoomState;
            const latestCfg = getRoomVoiceConfig(latestRoom);
            const latestIsSolo = typeof window.isSoloGame === 'function' ? window.isSoloGame() : (getRoomHumanCount() <= 1);
            if (!latestRoom || latestCfg.mode !== 'live' || latestIsSolo || getRoomHumanCount() < 2) return;
            const latestRoomKey = getCurrentRoomKey(latestRoom);
            if (latestRoomKey !== null && _liveManualOptOutRoomId === latestRoomKey) return;
            if (_liveAutoJoinState.roomId !== latestRoomKey) {
                resetLiveAutoJoinState(latestRoomKey);
            }
            if (_liveAutoJoinState.attempts >= LIVE_AUTO_MAX_ATTEMPTS) return;
            if (_liveAutoJoinState.lastAttemptAt > 0 && (Date.now() - _liveAutoJoinState.lastAttemptAt) < LIVE_AUTO_BACKOFF_MS) {
                return;
            }
            connectLive({ auto: true });
        }, 0);
    }

    // === AUDIO UNLOCK ===

    function ensureAudioContext() {
        try {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (AudioCtx && !_audioCtx) {
                _audioCtx = new AudioCtx();
            }
        } catch (e) {}
        return _audioCtx;
    }

    function unlockAudio() {
        // Always check AudioContext state (O(1)) so iOS 'interrupted'/'suspended' recovers on next gesture
        const ctx = ensureAudioContext();
        if (ctx && (ctx.state === 'suspended' || ctx.state === 'interrupted')) {
            try {
                const resumePromise = ctx.resume();
                if (resumePromise && typeof resumePromise.catch === 'function') {
                    resumePromise.catch(() => {});
                }
            } catch (e) {}
        }

        // Wake blocked LiveKit WebRTC playback on iOS WKWebView inside user gesture
        if (_live.status === 'connected' && _live.room && !_live.audioMuted) {
            let hasPausedLiveEl = false;
            _live.audioElements.forEach((el) => {
                if (el && el.paused) hasPausedLiveEl = true;
            });
            const activeRoom = _live.room;
            const needsLiveWake = Boolean(_live.playbackBlocked)
                || activeRoom.canPlaybackAudio === false
                || hasPausedLiveEl;
            if (needsLiveWake) {
                const wakePromises = [];
                if (typeof activeRoom.startAudio === 'function') {
                    try {
                        const sp = activeRoom.startAudio();
                        if (sp && typeof sp.then === 'function') wakePromises.push(sp);
                    } catch (e) {}
                }
                _live.audioElements.forEach((el) => {
                    if (!el || typeof el.play !== 'function') return;
                    if (el.paused || _live.playbackBlocked || activeRoom.canPlaybackAudio === false) {
                        try {
                            el.muted = false;
                            const ep = el.play();
                            if (ep && typeof ep.then === 'function') wakePromises.push(ep);
                        } catch (e) {}
                    }
                });
                if (wakePromises.length > 0) {
                    Promise.all(wakePromises).then(() => {
                        if (_live.room !== activeRoom) return;
                        if (activeRoom.canPlaybackAudio !== false) {
                            const wasBlocked = _live.playbackBlocked;
                            _live.playbackBlocked = false;
                            if (wasBlocked) notifyLiveStateChange();
                        }
                    }).catch(() => {});
                } else if (activeRoom.canPlaybackAudio !== false && _live.playbackBlocked) {
                    _live.playbackBlocked = false;
                    notifyLiveStateChange();
                }
            }
        }

        if (_audioUnlocked) return;
        _audioUnlocked = true;

        // Play 1-sample silent buffer via WebAudio inside user gesture (unlocks iOS WKWebView audio output)
        if (ctx && typeof ctx.createBuffer === 'function' && typeof ctx.createBufferSource === 'function') {
            try {
                const silentBuf = ctx.createBuffer(1, 1, 22050);
                const src = ctx.createBufferSource();
                src.buffer = silentBuf;
                src.connect(ctx.destination);
                src.start(0);
            } catch (e) {}
        }

        // Prime HTMLAudioElement once inside user gesture using a tiny valid silent WAV data-URI
        try {
            if (!_audioEl && typeof Audio === 'function') {
                _audioEl = new Audio();
                _audioEl.playsInline = true;
                _audioEl.setAttribute('playsinline', '');
                _audioEl.preload = 'auto';
            }
            if (_audioEl && !_audioElPrimed && typeof _audioEl.play === 'function') {
                _audioElPrimed = true;
                _audioEl.muted = true;
                _audioEl.src = SILENT_WAV_DATA_URI;
                const playPromise = _audioEl.play();
                const finishPrime = () => {
                    try {
                        if (!_currentSpeakerClipId && _audioEl) {
                            _audioEl.pause();
                            try { _audioEl.currentTime = 0; } catch (e) {}
                        }
                        if (_audioEl) {
                            _audioEl.muted = false;
                        }
                    } catch (e) {}
                };
                if (playPromise && typeof playPromise.then === 'function') {
                    playPromise.then(finishPrime, () => {
                        if (_audioEl) _audioEl.muted = false;
                        _audioElPrimed = false;
                    });
                } else {
                    finishPrime();
                }
            }
        } catch (e) {}
    }

    function bindGlobalAudioUnlock() {
        if (_unlockBound || typeof document === 'undefined') return;
        _unlockBound = true;
        // Keep permanent O(1) listeners to recover iOS 'interrupted' AudioContext after app backgrounding
        const onGestureUnlock = () => {
            unlockAudio();
        };
        document.addEventListener('pointerdown', onGestureUnlock, { capture: true, passive: true });
        document.addEventListener('touchstart', onGestureUnlock, { capture: true, passive: true });
        document.addEventListener('click', onGestureUnlock, { capture: true, passive: true });
    }

    // === PTT DIAGNOSTICS & WAV ENCODER ===

    function formatErrorReason(err) {
        if (!err) return 'Unknown error';
        if (typeof err === 'string') return err;
        return err.stack || (err.name ? `${err.name}: ${err.message || ''}` : (err.message || String(err)));
    }

    function isAutoplayNotAllowedError(err) {
        if (!err) return false;
        const name = String(err.name || '');
        const msg = String(err.message || err || '').toLowerCase();
        return name === 'NotAllowedError'
            || msg.includes('notallowederror')
            || msg.includes('not allowed')
            || msg.includes('user gesture')
            || msg.includes('interact with the document');
    }

    function logVoicePttSendError(stage, err, extra = {}) {
        try {
            window.logClientError?.('Voice PTT Send Failed', formatErrorReason(err), {
                stage,
                ...extra
            });
        } catch (e) {}
    }

    function logVoicePttPlaybackError(reasonOrErr, context = {}) {
        try {
            window.logClientError?.('Voice PTT Playback Failed', formatErrorReason(reasonOrErr), context);
        } catch (e) {}
    }

    function downsampleBoxFilter(chunks, inputSampleRate, targetSampleRate = PTT_TARGET_SAMPLE_RATE) {
        let totalSamples = 0;
        for (let i = 0; i < chunks.length; i++) {
            if (chunks[i] && chunks[i].length) totalSamples += chunks[i].length;
        }
        if (totalSamples <= 0) return new Float32Array(0);

        const merged = new Float32Array(totalSamples);
        let offset = 0;
        for (let i = 0; i < chunks.length; i++) {
            const c = chunks[i];
            if (!c || !c.length) continue;
            merged.set(c, offset);
            offset += c.length;
        }

        const inRate = Number(inputSampleRate) || targetSampleRate;
        if (inRate <= targetSampleRate || Math.abs(inRate - targetSampleRate) < 1) {
            return merged;
        }

        const ratio = inRate / targetSampleRate;
        const outLength = Math.max(1, Math.floor(offset / ratio));
        const out = new Float32Array(outLength);

        for (let i = 0; i < outLength; i++) {
            const start = Math.floor(i * ratio);
            const end = Math.min(offset, Math.floor((i + 1) * ratio));
            if (end <= start) {
                out[i] = merged[Math.min(start, offset - 1)] || 0;
            } else {
                let sum = 0;
                for (let j = start; j < end; j++) {
                    sum += merged[j];
                }
                out[i] = sum / (end - start);
            }
        }
        return out;
    }

    function encodePcmToWav16k(chunks, inputSampleRate, targetSampleRate = PTT_TARGET_SAMPLE_RATE) {
        const samples = downsampleBoxFilter(chunks, inputSampleRate, targetSampleRate);
        const inRate = Number(inputSampleRate) || targetSampleRate;
        const effectiveRate = (inRate > 0 && inRate < targetSampleRate)
            ? Math.round(inRate)
            : targetSampleRate;
        const numSamples = samples.length;
        const dataByteLength = numSamples * 2;
        const buffer = new ArrayBuffer(44 + dataByteLength);
        const view = new DataView(buffer);

        const writeAscii = (pos, str) => {
            for (let i = 0; i < str.length; i++) {
                view.setUint8(pos + i, str.charCodeAt(i));
            }
        };

        writeAscii(0, 'RIFF');
        view.setUint32(4, 36 + dataByteLength, true);
        writeAscii(8, 'WAVE');
        writeAscii(12, 'fmt ');
        view.setUint32(16, 16, true); // PCM subchunk size
        view.setUint16(20, 1, true);  // AudioFormat = 1 (PCM)
        view.setUint16(22, 1, true);  // NumChannels = 1 (mono)
        view.setUint32(24, effectiveRate, true);
        view.setUint32(28, effectiveRate * 2, true); // ByteRate = sampleRate * 1 * 2
        view.setUint16(32, 2, true);  // BlockAlign = 2
        view.setUint16(34, 16, true); // BitsPerSample = 16
        writeAscii(36, 'data');
        view.setUint32(40, dataByteLength, true);

        let writeOffset = 44;
        for (let i = 0; i < numSamples; i++) {
            const clamped = Math.max(-1, Math.min(1, samples[i]));
            const int16 = clamped < 0 ? Math.round(clamped * 0x8000) : Math.round(clamped * 0x7FFF);
            view.setInt16(writeOffset, int16, true);
            writeOffset += 2;
        }

        return new Uint8Array(buffer);
    }

    function canUseWebAudioCapture(ctx) {
        return Boolean(
            ctx
            && typeof ctx.createMediaStreamSource === 'function'
            && typeof ctx.createScriptProcessor === 'function'
            && typeof ctx.createGain === 'function'
        );
    }

    // === PTT RECORDING ===

    function pickBestRecorderMime() {
        if (typeof window.MediaRecorder === 'undefined' || typeof window.MediaRecorder.isTypeSupported !== 'function') {
            return '';
        }
        for (const candidate of MIME_CANDIDATES) {
            try {
                if (window.MediaRecorder.isTypeSupported(candidate)) {
                    return candidate;
                }
            } catch (e) {}
        }
        return '';
    }

    function normalizeBaseMime(rawMime) {
        const base = String(rawMime || '').split(';')[0].trim().toLowerCase();
        if (base === 'audio/wav' || base === 'audio/x-wav' || base === 'audio/wave') {
            return 'audio/wav';
        }
        if (base === 'audio/webm' || base === 'audio/ogg' || base === 'audio/mp4' || base === 'audio/aac') {
            return base;
        }
        return 'audio/webm';
    }

    function mimeToExtension(baseMime) {
        if (baseMime === 'audio/wav') return 'wav';
        if (baseMime === 'audio/ogg') return 'ogg';
        if (baseMime === 'audio/mp4') return 'm4a';
        if (baseMime === 'audio/aac') return 'aac';
        return 'webm';
    }

    function setRingProgress(fraction) {
        if (!_container) return;
        const ring = _container.querySelector('.voice-ptt-ring-fill');
        if (!ring) return;
        const clamped = Math.max(0, Math.min(1, Number(fraction) || 0));
        ring.style.strokeDasharray = `${SVG_RING_CIRCUMFERENCE.toFixed(2)}`;
        ring.style.strokeDashoffset = `${(SVG_RING_CIRCUMFERENCE * (1 - clamped)).toFixed(2)}`;
    }

    function disconnectPttWebAudioNodes() {
        if (_pttProcessor) {
            try { _pttProcessor.onaudioprocess = null; } catch (e) {}
            try { _pttProcessor.disconnect(); } catch (e) {}
            _pttProcessor = null;
        }
        if (_pttAudioSource) {
            try { _pttAudioSource.disconnect(); } catch (e) {}
            _pttAudioSource = null;
        }
        if (_pttSilentGain) {
            try { _pttSilentGain.disconnect(); } catch (e) {}
            _pttSilentGain = null;
        }
        _pttUseWebAudio = false;
    }

    function stopMicTracks() {
        disconnectPttWebAudioNodes();
        if (_pttStream) {
            try {
                _pttStream.getTracks().forEach(track => {
                    try { track.stop(); } catch (e) {}
                });
            } catch (e) {}
            _pttStream = null;
        }
    }

    function cleanupPttRecordingVisuals() {
        if (_pttDelayTimer) {
            clearTimeout(_pttDelayTimer);
            _pttDelayTimer = null;
        }
        if (_pttMaxTimer) {
            clearTimeout(_pttMaxTimer);
            _pttMaxTimer = null;
        }
        if (_pttRafId) {
            cancelAnimationFrame(_pttRafId);
            _pttRafId = null;
        }
        _pttPendingStart = false;
        _pttIsRecording = false;
        setRingProgress(0);
        if (_container) {
            _container.classList.remove('is-recording');
            const voiceIcon = _container.querySelector('.voice-dock-voice-icon');
            const cfg = getRoomVoiceConfig();
            if (voiceIcon && cfg.mode === 'ptt') {
                voiceIcon.className = 'bi bi-mic voice-dock-voice-icon';
            }
        }
    }

    function cancelPttRecording() {
        _pttCancelled = true;
        if (_pttDelayTimer) {
            clearTimeout(_pttDelayTimer);
            _pttDelayTimer = null;
        }
        if (_pttRecorder && _pttRecorder.state !== 'inactive') {
            try { _pttRecorder.stop(); } catch (e) {}
        }
        _pttRecorder = null;
        _pttChunks = [];
        _pttPcmChunks = [];
        stopMicTracks();
        cleanupPttRecordingVisuals();
    }

    function startProgressRingLoop() {
        const tick = () => {
            if (!_pttIsRecording) return;
            const elapsed = Date.now() - _pttRecordStartAt;
            setRingProgress(elapsed / PTT_MAX_DURATION_MS);
            if (elapsed < PTT_MAX_DURATION_MS) {
                _pttRafId = requestAnimationFrame(tick);
            }
        };
        _pttRafId = requestAnimationFrame(tick);
    }

    function applyRecordingStartedVisuals() {
        hidePttHintPopover();
        if (_container) {
            _container.classList.remove('expanded');
            _container.classList.add('is-recording');
            const voiceIcon = _container.querySelector('.voice-dock-voice-icon');
            if (voiceIcon) {
                voiceIcon.className = 'bi bi-mic-fill voice-dock-voice-icon';
            }
        }
        if (window.ThemeManager?.triggerHaptic) {
            window.ThemeManager.triggerHaptic('impact', 'medium');
        }
    }

    function finishWebAudioRecording() {
        const pcmChunks = _pttPcmChunks.slice();
        const sampleRate = _pttSampleRate;
        const wasCancelled = _pttCancelled;
        const holdElapsed = Date.now() - _pttPressStartAt;
        const recordDuration = Math.max(100, Date.now() - _pttRecordStartAt);

        _pttPcmChunks = [];
        stopMicTracks();
        cleanupPttRecordingVisuals();

        if (wasCancelled || holdElapsed < PTT_MIN_SEND_MS || pcmChunks.length === 0) {
            return;
        }

        try {
            const wavBytes = encodePcmToWav16k(pcmChunks, sampleRate, PTT_TARGET_SAMPLE_RATE);
            if (wavBytes.byteLength <= 44) return;
            const blob = new Blob([wavBytes], { type: 'audio/wav' });
            uploadVoiceClip(blob, 'audio/wav', Math.min(recordDuration, PTT_MAX_DURATION_MS));
        } catch (err) {
            logVoicePttSendError('encode_wav', err, { sample_rate: sampleRate, chunks: pcmChunks.length });
            if (typeof window.showToast === 'function') {
                window.showToast('Не удалось обработать запись голоса', 'warning');
            }
        }
    }

    async function beginMediaRecording() {
        if (_pttCancelled || !_pttPendingStart) return;

        const preCtx = ensureAudioContext();
        const hasWebAudio = canUseWebAudioCapture(preCtx);
        const hasMediaRecorder = typeof window.MediaRecorder !== 'undefined';

        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function' || (!hasWebAudio && !hasMediaRecorder)) {
            cancelPttRecording();
            if (typeof window.showToast === 'function') {
                window.showToast('Запись голоса не поддерживается в этом браузере', 'warning');
            }
            return;
        }

        try {
            const gumStartedAt = Date.now();
            const stream = await navigator.mediaDevices.getUserMedia({
                audio: {
                    echoCancellation: true,
                    noiseSuppression: true,
                    autoGainControl: true
                }
            });
            const gumElapsedMs = Date.now() - gumStartedAt;

            if (_pttCancelled || !_pttPendingStart) {
                stream.getTracks().forEach(t => { try { t.stop(); } catch (e) {} });
                if (gumElapsedMs > PTT_PERMISSION_PROMPT_MS && typeof window.showToast === 'function') {
                    window.showToast('Микрофон подключён — удерживайте кнопку для записи', 'info');
                }
                return;
            }

            _pttStream = stream;

            // Primary universal path: WebAudio PCM -> 16 kHz 16-bit mono WAV (works identically on iOS WKWebView & Android)
            const ctx = ensureAudioContext();
            if (canUseWebAudioCapture(ctx)) {
                try {
                    if (ctx.state === 'suspended' || ctx.state === 'interrupted') {
                        await ctx.resume().catch(() => {});
                    }
                    if (_pttCancelled || !_pttPendingStart) {
                        stopMicTracks();
                        return;
                    }

                    const source = ctx.createMediaStreamSource(stream);
                    const processor = ctx.createScriptProcessor(4096, 1, 1);
                    const silentGain = ctx.createGain();
                    silentGain.gain.value = 0;

                    _pttPcmChunks = [];
                    _pttSampleRate = Number(ctx.sampleRate) || 48000;
                    _pttAudioSource = source;
                    _pttProcessor = processor;
                    _pttSilentGain = silentGain;
                    _pttUseWebAudio = true;
                    _pttActiveMime = 'audio/wav';
                    _pttIsRecording = true;
                    _pttRecordStartAt = Date.now();

                    processor.onaudioprocess = (ev) => {
                        if (!_pttIsRecording || _pttCancelled) return;
                        try {
                            const input = ev && ev.inputBuffer ? ev.inputBuffer.getChannelData(0) : null;
                            if (!input || !input.length) return;
                            const copy = new Float32Array(input.length);
                            copy.set(input);
                            _pttPcmChunks.push(copy);
                        } catch (e) {}
                    };

                    source.connect(processor);
                    processor.connect(silentGain);
                    silentGain.connect(ctx.destination);

                    applyRecordingStartedVisuals();
                    startProgressRingLoop();

                    _pttMaxTimer = setTimeout(() => {
                        if (_pttIsRecording && _pttUseWebAudio) {
                            finishWebAudioRecording();
                        }
                    }, PTT_MAX_DURATION_MS);
                    return;
                } catch (webAudioErr) {
                    disconnectPttWebAudioNodes();
                    _pttPcmChunks = [];
                    if (!hasMediaRecorder) {
                        throw webAudioErr;
                    }
                }
            }

            // Fallback path: MediaRecorder (prefers audio/mp4 over webm)
            _pttChunks = [];
            const chosenMime = pickBestRecorderMime();
            const recOptions = { audioBitsPerSecond: 24000 };
            if (chosenMime) recOptions.mimeType = chosenMime;

            let recorder;
            try {
                recorder = new window.MediaRecorder(stream, recOptions);
            } catch (err) {
                recorder = new window.MediaRecorder(stream);
            }

            _pttRecorder = recorder;
            _pttActiveMime = normalizeBaseMime(recorder.mimeType || chosenMime || 'audio/webm');
            _pttIsRecording = true;
            _pttRecordStartAt = Date.now();

            applyRecordingStartedVisuals();

            recorder.ondataavailable = (ev) => {
                if (ev && ev.data && ev.data.size > 0) {
                    _pttChunks.push(ev.data);
                }
            };

            recorder.onstop = () => {
                const chunks = _pttChunks.slice();
                const wasCancelled = _pttCancelled;
                const holdElapsed = Date.now() - _pttPressStartAt;
                const recordDuration = Math.max(100, Date.now() - _pttRecordStartAt);
                const mime = normalizeBaseMime((chunks[0] && chunks[0].type) || _pttActiveMime);

                _pttChunks = [];
                _pttRecorder = null;
                stopMicTracks();
                cleanupPttRecordingVisuals();

                if (wasCancelled || holdElapsed < PTT_MIN_SEND_MS || chunks.length === 0) {
                    return;
                }

                const blob = new Blob(chunks, { type: mime });
                if (blob.size < 16) return;
                uploadVoiceClip(blob, mime, Math.min(recordDuration, PTT_MAX_DURATION_MS));
            };

            recorder.onerror = (ev) => {
                logVoicePttSendError('media_recorder_error', ev?.error || 'MediaRecorder error', { mime: _pttActiveMime });
                cancelPttRecording();
            };

            recorder.start(200);
            startProgressRingLoop();

            _pttMaxTimer = setTimeout(() => {
                if (_pttIsRecording && _pttRecorder && _pttRecorder.state !== 'inactive') {
                    try { _pttRecorder.stop(); } catch (e) {}
                }
            }, PTT_MAX_DURATION_MS);
        } catch (err) {
            cancelPttRecording();
            const denied = err && (err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError');
            if (!denied) {
                logVoicePttSendError('record_start', err, { err_name: err?.name || '' });
            }
            if (typeof window.showToast === 'function') {
                window.showToast(
                    denied ? 'Разрешите доступ к микрофону для рации' : 'Не удалось включить микрофон',
                    'warning'
                );
            }
        }
    }

    async function uploadVoiceClip(blob, mime, durationMs) {
        if (blob.size > PTT_MAX_BYTES) {
            logVoicePttSendError('client_size_limit', `Clip exceeds 384 KB (${blob.size} bytes)`, {
                mime,
                size: blob.size,
                duration_ms: Math.round(durationMs)
            });
            if (typeof window.showToast === 'function') {
                window.showToast('Реплика слишком тяжёлая (макс. 384 КБ)', 'warning');
            }
            return;
        }
        if (typeof window.apiRequest !== 'function') return;

        const formData = new FormData();
        formData.append('action', 'send_voice_clip');
        formData.append('mime', mime);
        formData.append('duration_ms', String(Math.round(durationMs)));
        formData.append('clip', blob, `ptt.${mimeToExtension(mime)}`);

        try {
            const res = await window.apiRequest(formData, { timeoutMs: 12000 });
            if (res && res.status === 'ok') {
                if (window.ThemeManager?.triggerHaptic) {
                    window.ThemeManager.triggerHaptic('notification', 'success');
                }
            } else {
                const msg = String(res?.message || '');
                const isRateLimit = msg.includes('Слишком часто');
                if (!isRateLimit) {
                    logVoicePttSendError('upload_rejected', msg || 'Unknown server error', {
                        mime,
                        size: blob.size,
                        duration_ms: Math.round(durationMs)
                    });
                }
                if (msg && typeof window.showToast === 'function') {
                    window.showToast(msg, 'warning');
                }
            }
        } catch (e) {
            logVoicePttSendError('upload_network', e, {
                mime,
                size: blob.size,
                duration_ms: Math.round(durationMs)
            });
            if (typeof window.showToast === 'function') {
                window.showToast('Не удалось отправить реплику', 'warning');
            }
        }
    }

    function finishPttPress() {
        const holdElapsed = Date.now() - _pttPressStartAt;
        if (_pttDelayTimer) {
            clearTimeout(_pttDelayTimer);
            _pttDelayTimer = null;
        }

        if (holdElapsed < PTT_MIN_SEND_MS) {
            cancelPttRecording();
            showPttHintPopover();
            return;
        }

        _pttPendingStart = false;
        if (_pttUseWebAudio && _pttIsRecording) {
            finishWebAudioRecording();
        } else if (_pttRecorder && _pttRecorder.state !== 'inactive') {
            try {
                _pttRecorder.stop();
            } catch (e) {
                cancelPttRecording();
            }
        } else {
            cancelPttRecording();
        }
    }

    // === INCOMING PLAYBACK QUEUE & TOP SPEAKER TOAST ===

    function resolvePlayerForVoice(userId) {
        const uid = String(userId || '');
        const list = (Array.isArray(window.currentGamePlayers) && window.currentGamePlayers.length > 0)
            ? window.currentGamePlayers
            : (Array.isArray(window.currentRoomPlayers) ? window.currentRoomPlayers : []);
        const found = list.find(p => String(p?.id) === uid) || null;
        if (found) return found;
        return { id: userId, first_name: 'Игрок' };
    }

    function ensureSpeakerToast() {
        if (_speakerToastEl && document.body.contains(_speakerToastEl)) {
            return _speakerToastEl;
        }
        const hostRoot = document.querySelector('.device-wrapper') || document.body;
        if (!hostRoot) return null;

        const toast = document.createElement('div');
        toast.id = 'voice-speaker-toast';
        toast.className = 'voice-speaker-toast';
        toast.setAttribute('role', 'status');
        toast.setAttribute('aria-live', 'polite');
        toast.innerHTML = `
            <div class="voice-speaker-avatar"></div>
            <div class="voice-speaker-meta">
                <span class="voice-speaker-name"></span>
            </div>
            <div class="voice-speaker-eq" aria-hidden="true">
                <span></span><span></span><span></span>
            </div>
            <button type="button" class="btn-unstyled voice-speaker-mute-btn" aria-label="Выключить звук рации" title="Выключить звук">
                <i class="bi bi-volume-mute" aria-hidden="true"></i>
            </button>
        `;

        const muteBtn = toast.querySelector('.voice-speaker-mute-btn');
        if (muteBtn) {
            muteBtn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                if (getRoomVoiceConfig().mode === 'live' && _live.status === 'connected') {
                    setLiveAudioMuted(true);
                } else {
                    setVoiceMuted(true);
                }
            });
        }

        hostRoot.appendChild(toast);
        _speakerToastEl = toast;
        return toast;
    }

    function escapeText(value) {
        if (typeof window.safeHTML === 'function') return window.safeHTML(value);
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function showSpeakerToast(playerOrList, options = {}) {
        const toast = ensureSpeakerToast();
        if (!toast) return;

        const players = Array.isArray(playerOrList)
            ? playerOrList.filter(Boolean)
            : (playerOrList ? [playerOrList] : []);
        if (players.length === 0) {
            hideSpeakerToast();
            return;
        }

        toast.classList.toggle('is-live-mode', Boolean(options.live));

        const primary = players[0];
        const names = players.map(p => String(p?._liveName || p?.custom_name || p?.first_name || 'Игрок').trim() || 'Игрок');
        let label = names[0];
        if (names.length === 2) {
            label = `${names[0]}, ${names[1]}`;
        } else if (names.length > 2) {
            label = `${names[0]} +${names.length - 1}`;
        }

        const avatarSlot = toast.querySelector('.voice-speaker-avatar');
        const nameSlot = toast.querySelector('.voice-speaker-name');

        if (nameSlot) nameSlot.textContent = label;
        if (avatarSlot) {
            if (typeof window.renderAvatar === 'function') {
                avatarSlot.innerHTML = window.renderAvatar(primary, 'sm', false, true);
            } else if (primary?.photo_url && /^https?:\/\//i.test(String(primary.photo_url))) {
                avatarSlot.innerHTML = `<img src="${escapeText(primary.photo_url)}" alt="" onerror="this.remove();">`;
            } else {
                avatarSlot.innerHTML = `<span class="voice-speaker-initial">${escapeText(names[0].charAt(0).toUpperCase())}</span>`;
            }
        }

        toast.classList.add('is-visible');
        if (_container) {
            _container.classList.add('is-speaking');
        }
    }

    function hideSpeakerToast() {
        if (_speakerToastEl) {
            _speakerToastEl.classList.remove('is-visible', 'is-live-mode');
        }
        if (_container) {
            _container.classList.remove('is-speaking');
        }
    }

    function stopActiveBufferSource() {
        if (_activeBufferSource) {
            try { _activeBufferSource.onended = null; } catch (e) {}
            try { _activeBufferSource.stop(0); } catch (e) {}
            try { _activeBufferSource.disconnect(); } catch (e) {}
            _activeBufferSource = null;
        }
    }

    function stopCurrentPlaybackAndClearQueue() {
        _playbackQueue.length = 0;
        _currentSpeakerClipId = null;
        if (_activePlaybackAbort) {
            try { _activePlaybackAbort.abort(); } catch (e) {}
            _activePlaybackAbort = null;
        }
        stopActiveBufferSource();
        if (_audioEl) {
            try {
                _audioEl.pause();
                _audioEl.removeAttribute('src');
                _audioEl.load();
            } catch (e) {}
        }
        if (_activeObjectUrl) {
            try { URL.revokeObjectURL(_activeObjectUrl); } catch (e) {}
            _activeObjectUrl = null;
        }
        _isPlayingQueue = false;
        hideSpeakerToast();
    }

    function decodeAudioDataCompat(ctx, arrayBuffer) {
        return new Promise((resolve, reject) => {
            let settled = false;
            const onSuccess = (decoded) => {
                if (settled) return;
                settled = true;
                resolve(decoded);
            };
            const onFailure = (err) => {
                if (settled) return;
                settled = true;
                reject(err || new Error('decodeAudioData failed'));
            };
            try {
                const res = ctx.decodeAudioData(arrayBuffer, onSuccess, onFailure);
                if (res && typeof res.then === 'function') {
                    res.then(onSuccess, onFailure);
                }
            } catch (err) {
                onFailure(err);
            }
        });
    }

    async function fetchClipBlob(clipId, signal) {
        const apiUrl = window.API_URL || ((window.APP_BASE_PATH || '/') + 'server/api.php');
        const fd = new FormData();
        fd.append('action', 'get_voice_clip');
        fd.append('clip_id', clipId);
        const token = window.APIManager?.getAuthToken?.() || localStorage.getItem('pg_token') || '';
        if (token) fd.append('token', token);

        const resp = await fetch(apiUrl, { method: 'POST', body: fd, signal });
        const ct = String(resp.headers && typeof resp.headers.get === 'function' ? (resp.headers.get('Content-Type') || '') : '').toLowerCase();
        if (!resp.ok) {
            return { ok: false, stage: 'fetch_http', reason: `HTTP ${resp.status}`, status: resp.status, contentType: ct };
        }
        if (!ct.startsWith('audio/')) {
            return { ok: false, stage: 'fetch_content_type', reason: `Unexpected Content-Type: ${ct || 'empty'}`, status: resp.status, contentType: ct };
        }
        const blob = await resp.blob();
        return { ok: true, blob, mime: ct.split(';')[0].trim() };
    }

    async function playClipViaWebAudio(blob, item) {
        const ctx = ensureAudioContext();
        if (!ctx || typeof ctx.decodeAudioData !== 'function' || typeof ctx.createBufferSource !== 'function' || typeof blob.arrayBuffer !== 'function') {
            throw new Error('WebAudio decodeAudioData unavailable');
        }

        if (ctx.state === 'suspended' || ctx.state === 'interrupted') {
            await ctx.resume();
        }
        if (ctx.state === 'suspended' || ctx.state === 'interrupted') {
            const blockedErr = new Error('AudioContext remained suspended');
            blockedErr.name = 'NotAllowedError';
            throw blockedErr;
        }

        const rawBuf = await blob.arrayBuffer();
        const audioBuffer = await decodeAudioDataCompat(ctx, rawBuf.slice(0));

        if (isVoiceMuted() || _currentSpeakerClipId !== item.clipId) {
            return;
        }

        const source = ctx.createBufferSource();
        source.buffer = audioBuffer;
        source.connect(ctx.destination);
        _activeBufferSource = source;

        const durationMs = audioBuffer && Number.isFinite(audioBuffer.duration) && audioBuffer.duration > 0
            ? Math.ceil(audioBuffer.duration * 1000)
            : Number(item.durationMs || 4000);
        const maxWait = Math.min(12000, Math.max(2500, durationMs + 2500));

        await new Promise((resolve) => {
            let done = false;
            const finish = () => {
                if (done) return;
                done = true;
                clearTimeout(fallbackTimer);
                if (_activeBufferSource === source) {
                    stopActiveBufferSource();
                }
                resolve();
            };

            const fallbackTimer = setTimeout(finish, maxWait);
            source.onended = finish;

            try {
                showSpeakerToast(item.player);
                source.start(0);
            } catch (startErr) {
                clearTimeout(fallbackTimer);
                if (_activeBufferSource === source) {
                    stopActiveBufferSource();
                }
                done = true;
                throw startErr;
            }
        });
    }

    async function playClipViaAudioElement(blob, item) {
        if (typeof URL === 'undefined' || typeof URL.createObjectURL !== 'function' || typeof Audio !== 'function') {
            throw new Error('HTMLAudioElement unavailable');
        }

        const objectUrl = URL.createObjectURL(blob);
        _activeObjectUrl = objectUrl;

        try {
            if (!_audioEl) {
                _audioEl = new Audio();
                _audioEl.playsInline = true;
                _audioEl.setAttribute('playsinline', '');
            }
            _audioEl.muted = false;

            await new Promise((resolve, reject) => {
                let done = false;
                let toastShown = false;
                const showToastOnce = () => {
                    if (toastShown || isVoiceMuted() || _currentSpeakerClipId !== item.clipId) return;
                    toastShown = true;
                    showSpeakerToast(item.player);
                };
                const cleanupListeners = () => {
                    if (!_audioEl) return;
                    _audioEl.onended = null;
                    _audioEl.onerror = null;
                    _audioEl.onplaying = null;
                };
                const finishOk = () => {
                    if (done) return;
                    done = true;
                    clearTimeout(fallbackTimer);
                    cleanupListeners();
                    resolve();
                };
                const finishErr = (err) => {
                    if (done) return;
                    done = true;
                    clearTimeout(fallbackTimer);
                    cleanupListeners();
                    reject(err || new Error('HTMLAudioElement playback failed'));
                };

                const maxWait = Math.min(12000, Math.max(2500, Number(item.durationMs || 4000) + 2500));
                const fallbackTimer = setTimeout(finishOk, maxWait);

                _audioEl.onplaying = showToastOnce;
                _audioEl.onended = finishOk;
                _audioEl.onerror = () => finishErr(new Error('HTMLAudioElement onerror'));
                _audioEl.src = objectUrl;

                const playPromise = _audioEl.play();
                if (playPromise && typeof playPromise.then === 'function') {
                    playPromise.then(showToastOnce, finishErr);
                } else {
                    showToastOnce();
                }
            });
        } finally {
            try { URL.revokeObjectURL(objectUrl); } catch (e) {}
            if (_activeObjectUrl === objectUrl) _activeObjectUrl = null;
        }
    }

    async function playSingleClip(item) {
        if (isVoiceMuted()) return;
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        _activePlaybackAbort = controller;
        _currentSpeakerClipId = item.clipId;

        try {
            const fetched = await fetchClipBlob(item.clipId, controller ? controller.signal : undefined);
            if (isVoiceMuted() || _currentSpeakerClipId !== item.clipId) {
                return;
            }
            if (!fetched || !fetched.ok || !fetched.blob) {
                logVoicePttPlaybackError(fetched?.reason || 'Empty clip blob', {
                    clip_id: item.clipId,
                    mime: fetched?.contentType || item.mime,
                    stage: fetched?.stage || 'fetch_failed'
                });
                return;
            }

            const clipMime = fetched.mime || item.mime;
            let webAudioErr = null;
            try {
                await playClipViaWebAudio(fetched.blob, item);
                return;
            } catch (err) {
                webAudioErr = err;
            }

            if (isVoiceMuted() || _currentSpeakerClipId !== item.clipId) {
                return;
            }

            try {
                await playClipViaAudioElement(fetched.blob, item);
                return;
            } catch (audioElErr) {
                const blocked = isAutoplayNotAllowedError(audioElErr) || isAutoplayNotAllowedError(webAudioErr);
                if (blocked && typeof window.showToast === 'function') {
                    window.showToast('Коснитесь экрана, чтобы включить звук рации', 'info');
                }
                const combinedReason = `WebAudio: ${formatErrorReason(webAudioErr)} | AudioEl: ${formatErrorReason(audioElErr)}`;
                logVoicePttPlaybackError(combinedReason, {
                    clip_id: item.clipId,
                    mime: clipMime,
                    stage: blocked ? 'autoplay_blocked' : 'playback_failed'
                });
            }
        } catch (e) {
            if (e && e.name === 'AbortError') return;
            if (isVoiceMuted() || _currentSpeakerClipId !== item.clipId) return;
            logVoicePttPlaybackError(e, {
                clip_id: item.clipId,
                mime: item.mime,
                stage: 'fetch_exception'
            });
        } finally {
            _activePlaybackAbort = null;
        }
    }

    async function drainPlaybackQueue() {
        if (_isPlayingQueue) return;
        _isPlayingQueue = true;
        try {
            while (_playbackQueue.length > 0 && !isVoiceMuted()) {
                const next = _playbackQueue.shift();
                if (!next) continue;
                await playSingleClip(next);
            }
        } finally {
            _isPlayingQueue = false;
            _currentSpeakerClipId = null;
            hideSpeakerToast();
        }
    }

    function isGameScreenActive() {
        const screen = document.getElementById('screen-game');
        if (!screen) return false;
        if (screen.classList.contains('active-screen') || screen.classList.contains('active')) {
            return true;
        }
        if (typeof window.getComputedStyle === 'function') {
            try {
                const cs = window.getComputedStyle(screen);
                if (cs && cs.display && cs.display !== 'none') return true;
            } catch (e) {}
        }
        return false;
    }

    function handleVoiceEvent(ev, payload) {
        if (!ev || !payload) return;
        const clipId = String(payload.clip_id || '').trim();
        if (!clipId) return;

        // Ignore own voice clips
        if (window.globalUser && String(ev.user_id) === String(window.globalUser.id)) {
            return;
        }

        // Deduplicate by clip_id
        if (_seenClipIds.has(clipId)) return;
        _seenClipIds.set(clipId, Date.now());
        if (_seenClipIds.size > 100) {
            const now = Date.now();
            for (const [k, ts] of _seenClipIds.entries()) {
                if (now - ts > 60000) _seenClipIds.delete(k);
            }
        }

        // Respect mute and solo / off state
        if (isVoiceMuted()) return;
        const cfg = getRoomVoiceConfig();
        if (cfg.mode !== 'ptt') return;

        if (!isGameScreenActive()) return;

        const player = resolvePlayerForVoice(ev.user_id);
        _playbackQueue.push({
            clipId,
            userId: ev.user_id,
            mime: String(payload.mime || 'audio/webm'),
            durationMs: Number(payload.duration_ms || 3000),
            player
        });
        drainPlaybackQueue();
    }

    // === POINTER EVENTS: 2D DRAG, EDGE MAGNET, PARK & TAB DRAG ===

    function bindCapsuleInteractions(container) {
        const capsule = container.querySelector('.voice-dock-capsule');
        const emojiBtn = container.querySelector('.voice-dock-btn--emoji');
        const gripEl = container.querySelector('.voice-dock-grip');
        const voiceBtn = container.querySelector('.voice-dock-btn--voice');
        const tabBtn = container.querySelector('.voice-dock-tab');

        let dragState = null;

        function startCapsulePointer(source, e) {
            if (e.button !== undefined && e.button !== 0) return;
            unlockAudio();
            e.stopPropagation();

            const rect = container.getBoundingClientRect();
            const { vw, vh } = getViewportMetrics();
            const startLeft = rect.left || (vw - rect.width - 12);
            const startBottom = Math.max(0, vh - rect.bottom);

            dragState = {
                pointerId: e.pointerId,
                source,
                startX: e.clientX,
                startY: e.clientY,
                lastX: e.clientX,
                lastT: Date.now(),
                vx: 0,
                startLeft,
                startBottom,
                width: rect.width || 108,
                height: rect.height || 42,
                moved: false,
                dragging: false,
                willPark: false,
                longPressFired: false,
                targetEl: e.currentTarget
            };

            try {
                if (e.currentTarget && typeof e.currentTarget.setPointerCapture === 'function') {
                    e.currentTarget.setPointerCapture(e.pointerId);
                }
            } catch (err) {}

            const modeNow = getRoomVoiceConfig().mode;
            if (source === 'voice' && modeNow === 'ptt') {
                _pttCancelled = false;
                _pttPendingStart = true;
                _pttPressStartAt = Date.now();
                _pttDelayTimer = setTimeout(() => {
                    _pttDelayTimer = null;
                    if (!dragState || dragState.dragging || _pttCancelled) return;
                    beginMediaRecording();
                }, PTT_HOLD_DELAY_MS);
            } else if (source === 'voice' && modeNow === 'live' && _live.status !== 'disconnected') {
                if (_liveLongPressTimer) {
                    clearTimeout(_liveLongPressTimer);
                    _liveLongPressTimer = null;
                }
                const currentDrag = dragState;
                _liveLongPressTimer = setTimeout(() => {
                    _liveLongPressTimer = null;
                    if (!dragState || dragState !== currentDrag || dragState.dragging) return;
                    dragState.longPressFired = true;
                    showLivePopover();
                    if (window.ThemeManager?.triggerHaptic) {
                        window.ThemeManager.triggerHaptic('impact', 'medium');
                    }
                }, LIVE_LONG_PRESS_MS);
            }
        }

        function moveCapsulePointer(e) {
            if (!dragState || dragState.pointerId !== e.pointerId) return;

            const dx = e.clientX - dragState.startX;
            const dy = e.clientY - dragState.startY;
            const dist = Math.hypot(dx, dy);

            // Once PTT recording actively started after 160ms, lock out drag so slight finger wobble doesn't cancel speech
            if (_pttIsRecording) return;

            if (!dragState.dragging && dist > DRAG_THRESHOLD_PX) {
                if (_pttPendingStart) {
                    cancelPttRecording();
                }
                if (_liveLongPressTimer) {
                    clearTimeout(_liveLongPressTimer);
                    _liveLongPressTimer = null;
                }
                dragState.dragging = true;
                dragState.moved = true;
                container.classList.add('dragging');
                container.classList.remove('expanded');
                hidePttHintPopover();
                hideLivePopover();
            }

            if (!dragState.dragging) return;

            e.preventDefault();
            const now = Date.now();
            const dt = Math.max(1, now - dragState.lastT);
            dragState.vx = (e.clientX - dragState.lastX) / dt;
            dragState.lastX = e.clientX;
            dragState.lastT = now;

            const { vw } = getViewportMetrics();
            const rawLeft = dragState.startLeft + dx;
            const minLeft = -Math.round(dragState.width * 0.55);
            const maxLeft = vw - Math.round(dragState.width * 0.45);
            const clampedLeft = Math.max(minLeft, Math.min(maxLeft, rawLeft));
            const clampedBottom = clampBottom(dragState.startBottom - dy);

            container.style.left = `${Math.round(clampedLeft)}px`;
            container.style.right = 'auto';
            container.style.bottom = `${clampedBottom}px`;

            const pushedLeft = clampedLeft < -PARK_PUSH_PX;
            const pushedRight = (clampedLeft + dragState.width) > (vw + PARK_PUSH_PX);
            const flickLeft = dragState.vx < -0.5 && clampedLeft < 24;
            const flickRight = dragState.vx > 0.5 && (clampedLeft + dragState.width) > (vw - 24);
            dragState.willPark = pushedLeft || pushedRight || flickLeft || flickRight;
            container.classList.toggle('is-park-preview', dragState.willPark);
        }

        function endCapsulePointer(e, { cancelled = false } = {}) {
            if (!dragState || dragState.pointerId !== e.pointerId) return;
            const st = dragState;
            dragState = null;

            if (_liveLongPressTimer) {
                clearTimeout(_liveLongPressTimer);
                _liveLongPressTimer = null;
            }

            try {
                if (st.targetEl && typeof st.targetEl.releasePointerCapture === 'function') {
                    st.targetEl.releasePointerCapture(e.pointerId);
                }
            } catch (err) {}

            container.classList.remove('dragging', 'is-park-preview');

            if (cancelled && !st.dragging) {
                return;
            }

            if (st.dragging) {
                const { vw } = getViewportMetrics();
                const rect = container.getBoundingClientRect();
                const centerX = rect.left + rect.width / 2;
                const nextSide = centerX < (vw / 2) ? 'left' : 'right';
                const currentBottom = parseInt(container.style.bottom, 10);

                _pos.side = nextSide;
                _pos.bottom = clampBottom(Number.isFinite(currentBottom) ? currentBottom : st.startBottom);
                _pos.parked = Boolean(st.willPark);
                savePersistedPos();
                applyDockPosition(container);
                if (_pos.parked && window.ThemeManager?.triggerHaptic) {
                    window.ThemeManager.triggerHaptic('impact', 'light');
                }
                return;
            }

            // Not dragged -> handle tap / hold release
            if (st.source === 'voice') {
                const cfg = getRoomVoiceConfig();
                if (cfg.mode === 'ptt') {
                    finishPttPress();
                } else if (cfg.mode === 'live') {
                    if (st.longPressFired) {
                        return;
                    }
                    if (container.classList.contains('live-popover-open')) {
                        hideLivePopover();
                        return;
                    }
                    if (_live.status === 'disconnected') {
                        connectLive();
                    } else if (_live.status === 'connected') {
                        toggleLiveMic();
                    } else {
                        showLivePopover();
                    }
                } else if (cfg.mode === 'tg' && cfg.callUrl) {
                    if (typeof window.openTelegramVoiceCall === 'function') {
                        window.openTelegramVoiceCall(cfg.callUrl);
                    } else {
                        const tg = window.Telegram?.WebApp;
                        if (tg && tg.__PGB_MOCK !== true && typeof tg.openTelegramLink === 'function') {
                            tg.openTelegramLink(cfg.callUrl);
                        } else {
                            window.open(cfg.callUrl, '_blank', 'noopener,noreferrer');
                        }
                    }
                }
                return;
            }

            if (st.source === 'emoji') {
                hidePttHintPopover();
                hideLivePopover();
                updatePopoverPlacement(container);
                container.classList.toggle('expanded');
                return;
            }

            if (st.source === 'grip') {
                const now = Date.now();
                if (now - _lastGripTapAt <= DOUBLE_TAP_MS) {
                    _lastGripTapAt = 0;
                    const rect = container.getBoundingClientRect();
                    const { vh } = getViewportMetrics();
                    if (_pos.bottom === null) {
                        _pos.bottom = clampBottom(vh - rect.bottom);
                    }
                    _pos.parked = true;
                    savePersistedPos();
                    applyDockPosition(container);
                    if (window.ThemeManager?.triggerHaptic) {
                        window.ThemeManager.triggerHaptic('impact', 'light');
                    }
                } else {
                    _lastGripTapAt = now;
                }
            }
        }

        [
            [emojiBtn, 'emoji'],
            [gripEl, 'grip'],
            [voiceBtn, 'voice']
        ].forEach(([el, source]) => {
            if (!el) return;
            el.addEventListener('pointerdown', (e) => startCapsulePointer(source, e));
            el.addEventListener('pointermove', moveCapsulePointer);
            el.addEventListener('pointerup', endCapsulePointer);
            el.addEventListener('pointercancel', (e) => {
                if (_pttIsRecording || _pttPendingStart) cancelPttRecording();
                endCapsulePointer(e, { cancelled: true });
            });
            el.addEventListener('contextmenu', (e) => e.preventDefault());
        });

        // Keyboard accessibility for emoji trigger / grip / voice
        if (gripEl) {
            gripEl.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    _pos.parked = true;
                    savePersistedPos();
                    applyDockPosition(container);
                }
            });
        }

        // Parked edge tab (24x46px): vertical drag along edge OR tap / pull inward (>26px) to restore
        let tabState = null;
        if (tabBtn) {
            tabBtn.addEventListener('pointerdown', (e) => {
                if (e.button !== undefined && e.button !== 0) return;
                unlockAudio();
                e.stopPropagation();

                const rect = container.getBoundingClientRect();
                const { vh } = getViewportMetrics();
                const startBottom = Math.max(0, vh - rect.bottom);

                tabState = {
                    pointerId: e.pointerId,
                    startX: e.clientX,
                    startY: e.clientY,
                    startBottom,
                    draggingY: false,
                    unparkedByPull: false
                };

                try {
                    if (typeof tabBtn.setPointerCapture === 'function') {
                        tabBtn.setPointerCapture(e.pointerId);
                    }
                } catch (err) {}
            });

            tabBtn.addEventListener('pointermove', (e) => {
                if (!tabState || tabState.pointerId !== e.pointerId) return;

                const dx = e.clientX - tabState.startX;
                const dy = e.clientY - tabState.startY;
                const side = _pos.side === 'left' ? 'left' : 'right';
                const pullIn = side === 'left' ? dx : -dx;

                if (!tabState.draggingY && pullIn > UNPARK_PULL_PX && Math.abs(pullIn) > Math.abs(dy)) {
                    tabState.unparkedByPull = true;
                    _pos.parked = false;
                    _pos.bottom = clampBottom(tabState.startBottom);
                    savePersistedPos();
                    applyDockPosition(container);
                    if (window.ThemeManager?.triggerHaptic) {
                        window.ThemeManager.triggerHaptic('impact', 'light');
                    }
                    return;
                }

                if (!tabState.unparkedByPull && Math.abs(dy) > DRAG_THRESHOLD_PX) {
                    tabState.draggingY = true;
                    container.classList.add('dragging');
                    e.preventDefault();
                    const nextBottom = clampBottom(tabState.startBottom - dy);
                    _pos.bottom = nextBottom;
                    container.style.bottom = `${nextBottom}px`;
                }
            });

            const finishTab = (e) => {
                if (!tabState || tabState.pointerId !== e.pointerId) return;
                const st = tabState;
                tabState = null;

                try {
                    if (typeof tabBtn.releasePointerCapture === 'function') {
                        tabBtn.releasePointerCapture(e.pointerId);
                    }
                } catch (err) {}

                container.classList.remove('dragging');

                if (st.unparkedByPull) {
                    return;
                }

                if (st.draggingY) {
                    savePersistedPos();
                    return;
                }

                // Clean tap on tab -> restore capsule at exact current height
                _pos.parked = false;
                if (_pos.bottom === null) {
                    _pos.bottom = clampBottom(st.startBottom);
                }
                savePersistedPos();
                applyDockPosition(container);
                if (window.ThemeManager?.triggerHaptic) {
                    window.ThemeManager.triggerHaptic('impact', 'light');
                }
            };

            tabBtn.addEventListener('pointerup', finishTab);
            tabBtn.addEventListener('pointercancel', finishTab);
            tabBtn.addEventListener('contextmenu', (e) => e.preventDefault());
        }

        // Prevent capsule click from bubbling to document outside-click closer
        if (capsule) {
            capsule.addEventListener('click', (e) => e.stopPropagation());
        }
    }

    // === DOM BUILD & SYNC ===

    function buildDockContainer() {
        const container = document.createElement('div');
        container.id = 'reaction-container';
        container.className = 'reaction-floating-wrapper voice-dock-root';

        // Desktop hover grace delay for expanded emoji palette
        let hoverTimeout = null;
        container.addEventListener('mouseenter', () => {
            if (window.matchMedia && window.matchMedia('(hover: hover)').matches) {
                if (hoverTimeout) clearTimeout(hoverTimeout);
            }
        });
        container.addEventListener('mouseleave', () => {
            if (window.matchMedia && window.matchMedia('(hover: hover)').matches && container.classList.contains('expanded')) {
                hoverTimeout = setTimeout(() => {
                    container.classList.remove('expanded');
                }, 250);
            }
        });

        // 1. Reaction Emoji Palette (emojis live ONLY inside this dropdown)
        const palette = document.createElement('div');
        palette.className = 'reaction-palette';

        const emojisRow = document.createElement('div');
        emojisRow.className = 'reaction-palette-emojis';

        PALETTE_EMOJIS.forEach(emoji => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'reaction-palette-btn';

            let pressTimer = null;
            let pressInterval = null;
            let isHolding = false;
            let isPressed = false;

            const startPress = (ev) => {
                ev.preventDefault();
                ev.stopPropagation();
                isHolding = false;
                isPressed = true;

                pressTimer = setTimeout(() => {
                    isHolding = true;
                    pressInterval = setInterval(() => {
                        if (window.GameManager?.triggerReaction) {
                            window.GameManager.triggerReaction(emoji);
                        }
                        btn.style.transform = `scale(${1.16 + Math.random() * 0.08})`;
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
                    if (window.GameManager?.triggerReaction) {
                        window.GameManager.triggerReaction(emoji);
                    }
                    container.classList.remove('expanded');
                }
            };

            btn.addEventListener('mousedown', startPress);
            btn.addEventListener('touchstart', startPress, { passive: false });
            btn.addEventListener('mouseup', endPress);
            btn.addEventListener('touchend', endPress, { passive: false });
            btn.addEventListener('mouseleave', endPress);

            btn.innerText = emoji;
            emojisRow.appendChild(btn);
        });
        palette.appendChild(emojisRow);

        const hideActionBtn = document.createElement('button');
        hideActionBtn.type = 'button';
        hideActionBtn.className = 'reaction-hide-action-btn';
        hideActionBtn.innerHTML = '<i class="bi bi-eye-slash" aria-hidden="true"></i> <span>Скрыть реакции</span>';
        hideActionBtn.setAttribute('aria-label', 'Скрыть реакции');
        hideActionBtn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            container.classList.remove('expanded');
            if (typeof window.setReactionsEnabled === 'function') {
                window.setReactionsEnabled(false);
            }
            if (typeof window.updateReactionToolbarVisibility === 'function') {
                window.updateReactionToolbarVisibility();
            }
            if (typeof window.showToast === 'function') {
                window.showToast('Реакции скрыты. Вернуть их можно в настройках', 'info');
            }
        });
        palette.appendChild(hideActionBtn);

        // 2. Short-tap PTT hint + personal audio mute toggle popover
        const pttPopover = document.createElement('div');
        pttPopover.className = 'voice-ptt-hint-popover';
        pttPopover.setAttribute('role', 'dialog');
        pttPopover.setAttribute('aria-label', 'Подсказка рации');
        pttPopover.innerHTML = `
            <div class="voice-ptt-hint-text">Удерживай для реплики</div>
            <button type="button" class="btn-unstyled voice-ptt-mute-toggle" aria-pressed="false">
                <i class="bi bi-volume-up" aria-hidden="true"></i>
                <span>Звук вкл</span>
            </button>
        `;
        pttPopover.addEventListener('click', (e) => e.stopPropagation());
        const muteToggleBtn = pttPopover.querySelector('.voice-ptt-mute-toggle');
        if (muteToggleBtn) {
            muteToggleBtn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                setVoiceMuted(!isVoiceMuted());
                showPttHintPopover();
            });
        }

        // 2b. Live Audio (Voice Wave 2) compact control popover (mute output / leave room)
        const livePopover = document.createElement('div');
        livePopover.className = 'voice-live-popover';
        livePopover.setAttribute('role', 'dialog');
        livePopover.setAttribute('aria-label', 'Управление эфиром');
        livePopover.innerHTML = `
            <div class="voice-live-popover-head">
                <span class="voice-live-popover-dot" aria-hidden="true"></span>
                <span class="voice-live-popover-status">В эфире</span>
            </div>
            <button type="button" class="btn-unstyled voice-live-action-btn voice-live-mute-btn" aria-pressed="false">
                <i class="bi bi-volume-mute" aria-hidden="true"></i>
                <span>Выключить звук эфира</span>
            </button>
            <button type="button" class="btn-unstyled voice-live-action-btn voice-live-leave-btn">
                <i class="bi bi-telephone-x" aria-hidden="true"></i>
                <span>Выйти из эфира</span>
            </button>
        `;
        livePopover.addEventListener('click', (e) => e.stopPropagation());
        const liveMuteBtn = livePopover.querySelector('.voice-live-mute-btn');
        if (liveMuteBtn) {
            liveMuteBtn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                setLiveAudioMuted(!_live.audioMuted);
            });
        }
        const liveLeaveBtn = livePopover.querySelector('.voice-live-leave-btn');
        if (liveLeaveBtn) {
            liveLeaveBtn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                hideLivePopover();
                disconnectLive('user_leave');
                if (typeof window.showToast === 'function') {
                    window.showToast('Вы вышли из эфира', 'info');
                }
            });
        }

        // 3. Compact 42px Glass Vector Capsule
        const capsule = document.createElement('div');
        capsule.className = 'voice-dock-capsule';

        const emojiBtn = document.createElement('button');
        emojiBtn.type = 'button';
        emojiBtn.className = 'btn-unstyled reaction-trigger voice-dock-btn voice-dock-btn--emoji';
        emojiBtn.setAttribute('aria-label', 'Быстрые реакции');
        emojiBtn.innerHTML = '<i class="bi bi-emoji-smile" aria-hidden="true"></i>';

        const gripEl = document.createElement('div');
        gripEl.className = 'voice-dock-grip';
        gripEl.setAttribute('role', 'button');
        gripEl.setAttribute('tabindex', '0');
        gripEl.setAttribute('aria-label', 'Переместить или свернуть панель');
        gripEl.innerHTML = '<i class="bi bi-grip-vertical" aria-hidden="true"></i>';

        const voiceBtn = document.createElement('button');
        voiceBtn.type = 'button';
        voiceBtn.className = 'btn-unstyled voice-dock-btn voice-dock-btn--voice';
        voiceBtn.setAttribute('aria-label', 'Рация');
        voiceBtn.innerHTML = `
            <svg class="voice-ptt-ring" viewBox="0 0 38 38" aria-hidden="true">
                <circle class="voice-ptt-ring-track" cx="19" cy="19" r="${SVG_RING_RADIUS}"></circle>
                <circle class="voice-ptt-ring-fill" cx="19" cy="19" r="${SVG_RING_RADIUS}"
                    style="stroke-dasharray:${SVG_RING_CIRCUMFERENCE.toFixed(2)};stroke-dashoffset:${SVG_RING_CIRCUMFERENCE.toFixed(2)};"></circle>
            </svg>
            <i class="bi bi-mic voice-dock-voice-icon" aria-hidden="true"></i>
            <span class="voice-dock-muted-dot" aria-hidden="true"></span>
        `;

        capsule.appendChild(emojiBtn);
        capsule.appendChild(gripEl);
        capsule.appendChild(voiceBtn);

        // 4. Parked 24x46px Vector Edge Tab
        const tabBtn = document.createElement('button');
        tabBtn.type = 'button';
        tabBtn.className = 'btn-unstyled voice-dock-tab';
        tabBtn.setAttribute('aria-label', 'Развернуть панель общения');
        tabBtn.innerHTML = `
            <i class="bi bi-chevron-left voice-dock-tab-chevron" aria-hidden="true"></i>
            <span class="voice-dock-air-dot" aria-hidden="true"></span>
        `;

        container.appendChild(palette);
        container.appendChild(pttPopover);
        container.appendChild(livePopover);
        container.appendChild(capsule);
        container.appendChild(tabBtn);

        bindCapsuleInteractions(container);
        bindGlobalAudioUnlock();

        document.addEventListener('click', () => {
            container.classList.remove('expanded');
            hidePttHintPopover();
            hideLivePopover();
        });

        return container;
    }

    function applyVisibilityMatrix(container) {
        syncRoomLifecycle();

        const isSolo = typeof window.isSoloGame === 'function' ? window.isSoloGame() : true;
        const showReactions = typeof window.isReactionsEnabled === 'function' ? window.isReactionsEnabled() : true;
        const cfg = getRoomVoiceConfig();

        const vis = computeDockVisibility({
            isSolo,
            showReactions,
            voiceMode: cfg.mode,
            voiceCallUrl: cfg.callUrl
        });

        const isGameActive = isGameScreenActive();

        container.dataset.dockLayout = vis.layout;
        container.dataset.voiceKind = vis.voiceKind || 'none';

        const emojiBtn = container.querySelector('.voice-dock-btn--emoji');
        const voiceBtn = container.querySelector('.voice-dock-btn--voice');
        const voiceIcon = container.querySelector('.voice-dock-voice-icon');

        if (emojiBtn) {
            emojiBtn.hidden = !vis.showEmoji;
            emojiBtn.style.display = vis.showEmoji ? '' : 'none';
        }
        if (voiceBtn) {
            voiceBtn.hidden = !vis.showVoice;
            voiceBtn.style.display = vis.showVoice ? '' : 'none';
            voiceBtn.dataset.voiceKind = vis.voiceKind || '';
            if (vis.voiceKind === 'tg') {
                voiceBtn.setAttribute('aria-label', 'Войти в звонок Telegram');
                if (voiceIcon) voiceIcon.className = 'bi bi-telephone voice-dock-voice-icon';
            } else if (vis.voiceKind === 'live') {
                syncLiveCapsuleVisuals();
            } else {
                voiceBtn.setAttribute('aria-label', 'Удерживайте для реплики по рации');
                if (voiceIcon && !_pttIsRecording) voiceIcon.className = 'bi bi-mic voice-dock-voice-icon';
            }
        }

        if (vis.voiceKind !== 'live') {
            syncLiveCapsuleVisuals();
            hideLivePopover();
        }
        updateMuteIndicators();

        if (!vis.showEmoji) {
            container.classList.remove('expanded');
        }
        if (!vis.showVoice && (_pttIsRecording || _pttPendingStart)) {
            cancelPttRecording();
        }

        if (vis.visible && isGameActive) {
            container.style.display = 'block';
            applyDockPosition(container);
            if (vis.voiceKind === 'live') {
                maybeAutoConnectLive();
            } else {
                clearPendingLiveAutoJoin();
            }
        } else {
            clearPendingLiveAutoJoin();
            container.style.display = 'none';
            container.classList.remove('expanded');
            hidePttHintPopover();
            hideLivePopover();
            if (!isGameActive && (_pttIsRecording || _pttPendingStart)) {
                cancelPttRecording();
            }
        }

        return vis;
    }

    function render() {
        const screen = document.getElementById('screen-game');
        if (!screen) return null;

        let container = document.getElementById('reaction-container');
        if (!container) {
            container = buildDockContainer();
            screen.appendChild(container);
        }
        _container = container;
        applyVisibilityMatrix(container);
        return container;
    }

    function syncVisibility() {
        syncRoomLifecycle();
        const container = document.getElementById('reaction-container');
        const isGameActive = isGameScreenActive();
        const isSolo = typeof window.isSoloGame === 'function' ? window.isSoloGame() : true;
        const showReactions = typeof window.isReactionsEnabled === 'function' ? window.isReactionsEnabled() : true;
        const cfg = getRoomVoiceConfig();
        const vis = computeDockVisibility({
            isSolo,
            showReactions,
            voiceMode: cfg.mode,
            voiceCallUrl: cfg.callUrl
        });

        if (vis.visible && isGameActive) {
            if (!container) {
                return render();
            }
            _container = container;
            applyVisibilityMatrix(container);
            return container;
        }

        if (container) {
            _container = container;
            applyVisibilityMatrix(container);
        }
        return container;
    }

    function hide() {
        // NOTE: Do NOT disconnect LiveKit here so WebRTC stays seamless across #screen-room <-> #screen-game!
        if (_pttIsRecording || _pttPendingStart) {
            cancelPttRecording();
        }
        hidePttHintPopover();
        hideLivePopover();
        stopCurrentPlaybackAndClearQueue();
        const container = document.getElementById('reaction-container');
        if (container) {
            container.style.display = 'none';
            container.classList.remove('expanded');
        }
    }

    function setParked(parked) {
        loadPersistedPos();
        _pos.parked = Boolean(parked);
        savePersistedPos();
        if (_container) applyDockPosition(_container);
    }

    function setSide(side) {
        loadPersistedPos();
        _pos.side = side === 'left' ? 'left' : 'right';
        savePersistedPos();
        if (_container) applyDockPosition(_container);
    }

    function getState() {
        loadPersistedPos();
        const cfg = getRoomVoiceConfig();
        return {
            side: _pos.side,
            bottom: _pos.bottom,
            parked: _pos.parked,
            muted: isVoiceMuted(),
            recording: _pttIsRecording,
            speaking: _isPlayingQueue || (_live.status === 'connected' && _live.activeSpeakerIds.length > 0),
            voiceMode: cfg.mode,
            voiceCallUrl: cfg.callUrl,
            live: getLiveState()
        };
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', () => {
            if (document.hidden && (_pttIsRecording || _pttPendingStart)) {
                cancelPttRecording();
            }
        });
    }

    if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
        window.addEventListener('pagehide', () => {
            disconnectLive('pagehide');
        });
        window.addEventListener('beforeunload', () => {
            disconnectLive('beforeunload');
        });
    }

    window.VoiceDock = {
        computeDockVisibility,
        getRoomVoiceConfig,
        normalizeVoiceMode,
        render,
        syncVisibility,
        syncRoomLifecycle,
        hide,
        handleVoiceEvent,
        unlockAudio,
        isVoiceMuted,
        setVoiceMuted,
        setParked,
        setSide,
        showSpeakerToast,
        hideSpeakerToast,
        showPttHintPopover,
        hidePttHintPopover,
        showLivePopover,
        hideLivePopover,
        stopPlayback: stopCurrentPlaybackAndClearQueue,
        encodePcmToWav16k,
        // LiveKit (Voice Wave 2) unified API
        loadLiveKitSdk,
        connectLive,
        toggleLiveMic,
        disconnectLive,
        setLiveAudioMuted,
        getLiveState,
        onLiveStateChange,
        updateLiveSpeakers,
        getState,
        isValidTgCallUrl
    };
})();
