/**
 * Room Manager Module
 * Handles room creation, joining, leaving, and public room listings.
 */

// === STATE ===
let isLeavingProcess = false;
let pollInterval = null;
let lastPlayersJson = '';
let isCreateRoomPending = false;
let isJoinRoomPending = false;
let isScheduledGameSubmitPending = false;
let isRoomSettingsSaving = false;
let isQuickPlayPending = false;
let publicRoomsLoadSeq = 0;
window._dismissedInviteNotificationIds = window._dismissedInviteNotificationIds || new Set();

let suspendPollingGuardTimer = null;

function setPollingSuspended(value) {
    if (suspendPollingGuardTimer) {
        clearTimeout(suspendPollingGuardTimer);
        suspendPollingGuardTimer = null;
    }
    window.__pgSuspendPolling = !!value;
    if (window.__pgSuspendPolling) {
        suspendPollingGuardTimer = setTimeout(() => {
            suspendPollingGuardTimer = null;
            window.__pgSuspendPolling = false;
        }, 15000);
    }
}

function resetCreateRoomModalTitle() {
    const titleEl = document.getElementById('create-modal-title');
    if (titleEl) titleEl.innerText = 'Новая комната';
}

function resetCreateRoomReplayHint() {
    const hintEl = document.getElementById('create-room-replay-hint');
    if (!hintEl) return;
    hintEl.hidden = true;
    hintEl.innerHTML = '';
}

function getDefaultScheduledStartValue() {
    const date = new Date(Date.now() + 60 * 60 * 1000);
    date.setMinutes(Math.ceil(date.getMinutes() / 5) * 5, 0, 0);
    const pad = (value) => String(value).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

function markReplayFlowCompleted() {
    if (window.pendingReplayFlow) {
        window.pendingReplayFlow.completed = true;
    }
}

// === ROOM ACTIONS ===

async function quickCreateRoom(options = {}) {
    if (isCreateRoomPending) return { status: 'ignored' };
    if (typeof window.apiRequest !== 'function') return { status: 'error' };

    const gameType = options.gameType ? String(options.gameType).trim() : '';
    const triggerEl = options.triggerEl instanceof Element ? options.triggerEl : null;

    // If user is already Host of a waiting room and clicked a specific game, switch game & return to lobby.
    if (gameType && window.currentRoomCode && window.isHost && (window.currentRoomStatus || 'waiting') === 'waiting') {
        window.selectedGameId = gameType;
        window.roomMinimizedToHome = false;
        isCreateRoomPending = true;
        if (triggerEl) triggerEl.classList.add('is-loading');
        try {
            const switchRes = await window.apiRequest({ action: 'update_room_settings', game_type: gameType });
            if (switchRes && Number(switchRes.trimmed_bots || 0) > 0 && typeof window.showToast === 'function') {
                window.showToast('Лишние боты убраны под лимит игры', 'info');
            }
            if (typeof window.showScreen === 'function') window.showScreen('room');
            if (typeof window.checkState === 'function') await window.checkState({ force: true });
            return { status: 'ok', switched: true };
        } finally {
            if (triggerEl) triggerEl.classList.remove('is-loading');
            isCreateRoomPending = false;
        }
    }

    if (gameType) {
        window.selectedGameId = gameType;
    }

    isCreateRoomPending = true;
    setPollingSuspended(true);
    if (triggerEl) {
        triggerEl.classList.add('is-loading');
        if ('disabled' in triggerEl) triggerEl.disabled = true;
    }

    try {
        const payload = { action: 'create_room' };
        if (gameType) payload.game_type = gameType;
        const res = await window.apiRequest(payload);
        if (res && res.status === 'ok') {
            markReplayFlowCompleted();
            window.currentRoomCode = res.room_code || window.currentRoomCode;
            if (res.room_id) window.currentRoomId = res.room_id;
            if (res.invite_token) window.currentRoomInviteToken = res.invite_token;
            window.currentRoomStatus = 'waiting';
            window.isHost = true;
            window.roomMinimizedToHome = false;
            window.homeActiveInvite = null;

            if (typeof window.checkState === 'function') await window.checkState({ force: true });
            if (typeof window.handlePendingFriendInviteOnRoomCreated === 'function') {
                window.handlePendingFriendInviteOnRoomCreated();
            }
            return res;
        }
        if (window.showAlert) {
            window.showAlert('Не удалось создать комнату', res?.message || 'Попробуйте ещё раз', 'error');
        }
        return res || { status: 'error' };
    } finally {
        if (triggerEl) {
            triggerEl.classList.remove('is-loading');
            if ('disabled' in triggerEl) triggerEl.disabled = false;
        }
        setPollingSuspended(false);
        isCreateRoomPending = false;
    }
}

function minimizeRoomToHome() {
    window.roomMinimizedToHome = true;
    if (typeof window.switchTab === 'function') {
        window.switchTab('home');
    }
    if (typeof window.showScreen === 'function') {
        window.showScreen('lobby');
    }
    renderHomePrimaryCta();
    if (window.ThemeManager?.triggerHaptic) {
        window.ThemeManager.triggerHaptic('impact', 'light');
    }
}

function resetPasswordInputVisibility(inputId) {
    const input = document.getElementById(inputId);
    if (!input) return;
    input.type = 'password';
    const btn = input.parentElement?.querySelector?.('.lobby-modal-pass-eye');
    if (btn) {
        btn.setAttribute('aria-pressed', 'false');
        btn.setAttribute('aria-label', 'Показать пароль');
        const icon = btn.querySelector('i');
        if (icon) {
            icon.classList.remove('bi-eye-slash');
            icon.classList.add('bi-eye');
        }
    }
}

function togglePasswordInputVisibility(inputId, btnEl = null) {
    const input = document.getElementById(inputId);
    if (!input) return;
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    const btn = btnEl || input.parentElement?.querySelector?.('.lobby-modal-pass-eye');
    if (btn) {
        btn.setAttribute('aria-pressed', show ? 'true' : 'false');
        btn.setAttribute('aria-label', show ? 'Скрыть пароль' : 'Показать пароль');
        const icon = btn.querySelector('i');
        if (icon) {
            icon.classList.toggle('bi-eye', !show);
            icon.classList.toggle('bi-eye-slash', show);
        }
    }
    input.focus();
}

function clearRoomSettingsPasswordError() {
    const passInput = document.getElementById('room-settings-pass');
    const errEl = document.getElementById('room-settings-pass-error');
    const formErrEl = document.getElementById('room-settings-form-error');
    if (passInput) {
        passInput.classList.remove('is-invalid');
        passInput.removeAttribute('aria-invalid');
    }
    if (errEl) {
        errEl.textContent = '';
        errEl.hidden = true;
    }
    if (formErrEl) {
        formErrEl.textContent = '';
        formErrEl.hidden = true;
    }
}

function showRoomSettingsPasswordError(message) {
    const passInput = document.getElementById('room-settings-pass');
    const errEl = document.getElementById('room-settings-pass-error');
    if (passInput) {
        passInput.classList.add('is-invalid');
        passInput.setAttribute('aria-invalid', 'true');
    }
    if (errEl) {
        errEl.textContent = message;
        errEl.hidden = false;
    }
}

function showRoomSettingsFormError(message) {
    const formErrEl = document.getElementById('room-settings-form-error');
    if (formErrEl) {
        formErrEl.textContent = message;
        formErrEl.hidden = false;
    } else if (window.showAlert) {
        window.showAlert('Ошибка', message, 'error');
    }
}

function toggleRoomSettingsPassword(forceOpen = null) {
    const wrap = document.getElementById('room-settings-pass-wrap');
    const toggleEl = document.getElementById('room-settings-pass-toggle');
    const passInput = document.getElementById('room-settings-pass');
    const hintEl = document.getElementById('room-settings-pass-hint');
    const toggleRow = toggleEl?.closest?.('.create-room-public-row');
    if (!wrap) return;

    const shouldOpen = forceOpen === null ? wrap.hidden : Boolean(forceOpen);
    wrap.hidden = !shouldOpen;
    if (toggleRow) {
        toggleRow.classList.toggle('is-pass-expanded', shouldOpen);
    }
    if (toggleEl) {
        toggleEl.checked = shouldOpen;
        toggleEl.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
    }
    clearRoomSettingsPasswordError();
    const alreadyHasPassword = Boolean(window.currentRoomState?.has_password);
    if (hintEl) {
        hintEl.hidden = !(shouldOpen && alreadyHasPassword);
    }
    if (passInput) {
        passInput.placeholder = alreadyHasPassword
            ? 'Пароль уже установлен (введите новый, чтобы сменить)'
            : 'Введите пароль';
        if (!shouldOpen) {
            passInput.value = '';
            resetPasswordInputVisibility('room-settings-pass');
        } else {
            setTimeout(() => passInput.focus(), 40);
        }
    }
}

function clearRoomSettingsVoiceError() {
    const input = document.getElementById('room-settings-voice-url');
    const errEl = document.getElementById('room-settings-voice-error');
    if (input) input.classList.remove('is-invalid');
    if (errEl) {
        errEl.textContent = '';
        errEl.hidden = true;
    }
}

function showRoomSettingsVoiceError(message) {
    const input = document.getElementById('room-settings-voice-url');
    const errEl = document.getElementById('room-settings-voice-error');
    if (input) input.classList.add('is-invalid');
    if (errEl) {
        errEl.textContent = message;
        errEl.hidden = false;
    } else {
        showRoomSettingsFormError(message);
    }
}

function selectRoomSettingsVoiceMode(mode) {
    const raw = String(mode || 'ptt').trim().toLowerCase();
    const normalized = (raw === 'ptt' || raw === 'live' || raw === 'tg' || raw === 'off') ? raw : 'ptt';
    const hiddenInput = document.getElementById('room-settings-voice-mode');
    if (hiddenInput) hiddenInput.value = normalized;

    document.querySelectorAll('#room-settings-voice-segments [data-modal-voice-mode]').forEach(btn => {
        const isSelected = btn.getAttribute('data-modal-voice-mode') === normalized;
        btn.classList.toggle('is-active', isSelected);
        btn.setAttribute('aria-checked', isSelected ? 'true' : 'false');
    });

    const tgWrap = document.getElementById('room-settings-voice-tg-wrap');
    if (tgWrap) {
        tgWrap.hidden = normalized !== 'tg';
    }
    clearRoomSettingsVoiceError();
}

function openRoomSettingsModal() {
    if (!window.isHost) return;
    const room = window.currentRoomState || {};
    const titleInput = document.getElementById('room-settings-title');
    const passInput = document.getElementById('room-settings-pass');
    const publicCheckbox = document.getElementById('room-settings-public');
    const voiceUrlInput = document.getElementById('room-settings-voice-url');

    if (titleInput) titleInput.value = String(room.custom_title || '');
    if (passInput) passInput.value = '';
    resetPasswordInputVisibility('room-settings-pass');
    clearRoomSettingsPasswordError();
    if (publicCheckbox) publicCheckbox.checked = Boolean(room.is_public);
    toggleRoomSettingsPassword(Boolean(room.has_password));
    if (voiceUrlInput) voiceUrlInput.value = String(room.voice_call_url || '');
    selectRoomSettingsVoiceMode(room.voice_mode || 'ptt');

    const modalEl = document.getElementById('roomSettingsModal');
    if (modalEl && window.bootstrap?.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    } else if (window.showModal) {
        window.showModal('roomSettingsModal');
    }
}

async function saveRoomSettings() {
    if (isRoomSettingsSaving || !window.isHost) return;
    if (typeof window.apiRequest !== 'function') return;

    const titleInput = document.getElementById('room-settings-title');
    const passToggle = document.getElementById('room-settings-pass-toggle');
    const passInput = document.getElementById('room-settings-pass');
    const publicCheckbox = document.getElementById('room-settings-public');
    const voiceModeInput = document.getElementById('room-settings-voice-mode');
    const voiceUrlInput = document.getElementById('room-settings-voice-url');
    const submitBtn = document.getElementById('room-settings-submit');

    const title = titleInput ? titleInput.value.trim() : '';
    const wantPassword = Boolean(passToggle && passToggle.checked);
    const newPassword = passInput ? passInput.value : '';
    const hadPassword = Boolean(window.currentRoomState?.has_password);
    const isPublic = Boolean(publicCheckbox && publicCheckbox.checked);
    const voiceMode = voiceModeInput ? String(voiceModeInput.value || 'ptt').trim().toLowerCase() : (window.currentRoomState?.voice_mode || 'ptt');
    const voiceCallUrl = voiceUrlInput ? voiceUrlInput.value.trim() : String(window.currentRoomState?.voice_call_url || '');

    clearRoomSettingsPasswordError();
    clearRoomSettingsVoiceError();

    if (wantPassword && !hadPassword && !newPassword.trim()) {
        showRoomSettingsPasswordError('Введите новый пароль или выключите защиту');
        if (passInput) passInput.focus();
        return;
    }

    const tgCallRe = /^https:\/\/t\.me\/call\/[A-Za-z0-9_-]{3,64}$/;
    if (voiceMode === 'tg' && !tgCallRe.test(voiceCallUrl)) {
        showRoomSettingsVoiceError('Укажите ссылку вида https://t.me/call/...');
        if (voiceUrlInput) voiceUrlInput.focus();
        return;
    }

    const payload = {
        action: 'update_room_settings',
        title,
        is_public: isPublic ? '1' : '0',
        voice_mode: voiceMode
    };
    if (voiceMode === 'tg') {
        payload.voice_call_url = voiceCallUrl;
    } else if (voiceCallUrl === '' || tgCallRe.test(voiceCallUrl)) {
        payload.voice_call_url = voiceCallUrl;
    }
    if (!wantPassword) {
        payload.remove_password = '1';
    } else if (newPassword.trim() !== '') {
        payload.password = newPassword;
    }

    isRoomSettingsSaving = true;
    const prevBtnText = submitBtn ? submitBtn.textContent : '';
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Сохранение...';
    }

    try {
        const res = await window.apiRequest(payload);
        if (res && res.status === 'ok') {
            window.currentRoomInviteToken = res.invite_token || window.currentRoomInviteToken || '';
            window.currentRoomState = Object.assign({}, window.currentRoomState || {}, {
                has_password: Boolean(res.has_password),
                is_public: Boolean(res.is_public),
                custom_title: String(res.custom_title || ''),
                voice_mode: String(res.voice_mode || voiceMode),
                voice_call_url: res.voice_call_url || null,
                invite_token: window.currentRoomInviteToken
            });
            updateRoomHeaderUI(window.currentRoomState, window.isHost);
            if (window.LobbyStage && _lastLobbyState) {
                _lastLobbyState.room = Object.assign({}, _lastLobbyState.room || {}, {
                    voice_mode: window.currentRoomState.voice_mode,
                    voice_call_url: window.currentRoomState.voice_call_url
                });
                window.LobbyStage.update({
                    players: Array.isArray(_lastLobbyState.players) ? _lastLobbyState.players : [],
                    isHost: Boolean(window.isHost),
                    gameId: window.selectedGameId || window.currentRoomState.game_type || 'lobby',
                    myUserId: Number(window.globalUser?.id || 0),
                    isTester: Boolean(window.globalUser?.is_tester),
                    room: window.currentRoomState
                });
            }
            if (window.VoiceDock && typeof window.VoiceDock.syncRoomLifecycle === 'function') {
                window.VoiceDock.syncRoomLifecycle();
            }
            if (typeof window.updateReactionToolbarVisibility === 'function') {
                window.updateReactionToolbarVisibility();
            }

            const modalEl = document.getElementById('roomSettingsModal');
            if (modalEl && window.bootstrap?.Modal) {
                bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            } else if (window.closeModal) {
                window.closeModal('roomSettingsModal');
            }

            if (window.showToast) {
                window.showToast('Настройки сохранены', 'success');
            }
            if (typeof window.checkState === 'function') {
                window.checkState({ force: true });
            }
        } else {
            showRoomSettingsFormError(res?.message || 'Не удалось сохранить настройки');
        }
    } finally {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = prevBtnText || 'Сохранить';
        }
        isRoomSettingsSaving = false;
    }
}

window.togglePasswordInputVisibility = togglePasswordInputVisibility;
window.clearRoomSettingsPasswordError = clearRoomSettingsPasswordError;
window.selectRoomSettingsVoiceMode = selectRoomSettingsVoiceMode;
window.clearRoomSettingsVoiceError = clearRoomSettingsVoiceError;

function updateRoomHeaderUI(room, isHost) {
    const titleEl = document.getElementById('room-header-title');
    if (titleEl) {
        const customTitle = String(room?.custom_title || '').trim();
        titleEl.textContent = customTitle || 'Комната';
    }

    const badgesEl = document.getElementById('room-status-badges');
    if (badgesEl) {
        const badges = [];
        if (room?.has_password) {
            badges.push('<span class="room-status-pill room-status-pill--neutral" title="Комната защищена паролем"><i class="bi bi-lock-fill" aria-hidden="true"></i><span>Пароль</span></span>');
        }
        if (room?.is_public) {
            badges.push('<span class="room-status-pill" title="Публичная комната"><i class="bi bi-globe2" aria-hidden="true"></i><span>Публичная</span></span>');
        }
        if (badges.length > 0) {
            badgesEl.innerHTML = badges.join('');
            badgesEl.hidden = false;
        } else {
            badgesEl.innerHTML = '';
            badgesEl.hidden = true;
        }
    }

    const settingsBtn = document.getElementById('btn-room-settings');
    if (settingsBtn) {
        settingsBtn.style.display = isHost ? 'inline-flex' : 'none';
    }
}

function formatPlayersCountRussian(count) {
    const n = Math.max(1, Number(count || 1));
    const mod100 = n % 100;
    const mod10 = n % 10;
    let noun = 'игроков';
    if (mod100 < 11 || mod100 > 14) {
        if (mod10 === 1) noun = 'игрок';
        else if (mod10 >= 2 && mod10 <= 4) noun = 'игрока';
    }
    return `${n} ${noun}`;
}

function getHomeCtaGameLabel(gameType) {
    if (!gameType || gameType === 'lobby') return '';
    return getPublicRoomGameName(gameType);
}

