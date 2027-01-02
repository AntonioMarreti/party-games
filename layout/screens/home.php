<!-- Tab: Home -->
<div id="tab-home" class="tab-content active-tab">
    <div class="header-bg home-hero">
        <div class="d-flex align-items-center justify-content-between gap-3">
            <div>
                <div class="header-title">Во что поиграем?</div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" id="home-friends-button" class="btn-unstyled home-header-icon-button"
                    onclick="openFriendsScreen()" aria-label="Друзья" title="Друзья">
                    <i class="bi bi-people-fill" aria-hidden="true"></i>
                    <span id="home-friends-badge" class="home-icon-badge" style="display:none;">0</span>
                </button>
                <button type="button" id="home-daily-tasks-button" class="btn-unstyled home-daily-tasks-button"
                    onclick="openDailyTasksEntry()" aria-label="Задания дня" title="Задания дня">
                    <i class="bi bi-calendar2-check" aria-hidden="true"></i>
                </button>
            </div>
        </div>
    </div>

    <div class="content-wrapper home-flow">
        <div id="home-primary-cta" class="home-primary-cta" role="button" tabindex="0"
            data-home-cta-state="create"
            onclick="handleHomePrimaryCtaClick(event)"
            onkeydown="if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); handleHomePrimaryCtaClick(event); }">
            <span class="home-primary-cta-icon" id="home-primary-cta-icon">
                <i class="bi bi-people-fill" aria-hidden="true"></i>
            </span>
            <span class="home-primary-cta-copy">
                <span class="home-primary-cta-title" id="home-primary-cta-title">Собрать компанию</span>
                <span class="home-primary-cta-desc" id="home-primary-cta-desc">Открыть комнату и позвать друзей</span>
            </span>
            <span class="home-primary-cta-tail">
                <span class="home-primary-cta-action-pill" id="home-primary-cta-action-pill" hidden>Войти</span>
                <button type="button" id="home-primary-cta-dismiss" class="btn-unstyled home-primary-cta-dismiss"
                    onclick="dismissHomeActiveInvite(event)" aria-label="Скрыть приглашение" title="Скрыть" hidden>
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
                <span class="home-primary-cta-chevron" id="home-primary-cta-chevron" aria-hidden="true">
                    <i class="bi bi-chevron-right"></i>
                </span>
            </span>
        </div>

        <div class="home-secondary-actions">
            <button type="button" class="btn-unstyled home-secondary-action" data-bs-toggle="modal" data-bs-target="#joinModal">
                <i class="bi bi-qr-code-scan" aria-hidden="true"></i>
                <span>Войти по коду или QR</span>
            </button>
        </div>

        <section class="home-section">
            <div class="section-title">Хочу играть</div>
            <div class="play-mode-grid" id="home-play-modes" role="list">
                <button type="button" class="btn-unstyled play-mode-card active" data-home-game-filter="company">
                    <i class="bi bi-people-fill" aria-hidden="true"></i>
                    <span class="play-mode-copy">
                        <span>Компания</span>
                    </span>
                </button>
                <button type="button" class="btn-unstyled play-mode-card" data-home-game-filter="duo">
                    <i class="bi bi-person-hearts" aria-hidden="true"></i>
                    <span class="play-mode-copy">
                        <span>Вдвоём</span>
                    </span>
                </button>
                <button type="button" class="btn-unstyled play-mode-card" data-home-game-filter="solo">
                    <i class="bi bi-person-fill" aria-hidden="true"></i>
                    <span class="play-mode-copy">
                        <span>Соло</span>
                    </span>
                </button>
            </div>
        </section>

        <section class="home-section">
            <div class="home-section-header">
                <div class="section-title mb-0">Рекомендуемые игры</div>
                <button type="button" class="btn-unstyled home-section-link" onclick="openGameCatalog()">Все игры →</button>
            </div>
            <div class="recommended-games-list" id="popular-games-list">
                <div class="text-center w-100 opacity-50 py-3">
                    <div class="spinner-border spinner-border-sm"></div>
                </div>
            </div>
        </section>

        <section class="home-section" id="home-public-rooms-section">
            <div id="home-public-rooms-list" data-public-rooms-list="home" class="position-relative">
                <div class="text-center w-100 opacity-50 py-3">
                    <div class="spinner-border spinner-border-sm"></div>
                </div>
            </div>
        </section>

        <section class="home-section" id="home-community-chat-section">
            <div class="home-community-card" role="button" tabindex="0" onclick="openCommunityChat(event)"
                onkeydown="if ((event.key === 'Enter' || event.key === ' ') && !event.target?.closest?.('.home-community-dismiss')) { event.preventDefault(); openCommunityChat(event); }">
                <div class="home-community-icon" aria-hidden="true">
                    <i class="bi bi-telegram" aria-hidden="true"></i>
                </div>
                <div class="home-community-copy">
                    <span class="home-community-title">Чат игроков Mood On</span>
                    <span class="home-community-desc">Поиск компании, идеи и свежие обновления</span>
                </div>
                <div class="home-community-tail">
                    <i class="bi bi-chevron-right home-community-chevron" aria-hidden="true"></i>
                    <button type="button" class="btn-unstyled home-community-dismiss"
                        onclick="dismissHomeCommunityBanner(event)" aria-label="Скрыть плашку чата" title="Скрыть">
                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
        </section>
        <script>
            try {
                if (window.localStorage && localStorage.getItem('moodon_hide_community_banner_v1') === '1') {
                    var el = document.getElementById('home-community-chat-section');
                    if (el) el.hidden = true;
                }
            } catch (_) {}
        </script>
    </div>
</div>
