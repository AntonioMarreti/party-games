<!-- === MODALS === -->

<div class="modal fade" id="wordclashDictionaryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow" style="border-radius: 24px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold ps-2" id="wordclash-dictionary-title">Предложить слово для Wordclash</h5>
                <button type="button" class="btn-close wordclash-suggest-close-btn" data-bs-dismiss="modal" aria-label="Закрыть"></button>
            </div>
            <div class="modal-body pt-2">
                <form id="wordclash-dictionary-suggest-panel" onsubmit="submitWordclashDictionarySuggestion(); return false;">
                    <label class="form-label small fw-bold text-muted" for="wordclash-dictionary-suggest-word">Слово</label>
                    <input type="text" id="wordclash-dictionary-suggest-word" class="form-control mb-3" placeholder="5–7 русских букв">
                    <label class="form-label small fw-bold text-muted" for="wordclash-dictionary-suggest-comment">Комментарий</label>
                    <textarea id="wordclash-dictionary-suggest-comment" class="form-control mb-3" maxlength="180" rows="3"
                        placeholder="Почему слово стоит добавить?"></textarea>
                    <button type="submit" class="btn btn-primary w-100 rounded-pill py-2 fw-bold">Отправить</button>
                    <div id="wordclash-dictionary-suggest-result" class="small text-muted mt-3"></div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- 1. Removed: Leaderboard is now a separate screen -->

<!-- 2. Invite Friends Modal -->
<div class="modal fade invite-friends-modal" id="inviteFriendsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable invite-friends-dialog">
        <div class="modal-content border-0 shadow invite-friends-modal-content">
            <div class="modal-header border-0 invite-friends-modal-header">
                <h5 class="modal-title fw-bold">Позвать друзей</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
            </div>
            <div class="modal-body p-0 invite-friends-modal-body">
                <div class="invite-search-wrap">
                    <i class="bi bi-search invite-search-icon"></i>
                    <input type="text" id="invite-search-input" class="invite-search-input" placeholder="Поиск друга..."
                        oninput="filterInviteList()" autocomplete="off">
                </div>

                <div id="invite-friends-list" class="invite-friends-list custom-scrollbar">
                    <div class="text-center py-4">
                        <div class="spinner-border spinner-border-sm text-primary"></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer border-0 invite-modal-footer">
                <div class="d-flex gap-2 w-100">
                    <button type="button" class="btn invite-cancel-btn" data-bs-dismiss="modal">
                        Закрыть
                    </button>
                    <button type="button" class="btn invite-send-btn" onclick="sendInvites()" id="btn-send-invites" disabled>
                        Отправить (<span id="invite-count">0</span>)
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- 3. Rewards Overview Modal -->
<div id="modal-detailed-stats" class="custom-modal-overlay" style="display: none;">
    <div class="custom-modal-content glass-panel rewards-overview-modal">
        <div class="rewards-modal-header">
            <button type="button" class="btn-unstyled rewards-modal-back" id="rewards-modal-back"
                onclick="setRewardsView('overview')" style="display:none;" aria-label="Назад">
                <i class="bi bi-chevron-left" aria-hidden="true"></i>
                <span>Назад</span>
            </button>
            <h5 class="fw-bold mb-0 text-main" id="rewards-modal-title" style="color: var(--text-main);">Задания и награды</h5>
            <button class="btn-close position-absolute top-50 end-0 translate-middle-y"
                onclick="closeRewardsModal()" style="font-size: 0.8rem;"></button>
        </div>

        <div id="rewards-overview-view">
            <div class="rewards-level-strip">
                <div class="rewards-level-strip-top">
                    <span id="detail-level-val">1 LVL</span>
                    <span id="detail-xp-range">0 / 100 XP</span>
                </div>
                <div class="rewards-level-progress" aria-hidden="true">
                    <div id="detail-xp-progress" class="rewards-level-progress-fill"></div>
                </div>
            </div>

            <section class="rewards-overview-section">
                <div class="rewards-overview-section-head">
                    <div>
                        <div class="rewards-overview-eyebrow">Сегодня</div>
                        <h6 class="rewards-overview-title">Задания дня</h6>
                    </div>
                    <span class="rewards-overview-chip" id="detail-daily-summary">Загружаем...</span>
                </div>
                <div id="detail-daily-list" class="rewards-overview-daily-list">
                    <div class="daily-tasks-modal-state">Загружаем задания...</div>
                </div>
            </section>

            <section class="rewards-overview-section">
                <div class="rewards-overview-section-head">
                    <div>
                        <div class="rewards-overview-eyebrow">Коллекция</div>
                        <h6 class="rewards-overview-title">Полученные награды</h6>
                    </div>
                    <span class="rewards-overview-chip" id="detail-achievements-summary">0</span>
                </div>
                <div id="detail-achievements-list" class="rewards-overview-achievements-list"></div>
                <div class="rewards-overview-note">Больше достижений скоро</div>
            </section>
        </div>

        <div id="rewards-detail-view" style="display:none;"></div>

        <button class="btn btn-primary w-100 mt-2 rounded-pill py-2 fw-bold shadow-sm"
            onclick="closeRewardsModal()">Закрыть</button>
    </div>