function renderHomePrimaryCta() {
    const cta = document.getElementById('home-primary-cta');
    const iconWrap = document.getElementById('home-primary-cta-icon');
    const titleEl = document.getElementById('home-primary-cta-title');
    const descEl = document.getElementById('home-primary-cta-desc');
    const dismissBtn = document.getElementById('home-primary-cta-dismiss');
    const actionPill = document.getElementById('home-primary-cta-action-pill');
    const chevronEl = document.getElementById('home-primary-cta-chevron');
    if (!cta || !titleEl || !descEl) return;

    // Priority 1: Active room session
    if (window.currentRoomCode) {
        const room = window.currentRoomState || {};
        const isPlaying = (room.status || window.currentRoomStatus) === 'playing';
        const gameType = room.game_type && room.game_type !== 'lobby'
            ? room.game_type
            : (window.selectedGameId || 'lobby');
        const gameName = getHomeCtaGameLabel(gameType);
        const playersCount = Array.isArray(window.currentGamePlayers) && window.currentGamePlayers.length > 0
            ? window.currentGamePlayers.length
            : 1;
        const parts = [];
        if (gameName) parts.push(gameName);
        parts.push(String(window.currentRoomCode));
        parts.push(formatPlayersCountRussian(playersCount));

        cta.dataset.homeCtaState = 'return';
        if (iconWrap) iconWrap.innerHTML = `<i class="bi ${isPlaying ? 'bi-controller' : 'bi-door-open-fill'}" aria-hidden="true"></i>`;
        titleEl.textContent = isPlaying ? 'Вернуться в игру' : 'Вернуться в комнату';
        descEl.textContent = parts.join(' · ');
        if (actionPill) actionPill.hidden = true;
        if (dismissBtn) dismissBtn.hidden = true;
        if (chevronEl) chevronEl.hidden = false;
        return;
    }

    // Priority 2: Active invite from a friend
    const invite = window.homeActiveInvite;
    if (invite && invite.room_code) {
        const inviter = String(invite.inviter_name || 'Друг').trim() || 'Друг';
        const gameName = getHomeCtaGameLabel(invite.game_type);
        const playersCount = Math.max(1, Number(invite.players_count || 1));

        cta.dataset.homeCtaState = 'invite';
        if (iconWrap) iconWrap.innerHTML = '<i class="bi bi-envelope-open-fill" aria-hidden="true"></i>';
        titleEl.textContent = gameName ? `${inviter} зовёт в\u00A0${gameName}` : `${inviter} зовёт в\u00A0комнату`;
        descEl.textContent = `Внутри ${formatPlayersCountRussian(playersCount)}`;
        if (actionPill) actionPill.hidden = false;
        if (dismissBtn) dismissBtn.hidden = false;
        if (chevronEl) chevronEl.hidden = true;
        return;
    }

    // Priority 3: Default create state
    cta.dataset.homeCtaState = 'create';
    if (iconWrap) iconWrap.innerHTML = '<i class="bi bi-people-fill" aria-hidden="true"></i>';
    titleEl.textContent = 'Собрать компанию';
    descEl.textContent = 'Открыть комнату и позвать друзей';
    if (actionPill) actionPill.hidden = true;
    if (dismissBtn) dismissBtn.hidden = true;
    if (chevronEl) chevronEl.hidden = false;
}

async function dismissHomeActiveInvite(event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    const invite = window.homeActiveInvite;
    window.homeActiveInvite = null;
    if (invite && invite.notification_id) {
        window._dismissedInviteNotificationIds.add(Number(invite.notification_id));
        if (typeof window.apiRequest === 'function') {
            window.apiRequest({
                action: 'mark_notification_read',
                notification_id: invite.notification_id
            }).catch(() => {});
        }
    }
    renderHomePrimaryCta();
}

async function handleHomePrimaryCtaClick(event) {
    if (event?.target?.closest?.('#home-primary-cta-dismiss')) return;
    const cta = document.getElementById('home-primary-cta');
    const state = cta?.dataset?.homeCtaState || 'create';

    if (state === 'return' && window.currentRoomCode) {
        window.roomMinimizedToHome = false;
        const isPlaying = (window.currentRoomState?.status || window.currentRoomStatus) === 'playing';
        if (typeof window.showScreen === 'function') {
            window.showScreen(isPlaying ? 'game' : 'room');
        }
        if (typeof window.checkState === 'function') {
            window.checkState({ force: true });
        }
        return;
    }

    if (state === 'invite' && window.homeActiveInvite) {
        const invite = window.homeActiveInvite;
        window.homeActiveInvite = null;
        if (invite.notification_id) {
            window._dismissedInviteNotificationIds.add(Number(invite.notification_id));
            if (typeof window.apiRequest === 'function') {
                window.apiRequest({
                    action: 'mark_notification_read',
                    notification_id: invite.notification_id
                }).catch(() => {});
            }
        }
        renderHomePrimaryCta();
        await joinRoom(invite.room_code, '', { inviteToken: invite.invite_token || '' });
        return;
    }

    await quickCreateRoom({ triggerEl: cta });
}

async function createRoom() {
    if (isCreateRoomPending) return;

    const passInput = document.getElementById('create-room-pass');
    const passToggle = document.getElementById('create-room-pass-toggle');
    const titleInput = document.getElementById('create-room-title');

    // Check if element exists before accessing checked. If not (old modal?), default false.
    const publicCheckbox = document.getElementById('create-room-public');
    const isPublic = publicCheckbox ? publicCheckbox.checked : false;
    const usePassword = !passToggle || passToggle.type !== 'checkbox' || passToggle.checked;
    const roomPassword = (usePassword && passInput) ? passInput.value : '';

    const roomTitle = (titleInput && titleInput.value.trim()) ? titleInput.value.trim() : 'Party Game';

    if (typeof window.apiRequest !== 'function') return;

    isCreateRoomPending = true;
    setPollingSuspended(true);
    try {
        const res = await window.apiRequest({ action: 'create_room', password: roomPassword });
        if (res.status === 'ok') {
            markReplayFlowCompleted();

            // Safe Modal Closing
            const modalEl = document.getElementById('createModal');
            if (modalEl && window.bootstrap?.Modal) {
                const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                modal.hide();

                // Force cleanup of stuck backdrops
                setTimeout(() => {
                    document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
                    document.body.classList.remove('modal-open');
                    document.body.style.overflow = '';
                    document.documentElement.classList.remove('modal-open');
                    if (typeof window.syncModalOpenState === 'function') window.syncModalOpenState();
                }, 300);
                setTimeout(() => {
                    if (window.pendingReplayFlow?.completed) {
                        handleCreateRoomModalClosed();
                    }
                }, 500);
            } else if (window.closeModal) {
                window.closeModal('createModal');
                handleCreateRoomModalClosed();
            }

            if (isPublic) {
                const publicRes = await window.apiRequest({
                    action: 'make_room_public',
                    title: roomTitle,
                    description: 'Все сюда!',
                    visibility: 'public'
                });
                if (!publicRes || publicRes.status !== 'ok') {
                    const details = publicRes?.message || 'Вы можете пригласить друзей по коду или попробовать открыть комнату позже.';
                    if (window.showAlert) {
                        window.showAlert(
                            'Комната создана, но не стала открытой',
                            details,
                            'warning'
                        );
                    }
                }
            }
            if (typeof window.checkState === 'function') await window.checkState();
            if (typeof window.handlePendingFriendInviteOnRoomCreated === 'function') {
                window.handlePendingFriendInviteOnRoomCreated();
            }
        }
    } finally {
        setPollingSuspended(false);
        isCreateRoomPending = false;
    }
}

function handleCreateRoomModalClosed() {
    const replayFlow = window.pendingReplayFlow;
    window.pendingReplayFlow = null;

    if (window.pendingInviteFriendContext && !window.pendingInviteFriendContext.roomCreated) {
        window.pendingInviteFriendContext = null;
    }

    resetCreateRoomModalTitle();
    resetCreateRoomReplayHint();

    if (!replayFlow || replayFlow.completed) return;
    if ('previousSelectedGameId' in replayFlow) {
        window.selectedGameId = replayFlow.previousSelectedGameId;
    }
    if (replayFlow.sourceTab && typeof window.switchTab === 'function') {
        window.switchTab(replayFlow.sourceTab);
    }
}

function closeCreateRoomModal(event) {
    if (event) event.stopPropagation();

    const modalEl = document.getElementById('createModal');
    if (modalEl && window.bootstrap?.Modal) {
        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.hide();
        return;
    }

    if (window.closeModal) {
        window.closeModal('createModal');
    }
    handleCreateRoomModalClosed();
}

function setupCreateRoomModalFlow() {
    const modalEl = document.getElementById('createModal');
    if (!modalEl || modalEl.dataset.replayFlowBound === 'true') return;

    modalEl.dataset.replayFlowBound = 'true';
    modalEl.addEventListener('hidden.bs.modal', handleCreateRoomModalClosed);
}

function getPublicRoomGameName(gameType) {
    if (Array.isArray(window.AVAILABLE_GAMES)) {
        const match = window.AVAILABLE_GAMES.find(g => g.id === gameType);
        if (match && match.name) return match.name;
    }
    return gameType || 'Игра';
}

function getPublicRoomGameMeta(gameType) {
    if (gameType === 'lobby') {
        return {
            name: 'Выбор игры',
            icon: 'bi-grid-3x3-gap-fill',
            bgColor: 'var(--bg-secondary)',
            color: 'var(--primary-color)'
        };
    }

    if (Array.isArray(window.AVAILABLE_GAMES)) {
        const match = window.AVAILABLE_GAMES.find(g => g.id === gameType);
        if (match) {
            return {
                name: match.name || getPublicRoomGameName(gameType),
                icon: match.icon || 'bi-controller',
                bgColor: match.bgColor || 'var(--bg-secondary)',
                color: match.color || 'var(--primary-color)'
            };
        }
    }

    return {
        name: getPublicRoomGameName(gameType),
        icon: 'bi-controller',
        bgColor: 'var(--bg-secondary)',
        color: 'var(--primary-color)'
    };
}

function extractRoomInviteFromText(raw) {
    const text = String(raw || '').trim();
    if (!text) return { roomCode: '', inviteToken: '' };

    const tokenPatterns = [
        /[?&]startapp=(inv_[A-Za-z0-9]{6}_[a-fA-F0-9]{16})\b/i,
        /\b(inv_[A-Za-z0-9]{6}_[a-fA-F0-9]{16})\b/i
    ];
    for (const pattern of tokenPatterns) {
        const match = text.match(pattern);
        if (match && match[1]) {
            const parts = match[1].split('_');
            const roomCode = parts[1].toUpperCase();
            const sig = parts[2].toLowerCase();
            return {
                roomCode,
                inviteToken: `inv_${roomCode}_${sig}`
            };
        }
    }

    const codePatterns = [
        /[?&](?:startapp|room_code|code)=(?:join_|room_)?([A-Za-z0-9]{6})\b/i,
        /\b(?:join_|room_)([A-Za-z0-9]{6})\b/i,
        /\b([A-Za-z0-9]{6})\b/
    ];
    for (const pattern of codePatterns) {
        const match = text.match(pattern);
        if (match && match[1]) {
            return {
                roomCode: match[1].toUpperCase(),
                inviteToken: ''
            };
        }
    }
    const compact = text.replace(/[^A-Za-z0-9]/g, '').toUpperCase();
    return {
        roomCode: compact.length >= 6 ? compact.slice(0, 6) : compact,
        inviteToken: ''
    };
}

function extractRoomCodeFromText(raw) {
    return extractRoomInviteFromText(raw).roomCode;
}

function toggleJoinRoomPassword(forceOpen = null) {
    const wrap = document.getElementById('join-room-pass-wrap');
    const toggleBtn = document.getElementById('join-room-pass-toggle');
    const passInput = document.getElementById('join-room-pass');
    if (!wrap) return;

    const shouldOpen = forceOpen === null ? wrap.hidden : Boolean(forceOpen);
    wrap.hidden = !shouldOpen;
    if (toggleBtn) {
        toggleBtn.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
    }
    if (shouldOpen && passInput) {
        setTimeout(() => passInput.focus(), 40);
    }
}

function toggleCreateRoomPassword(forceOpen = null) {
    const wrap = document.getElementById('create-room-pass-wrap');
    const toggleEl = document.getElementById('create-room-pass-toggle');
    const passInput = document.getElementById('create-room-pass');
    const toggleRow = toggleEl?.closest?.('.create-room-public-row');
    if (!wrap) return;

    const shouldOpen = forceOpen === null ? wrap.hidden : Boolean(forceOpen);
    wrap.hidden = !shouldOpen;
    if (toggleRow) {
        toggleRow.classList.toggle('is-pass-expanded', shouldOpen);
    }
    if (toggleEl) {
        if (toggleEl.type === 'checkbox') {
            toggleEl.checked = shouldOpen;
        }
        toggleEl.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
    }
    if (!shouldOpen && passInput) {
        passInput.value = '';
        resetPasswordInputVisibility('create-room-pass');
    }
    if (shouldOpen && passInput) {
        setTimeout(() => passInput.focus(), 40);
    }
}

async function pasteJoinRoomCode() {
    const input = document.getElementById('join-room-code');
    if (!input) return;

    if (!navigator.clipboard || typeof navigator.clipboard.readText !== 'function') {
        if (window.showAlert) {
            window.showAlert('Буфер обмена', 'Вставьте код вручную в поле ввода', 'info');
        }
        input.focus();
        return;
    }

    try {
        const clipText = await navigator.clipboard.readText();
        const parsed = extractRoomInviteFromText(clipText);
        if (!parsed.roomCode) {
            if (window.showAlert) {
                window.showAlert('Код не найден', 'Скопируйте 6-значный код или ссылку-приглашение и попробуйте снова', 'warning');
            }
            input.focus();
            return;
        }
        input.value = parsed.roomCode;
        input.dataset.inviteToken = parsed.inviteToken || '';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        if (parsed.inviteToken) {
            await joinRoom(parsed.roomCode, '', { inviteToken: parsed.inviteToken });
            return;
        }
        input.focus();
    } catch (err) {
        if (window.showAlert) {
            window.showAlert('Нет доступа к буферу', 'Разрешите вставку или введите код вручную', 'warning');
        }
        input.focus();
    }
}

function initJoinModalBehavior() {
    const joinModalEl = document.getElementById('joinModal');
    if (joinModalEl && joinModalEl.dataset.joinUiBound !== '1') {
        joinModalEl.dataset.joinUiBound = '1';
        joinModalEl.addEventListener('show.bs.modal', () => {
            const passInput = document.getElementById('join-room-pass');
            const keepOpen = joinModalEl.dataset.forcePasswordOpen === '1';
            delete joinModalEl.dataset.forcePasswordOpen;
            const hasPass = keepOpen || Boolean(passInput && passInput.value.trim());
            toggleJoinRoomPassword(hasPass);
        });
    }

    const joinCodeInput = document.getElementById('join-room-code');
    if (joinCodeInput && joinCodeInput.dataset.invitePasteBound !== '1') {
        joinCodeInput.dataset.invitePasteBound = '1';
        joinCodeInput.addEventListener('paste', (event) => {
            const pasted = event.clipboardData?.getData('text') || '';
            const parsed = extractRoomInviteFromText(pasted);
            if (parsed.inviteToken && parsed.roomCode) {
                event.preventDefault();
                joinCodeInput.value = parsed.roomCode;
                joinCodeInput.dataset.inviteToken = parsed.inviteToken;
                joinRoom(parsed.roomCode, '', { inviteToken: parsed.inviteToken });
            }
        });
        joinCodeInput.addEventListener('input', () => {
            const raw = joinCodeInput.value || '';
            const parsed = extractRoomInviteFromText(raw);
            if (!parsed.inviteToken) {
                delete joinCodeInput.dataset.inviteToken;
            }
        });
    }

    const createModalEl = document.getElementById('createModal');
    if (createModalEl && createModalEl.dataset.createUiBound !== '1') {
        createModalEl.dataset.createUiBound = '1';
        createModalEl.addEventListener('show.bs.modal', () => {
            const passInput = document.getElementById('create-room-pass');
            const hasPass = Boolean(passInput && passInput.value.trim());
            toggleCreateRoomPassword(hasPass);
        });
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initJoinModalBehavior);
} else {
    initJoinModalBehavior();
}

window.pasteJoinRoomCode = pasteJoinRoomCode;
window.toggleJoinRoomPassword = toggleJoinRoomPassword;
window.toggleCreateRoomPassword = toggleCreateRoomPassword;

function openJoinModalForPassword(roomCode) {
    const modalEl = document.getElementById('joinModal');
    const codeInput = document.getElementById('join-room-code');
    const passInput = document.getElementById('join-room-pass');
    if (codeInput && roomCode) {
        codeInput.value = roomCode;
        delete codeInput.dataset.inviteToken;
    }
    if (passInput) {
        passInput.value = '';
    }
    if (modalEl) {
        modalEl.dataset.forcePasswordOpen = '1';
        const isAlreadyOpen = modalEl.classList.contains('show');
        if (!isAlreadyOpen && window.bootstrap?.Modal) {
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        } else if (!isAlreadyOpen && window.showModal) {
            window.showModal('joinModal');
        }
    }
    toggleJoinRoomPassword(true);
    if (passInput) {
        setTimeout(() => passInput.focus(), 180);
    }
}

async function joinRoom(code = null, passwordOverride = null, options = {}) {
    if (isJoinRoomPending) return;

    let inviteToken = String(options?.inviteToken || '').trim();
    if (!code) {
        const input = document.getElementById('join-room-code');
        const parsed = input ? extractRoomInviteFromText(input.value) : { roomCode: '', inviteToken: '' };
        code = parsed.roomCode;
        if (!inviteToken) {
            inviteToken = parsed.inviteToken || (input?.dataset?.inviteToken || '');
        }
    } else {
        const parsed = extractRoomInviteFromText(code);
        if (parsed.roomCode) {
            code = parsed.roomCode;
            if (!inviteToken && parsed.inviteToken) {
                inviteToken = parsed.inviteToken;
            }
        }
    }
    if (!code) {
        if (window.showAlert) window.showAlert("Внимание", "Введите код", 'warning');
        return;
    }
    const passInput = document.getElementById('join-room-pass');
    const password = passwordOverride !== null ? passwordOverride : (passInput ? passInput.value : '');
    isJoinRoomPending = true;
    setPollingSuspended(true);
    try {
        const payload = { action: 'join_room', room_code: code, password };
        if (inviteToken) {
            payload.invite_token = inviteToken;
        }
        const res = await window.apiRequest(payload);
        if (res.status === 'ok') {
            window.roomMinimizedToHome = false;
            window.homeActiveInvite = null;
            const codeInput = document.getElementById('join-room-code');
            if (codeInput) delete codeInput.dataset.inviteToken;
            if (passInput) passInput.value = '';

            // Safe Modal Closing
            const modalEl = document.getElementById('joinModal');
            if (modalEl && window.bootstrap?.Modal) {
                const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                modal.hide();
            }

            // Force cleanup of stuck backdrops
            setTimeout(() => {
                document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
                document.body.classList.remove('modal-open');
                document.body.style.overflow = '';
                document.documentElement.classList.remove('modal-open');
                if (typeof window.syncModalOpenState === 'function') window.syncModalOpenState();
            }, 300);

            if (typeof window.checkState === 'function') await window.checkState({ force: true });
        } else {
            const errMessage = String(res.message || '');
            if (res.password_required || /парол|password/i.test(errMessage)) {
                openJoinModalForPassword(code);
                if (window.showToast) {
                    window.showToast(errMessage || 'Введите пароль комнаты', 'warning');
                } else if (window.showAlert) {
                    window.showAlert('Нужен пароль', errMessage || 'Введите пароль комнаты', 'warning');
                }
            } else if (window.showAlert) {
                window.showAlert("Ошибка", errMessage || 'Не удалось войти в комнату', 'error');
            }
        }
    } finally {
        setPollingSuspended(false);
        isJoinRoomPending = false;
    }
}

