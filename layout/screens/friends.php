<!-- Screen: Friends -->
<div id="screen-friends" class="screen">
    <div class="friends-view-wrapper">
        <div class="friends-screen-header mb-3">
            <div class="d-flex align-items-center min-w-0">
                <button type="button" class="btn-back friends-back-btn me-2" onclick="closeFriendsScreen()" aria-label="Назад">
                    <i class="bi bi-chevron-left" aria-hidden="true"></i>
                </button>
                <h4 class="fw-bold m-0">Друзья</h4>
            </div>
            <div class="friends-header-actions">
                <span id="friends-streak-badge" class="friends-streak-badge" style="display:none;"></span>
                <button type="button" class="btn-unstyled friends-header-lb-btn" onclick="openLeaderboardScreen('friends')" aria-label="Рейтинг друзей">
                    <i class="bi bi-trophy-fill" aria-hidden="true"></i>
                    <span>Рейтинг</span>
                </button>
            </div>
        </div>

        <!-- Tabs -->
        <div class="nav nav-pills nav-fill mb-2 rounded-pill p-1 friends-tabs-bar">
            <div class="nav-item" style="cursor:pointer">
                <a class="nav-link active rounded-pill" id="btn-friends-my" onclick="switchFriendsTab('my')">Мои</a>
            </div>
            <div class="nav-item" style="cursor:pointer">
                <a class="nav-link rounded-pill" id="btn-friends-find" onclick="switchFriendsTab('find')">Добавить</a>
            </div>
            <div class="nav-item" style="cursor:pointer">
                <a class="nav-link rounded-pill" id="btn-friends-requests" onclick="switchFriendsTab('requests')">Заявки
                    <span id="friends-req-count" class="badge bg-danger rounded-circle ms-1"
                        style="display:none;">0</span></a>
            </div>
        </div>

        <!-- Custom Tabs Content -->
        <div class="friends-tab-content w-100">
            <!-- My Friends Tab -->
            <div id="tab-friends-my" class="friends-tab-pane active w-100" style="display: block;">
                <div id="friends-inline-requests" class="friends-inline-requests mb-3" style="display:none;"></div>

                <div class="friend-search-shell mb-2">
                    <div class="friend-search-input-wrap">
                        <span class="friend-search-icon bi bi-search" aria-hidden="true"></span>
                        <input type="text" id="friends-search-input" class="friend-search-field"
                            aria-label="Фильтр по друзьям"
                            placeholder="Поиск среди друзей"
                            autocomplete="off"
                            oninput="debounceFilterFriends()">
                    </div>
                </div>

                <!-- Friends List (grouped by live presence sections) -->
                <div id="friends-list-container">
                    <div class="text-center py-5">
                        <div class="spinner-border text-primary spinner-border-sm"></div>
                    </div>
                </div>
            </div>

            <!-- Find Friends Tab -->
            <div id="tab-friends-find" class="friends-tab-pane w-100" style="display: none;">
                <div class="friend-search-shell mb-3">
                    <label for="friend-add-search-input" class="friend-search-label">Найти игрока</label>
                    <div class="friend-search-input-wrap">
                        <span class="friend-search-icon bi bi-search" aria-hidden="true"></span>
                        <input type="text" id="friend-add-search-input" class="friend-search-field"
                            placeholder="Введите @username или имя"
                            autocomplete="off"
                            onkeydown="if(event.key === 'Enter'){ event.preventDefault(); searchUsersToAddAction(); }"
                            oninput="debounceSearchUsersToAdd()">
                    </div>
                </div>
                <div class="small text-muted mb-3 px-1">
                    Минимум 2 символа для поиска. Нажмите на строку для просмотра профиля.
                </div>
                <div id="friend-add-empty-hint" class="friend-find-empty-hint">
                    <div class="friend-find-empty-icon" aria-hidden="true">
                        <i class="bi bi-person-plus"></i>
                    </div>
                    <div class="friend-find-empty-title">Найдите друзей по имени или @username</div>
                    <p class="friend-find-empty-text">Введите минимум 2 символа в поле выше, чтобы отправить заявку и играть вместе.</p>
                </div>
                <div id="friend-add-search-results" class="friend-add-results" style="display:none;">
                    <div id="friend-add-search-list"></div>
                </div>
            </div>

            <!-- Requests Tab -->
            <div id="tab-friends-requests" class="friends-tab-pane w-100" style="display: none;">
                <!-- Sub-toggle for Incoming vs Outgoing -->
                <div class="d-flex justify-content-center mb-3">
                    <div class="btn-group rounded-pill p-1 friend-req-subtoggle" role="group" aria-label="Тип заявок">
                        <button type="button" class="btn btn-sm rounded-pill fw-bold active" id="btn-req-sub-in" onclick="switchRequestsSubTab('incoming')">
                            Входящие <span id="friends-sub-in-badge" class="badge bg-danger rounded-circle ms-1" style="display:none;">0</span>
                        </button>
                        <button type="button" class="btn btn-sm rounded-pill fw-bold text-muted" id="btn-req-sub-out" onclick="switchRequestsSubTab('outgoing')">
                            Отправленные <span id="friends-sub-out-badge" class="badge bg-secondary rounded-circle ms-1" style="display:none;">0</span>
                        </button>
                    </div>
                </div>

                <!-- Incoming list container -->
                <div id="friends-req-incoming-container">
                    <div id="friends-req-container">
                        <p class="text-center text-muted m-0 p-0">Нет новых заявок</p>
                    </div>
                </div>

                <!-- Outgoing list container -->
                <div id="friends-req-outgoing-container" style="display: none;">
                    <div id="friends-req-out-list">
                        <p class="text-center text-muted m-0 p-0">Нет отправленных заявок</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