</div>

<!-- Daily Tasks Modal -->
<div id="modal-daily-tasks" class="custom-modal-overlay" style="display: none;">
    <div class="custom-modal-content daily-tasks-modal">
        <div class="daily-tasks-modal-header">
            <div>
                <h5 class="daily-tasks-modal-title">Задания дня</h5>
                <p class="daily-tasks-modal-subtitle">Выполняйте задания и получайте XP</p>
            </div>
            <button type="button" class="btn-close" onclick="closeModal('modal-daily-tasks')"
                aria-label="Закрыть"></button>
        </div>

        <div class="daily-tasks-modal-summary">
            <div>
                <div class="daily-tasks-summary-label">Сегодняшний прогресс</div>
                <div class="daily-tasks-summary-value" id="daily-modal-summary-text">Загружаем...</div>
            </div>
            <span class="daily-tasks-summary-chip" id="daily-modal-reward-chip" style="display:none;"></span>
        </div>
        <div class="daily-tasks-summary-bar" aria-hidden="true">
            <div class="daily-tasks-summary-bar-fill" id="daily-modal-progress-bar"></div>
        </div>

        <div class="daily-tasks-modal-list" id="daily-modal-list">
            <div class="daily-tasks-modal-state">Загружаем задания...</div>
        </div>
    </div>
</div>

<!-- 4. Confirmation Modal -->
<div class="modal fade" id="confirmationModal" tabindex="-1" aria-hidden="true" style="z-index: 1060;">
    <div class="modal-dialog modal-dialog-centered mx-auto" style="max-width: 340px;">
        <div class="modal-content system-modal border-0 shadow-lg"
            style="border-radius: 30px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold w-100 text-center mt-2" id="confirm-modal-title">Подтвердите</h5>
            </div>
            <div class="modal-body pt-3 pb-4 px-4 text-center">
                <p class="text-muted mb-4" id="confirm-modal-text" style="font-size: 15px;">Вы уверены?</p>
                <div class="d-grid gap-2">
                    <button class="btn btn-primary rounded-pill py-3 fw-bold shadow-sm"
                        id="confirm-modal-yes-btn">Подтвердить</button>
                    <button class="btn btn-light rounded-pill py-2 fw-bold text-muted"
                        data-bs-dismiss="modal">Отмена</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- 5. Alert Modal -->
<div class="modal fade" id="alertModal" tabindex="-1" aria-hidden="true" style="z-index: 1070;">
    <div class="modal-dialog modal-dialog-centered mx-auto" style="max-width: 320px;">
        <div class="modal-content system-modal border-0 shadow-lg"
            style="border-radius: 30px;">
            <div class="modal-body p-4 text-center">
                <div class="mb-3" id="alert-modal-icon-container">
                    <i class="bi bi-info-circle text-primary fs-1"></i>
                </div>
                <h5 class="fw-bold mb-2" id="alert-modal-title">Уведомление</h5>
                <p class="text-muted mb-4" id="alert-modal-text" style="font-size: 14px;">Сообщение</p>
                <button class="btn btn-dark w-100 rounded-pill py-3 fw-bold" data-bs-dismiss="modal">Хорошо</button>
            </div>
        </div>
    </div>
</div>