function handlePublicRoomJoin(room) {
    if (!room) return;

    if (Number(room.has_password) === 1) {
        if (typeof window.showPrompt === 'function') {
            window.showPrompt(
                'Пароль комнаты',
                `Введите пароль для комнаты ${window.safeHTML ? window.safeHTML(room.title || room.room_code) : (room.title || room.room_code)}`,
                (value) => joinRoom(room.room_code, value),
                {
                    confirmText: 'Войти',
                    cancelText: 'Отмена',
                    placeholder: 'Пароль комнаты'
                }
            );
            return;
        }
    }

    joinRoom(room.room_code);
}

function handleRoomJoinByData(roomCode, hasPassword = 0, title = '') {
    handlePublicRoomJoin({
        room_code: roomCode,
        has_password: hasPassword,
        title: title || roomCode
    });
}

async function leaveRoom() {
    if (isLeavingProcess) return;

    const amIHost = window.isHost;
    const title = 'Выход из комнаты';
    const text = amIHost ? 'Вы Хост. Если вы выйдете, комната будет закрыта для всех. Продолжить?' : 'Вы уверены, что хотите покинуть комнату?';

    if (typeof window.showConfirmation !== 'function') return;

    window.showConfirmation(title, text, async () => {
        isLeavingProcess = true;
        stopPolling();
        if (typeof window.abortActiveCheckState === 'function') {
            window.abortActiveCheckState();
        }
        if (typeof window.cleanupBlokusLifecycle === 'function') {
            window.cleanupBlokusLifecycle();
        }
        if (window.VoiceDock && typeof window.VoiceDock.disconnectLive === 'function') {
            window.VoiceDock.disconnectLive('leave_room');
        }

        try {
            const res = await window.apiRequest({ action: 'leave_room' });

            if (res.status === 'ok') {
                window.currentRoomCode = null;
                window.currentRoomId = null;
                window.currentRoomState = null;
                window.currentRoomInviteToken = '';
                window.currentRoomStatus = null;
                window.roomMinimizedToHome = false;
                window.isHost = false;

                const gameArea = document.getElementById('game-area');
                if (gameArea) gameArea.innerHTML = '';

                isLeavingProcess = false;
                if (window.showScreen) window.showScreen('lobby');
                renderHomePrimaryCta();
                if (typeof window.checkState === 'function') await window.checkState();
            } else {
                isLeavingProcess = false;
                startPolling();
                if (window.showAlert) window.showAlert('Ошибка', res.message || "Ошибка выхода", 'error');
            }
        } catch (e) {
            isLeavingProcess = false;
            startPolling();
            console.error("Критическая ошибка при выходе:", e);
        }
    });
}

// === PUBLIC ROOMS ===
// Live waiting rooms and scheduled open games stay as separate client flows.
// loadPublicRooms() renders only rooms that already exist in the current room lifecycle.

function getPublicRoomPlayerBounds(gameType, room = null) {
    const serverMin = Number(room?.min_players);
    const serverMax = Number(room?.max_players);
    if (Number.isFinite(serverMin) && serverMin > 0 && Number.isFinite(serverMax) && serverMax > 0) {
        return { min: serverMin, max: Math.min(16, serverMax) };
    }

    if (Array.isArray(window.AVAILABLE_GAMES)) {
        const match = window.AVAILABLE_GAMES.find(g => g.id === gameType);
        const raw = String(match?.stats?.players || '');
        const parts = raw.match(/\d+/g);
        if (parts && parts.length >= 2) {
            return {
                min: Math.max(1, Number(parts[0]) || 2),
                max: Math.min(16, Math.max(2, Number(parts[1]) || 16))
            };
        }
        if (parts && parts.length === 1) {
            const exact = Math.max(1, Number(parts[0]) || 2);
            return { min: exact, max: Math.min(16, exact) };
        }
    }

    return { min: 2, max: 16 };
}

function getPublicRoomProgressMeta(room) {
    const playersCount = Math.max(1, Number(room?.players_count || 1));
    const bounds = getPublicRoomPlayerBounds(room?.game_type, room);
    const minP = bounds.min;
    const maxP = bounds.max;
    const needed = Math.max(0, minP - playersCount);
    const readyToStart = needed === 0;
    const pct = readyToStart
        ? 100
        : Math.max(12, Math.min(100, Math.round((playersCount / Math.max(1, minP)) * 100)));

    let statusText = '';
    if (readyToStart) {
        statusText = `Готово к старту · ${playersCount}/${maxP}`;
    } else {
        const needLabel = needed === 1 ? 'нужен ещё 1' : `нужно ещё ${needed}`;
        statusText = `${playersCount}/${minP} · ${needLabel}`;
    }

    return {
        playersCount,
        minPlayers: minP,
        maxPlayers: maxP,
        needed,
        readyToStart,
        percent: pct,
        statusText
    };
}

function renderRoomMiniAvatarStack(players, totalCount, maxShow = 4, sizeClass = '') {
    const list = Array.isArray(players) ? players.slice(0, maxShow) : [];
    const total = Math.max(list.length, Number(totalCount || 0));
    if (list.length === 0) return '';

    const itemsHtml = list.map((p) => {
        const displayName = p.display_name || p.custom_name || p.first_name || 'Игрок';
        const avatarObj = {
            id: p.id,
            first_name: displayName,
            custom_name: displayName,
            photo_url: p.photo_url || '',
            custom_avatar: p.custom_avatar || '',
            is_bot: p.is_bot ? 1 : 0
        };
        const inner = typeof window.renderAvatar === 'function'
            ? window.renderAvatar(avatarObj, 'sm', false, true)
            : `<span class="mini-avatar-fallback">${roomSafeHtml(String(displayName).charAt(0).toUpperCase() || 'И')}</span>`;
        return `<span class="mini-avatar-item" title="${roomSafeHtml(displayName)}">${inner}</span>`;
    }).join('');

    const overflow = Math.max(0, total - list.length);
    const moreHtml = overflow > 0
        ? `<span class="mini-avatar-more">+${overflow}</span>`
        : '';

    return `<div class="mini-avatar-stack ${sizeClass}" aria-hidden="true">${itemsHtml}${moreHtml}</div>`;
}

function pluralizeOpenRoomsCount(count) {
    const num = Math.abs(Number(count) || 0);
    const mod10 = num % 10;
    const mod100 = num % 100;
    if (mod10 === 1 && mod100 !== 11) return `${num} комната`;
    if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) return `${num} комнаты`;
    return `${num} комнат`;
}

function renderQuickPlayBannerHtml(roomsCount) {
    const count = Math.max(0, Number(roomsCount || 0));
    const subtitle = count > 0
        ? `Подобрать стол · ждут ${pluralizeOpenRoomsCount(count)}`
        : 'Открыть стол для новых игроков';
    return `
        <button type="button" class="btn-unstyled quick-play-card mb-3" onclick="quickPlayOpenRoom({ triggerEl: this })">
            <span class="quick-play-icon" aria-hidden="true">
                <i class="bi bi-play-fill"></i>
            </span>
            <span class="quick-play-copy">
                <span class="quick-play-title">Быстрая игра</span>
                <span class="quick-play-subtitle">${roomSafeHtml(subtitle)}</span>
            </span>
            <span class="quick-play-chevron" aria-hidden="true">
                <i class="bi bi-chevron-right"></i>
            </span>
        </button>
    `;
}

async function quickPlayOpenRoom(options = {}) {
    if (isQuickPlayPending || isJoinRoomPending || isCreateRoomPending) return { status: 'ignored' };
    if (typeof window.apiRequest !== 'function') return { status: 'error' };

    const triggerEl = options.triggerEl instanceof Element ? options.triggerEl : null;
    const gameType = options.gameType ? String(options.gameType).trim() : '';

    isQuickPlayPending = true;
    setPollingSuspended(true);
    if (triggerEl) {
        triggerEl.classList.add('is-loading');
        if ('disabled' in triggerEl) triggerEl.disabled = true;
    }

    try {
        const payload = { action: 'quick_play' };
        if (gameType) payload.game_type = gameType;
        const res = await window.apiRequest(payload);
        if (res && res.status === 'ok') {
            window.currentRoomCode = res.room_code || window.currentRoomCode;
            if (res.room_id) window.currentRoomId = res.room_id;
            if (res.invite_token) window.currentRoomInviteToken = res.invite_token;
            window.currentRoomStatus = 'waiting';
            window.isHost = res.mode === 'created_public';
            window.roomMinimizedToHome = false;
            window.homeActiveInvite = null;

            if (typeof window.checkState === 'function') await window.checkState({ force: true });
            if (res.mode === 'created_public' && typeof window.showToast === 'function') {
                window.showToast('Свободных столов не было — открыли новый стол для игроков', 'info');
            }
            return res;
        }
        if (window.showAlert) {
            window.showAlert('Не удалось подобрать стол', res?.message || 'Попробуйте ещё раз', 'error');
        }
        return res || { status: 'error' };
    } catch (e) {
        console.error('Quick play error:', e);
        if (window.showAlert) {
            window.showAlert('Ошибка сети', 'Не удалось подобрать стол', 'error');
        }
        return { status: 'error' };
    } finally {
        if (triggerEl) {
            triggerEl.classList.remove('is-loading');
            if ('disabled' in triggerEl) triggerEl.disabled = false;
        }
        setPollingSuspended(false);
        isQuickPlayPending = false;
    }
}

window.quickPlayOpenRoom = quickPlayOpenRoom;
window.renderRoomMiniAvatarStack = renderRoomMiniAvatarStack;

async function loadPublicRooms() {
    const containers = Array.from(document.querySelectorAll('[data-public-rooms-list]'));
    const legacyContainer = document.getElementById('public-rooms-list');
    if (legacyContainer && !containers.includes(legacyContainer)) containers.push(legacyContainer);
    if (containers.length === 0) return; // Not in view
    const homeContainers = containers.filter(container => container.dataset.publicRoomsList === 'home');
    const roomListContainers = containers.filter(container => container.dataset.publicRoomsList !== 'home');

    const renderRoomListContainers = (html) => {
        roomListContainers.forEach(container => {
            container.innerHTML = html;
        });
    };

    const reqSeq = ++publicRoomsLoadSeq;
    containers.forEach(container => {
        const hasRenderedCards = Boolean(container.querySelector('.public-room-card, .home-public-rooms-card'));
        if (!hasRenderedCards) {
            container.innerHTML = '<p class="text-center text-muted small py-4">Обновление...</p>';
        }
    });

    const res = await window.apiRequest({ action: 'get_public_rooms' });
    if (reqSeq !== publicRoomsLoadSeq) return;
    if (!res || res.status !== 'ok') {
        homeContainers.forEach(container => {
            container.innerHTML = '';
        });
        renderRoomListContainers(`
            ${renderQuickPlayBannerHtml(0)}
            <div class="public-rooms-header rooms-list-header d-flex align-items-center justify-content-between mb-2">
                <div class="rooms-list-title">Сейчас ждут игроков</div>
                <button onclick="loadPublicRooms()" class="btn-unstyled rooms-list-action-icon" aria-label="Обновить игры">
                    <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
                </button>
            </div>
            <div class="public-room-card public-room-empty rooms-empty-card text-center">
                 <div class="rooms-empty-icon text-primary"><i class="bi bi-wifi-off"></i></div>
                 <div class="rooms-empty-title">Не удалось обновить</div>
                 <div class="rooms-empty-text">Комнату всё равно можно создать или открыть по ссылке.</div>
                 <div class="rooms-empty-actions">
                    <button class="btn btn-primary rounded-pill px-4" onclick="quickCreateRoom({ triggerEl: this })">Создать игру</button>
                 </div>
            </div>
        `);
        return;
    }

    const roomsList = Array.isArray(res.rooms) ? res.rooms : [];
    const headerHtml = `<div class="public-rooms-header rooms-list-header d-flex align-items-center justify-content-between mb-2">
        <div class="rooms-list-title">Сейчас ждут игроков</div>
        <button onclick="loadPublicRooms()" class="btn-unstyled rooms-list-action-icon" aria-label="Обновить игры">
            <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
        </button>
    </div>`;

    if (roomsList.length === 0) {
        homeContainers.forEach(container => {
            container.innerHTML = '';
        });
        renderRoomListContainers(`
            ${renderQuickPlayBannerHtml(0)}
            ${headerHtml}
            <div class="public-room-card public-room-empty rooms-empty-card text-center">
                 <div class="rooms-empty-icon text-primary"><i class="bi bi-people"></i></div>
                 <div class="rooms-empty-title">Сейчас никто не ждёт игроков</div>
                 <div class="rooms-empty-text">Загляните в общий чат — там легко позвать соперников на вечер.</div>
                 <div class="rooms-empty-actions">
                    <button type="button" class="btn btn-outline-primary rounded-pill px-4" onclick="openCommunityChat(event)">
                        <i class="bi bi-telegram me-1" aria-hidden="true"></i>Найти компанию в чате
                    </button>
                 </div>
            </div>
        `);
        return;
    }

    renderRoomListContainers(`${renderQuickPlayBannerHtml(roomsList.length)}${headerHtml}`);
    homeContainers.forEach(container => {
        container.innerHTML = `
            <div class="home-public-rooms-card">
                <div class="mb-2">
                    <div class="home-public-title">Сейчас ждут игроков</div>
                </div>
                <div class="home-public-list"></div>
                <button type="button" onclick="switchTab('games'); if (window.switchRoomsMode) window.switchRoomsMode('live');"
                    class="btn-unstyled home-public-all-btn mt-2">
                    <span>Все открытые комнаты</span>
                    <i class="bi bi-arrow-right" aria-hidden="true"></i>
                </button>
            </div>
        `;
    });

    roomsList.forEach((r, index) => {
        const gameMeta = getPublicRoomGameMeta(r.game_type);
        const isLobbyRoom = r.game_type === 'lobby';
        const safeTitle = isLobbyRoom
            ? 'Открытая комната'
            : (window.safeHTML(r.title) || gameMeta.name || ('Комната ' + window.safeHTML(r.host_name)));
        const hostName = window.safeHTML(r.host_name || 'Хост');
        const gameName = window.safeHTML(gameMeta.name);
        const hasPassword = Number(r.has_password) === 1 || r.has_password === true;
        const progress = getPublicRoomProgressMeta(r);
        const friendNames = Array.isArray(r.friend_names) ? r.friend_names.filter(Boolean) : [];
        const hasFriend = Boolean(r.has_friend) && friendNames.length > 0;
        const friendIsHostOnly = hasFriend && friendNames.length === 1
            && String(friendNames[0]).trim().toLowerCase() === String(r.host_name || '').trim().toLowerCase();
        const friendLabel = hasFriend
            ? (friendNames.length > 1 ? `Здесь ${friendNames[0]} и ещё ${friendNames.length - 1}` : `Здесь ${friendNames[0]}`)
            : '';
        const friendBadgeHtml = hasFriend
            ? `<span class="public-room-friend-badge"><i class="bi bi-person-check-fill" aria-hidden="true"></i><span>${roomSafeHtml(friendLabel)}</span></span>`
            : '';
        const titleIncludesGame = !isLobbyRoom && gameName && String(r.title || '').toLowerCase().includes(gameMeta.name.toLowerCase());
        const submetaParts = [];
        if (isLobbyRoom) {
            submetaParts.push('Выбор игры');
        } else if (!titleIncludesGame) {
            submetaParts.push(gameName);
        }
        if (!friendIsHostOnly) {
            submetaParts.push(`Хост: ${hostName}`);
        }
        const submetaHtml = submetaParts.length > 0
            ? `<div class="public-room-submeta">${submetaParts.join(' · ')}</div>`
            : '';
        const avatarStackHtml = renderRoomMiniAvatarStack(r.players_preview, progress.playersCount, 4);
        const homeAvatarStackHtml = renderRoomMiniAvatarStack(r.players_preview, progress.playersCount, 3, 'mini-avatar-stack-sm');
        const joinBtnInner = hasPassword
            ? `<i class="bi bi-lock-fill me-1" aria-hidden="true"></i>Войти`
            : 'Войти';

        const roomHtml = `
            <div class="public-room-main">
                <div class="public-room-top">
                    <div class="public-room-identity">
                        <div class="public-room-game-icon" style="--game-icon-bg:${gameMeta.bgColor}; --game-icon-color:${gameMeta.color};">
                            <i class="bi ${gameMeta.icon}"></i>
                        </div>
                        <div class="public-room-copy">
                            <div class="public-room-title-row">
                                <div class="fw-bold public-room-title">${safeTitle}</div>
                            </div>
                            ${submetaHtml}
                            ${friendBadgeHtml}
                        </div>
                    </div>
                </div>
                <div class="public-room-progress-wrap">
                    <div class="public-room-progress-text ${progress.readyToStart ? 'is-ready' : ''}">
                        ${progress.readyToStart ? '<i class="bi bi-check-circle-fill me-1" aria-hidden="true"></i>' : ''}${roomSafeHtml(progress.statusText)}
                    </div>
                    ${progress.readyToStart ? '' : `
                        <div class="public-room-progress-track" aria-hidden="true">
                            <div class="public-room-progress-fill" style="width: ${progress.percent}%"></div>
                        </div>
                    `}
                </div>
                <div class="public-room-footer">
                    <div class="public-room-avatars-wrap">
                        ${avatarStackHtml || `<div class="public-room-count"><i class="bi bi-people-fill" aria-hidden="true"></i><span>${progress.playersCount}</span></div>`}
                    </div>
                    <button type="button" class="room-card-primary-btn">${joinBtnInner}</button>
                </div>
            </div>
        `;
        containers.forEach(container => {
            const isHomeContainer = container.dataset.publicRoomsList === 'home';
            if (isHomeContainer && index > 1) return;
            const div = document.createElement('div');
            div.className = isHomeContainer ? 'home-public-room-row' : 'public-room-card shadow-sm';
            div.onclick = () => handlePublicRoomJoin(r);
            div.style.cursor = 'pointer';
            if (isHomeContainer) {
                div.innerHTML = `
                    <div class="home-public-room-copy">
                        <div class="fw-bold text-truncate home-public-room-title">${safeTitle}</div>
                        ${hasFriend ? `<span class="public-room-friend-badge public-room-friend-badge-sm"><i class="bi bi-person-check-fill" aria-hidden="true"></i><span>${roomSafeHtml(friendLabel)}</span></span>` : ''}
                        <div class="home-public-meta-row">
                            ${homeAvatarStackHtml}
                            <span class="home-public-meta text-truncate">${roomSafeHtml(progress.statusText)}</span>
                        </div>
                    </div>
                    <button type="button" class="btn btn-primary rounded-pill home-public-join-btn" onclick="event.stopPropagation(); handleRoomJoinByData('${r.room_code}', ${hasPassword ? 1 : 0}, '${String(safeTitle).replace(/'/g, "\\'")}')">${joinBtnInner}</button>
                `;
                const list = container.querySelector('.home-public-list') || container;
                list.appendChild(div);
            } else {
                div.innerHTML = roomHtml;
                container.appendChild(div);
            }
        });
    });
}

