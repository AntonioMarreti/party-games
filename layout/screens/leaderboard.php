<!-- Screen: Leaderboard -->
<div id="screen-leaderboard" class="screen">
    <div class="leaderboard-view-wrapper">
        <div class="leaderboard-screen-header mb-3">
            <button type="button" class="btn-back leaderboard-back-btn me-3" onclick="closeLeaderboardScreen()" aria-label="Назад">
                <i class="bi bi-chevron-left" aria-hidden="true"></i>
            </button>
            <h4 class="fw-bold m-0">Рейтинг</h4>
        </div>

        <!-- Scope Segment: Friends (default) / Global -->
        <div class="nav nav-pills nav-fill mb-3 rounded-pill p-1 leaderboard-tabs" role="tablist" aria-label="Раздел рейтинга">
            <div class="nav-item">
                <button type="button" class="nav-link active rounded-pill w-100" id="btn-lb-friends"
                    onclick="setLeaderboardScope('friends')" role="tab" aria-selected="true">Друзья</button>
            </div>
            <div class="nav-item">
                <button type="button" class="nav-link rounded-pill w-100" id="btn-lb-global"
                    onclick="setLeaderboardScope('global')" role="tab" aria-selected="false">Общий топ</button>
            </div>
        </div>

        <!-- Period Chips: Week / All time -->
        <div class="leaderboard-period-bar mb-3" role="group" aria-label="Период рейтинга">
            <button type="button" class="btn-unstyled leaderboard-period-chip" id="btn-lb-period-week"
                onclick="setLeaderboardPeriod('week')" aria-pressed="false">За неделю</button>
            <button type="button" class="btn-unstyled leaderboard-period-chip active" id="btn-lb-period-all"
                onclick="setLeaderboardPeriod('all')" aria-pressed="true">За всё время</button>
        </div>

        <!-- Personal Goal Card (Friends scope) -->
        <div id="leaderboard-rival-card" class="leaderboard-rival-card mb-3" style="display:none;"></div>

        <!-- Leaderboard List -->
        <div id="leaderboard-screen-container" class="leaderboard-list-container">
            <div class="text-center py-5">
                <div class="spinner-border text-primary spinner-border-sm"></div>
            </div>
        </div>

        <div class="leaderboard-bottom-spacer"></div>
    </div>

    <!-- Pinned Current User Rank Dock (Global scope when outside top rows) -->
    <div id="leaderboard-my-rank-dock" class="leaderboard-my-rank-dock" style="display:none;">
        <div id="leaderboard-my-rank-bar" class="leaderboard-my-rank-bar"></div>
    </div>
</div>