<!-- 6. Custom Alert Modal (HTML) -->
<div class="modal fade" id="customAlertModal" tabindex="-1" aria-hidden="true" style="z-index: 1075;">
    <div class="modal-dialog modal-dialog-centered mx-auto" style="max-width: 340px;">
        <div class="modal-content system-modal border-0 shadow-lg"
            style="border-radius: 30px;">
            <div class="modal-body p-4 text-center">
                <div class="mb-3">
                    <i id="customAPIIcon" class="bi bi-robot text-primary"
                        style="font-size: 3rem; text-shadow: 0 4px 10px rgba(0,0,0,0.1);"></i>
                </div>
                <h5 class="fw-bold mb-3" id="customAPITitle" style="color: #2c3e50;">Уведомление</h5>
                <div id="customAPIBody" class="mb-4"></div>
                <button class="btn btn-dark w-100 rounded-pill py-3 fw-bold shadow-sm" data-bs-dismiss="modal"
                    style="background: rgba(0,0,0,0.8); backdrop-filter: blur(5px);">Закрыть</button>
            </div>
        </div>
    </div>
</div>

<!-- 7. Join Modal -->
<div class="modal fade lobby-modal" id="joinModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow" style="border-radius: 24px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold">Присоединиться</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
            </div>
            <div class="modal-body pt-2">
                <form class="lobby-modal-form" onsubmit="joinRoom(); return false;">
                    <div class="lobby-modal-field">
                        <div class="lobby-modal-label-row">
                            <label class="lobby-modal-label mb-0" for="join-room-code">Код комнаты</label>
                            <div class="lobby-modal-label-actions">
                                <button type="button" class="btn-unstyled lobby-modal-paste-btn" onclick="pasteJoinRoomCode()">
                                    <i class="bi bi-clipboard-check" aria-hidden="true"></i>
                                    <span>Вставить</span>
                                </button>
                                <button type="button" class="btn-unstyled lobby-modal-paste-btn" onclick="scanQrCode()" aria-label="Сканировать QR">
                                    <i class="bi bi-qr-code-scan" aria-hidden="true"></i>
                                    <span>QR</span>
                                </button>
                            </div>
                        </div>
                        <input type="text" id="join-room-code"
                            class="form-control lobby-modal-code-input"
                            placeholder="Введите 6 символов"
                            autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="160">
                    </div>

                    <button type="button" id="join-room-pass-toggle"
                        class="btn-unstyled lobby-modal-pass-toggle"
                        onclick="toggleJoinRoomPassword()"
                        aria-expanded="false" aria-controls="join-room-pass-wrap">
                        <span class="lobby-modal-pass-toggle-left">
                            <i class="bi bi-lock" aria-hidden="true"></i>
                            <span>У комнаты есть пароль?</span>
                        </span>
                        <i class="bi bi-chevron-down lobby-modal-pass-chevron" aria-hidden="true"></i>
                    </button>

                    <div id="join-room-pass-wrap" class="lobby-modal-field" hidden>
                        <label class="lobby-modal-label" for="join-room-pass">Пароль комнаты</label>
                        <div class="lobby-modal-pass-input-wrap">
                            <input type="password" id="join-room-pass" class="form-control lobby-modal-pass-input"
                                placeholder="Введите пароль" autocomplete="off">
                            <button type="button" class="btn-unstyled lobby-modal-pass-eye"
                                onclick="togglePasswordInputVisibility('join-room-pass', this)"
                                aria-label="Показать пароль" aria-pressed="false">
                                <i class="bi bi-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary lobby-modal-primary-btn">Присоединиться</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- 8. Create Modal -->
<div class="modal fade lobby-modal" id="createModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow" style="border-radius: 24px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="create-modal-title">Новая комната</h5>
                <button type="button" class="btn-close" onclick="closeCreateRoomModal(event)"
                    aria-label="Закрыть"></button>
            </div>
            <div class="modal-body pt-2">
                <form class="lobby-modal-form" onsubmit="createRoom(); return false;">
                    <div id="create-room-replay-hint" class="create-room-replay-hint" hidden></div>
                    <div class="lobby-modal-field">
                        <label class="lobby-modal-label" for="create-room-title">Название комнаты</label>
                        <input type="text" id="create-room-title" class="form-control"
                            placeholder="Например: Вечерний Бункер">
                    </div>
                    <div class="create-room-toggles">
                        <label class="create-room-public-row" for="create-room-pass-toggle">
                            <span class="create-room-public-copy">
                                <span class="create-room-public-title">Защитить паролем</span>
                                <span class="create-room-public-help">Вход в комнату только по паролю</span>
                            </span>
                            <span class="form-check form-switch create-room-public-switch">
                                <input class="form-check-input" type="checkbox" id="create-room-pass-toggle"
                                    onchange="toggleCreateRoomPassword(this.checked)"
                                    aria-expanded="false" aria-controls="create-room-pass-wrap">
                            </span>
                        </label>
                        <div id="create-room-pass-wrap" class="lobby-modal-field create-room-pass-field" hidden>
                            <label class="lobby-modal-label visually-hidden" for="create-room-pass">Пароль комнаты</label>
                            <div class="lobby-modal-pass-input-wrap">
                                <input type="password" id="create-room-pass" class="form-control lobby-modal-pass-input"
                                    placeholder="Введите пароль" autocomplete="off">
                                <button type="button" class="btn-unstyled lobby-modal-pass-eye"
                                    onclick="togglePasswordInputVisibility('create-room-pass', this)"
                                    aria-label="Показать пароль" aria-pressed="false">
                                    <i class="bi bi-eye" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>
                        <label class="create-room-public-row" for="create-room-public">
                            <span class="create-room-public-copy">
                                <span class="create-room-public-title">Сделать публичной</span>
                                <span class="create-room-public-help">Комната появится в открытых играх</span>
                            </span>
                            <span class="form-check form-switch create-room-public-switch">
                                <input class="form-check-input" type="checkbox" id="create-room-public">
                            </span>
                        </label>
                    </div>
                    <button type="submit" id="create-room-submit" class="btn btn-primary lobby-modal-primary-btn">Создать</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- 8.0 Room Settings Modal (Host inside Lobby) -->