async function loadLocalRooms() {
    const container = document.getElementById('public-rooms-list');
    if (!container) return;
    container.innerHTML = '<p class="text-center text-muted small">Поиск в сети...</p>';

    const res = await window.apiRequest({ action: 'get_local_rooms' });
    if (res.status === 'ok') {
        const backBtn = `
            <button onclick="loadPublicRooms()" class="btn btn-light text-primary rounded-circle shadow-sm d-flex align-items-center justify-content-center"
                    style="width: 36px; height: 36px;">
                <i class="bi bi-globe" style="font-size: 18px;"></i>
            </button>
        `;

        const title = `<div class="d-flex align-items-center justify-content-between mb-3">
            <h6 class="text-start ms-2 mb-0 text-primary"><i class="bi bi-wifi me-2"></i>Игры рядом</h6>
            ${backBtn}
        </div>`;

        if (!res.rooms || res.rooms.length === 0) {
            container.innerHTML = `
                ${title}
                <div class="text-center py-4 rounded-4 shadow-sm position-relative" style="background: var(--bg-glass); backdrop-filter: blur(10px); border: 1px solid var(--border-glass);">
                     <div class="mb-2 text-primary opacity-50"><i class="bi bi-router" style="font-size: 40px;"></i></div>
                     <div class="fw-bold" style="color: var(--text-main)">Никого рядом</div>
                     <div class="text-muted small mb-3">В вашей сети нет активных игр</div>
                     <button class="btn btn-sm btn-outline-primary rounded-pill px-3" onclick="loadPublicRooms()">Показать всё</button>
                </div>
            `;
            return;
        }

        let html = title;

        res.rooms.forEach(r => {
            const gameMeta = getPublicRoomGameMeta(r.game_type);
            const lockBadge = Number(r.has_password) === 1
                ? `<span class="public-room-badge"><i class="bi bi-lock-fill me-1"></i>Пароль</span>`
                : '';
            html += `
            <div class="public-room-card clickable" onclick="handleRoomJoinByData('${r.room_code}', ${Number(r.has_password) === 1 ? 1 : 0}, '${window.safeHTML(r.host_name || '').replace(/'/g, "\\'")}')">
                <div class="d-flex justify-content-between align-items-center w-100 gap-3">
                    <div class="d-flex align-items-center gap-3 min-w-0">
                        <div class="public-room-game-icon" style="--game-icon-bg:${gameMeta.bgColor}; --game-icon-color:${gameMeta.color};">
                            <i class="bi ${gameMeta.icon}"></i>
                        </div>
                        <div class="min-w-0">
                            <div class="fw-bold public-room-title">${window.safeHTML(r.host_name)}</div>
                            <div class="d-flex flex-wrap gap-2 mt-1">
                                <span class="public-room-badge"><i class="bi bi-controller me-1"></i>${window.safeHTML(gameMeta.name)}</span>
                                <span class="public-room-badge text-success"><i class="bi bi-wifi me-1"></i>В вашей сети</span>
                                ${lockBadge}
                            </div>
                        </div>
                    </div>
                    <div class="text-end">
                         <div class="public-room-count">${r.players_count} чел.</div>
                         <div class="small fw-bold text-primary">#${r.room_code}</div>
                    </div>
                </div>
            </div>`;
        });
        container.innerHTML = html;
    } else {
        const message = roomSafeHtml(res?.message || 'Не удалось найти игры рядом');
        container.innerHTML = `
            <div class="text-center py-4 rounded-4 shadow-sm position-relative" style="background: var(--bg-glass); backdrop-filter: blur(10px); border: 1px solid var(--border-glass);">
                 <div class="mb-2 text-danger opacity-75"><i class="bi bi-wifi-off" style="font-size: 36px;"></i></div>
                 <div class="fw-bold" style="color: var(--text-main)">Поиск недоступен</div>
                 <div class="text-muted small mb-3">${message}</div>
                 <button class="btn btn-sm btn-outline-primary rounded-pill px-3" onclick="loadPublicRooms()">Показать всё</button>
            </div>
        `;
    }
}

// === SCHEDULED OPEN GAMES ===
let currentRoomsMode = 'live';
let isScheduledGamesLoading = false;
let currentScheduledGamesById = new Map();
let scheduledDeepLinkHighlightTimer = null;

function roomSafeHtml(value) {
    return typeof window.safeHTML === 'function'
        ? window.safeHTML(value)
        : String(value ?? '').replace(/[&<>"']/g, (ch) => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        }[ch]));
}

function switchRoomsMode(mode = 'live') {
    currentRoomsMode = mode === 'scheduled' ? 'scheduled' : 'live';

    document.querySelectorAll('[data-rooms-mode]').forEach(button => {
        button.classList.toggle('active', button.dataset.roomsMode === currentRoomsMode);
    });

    document.querySelectorAll('[data-rooms-panel]').forEach(panel => {
        panel.style.display = panel.dataset.roomsPanel === currentRoomsMode ? '' : 'none';
    });

    if (currentRoomsMode === 'scheduled') {
        return loadScheduledGames();
    }

    return loadPublicRooms();
}

function consumePendingScheduledDeepLink(renderedGames = [], container = null) {
    const scheduledGameId = Number(window.pendingScheduledGameDeepLinkId || 0);
    if (!scheduledGameId) return;

    const targetGame = renderedGames.find(game => Number(game.id) === scheduledGameId);
    if (!targetGame) {
        window.pendingScheduledGameDeepLinkId = null;
        window.pendingScheduledGameDeepLinkHandled = false;
        if (window.showToast) {
            window.showToast('Эта игра уже закрыта или недоступна.', 'warning');
        } else if (window.showAlert) {
            window.showAlert('Игра недоступна', 'Эта игра уже закрыта или недоступна.', 'warning');
        }
        return;
    }

    const card = (container || document).querySelector(`[data-scheduled-game-id="${scheduledGameId}"]`);
    window.pendingScheduledGameDeepLinkId = null;
    window.pendingScheduledGameDeepLinkHandled = false;

    if (!card) return;

    card.scrollIntoView({ behavior: 'smooth', block: 'center' });
    card.classList.add('scheduled-game-card-highlight');
    if (scheduledDeepLinkHighlightTimer) {
        clearTimeout(scheduledDeepLinkHighlightTimer);
    }
    scheduledDeepLinkHighlightTimer = setTimeout(() => {
        card.classList.remove('scheduled-game-card-highlight');
    }, 2600);
}

function getScheduledGameDateText(value) {
    if (!value) return 'Время уточняется';
    const date = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return String(value);

    const now = new Date();
    const isToday = date.toDateString() === now.toDateString();
    const tomorrow = new Date(now);
    tomorrow.setDate(now.getDate() + 1);
    const isTomorrow = date.toDateString() === tomorrow.toDateString();
    const time = date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    if (isToday) return `Сегодня · ${time}`;
    if (isTomorrow) return `Завтра · ${time}`;
    return `${date.toLocaleDateString()} · ${time}`;
}

function getScheduledGameStatusText(status, startsAt = null) {
    if (status === 'live') return 'Открыта';
    if (status === 'scheduled' && startsAt) {
        const start = new Date(String(startsAt).replace(' ', 'T')).getTime();
        if (!Number.isNaN(start) && start - Date.now() <= 30 * 60 * 1000) {
            return 'Скоро старт';
        }
    }
    return 'Запланирована';
}

function getScheduledGamesCountText(count) {
    const value = Math.max(0, Number(count || 0));
    if (value === 0) return 'Сегодня и позже';
    const lastTwo = value % 100;
    const last = value % 10;
    const noun = last === 1 && lastTwo !== 11
        ? 'игра'
        : (last >= 2 && last <= 4 && (lastTwo < 12 || lastTwo > 14) ? 'игры' : 'игр');
    return `${value} ${noun} по расписанию`;
}

function getWaitingPlayersText(count) {
    const value = Math.max(0, Number(count || 0));
    const lastTwo = value % 100;
    const last = value % 10;
    const noun = last === 1 && lastTwo !== 11
        ? 'игрок'
        : (last >= 2 && last <= 4 && (lastTwo < 12 || lastTwo > 14) ? 'игрока' : 'игроков');
    const verb = last === 1 && lastTwo !== 11 ? 'ждёт' : 'ждут';
    return `${value} ${noun} ${verb}`;
}

function getWaitingShortText(count) {
    const value = Math.max(0, Number(count || 0));
    const lastTwo = value % 100;
    const last = value % 10;
    const verb = last === 1 && lastTwo !== 11 ? 'ждёт' : 'ждут';
    return `${value} ${verb}`;
}

function getScheduledSubscribersText(count) {
    const value = Math.max(0, Number(count || 0));
    const lastTwo = value % 100;
    const last = value % 10;
    const verb = last === 1 && lastTwo !== 11 ? 'записался' : 'записались';
    return `${value} ${verb}`;
}

function getScheduledSignupText(count, maxPlayers) {
    const value = Math.max(0, Number(count || 0));
    const max = Number(maxPlayers || 0);
    return max > 0 ? `${value}/${max} записались` : getScheduledSubscribersText(value);
}

function getScheduledReadinessText(count, minPlayers) {
    const value = Math.max(0, Number(count || 0));
    const min = Math.max(1, Number(minPlayers || 1));
    if (value >= min) return 'Игра состоится';
    const left = min - value;
    if (left === 1) return 'Нужен ещё 1 игрок';
    return `Нужно ещё игроков: ${left}`;
}

function getScheduledDescriptionText(game, isHost = false) {
    const rawDescription = String(game?.description || '').trim();
    if (rawDescription) return rawDescription;
    if (game?.status === 'live') {
        return isHost ? 'Комната уже собирает записавшихся игроков' : 'Игра открыта для записавшихся игроков';
    }
    return isHost ? 'Запись на игру' : 'Игра по приглашению или коду';
}

function canOpenScheduledGame(startsAt) {
    const start = new Date(String(startsAt || '').replace(' ', 'T')).getTime();
    if (Number.isNaN(start)) return false;
    return start - Date.now() <= 5 * 60 * 1000;
}

function showScheduledFeedback(title, message, type = 'info') {
    if (window.showToast) {
        window.showToast(message, type);
        return;
    }
    if (window.showAlert) {
        window.showAlert(title, message, type);
    }
}

function getScheduledInputDateValue(value) {
    if (!value) return '';
    const date = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return '';
    const pad = (part) => String(part).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

let _scheduledActivePresetKey = 'in_1h';
let _scheduledCustomPlayersTouched = false;

function formatLocalDateTimeInput(date) {
    const pad = (part) => String(part).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

function buildScheduledTimePresets(nowDate = new Date()) {
    const now = new Date(nowDate.getTime());
    const presets = [];

    // 1. Через час (rounded up to 5 min)
    const in1h = new Date(now.getTime() + 60 * 60 * 1000);
    in1h.setMinutes(Math.ceil(in1h.getMinutes() / 5) * 5, 0, 0);
    presets.push({ key: 'in_1h', label: 'Через час', date: in1h });

    // 2. Smart evening preset: never in the past!
    const minsNow = now.getHours() * 60 + now.getMinutes();
    if (minsNow <= 19 * 60 + 45) {
        const d = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 20, 0, 0, 0);
        presets.push({ key: 'evening', label: 'Сегодня 20:00', date: d });
    } else if (minsNow <= 21 * 60 + 45) {
        const d = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 22, 0, 0, 0);
        presets.push({ key: 'evening', label: 'Сегодня 22:00', date: d });
    } else {
        const d = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1, 19, 0, 0, 0);
        presets.push({ key: 'evening', label: 'Завтра 19:00', date: d });
    }

    // 3. Завтра 20:00
    const tomorrow20 = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1, 20, 0, 0, 0);
    presets.push({ key: 'tomorrow_20', label: 'Завтра 20:00', date: tomorrow20 });

    // 4. Другое…
    presets.push({ key: 'custom', label: 'Другое…', date: null });

    return presets;
}

function formatScheduledSummaryLine(dateStr) {
    if (!dateStr) return '';
    const d = new Date(dateStr);
    if (Number.isNaN(d.getTime())) return '';
    const now = new Date();
    const sameDay = d.getFullYear() === now.getFullYear() && d.getMonth() === now.getMonth() && d.getDate() === now.getDate();
    const tmr = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1);
    const isTomorrow = d.getFullYear() === tmr.getFullYear() && d.getMonth() === tmr.getMonth() && d.getDate() === tmr.getDate();
    const pad = (v) => String(v).padStart(2, '0');
    const hhmm = `${pad(d.getHours())}:${pad(d.getMinutes())}`;
    if (sameDay) return `Старт сегодня в ${hhmm}`;
    if (isTomorrow) return `Старт завтра в ${hhmm}`;
    const months = ['янв', 'фев', 'мар', 'апр', 'май', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];
    return `Старт ${d.getDate()} ${months[d.getMonth()]} в ${hhmm}`;
}

function selectScheduledGameType(gameId, options = {}) {
    const select = document.getElementById('scheduled-game-type');
    if (select && !select.disabled) {
        select.value = gameId;
    }

    const carousel = document.getElementById('scheduled-game-carousel');
    if (carousel) {
        carousel.querySelectorAll('.scheduled-game-pill').forEach(btn => {
            const active = btn.dataset.gameId === gameId;
            btn.classList.toggle('is-selected', active);
            btn.setAttribute('aria-checked', active ? 'true' : 'false');
        });
    }

    if (!options.keepPlayers && !_scheduledCustomPlayersTouched) {
        const bounds = window.LobbyStage?.parseGameBounds
            ? window.LobbyStage.parseGameBounds(gameId)
            : { minPlayers: 2, maxPlayers: 8 };
        const minInput = document.getElementById('scheduled-game-min-players');
        const maxInput = document.getElementById('scheduled-game-max-players');
        if (minInput && !minInput.disabled) minInput.value = bounds.minPlayers;
        if (maxInput && !maxInput.disabled) maxInput.value = bounds.maxPlayers;
    }
}

function selectScheduledTimePreset(presetKey, presetsOverride = null) {
    const presets = Array.isArray(presetsOverride) ? presetsOverride : buildScheduledTimePresets();
    const chosen = presets.find(p => p.key === presetKey) || presets[0];
    _scheduledActivePresetKey = chosen.key;

    const chipsWrap = document.getElementById('scheduled-time-chips');
    if (chipsWrap) {
        chipsWrap.querySelectorAll('.scheduled-time-chip').forEach(btn => {
            const active = btn.dataset.presetKey === chosen.key;
            btn.classList.toggle('is-selected', active);
            btn.setAttribute('aria-checked', active ? 'true' : 'false');
        });
    }

    const customWrap = document.getElementById('scheduled-game-custom-time-wrap');
    const startsInput = document.getElementById('scheduled-game-starts');
    const summaryEl = document.getElementById('scheduled-time-summary');

    if (chosen.key === 'custom') {
        if (customWrap) customWrap.hidden = false;
        if (startsInput && !startsInput.value) {
            startsInput.value = getDefaultScheduledStartValue();
        }
        if (summaryEl) {
            summaryEl.textContent = '';
            summaryEl.hidden = true;
        }
    } else {
        if (customWrap) customWrap.hidden = true;
        if (startsInput && chosen.date) {
            startsInput.value = formatLocalDateTimeInput(chosen.date);
        }
        if (summaryEl) {
            summaryEl.textContent = formatScheduledSummaryLine(startsInput?.value || '');
            summaryEl.hidden = false;
        }
    }
}

function toggleScheduledGameExtra(forceOpen = null) {
    const wrap = document.getElementById('scheduled-game-extra-wrap');
    const toggleBtn = document.getElementById('scheduled-game-extra-toggle');
    if (!wrap) return;
    const shouldOpen = forceOpen === null ? wrap.hidden : Boolean(forceOpen);
    wrap.hidden = !shouldOpen;
    if (toggleBtn) {
        toggleBtn.classList.toggle('is-open', shouldOpen);
        toggleBtn.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
    }
}

function renderScheduledGameCarousel(selectedId, disabled = false) {
    const carousel = document.getElementById('scheduled-game-carousel');
    if (!carousel || !Array.isArray(window.AVAILABLE_GAMES)) return;

    carousel.classList.toggle('is-disabled', Boolean(disabled));
    carousel.innerHTML = window.AVAILABLE_GAMES.map(game => {
        const isSelected = game.id === selectedId;
        const iconBg = game.bgColor || 'var(--app-accent-soft)';
        const iconColor = game.color || 'var(--app-accent-ink, var(--app-accent))';
        return `
            <button type="button" class="btn-unstyled scheduled-game-pill ${isSelected ? 'is-selected' : ''}"
                role="radio" aria-checked="${isSelected ? 'true' : 'false'}"
                data-game-id="${roomSafeHtml(game.id)}"
                ${disabled ? 'disabled' : ''}>
                <span class="scheduled-game-pill-check" aria-hidden="true"><i class="bi bi-check-lg"></i></span>
                <span class="scheduled-game-pill-icon" style="--game-icon-bg: ${iconBg}; --game-icon-color: ${iconColor};">
                    <i class="bi ${roomSafeHtml(game.icon || 'bi-controller')}" aria-hidden="true"></i>
                </span>
                <span class="scheduled-game-pill-name">${roomSafeHtml(game.name || game.id)}</span>
            </button>
        `;
    }).join('');

    if (!disabled) {
        carousel.querySelectorAll('.scheduled-game-pill').forEach(btn => {
            btn.addEventListener('click', () => {
                selectScheduledGameType(btn.dataset.gameId);
                if (window.ThemeManager?.triggerHaptic) {
                    window.ThemeManager.triggerHaptic('selection');
                }
            });
        });
    }
}

