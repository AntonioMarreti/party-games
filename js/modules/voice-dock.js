/**
 * VoiceDock Module (Voice Wave 1)
 * Compact 42px vector glass capsule unifying quick reactions + Walkie-Talkie (PTT) / Telegram Call.
 * Features:
 * - Independent 2x2 visibility matrix (showReactions x voice_mode), always hidden in solo (<= 1 human)
 * - Pointer Events 2D drag (touch + mouse), 160ms PTT drag-disambiguation, edge magnet snap
 * - Swipe-off-edge or double-tap grip -> 24x46px parked edge tab (draggable vertically, tap/pull >26px to restore)
 * - PTT MediaRecorder (auto webm/ogg/mp4/aac @ 24kbps, max 8s with SVG ring, <300ms short-tap hint + mute toggle)
 * - Sequential incoming PTT playback queue with unobtrusive top safe-area speaker toast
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
    const UNPARK_PULL_PX = 26;
    const PARK_PUSH_PX = 26;
    const DOUBLE_TAP_MS = 320;
    const SVG_RING_RADIUS = 15.5;
    const SVG_RING_CIRCUMFERENCE = 2 * Math.PI * SVG_RING_RADIUS;
    const PALETTE_EMOJIS = ['👍', '😂', '🔥', '😱', '🤔', '⏳'];

    const MIME_CANDIDATES = [
        'audio/webm;codecs=opus',
        'audio/webm',
        'audio/ogg;codecs=opus',
        'audio/ogg',
        'audio/mp4',
        'audio/aac'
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
    let _pttPressStartAt = 0;
    let _pttRecordStartAt = 0;
    let _pttIsRecording = false;
    let _pttPendingStart = false;
    let _pttCancelled = false;
    let _pttActiveMime = 'audio/webm';

    // Incoming playback queue state
    let _audioCtx = null;
    let _audioEl = null;
    let _audioUnlocked = false;
    let _unlockBound = false;
    const _seenClipIds = new Map();
    const _playbackQueue = [];
    let _isPlayingQueue = false;
    let _activePlaybackAbort = null;
    let _activeObjectUrl = null;
    let _speakerToastEl = null;
    let _currentSpeakerClipId = null;

    function isValidTgCallUrl(raw) {
        return TG_CALL_URL_RE.test(String(raw || '').trim());
    }

    function normalizeVoiceMode(raw) {
        const mode = String(raw || '').trim().toLowerCase();
        if (mode === 'ptt' || mode === 'tg' || mode === 'off') return mode;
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
        const isVoiceActive = (mode === 'ptt') || (mode === 'tg' && Boolean(callUrl));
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
        const voiceActive = (mode === 'ptt') || (mode === 'tg' && isValidTgCallUrl(callUrl));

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
        updateMuteIndicators();
        updatePopoverPlacement(_container);
        _container.classList.add('ptt-hint-open');

        if (_hintDismissTimer) clearTimeout(_hintDismissTimer);
        _hintDismissTimer = setTimeout(() => {
            hidePttHintPopover();
        }, 4200);
    }

    // === AUDIO UNLOCK ===

    function unlockAudio() {
        if (_audioUnlocked) return;
        _audioUnlocked = true;
        try {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (AudioCtx) {
                if (!_audioCtx) _audioCtx = new AudioCtx();
                if (_audioCtx.state === 'suspended') {
                    _audioCtx.resume().catch(() => {});
                }
            }
        } catch (e) {}

        try {
            if (!_audioEl && typeof Audio === 'function') {
                _audioEl = new Audio();
                _audioEl.playsInline = true;
                _audioEl.setAttribute('playsinline', '');
                _audioEl.preload = 'auto';
            }
        } catch (e) {}
    }

    function bindGlobalAudioUnlock() {
        if (_unlockBound || typeof document === 'undefined') return;
        _unlockBound = true;
        const onceUnlock = () => {
            unlockAudio();
            document.removeEventListener('pointerdown', onceUnlock, true);
            document.removeEventListener('touchstart', onceUnlock, true);
            document.removeEventListener('click', onceUnlock, true);
        };
        document.addEventListener('pointerdown', onceUnlock, { capture: true, passive: true });
        document.addEventListener('touchstart', onceUnlock, { capture: true, passive: true });
        document.addEventListener('click', onceUnlock, { capture: true, passive: true });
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
        if (base === 'audio/webm' || base === 'audio/ogg' || base === 'audio/mp4' || base === 'audio/aac') {
            return base;
        }
        return 'audio/webm';
    }

    function mimeToExtension(baseMime) {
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

    function stopMicTracks() {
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

    async function beginMediaRecording() {
        if (_pttCancelled || !_pttPendingStart) return;

        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function' || typeof window.MediaRecorder === 'undefined') {
            cancelPttRecording();
            if (typeof window.showToast === 'function') {
                window.showToast('Запись голоса не поддерживается в этом браузере', 'warning');
            }
            return;
        }

        try {
            const stream = await navigator.mediaDevices.getUserMedia({
                audio: {
                    echoCancellation: true,
                    noiseSuppression: true,
                    autoGainControl: true
                }
            });

            if (_pttCancelled || !_pttPendingStart) {
                stream.getTracks().forEach(t => { try { t.stop(); } catch (e) {} });
                return;
            }

            _pttStream = stream;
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

            recorder.onerror = () => {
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
            if (typeof window.showToast === 'function') {
                const denied = err && (err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError');
                window.showToast(
                    denied ? 'Разрешите доступ к микрофону для рации' : 'Не удалось включить микрофон',
                    'warning'
                );
            }
        }
    }

    async function uploadVoiceClip(blob, mime, durationMs) {
        if (blob.size > 98304) {
            if (typeof window.showToast === 'function') {
                window.showToast('Реплика слишком тяжёлая (макс. 96 КБ)', 'warning');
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
            } else if (res && res.message && typeof window.showToast === 'function') {
                window.showToast(res.message, 'warning');
            }
        } catch (e) {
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
        if (_pttRecorder && _pttRecorder.state !== 'inactive') {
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
                setVoiceMuted(true);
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

    function showSpeakerToast(player) {
        const toast = ensureSpeakerToast();
        if (!toast) return;

        const name = String(player?.custom_name || player?.first_name || 'Игрок').trim() || 'Игрок';
        const avatarSlot = toast.querySelector('.voice-speaker-avatar');
        const nameSlot = toast.querySelector('.voice-speaker-name');

        if (nameSlot) nameSlot.textContent = name;
        if (avatarSlot) {
            if (typeof window.renderAvatar === 'function') {
                avatarSlot.innerHTML = window.renderAvatar(player, 'sm', false, true);
            } else if (player?.photo_url && /^https?:\/\//i.test(String(player.photo_url))) {
                avatarSlot.innerHTML = `<img src="${escapeText(player.photo_url)}" alt="" onerror="this.remove();">`;
            } else {
                avatarSlot.innerHTML = `<span class="voice-speaker-initial">${escapeText(name.charAt(0).toUpperCase())}</span>`;
            }
        }

        toast.classList.add('is-visible');
        if (_container) {
            _container.classList.add('is-speaking');
        }
    }

    function hideSpeakerToast() {
        if (_speakerToastEl) {
            _speakerToastEl.classList.remove('is-visible');
        }
        if (_container) {
            _container.classList.remove('is-speaking');
        }
    }

    function stopCurrentPlaybackAndClearQueue() {
        _playbackQueue.length = 0;
        _currentSpeakerClipId = null;
        if (_activePlaybackAbort) {
            try { _activePlaybackAbort.abort(); } catch (e) {}
            _activePlaybackAbort = null;
        }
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

    async function fetchClipBlob(clipId, signal) {
        const apiUrl = window.API_URL || ((window.APP_BASE_PATH || '/') + 'server/api.php');
        const fd = new FormData();
        fd.append('action', 'get_voice_clip');
        fd.append('clip_id', clipId);
        const token = window.APIManager?.getAuthToken?.() || localStorage.getItem('pg_token') || '';
        if (token) fd.append('token', token);

        const resp = await fetch(apiUrl, { method: 'POST', body: fd, signal });
        if (!resp.ok) return null;
        const ct = String(resp.headers.get('Content-Type') || '').toLowerCase();
        if (!ct.startsWith('audio/')) return null;
        return resp.blob();
    }

    async function playSingleClip(item) {
        if (isVoiceMuted()) return;
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        _activePlaybackAbort = controller;
        _currentSpeakerClipId = item.clipId;

        let objectUrl = null;
        try {
            const blob = await fetchClipBlob(item.clipId, controller ? controller.signal : undefined);
            if (!blob || isVoiceMuted() || _currentSpeakerClipId !== item.clipId) {
                return;
            }

            objectUrl = URL.createObjectURL(blob);
            _activeObjectUrl = objectUrl;
            showSpeakerToast(item.player);

            if (!_audioEl) {
                _audioEl = new Audio();
                _audioEl.playsInline = true;
                _audioEl.setAttribute('playsinline', '');
            }

            await new Promise((resolve) => {
                let done = false;
                const finish = () => {
                    if (done) return;
                    done = true;
                    clearTimeout(fallbackTimer);
                    _audioEl.onended = null;
                    _audioEl.onerror = null;
                    resolve();
                };

                const maxWait = Math.min(12000, Math.max(2500, Number(item.durationMs || 4000) + 2500));
                const fallbackTimer = setTimeout(finish, maxWait);

                _audioEl.onended = finish;
                _audioEl.onerror = finish;
                _audioEl.src = objectUrl;

                const playPromise = _audioEl.play();
                if (playPromise && typeof playPromise.catch === 'function') {
                    playPromise.catch(finish);
                }
            });
        } catch (e) {
            // Silent fail for expired/aborted clip
        } finally {
            _activePlaybackAbort = null;
            if (objectUrl) {
                try { URL.revokeObjectURL(objectUrl); } catch (e) {}
                if (_activeObjectUrl === objectUrl) _activeObjectUrl = null;
            }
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
                targetEl: e.currentTarget
            };

            try {
                if (e.currentTarget && typeof e.currentTarget.setPointerCapture === 'function') {
                    e.currentTarget.setPointerCapture(e.pointerId);
                }
            } catch (err) {}

            if (source === 'voice' && getRoomVoiceConfig().mode === 'ptt') {
                _pttCancelled = false;
                _pttPendingStart = true;
                _pttPressStartAt = Date.now();
                _pttDelayTimer = setTimeout(() => {
                    _pttDelayTimer = null;
                    if (!dragState || dragState.dragging || _pttCancelled) return;
                    beginMediaRecording();
                }, PTT_HOLD_DELAY_MS);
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
                dragState.dragging = true;
                dragState.moved = true;
                container.classList.add('dragging');
                container.classList.remove('expanded');
                hidePttHintPopover();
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

        function endCapsulePointer(e) {
            if (!dragState || dragState.pointerId !== e.pointerId) return;
            const st = dragState;
            dragState = null;

            try {
                if (st.targetEl && typeof st.targetEl.releasePointerCapture === 'function') {
                    st.targetEl.releasePointerCapture(e.pointerId);
                }
            } catch (err) {}

            container.classList.remove('dragging', 'is-park-preview');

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
                endCapsulePointer(e);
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
        container.appendChild(capsule);
        container.appendChild(tabBtn);

        bindCapsuleInteractions(container);
        bindGlobalAudioUnlock();

        document.addEventListener('click', () => {
            container.classList.remove('expanded');
            hidePttHintPopover();
        });

        return container;
    }

    function applyVisibilityMatrix(container) {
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
            } else {
                voiceBtn.setAttribute('aria-label', 'Удерживайте для реплики по рации');
                if (voiceIcon && !_pttIsRecording) voiceIcon.className = 'bi bi-mic voice-dock-voice-icon';
            }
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
        } else {
            container.style.display = 'none';
            container.classList.remove('expanded');
            hidePttHintPopover();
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
        if (_pttIsRecording || _pttPendingStart) {
            cancelPttRecording();
        }
        hidePttHintPopover();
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
            speaking: _isPlayingQueue,
            voiceMode: cfg.mode,
            voiceCallUrl: cfg.callUrl
        };
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', () => {
            if (document.hidden && (_pttIsRecording || _pttPendingStart)) {
                cancelPttRecording();
            }
        });
    }

    window.VoiceDock = {
        computeDockVisibility,
        getRoomVoiceConfig,
        render,
        syncVisibility,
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
        stopPlayback: stopCurrentPlaybackAndClearQueue,
        getState,
        isValidTgCallUrl
    };
})();