<div class="modal fade lobby-modal" id="roomSettingsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow" style="border-radius: 24px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold">Настройки комнаты</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
            </div>
            <div class="modal-body pt-2">
                <form class="lobby-modal-form" onsubmit="saveRoomSettings(); return false;">
                    <div class="lobby-modal-field">
                        <label class="lobby-modal-label" for="room-settings-title">Название комнаты</label>
                        <input type="text" id="room-settings-title" class="form-control" maxlength="60"
                            placeholder="Например: Вечерний Бункер" autocomplete="off">
                    </div>
                    <div class="create-room-toggles">
                        <label class="create-room-public-row" for="room-settings-pass-toggle">
                            <span class="create-room-public-copy">
                                <span class="create-room-public-title">Защитить паролем</span>
                                <span class="create-room-public-help">Понадобится при входе по коду</span>
                            </span>
                            <span class="form-check form-switch create-room-public-switch">
                                <input class="form-check-input" type="checkbox" id="room-settings-pass-toggle"
                                    onchange="toggleRoomSettingsPassword(this.checked)"
                                    aria-expanded="false" aria-controls="room-settings-pass-wrap">
                            </span>
                        </label>
                        <div id="room-settings-pass-wrap" class="lobby-modal-field create-room-pass-field" hidden>
                            <label class="lobby-modal-label visually-hidden" for="room-settings-pass">Пароль комнаты</label>
                            <div class="lobby-modal-pass-input-wrap">
                                <input type="password" id="room-settings-pass" class="form-control lobby-modal-pass-input" maxlength="64"
                                    placeholder="Введите пароль" autocomplete="new-password"
                                    oninput="clearRoomSettingsPasswordError()">
                                <button type="button" class="btn-unstyled lobby-modal-pass-eye"
                                    onclick="togglePasswordInputVisibility('room-settings-pass', this)"
                                    aria-label="Показать пароль" aria-pressed="false">
                                    <i class="bi bi-eye" aria-hidden="true"></i>
                                </button>
                            </div>
                            <div id="room-settings-pass-error" class="room-settings-pass-error" role="alert" hidden></div>
                            <div id="room-settings-pass-hint" class="room-settings-pass-hint" hidden>
                                Пусто — текущий пароль сохранится
                            </div>
                        </div>
                        <label class="create-room-public-row" for="room-settings-public">
                            <span class="create-room-public-copy">
                                <span class="create-room-public-title">Сделать публичной</span>
                                <span class="create-room-public-help">Комната появится в открытых играх</span>
                            </span>
                            <span class="form-check form-switch create-room-public-switch">
                                <input class="form-check-input" type="checkbox" id="room-settings-public">
                            </span>
                        </label>
                    </div>
                    <div class="lobby-modal-field room-settings-voice-field">
                        <label class="lobby-modal-label">Общение в игре</label>
                        <input type="hidden" id="room-settings-voice-mode" value="ptt">
                        <div class="lobby-voice-segments room-settings-voice-segments" id="room-settings-voice-segments" role="radiogroup" aria-label="Режим общения в игре">
                            <button type="button" class="btn-unstyled lobby-voice-seg is-active" data-modal-voice-mode="ptt" role="radio" aria-checked="true" onclick="selectRoomSettingsVoiceMode('ptt')">
                                <i class="bi bi-mic" aria-hidden="true"></i>
                                <span class="lobby-voice-seg-label">Рация</span>
                            </button>
                            <button type="button" class="btn-unstyled lobby-voice-seg is-soon" data-modal-voice-mode="live" role="radio" aria-checked="false" aria-disabled="true" onclick="selectRoomSettingsVoiceMode('live')">
                                <span class="lobby-voice-soon-badge">Скоро</span>
                                <i class="bi bi-headphones" aria-hidden="true"></i>
                                <span class="lobby-voice-seg-label">Эфир</span>
                            </button>
                            <button type="button" class="btn-unstyled lobby-voice-seg" data-modal-voice-mode="tg" role="radio" aria-checked="false" onclick="selectRoomSettingsVoiceMode('tg')">
                                <i class="bi bi-telephone" aria-hidden="true"></i>
                                <span class="lobby-voice-seg-label">Звонок</span>
                            </button>
                            <button type="button" class="btn-unstyled lobby-voice-seg" data-modal-voice-mode="off" role="radio" aria-checked="false" onclick="selectRoomSettingsVoiceMode('off')">
                                <i class="bi bi-mic-mute" aria-hidden="true"></i>
                                <span class="lobby-voice-seg-label">Выкл</span>
                            </button>
                        </div>
                        <div id="room-settings-voice-tg-wrap" class="room-settings-voice-tg-wrap" hidden>
                            <label class="lobby-modal-label visually-hidden" for="room-settings-voice-url">Ссылка звонка Telegram</label>
                            <input type="url" id="room-settings-voice-url" class="form-control lobby-voice-tg-input"
                                placeholder="https://t.me/call/..." autocomplete="off" spellcheck="false" inputmode="url"
                                oninput="clearRoomSettingsVoiceError()">
                            <div id="room-settings-voice-error" class="room-settings-pass-error" role="alert" hidden></div>
                        </div>
                    </div>
                    <div id="room-settings-form-error" class="room-settings-form-error" role="alert" hidden></div>
                    <button type="submit" id="room-settings-submit" class="btn btn-primary lobby-modal-primary-btn">Сохранить</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- 8.1 Scheduled Game Modal -->