function renderScheduledTimeChips(activeKey = 'in_1h') {
    const chipsWrap = document.getElementById('scheduled-time-chips');
    if (!chipsWrap) return;
    const presets = buildScheduledTimePresets();
    chipsWrap.innerHTML = presets.map(p => `
        <button type="button" class="btn-unstyled scheduled-time-chip ${p.key === activeKey ? 'is-selected' : ''}"
            role="radio" aria-checked="${p.key === activeKey ? 'true' : 'false'}"
            data-preset-key="${p.key}">
            ${roomSafeHtml(p.label)}
        </button>
    `).join('');

    chipsWrap.querySelectorAll('.scheduled-time-chip').forEach(btn => {
        btn.addEventListener('click', () => {
            selectScheduledTimePreset(btn.dataset.presetKey, presets);
            if (window.ThemeManager?.triggerHaptic) {
                window.ThemeManager.triggerHaptic('selection');
            }
        });
    });

    selectScheduledTimePreset(activeKey, presets);
}

function resetScheduledGameModalMode() {
    const editIdInput = document.getElementById('scheduled-game-edit-id');
    const titleEl = document.getElementById('scheduled-game-modal-title');
    const submitBtn = document.getElementById('scheduled-game-submit');
    const select = document.getElementById('scheduled-game-type');
    const titleInput = document.getElementById('scheduled-game-title');
    const minInput = document.getElementById('scheduled-game-min-players');
    const maxInput = document.getElementById('scheduled-game-max-players');
    const descriptionInput = document.getElementById('scheduled-game-description');
    const editHint = document.getElementById('scheduled-game-edit-hint');
    const extraSection = document.getElementById('scheduled-extra-section');

    _scheduledCustomPlayersTouched = false;
    if (editIdInput) editIdInput.value = '';
    if (titleEl) titleEl.innerText = 'Запланировать игру';
    if (submitBtn) submitBtn.innerText = 'Запланировать';
    if (select) select.disabled = false;
    if (titleInput) titleInput.disabled = false;
    if (minInput) minInput.disabled = false;
    if (maxInput) maxInput.disabled = false;
    if (descriptionInput) descriptionInput.disabled = false;
    if (editHint) editHint.hidden = true;
    if (extraSection) extraSection.hidden = false;
    toggleScheduledGameExtra(false);
}

function populateScheduledGameForm(defaultGameType = null) {
    resetScheduledGameModalMode();

    const targetGameId = defaultGameType || window.selectedGameId || window.AVAILABLE_GAMES?.[0]?.id || 'bunker';
    const select = document.getElementById('scheduled-game-type');
    if (select && Array.isArray(window.AVAILABLE_GAMES)) {
        select.innerHTML = window.AVAILABLE_GAMES
            .map(game => `<option value="${roomSafeHtml(game.id)}">${roomSafeHtml(game.name || game.id)}</option>`)
            .join('');
        select.value = targetGameId;
    }

    renderScheduledGameCarousel(targetGameId, false);
    selectScheduledGameType(targetGameId);
    renderScheduledTimeChips('in_1h');

    const titleInput = document.getElementById('scheduled-game-title');
    const descriptionInput = document.getElementById('scheduled-game-description');
    if (titleInput) titleInput.value = '';
    if (descriptionInput) descriptionInput.value = '';

    const startsInput = document.getElementById('scheduled-game-starts');
    if (startsInput && !startsInput.dataset.summaryBound) {
        startsInput.dataset.summaryBound = '1';
        startsInput.addEventListener('input', () => {
            const summaryEl = document.getElementById('scheduled-time-summary');
            if (summaryEl) summaryEl.textContent = formatScheduledSummaryLine(startsInput.value);
        });
    }

    const minInput = document.getElementById('scheduled-game-min-players');
    const maxInput = document.getElementById('scheduled-game-max-players');
    [minInput, maxInput].forEach(el => {
        if (el && !el.dataset.touchedBound) {
            el.dataset.touchedBound = '1';
            el.addEventListener('input', () => { _scheduledCustomPlayersTouched = true; });
        }
    });
}

function openScheduledGameModal(gameType = null) {
    populateScheduledGameForm(gameType);
    const modalEl = document.getElementById('scheduledGameModal');
    if (modalEl && window.bootstrap?.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    } else if (window.showModal) {
        window.showModal('scheduledGameModal');
    }
}

function rescheduleScheduledGame(id) {
    const game = currentScheduledGamesById.get(Number(id));
    if (!game) {
        if (window.showToast) window.showToast('Не удалось открыть перенос', 'error');
        return;
    }
    if (game.status !== 'scheduled') {
        if (window.showToast) window.showToast('Эту игру уже нельзя перенести', 'warning');
        return;
    }

    populateScheduledGameForm(game.game_type);

    const editIdInput = document.getElementById('scheduled-game-edit-id');
    const titleEl = document.getElementById('scheduled-game-modal-title');
    const submitBtn = document.getElementById('scheduled-game-submit');
    const select = document.getElementById('scheduled-game-type');
    const titleInput = document.getElementById('scheduled-game-title');
    const startsInput = document.getElementById('scheduled-game-starts');
    const minInput = document.getElementById('scheduled-game-min-players');
    const maxInput = document.getElementById('scheduled-game-max-players');
    const descriptionInput = document.getElementById('scheduled-game-description');
    const editHint = document.getElementById('scheduled-game-edit-hint');

    if (editIdInput) editIdInput.value = String(game.id || id);
    if (titleEl) titleEl.innerText = 'Перенести игру';
    if (submitBtn) submitBtn.innerText = 'Перенести';
    if (editHint) editHint.hidden = false;
    if (select) {
        select.value = game.game_type || select.value;
        select.disabled = true;
    }
    renderScheduledGameCarousel(game.game_type || select?.value || '', true);
    if (titleInput) {
        titleInput.value = game.title || '';
        titleInput.disabled = true;
    }
    if (startsInput) startsInput.value = getScheduledInputDateValue(game.starts_at) || getDefaultScheduledStartValue();
    renderScheduledTimeChips('custom');
    if (startsInput) startsInput.value = getScheduledInputDateValue(game.starts_at) || getDefaultScheduledStartValue();
    const summaryEl = document.getElementById('scheduled-time-summary');
    if (summaryEl && startsInput) summaryEl.textContent = formatScheduledSummaryLine(startsInput.value);
    if (minInput) {
        minInput.value = game.min_players || 2;
        minInput.disabled = true;
    }
    if (maxInput) {
        maxInput.value = game.max_players || 8;
        maxInput.disabled = true;
    }
    if (descriptionInput) {
        descriptionInput.value = game.description || '';
        descriptionInput.disabled = true;
    }
    const extraSection = document.getElementById('scheduled-extra-section');
    if (extraSection) extraSection.hidden = true;

    const modalEl = document.getElementById('scheduledGameModal');
    if (modalEl && window.bootstrap?.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    } else if (window.showModal) {
        window.showModal('scheduledGameModal');
    }
}

function showScheduledGameCreatedConfirmation(scheduledGameId) {
    const share = () => {
        if (typeof window.shareScheduledGameInvite === 'function') {
            window.shareScheduledGameInvite(scheduledGameId);
            return;
        }

        showScheduledFeedback(
            'Приглашение недоступно',
            'Кнопка приглашения появится на карточке игры после обновления списка.',
            'warning'
        );
    };

    if (typeof window.showConfirmation === 'function') {
        window.showConfirmation(
            'Игра собрана',
            'Теперь пригласи друзей, чтобы они могли записаться.',
            share,
            { confirmText: 'Пригласить игроков', cancelText: 'Позже' }
        );
        return;
    }

    if (window.showAlert) {
        window.showAlert('Игра собрана', 'Теперь пригласи друзей, чтобы они могли записаться.', 'success');
    }
}

async function createScheduledGame() {
    if (isScheduledGameSubmitPending) return;

    const editId = document.getElementById('scheduled-game-edit-id')?.value || '';
    const gameType = document.getElementById('scheduled-game-type')?.value || window.selectedGameId || '';
    const rawTitle = String(document.getElementById('scheduled-game-title')?.value || '').trim();
    const selectedGameObj = Array.isArray(window.AVAILABLE_GAMES)
        ? window.AVAILABLE_GAMES.find(g => g && g.id === gameType)
        : null;
    const title = rawTitle || selectedGameObj?.name || 'Открытая игра';
    const startsAtRaw = document.getElementById('scheduled-game-starts')?.value || '';
    let startsAt = startsAtRaw;
    if (startsAtRaw) {
        const parsedStart = new Date(startsAtRaw);
        if (!Number.isNaN(parsedStart.getTime())) {
            startsAt = parsedStart.toISOString();
        }
    }
    const minPlayers = document.getElementById('scheduled-game-min-players')?.value || 2;
    const maxPlayers = document.getElementById('scheduled-game-max-players')?.value || 8;
    const description = document.getElementById('scheduled-game-description')?.value || '';

    const payload = {
        action: editId ? 'reschedule_scheduled_game' : 'create_scheduled_game',
        game_type: gameType,
        title,
        starts_at: startsAt,
        min_players: minPlayers,
        max_players: maxPlayers,
        description
    };
    if (editId) payload.scheduled_game_id = editId;

    const submitBtn = document.getElementById('scheduled-game-submit');
    const originalSubmitText = submitBtn?.innerText || (editId ? 'Перенести' : 'Собрать игру');
    isScheduledGameSubmitPending = true;
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerText = editId ? 'Переносим...' : 'Собираем...';
    }

    try {
        const res = await window.apiRequest(payload);

        if (res?.status !== 'ok') {
            const message = res?.message || 'Не удалось сохранить игру';
            if (window.showAlert) {
                window.showAlert('Не получилось', message, 'warning');
            } else if (window.showToast) {
                window.showToast(message, 'warning');
            }
            return;
        }

        const modalEl = document.getElementById('scheduledGameModal');
        if (modalEl && window.bootstrap?.Modal) {
            bootstrap.Modal.getOrCreateInstance(modalEl).hide();
        } else if (window.closeModal) {
            window.closeModal('scheduledGameModal');
        }

        resetScheduledGameModalMode();
        if (editId) {
            if (window.showToast) window.showToast('Игра обновлена', 'success');
            await switchRoomsMode('scheduled');
        } else {
            await switchRoomsMode('scheduled');
            showScheduledGameCreatedConfirmation(Number(res.scheduled_game_id || 0));
        }
    } finally {
        isScheduledGameSubmitPending = false;
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerText = originalSubmitText;
        }
    }
}

async function resolveScheduledDeepLinkGames(games) {
    const targetId = Number(window.pendingScheduledGameDeepLinkId || 0);
    if (!targetId || games.some(game => Number(game.id) === targetId)) return games;
    const target = await window.apiRequest({
        action: 'get_scheduled_games', scheduled_game_id: targetId
    });
    if (!target || target.status !== 'ok') throw new Error('Scheduled lookup failed');
    return [...games, ...(Array.isArray(target.games) ? target.games : [])];
}

