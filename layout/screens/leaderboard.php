<!-- Screen: Leaderboard -->
<div id="screen-leaderboard" class="screen">
    <div class="header-bg">
        <div class="d-flex align-items-center gap-3">
            <button type="button" class="btn-back" onclick="showScreen('lobby'); switchTab('profile');" aria-label="Назад">
                <i class="bi bi-chevron-left" aria-hidden="true"></i>
            </button>
            <div class="min-w-0">
                <div class="header-title">Топ игроков</div>
                <div class="header-subtitle">Лучшие из лучших</div>
            </div>
        </div>
    </div>

    <div class="content-wrapper pt-4">
        <!-- Tabs -->
        <ul class="nav nav-pills nav-fill mb-3 rounded-pill p-1 shadow-sm mx-3 leaderboard-tabs">
            <li class="nav-item">
                <a class="nav-link active rounded-pill d-flex align-items-center justify-content-center" style="min-height: 44px;" id="btn-lb-global" data-bs-toggle="pill" href="#tab-lb-global"
                    onclick="loadLeaderboardList('global')">Глобальный</a>
            </li>
            <li class="nav-item">
                <a class="nav-link rounded-pill d-flex align-items-center justify-content-center" style="min-height: 44px;" id="btn-lb-friends" data-bs-toggle="pill" href="#tab-lb-friends"
                    onclick="loadLeaderboardList('friends')">Друзья</a>
            </li>
        </ul>

        <!-- Leaderboard List -->
        <div id="leaderboard-screen-container" class="px-2 pb-5">
            <div class="text-center py-5">
                <div class="spinner-border text-primary spinner-border-sm"></div>
            </div>
        </div>
        <div style="height: 100px;"></div>
    </div>
</div>