<div class="modal fade lobby-modal" id="scheduledGameModal" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false" data-bs-focus="false">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow" style="border-radius: 24px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="scheduled-game-modal-title">Запланировать игру</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
            </div>
            <div class="modal-body pt-2 scheduled-modal-body">
                <form class="lobby-modal-form" id="scheduled-game-form" onsubmit="createScheduledGame(); return false;">
                    <input type="hidden" id="scheduled-game-edit-id" value="">

                    <!-- 1. Горизонтальная лента всех 12 игр -->
                    <div class="lobby-modal-field">
                        <label class="lobby-modal-label" for="scheduled-game-type">Игра</label>
                        <select id="scheduled-game-type" class="form-select visually-hidden" tabindex="-1" aria-hidden="true"></select>
                        <div class="scheduled-games-strip" id="scheduled-game-carousel" role="radiogroup" aria-label="Выбор игры"></div>
                    </div>

                    <!-- 2. Быстрые пресеты времени -->
                    <div class="lobby-modal-field">
                        <label class="lobby-modal-label">Когда</label>
                        <div class="scheduled-time-chips" id="scheduled-time-chips" role="radiogroup" aria-label="Выбор времени"></div>
                        <div class="scheduled-time-summary" id="scheduled-time-summary"></div>
                        <div id="scheduled-game-custom-time-wrap" class="scheduled-custom-time-wrap" hidden>
                            <label class="lobby-modal-label visually-hidden" for="scheduled-game-starts">Дата и время</label>
                            <input type="datetime-local" id="scheduled-game-starts" class="form-control">
                        </div>
                    </div>

                    <!-- 3. Сворачиваемые дополнительные настройки -->
                    <div class="scheduled-extra-section" id="scheduled-extra-section">
                        <button type="button" class="btn-unstyled scheduled-extra-toggle" id="scheduled-game-extra-toggle"
                            onclick="toggleScheduledGameExtra()" aria-expanded="false" aria-controls="scheduled-game-extra-wrap">
                            <span>Дополнительные настройки</span>
                            <i class="bi bi-chevron-down" aria-hidden="true"></i>
                        </button>
                        <div id="scheduled-game-extra-wrap" class="scheduled-extra-wrap" hidden>
                            <div class="lobby-modal-field">
                                <label class="lobby-modal-label" for="scheduled-game-title">Название сбора</label>
                                <input type="text" id="scheduled-game-title" class="form-control" maxlength="120"
                                    placeholder="Например: Пятничная партия">
                            </div>
                            <div class="row g-2">
                                <div class="col-6">
                                    <label class="lobby-modal-label" for="scheduled-game-min-players">Старт от</label>
                                    <input type="number" min="1" max="16" id="scheduled-game-min-players"
                                        class="form-control" value="2" placeholder="2" inputmode="numeric">
                                </div>
                                <div class="col-6">
                                    <label class="lobby-modal-label" for="scheduled-game-max-players">Мест всего</label>
                                    <input type="number" min="2" max="16" id="scheduled-game-max-players"
                                        class="form-control" value="8" placeholder="8" inputmode="numeric">
                                </div>
                            </div>
                            <div class="lobby-modal-field">
                                <label class="lobby-modal-label" for="scheduled-game-description">Описание</label>
                                <textarea id="scheduled-game-description" class="form-control" rows="2" maxlength="500"
                                    placeholder="Коротко о формате игры"></textarea>
                            </div>
                        </div>
                    </div>

                    <div id="scheduled-game-edit-hint" class="form-text small" hidden>Записавшиеся увидят обновлённое время в расписании.</div>
                </form>
            </div>
            <div class="modal-footer border-0 scheduled-modal-footer">
                <button type="submit" form="scheduled-game-form" id="scheduled-game-submit" class="btn btn-primary lobby-modal-primary-btn">Запланировать</button>
            </div>
        </div>
    </div>