async function loadScheduledGames() {
    const container = document.getElementById('scheduled-games-list');
    if (!container || isScheduledGamesLoading) return;

    isScheduledGamesLoading = true;
    container.innerHTML = '<p class="text-center text-muted small py-4">Загружаем расписание...</p>';

    let res;
    try {
        res = await window.apiRequest({ action: 'get_scheduled_games' });
        if (res?.status === 'ok') {
            res.games = await resolveScheduledDeepLinkGames(Array.isArray(res.games) ? res.games : []);
        }
    } catch (error) {
        res = null;
    } finally {
        isScheduledGamesLoading = false;
    }
    currentScheduledGamesById = new Map();

    const getScheduledHeaderHtml = (withAction = true) => `
        <div class="public-rooms-header rooms-list-header d-flex align-items-center justify-content-between mb-2">
            <div class="rooms-list-title">Сегодня и позже</div>
            ${withAction ? `<button onclick="openScheduledGameModal()" class="btn-unstyled rooms-list-action-pill">
                <i class="bi bi-plus-lg" aria-hidden="true"></i><span>Собери игру</span>
            </button>` : ''}
        </div>
    `;

    if (!res || res.status !== 'ok') {
        container.innerHTML = `
            ${getScheduledHeaderHtml(false)}
            <div class="scheduled-game-card rooms-empty-card text-center">
                <div class="rooms-empty-icon text-primary"><i class="bi bi-calendar-x"></i></div>
                <div class="rooms-empty-title">Расписание временно недоступно</div>
                <div class="rooms-empty-text">Можно создать открытую игру или попробовать позже.</div>
                <div class="rooms-empty-actions">
                    <button class="btn btn-outline-primary rounded-pill px-4" onclick="switchRoomsMode('live')">Сейчас</button>
                </div>
            </div>
        `;
        return;
    }

    if (!Array.isArray(res.games) || res.games.length === 0) {
        consumePendingScheduledDeepLink([], container);
        container.innerHTML = `
            ${getScheduledHeaderHtml(false)}
            <div class="scheduled-game-card rooms-empty-card text-center">
                <div class="rooms-empty-icon text-primary"><i class="bi bi-calendar-plus"></i></div>
                <div class="rooms-empty-title">Пока игр по расписанию нет</div>
                <div class="rooms-empty-text">Создайте игру на вечер — другие смогут увидеть её здесь.</div>
                <div class="rooms-empty-actions">
                    <button class="btn btn-primary rounded-pill px-4" onclick="openScheduledGameModal()">Собери игру</button>
                </div>
            </div>
        `;
        return;
    }

    currentScheduledGamesById = new Map();
    container.innerHTML = getScheduledHeaderHtml();
    const sortedGames = [...res.games].sort((a, b) => {
        const aLive = a.status === 'live' ? 1 : 0;
        const bLive = b.status === 'live' ? 1 : 0;
        if (aLive !== bLive) return bLive - aLive;

        const aSubscribed = Number(a.is_subscribed || 0) === 1 ? 1 : 0;
        const bSubscribed = Number(b.is_subscribed || 0) === 1 ? 1 : 0;
        if (aSubscribed !== bSubscribed) return bSubscribed - aSubscribed;

        return new Date(String(a.starts_at || '').replace(' ', 'T')).getTime()
            - new Date(String(b.starts_at || '').replace(' ', 'T')).getTime();
    });

    sortedGames.forEach(game => {
        currentScheduledGamesById.set(Number(game.id), game);
        const meta = getPublicRoomGameMeta(game.game_type);
        const title = roomSafeHtml(game.title || meta.name);
        const isHost = Number(game.is_host || 0) === 1
            || (window.globalUser && Number(game.host_id) === Number(window.globalUser.id));
        const description = roomSafeHtml(getScheduledDescriptionText(game, isHost));
        const hostName = roomSafeHtml(game.host_name || 'Хост');
        const startText = roomSafeHtml(getScheduledGameDateText(game.starts_at));
        const statusText = roomSafeHtml(getScheduledGameStatusText(game.status, game.starts_at));
        const subscribersCount = Number(game.subscribers_count || 0);
        const maxPlayers = Number(game.max_players || 0);
        const minPlayers = Number(game.min_players || 1);
        const spotsLeft = Number(game.spots_left || 0);
        const isSubscribed = Number(game.is_subscribed || 0) === 1;
        const signupText = roomSafeHtml(getScheduledSignupText(subscribersCount, maxPlayers));
        const readinessText = roomSafeHtml(getScheduledReadinessText(subscribersCount, minPlayers));
        const isLive = game.status === 'live';
        const canOpen = canOpenScheduledGame(game.starts_at);
        const hasRealSubscribers = Math.max(0, subscribersCount - 1) > 0;
        const subscribedBadge = isSubscribed
            ? '<span class="scheduled-game-badge scheduled-game-subscribed">Вы записаны</span>'
            : '';
        const liveBadge = isLive
            ? `<span class="scheduled-game-badge scheduled-game-status">${statusText}</span>`
            : '';
        let primaryAction = '';
        let secondaryAction = '';
        if (isLive) {
            primaryAction = game.room_code
                ? `<button type="button" class="btn btn-sm btn-primary rounded-pill px-3" onclick="joinScheduledGameRoom('${roomSafeHtml(game.room_code)}')">Войти</button>`
                : `<span class="scheduled-game-disabled-action">Игра открывается</span>`;
            if (isHost && hasRealSubscribers) {
                secondaryAction = `<button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" onclick="sendScheduledGameManualReminder(${Number(game.id)})">Напомнить</button>`;
            }
        } else if (isHost) {
            primaryAction = canOpen
                ? `<button type="button" class="btn btn-sm btn-primary rounded-pill px-3" onclick="openScheduledGame(${Number(game.id)})">Открыть</button>`
                : `<span class="scheduled-game-disabled-action" aria-disabled="true">Можно открыть за 5 минут до старта</span>`;
            secondaryAction = `<button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" onclick="rescheduleScheduledGame(${Number(game.id)})">Перенести игру</button>${hasRealSubscribers ? `<button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" onclick="sendScheduledGameManualReminder(${Number(game.id)})">Напомнить</button>` : ''}<button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-3" onclick="cancelScheduledGame(${Number(game.id)})">Отменить игру</button>`;
        } else {
            primaryAction = spotsLeft <= 0 && !isSubscribed
                ? `<span class="scheduled-game-disabled-action">Мест нет</span>`
                : (isSubscribed
                    ? ''
                    : `<button type="button" class="btn btn-sm btn-primary rounded-pill px-3" onclick="subscribeScheduledGame(${Number(game.id)})">Записаться</button>`);
            secondaryAction = isSubscribed
                ? `<button type="button" class="scheduled-game-text-action" onclick="unsubscribeScheduledGame(${Number(game.id)})">Отменить запись</button>`
                : '';
        }

        const div = document.createElement('div');
        div.className = 'scheduled-game-card mb-3';
        div.dataset.scheduledGameId = String(game.id);
        div.innerHTML = `
            <div class="scheduled-game-main">
                <div class="scheduled-game-icon" style="--game-icon-bg:${meta.bgColor}; --game-icon-color:${meta.color};">
                    <i class="bi ${meta.icon}"></i>
                </div>
                <div class="min-w-0 flex-grow-1">
                    <div class="scheduled-game-head">
                        <div class="scheduled-game-title">${title}</div>
                        <div class="scheduled-game-head-badges">
                            ${subscribedBadge}
                            ${liveBadge}
                        </div>
                    </div>
                    <div class="scheduled-game-desc">${description}</div>
                    <div class="scheduled-game-meta-stack">
                        <div class="scheduled-game-meta-line">
                            <span><i class="bi bi-calendar-event"></i>${startText}</span>
                            <span><i class="bi bi-controller"></i>${roomSafeHtml(meta.name)}</span>
                        </div>
                        <div class="scheduled-game-meta-line scheduled-game-meta-secondary">
                            <span><i class="bi bi-people"></i>${signupText}</span>
                            <span><i class="bi bi-check-circle"></i>${readinessText}</span>
                        </div>
                        <div class="scheduled-game-meta-line scheduled-game-meta-host">
                            <span><i class="bi bi-person-circle"></i>Хост: ${hostName}</span>
                        </div>
                    </div>
                    <div class="scheduled-game-actions">
                        ${primaryAction}
                        ${secondaryAction}
                    </div>
                </div>
            </div>
        `;
        container.appendChild(div);
    });

    consumePendingScheduledDeepLink(sortedGames, container);
}

async function subscribeScheduledGame(id) {
    const res = await window.apiRequest({ action: 'subscribe_scheduled_game', scheduled_game_id: id });
    if (res?.status === 'ok') {
        if (window.showToast) window.showToast('Вы записались на игру', 'success');
        loadScheduledGames();
    }
}

async function unsubscribeScheduledGame(id) {
    const res = await window.apiRequest({ action: 'unsubscribe_scheduled_game', scheduled_game_id: id });
    if (res?.status === 'ok') {
        if (window.showToast) window.showToast('Запись отменена', 'info');
        loadScheduledGames();
    }
}

async function openScheduledGame(id) {
    const game = currentScheduledGamesById.get(Number(id));
    const run = async () => {
        const res = await window.apiRequest({ action: 'open_scheduled_game', scheduled_game_id: id });
        if (res?.status === 'ok') {
            if (res.warning && window.showToast) window.showToast(res.warning, 'warning');
            if (res.room_code && typeof window.checkState === 'function') {
                await window.checkState();
                return;
            }
            loadScheduledGames();
        }
    };

    const subscribersCount = Number(game?.subscribers_count || 0);
    const minPlayers = Number(game?.min_players || 1);
    if (subscribersCount < minPlayers && typeof window.showConfirmation === 'function') {
        window.showConfirmation(
            'Открыть игру?',
            'Минимум игроков ещё не набран. Игру всё равно можно открыть.',
            run,
            { confirmText: 'Открыть' }
        );
        return;
    }

    await run();
}

async function joinScheduledGameRoom(roomCode) {
    if (!roomCode) return;
    if (isJoinRoomPending) return;

    isJoinRoomPending = true;
    setPollingSuspended(true);
    try {
        const res = await window.apiRequest({ action: 'join_room', room_code: roomCode, password: '' });
        if (res?.status === 'ok') {
            if (typeof window.checkState === 'function') {
                await window.checkState();
            }
            return;
        }

        const message = String(res?.message || '');
        if (message.includes('Комната не найдена')) {
            if (window.showAlert) {
                window.showAlert('Игра уже закрыта', 'Эта запланированная игра больше недоступна.', 'warning');
            }
            loadScheduledGames();
            return;
        }

        if (window.showAlert) {
            window.showAlert('Ошибка', message || 'Не удалось войти в комнату', 'error');
        }
    } finally {
        setPollingSuspended(false);
        isJoinRoomPending = false;
    }
}

async function cancelScheduledGame(id) {
    const run = async () => {
        const res = await window.apiRequest({ action: 'cancel_scheduled_game', scheduled_game_id: id });
        if (res?.status === 'ok') {
            if (window.showToast) window.showToast('Игра отменена', 'info');
            loadScheduledGames();
        }
    };

    if (typeof window.showConfirmation === 'function') {
        window.showConfirmation('Отменить игру?', 'Игроки больше не увидят её в расписании.', run, {
            confirmText: 'Отменить игру',
            cancelText: 'Не отменять',
            isDanger: true
        });
    } else {
        await run();
    }
}

async function sendScheduledGameManualReminder(id) {
    const res = await window.apiRequest({ action: 'send_scheduled_game_manual_reminder', scheduled_game_id: id });
    if (res?.status === 'ok') {
        const sentCount = Number(res.sent_count || 0);
        const skippedCount = Number(res.skipped_count || 0);
        const recipientCount = Number(res.recipient_count || 0);
        const partial = sentCount > 0 && sentCount < recipientCount;
        let message = partial ? `Отправлено ${sentCount} из ${recipientCount}`
            : (res.message || `Напоминание отправлено: ${sentCount} игрокам`);
        if (skippedCount > 0) {
            message += `, пропущено: ${skippedCount}`;
        }
        showScheduledFeedback(partial ? 'Отправлено частично' : 'Напоминание отправлено', message, partial ? 'warning' : 'success');
        return;
    }

    showScheduledFeedback('Не получилось', res?.message || 'Не удалось отправить напоминание', 'warning');
}

// === POLLING ===

function startPolling() {
    if (document.hidden) return;
    if (pollInterval) return;
    pollInterval = setInterval(() => {
        if (document.hidden) {
            stopPolling();
            return;
        }
        if (window.__pgSuspendPolling || window.RoomRealtime?.skipPoll()) return;
        if (typeof window.checkState === 'function') window.checkState();
    }, 3000);
}

function stopPolling() {
    window.RoomRealtime?.stop();
    if (pollInterval) {
        clearInterval(pollInterval);
        pollInterval = null;
    }
}

// === RENDERING ===

let isToggleReadyPending = false;
let isAddBotsAndStartPending = false;

async function toggleRoomReady() {
    if (isToggleReadyPending || window.isHost) return;
    if (typeof window.apiRequest !== 'function') return;

    const btn = document.getElementById('btn-guest-ready');
    const myId = Number(window.globalUser?.id || 0);
    const players = Array.isArray(window.currentGamePlayers) ? window.currentGamePlayers : [];
    const me = players.find(p => Number(p.id) === myId);
    const prevReady = Number(me?.is_ready || 0) === 1;
    const nextReady = !prevReady;

    isToggleReadyPending = true;
    if (me) me.is_ready = nextReady ? 1 : 0;
    updateGuestReadyButtonUI(nextReady);
    if (window.LobbyStage && _lastLobbyState) {
        window.LobbyStage.update({
            players,
            isHost: false,
            gameId: window.selectedGameId || _lastLobbyState.room?.game_type || 'lobby',
            myUserId: myId,
            isTester: Boolean(window.globalUser?.is_tester),
            room: _lastLobbyState.room || window.currentRoomState || {}
        });
    }
    if (window.ThemeManager?.triggerHaptic) {
        window.ThemeManager.triggerHaptic('impact', 'light');
    }

    try {
        const res = await window.apiRequest({
            action: 'toggle_room_ready',
            is_ready: nextReady ? '1' : '0'
        });
        if (res && res.status === 'ok') {
            const serverReady = Number(res.is_ready) === 1;
            if (me) me.is_ready = serverReady ? 1 : 0;
            updateGuestReadyButtonUI(serverReady);
            if (typeof window.checkState === 'function') {
                window.checkState({ force: true });
            }
        } else {
            if (me) me.is_ready = prevReady ? 1 : 0;
            updateGuestReadyButtonUI(prevReady);
            if (window.showToast && res?.message) {
                window.showToast(res.message, 'warning');
            }
        }
    } catch (e) {
        if (me) me.is_ready = prevReady ? 1 : 0;
        updateGuestReadyButtonUI(prevReady);
    } finally {
        isToggleReadyPending = false;
        if (btn) btn.disabled = false;
    }
}

function updateGuestReadyButtonUI(isReady) {
    const btn = document.getElementById('btn-guest-ready');
    if (!btn) return;
    if (isReady) {
        btn.classList.add('is-ready');
        btn.textContent = 'Вы готовы ✓ · ждём старт';
        btn.setAttribute('aria-pressed', 'true');
    } else {
        btn.classList.remove('is-ready');
        btn.textContent = 'Я готов';
        btn.setAttribute('aria-pressed', 'false');
    }
}

async function addBotsAndStart(neededCount, gameId) {
    if (isAddBotsAndStartPending || !window.isHost) return;
    if (typeof window.apiRequest !== 'function') return;

    const needed = Math.max(1, Math.min(8, Number(neededCount || 1)));
    const startBtn = document.getElementById('btn-start-game');
    const prevText = startBtn ? startBtn.textContent : '';
    isAddBotsAndStartPending = true;
    if (startBtn) {
        startBtn.disabled = true;
        startBtn.textContent = needed === 1 ? 'Добавляем бота...' : 'Добавляем ботов...';
    }

    try {
        for (let i = 0; i < needed; i++) {
            const addRes = await window.apiRequest({
                action: 'add_bot',
                difficulty: 'medium'
            });
            if (!addRes || addRes.status !== 'ok') {
                if (window.showToast) {
                    window.showToast(addRes?.message || 'Не удалось добавить бота', 'warning');
                }
                return;
            }
        }
        if (typeof window.startGame === 'function') {
            await window.startGame(gameId || window.selectedGameId);
        }
    } finally {
        isAddBotsAndStartPending = false;
        if (startBtn) {
            startBtn.disabled = false;
            if (prevText) startBtn.textContent = prevText;
        }
    }
}

function formatMissingPlayersLabel(needed) {
    const n = Math.max(1, Number(needed || 1));
    if (n === 1) return 'Нужен ещё 1 игрок';
    if (n >= 2 && n <= 4) return `Нужно ещё ${n} игрока`;
    return `Нужно ещё ${n} игроков`;
}

function renderLobby(res) {
    if (typeof window.document === 'undefined') return;
    document.body.classList.remove('wordclash-active'); // Cleanup WordClash state
    if (typeof window.cleanupBlokusLifecycle === 'function') {
        window.cleanupBlokusLifecycle();
    }

    _lastLobbyState = res;
    const codeDisplay = document.getElementById('room-code-display');
    if (codeDisplay) codeDisplay.innerText = res.room.room_code;

    window.currentRoomState = res.room;
    window.currentRoomInviteToken = res.room.invite_token || window.currentRoomInviteToken || '';
    window.currentRoomStatus = res.room.status || 'waiting';
    const isHost = res.is_host == 1;
    const players = Array.isArray(res.players) ? res.players : [];
    const myUserId = Number(res.user?.id || window.globalUser?.id || 0);
    const selectedGameId = window.selectedGameId || res.room?.game_type || 'lobby';
    const currentGame = window.AVAILABLE_GAMES ? window.AVAILABLE_GAMES.find(g => g.id === selectedGameId) : null;

    updateRoomHeaderUI(res.room, isHost);

    // Mount / update modular LobbyStage
    const stageRoot = document.getElementById('lobby-stage-root');
    if (stageRoot && window.LobbyStage) {
        window.LobbyStage.update({
            players,
            isHost,
            gameId: selectedGameId,
            myUserId,
            isTester: Boolean(res.user?.is_tester || window.globalUser?.is_tester),
            room: res.room
        });
    } else {
        renderPlayerList(players, 'players-list');
    }

    const hostControls = document.getElementById('host-controls');
    const guestReadyControls = document.getElementById('guest-ready-controls');
    const hostReadinessHint = document.getElementById('host-readiness-hint');

    const gameNameDisplay = document.getElementById('selected-game-name');
    if (gameNameDisplay) gameNameDisplay.innerText = currentGame ? currentGame.name : 'Выбрать игру';

    // Update Icon
    const gameIconBg = document.getElementById('selected-game-icon-bg');
    const gameIcon = document.getElementById('selected-game-icon');

    if (currentGame) {
        if (gameIconBg) {
            gameIconBg.style.removeProperty('background');
            gameIconBg.style.removeProperty('color');
            gameIconBg.style.setProperty('--game-icon-bg', currentGame.bgColor || 'var(--bg-secondary)');
            gameIconBg.style.setProperty('--game-icon-color', currentGame.color || 'var(--text-main)');
        }
        if (gameIcon) gameIcon.className = `bi ${currentGame.icon || 'bi-controller'}`;
    } else {
        if (gameIconBg) {
            gameIconBg.style.removeProperty('background');
            gameIconBg.style.removeProperty('color');
            gameIconBg.style.removeProperty('--game-icon-bg');
            gameIconBg.style.removeProperty('--game-icon-color');
        }
        if (gameIcon) gameIcon.className = 'bi bi-lightning-fill';
    }

    const gameMeta = document.getElementById('selected-game-meta');
    if (gameMeta && currentGame) {
        const parts = [];
        if (currentGame.stats?.players) parts.push(`${currentGame.stats.players} игроков`);
        if (currentGame.stats?.time) parts.push(currentGame.stats.time);
        gameMeta.innerText = parts.join(' · ');
    }

    const gameCard = document.getElementById('room-game-setting-card');
    const gameAction = document.getElementById('game-setting-action');
    const gameCaption = document.getElementById('game-setting-caption');

    const bounds = window.LobbyStage?.parseGameBounds
        ? window.LobbyStage.parseGameBounds(selectedGameId)
        : { minPlayers: 2, maxPlayers: 8, botLimit: 0, supportsBots: false };

    if (isHost) {
        if (gameCard) {
            gameCard.setAttribute('data-bs-toggle', 'modal');
            gameCard.setAttribute('data-bs-target', '#gameSelectorModal');
            gameCard.style.cursor = 'pointer';
        }
        if (gameAction) gameAction.style.display = 'flex';
        if (gameCaption) gameCaption.innerText = 'Выбранная игра';

        if (hostControls) hostControls.style.display = 'block';
        if (guestReadyControls) guestReadyControls.style.display = 'none';

        if (window.AVAILABLE_GAMES) {
            renderGameSelectorUI(res);
        }

        const startBtn = document.getElementById('btn-start-game');
        const needed = Math.max(0, bounds.minPlayers - players.length);
        const humanGuests = players.filter(p => Number(p.is_host) !== 1 && Number(p.is_bot) !== 1);
        const readyGuests = humanGuests.filter(p => Number(p.is_ready) === 1);

        if (hostReadinessHint) {
            if (needed === 0 && humanGuests.length > 0) {
                hostReadinessHint.textContent = readyGuests.length === humanGuests.length
                    ? 'Все гости готовы'
                    : `Гости готовы: ${readyGuests.length} из ${humanGuests.length}`;
                hostReadinessHint.hidden = false;
            } else {
                hostReadinessHint.hidden = true;
                hostReadinessHint.textContent = '';
            }
        }

        if (startBtn) {
            startBtn.classList.remove('is-waiting-players', 'is-bot-assist');
            if (needed === 0) {
                startBtn.textContent = 'Начать игру';
                startBtn.onclick = () => {
                    if (typeof window.startGame === 'function') window.startGame(window.selectedGameId);
                };
            } else if (bounds.supportsBots && (players.length + needed) <= bounds.botLimit) {
                startBtn.classList.add('is-bot-assist');
                startBtn.textContent = needed === 1
                    ? 'Добавить бота и начать'
                    : `Добавить ботов (${needed}) и начать`;
                startBtn.onclick = () => addBotsAndStart(needed, selectedGameId);
            } else {
                startBtn.classList.add('is-waiting-players');
                startBtn.textContent = formatMissingPlayersLabel(needed);
                startBtn.onclick = () => openQrModal();
            }
        }
    } else {
        if (gameCard) {
            gameCard.removeAttribute('data-bs-toggle');
            gameCard.removeAttribute('data-bs-target');
            gameCard.style.cursor = 'default';
        }
        if (gameAction) gameAction.style.display = 'none';
        if (gameCaption) gameCaption.innerText = 'Выбрано ведущим';

        if (hostControls) hostControls.style.display = 'none';
        if (guestReadyControls) guestReadyControls.style.display = 'block';

        const me = players.find(p => Number(p.id) === myUserId);
        updateGuestReadyButtonUI(Number(me?.is_ready || 0) === 1);
    }
}

function renderPlayerList(players, containerId) {
    const currentJson = JSON.stringify(players) + (window.selectedGameId || '');
    if (currentJson === lastPlayersJson) return;
    lastPlayersJson = currentJson;

    const list = document.getElementById(containerId);
    if (!list) return;
    list.innerHTML = '';

    const countEl = document.getElementById('players-count');
    if (countEl) countEl.innerText = players.length;

    const maxCountEl = document.getElementById('players-max-count');
    if (maxCountEl) {
        const sg = window.AVAILABLE_GAMES?.find(g => g.id === window.selectedGameId);
        const maxP = sg?.stats?.players?.split('-')?.[1] || sg?.stats?.players;
        maxCountEl.innerText = maxP ? ` / ${maxP}` : '';
    }

    const amIHost = window.isHost;

    players.forEach(p => {
        const div = document.createElement('div');
        div.className = 'player-grid-item';

        const avatarHtml = typeof window.renderAvatar === 'function' ? window.renderAvatar(p, 'md', false, true) : '';

        // Professional Icon (Star) as requested by user
        const crown = p.is_host == 1 ?
            '<div class="host-crown"><i class="bi bi-star-fill"></i></div>' : '';

        let botBadge = '';
        if (p.is_bot == 1) {
            const difficulty = String(p.bot_difficulty || 'AI').toLowerCase();
            const difficultyLabelMap = {
                easy: 'Лёгкий',
                medium: 'Средний',
                hard: 'Сложный',
                ai: 'AI'
            };
            botBadge = `<div class="player-bot-badge player-bot-badge--${difficulty}">${difficultyLabelMap[difficulty] || 'AI'}</div>`;
        }

        let kickBtn = '';
        if (amIHost && p.is_host != 1) {
            const isBot = p.is_bot == 1;
            const kickAction = isBot
                ? `event.stopPropagation(); if (typeof window.removeBot === 'function') window.removeBot(${p.id});`
                : `event.stopPropagation(); if (typeof window.kickPlayer === 'function') window.kickPlayer(${p.id}, '${window.safeHTML(p.first_name)}');`;
            const kickTitle = isBot ? 'Удалить бота' : 'Исключить игрока';
            kickBtn = `
                <button type="button" class="btn-unstyled host-kick-btn"
                    onclick="${kickAction}"
                    title="${kickTitle}" aria-label="${kickTitle}">
                    <i class="bi bi-x"></i>
                </button>
            `;
        }

        div.innerHTML = `
            <div class="avatar-slot position-relative d-inline-block">
                ${avatarHtml}
                ${crown}
                ${kickBtn}
            </div>
            <div class="player-name">${window.safeHTML(p.custom_name) || window.safeHTML(p.first_name)}</div>
            ${botBadge}
        `;

        if (p.is_bot != 1) {
            div.style.cursor = 'pointer';
            div.setAttribute('role', 'button');
            div.setAttribute('tabindex', '0');
            div.onclick = () => {
                if (typeof window.openUserProfile === 'function') {
                    window.openUserProfile(p.id);
                }
            };
            div.onkeydown = (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    div.click();
                }
            };
        } else if (amIHost) {
            div.style.cursor = 'pointer';
            div.setAttribute('role', 'button');
            div.setAttribute('tabindex', '0');
            div.onclick = () => {
                if (typeof window.removeBot === 'function') window.removeBot(p.id);
            };
            div.onkeydown = (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    div.click();
                }
            };
        }

        list.appendChild(div);
    });

    // Render Empty Slots / Add Bot Button
    const sgId = window.selectedGameId;
    const botCfg = getGameBotConfig(sgId);
    const botLimit = botCfg.supported ? Number(botCfg.maxTotalPlayers || 0) : 0;

    if (amIHost && botLimit > 0 && players.length < botLimit) {
        const div = document.createElement('div');
        div.className = 'player-grid-item';

        div.innerHTML = `
            <div class="add-bot-avatar">
                <i class="bi bi-plus-lg"></i>
            </div>
            <div class="player-name text-muted mt-2" style="font-size: 12px;">Добавить<br>бота</div>
        `;
        if (typeof window.showAddBotModal === 'function') div.onclick = () => window.showAddBotModal();
        list.appendChild(div);
    }
}

// === INVITE & QR LOGIC ===

function getRoomInviteLink(roomCode, inviteToken = '') {
    const publicBotUsername = (typeof window !== 'undefined' && window.PUBLIC_BOT_USERNAME) || 'moodonapp';
    const token = String(inviteToken || window.currentRoomInviteToken || '').trim();
    const code = String(roomCode || window.currentRoomCode || '').trim();
    const param = token || code;
    return `https://t.me/${publicBotUsername}/app?startapp=${encodeURIComponent(param)}`;
}

function openQrModal() {
    const titleEl = document.getElementById('modal-room-code-title');
    const textEl = document.getElementById('modal-room-code-text');
    const qrContainer = document.getElementById('modal-qr-code');

    if (!titleEl || !textEl || !qrContainer) return;

    if (window.safeText) {
        window.safeText('modal-room-code-title', window.currentRoomCode);
        window.safeText('modal-room-code-text', window.currentRoomCode);
    }

    qrContainer.innerHTML = '';

    const inviteLink = getRoomInviteLink(window.currentRoomCode, window.currentRoomInviteToken);

    // Assuming QRCode lib is globally available
    if (typeof QRCode !== 'undefined') {
        new QRCode(qrContainer, {
            text: inviteLink,
            width: 180,
            height: 180,
            colorDark: "#111827",
            colorLight: "#ffffff",
            correctLevel: QRCode.CorrectLevel.H
        });
    }

    const qrModalEl = document.getElementById('qrInviteModal');
    if (qrModalEl && window.bootstrap?.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(qrModalEl).show();
    }
}

let _copyRoomCodeFeedbackTimer = null;

async function copyTextWithFallback(text) {
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch (err) {
            // Fallback below when clipboard API is blocked or unavailable
        }
    }
    try {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.top = '-9999px';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.focus();
        ta.select();
        const ok = document.execCommand('copy');
        document.body.removeChild(ta);
        return ok;
    } catch (err) {
        return false;
    }
}

async function copyRoomCodeOnly(event) {
    if (event) event.stopPropagation();

    const code = String(
        window.currentRoomCode ||
        document.getElementById('room-code-display')?.textContent ||
        document.getElementById('modal-room-code-text')?.textContent ||
        ''
    ).trim();
    if (!code || code === '...') return;

    const copied = await copyTextWithFallback(code);
    if (!copied) {
        if (window.showAlert) {
            window.showAlert('Код комнаты', `Скопируйте код вручную: ${code}`, 'info');
        }
        return;
    }

    if (window.Telegram?.WebApp?.HapticFeedback?.impactOccurred) {
        window.Telegram.WebApp.HapticFeedback.impactOccurred('light');
    } else if (window.Telegram?.WebApp?.HapticFeedback?.notificationOccurred) {
        window.Telegram.WebApp.HapticFeedback.notificationOccurred('success');
    }

    const lobbyBtn = document.getElementById('btn-copy-room-code-lobby');
    const lobbyHint = document.getElementById('room-code-copy-hint');
    const lobbyIcon = document.getElementById('room-code-copy-icon');

    const modalBtn = document.getElementById('btn-copy-room-code-modal');
    const modalLabel = document.getElementById('modal-room-code-copy-label');
    const modalIcon = document.getElementById('modal-room-code-copy-icon');

    if (lobbyBtn) lobbyBtn.classList.add('is-copied');
    if (lobbyHint) lobbyHint.textContent = 'Код скопирован!';
    if (lobbyIcon) {
        lobbyIcon.classList.remove('bi-copy');
        lobbyIcon.classList.add('bi-check-lg');
    }

    if (modalBtn) modalBtn.classList.add('is-copied');
    if (modalLabel) modalLabel.textContent = 'Код скопирован!';
    if (modalIcon) {
        modalIcon.classList.remove('bi-copy');
        modalIcon.classList.add('bi-check-lg');
    }

    if (_copyRoomCodeFeedbackTimer) {
        clearTimeout(_copyRoomCodeFeedbackTimer);
    }
    _copyRoomCodeFeedbackTimer = setTimeout(() => {
        if (lobbyBtn) lobbyBtn.classList.remove('is-copied');
        if (lobbyHint) lobbyHint.textContent = 'Код комнаты';
        if (lobbyIcon) {
            lobbyIcon.classList.remove('bi-check-lg');
            lobbyIcon.classList.add('bi-copy');
        }

        if (modalBtn) modalBtn.classList.remove('is-copied');
        if (modalLabel) modalLabel.textContent = 'Скопировать код';
        if (modalIcon) {
            modalIcon.classList.remove('bi-check-lg');
            modalIcon.classList.add('bi-copy');
        }
        _copyRoomCodeFeedbackTimer = null;
    }, 1500);
}

async function copyInviteLink() {
    const inviteLink = getRoomInviteLink(window.currentRoomCode);
    try {
        await navigator.clipboard.writeText(inviteLink);
        const btn = document.getElementById('btn-copy-invite');
        const icon = document.getElementById('btn-copy-icon');

        if (btn && icon) {
            const originalBg = btn.style.background;

            // Stable feedback: Swap icon and background color only
            icon.classList.remove('bi-link-45deg');
            icon.classList.add('bi-check-lg');
            btn.style.background = "#28a745";

            setTimeout(() => {
                icon.classList.remove('bi-check-lg');
                icon.classList.add('bi-link-45deg');
                btn.style.background = originalBg;
            }, 2000);
        }
    } catch (e) {
        console.error('Failed to copy invite link: ', e);
    }
}


// === QR SCANNER ===

function scanQrCode() {
    if (window.Telegram && window.Telegram.WebApp && window.Telegram.WebApp.showScanQrPopup) {
        window.Telegram.WebApp.showScanQrPopup({
            text: 'Наведите камеру на QR-код комнаты'
        }, (data) => {
            if (!data) return;

            const parsed = extractRoomInviteFromText(data);
            const code = parsed.roomCode || String(data || '').trim();
            const inviteToken = parsed.inviteToken || '';

            // Close popup
            window.Telegram.WebApp.closeScanQrPopup();

            // Fill input
            const input = document.getElementById('join-room-code');
            if (input) {
                input.value = code;
                input.dataset.inviteToken = inviteToken;
                // Visual feedback
                input.style.borderColor = '#28a745';
                setTimeout(() => input.style.borderColor = '', 1000);
            }

            // Auto-join (with inviteToken if scanned link contains inv_...)
            joinRoom(code, '', { inviteToken });

            // Explicitly close the join modal
            if (window.closeModal) window.closeModal('joinModal');

            // Force cleanup of stuck backdrops (Bootstrap issue)
            setTimeout(() => {
                document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
                document.body.classList.remove('modal-open');
                document.body.style.overflow = '';
                document.documentElement.classList.remove('modal-open');
                if (typeof window.syncModalOpenState === 'function') window.syncModalOpenState();
            }, 300);

            return true; // standard callback return
        });
    } else {
        if (window.showAlert) window.showAlert('Ошибка', 'Сканер QR доступен только в Telegram', 'warning');
    }
}

// === INVITE SYSTEM (Moved from app.js) ===

let selectedInviteFriends = new Set();
let inviteModalInstance = null;

async function openInviteModal() {
    const modalEl = document.getElementById('inviteFriendsModal');
    if (!modalEl || !window.bootstrap?.Modal) return;

    // Reset
    selectedInviteFriends.clear();
    const countEl = document.getElementById('invite-count');
    if (countEl) countEl.textContent = '0';

    const sendBtn = document.getElementById('btn-send-invites');
    if (sendBtn) sendBtn.disabled = true;

    const searchInput = document.getElementById('invite-search-input');
    if (searchInput) searchInput.value = '';

    if (!inviteModalInstance) {
        inviteModalInstance = new bootstrap.Modal(modalEl);
    }
    inviteModalInstance.show();

    const container = document.getElementById('invite-friends-list');
    if (container) container.innerHTML = '<div class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary"></div></div>';

    try {
        const res = await window.apiRequest({ action: 'get_friends' });
        if (res.status === 'ok') {
            const friends = res.friends || [];
            if (friends.length === 0) {
                if (container) container.innerHTML = '<p class="text-center text-muted small mt-3">У вас пока нет друзей.</p>';
                return;
            }

            renderInviteList(friends);
            // Save for filtering
            if (container) container.dataset.friends = JSON.stringify(friends);
        }
    } catch (e) {
        if (container) container.innerHTML = '<p class="text-danger text-center">Ошибка загрузки</p>';
    }
}

async function sendToTelegram() {
    const roomCode = String(window.currentRoomCode || '').trim();
    if (!roomCode) {
        if (window.showAlert) window.showAlert('Ошибка', 'Не найден код комнаты', 'error');
        return;
    }

    const inviteLink = getRoomInviteLink(roomCode, window.currentRoomInviteToken);
    const room = window.currentRoomState || {};
    const gameType = (room.game_type && room.game_type !== 'lobby') ? room.game_type : (window.selectedGameId || '');
    const gameName = getHomeCtaGameLabel(gameType);
    const customTitle = String(room.custom_title || '').trim();
    const playersCount = Array.isArray(window.currentGamePlayers) ? window.currentGamePlayers.length : 1;
    const titlePart = gameName
        ? (customTitle ? `${gameName} («${customTitle}»)` : gameName)
        : (customTitle ? `комнату «${customTitle}»` : 'игру в Mood On');
    const text = `Зову в ${titlePart} — за столом уже ${formatPlayersCountRussian(playersCount)}. Заходи!`;
    const url = `https://t.me/share/url?url=${encodeURIComponent(inviteLink)}&text=${encodeURIComponent(text)}`;

    if (window.Telegram && window.Telegram.WebApp && window.Telegram.WebApp.openTelegramLink) {
        window.Telegram.WebApp.openTelegramLink(url);
    } else {
        window.open(url, '_blank');
    }
}

async function sendRoomInviteCardToMe() {
    if (typeof window.apiRequest !== 'function') return;
    const btn = document.getElementById('btn-send-invite-card-to-me');
    const prevHtml = btn ? btn.innerHTML : '';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span><span>Отправляем...</span>';
    }
    try {
        const res = await window.apiRequest({ action: 'send_room_invite_card_to_me' });
        if (res && res.status === 'ok') {
            if (window.showToast) {
                window.showToast('Карточка отправлена в чат с ботом — её можно переслать друзьям', 'success');
            }
        } else if (window.showAlert) {
            window.showAlert('Не удалось отправить', res?.message || 'Попробуйте ещё раз', 'warning');
        }
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = prevHtml;
        }
    }
}