</div>

<!-- 9. QR Invite Modal -->
<div class="modal fade" id="qrInviteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="width: 88%; max-width: 440px;">
        <div class="modal-content system-modal border-0 shadow-lg" style="border-radius: 26px; padding: 20px; position: relative;">
            <button type="button" class="btn-close position-absolute top-0 end-0 m-3"
                data-bs-dismiss="modal" aria-label="Закрыть"
                style="z-index: 10;"></button>
            <div class="text-center pt-1">
                <h5 class="fw-bold mb-3 system-modal-title" style="font-size: 18px; padding: 0 42px;">Пригласить в комнату</h5>
                <span id="modal-room-code-title" hidden>...</span>
                <div class="d-flex justify-content-center mb-3">
                    <div id="modal-qr-code"
                        style="padding: 12px; border-radius: 20px; border: 2px solid #F8F9FA; background: white; filter: drop-shadow(0 4px 6px rgba(0,0,0,0.05));">
                    </div>
                </div>
                <button type="button" class="btn-unstyled qr-modal-code-pill mb-4" id="btn-copy-room-code-modal"
                    onclick="copyRoomCodeOnly(event)" aria-label="Скопировать код комнаты" title="Скопировать код">
                    <span class="qr-modal-code-value" id="modal-room-code-text">...</span>
                    <span class="qr-modal-code-copy-hint">
                        <i class="bi bi-copy" id="modal-room-code-copy-icon" aria-hidden="true"></i>
                        <span id="modal-room-code-copy-label">Скопировать код</span>
                    </span>
                </button>
                <div class="d-grid gap-2">
                    <button type="button"
                        class="btn qr-modal-telegram-btn py-3 rounded-4 fw-bold shadow-sm d-flex align-items-center justify-content-center"
                        onclick="sendToTelegram()">
                        <i class="bi bi-telegram me-2" style="font-size: 19px;"></i>
                        <span>Отправить ссылку</span>
                    </button>
                    <button type="button"
                        class="btn system-modal-btn-secondary py-2 rounded-4 fw-bold d-flex align-items-center justify-content-center"
                        style="font-size: 15px; min-height: 46px;"
                        id="btn-send-invite-card-to-me" onclick="sendRoomInviteCardToMe()">
                        <i class="bi bi-card-heading me-2" style="font-size: 17px;"></i>
                        <span>Карточка в Telegram</span>
                    </button>
                    <div class="qr-modal-secondary-row">
                        <button type="button"
                            class="btn system-modal-btn-secondary py-2 rounded-4 fw-bold d-flex align-items-center justify-content-center"
                            style="font-size: 13.5px; min-height: 44px;"
                            id="btn-copy-invite" onclick="copyInviteLink()">
                            <i class="bi bi-link-45deg me-1" id="btn-copy-icon" style="font-size: 18px;"></i>
                            <span id="btn-copy-text">Копировать</span>
                        </button>
                        <button type="button"
                            class="btn system-modal-btn-secondary py-2 rounded-4 fw-bold d-flex align-items-center justify-content-center"
                            style="font-size: 13.5px; min-height: 44px;"
                            onclick="closeModal('qrInviteModal'); openInviteModal()">
                            <i class="bi bi-person-plus-fill me-1" style="font-size: 15px;"></i>
                            <span>Друзьям</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- 10. Game Selector Modal -->
<div class="modal fade game-selector-modal" id="gameSelectorModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable game-selector-dialog">
        <div class="modal-content border-0 shadow game-selector-modal-content">
            <div class="modal-header border-0 game-selector-modal-header">
                <h5 class="modal-title fw-bold">Выбрать игру</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
            </div>
            <div class="modal-body p-0 game-selector-modal-body">
                <div id="game-selector-list"></div>
            </div>
            <div class="modal-footer border-0 game-selector-modal-footer">
                <button type="button" class="btn w-100 game-selector-bottom-btn" data-bs-dismiss="modal">
                    Закрыть
                </button>
            </div>
        </div>
    </div>
</div>

<!-- 11. Public Profile Modal -->
<div class="modal fade" id="userProfileModal" tabindex="-1" aria-modal="true" role="dialog" aria-labelledby="user-profile-modal-title">
    <div class="modal-dialog modal-dialog-centered user-profile-dialog">
        <div class="modal-content user-profile-modal-content">
            <div class="modal-header user-profile-modal-header">
                <div class="user-profile-header-title" id="user-profile-modal-title">Профиль игрока</div>
                <button type="button" class="user-profile-close-btn" data-bs-dismiss="modal" aria-label="Закрыть профиль" onclick="closeUserProfileModal()">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>
            <div class="modal-body user-profile-modal-body text-center">
                <div id="public-profile-content">
                    <div class="spinner-border text-primary my-4"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- 12. Profile Badge Info Modal -->
<div id="profileBadgeInfoModal" class="custom-modal-overlay badge-info-modal-overlay" style="display: none;" role="dialog"
    aria-modal="true" aria-labelledby="profile-badge-info-title">
    <div class="custom-modal-content badge-info-modal" data-badge-info-id="beta_tester">
        <button type="button" class="badge-info-modal__close" onclick="closeModal('profileBadgeInfoModal')"
            aria-label="Закрыть информацию о значке">
            <i class="bi bi-x-lg" aria-hidden="true"></i>
        </button>

        <div class="badge-info-modal__body">
            <span class="badge-info-modal__icon" aria-hidden="true">β</span>
            <h5 id="profile-badge-info-title" class="badge-info-modal__title">Бета-тестер</h5>
            <div class="badge-info-modal__copy">
                <p>Этот игрок помогает тестировать Mood On до общих релизов и влияет на развитие проекта.</p>
                <p>Свой значок можно скрыть в настройках профиля.</p>
            </div>
        </div>

        <div class="badge-info-modal__footer">
            <button type="button" class="badge-info-modal__action"
                onclick="closeModal('profileBadgeInfoModal')">Понятно</button>
        </div>
    </div>
</div>

<!-- 13. Avatar Viewer Modal -->
<div id="modal-avatar-view" class="custom-modal-overlay" onclick="closeModal('modal-avatar-view')">
    <div class="avatar-view-shell animate__animated animate__zoomIn"
        onclick="event.stopPropagation()">
        <div class="d-flex justify-content-center align-items-center position-relative">
            <button class="btn btn-light rounded-circle position-absolute top-0 end-0 m-2 shadow"
                style="z-index: 10; width: 40px; height: 40px; flex-shrink: 0; padding: 0; display: flex; align-items: center; justify-content: center;"
                onclick="closeModal('modal-avatar-view')">
                <i class="bi bi-x-lg"></i>
            </button>
            <div id="avatar-view-container"
                class="rounded-circle shadow-lg d-flex align-items-center justify-content-center overflow-hidden"
                style="width: 300px; height: 300px; background: white; border: 4px solid white;"></div>
        </div>
    </div>
</div>