function renderInviteList(friends) {
    const container = document.getElementById('invite-friends-list');
    if (!container) return;
    container.innerHTML = '';

    friends.forEach(f => {
        const isSelected = selectedInviteFriends.has(f.id);
        const div = document.createElement('div');
        div.className = `invite-friend-item ${isSelected ? 'selected' : ''}`;
        div.onclick = () => toggleFriendInvite(f.id, div);

        const avatarHtml = window.renderAvatar ? window.renderAvatar(f, 'sm') : `<div class="avatar-sm" style="background:${f.avatar_bg || '#ccc'}">${f.avatar_emoji || '👤'}</div>`;

        div.innerHTML = `
            <div class="invite-avatar-box position-relative">
                ${avatarHtml}
                ${isSelected ? '<span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-primary border border-white" style="z-index:2;"><i class="bi bi-check"></i></span>' : ''}
            </div>
            <div class="flex-grow-1 ms-3 min-w-0">
                <div class="invite-friend-name text-truncate">${window.safeHTML(f.custom_name) || window.safeHTML(f.first_name)}</div>
            </div>
            <div class="invite-checkbox-wrapper">
                <span class="invite-custom-check ${isSelected ? 'checked' : ''}">
                    <i class="bi bi-check-lg"></i>
                </span>
            </div>
        `;
        container.appendChild(div);
    });
}

function toggleFriendInvite(id, el) {
    if (selectedInviteFriends.has(id)) {
        selectedInviteFriends.delete(id);
        el.classList.remove('selected');
        const check = el.querySelector('.invite-custom-check');
        if (check) check.classList.remove('checked');
        const badge = el.querySelector('.badge');
        if (badge) badge.remove();
    } else {
        selectedInviteFriends.add(id);
        el.classList.add('selected');
        const check = el.querySelector('.invite-custom-check');
        if (check) check.classList.add('checked');

        const avatarBox = el.querySelector('.invite-avatar-box');
        if (avatarBox && !avatarBox.querySelector('.badge')) {
            const badge = document.createElement('span');
            badge.className = 'position-absolute top-0 start-100 translate-middle badge rounded-pill bg-primary border border-white';
            badge.style.zIndex = '2';
            badge.innerHTML = '<i class="bi bi-check"></i>';
            avatarBox.appendChild(badge);
        }
    }

    // Update button
    const count = selectedInviteFriends.size;
    const countEl = document.getElementById('invite-count');
    if (countEl) countEl.textContent = count;

    const sendBtn = document.getElementById('btn-send-invites');
    if (sendBtn) sendBtn.disabled = count === 0;
}

function filterInviteList() {
    const query = document.getElementById('invite-search-input').value.toLowerCase();
    const container = document.getElementById('invite-friends-list');
    const friends = JSON.parse(container.dataset.friends || '[]');

    const filtered = friends.filter(f =>
        (f.custom_name || f.first_name).toLowerCase().includes(query)
    );
    renderInviteList(filtered);
}

async function sendInvites() {
    const btn = document.getElementById('btn-send-invites');
    if (btn.disabled) return;

    let roomId = window.currentRoomId;
    if (!roomId) {
        if (window.showAlert) window.showAlert('Ошибка', 'Не найдена комната', 'error');
        return;
    }

    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Отправка...';
    btn.disabled = true;

    try {
        const res = await window.apiRequest({
            action: 'invite_friends',
            room_id: roomId,
            friends: Array.from(selectedInviteFriends)
        });

        if (res.status === 'ok') {
            btn.innerHTML = 'Отправлено!';
            setTimeout(() => {
                if (inviteModalInstance) inviteModalInstance.hide();
            }, 1000);
        } else {
            let msg = 'Ошибка: ' + res.message;
            if (res.debug_log_error) msg += '\nLog Error: ' + res.debug_log_error;
            if (window.showAlert) window.showAlert('Ошибка', msg, 'error');
            btn.innerHTML = 'Попробовать снова';
            btn.disabled = false;
        }
    } catch (e) {
        console.error(e);
        btn.innerHTML = 'Ошибка';
        btn.disabled = false;
    }
}

// === BOT MANAGEMENT ===

let isAddBotPending = false;

function getGameBotConfig(gameId) {
    const id = String(gameId || window.selectedGameId || window.currentRoomState?.game_type || '').trim();
    if (window.LobbyStage && typeof window.LobbyStage.parseGameBounds === 'function') {
        const bounds = window.LobbyStage.parseGameBounds(id);
        return {
            supported: Boolean(bounds.supportsBots),
            maxTotalPlayers: Number(bounds.botLimit || 0),
            supportsDifficulty: Boolean(bounds.supportsDifficulty)
        };
    }
    const game = Array.isArray(window.AVAILABLE_GAMES)
        ? window.AVAILABLE_GAMES.find(g => g && g.id === id)
        : null;
    if (game && game.botConfig) {
        return {
            supported: Boolean(game.botConfig.supported),
            maxTotalPlayers: Number(game.botConfig.maxTotalPlayers || 0),
            supportsDifficulty: Boolean(game.botConfig.supportsDifficulty)
        };
    }
    return { supported: false, maxTotalPlayers: 0, supportsDifficulty: false };
}

function showAddBotModal() {
    const gameId = window.selectedGameId || window.currentRoomState?.game_type || '';
    const cfg = getGameBotConfig(gameId);

    if (!cfg.supported) {
        if (typeof window.showToast === 'function') {
            window.showToast(
                gameId === 'spyfall'
                    ? 'В «Шпионе» участвуют только живые игроки'
                    : 'Эта игра не поддерживает ботов',
                'info'
            );
        }
        return;
    }

    // Games without difficulty tiers (e.g. bunker, partybattle): 1-tap instant bot add
    if (!cfg.supportsDifficulty) {
        addBot('medium');
        return;
    }

    const modalEl = document.getElementById('addBotModal');
    if (modalEl && window.bootstrap?.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        return;
    }

    // Graceful fallback if modal DOM is missing
    addBot('medium');
}

async function addBot(difficulty = 'medium') {
    if (isAddBotPending) return;
    isAddBotPending = true;

    const modalEl = document.getElementById('addBotModal');
    if (modalEl && window.bootstrap?.Modal) {
        const instance = window.bootstrap.Modal.getInstance(modalEl);
        if (instance) instance.hide();
    }

    try {
        const res = await window.apiRequest({
            action: 'add_bot',
            difficulty: difficulty
        });
        if (!res || res.status !== 'ok') {
            if (typeof window.showToast === 'function') {
                window.showToast(res?.message || 'Не удалось добавить бота', 'warning');
            }
            return res;
        }
        if (typeof window.checkState === 'function') {
            await window.checkState({ force: true });
        }
        return res;
    } catch (e) {
        if (typeof window.showToast === 'function') {
            window.showToast('Не удалось добавить бота', 'warning');
        }
        return { status: 'error' };
    } finally {
        isAddBotPending = false;
    }
}