<!-- 13. XP Details Modal -->
<div class="modal fade" id="modal-xp-details" tabindex="-1" aria-hidden="true" style="z-index: 1075;">
    <div class="modal-dialog modal-dialog-centered mx-auto" style="max-width: 340px;">
        <div class="modal-content border-0 shadow-lg"
            style="border-radius: 30px; background: rgba(255,255,255,0.95); backdrop-filter: blur(20px);">
            <div class="modal-body p-4 text-center">
                <div class="mb-3">
                    <div class="icon-wrap mx-auto rounded-circle d-flex align-items-center justify-content-center bg-light"
                        style="width: 60px; height: 60px;">
                        <i id="xp-details-icon" class="bi bi-controller text-primary fs-1"></i>
                    </div>
                </div>
                <h5 class="fw-bold mb-1" id="xp-details-game">Brain Battle</h5>
                <p class="text-muted small mb-4" id="xp-details-date">27.02.2026 12:30</p>

                <div class="p-3 bg-light rounded-4 mb-4 text-start">
                    <h6 class="fw-bold mb-3 text-center" style="font-size: 14px;">Расчет опыта (XP)</h6>

                    <div class="d-flex justify-content-between mb-2 pb-2 border-bottom">
                        <span class="text-muted small"><i class="bi bi-gift me-1"></i> Базовый опыт:</span>
                        <span class="fw-bold">+20 XP</span>
                    </div>

                    <div class="d-flex justify-content-between mb-2 pb-2 border-bottom">
                        <span class="text-muted small"><i class="bi bi-trophy me-1"></i> За <span
                                id="xp-details-pos">1</span> место:</span>
                        <span class="fw-bold text-warning" id="xp-details-rank-bonus">+100 XP</span>
                    </div>

                    <div class="d-flex justify-content-between mb-2 pb-2 border-bottom">
                        <span class="text-muted small"><i class="bi bi-star me-1"></i> За игровой счет:</span>
                        <span class="fw-bold" id="xp-details-score-bonus">+150 XP</span>
                    </div>

                    <div class="d-flex justify-content-between mt-3">
                        <span class="fw-bold">Итого получено:</span>
                        <span class="fw-bold text-success fs-5" id="xp-details-total">+270 XP</span>
                    </div>
                </div>

                <div class="text-muted mb-4 small text-start px-2" style="font-size: 11px; line-height: 1.4;">
                    <i class="bi bi-info-circle me-1"></i>
                    Бонус за счет составляет 10% от ваших игровых очков <span id="xp-details-score-raw"
                        class="fw-bold">(3622)</span>, но не более 150 дополнительных XP за одну игру.
                </div>

                <button class="btn btn-primary w-100 rounded-pill py-3 fw-bold shadow-sm"
                    data-bs-dismiss="modal">Понятно</button>
            </div>
        </div>
    </div>
</div>

<!-- 14. Add Bot Difficulty Modal -->
<div class="modal fade lobby-modal" id="addBotModal" tabindex="-1" aria-labelledby="add-bot-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered add-bot-modal-dialog">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-0">
                <h5 class="modal-title" id="add-bot-modal-title">Добавить бота</h5>
                <button type="button" class="btn-close add-bot-modal-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
            </div>
            <div class="modal-body">
                <div class="add-bot-option-list" role="group" aria-label="Сложность бота">
                    <button type="button" class="btn-unstyled add-bot-option-btn add-bot-option-btn--easy" onclick="addBot('easy')">
                        <span class="add-bot-option-icon" aria-hidden="true"><i class="bi bi-feather"></i></span>
                        <span class="add-bot-option-copy">
                            <span class="add-bot-option-title">Лёгкий</span>
                            <span class="add-bot-option-desc">Спокойный темп, прощает ошибки</span>
                        </span>
                        <i class="bi bi-chevron-right add-bot-option-chevron" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn-unstyled add-bot-option-btn add-bot-option-btn--medium" onclick="addBot('medium')">
                        <span class="add-bot-option-icon" aria-hidden="true"><i class="bi bi-robot"></i></span>
                        <span class="add-bot-option-copy">
                            <span class="add-bot-option-title">Средний</span>
                            <span class="add-bot-option-desc">Сбалансированный соперник</span>
                        </span>
                        <i class="bi bi-chevron-right add-bot-option-chevron" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn-unstyled add-bot-option-btn add-bot-option-btn--hard" onclick="addBot('hard')">
                        <span class="add-bot-option-icon" aria-hidden="true"><i class="bi bi-fire"></i></span>
                        <span class="add-bot-option-copy">
                            <span class="add-bot-option-title">Сложный</span>
                            <span class="add-bot-option-desc">Просчитывает ходы и играет на победу</span>
                        </span>
                        <i class="bi bi-chevron-right add-bot-option-chevron" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