async function removeBot(userId) {
    if (!window.showConfirmation) return;

    window.showConfirmation(
        'Удалить бота?',
        'Вы уверены, что хотите кикнуть этого бота?',
        async () => {
            const res = await window.apiRequest({
                action: 'remove_bot',
                target_id: userId
            });
            if (res && res.status === 'ok' && typeof window.checkState === 'function') {
                await window.checkState({ force: true });
            }
        },
        { confirmText: 'Удалить', isDanger: true }
    );
}

// === PLAYER MANAGEMENT ===

async function kickPlayer(id, name) {
    if (!window.showConfirmation) return;

    window.showConfirmation('Исключение', `Вы действительно хотите выгнать игрока ${name}?`, async () => {
        const res = await window.apiRequest({ action: 'kick_player', target_id: id });
        if (res.status === 'ok') {
            // State update will trigger re-render
        } else {
            if (window.showAlert) window.showAlert("Ошибка", res.message, 'error');
        }
    }, { isDanger: true, confirmText: 'Выгнать' });
}

async function backToLobby() {
    const amIHost = window.isHost;
    if (amIHost) {
        if (!window.showConfirmation) return;
        window.showConfirmation('Завершить для всех', 'Завершить игру для всех участников?', async () => {
            const res = await window.apiRequest({ action: 'stop_game' });
            // Check state handled by app orchestration
        }, { isDanger: true, confirmText: 'Завершить' });
    } else {
        leaveRoom();
    }
}


// === EXPORTS ===
window.RoomManager = {
    createRoom,
    quickCreateRoom,
    minimizeRoomToHome,
    openRoomSettingsModal,
    toggleRoomSettingsPassword,
    saveRoomSettings,
    updateRoomHeaderUI,
    renderHomePrimaryCta,
    handleHomePrimaryCtaClick,
    dismissHomeActiveInvite,
    extractRoomInviteFromText,
    joinRoom,
    leaveRoom,
    loadPublicRooms,
    loadScheduledGames,
    switchRoomsMode,
    openScheduledGameModal,
    rescheduleScheduledGame,
    createScheduledGame,
    toggleScheduledGameExtra,
    buildScheduledTimePresets,
    subscribeScheduledGame,
    unsubscribeScheduledGame,
    openScheduledGame,
    joinScheduledGameRoom,
    cancelScheduledGame,
    sendScheduledGameManualReminder,
    startPolling,
    stopPolling,
    renderLobby,
    renderPlayerList,
    toggleRoomReady,
    addBotsAndStart,
    getIsLeavingProcess: () => isLeavingProcess,

    // NEW
    openQrModal,
    copyRoomCodeOnly,
    copyInviteLink,
    scanQrCode,

    // Moved from app.js
    openInviteModal,
    toggleFriendInvite,
    filterInviteList, // Make sure to export if used in HTML
    sendInvites,

    showAddBotModal,
    addBot,
    removeBot,

    kickPlayer,
    backToLobby,
    sendToTelegram,
    sendRoomInviteCardToMe
};

// Global aliases for backward compatibility
window.createRoom = createRoom;
window.quickCreateRoom = quickCreateRoom;
window.minimizeRoomToHome = minimizeRoomToHome;
window.openRoomSettingsModal = openRoomSettingsModal;
window.toggleRoomSettingsPassword = toggleRoomSettingsPassword;
window.saveRoomSettings = saveRoomSettings;
window.updateRoomHeaderUI = updateRoomHeaderUI;
window.renderHomePrimaryCta = renderHomePrimaryCta;
window.handleHomePrimaryCtaClick = handleHomePrimaryCtaClick;
window.dismissHomeActiveInvite = dismissHomeActiveInvite;
window.extractRoomInviteFromText = extractRoomInviteFromText;
window.sendRoomInviteCardToMe = sendRoomInviteCardToMe;
window.toggleScheduledGameExtra = toggleScheduledGameExtra;
window.buildScheduledTimePresets = buildScheduledTimePresets;
window.toggleRoomReady = toggleRoomReady;
window.addBotsAndStart = addBotsAndStart;
window.closeCreateRoomModal = closeCreateRoomModal;
window.joinRoom = joinRoom;
window.leaveRoom = leaveRoom;
window.loadPublicRooms = loadPublicRooms;
window.loadScheduledGames = loadScheduledGames;
window.switchRoomsMode = switchRoomsMode;
window.openScheduledGameModal = openScheduledGameModal;
window.rescheduleScheduledGame = rescheduleScheduledGame;
window.createScheduledGame = createScheduledGame;
window.subscribeScheduledGame = subscribeScheduledGame;
window.unsubscribeScheduledGame = unsubscribeScheduledGame;
window.openScheduledGame = openScheduledGame;
window.joinScheduledGameRoom = joinScheduledGameRoom;
window.cancelScheduledGame = cancelScheduledGame;
window.sendScheduledGameManualReminder = sendScheduledGameManualReminder;
window.startPolling = startPolling;
window.stopPolling = stopPolling;
window.renderLobby = renderLobby;
window.renderPlayerList = renderPlayerList;

// New Aliases
window.getRoomInviteLink = getRoomInviteLink;
window.openQrModal = openQrModal;
window.copyRoomCodeOnly = copyRoomCodeOnly;
window.copyInviteLink = copyInviteLink;
window.scanQrCode = scanQrCode;
window.loadLocalRooms = loadLocalRooms;

// Moved Aliases
window.openInviteModal = openInviteModal;
window.toggleFriendInvite = toggleFriendInvite;
window.filterInviteList = filterInviteList;
window.sendInvites = sendInvites;
window.showAddBotModal = showAddBotModal;
window.addBot = addBot;
window.removeBot = removeBot;
window.kickPlayer = kickPlayer;
window.backToLobby = backToLobby;
window.sendToTelegram = sendToTelegram;

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', setupCreateRoomModalFlow);
} else {
    setupCreateRoomModalFlow();
}


// === GAME SELECTOR UI (Refactored to List View with Favorites) ===

let _gameSelectorInitialized = false;
let _gameSelectorState = {
    search: '',
    category: 'all',
    favorites: []
};
let _lastLobbyState = null;

// Initial Fetch of Favorites
let _favoritesInFlight = null;
let _favoriteToggleInFlight = new Set();
async function _fetchFavorites() {
    // Dedup concurrent calls: renderGameSelectorUI() fires this on every modal
    // open, so without a guard several identical get_favorites can race.
    if (_favoritesInFlight) return _favoritesInFlight;
    _favoritesInFlight = _doFetchFavorites().finally(() => { _favoritesInFlight = null; });
    return _favoritesInFlight;
}

async function _doFetchFavorites() {
    try {
        if (typeof window.apiRequest === 'function') {
            const res = await window.apiRequest({ action: 'get_favorites' });
            if (res.status === 'ok') {
                const favs = res.favorites || [];
                _gameSelectorState.favorites = favs;
                window.userFavorites = favs; // Sync global state

                // Update hearts on main screen if they exist
                if (window.UIManager && window.UIManager.toggleGameLike) {
                    // We can't easily trigger the visual update without an event, 
                    // but we can manually update icons if they exist.
                    favs.forEach(id => {
                        const btns = document.querySelectorAll(`[data-like-game-id="${id}"] i`);
                        btns.forEach(i => {
                            i.classList.remove('bi-heart');
                            i.classList.add('bi-heart-fill', 'text-danger');
                        });
                    });
                }

                // Refresh if _lastLobbyState is available
                if (_lastLobbyState) {
                    _refreshGameList(_lastLobbyState);
                }
            }
        }
    } catch (e) {
        console.error("Failed to fetch favorites", e);
    }
}

function renderGameSelectorUI(lobbyState) {
    _lastLobbyState = lobbyState;

    const list = document.getElementById('game-selector-list');
    if (!list) return;

    // Refresh data every time modal opens to be safe
    _fetchFavorites();

    // Initialize once structure
    if (!_gameSelectorInitialized) {
        _gameSelectorInitialized = true;

        // Structure: Fixed Header (Search, Categories, Favorites Quick Strip) + 2-Col Grid
        list.innerHTML = `
            <div class="game-selector-sticky-header">
                <div class="game-selector-search-box">
                    <i class="bi bi-search game-selector-search-icon"></i>
                    <input type="text" id="game-search-input" class="game-selector-search-input"
                           placeholder="Поиск игры..." autocomplete="off">
                    <button type="button" id="game-search-clear" class="game-selector-search-clear"
                            style="display:none;" aria-label="Очистить">
                        <i class="bi bi-x-circle-fill"></i>
                    </button>
                </div>

                <!-- Tabs -->
                <div class="game-selector-tabs no-scrollbar" id="game-cat-filters">
                    <button class="filter-tab active" data-cat="all">Все</button>
                    <button class="filter-tab" data-cat="party">Вечеринка</button>
                    <button class="filter-tab" data-cat="logic">Логика</button>
                    <button class="filter-tab" data-cat="strategy">Стратегия</button>
                </div>

                <!-- Favorites Quick-Picks Strip -->
                <div id="game-fav-strip" class="game-fav-strip" style="display:none;"></div>
            </div>

            <div id="game-list-container" class="game-grid-container custom-scrollbar">
                <!-- Games rendered here as 2-column grid -->
            </div>
        `;

        // Bind Search Events
        const searchInput = document.getElementById('game-search-input');
        const searchClear = document.getElementById('game-search-clear');

        if (searchInput) {
            searchInput.oninput = (e) => {
                const val = e.target.value.trim();
                _gameSelectorState.search = val.toLowerCase();
                if (searchClear) searchClear.style.display = val ? 'block' : 'none';
                _refreshGameList(lobbyState);
            };
        }

        if (searchClear) {
            searchClear.onclick = () => {
                if (searchInput) {
                    searchInput.value = '';
                    searchInput.focus();
                }
                _gameSelectorState.search = '';
                searchClear.style.display = 'none';
                _refreshGameList(lobbyState);
            };
        }

        const cats = document.querySelectorAll('#game-cat-filters button');
        cats.forEach(btn => {
            btn.onclick = () => {
                _gameSelectorState.category = btn.getAttribute('data-cat');
                cats.forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                _refreshGameList(lobbyState);
            };
        });
    }

    _refreshGameList(lobbyState);
}

function _refreshGameList(lobbyState) {
    const container = document.getElementById('game-list-container');
    const favStrip = document.getElementById('game-fav-strip');
    if (!container) return;

    container.innerHTML = '';

    // Filter logic
    const allGames = window.AVAILABLE_GAMES.filter(g => {
        if (!g) return false;
        const matchesSearch = !_gameSelectorState.search || (
            g.name.toLowerCase().includes(_gameSelectorState.search) ||
            (g.description && g.description.toLowerCase().includes(_gameSelectorState.search))
        );
        const matchesCat = _gameSelectorState.category === 'all' || g.category === _gameSelectorState.category;
        return matchesSearch && matchesCat;
    });

    // Favorites Quick Strip logic
    let favGames = [];
    if (_gameSelectorState.category === 'all' && !_gameSelectorState.search) {
        favGames = _gameSelectorState.favorites
            .map(id => window.AVAILABLE_GAMES.find(g => g && g.id === id))
            .filter(Boolean);
    }

    if (favStrip) {
        if (favGames.length > 0 && !_gameSelectorState.search && _gameSelectorState.category === 'all') {
            favStrip.style.display = 'flex';
            favStrip.innerHTML = `
                <div class="game-fav-strip-label" title="Избранные игры">
                    <i class="bi bi-star-fill"></i>
                </div>
            `;
            favGames.forEach(g => {
                const isSelected = g.id === window.selectedGameId;
                const chip = document.createElement('button');
                chip.type = 'button';
                chip.className = `game-fav-chip ${isSelected ? 'selected' : ''}`;
                chip.innerHTML = `
                    <span class="game-fav-chip-icon" style="--game-icon-bg: ${g.bgColor || '#f1f5f9'}; --game-icon-color: ${g.color || 'inherit'};">
                        <i class="bi ${g.icon || 'bi-controller'}"></i>
                    </span>
                    <span>${g.name}</span>
                `;
                chip.onclick = async () => {
                    window.selectedGameId = g.id;
                    _refreshGameList(lobbyState);
                    const modalEl = document.getElementById('gameSelectorModal');
                    if (modalEl && window.bootstrap?.Modal) {
                        const modal = window.bootstrap.Modal.getInstance(modalEl) || new window.bootstrap.Modal(modalEl);
                        modal.hide();
                    }
                    renderLobby(lobbyState);
                    if (window.isHost && typeof window.apiRequest === 'function') {
                        try {
                            const res = await window.apiRequest({ action: 'update_room_settings', game_type: g.id });
                            if (res && Number(res.trimmed_bots || 0) > 0 && typeof window.showToast === 'function') {
                                window.showToast('Лишние боты убраны под лимит игры', 'info');
                            }
                            if (typeof window.checkState === 'function') {
                                window.checkState({ force: true });
                            }
                        } catch (_) {}
                    }
                };
                favStrip.appendChild(chip);
            });
        } else {
            favStrip.style.display = 'none';
            favStrip.innerHTML = '';
        }
    }

    if (allGames.length === 0) {
        container.innerHTML = `
            <div class="game-grid-empty">
                <i class="bi bi-search"></i>
                <span>Игры не найдены</span>
            </div>
        `;
        return;
    }

    const renderCard = (game) => {
        const isSelected = game.id === window.selectedGameId;
        const isFav = _gameSelectorState.favorites.includes(game.id);
        const iconBg = game.bgColor || '#f1f5f9';
        const iconColor = game.color || 'var(--text-main)';
        const playersCount = game.stats?.players ? `${game.stats.players}` : '';

        const card = document.createElement('div');
        card.className = `game-grid-card ${isSelected ? 'selected' : ''}`;
        card.setAttribute('data-game-id', game.id);
        card.setAttribute('role', 'button');
        card.setAttribute('tabindex', '0');

        card.innerHTML = `
            <div class="game-grid-icon" style="--game-icon-bg: ${iconBg}; --game-icon-color: ${iconColor};">
                <i class="bi ${game.icon || 'bi-controller'}"></i>
            </div>
            <div class="game-grid-info">
                <div class="game-grid-name" title="${game.name}">${game.name}</div>
                <div class="game-grid-meta">
                    ${playersCount ? `<span class="game-grid-players"><i class="bi bi-people-fill"></i> ${playersCount}</span>` : ''}
                </div>
            </div>
            <button type="button" class="game-fav-btn ${isFav ? 'active' : ''}"
                    aria-label="${isFav ? 'Убрать из избранного' : 'Добавить в избранное'}"
                    title="${isFav ? 'Убрать из избранного' : 'Добавить в избранное'}">
                <i class="bi ${isFav ? 'bi-star-fill' : 'bi-star'}"></i>
            </button>
            ${isSelected ? '<div class="game-grid-check"><i class="bi bi-check-circle-fill"></i></div>' : ''}
        `;

        const favBtn = card.querySelector('.game-fav-btn');
        if (favBtn) {
            favBtn.onclick = (e) => {
                e.stopPropagation();
                toggleGameFavorite(game.id, favBtn);
            };
        }

        card.onclick = async () => {
            window.selectedGameId = game.id;
            _refreshGameList(lobbyState);

            const modalEl = document.getElementById('gameSelectorModal');
            if (modalEl && window.bootstrap?.Modal) {
                const modal = window.bootstrap.Modal.getInstance(modalEl) || new window.bootstrap.Modal(modalEl);
                modal.hide();
            }
            renderLobby(lobbyState);

            if (window.isHost && typeof window.apiRequest === 'function') {
                try {
                    const res = await window.apiRequest({ action: 'update_room_settings', game_type: game.id });
                    if (res && Number(res.trimmed_bots || 0) > 0 && typeof window.showToast === 'function') {
                        window.showToast('Лишние боты убраны под лимит игры', 'info');
                    }
                    if (typeof window.checkState === 'function') {
                        window.checkState({ force: true });
                    }
                } catch (_) {}
            }
        };

        return card;
    };

    allGames.forEach(g => {
        container.appendChild(renderCard(g));
    });
}

// Make globally accessible for onClick
window.toggleGameFavorite = async function (id, btn) {
    if (_favoriteToggleInFlight.has(id)) return;
    _favoriteToggleInFlight.add(id);

    let list = _gameSelectorState.favorites;
    const prevList = [...list];

    // Optimistic Update
    if (list.includes(id)) {
        list = list.filter(x => x !== id);
    } else {
        list.push(id);
    }
    _gameSelectorState.favorites = list;

    // Sync to window.userFavorites
    window.userFavorites = list;

    // Visual Feedback on Button Immediate
    if (btn) {
        const icon = btn.querySelector('i');
        if (list.includes(id)) {
            btn.classList.add('active');
            icon.classList.remove('bi-star');
            icon.classList.add('bi-star-fill');
        } else {
            btn.classList.remove('active');
            icon.classList.remove('bi-star-fill');
            icon.classList.add('bi-star');
        }
    }

    // Update Hearts in Background (Lobby)
    const hearts = document.querySelectorAll(`[data-like-game-id="${id}"] i`);
    hearts.forEach(i => {
        if (list.includes(id)) {
            i.classList.remove('bi-heart');
            i.classList.add('bi-heart-fill', 'text-danger');
        } else {
            i.classList.add('bi-heart');
            i.classList.remove('bi-heart-fill', 'text-danger');
        }
    });

    // Refresh UI to update sections
    if (_lastLobbyState) {
        _refreshGameList(_lastLobbyState);
    } else {
        const activeBtn = document.querySelector('#game-cat-filters button.active');
        if (activeBtn) activeBtn.click();
    }

    // API Call
    try {
        if (typeof window.apiRequest === 'function') {
            const res = await window.apiRequest({ action: 'toggle_like', game_id: id });
            if (!res || res.status !== 'ok') throw new Error(res?.message || 'Like Error');
            const nextList = _gameSelectorState.favorites.filter(x => x !== id);
            if (res.is_liked) {
                nextList.push(id);
            }
            _gameSelectorState.favorites = nextList;
            window.userFavorites = nextList;
        }
    } catch (e) {
        console.error("Like Error", e);
        _gameSelectorState.favorites = prevList;
        window.userFavorites = prevList;
    } finally {
        _favoriteToggleInFlight.delete(id);
        if (_lastLobbyState) {
            _refreshGameList(_lastLobbyState);
        } else {
            const activeBtn = document.querySelector('#game-cat-filters button.active');
            if (activeBtn) activeBtn.click();
        }
    }
};
