/**
 * Social Manager Module
 * Handles friends, leaderboards, user profiles, and stats fetching.
 */

// === STATE ===
let cachedUserStats = null;
let cachedDailyTasks = [];
let cachedAllAchievements = null;
let profileDailyExpanded = false;
let profileDailyShowAll = false;
let dailyTaskClaimInFlight = null;
let rewardsView = 'overview';
let rewardsAchievementFilter = 'all';

// === USER PROFILES & STATS ===

async function loadMyProfileStats() {
    if (typeof window.apiRequest !== 'function') return;
    if (!window.globalUser) return;

    try {
        // We need achievements count, so we must fetch full stats
        const res = await window.apiRequest({ action: 'get_stats', user_id: window.globalUser.id });
        if (res.status !== 'ok') return;

        const stats = res.stats || {};
        cachedUserStats = stats;

        // Update Main View Counts
        const achievementsCount = (stats.achievements || []).length;
        if (window.safeText) {
            window.safeText('profile-stat-wins', formatNumberSpaced(stats.total_wins || 0));
            window.safeText('profile-stat-xp', formatNumberSpaced(stats.total_points_earned || 0));
            window.safeText('profile-stat-achievements', formatNumberSpaced(achievementsCount));
        }

        // Ensure Level is sync
        const xp = stats.total_points_earned || 0;
        const lvl = typeof window.calculateLevel === 'function' ? window.calculateLevel(xp) : 1;
        const progress = getLevelProgress(xp, lvl);
        const remainingXp = Math.max(0, Math.round(progress.nextThreshold - xp));
        if (window.safeText) {
            window.safeText('profile-level-text', 'Уровень ' + lvl);
            window.safeText('profile-xp-text', remainingXp > 0 ? `Ещё ${remainingXp} XP до ур. ${lvl + 1}` : `Ур. ${lvl + 1} открыт`);
        }
        const profileProgress = document.getElementById('profile-xp-progress');
        if (profileProgress) profileProgress.style.width = progress.percent + '%';

        // Weekly Company Streak card
        renderProfileCompanyStreak(stats.company_streak || null);
    } catch (err) {
        console.warn('Profile Stats Error:', err);
    }

    loadProfileDailyTasks();
}

function renderProfileCompanyStreak(streak) {
    const card = document.getElementById('profile-company-streak-card');
    const friendsBadge = document.getElementById('friends-streak-badge');

    const weeklyGames = Math.max(0, Number(streak?.weekly_social_games) || 0);
    const weeklyGoal = Math.max(1, Number(streak?.weekly_goal) || 3);
    const weekStreak = Math.max(0, Number(streak?.company_week_streak) || 0);
    const companions = Array.isArray(streak?.week_companions) ? streak.week_companions : [];

    if (friendsBadge) {
        if (weekStreak >= 1) {
            const fullLabel = `Серия компании: ${weekStreak} ${getRussianPlural(weekStreak, 'неделя', 'недели', 'недель')}`;
            friendsBadge.innerHTML = `<i class="bi bi-fire" aria-hidden="true"></i><span>${weekStreak} нед.</span>`;
            friendsBadge.setAttribute('aria-label', fullLabel);
            friendsBadge.setAttribute('title', fullLabel);
            friendsBadge.style.display = 'inline-flex';
        } else {
            friendsBadge.style.display = 'none';
        }
    }

    if (!card) return;
    card.style.display = 'block';

    const pct = Math.min(100, Math.round((weeklyGames / weeklyGoal) * 100));
    const gamesWord = getRussianPlural(weeklyGames, 'партия', 'партии', 'партий');
    const subEl = document.getElementById('profile-streak-sub');
    const pillEl = document.getElementById('profile-streak-pill');
    const fillEl = document.getElementById('profile-streak-progress-fill');
    const avatarsEl = document.getElementById('profile-streak-avatars');
    const captionEl = document.getElementById('profile-streak-caption');

    if (subEl) {
        subEl.textContent = weeklyGames >= weeklyGoal
            ? `Цель выполнена · ${weeklyGames} ${gamesWord} за неделю`
            : `${weeklyGames} из ${weeklyGoal} партий за неделю`;
    }
    if (pillEl) {
        if (weekStreak >= 1) {
            pillEl.textContent = `${weekStreak} ${getRussianPlural(weekStreak, 'неделя', 'недели', 'недель')}`;
            pillEl.classList.add('is-active');
        } else {
            pillEl.textContent = `${Math.min(weeklyGames, weeklyGoal)}/${weeklyGoal}`;
            pillEl.classList.remove('is-active');
        }
    }
    if (fillEl) {
        fillEl.style.width = `${pct}%`;
    }

    if (avatarsEl) {
        if (companions.length > 0) {
            avatarsEl.innerHTML = companions.slice(0, 4).map((c) => {
                const avatarHtml = typeof window.renderAvatar === 'function'
                    ? window.renderAvatar(c, 'xs')
                    : `<span class="profile-streak-avatar-fallback">${escapeProfileHtml(String(c.display_name || 'И').charAt(0).toUpperCase())}</span>`;
                return `<span class="profile-streak-avatar-item" title="${getSafeUserDisplayName(c)}">${avatarHtml}</span>`;
            }).join('');
            avatarsEl.style.display = 'inline-flex';
        } else {
            avatarsEl.innerHTML = '';
            avatarsEl.style.display = 'none';
        }
    }

    if (captionEl) {
        if (companions.length > 0) {
            const names = companions.slice(0, 2).map((c) => getSafeUserDisplayName(c));
            const extra = companions.length > 2 ? ` и ещё ${companions.length - 2}` : '';
            captionEl.textContent = `Вместе играли: ${names.join(', ')}${extra}`;
        } else {
            captionEl.textContent = 'Засчитываются партии с друзьями и живыми игроками';
        }
    }
}

function getLevelProgress(xp, level) {
    const safeXp = Math.max(0, Number(xp) || 0);
    const safeLevel = Math.max(1, Number(level) || 1);
    const prevThreshold = Math.pow(safeLevel - 1, 2) * 100;
    const nextThreshold = Math.pow(safeLevel, 2) * 100;
    const span = Math.max(1, nextThreshold - prevThreshold);
    const percent = Math.min(100, Math.max(0, ((safeXp - prevThreshold) / span) * 100));
    return { prevThreshold, nextThreshold, percent };
}

function escapeProfileHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (char) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    }[char]));
}

function getSafeUserDisplayName(user, fallback = 'Игрок') {
    const raw = user?.custom_name || user?.first_name || user?.username || fallback;
    const name = String(raw ?? '').replace(/[\u0000-\u001F\u007F]/g, '').trim();
    return escapeProfileHtml(name || fallback);
}

async function loadProfileDailyTasks() {
    const card = document.getElementById('profile-daily-card');
    const list = document.getElementById('profile-daily-list');
    const summary = document.getElementById('profile-daily-summary');
    if (!card || !list || typeof window.apiRequest !== 'function') return;

    try {
        card.style.display = 'block';
        if (summary) summary.textContent = 'Загружаем...';

        await fetchDailyTasks();
        renderProfileDailyTasks();
    } catch (err) {
        console.warn('Daily Tasks Error:', err);
        card.style.display = 'block';
        card.classList.remove('expanded');
        cachedDailyTasks = [];
        if (summary) summary.textContent = 'Задания временно недоступны';
        const chip = document.getElementById('profile-daily-reward-chip');
        const toggle = document.getElementById('profile-daily-toggle');
        const head = document.getElementById('profile-daily-head');
        const expandedWrap = document.getElementById('profile-daily-expanded-wrap');
        if (chip) chip.style.display = 'none';
        if (toggle) toggle.style.display = 'none';
        if (head) head.setAttribute('aria-expanded', 'false');
        if (expandedWrap) expandedWrap.classList.remove('is-open');
        list.innerHTML = '';
    }
}

async function fetchDailyTasks() {
    if (typeof window.apiRequest !== 'function') {
        throw new Error('Daily tasks API unavailable');
    }

    const res = await window.apiRequest({ action: 'get_daily_tasks' });
    if (res.status !== 'ok' || !Array.isArray(res.tasks)) {
        throw new Error(res.message || 'Не удалось загрузить задания');
    }

    cachedDailyTasks = res.tasks;
    return cachedDailyTasks;
}

function renderProfileDailyTasks(options = {}) {
    const card = document.getElementById('profile-daily-card');
    const list = document.getElementById('profile-daily-list');
    const summary = document.getElementById('profile-daily-summary');
    const toggle = document.getElementById('profile-daily-toggle');
    const head = document.getElementById('profile-daily-head');
    const chip = document.getElementById('profile-daily-reward-chip');
    const expandedWrap = document.getElementById('profile-daily-expanded-wrap');
    if (!card || !list) return;
    const animateList = !!options.animateList;
    const previousWrapHeight = animateList && expandedWrap ? expandedWrap.getBoundingClientRect().height : 0;

    const tasks = Array.isArray(cachedDailyTasks) ? cachedDailyTasks : [];
    if (!tasks.length) {
        card.style.display = 'block';
        card.classList.remove('expanded');
        profileDailyShowAll = false;
        if (summary) summary.textContent = 'Заданий пока нет';
        if (chip) chip.style.display = 'none';
        list.innerHTML = '';
        if (toggle) toggle.style.display = 'none';
        if (head) head.setAttribute('aria-expanded', 'false');
        if (expandedWrap) expandedWrap.classList.remove('is-open');
        return;
    }

    const completed = tasks.filter(task => task.status === 'completed' || task.status === 'claimed').length;
    const readyToClaim = tasks.filter(task => task.status === 'completed');
    const readyXp = readyToClaim.reduce((sum, task) => sum + (Number(task.xp_reward) || 0), 0);
    if (summary) summary.textContent = `${completed}/${tasks.length} выполнено`;
    if (chip) {
        chip.style.display = readyXp > 0 ? 'inline-flex' : 'none';
        chip.textContent = readyXp > 0 ? `+${readyXp} XP` : '';
    }

    card.classList.toggle('expanded', profileDailyExpanded);
    if (head) head.setAttribute('aria-expanded', profileDailyExpanded ? 'true' : 'false');
    if (expandedWrap) expandedWrap.classList.toggle('is-open', profileDailyExpanded);

    const visibleTasks = profileDailyShowAll ? tasks : tasks.slice(0, 3);
    list.innerHTML = visibleTasks.map(renderProfileDailyTaskRow).join('');

    if (toggle) {
        toggle.style.display = profileDailyExpanded ? 'block' : 'none';
        if (tasks.length > 3 && !profileDailyShowAll) {
            toggle.innerHTML = `
                <div class="daily-profile-actions">
                    <button type="button" class="btn-unstyled daily-profile-action-link" onclick="event.stopPropagation(); showAllProfileDailyTasks()">
                        Показать все ${tasks.length}
                    </button>
                    <span class="daily-profile-actions-separator" aria-hidden="true">·</span>
                    <button type="button" class="btn-unstyled daily-profile-action-link" onclick="event.stopPropagation(); collapseProfileDailyTasks()">
                        Свернуть
                    </button>
                </div>
            `;
        } else if (tasks.length > 3 && profileDailyShowAll) {
            toggle.innerHTML = `
                <div class="daily-profile-actions">
                    <button type="button" class="btn-unstyled daily-profile-action-link" onclick="event.stopPropagation(); previewProfileDailyTasks()">
                        Показать 3
                    </button>
                    <span class="daily-profile-actions-separator" aria-hidden="true">·</span>
                    <button type="button" class="btn-unstyled daily-profile-action-link" onclick="event.stopPropagation(); collapseProfileDailyTasks()">
                        Свернуть
                    </button>
                </div>
            `;
        } else {
            toggle.innerHTML = `
                <div class="daily-profile-actions">
                    <button type="button" class="btn-unstyled daily-profile-action-link" onclick="event.stopPropagation(); collapseProfileDailyTasks()">
                        Свернуть
                    </button>
                </div>
            `;
        }
    }

    animateProfileDailyHeight(expandedWrap, previousWrapHeight, animateList);
}

function renderProfileDailyTaskRow(task) {
    const progress = Math.min(Number(task.progress) || 0, Number(task.target_count) || 1);
    const target = Math.max(1, Number(task.target_count) || 1);
    const reward = Number(task.xp_reward) || 0;
    const title = escapeProfileHtml(task.title || 'Задание');
    const code = escapeProfileHtml(task.code || '');
    const taskId = Number(task.task_id || task.id || 0);
    const isCompleted = task.status === 'completed';
    const isClaimed = task.status === 'claimed';
    const rowClass = isCompleted ? 'is-claimable' : (isClaimed ? 'is-claimed' : 'is-active');
    const subtitle = isCompleted
        ? `Выполнено · +${reward} XP`
        : (isClaimed ? `Получено · +${reward} XP` : `${progress}/${target} · +${reward} XP`);
    const clickAttr = isCompleted ? ` onclick="claimProfileDailyTask(${taskId}, '${code}')"` : '';
    const checkIcon = `
        <svg class="profile-daily-status-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path d="M9 12.5l2 2 4.5-5"></path>
            <circle cx="12" cy="12" r="8.5"></circle>
        </svg>
    `;
    const claimIcon = `
        <svg class="profile-daily-status-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <circle cx="12" cy="12" r="8.5"></circle>
            <path d="M12 7.5v9"></path>
            <path d="M7.5 12h9"></path>
        </svg>
    `;
    let statusHtml = `
        <span class="profile-daily-status profile-daily-status-active" aria-label="${progress}/${target}">
            ${progress}/${target}
        </span>
    `;

    if (isCompleted) {
        statusHtml = `
            <button type="button" class="btn-unstyled profile-daily-status profile-daily-status-claim"
                onclick="event.stopPropagation(); claimProfileDailyTask(${taskId}, '${code}')"
                aria-label="Получить ${reward} XP">
                ${claimIcon}
            </button>
        `;
    } else if (isClaimed) {
        statusHtml = `
            <span class="profile-daily-status profile-daily-status-claimed" aria-label="Получено">
                ${checkIcon}
            </span>
        `;
    }

    return `
        <div class="profile-daily-row ${rowClass}"${clickAttr}>
            <div class="profile-daily-row-main">
                <div class="profile-daily-row-title">${title}</div>
                <div class="profile-daily-row-meta">${subtitle}</div>
            </div>
            ${statusHtml}
        </div>
    `;
}

function toggleProfileDailyTasks() {
    profileDailyExpanded = !profileDailyExpanded;
    if (!profileDailyExpanded) profileDailyShowAll = false;
    renderProfileDailyTasks();
}

function showAllProfileDailyTasks() {
    profileDailyExpanded = true;
    profileDailyShowAll = true;
    renderProfileDailyTasks({ animateList: true });
}

function previewProfileDailyTasks() {
    profileDailyExpanded = true;
    profileDailyShowAll = false;
    renderProfileDailyTasks({ animateList: true });
}

function collapseProfileDailyTasks() {
    profileDailyExpanded = false;
    profileDailyShowAll = false;
    renderProfileDailyTasks();
}

function animateProfileDailyHeight(expandedWrap, previousHeight, shouldAnimate) {
    if (!expandedWrap || !shouldAnimate || !profileDailyExpanded) return;
    const nextHeight = expandedWrap.getBoundingClientRect().height;
    if (!previousHeight || !nextHeight || Math.abs(nextHeight - previousHeight) < 2) return;
    expandedWrap.style.height = `${previousHeight}px`;
    expandedWrap.classList.add('is-resizing');
    requestAnimationFrame(() => {
        expandedWrap.style.height = `${nextHeight}px`;
        window.setTimeout(() => {
            expandedWrap.style.height = '';
            expandedWrap.classList.remove('is-resizing');
        }, 240);
    });
}

async function claimProfileDailyTask(taskId, code) {
    return claimDailyTaskReward(taskId, code);
}

async function claimDailyTaskReward(taskId, code) {
    if (typeof window.apiRequest !== 'function') return;
    const sourceKey = taskId > 0 ? String(taskId) : String(code || '');
    if (dailyTaskClaimInFlight === sourceKey) return;
    dailyTaskClaimInFlight = sourceKey;
    renderDailyTasksModal();

    try {
        const payload = { action: 'claim_daily_task' };
        if (taskId > 0) payload.task_id = taskId;
        else payload.code = code;

        const res = await window.apiRequest(payload);
        if (res.status !== 'ok') {
            throw new Error(res.message || 'Не удалось получить XP');
        }

        if (window.showToast) window.showToast(res.already_claimed ? 'Награда уже получена' : 'XP получен', 'success');
        await fetchDailyTasks();
        renderProfileDailyTasks();
        renderDailyTasksModal();
        await loadMyProfileStats();
        renderRewardsCurrentView();
    } catch (err) {
        console.warn('Daily Task Claim Error:', err);
        if (window.showToast) window.showToast(err.message || 'Не удалось получить награду', 'error');
    } finally {
        dailyTaskClaimInFlight = null;
        renderDailyTasksModal();
    }
}

async function openDailyTasksModal() {
    if (typeof window.showModal === 'function') {
        window.showModal('modal-daily-tasks');
    }

    if (cachedDailyTasks.length) {
        renderDailyTasksModal();
    } else {
        renderDailyTasksModalState('Загружаем задания...');
    }

    try {
        await fetchDailyTasks();
        renderDailyTasksModal();
    } catch (err) {
        console.warn('Daily Tasks Modal Error:', err);
        renderDailyTasksModalState('Не удалось загрузить задания', true);
    }
}

function renderDailyTasksModalState(message, showRetry = false) {
    const summary = document.getElementById('daily-modal-summary-text');
    const chip = document.getElementById('daily-modal-reward-chip');
    const bar = document.getElementById('daily-modal-progress-bar');
    const list = document.getElementById('daily-modal-list');
    if (summary) summary.textContent = message;
    if (chip) chip.style.display = 'none';
    if (bar) bar.style.width = '0%';
    if (list) {
        list.innerHTML = `
            <div class="daily-tasks-modal-state">
                ${escapeProfileHtml(message)}
                ${showRetry ? '<br><button type="button" class="btn-unstyled daily-tasks-modal-retry mt-2" onclick="openDailyTasksModal()">Повторить</button>' : ''}
            </div>
        `;
    }
}

function renderDailyTasksModal() {
    const summary = document.getElementById('daily-modal-summary-text');
    const chip = document.getElementById('daily-modal-reward-chip');
    const bar = document.getElementById('daily-modal-progress-bar');
    const list = document.getElementById('daily-modal-list');
    if (!summary || !list) return;

    const tasks = Array.isArray(cachedDailyTasks) ? cachedDailyTasks : [];
    if (!tasks.length) {
        renderDailyTasksModalState('Сегодня заданий пока нет');
        return;
    }

    const completed = tasks.filter(task => task.status === 'completed' || task.status === 'claimed').length;
    const readyXp = tasks
        .filter(task => task.status === 'completed')
        .reduce((sum, task) => sum + (Number(task.xp_reward) || 0), 0);
    summary.textContent = `${completed}/${tasks.length} выполнено`;
    if (chip) {
        chip.style.display = readyXp > 0 ? 'inline-flex' : 'none';
        chip.textContent = readyXp > 0 ? `+${readyXp} XP доступно` : '';
    }
    if (bar) {
        bar.style.width = Math.min(100, Math.max(0, (completed / Math.max(1, tasks.length)) * 100)) + '%';
    }

    list.innerHTML = tasks.map(renderDailyTaskModalRow).join('');
}

function renderDailyTaskModalRow(task) {
    const progress = Math.min(Number(task.progress) || 0, Number(task.target_count) || 1);
    const target = Math.max(1, Number(task.target_count) || 1);
    const reward = Number(task.xp_reward) || 0;
    const title = escapeProfileHtml(task.title || 'Задание');
    const description = escapeProfileHtml(task.description || '');
    const code = escapeProfileHtml(task.code || '');
    const taskId = Number(task.task_id || task.id || 0);
    const isCompleted = task.status === 'completed';
    const isClaimed = task.status === 'claimed';
    const rowClass = isCompleted ? 'is-claimable' : (isClaimed ? 'is-claimed' : 'is-active');
    const subtitle = isCompleted
        ? `Выполнено · +${reward} XP`
        : (isClaimed ? `Получено · +${reward} XP` : `${progress}/${target} · +${reward} XP`);
    const clickAttr = isCompleted ? ` onclick="claimDailyTaskReward(${taskId}, '${code}')"` : '';
    const isLoading = dailyTaskClaimInFlight === (taskId > 0 ? String(taskId) : String(code || ''));
    const checkIcon = `
        <svg class="daily-task-modal-status-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path d="M9 12.5l2 2 4.5-5"></path>
            <circle cx="12" cy="12" r="8.5"></circle>
        </svg>
    `;
    const claimIcon = `
        <svg class="daily-task-modal-status-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <circle cx="12" cy="12" r="8.5"></circle>
            <path d="M12 7.5v9"></path>
            <path d="M7.5 12h9"></path>
        </svg>
    `;
    let statusHtml = `
        <span class="daily-task-modal-status daily-task-modal-status-active" aria-label="${progress}/${target}">
            ${progress}/${target}
        </span>
    `;

    if (isCompleted) {
        statusHtml = `
            <button type="button" class="btn-unstyled daily-task-modal-status daily-task-modal-status-claim ${isLoading ? 'is-loading' : ''}"
                onclick="event.stopPropagation(); claimDailyTaskReward(${taskId}, '${code}')"
                aria-label="Забрать ${reward} XP">
                ${isLoading ? '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>' : 'Забрать'}
            </button>
        `;
    } else if (isClaimed) {
        statusHtml = `
            <span class="daily-task-modal-status daily-task-modal-status-claimed" aria-label="Получено">
                ${checkIcon}
            </span>
        `;
    }

    return `
        <div class="daily-task-modal-row ${rowClass}"${clickAttr}>
            <div class="daily-task-modal-main">
                <div class="daily-task-modal-title">${title}</div>
                ${description ? `<div class="daily-task-modal-description">${description}</div>` : ''}
                <div class="daily-task-modal-meta">${subtitle}</div>
            </div>
            ${statusHtml}
        </div>
    `;
}

function renderRewardsDailyOverview() {
    const summary = document.getElementById('detail-daily-summary');
    const list = document.getElementById('detail-daily-list');
    if (!summary || !list) return;

    const tasks = Array.isArray(cachedDailyTasks) ? cachedDailyTasks : [];
    if (!tasks.length) {
        summary.textContent = '0/0';
        list.innerHTML = '<div class="rewards-overview-empty">Сегодня заданий пока нет</div>';
        return;
    }

    const completed = tasks.filter(task => task.status === 'completed' || task.status === 'claimed').length;
    const readyXp = tasks
        .filter(task => task.status === 'completed')
        .reduce((sum, task) => sum + (Number(task.xp_reward) || 0), 0);
    summary.textContent = readyXp > 0
        ? `${completed}/${tasks.length} · +${readyXp} XP`
        : `${completed}/${tasks.length}`;
    list.innerHTML = renderRewardsDailySummaryBlock(tasks);
}

function renderRewardsDailySummaryBlock(tasks) {
    const safeTasks = Array.isArray(tasks) ? tasks : [];
    const preview = safeTasks.slice(0, 4);

    return `
        <div class="rewards-preview-tile-row" aria-label="Задания дня">
            ${preview.map(renderRewardsDailyPreviewTile).join('')}
            ${renderRewardsNavTile('daily', 'Все задания')}
        </div>
    `;
}

function getRewardsDailyIconClass(task) {
    const code = String(task?.code || task?.event_type || '').toLowerCase();
    if (code.includes('win')) return 'bi-trophy-fill';
    if (code.includes('create_room') || code.includes('room_created')) return 'bi-people-fill';
    if (code.includes('schedule') || code.includes('scheduled_created')) return 'bi-calendar2-plus';
    if (code.includes('join_scheduled') || code.includes('scheduled_subscribed')) return 'bi-calendar2-check';
    if (code.includes('game_finished') || code.includes('play')) return 'bi-controller';
    return 'bi-stars';
}

function renderRewardsDailyPreviewTile(task) {
    const title = escapeProfileHtml(task?.title || 'Задание');
    const status = String(task?.status || '');
    const stateClass = status === 'claimed'
        ? 'is-claimed'
        : (status === 'completed' ? 'is-ready' : 'is-active');
    const iconClass = getRewardsDailyIconClass(task);

    return `
        <div class="rewards-preview-tile rewards-preview-tile-task ${stateClass}" title="${title}" aria-label="${title}">
            <i class="bi ${iconClass}" aria-hidden="true"></i>
            ${status === 'claimed' ? '<span class="rewards-preview-state-dot"><i class="bi bi-check2" aria-hidden="true"></i></span>' : ''}
            ${status === 'completed' ? '<span class="rewards-preview-state-dot"><i class="bi bi-plus" aria-hidden="true"></i></span>' : ''}
        </div>
    `;
}

function renderRewardsNavTile(view, label) {
    const safeView = view === 'achievements' ? 'achievements' : 'daily';
    return `
        <button type="button" class="btn-unstyled rewards-preview-tile rewards-preview-tile-nav"
            onclick="setRewardsView('${safeView}')" aria-label="${escapeProfileHtml(label)}">
            <i class="bi bi-chevron-right" aria-hidden="true"></i>
        </button>
    `;
}

function renderRewardsDailyTaskRow(task) {
    const progress = Math.min(Number(task.progress) || 0, Number(task.target_count) || 1);
    const target = Math.max(1, Number(task.target_count) || 1);
    const reward = Number(task.xp_reward) || 0;
    const title = escapeProfileHtml(task.title || 'Задание');
    const code = escapeProfileHtml(task.code || '');
    const taskId = Number(task.task_id || task.id || 0);
    const isCompleted = task.status === 'completed';
    const isClaimed = task.status === 'claimed';
    const rowClass = isCompleted ? 'is-claimable' : (isClaimed ? 'is-claimed' : 'is-active');
    const meta = isCompleted
        ? `Выполнено · +${reward} XP`
        : (isClaimed ? `Получено · +${reward} XP` : `${progress}/${target} · +${reward} XP`);
    const clickAttr = isCompleted ? ` onclick="claimDailyTaskReward(${taskId}, '${code}')"` : '';
    const isLoading = dailyTaskClaimInFlight === (taskId > 0 ? String(taskId) : String(code || ''));
    const checkIcon = `
        <svg class="rewards-daily-status-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path d="M9 12.5l2 2 4.5-5"></path>
            <circle cx="12" cy="12" r="8.5"></circle>
        </svg>
    `;
    const claimIcon = `
        <svg class="rewards-daily-status-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <circle cx="12" cy="12" r="8.5"></circle>
            <path d="M12 7.5v9"></path>
            <path d="M7.5 12h9"></path>
        </svg>
    `;
    let statusHtml = `
        <span class="rewards-daily-status rewards-daily-status-active" aria-label="${progress}/${target}">
            ${progress}/${target}
        </span>
    `;

    if (isCompleted) {
        statusHtml = `
            <button type="button" class="btn-unstyled rewards-daily-status rewards-daily-status-claim ${isLoading ? 'is-loading' : ''}"
                onclick="event.stopPropagation(); claimDailyTaskReward(${taskId}, '${code}')"
                aria-label="Получить ${reward} XP">
                ${isLoading ? '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>' : claimIcon}
            </button>
        `;
    } else if (isClaimed) {
        statusHtml = `
            <span class="rewards-daily-status rewards-daily-status-claimed" aria-label="Получено">
                ${checkIcon}
            </span>
        `;
    }

    return `
        <div class="rewards-daily-row ${rowClass}"${clickAttr}>
            <div class="rewards-daily-copy">
                <div class="rewards-daily-title">${title}</div>
                <div class="rewards-daily-meta">${meta}</div>
            </div>
            ${statusHtml}
        </div>
    `;
}

function formatAchievementDate(value) {
    if (!value) return '';
    const normalized = String(value).replace(' ', 'T');
    const date = new Date(normalized);
    if (Number.isNaN(date.getTime())) return '';

    try {
        return new Intl.DateTimeFormat('ru-RU', {
            day: 'numeric',
            month: 'short',
            year: 'numeric'
        }).format(date);
    } catch (err) {
        return '';
    }
}

function renderUnlockedRewards(achievements) {
    const unlocked = Array.isArray(achievements)
        ? achievements.filter(item => item && item.unlocked_at)
        : [];

    if (!unlocked.length) {
        return '<div class="rewards-overview-empty">Пока нет полученных наград. Они появятся здесь после выполнения условий.</div>';
    }

    return `
        <div class="rewards-achievement-list">
            ${unlocked.map(achievement => {
                const name = escapeProfileHtml(achievement.name || 'Награда');
                const description = escapeProfileHtml(achievement.description || '');
                const date = escapeProfileHtml(formatAchievementDate(achievement.unlocked_at));
                const iconHtml = renderAchievementIconHtml(achievement, 'bi-award-fill');

                return `
                    <div class="rewards-achievement-row">
                        <div class="rewards-achievement-icon" aria-hidden="true">${iconHtml}</div>
                        <div class="rewards-achievement-copy">
                            <div class="rewards-achievement-name">${name}</div>
                            ${description ? `<div class="rewards-achievement-desc">${description}</div>` : ''}
                            ${date ? `<div class="rewards-achievement-date">Получено ${date}</div>` : ''}
                        </div>
                    </div>
                `;
            }).join('')}
        </div>
    `;
}

function renderAchievementIconHtml(achievement, fallbackIcon = 'bi-trophy-fill') {
    const icon = String(achievement?.icon || '').trim();
    const iconType = String(achievement?.icon_type || '').trim().toLowerCase();
    const isBootstrapIcon = /^bi-[a-z0-9-]+$/i.test(icon);

    if ((iconType === 'bootstrap' || icon.startsWith('bi-')) && isBootstrapIcon) {
        return `<i class="bi ${escapeProfileHtml(icon)}" aria-hidden="true"></i>`;
    }

    return `<i class="bi ${escapeProfileHtml(fallbackIcon)}" aria-hidden="true"></i>`;
}

function getUnlockedRewards(achievements) {
    return Array.isArray(achievements)
        ? achievements.filter(item => item && item.unlocked_at)
        : [];
}

function sortAchievementsForRewards(achievements) {
    return (Array.isArray(achievements) ? achievements.slice() : []).sort((a, b) => {
        const sortA = Number(a?.sort_order);
        const sortB = Number(b?.sort_order);
        const safeA = Number.isFinite(sortA) ? sortA : 100;
        const safeB = Number.isFinite(sortB) ? sortB : 100;
        if (safeA !== safeB) return safeA - safeB;
        const idA = Number(a?.id);
        const idB = Number(b?.id);
        if (Number.isFinite(idA) && Number.isFinite(idB) && idA !== idB) return idA - idB;
        return String(a?.code || '').localeCompare(String(b?.code || ''), 'ru');
    });
}

function getAchievementCategoryLabel(category) {
    const labels = {
        game: 'Игры',
        social: 'Социальные',
        milestone: 'Прогресс'
    };
    return labels[String(category || '')] || 'Другое';
}

function getAchievementRarityLabel(rarity) {
    const labels = {
        common: 'Обычная',
        uncommon: 'Необычная',
        rare: 'Редкая'
    };
    return labels[String(rarity || '')] || 'Обычная';
}

async function ensureAllAchievementsLoaded(force = false) {
    if (!force && Array.isArray(cachedAllAchievements)) return cachedAllAchievements;
    if (typeof window.apiRequest !== 'function') {
        cachedAllAchievements = [];
        return cachedAllAchievements;
    }

    const res = await window.apiRequest({ action: 'get_achievements' });
    if (res.status !== 'ok' || !Array.isArray(res.achievements)) {
        throw new Error(res.message || 'Не удалось загрузить награды');
    }

    cachedAllAchievements = sortAchievementsForRewards(res.achievements);
    return cachedAllAchievements;
}

function renderRewardsAchievementPreview(achievements) {
    const unlocked = getUnlockedRewards(achievements);
    if (!unlocked.length) {
        return '<div class="rewards-overview-empty rewards-overview-empty-compact">Пока нет полученных наград</div>';
    }

    return `
        <div class="rewards-preview-tile-row" aria-label="Полученные награды">
            ${unlocked.slice(0, 4).map(achievement => {
                const label = escapeProfileHtml(achievement.name || 'Награда');
                const iconHtml = renderAchievementIconHtml(achievement, 'bi-trophy-fill');
                return `
                    <div class="rewards-preview-tile rewards-preview-tile-achievement" title="${label}" aria-label="${label}">
                        ${iconHtml}
                    </div>
                `;
            }).join('')}
            ${renderRewardsNavTile('achievements', 'Все награды')}
        </div>
    `;
}

function renderRewardsAchievementsOverview(stats) {
    const container = document.getElementById('detail-achievements-list');
    const summary = document.getElementById('detail-achievements-summary');
    if (!container) return;

    const achievements = Array.isArray(stats?.achievements) ? stats.achievements : [];
    if (summary) summary.textContent = String(getUnlockedRewards(achievements).length);
    container.innerHTML = renderRewardsAchievementPreview(achievements);
}

function renderRewardsFullDailyView() {
    const detail = document.getElementById('rewards-detail-view');
    if (!detail) return;

    const tasks = Array.isArray(cachedDailyTasks) ? cachedDailyTasks : [];
    detail.innerHTML = tasks.length
        ? `<div class="rewards-overview-daily-list">${tasks.map(renderRewardsDailyTaskRow).join('')}</div>`
        : '<div class="rewards-overview-empty">Сегодня заданий пока нет</div>';
}

function renderRewardsFullAchievementsView() {
    const detail = document.getElementById('rewards-detail-view');
    if (!detail) return;

    if (!Array.isArray(cachedAllAchievements)) {
        detail.innerHTML = '<div class="rewards-overview-empty">Загружаем награды...</div>';
        return;
    }

    const achievements = sortAchievementsForRewards(cachedAllAchievements || []);
    if (!achievements.length) {
        detail.innerHTML = '<div class="rewards-overview-empty">Награды скоро появятся</div>';
        return;
    }

    const unlocked = getUnlockedRewards(achievements);
    const filtered = rewardsAchievementFilter === 'all'
        ? achievements
        : achievements.filter(item => String(item?.category || '') === rewardsAchievementFilter);

    detail.innerHTML = `
        <div class="rewards-collection-shell">
            <div class="rewards-collection-summary">
                <span>Получено: ${unlocked.length}</span>
                <span>Всего доступно: ${achievements.length}</span>
            </div>
            ${renderRewardsAchievementFilters()}
            <div class="rewards-collection-scroll">
                ${filtered.length ? `
                    <div class="rewards-achievement-list">
                        ${filtered.map(renderRewardsAchievementRow).join('')}
                    </div>
                ` : '<div class="rewards-overview-empty rewards-collection-empty">В этой категории пока нет наград</div>'}
            </div>
        </div>
    `;
}

function renderRewardsAchievementFilters() {
    const filters = [
        ['all', 'Все'],
        ['game', 'Игры'],
        ['social', 'Социальные'],
        ['milestone', 'Прогресс']
    ];

    return `
        <div class="rewards-achievement-filters" aria-label="Фильтр наград">
            ${filters.map(([value, label]) => `
                <button type="button"
                    class="btn-unstyled rewards-achievement-filter ${rewardsAchievementFilter === value ? 'is-active' : ''}"
                    data-filter="${value}"
                    onclick="setRewardsAchievementFilter('${value}')">
                    ${label}
                </button>
            `).join('')}
        </div>
    `;
}

function renderRewardsAchievementRow(achievement) {
    const unlocked = !!achievement?.unlocked_at;
    const name = escapeProfileHtml(achievement?.name || 'Награда');
    const description = escapeProfileHtml(achievement?.description || '');
    const date = escapeProfileHtml(formatAchievementDate(achievement?.unlocked_at));
    const iconHtml = renderAchievementIconHtml(achievement, 'bi-award-fill');
    const rarity = escapeProfileHtml(getAchievementRarityLabel(achievement?.rarity));
    const category = escapeProfileHtml(getAchievementCategoryLabel(achievement?.category));

    return `
        <div class="rewards-achievement-row ${unlocked ? 'is-unlocked' : 'is-locked'}">
            <div class="rewards-achievement-icon" aria-hidden="true">${iconHtml}</div>
            <div class="rewards-achievement-copy">
                <div class="rewards-achievement-title-line">
                    <div class="rewards-achievement-name">${name}</div>
                    ${unlocked ? '' : '<i class="bi bi-lock-fill rewards-achievement-lock" aria-hidden="true"></i>'}
                </div>
                ${description ? `<div class="rewards-achievement-desc">${description}</div>` : ''}
                <div class="rewards-achievement-meta-line">
                    <span class="rewards-achievement-rarity">${rarity}</span>
                    <span>${category}</span>
                    ${unlocked && date ? `<span>Получено ${date}</span>` : '<span>Не получено</span>'}
                </div>
            </div>
        </div>
    `;
}

function setRewardsAchievementFilter(filter) {
    rewardsAchievementFilter = ['all', 'game', 'social', 'milestone'].includes(filter) ? filter : 'all';
    renderRewardsFullAchievementsView();
}

function resetRewardsView() {
    rewardsView = 'overview';
    rewardsAchievementFilter = 'all';
    renderRewardsCurrentView();
}

function closeRewardsModal() {
    resetRewardsView();
    if (typeof window.closeModal === 'function') {
        window.closeModal('modal-detailed-stats');
    }
}

function renderRewardsCurrentView() {
    const title = document.getElementById('rewards-modal-title');
    const back = document.getElementById('rewards-modal-back');
    const overview = document.getElementById('rewards-overview-view');
    const detail = document.getElementById('rewards-detail-view');
    if (!overview || !detail) return;

    const isOverview = rewardsView === 'overview';
    overview.style.display = isOverview ? '' : 'none';
    detail.style.display = isOverview ? 'none' : '';
    if (back) back.style.display = isOverview ? 'none' : 'inline-flex';

    if (rewardsView === 'daily') {
        if (title) title.textContent = 'Задания дня';
        renderRewardsFullDailyView();
    } else if (rewardsView === 'achievements') {
        if (title) title.textContent = 'Коллекция наград';
        renderRewardsFullAchievementsView();
    } else {
        if (title) title.textContent = 'Задания и награды';
        renderRewardsDailyOverview();
        renderRewardsAchievementsOverview(cachedUserStats || {});
    }
}

function setRewardsView(view) {
    rewardsView = ['daily', 'achievements'].includes(view) ? view : 'overview';
    if (rewardsView === 'overview') {
        rewardsAchievementFilter = 'all';
    }
    renderRewardsCurrentView();
    if (rewardsView === 'achievements') {
        ensureAllAchievementsLoaded()
            .then(() => {
                if (rewardsView === 'achievements') renderRewardsCurrentView();
            })
            .catch(err => {
                console.warn('Achievements Collection Error:', err);
                const detail = document.getElementById('rewards-detail-view');
                if (detail) detail.innerHTML = '<div class="rewards-overview-empty">Не удалось загрузить награды</div>';
            });
    }
}

async function openDetailedStatsModal(initialView = 'overview') {
    const targetView = ['daily', 'achievements'].includes(initialView) ? initialView : 'overview';
    rewardsView = targetView;
    if (!cachedUserStats) {
        if (window.showToast) window.showToast("Загрузка статистики...", "info");
        await loadMyProfileStats();
    }

    try {
        await fetchDailyTasks();
    } catch (err) {
        console.warn('Rewards Daily Tasks Error:', err);
    }

    if (!cachedUserStats) {
        if (window.showToast) window.showToast("Не удалось загрузить награды", "error");
        return;
    }

    if (window.triggerHaptic) window.triggerHaptic('impact', 'light');

    const s = cachedUserStats || {};
    const xp = s.total_points_earned || 0;

    const level = typeof window.calculateLevel === 'function' ? window.calculateLevel(xp) : 1;
    const prevThreshold = Math.pow(level - 1, 2) * 100;
    const nextThreshold = Math.pow(level, 2) * 100;
    const progressXP = xp - prevThreshold;
    const neededXP = nextThreshold - prevThreshold;
    const progressPct = Math.min(100, Math.max(0, (progressXP / neededXP) * 100));

    if (window.safeText) {
        window.safeText('detail-level-val', `${level} LVL`);
        window.safeText('detail-xp-range', `${xp} / ${nextThreshold} XP`);
    }

    const progBar = document.getElementById('detail-xp-progress');
    if (progBar) progBar.style.width = progressPct + '%';

    if (targetView === 'achievements') {
        setRewardsView('achievements');
    } else {
        renderRewardsCurrentView();
    }

    if (window.showModal) window.showModal('modal-detailed-stats');
}

async function fetchUserStats() {
    const res = await window.apiRequest({ action: 'get_stats' });
    if (res.status === 'ok') {
        if (window.safeText) {
            window.safeText('profile-stat-wins', res.stats.total_wins);
            window.safeText('profile-stat-games', res.stats.total_games_played);
            window.safeText('profile-stat-rating', res.stats.rating);
        }

        const container = document.getElementById('profile-achievements-container');
        if (container && typeof window.renderAchievements === 'function') {
            container.innerHTML = window.renderAchievements(res.stats.achievements);
        }
    }
}

let profileBackButtonHandler = null;

function setupProfileBackButton() {
    const tg = window.Telegram?.WebApp;
    if (!tg?.BackButton) return;
    if (profileBackButtonHandler && typeof tg.BackButton.offClick === 'function') {
        tg.BackButton.offClick(profileBackButtonHandler);
    }
    profileBackButtonHandler = () => {
        closeUserProfileModal();
    };
    if (typeof tg.BackButton.show === 'function') {
        tg.BackButton.show();
    }
    if (typeof tg.BackButton.onClick === 'function') {
        tg.BackButton.onClick(profileBackButtonHandler);
    }
}

function removeProfileBackButton() {
    const tg = window.Telegram?.WebApp;
    if (!tg?.BackButton) return;
    if (profileBackButtonHandler && typeof tg.BackButton.offClick === 'function') {
        tg.BackButton.offClick(profileBackButtonHandler);
    }
    profileBackButtonHandler = null;
}

let isClosingUserProfile = false;
function closeUserProfileModal() {
    if (isClosingUserProfile) return;
    isClosingUserProfile = true;
    try {
        removeProfileBackButton();

        const modal = document.getElementById('userProfileModal');
        if (modal) {
            if (window.bootstrap?.Modal) {
                const instance = window.bootstrap.Modal.getInstance(modal);
                if (instance) {
                    instance.hide();
                }
            }
            modal.classList.remove('active');
            modal.classList.remove('show');
            modal.style.display = 'none';
            modal.setAttribute('aria-hidden', 'true');
        }

        if (typeof window.syncModalOpenState === 'function') {
            window.syncModalOpenState();
        }

        if (typeof window.hasSuspendedHistoryDetails === 'function' && window.hasSuspendedHistoryDetails()) {
            if (typeof window.restoreHistoryDetailsFromProfile === 'function') {
                window.restoreHistoryDetailsFromProfile();
            }
        } else {
            const tg = window.Telegram?.WebApp;
            if (tg?.BackButton && typeof tg.BackButton.hide === 'function') {
                const currentScreen = document.querySelector('.screen.active')?.id;
                if (currentScreen === 'screen-main' || currentScreen === 'screen-lobby') {
                    tg.BackButton.hide();
                }
            }
        }
    } finally {
        setTimeout(() => {
            isClosingUserProfile = false;
        }, 50);
    }
}

async function openUserProfile(userId) {
    if (typeof window.suspendHistoryDetailsForProfile === 'function') {
        window.suspendHistoryDetailsForProfile();
    }
    setupProfileBackButton();

    if (window.showModal) window.showModal('userProfileModal');

    const modalBody = document.querySelector('.user-profile-modal-body');
    if (modalBody) modalBody.scrollTop = 0;

    const container = document.getElementById('public-profile-content');
    if (container) container.innerHTML = '<div class="spinner-border text-primary my-4"></div>';

    const res = await window.apiRequest({ action: 'get_public_profile', user_id: userId });

    if (res.status === 'ok') {
        const p = res.profile;
        const fs = res.friend_status;
        const xp = p.total_points_earned || 0;
        const level = typeof window.calculateLevel === 'function' ? window.calculateLevel(xp) : 1;

        const prevThreshold = Math.pow(level - 1, 2) * 100;
        const nextThreshold = Math.pow(level, 2) * 100;
        const progressXP = xp - prevThreshold;
        const neededXP = nextThreshold - prevThreshold;
        const progressPct = Math.max(0, Math.min(100, (progressXP / neededXP) * 100));

        let actionBtn = '';
        if (fs === 'none') {
            actionBtn = `<button id="friend-action-btn-${p.id}" class="btn btn-primary rounded-pill px-4 fw-bold shadow-sm" onclick="addFriend(${p.id}, event)"><i class="bi bi-person-plus me-2"></i>Добавить</button>`;
        } else if (fs === 'pending_out') {
            actionBtn = `
                <div class="d-flex justify-content-center align-items-center gap-2">
                    <button class="btn btn-secondary rounded-pill px-3" disabled><i class="bi bi-clock me-1"></i>Ожидание</button>
                    <button class="btn btn-outline-danger rounded-pill px-3 fw-bold" onclick="cancelFriendRequest(${p.id}, event)">Отменить</button>
                </div>
            `;
        } else if (fs === 'pending_in') {
            actionBtn = `
                <div class="d-flex justify-content-center gap-2">
                    <button class="btn btn-success rounded-pill px-4 fw-bold shadow-sm" onclick="acceptFriend(${p.id}, event)"><i class="bi bi-check2 me-1"></i>Принять</button>
                    <button class="btn btn-outline-danger rounded-pill px-3 fw-bold" onclick="rejectFriend(${p.id}, event)">Отклонить</button>
                </div>
            `;
        } else if (fs === 'accepted') {
            actionBtn = `
                <div class="d-flex justify-content-center align-items-center gap-2 flex-wrap">
                    <button class="btn btn-primary rounded-pill px-3 fw-bold shadow-sm" onclick="inviteFriendToPlay(${p.id}, event)">
                        <i class="bi bi-controller me-1"></i>Позвать играть
                    </button>
                    <button class="btn btn-link text-danger btn-sm text-decoration-none" onclick="removeFriend(${p.id}, event)">
                        <i class="bi bi-person-dash me-1"></i>Удалить друга
                    </button>
                </div>
            `;
        }

        const achievementsList = Array.isArray(res.achievements) ? res.achievements : [];
        const achievementsCount = achievementsList.length;

        if (container) {
            container.innerHTML = `
                <div class="user-profile-identity mb-3">
                    ${typeof window.renderAvatar === 'function' ? window.renderAvatar(p, 'xl') : ''}
                    <div class="user-profile-identity-info">
                        <div class="user-profile-name-row">
                            <div class="user-profile-name" title="${getSafeUserDisplayName(p)}">${getSafeUserDisplayName(p)}</div>
                            ${p.is_tester ? '<span class="user-profile-badge-tester" title="Тестировщик">★</span>' : ''}
                        </div>
                        <div class="user-profile-id-pill">ID: ${p.id}</div>
                    </div>
                </div>

                <div class="user-profile-level-card mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <div class="user-profile-level-badge">${level} LVL</div>
                        <div class="user-profile-xp-text">${xp} / ${nextThreshold} XP</div>
                    </div>
                    <div class="progress user-profile-progress">
                        <div class="progress-bar bg-primary" role="progressbar" style="width: ${progressPct}%;" aria-valuenow="${progressPct}" aria-valuemin="0" aria-valuemax="100"></div>
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <div class="user-profile-stat-box">
                            <div class="user-profile-stat-label">Игр</div>
                            <div class="user-profile-stat-value">${p.total_games_played || 0}</div>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="user-profile-stat-box">
                            <div class="user-profile-stat-label">Побед</div>
                            <div class="user-profile-stat-value text-success">${p.total_wins || 0}</div>
                        </div>
                    </div>
                </div>

                ${actionBtn ? `<div class="user-profile-actions mb-4">${actionBtn}</div>` : ''}

                ${renderUserProfileJointGames(res.joint_games, fs)}

                <div class="achievements-section text-start">
                    <div class="user-profile-achievements-header mb-2">
                        <h6 class="user-profile-achievements-title">Достижения</h6>
                        <span class="user-profile-achievements-count">${achievementsCount}</span>
                    </div>
                    ${typeof window.renderAchievements === 'function' ? window.renderAchievements(achievementsList) : ''}
                </div>
            `;
            if (modalBody) modalBody.scrollTop = 0;
        }
    } else {
        if (container) container.innerHTML = '<p class="text-danger py-4">Ошибка загрузки</p>';
    }
}

function renderUserProfileJointGames(jointGames, friendStatus) {
    if (friendStatus === 'self') return '';

    if (!jointGames || !jointGames.total_games || jointGames.total_games <= 0) {
        return `
            <div class="user-profile-joint-card is-empty mb-3">
                <div class="user-profile-joint-empty-text">
                    <i class="bi bi-controller opacity-50"></i>
                    <span>Вы ещё не играли вместе</span>
                </div>
            </div>
        `;
    }

    const total = Number(jointGames.total_games) || 0;
    const word = getRussianPlural(total, 'партия', 'партии', 'партий');
    const dateStr = formatJointDate(jointGames.last_played_at);
    const byType = Array.isArray(jointGames.games_by_type) ? jointGames.games_by_type : [];
    const chipsHtml = byType.map(g => {
        const gameConfig = Array.isArray(window.AVAILABLE_GAMES)
            ? window.AVAILABLE_GAMES.find(item => item.id === g.game_type)
            : null;
        const title = escapeProfileHtml(gameConfig?.name || g.game_type);
        const icon = gameConfig?.icon || '🎮';
        const cnt = Number(g.games_count) || 0;
        return `
            <span class="user-profile-joint-chip">
                <span class="me-1">${icon}</span>${title}<span class="user-profile-joint-chip-count">${cnt}</span>
            </span>
        `;
    }).join('');

    return `
        <div class="user-profile-joint-card mb-3">
            <div class="user-profile-joint-header">
                <div class="user-profile-joint-title">
                    <i class="bi bi-controller text-primary"></i>
                    <span>Совместные игры</span>
                </div>
                <span class="user-profile-joint-count">${total} ${word}</span>
            </div>
            <div class="user-profile-joint-meta">
                <span>Последняя игра: ${dateStr}</span>
            </div>
            ${chipsHtml ? `<div class="user-profile-joint-chips">${chipsHtml}</div>` : ''}
        </div>
    `;
}

function getRussianPlural(num, one, two, five) {
    const n = Math.abs(num) % 100;
    const n1 = n % 10;
    if (n > 10 && n < 20) return five;
    if (n1 > 1 && n1 < 5) return two;
    if (n1 === 1) return one;
    return five;
}

function formatJointDate(dateStr) {
    if (!dateStr) return 'недавно';
    try {
        const d = new Date(String(dateStr).replace(' ', 'T'));
        if (isNaN(d.getTime())) return String(dateStr);
        const currentYear = new Date().getFullYear();
        const options = { day: 'numeric', month: 'short' };
        if (d.getFullYear() !== currentYear) {
            options.year = 'numeric';
        }
        return d.toLocaleDateString('ru-RU', options);
    } catch {
        return String(dateStr);
    }
}

// === FRIENDS ===

async function openFriendsModal() {
    if (window.showModal) window.showModal('friendsModal');
    await loadFriends();
}

async function loadFriends() {
    const res = await window.apiRequest({ action: 'get_friends' });
    if (res.status === 'ok') {
        renderFriends(res.friends || [], res.requests || [], res.friends_activity_summary || null);
        if (res.company_streak) {
            renderProfileCompanyStreak(res.company_streak);
        }
    }
}

const invitedFriendIdsSession = new Set();
let lastFriendsActivitySummary = null;

function resolveFriendGameName(gameType) {
    const id = String(gameType || '').trim();
    if (!id || id === 'lobby') return 'Комната';
    if (Array.isArray(window.AVAILABLE_GAMES)) {
        const found = window.AVAILABLE_GAMES.find((g) => g && g.id === id);
        if (found && found.name) return String(found.name);
    }
    const fallbacks = {
        bunker: 'Бункер',
        spyfall: 'Шпион',
        spy: 'Шпион',
        partybattle: 'Party Battle',
        wordclash: 'Word Clash',
        wordclash_party: 'Word Clash',
        brainbattle: 'Brain Battle',
        durak: 'Дурак',
        blokus: 'Блокус',
        backgammon_game: 'Нарды',
        minesweeper_br: 'Сапёр BR',
        tictactoe: 'Крестики-нолики',
        tictactoe_ultimate: 'Мега Крестики-нолики',
    };
    return fallbacks[id] || id;
}

function formatFriendLastSeen(lastSeenAt) {
    if (!lastSeenAt) return '';
    const d = new Date(String(lastSeenAt).replace(' ', 'T'));
    if (Number.isNaN(d.getTime())) return '';
    const diffSec = Math.max(0, Math.floor((Date.now() - d.getTime()) / 1000));
    if (diffSec < 300) return 'в сети';
    const diffMin = Math.floor(diffSec / 60);
    if (diffMin < 60) return `${diffMin} мин назад`;
    const diffHours = Math.floor(diffMin / 60);
    if (diffHours < 24) return `${diffHours} ч назад`;
    const diffDays = Math.floor(diffHours / 24);
    if (diffDays === 1) return 'вчера';
    if (diffDays <= 7) return `${diffDays} дн. назад`;
    return '';
}

function formatNumberSpaced(value) {
    const n = Math.max(0, Math.round(Number(value) || 0));
    return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0');
}

function updateFriendBadges(count, activitySummary = null) {
    const pendingCount = Number(count) || 0;
    if (activitySummary && typeof activitySummary === 'object') {
        lastFriendsActivitySummary = activitySummary;
    }
    const summary = activitySummary || lastFriendsActivitySummary || {};
    const activeFriendsCount = Math.max(0, Number(summary.active_friends_count) || 0);

    ['friends-req-count', 'friends-req-badge', 'friends-count-badge'].forEach((id) => {
        const el = document.getElementById(id);
        if (el) {
            el.textContent = pendingCount;
            el.style.display = pendingCount > 0 ? 'inline-block' : 'none';
        }
    });

    const homeBadge = document.getElementById('home-friends-badge');
    const homeBtn = document.getElementById('home-friends-button');
    if (homeBadge) {
        if (pendingCount > 0) {
            homeBadge.textContent = String(pendingCount);
            homeBadge.classList.remove('is-online');
            homeBadge.classList.add('is-requests');
            homeBadge.style.display = 'inline-flex';
            if (homeBtn) homeBtn.setAttribute('aria-label', `Друзья (${pendingCount} заявок)`);
        } else if (activeFriendsCount > 0) {
            homeBadge.textContent = String(activeFriendsCount);
            homeBadge.classList.remove('is-requests');
            homeBadge.classList.add('is-online');
            homeBadge.style.display = 'inline-flex';
            if (homeBtn) homeBtn.setAttribute('aria-label', `Друзья (${activeFriendsCount} онлайн)`);
        } else {
            homeBadge.classList.remove('is-requests', 'is-online');
            homeBadge.style.display = 'none';
            if (homeBtn) homeBtn.setAttribute('aria-label', 'Друзья');
        }
    }
}

function renderInlineIncomingRequests(requests) {
    const wrap = document.getElementById('friends-inline-requests');
    if (!wrap) return;
    const list = Array.isArray(requests) ? requests : [];
    if (!list.length) {
        wrap.style.display = 'none';
        wrap.innerHTML = '';
        return;
    }

    const visible = list.slice(0, 3);
    const hasMore = list.length > visible.length;
    wrap.style.display = 'block';
    wrap.innerHTML = `
        <div class="friend-group-head">
            <span class="friend-group-title">Входящие заявки</span>
            <span class="friend-group-count">${list.length}</span>
        </div>
        <div class="friends-inline-requests-list">
            ${visible.map((req) => `
                <div class="friend-user-row friend-request-row" onclick="openUserProfile(${Number(req.id)})">
                    <div class="friend-avatar-wrap">${typeof window.renderAvatar === 'function' ? window.renderAvatar(req, 'md') : ''}</div>
                    <div class="friend-user-main">
                        <div class="friend-user-name">${getSafeUserDisplayName(req)}</div>
                        <div class="friend-user-meta">Хочет добавить вас</div>
                    </div>
                    <div class="friend-user-action d-flex align-items-center gap-2">
                        <button type="button" class="btn-unstyled friend-action-accept" onclick="acceptFriend(${Number(req.id)}, event)" aria-label="Принять заявку" title="Принять">
                            <i class="bi bi-check-lg" aria-hidden="true"></i>
                        </button>
                        <button type="button" class="btn-unstyled friend-action-danger" onclick="rejectFriend(${Number(req.id)}, event)" aria-label="Отклонить заявку" title="Отклонить">
                            <i class="bi bi-x-lg" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
            `).join('')}
        </div>
        ${hasMore ? `<button type="button" class="btn-unstyled friends-inline-more-btn mt-2" onclick="switchFriendsTab('requests')">Все заявки (${list.length}) →</button>` : ''}
    `;
}

function buildFriendRowElement(f) {
    const presence = String(f.presence || 'offline');
    const fid = Number(f.id) || 0;
    const xp = Math.max(0, Number(f.total_points_earned) || 0);
    const level = typeof window.calculateLevel === 'function'
        ? Math.max(1, window.calculateLevel(xp))
        : Math.max(1, Number(f.level) || 1);

    let avatarWrapClass = 'friend-avatar-wrap';
    let dotHtml = '';
    let metaHtml = '';
    let actionHtml = '';

    if (presence === 'in_room_waiting') {
        avatarWrapClass += ' is-in-room';
        dotHtml = '<span class="friend-presence-dot is-room" aria-hidden="true"></span>';
        const gameName = escapeProfileHtml(resolveFriendGameName(f.game_type));
        const pCount = Math.max(1, Number(f.players_count) || 1);
        metaHtml = `<span class="friend-meta-live">${gameName} · ${pCount} игр.</span>`;

        const roomCodeEsc = escapeProfileHtml(String(f.room_code || ''));
        const hasPassword = Boolean(f.has_password);
        const hasInvite = Boolean(f.has_active_invite && f.invite_token);
        const inviteTokenEsc = hasInvite ? escapeProfileHtml(String(f.invite_token || '')) : '';
        const needsPasswordPrompt = hasPassword && !hasInvite;
        const btnLabel = needsPasswordPrompt
            ? 'Войти <i class="bi bi-lock-fill ms-1" aria-hidden="true"></i>'
            : 'Войти';
        const ariaLabel = needsPasswordPrompt ? 'Войти в комнату по паролю' : 'Войти в комнату';

        actionHtml = `
            <button type="button" class="btn-unstyled friend-pill-btn friend-pill-btn-primary"
                onclick="joinFriendRoom('${roomCodeEsc}', ${needsPasswordPrompt ? 'true' : 'false'}, '${inviteTokenEsc}', event)"
                aria-label="${ariaLabel}">
                ${btnLabel}
            </button>
        `;
    } else if (presence === 'in_room_playing') {
        avatarWrapClass += ' is-playing';
        dotHtml = '<span class="friend-presence-dot is-playing" aria-hidden="true"></span>';
        const gameName = escapeProfileHtml(resolveFriendGameName(f.game_type));
        metaHtml = `${gameName} · идёт партия`;
        actionHtml = '';
    } else if (presence === 'online') {
        avatarWrapClass += ' is-online';
        dotHtml = '<span class="friend-presence-dot is-online" aria-hidden="true"></span>';
        metaHtml = `В сети · Уровень ${level}`;
        const alreadySent = invitedFriendIdsSession.has(fid);
        actionHtml = `
            <button type="button" class="btn-unstyled friend-pill-btn ${alreadySent ? 'friend-pill-btn-sent' : 'friend-pill-btn-secondary'}"
                ${alreadySent ? 'disabled' : ''}
                onclick="quickInviteFriend(${fid}, this, event)"
                aria-label="${alreadySent ? 'Приглашение отправлено' : 'Позвать играть'}">
                ${alreadySent ? 'Отправлено ✓' : 'Позвать'}
            </button>
        `;
    } else {
        const relSeen = formatFriendLastSeen(f.last_seen_at);
        metaHtml = relSeen
            ? `Уровень ${level} · ${escapeProfileHtml(relSeen)}`
            : `Уровень ${level} · ${formatNumberSpaced(xp)} XP`;
        const alreadySent = invitedFriendIdsSession.has(fid);
        actionHtml = `
            <button type="button" class="btn-unstyled friend-pill-btn ${alreadySent ? 'friend-pill-btn-sent' : 'friend-pill-btn-secondary'}"
                ${alreadySent ? 'disabled' : ''}
                onclick="quickInviteFriend(${fid}, this, event)"
                aria-label="${alreadySent ? 'Приглашение отправлено' : 'Позвать играть'}">
                ${alreadySent ? 'Отправлено ✓' : 'Позвать'}
            </button>
        `;
    }

    const div = document.createElement('div');
    div.className = `friend-user-row friend-row--${presence}`;
    div.onclick = () => openUserProfile(fid);
    div.innerHTML = `
        <div class="${avatarWrapClass}">
            <div class="friend-user-avatar">${typeof window.renderAvatar === 'function' ? window.renderAvatar(f, 'md') : ''}</div>
            ${dotHtml}
        </div>
        <div class="friend-user-main">
            <div class="friend-user-name">${getSafeUserDisplayName(f)}</div>
            <div class="friend-user-meta">${metaHtml}</div>
        </div>
        <div class="friend-user-action">
            ${actionHtml}
        </div>
    `;
    return div;
}

function renderFriends(friends, requests = [], activitySummary = null) {
    updateFriendBadges(requests.length, activitySummary);
    renderInlineIncomingRequests(requests);
    currentFriendsList = Array.isArray(friends) ? friends : [];
    window.currentFriendsList = currentFriendsList;
    renderFriendList(currentFriendsList);

    const reqContainer = document.getElementById('friends-req-container');
    if (reqContainer) {
        if (requests.length > 0) {
            reqContainer.innerHTML = '';
            requests.forEach(req => {
                const div = document.createElement('div');
                div.className = 'friend-user-row friend-request-row';
                div.onclick = () => openUserProfile(req.id);
                div.innerHTML = `
                    <div class="friend-avatar-wrap">${typeof window.renderAvatar === 'function' ? window.renderAvatar(req, 'md') : ''}</div>
                    <div class="friend-user-main">
                        <div class="friend-user-name">${getSafeUserDisplayName(req)}</div>
                        <div class="friend-user-meta">Хочет добавить вас</div>
                    </div>
                    <div class="friend-user-action d-flex align-items-center gap-2">
                         <button type="button" class="btn-unstyled friend-action-accept" onclick="acceptFriend(${req.id}, event)" aria-label="Принять" title="Принять"><i class="bi bi-check-lg"></i></button>
                         <button type="button" class="btn-unstyled friend-action-danger" onclick="rejectFriend(${req.id}, event)" aria-label="Отклонить" title="Отклонить"><i class="bi bi-x-lg"></i></button>
                    </div>
                `;
                reqContainer.appendChild(div);
            });
        } else {
            reqContainer.innerHTML = '<p class="text-center text-muted mt-4">Нет новых заявок</p>';
        }
    }
}

let currentFriendsList = [];
let friendsSearchDebounceTimer;
let friendAddSearchDebounceTimer;

function getFriendSearchableText(f) {
    const parts = [f.custom_name, f.first_name, f.username, getSafeUserDisplayName(f)].filter(Boolean);
    return parts.join(' ').toLowerCase();
}

function filterFriendListByQuery(query) {
    const normalized = query.trim().toLowerCase();
    if (!normalized) return currentFriendsList;
    return currentFriendsList.filter(f => getFriendSearchableText(f).includes(normalized));
}

function renderFriendList(friends, query = '') {
    const listContainer = document.getElementById('friends-list-container');
    if (!listContainer) return;
    listContainer.innerHTML = '';

    if (!currentFriendsList.length && !query) {
        listContainer.innerHTML = `
            <div class="friend-empty-state text-center py-4">
                <i class="bi bi-people h1 d-block mb-2 text-muted"></i>
                <div class="fw-bold mb-1">Пока нет друзей</div>
                <p class="text-muted small mb-3">Найдите знакомых по имени или Telegram username</p>
                <button type="button" class="btn btn-primary btn-sm rounded-pill px-4 fw-bold" style="min-height:44px;" onclick="switchFriendsTab('find')">
                    <i class="bi bi-search me-1"></i>Найти игроков
                </button>
            </div>
        `;
        return;
    }

    if (friends.length === 0) {
        const message = query ? 'Среди друзей никого не найдено' : 'У вас пока нет друзей.';
        listContainer.innerHTML = `<div class="friend-empty-state">${message}</div>`;
        return;
    }

    const inRoomFriends = friends.filter((f) => f.presence === 'in_room_waiting' || f.presence === 'in_room_playing');
    const onlineFriends = friends.filter((f) => f.presence === 'online');
    const offlineFriends = friends.filter((f) => !['in_room_waiting', 'in_room_playing', 'online'].includes(f.presence));

    const hasActiveGroups = inRoomFriends.length > 0 || onlineFriends.length > 0;
    const groups = [
        { key: 'in_room', title: 'Сейчас за столом', items: inRoomFriends },
        { key: 'online', title: 'В сети', items: onlineFriends },
        { key: 'all', title: hasActiveGroups ? 'Не в сети' : 'Все друзья', items: offlineFriends },
    ];

    groups.forEach((group) => {
        if (!group.items.length) return;
        const section = document.createElement('section');
        section.className = `friend-group-section friend-group--${group.key}`;

        const head = document.createElement('div');
        head.className = 'friend-group-head';
        head.innerHTML = `
            <span class="friend-group-title">${group.title}</span>
            <span class="friend-group-count">${group.items.length}</span>
        `;
        section.appendChild(head);

        const rowsWrap = document.createElement('div');
        rowsWrap.className = 'friend-group-rows';
        group.items.forEach((f) => {
            rowsWrap.appendChild(buildFriendRowElement(f));
        });
        section.appendChild(rowsWrap);
        listContainer.appendChild(section);
    });
}

async function joinFriendRoom(roomCode, requiresPassword, inviteToken, event) {
    if (event) {
        event.stopPropagation();
        event.preventDefault();
    }
    const cleanCode = String(roomCode || '').trim().toUpperCase();
    if (!cleanCode) return;

    if (requiresPassword && !inviteToken) {
        if (typeof window.openJoinModalForPassword === 'function') {
            window.openJoinModalForPassword(cleanCode);
        } else if (window.showAlert) {
            window.showAlert('Комната с паролем', `Введите код ${cleanCode} и пароль для входа`, 'info');
        }
        return;
    }

    if (typeof window.joinRoom === 'function') {
        await window.joinRoom(cleanCode, '', { inviteToken: inviteToken || '' });
    }
}

async function quickInviteFriend(friendId, btnEl, event) {
    if (event) {
        event.stopPropagation();
        event.preventDefault();
    }
    const friendKey = Number(friendId);
    if (!friendKey || friendInviteInFlight.has(friendKey)) return;

    const pool = Array.isArray(currentFriendsList) ? currentFriendsList : [];
    const friend = pool.find((f) => Number(f.id) === friendKey);
    const friendName = friend ? getSafeUserDisplayName(friend) : 'друга';

    const inWaitingRoom = Boolean(
        window.currentRoomId &&
        window.currentRoomCode &&
        (window.currentRoomStatus || 'waiting') === 'waiting'
    );

    if (inWaitingRoom) {
        if (btnEl) {
            btnEl.disabled = true;
            btnEl.textContent = '...';
        }
        const ok = await doSendFriendRoomInvite(window.currentRoomId, friendKey, friendName, { silentAlert: true });
        if (ok) {
            invitedFriendIdsSession.add(friendKey);
            if (btnEl) {
                btnEl.disabled = true;
                btnEl.classList.remove('friend-pill-btn-secondary', 'friend-pill-btn-ghost');
                btnEl.classList.add('friend-pill-btn-sent');
                btnEl.textContent = 'Отправлено ✓';
            }
            if (window.showToast) window.showToast(`Приглашение отправлено: ${friendName}`, 'success');
        } else if (btnEl) {
            btnEl.disabled = false;
            btnEl.textContent = 'Позвать';
        }
        return;
    }

    // No active waiting room: 1-tap create room and automatically invite this friend
    if (btnEl) {
        btnEl.disabled = true;
        btnEl.textContent = '...';
    }
    window.pendingInviteFriendContext = {
        friendId: friendKey,
        friendName: friendName,
        autoSend: true,
        roomCreated: false,
        createdAt: Date.now(),
    };

    if (typeof window.closeUserProfileModal === 'function') {
        window.closeUserProfileModal();
    }
    if (typeof window.quickCreateRoom === 'function') {
        const res = await window.quickCreateRoom();
        if (!res || res.status !== 'ok') {
            window.pendingInviteFriendContext = null;
            if (btnEl) {
                btnEl.disabled = false;
                btnEl.textContent = 'Позвать';
            }
        }
    } else {
        window.pendingInviteFriendContext = null;
        if (btnEl) {
            btnEl.disabled = false;
            btnEl.textContent = 'Позвать';
        }
    }
}

function debounceFilterFriends() {
    clearTimeout(friendsSearchDebounceTimer);
    friendsSearchDebounceTimer = setTimeout(filterFriendsAction, 250);
}

function filterFriendsAction() {
    const input = document.getElementById('friends-search-input');
    const query = input ? input.value.trim() : '';
    const filteredFriends = filterFriendListByQuery(query);
    renderFriendList(filteredFriends, query);
}

function toggleFriendAddSearch() {
    switchFriendsTab('find');
}

function debounceSearchUsersToAdd() {
    clearTimeout(friendAddSearchDebounceTimer);
    friendAddSearchDebounceTimer = setTimeout(searchUsersToAddAction, 250);
}

async function searchUsersToAddAction() {
    const input = document.getElementById('friend-add-search-input');
    const query = input ? input.value.trim() : '';
    const resultsArea = document.getElementById('friend-add-search-results');
    const emptyHint = document.getElementById('friend-add-empty-hint');
    const list = document.getElementById('friend-add-search-list');

    if (query.length < 2) {
        if (resultsArea) resultsArea.style.display = 'none';
        if (emptyHint) emptyHint.style.display = 'flex';
        return;
    }

    if (emptyHint) emptyHint.style.display = 'none';
    if (list) list.innerHTML = '<div class="spinner-border spinner-border-sm text-primary"></div>';
    if (resultsArea) resultsArea.style.display = 'block';

    const res = await window.apiRequest({ action: 'search_users', query: query });
    if (res.status === 'ok') {
        if (list) {
            list.innerHTML = '';
            if (!res.users || res.users.length === 0) {
                list.innerHTML = '<div class="friend-add-empty-state">Новых пользователей не найдено</div>';
                return;
            }
            res.users.forEach(u => {
                const div = document.createElement('div');
                div.className = 'friend-user-row friend-add-result-row';
                div.style.cursor = 'pointer';
                div.setAttribute('role', 'button');
                div.setAttribute('tabindex', '0');
                div.onclick = () => openUserProfile(u.id);
                div.onkeydown = (event) => {
                    if (event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();
                        openUserProfile(u.id);
                    }
                };
                div.innerHTML = `
                    <div class="friend-user-avatar">${typeof window.renderAvatar === 'function' ? window.renderAvatar(u, 'sm') : ''}</div>
                    <div class="friend-user-main">
                        <div class="friend-user-name">${getSafeUserDisplayName(u)}</div>
                        <div class="friend-user-meta">Нажмите для просмотра профиля</div>
                    </div>
                    <div class="friend-user-action">
                        <button id="friend-search-add-${u.id}" class="btn-unstyled friend-action-add" onclick="addFriend(${u.id}, event)" aria-label="Добавить друга" title="Добавить в друзья">
                            <i class="bi bi-person-plus"></i>
                        </button>
                    </div>
                 `;
                list.appendChild(div);
            });
        }
    }
}

const searchFriendsAction = searchUsersToAddAction;

async function addFriend(id, event) {
    if (event) {
        event.stopPropagation();
        event.preventDefault();
    }
    const res = await window.apiRequest({ action: 'add_friend', friend_id: id });
    if (res.status === 'ok') {
        if (window.showAlert) window.showAlert('Успех', 'Заявка отправлена!', 'success');
        const profileBtn = document.getElementById(`friend-action-btn-${id}`);
        if (profileBtn) {
            profileBtn.disabled = true;
            profileBtn.className = 'btn btn-outline-secondary rounded-pill px-4 text-muted';
            profileBtn.innerHTML = '✓ Заявка отправлена';
        }
        const searchBtn = document.getElementById(`friend-search-add-${id}`);
        if (searchBtn) {
            searchBtn.disabled = true;
            searchBtn.className = 'btn-unstyled friend-action-add opacity-50';
            searchBtn.innerHTML = '<i class="bi bi-check-lg"></i>';
            searchBtn.title = 'Заявка отправлена';
        }
        loadFriends();
        if (typeof loadFriendRequests === 'function') loadFriendRequests();
    } else {
        if (window.showAlert) window.showAlert('Внимание', res.message, 'warning');
    }
}

async function acceptFriend(id, event) {
    if (event) {
        event.stopPropagation();
        event.preventDefault();
    }
    if (typeof window.showConfirmation !== 'function') return;
    window.showConfirmation('Дружба', 'Принять заявку в друзья?', async () => {
        const res = await window.apiRequest({ action: 'accept_friend', friend_id: id });
        if (res.status === 'ok') {
            loadFriends();
            loadFriendsList();
            loadFriendRequests();
            if (window.showAlert) window.showAlert('Ура!', 'Теперь вы друзья! 🎉', 'success');
            const modalEl = document.getElementById('userProfileModal');
            if (modalEl && modalEl.classList.contains('show')) {
                openUserProfile(id);
            }
        } else {
            if (window.showAlert) window.showAlert('Ошибка', res.message, 'error');
        }
    }, { confirmText: 'Принять' });
}

async function rejectFriend(id, event) {
    if (event) {
        event.stopPropagation();
        event.preventDefault();
    }
    if (typeof window.showConfirmation !== 'function') return;
    window.showConfirmation('Заявка', 'Отклонить заявку в друзья?', async () => {
        const res = await window.apiRequest({ action: 'reject_friend', friend_id: id });
        if (res.status === 'ok') {
            loadFriends();
            loadFriendsList();
            loadFriendRequests();
            if (window.showAlert) window.showAlert('Готово', 'Заявка отклонена', 'info');
            const modalEl = document.getElementById('userProfileModal');
            if (modalEl && modalEl.classList.contains('show')) {
                openUserProfile(id);
            }
        } else {
            if (window.showAlert) window.showAlert('Ошибка', res.message, 'error');
        }
    }, { isDanger: true, confirmText: 'Отклонить' });
}

async function removeFriend(id, event) {
    if (event) {
        event.stopPropagation();
        event.preventDefault();
    }
    if (typeof window.showConfirmation !== 'function') return;
    window.showConfirmation('Удаление', 'Удалить пользователя из друзей?', async () => {
        const res = await window.apiRequest({ action: 'remove_friend', friend_id: id });
        if (res.status === 'ok') {
            loadFriends();
            loadFriendsList();
            if (window.showAlert) window.showAlert('Готово', 'Пользователь удален из друзей', 'success');
            const modalEl = document.getElementById('userProfileModal');
            if (modalEl && modalEl.classList.contains('show')) {
                openUserProfile(id);
            }
        } else {
            if (window.showAlert) window.showAlert('Ошибка', res.message, 'error');
        }
    }, { isDanger: true, confirmText: 'Удалить' });
}

// === LEADERBOARD ===

let leaderboardScope = 'friends';
let leaderboardPeriod = 'all';
let leaderboardReturnTarget = 'profile';
let leaderboardLoadSeq = 0;

function syncLeaderboardControls() {
    const btnFriends = document.getElementById('btn-lb-friends');
    const btnGlobal = document.getElementById('btn-lb-global');
    if (btnFriends) {
        const active = leaderboardScope === 'friends';
        btnFriends.classList.toggle('active', active);
        btnFriends.setAttribute('aria-selected', active ? 'true' : 'false');
    }
    if (btnGlobal) {
        const active = leaderboardScope === 'global';
        btnGlobal.classList.toggle('active', active);
        btnGlobal.setAttribute('aria-selected', active ? 'true' : 'false');
    }

    const btnWeek = document.getElementById('btn-lb-period-week');
    const btnAll = document.getElementById('btn-lb-period-all');
    if (btnWeek) {
        const active = leaderboardPeriod === 'week';
        btnWeek.classList.toggle('active', active);
        btnWeek.setAttribute('aria-pressed', active ? 'true' : 'false');
    }
    if (btnAll) {
        const active = leaderboardPeriod === 'all';
        btnAll.classList.toggle('active', active);
        btnAll.setAttribute('aria-pressed', active ? 'true' : 'false');
    }
}

function openLeaderboardScreen(scope = null, period = null) {
    const lbScreen = document.getElementById('screen-leaderboard');
    const alreadyOnLeaderboard = Boolean(lbScreen && lbScreen.classList.contains('active-screen'));
    const friendsScreen = document.getElementById('screen-friends');

    if (!alreadyOnLeaderboard) {
        leaderboardReturnTarget = (friendsScreen && friendsScreen.classList.contains('active-screen'))
            ? 'friends'
            : 'profile';
    }

    if (scope === 'global' || scope === 'friends') {
        leaderboardScope = scope;
    } else if (!alreadyOnLeaderboard) {
        leaderboardScope = 'friends';
    }
    if (period === 'week' || period === 'all') {
        leaderboardPeriod = period;
    }

    if (window.showScreen) window.showScreen('leaderboard');
    syncLeaderboardControls();
    return loadLeaderboardList(leaderboardScope, leaderboardPeriod);
}

function closeLeaderboardScreen() {
    if (leaderboardReturnTarget === 'friends') {
        if (window.showScreen) window.showScreen('friends');
        return;
    }
    if (window.showScreen) window.showScreen('lobby');
    if (window.switchTab) window.switchTab('profile');
}

function setLeaderboardScope(scope) {
    leaderboardScope = scope === 'global' ? 'global' : 'friends';
    syncLeaderboardControls();
    loadLeaderboardList(leaderboardScope, leaderboardPeriod);
}

function setLeaderboardPeriod(period) {
    leaderboardPeriod = period === 'week' ? 'week' : 'all';
    syncLeaderboardControls();
    loadLeaderboardList(leaderboardScope, leaderboardPeriod);
}

function renderLeaderboardRivalCard(res, scope) {
    const card = document.getElementById('leaderboard-rival-card');
    if (!card) return;

    if (scope !== 'friends') {
        card.style.display = 'none';
        card.innerHTML = '';
        return;
    }

    const friendsCount = Number(res.friends_count);
    const boardLen = Array.isArray(res.leaderboard) ? res.leaderboard.length : 0;
    const hasFriends = Number.isFinite(friendsCount) ? friendsCount > 0 : boardLen > 1;

    if (!hasFriends) {
        card.style.display = 'block';
        card.innerHTML = `
            <div class="lb-rival-empty">
                <div class="lb-rival-empty-copy">
                    <div class="lb-rival-title">Пока нет друзей в таблице</div>
                    <div class="lb-rival-sub">Добавьте друзей, чтобы сравнивать XP и победы</div>
                </div>
                <button type="button" class="btn-unstyled lb-rival-cta" onclick="openFriendsScreen('find')">
                    Найти друзей
                </button>
            </div>
        `;
        return;
    }

    const rival = res.next_rival || null;
    if (!rival) {
        card.style.display = 'none';
        card.innerHTML = '';
        return;
    }

    card.style.display = 'block';
    if (rival.is_leader) {
        const leadDelta = Math.max(0, Number(rival.lead_delta) || 0);
        const leadText = leadDelta > 0 ? `Отрыв +${formatNumberSpaced(leadDelta)} XP` : 'Наравне со 2 местом';
        card.innerHTML = `
            <div class="lb-rival-top">
                <span class="lb-rival-badge is-leader"><i class="bi bi-trophy-fill" aria-hidden="true"></i> 1 место среди друзей</span>
                <span class="lb-rival-delta">${leadText}</span>
            </div>
            <div class="lb-rival-progress" aria-hidden="true">
                <div class="lb-rival-progress-fill" style="width: 100%;"></div>
            </div>
        `;
        return;
    }

    const myRank = Math.max(2, Number(rival.my_rank) || 2);
    const rivalName = escapeProfileHtml(rival.name || 'друга');
    const xpDelta = Math.max(0, Number(rival.xp_delta) || 0);
    const pct = Math.min(100, Math.max(4, Number(rival.progress_pct) || 0));

    card.innerHTML = `
        <div class="lb-rival-top">
            <span class="lb-rival-rank">#${myRank} среди друзей</span>
            <span class="lb-rival-delta">${rivalName} впереди на ${formatNumberSpaced(xpDelta)} XP</span>
        </div>
        <div class="lb-rival-progress" aria-hidden="true">
            <div class="lb-rival-progress-fill" style="width: ${pct}%;"></div>
        </div>
    `;
}

function renderLeaderboardRankBadge(rank) {
    const num = Math.max(1, Number(rank) || 1);
    if (num === 1) return `<div class="lb-rank-badge rank-1" aria-label="1 место">1</div>`;
    if (num === 2) return `<div class="lb-rank-badge rank-2" aria-label="2 место">2</div>`;
    if (num === 3) return `<div class="lb-rank-badge rank-3" aria-label="3 место">3</div>`;
    return `<div class="lb-rank-badge rank-other" aria-label="${num} место">${num}</div>`;
}

function renderLeaderboardMyRankBar(entry, scope, period) {
    const dock = document.getElementById('leaderboard-my-rank-dock');
    const bar = document.getElementById('leaderboard-my-rank-bar');
    if (!bar) return;

    if (scope !== 'global' || !entry || (entry.in_top_list && Number(entry.rank) <= 10)) {
        if (dock) dock.style.display = 'none';
        bar.style.display = 'none';
        bar.innerHTML = '';
        return;
    }

    const rank = Math.max(1, Number(entry.rank) || 1);
    const xp = Math.max(0, Number(entry.xp ?? entry.total_points_earned) || 0);
    const totalXp = Math.max(0, Number(entry.total_points_earned ?? xp) || 0);
    const wins = Math.max(0, Number(entry.wins ?? entry.total_wins) || 0);
    const games = Math.max(0, Number(entry.games_played ?? entry.total_games_played) || 0);
    const level = typeof window.calculateLevel === 'function'
        ? Math.max(1, window.calculateLevel(totalXp))
        : Math.max(1, Number(entry.level) || 1);
    const winsLabel = `${wins} ${getRussianPlural(wins, 'победа', 'победы', 'побед')}`;
    const metaText = period === 'week'
        ? `${games} ${getRussianPlural(games, 'игра', 'игры', 'игр')} · ${winsLabel}`
        : `${winsLabel} · Ур. ${level}`;

    if (dock) dock.style.display = 'block';
    bar.style.display = 'grid';
    bar.innerHTML = `
        <span class="lb-rank-badge rank-me">#${rank}</span>
        <div class="lb-my-rank-avatar">${typeof window.renderAvatar === 'function' ? window.renderAvatar(entry, 'sm') : ''}</div>
        <div class="lb-my-rank-text">
            <div class="lb-my-rank-title">Ваше место</div>
            <div class="lb-my-rank-meta">${metaText}</div>
        </div>
        <div class="lb-xp-pill is-me">${formatNumberSpaced(xp)} XP</div>
    `;
}

async function loadLeaderboardList(type = leaderboardScope, period = leaderboardPeriod) {
    const scope = type === 'global' ? 'global' : 'friends';
    const activePeriod = period === 'week' ? 'week' : 'all';
    leaderboardScope = scope;
    leaderboardPeriod = activePeriod;
    syncLeaderboardControls();

    const container = document.getElementById('leaderboard-screen-container');
    const rivalCard = document.getElementById('leaderboard-rival-card');
    const myDock = document.getElementById('leaderboard-my-rank-dock');
    const myBar = document.getElementById('leaderboard-my-rank-bar');
    if (!container) return;

    const seq = ++leaderboardLoadSeq;
    container.innerHTML = '<div class="text-center py-5"><div class="spinner-border text-primary spinner-border-sm"></div></div>';
    if (myDock) myDock.style.display = 'none';
    if (myBar) myBar.style.display = 'none';

    const res = await window.apiRequest({
        action: 'get_leaderboard',
        scope: scope,
        type: scope,
        period: activePeriod,
    });
    if (seq !== leaderboardLoadSeq) return;

    if (res.status === 'ok') {
        const list = Array.isArray(res.leaderboard) ? res.leaderboard : [];
        renderLeaderboardRivalCard(res, scope);
        renderLeaderboardMyRankBar(res.current_user_entry || null, scope, activePeriod);

        container.innerHTML = '';
        if (list.length === 0) {
            const emptyText = activePeriod === 'week'
                ? 'За последние 7 дней ещё нет завершённых партий'
                : 'Список рейтинга пока пуст';
            container.innerHTML = `<div class="lb-empty-state">${emptyText}</div>`;
            return;
        }

        const myId = Number(window.globalUser?.id) || 0;
        list.forEach((u, index) => {
            const rank = Number(u.rank) || (index + 1);
            const uid = Number(u.user_id || u.id) || 0;
            const isMe = Boolean(u.is_current_user) || (myId > 0 && uid === myId);
            const xp = Math.max(0, Number(u.xp ?? u.total_points_earned) || 0);
            const totalXp = Math.max(0, Number(u.total_points_earned ?? xp) || 0);
            const wins = Math.max(0, Number(u.wins ?? u.total_wins) || 0);
            const games = Math.max(0, Number(u.games_played ?? u.total_games_played) || 0);
            const level = typeof window.calculateLevel === 'function'
                ? Math.max(1, window.calculateLevel(totalXp))
                : Math.max(1, Number(u.level) || 1);
            const winsText = `${wins} ${getRussianPlural(wins, 'победа', 'победы', 'побед')}`;
            const baseMeta = activePeriod === 'week'
                ? `${games} ${getRussianPlural(games, 'игра', 'игры', 'игр')} · ${winsText}`
                : `${winsText} · Ур. ${level}`;
            const metaHtml = isMe
                ? `<span class="lb-me-inline">Вы</span> · ${baseMeta}`
                : baseMeta;

            const div = document.createElement('div');
            div.className = `lb-card lb-row${isMe ? ' is-me' : ''}`;
            div.onclick = () => openUserProfile(uid);
            div.setAttribute('role', 'button');
            div.setAttribute('tabindex', '0');
            div.onkeydown = (ev) => {
                if (ev.key === 'Enter' || ev.key === ' ') {
                    ev.preventDefault();
                    openUserProfile(uid);
                }
            };

            div.innerHTML = `
                ${renderLeaderboardRankBadge(rank)}
                <div class="lb-row-avatar">${typeof window.renderAvatar === 'function' ? window.renderAvatar(u, 'md') : ''}</div>
                <div class="lb-info">
                    <div class="lb-name-line">
                        <span class="lb-name">${getSafeUserDisplayName(u)}</span>
                    </div>
                    <div class="lb-detail">${metaHtml}</div>
                </div>
                <div class="lb-xp-pill${isMe ? ' is-me' : ''}">${formatNumberSpaced(xp)} XP</div>
            `;
            container.appendChild(div);
        });
    } else {
        if (rivalCard) rivalCard.style.display = 'none';
        container.innerHTML = '<p class="text-center text-danger py-4">Ошибка загрузки рейтинга</p>';
    }
}

// === FRIENDS SCREEN (NEW UI) ===

let previousTabBeforeFriends = 'home';

function openFriendsScreen(initialTab = 'my') {
    previousTabBeforeFriends = window.currentTab || 'home';
    if (window.showScreen) window.showScreen('friends');
    switchFriendsTab(initialTab);
}

function closeFriendsScreen() {
    if (window.showScreen) window.showScreen('lobby');
    if (window.switchTab) window.switchTab(previousTabBeforeFriends || 'home');
}

async function loadFriendsList() {
    try {
        const container = document.getElementById('friends-list-container');
        if (!container) return;
        container.style.display = '';

        const res = await window.apiRequest({ action: 'get_friends' });
        if (res.status === 'ok') {
            container.innerHTML = '';
            const friends = res.friends || [];
            const requests = res.requests || [];
            const outgoing = res.outgoing_requests || [];
            currentFriendsList = friends;
            window.currentFriendsList = friends;
            currentOutgoingRequests = outgoing;

            renderInlineIncomingRequests(requests);
            renderFriendList(friends);
            if (res.company_streak) {
                renderProfileCompanyStreak(res.company_streak);
            }

            const inCount = requests.length;
            const outCount = outgoing.length;
            updateFriendBadges(inCount, res.friends_activity_summary || null);
            const subInBadge = document.getElementById('friends-sub-in-badge');
            if (subInBadge) {
                subInBadge.textContent = inCount;
                subInBadge.style.display = inCount > 0 ? 'inline-block' : 'none';
            }
            const subOutBadge = document.getElementById('friends-sub-out-badge');
            if (subOutBadge) {
                subOutBadge.textContent = outCount;
                subOutBadge.style.display = outCount > 0 ? 'inline-block' : 'none';
            }
        } else {
            container.innerHTML = '<p class="text-center text-danger">Ошибка: ' + (res.message || 'Unknown') + '</p>';
        }
    } catch (e) {
        console.error("Error loading friends:", e);
    }
}

let currentRequestsSubTab = 'incoming';
let currentOutgoingRequests = [];

function switchRequestsSubTab(subTab) {
    currentRequestsSubTab = subTab;
    const btnIn = document.getElementById('btn-req-sub-in');
    const btnOut = document.getElementById('btn-req-sub-out');
    const containerIn = document.getElementById('friends-req-incoming-container');
    const containerOut = document.getElementById('friends-req-outgoing-container');

    if (subTab === 'outgoing') {
        if (btnIn) {
            btnIn.classList.remove('active');
            btnIn.classList.add('text-muted');
        }
        if (btnOut) {
            btnOut.classList.add('active');
            btnOut.classList.remove('text-muted');
        }
        if (containerIn) containerIn.style.display = 'none';
        if (containerOut) containerOut.style.display = 'block';
    } else {
        if (btnIn) {
            btnIn.classList.add('active');
            btnIn.classList.remove('text-muted');
        }
        if (btnOut) {
            btnOut.classList.remove('active');
            btnOut.classList.add('text-muted');
        }
        if (containerIn) containerIn.style.display = 'block';
        if (containerOut) containerOut.style.display = 'none';
    }
}

function renderOutgoingRequestsList(outgoing) {
    const container = document.getElementById('friends-req-out-list');
    if (!container) return;
    container.innerHTML = '';

    if (!outgoing || outgoing.length === 0) {
        container.innerHTML = '<p class="text-center text-muted py-4 m-0">Нет отправленных заявок</p>';
        return;
    }

    outgoing.forEach(req => {
        const div = document.createElement('div');
        div.className = 'friend-user-row friend-request-row';
        div.onclick = () => openUserProfile(req.id);
        div.innerHTML = `
            <div class="friend-user-avatar">${typeof window.renderAvatar === 'function' ? window.renderAvatar(req, 'md') : ''}</div>
            <div class="friend-user-main">
                <div class="friend-user-name">${getSafeUserDisplayName(req)}</div>
                <div class="friend-user-meta text-muted"><i class="bi bi-clock me-1"></i>Ожидает ответа</div>
            </div>
            <div class="friend-user-action">
                <button class="btn btn-sm btn-outline-danger friend-cancel-req-btn" onclick="cancelFriendRequest(${req.id}, event)" aria-label="Отменить заявку" title="Отменить заявку">
                    Отменить
                </button>
            </div>
        `;
        container.appendChild(div);
    });
}

async function cancelFriendRequest(id, event) {
    if (event) {
        event.stopPropagation();
        event.preventDefault();
    }
    const doCancel = async () => {
        try {
            const res = await window.apiRequest({ action: 'cancel_friend_request', friend_id: id });
            if (res.status === 'ok') {
                if (window.showAlert) window.showAlert('Готово', 'Заявка отменена', 'info');
                else if (window.showToast) window.showToast('Заявка отменена', 'info');

                if (typeof loadFriendRequests === 'function') loadFriendRequests();
                if (typeof loadFriendsList === 'function') loadFriendsList();
                if (typeof loadFriends === 'function') loadFriends();

                const modalEl = document.getElementById('userProfileModal');
                if (modalEl && (modalEl.classList.contains('show') || modalEl.style.display === 'block')) {
                    openUserProfile(id);
                }
            } else {
                if (window.showAlert) window.showAlert('Ошибка', res.message || 'Не удалось отменить заявку', 'error');
            }
        } catch (err) {
            console.error('Cancel friend request error:', err);
            if (window.showAlert) window.showAlert('Ошибка', 'Не удалось отменить заявку', 'error');
        }
    };

    if (typeof window.showConfirmation === 'function') {
        window.showConfirmation('Отмена заявки', 'Отменить отправленную заявку в друзья?', doCancel, { isDanger: true, confirmText: 'Отменить' });
    } else {
        doCancel();
    }
}

const friendInviteInFlight = new Set();

async function doSendFriendRoomInvite(roomId, friendId, friendName, options = {}) {
    const friendKey = Number(friendId);
    if (!roomId || !friendKey) return false;
    if (friendInviteInFlight.has(friendKey)) return false;
    friendInviteInFlight.add(friendKey);

    try {
        const res = await window.apiRequest({
            action: 'invite_friends',
            room_id: roomId,
            friends: [friendKey]
        });
        if (res.status === 'ok') {
            invitedFriendIdsSession.add(friendKey);
            if (!options.silentAlert) {
                const successMsg = `Приглашение отправлено игроку ${friendName}!`;
                if (window.showToast) window.showToast(successMsg, 'success');
                else if (window.showAlert) window.showAlert('Приглашение отправлено', successMsg, 'success');
            }
            return true;
        } else {
            const errMsg = res.message || 'Не удалось отправить приглашение';
            if (window.showAlert) window.showAlert('Ошибка', errMsg, 'error');
            else if (window.showToast) window.showToast(errMsg, 'error');
            return false;
        }
    } catch (err) {
        console.error('Invite friend error:', err);
        if (window.showAlert) window.showAlert('Ошибка', 'Не удалось отправить приглашение', 'error');
        return false;
    } finally {
        friendInviteInFlight.delete(friendKey);
    }
}

async function inviteFriendToPlay(friendId, event) {
    if (event) {
        event.stopPropagation();
        event.preventDefault();
    }
    const friendKey = Number(friendId);
    if (!friendKey || friendInviteInFlight.has(friendKey)) return;

    let friendName = 'друга';
    const pool = (Array.isArray(currentFriendsList) && currentFriendsList.length > 0)
        ? currentFriendsList
        : (Array.isArray(window.currentFriendsList) ? window.currentFriendsList : []);
    const friend = pool.find(f => Number(f.id) === friendKey);
    if (friend) {
        friendName = getSafeUserDisplayName(friend);
    } else {
        const profileNameEl = document.querySelector('.user-profile-name');
        if (profileNameEl && profileNameEl.textContent.trim()) {
            friendName = profileNameEl.textContent.trim();
        }
    }

    const hasActiveRoom = Boolean(window.currentRoomId && window.currentRoomCode);

    if (hasActiveRoom) {
        const confirmTitle = 'Позвать в игру';
        const confirmMsg = `Позвать ${friendName} в текущую комнату #${window.currentRoomCode}?`;
        const doInvite = async () => {
            await doSendFriendRoomInvite(window.currentRoomId, friendKey, friendName);
        };

        if (typeof window.showConfirmation === 'function') {
            window.showConfirmation(confirmTitle, confirmMsg, doInvite, { confirmText: 'Позвать' });
        } else {
            doInvite();
        }
    } else {
        const promptTitle = 'Создать комнату';
        const promptMsg = `У вас нет активной комнаты. Создать новую комнату, чтобы позвать ${friendName}?`;
        const goToCreate = () => {
            window.pendingInviteFriendContext = {
                friendId: friendKey,
                friendName: friendName,
                roomCreated: false,
                createdAt: Date.now()
            };

            if (typeof window.closeUserProfileModal === 'function') {
                window.closeUserProfileModal();
            }
            if (typeof window.closeFriendsScreen === 'function') {
                window.closeFriendsScreen();
            }
            if (typeof window.switchTab === 'function') {
                window.switchTab('home');
            }
            if (typeof window.showScreen === 'function') {
                window.showScreen('lobby');
            }
            if (typeof window.quickCreateRoom === 'function') {
                window.quickCreateRoom();
            } else if (typeof window.showModal === 'function') {
                window.showModal('createModal');
            }
        };

        if (typeof window.showConfirmation === 'function') {
            window.showConfirmation(promptTitle, promptMsg, goToCreate, { confirmText: 'Создать' });
        } else {
            goToCreate();
        }
    }
}

function handlePendingFriendInviteOnRoomCreated() {
    const pending = window.pendingInviteFriendContext;
    if (!pending || !pending.friendId) return;

    // Mark as handled so modal dismissal cleanup won't drop it
    pending.roomCreated = true;
    window.pendingInviteFriendContext = null;

    const roomId = window.currentRoomId;
    const roomCode = window.currentRoomCode || roomId;
    const friendId = pending.friendId;
    const friendName = pending.friendName || 'друга';

    if (!roomId) return;

    if (pending.autoSend) {
        doSendFriendRoomInvite(roomId, friendId, friendName);
        return;
    }

    setTimeout(() => {
        const confirmMsg = `Комната #${roomCode} создана! Отправить приглашение игроку ${friendName}?`;
        if (typeof window.showConfirmation === 'function') {
            window.showConfirmation('Пригласить в игру', confirmMsg, async () => {
                await doSendFriendRoomInvite(roomId, friendId, friendName);
            }, { confirmText: 'Отправить' });
        } else {
            doSendFriendRoomInvite(roomId, friendId, friendName);
        }
    }, 450);
}

async function loadFriendRequests() {
    const inContainer = document.getElementById('friends-req-container');
    const outContainer = document.getElementById('friends-req-out-list');
    if (inContainer) inContainer.innerHTML = '<div class="text-center py-4"><div class="spinner-border text-primary spinner-border-sm"></div></div>';
    if (outContainer && (!currentOutgoingRequests || currentOutgoingRequests.length === 0)) {
        outContainer.innerHTML = '<div class="text-center py-4"><div class="spinner-border text-primary spinner-border-sm"></div></div>';
    }

    const res = await window.apiRequest({ action: 'get_friends' });
    if (res.status === 'ok') {
        const requests = res.requests || [];
        const outgoing = res.outgoing_requests || [];
        currentOutgoingRequests = outgoing;

        // Update badges
        updateFriendBadges(requests.length);
        const subInBadge = document.getElementById('friends-sub-in-badge');
        if (subInBadge) {
            subInBadge.textContent = requests.length;
            subInBadge.style.display = requests.length > 0 ? 'inline-block' : 'none';
        }
        const subOutBadge = document.getElementById('friends-sub-out-badge');
        if (subOutBadge) {
            subOutBadge.textContent = outgoing.length;
            subOutBadge.style.display = outgoing.length > 0 ? 'inline-block' : 'none';
        }

        // Render incoming
        if (inContainer) {
            inContainer.innerHTML = '';
            if (requests.length === 0) {
                inContainer.innerHTML = '<p class="text-center text-muted py-4 m-0">Нет новых заявок</p>';
            } else {
                requests.forEach(req => {
                    const div = document.createElement('div');
                    div.className = 'friend-user-row friend-request-row';
                    div.onclick = () => openUserProfile(req.id);
                    div.innerHTML = `
                        <div class="friend-user-avatar">${typeof window.renderAvatar === 'function' ? window.renderAvatar(req, 'md') : ''}</div>
                        <div class="friend-user-main">
                            <div class="friend-user-name">${getSafeUserDisplayName(req)}</div>
                            <div class="friend-user-meta">Хочет добавить вас</div>
                        </div>
                        <div class="friend-user-action d-flex align-items-center gap-2">
                            <button class="btn-unstyled friend-action-accept" onclick="acceptFriend(${req.id}, event)" aria-label="Принять заявку" title="Принять">
                                <i class="bi bi-check-lg"></i>
                            </button>
                            <button class="btn-unstyled friend-action-danger" onclick="rejectFriend(${req.id}, event)" aria-label="Отклонить заявку" title="Отклонить">
                                <i class="bi bi-x-lg"></i>
                            </button>
                        </div>
                    `;
                    inContainer.appendChild(div);
                });
            }
        }

        // Render outgoing
        renderOutgoingRequestsList(outgoing);
    } else {
        if (inContainer) inContainer.innerHTML = '<p class="text-center text-danger">Ошибка загрузки</p>';
        if (outContainer) outContainer.innerHTML = '<p class="text-center text-danger">Ошибка загрузки</p>';
    }
}



// === PROFILE & ACHIEVEMENTS ===

let lastUserUpdateHash = '';
let pendingAvatar = null; // {type: 'emoji', value: '😎', bg: '...'} or null
const COLOR_OPTIONS = [
    'linear-gradient(135deg, #FF9A9E 0%, #FECFEF 100%)',
    'linear-gradient(135deg, #a18cd1 0%, #fbc2eb 100%)',
    'linear-gradient(135deg, #84fab0 0%, #8fd3f4 100%)',
    'linear-gradient(135deg, #fccb90 0%, #d57eeb 100%)',
    'linear-gradient(135deg, #e0c3fc 0%, #8ec5fc 100%)',
    'linear-gradient(135deg, #43e97b 0%, #38f9d7 100%)',
    'linear-gradient(135deg, #fa709a 0%, #fee140 100%)',
    'linear-gradient(135deg, #667eea 0%, #764ba2 100%)'
];

let profileBadgeSettingInFlight = false;

function refreshRenderedProfileBadges(user) {
    const userId = String(user?.id ?? '');
    if (!userId) return;

    document.querySelectorAll('[data-avatar-user-id]').forEach((avatar) => {
        if (avatar.dataset.avatarUserId !== userId) return;
        avatar.querySelectorAll('[data-profile-badge-trigger]').forEach((badge) => badge.remove());
        if (window.renderProfileBadge) {
            const sizeClass = [...avatar.classList].find((name) => name.startsWith('avatar-with-badge--'));
            const size = sizeClass ? sizeClass.replace('avatar-with-badge--', '') : 'md';
            avatar.insertAdjacentHTML('beforeend', window.renderProfileBadge(user, size));
        }
    });
}

async function toggleProfileBadgeSetting(showBadge) {
    const toggle = document.getElementById('setting-showProfileBadge');
    if (profileBadgeSettingInFlight || !window.apiRequest) {
        if (toggle) toggle.checked = !showBadge;
        return;
    }

    profileBadgeSettingInFlight = true;
    if (toggle) toggle.disabled = true;

    try {
        const response = await window.apiRequest({
            action: 'update_settings',
            show_profile_badge: showBadge
        });
        if (response.status !== 'ok' || !response.user) throw new Error(response.message || 'Badge update failed');

        refreshRenderedProfileBadges(response.user);
        renderCurrentUser(response.user);
    } catch (error) {
        if (toggle) toggle.checked = !showBadge;
        console.error('Profile badge setting update failed:', error);
    } finally {
        profileBadgeSettingInFlight = false;
        if (toggle) toggle.disabled = false;
    }
}

function renderCurrentUser(user) {
    const userHash = JSON.stringify({
        id: user.id,
        name: user.custom_name || user.first_name,
        photo: user.photo_url,
        avatar: user.custom_avatar,
        profileBadge: user.profile_badge,
        hideProfileBadge: user.hide_profile_badge
    });

    const userChanged = userHash !== lastUserUpdateHash;
    lastUserUpdateHash = userHash;

    // Update Global State
    if (window.AuthManager) window.AuthManager.setGlobalUser(user);
    window.globalUser = user;
    window.isTesterUser = user?.is_tester === true
        || user?.is_tester === 1
        || user?.is_tester === '1';
    const badgeSettingsGroup = document.getElementById('profile-badge-settings-group');
    if (badgeSettingsGroup) badgeSettingsGroup.style.display = window.isTesterUser ? '' : 'none';
    const badgeToggle = document.getElementById('setting-showProfileBadge');
    if (badgeToggle) badgeToggle.checked = window.isTesterUser && !user.hide_profile_badge;
    if (window.ScrollQA && typeof window.ScrollQA.refreshAccess === 'function') {
        window.ScrollQA.refreshAccess(user);
    }
    if (typeof window.refreshWordclashDictionaryAccess === 'function') {
        window.refreshWordclashDictionaryAccess(user);
    }

    // Header Name
    if (window.safeText) window.safeText('user-name-display', user.custom_name || user.first_name);

    // Header Avatar (disable fullscreen click to preserve profile navigation)
    const headAv = document.getElementById('lobby-user-avatar');
    // Assuming renderAvatar is available globally (from display-avatars.js)
    if (headAv && window.renderAvatar) headAv.innerHTML = window.renderAvatar(user, 'sm', false, true);

    // === PROFILE TAB UPDATES ===
    if (window.safeText) window.safeText('profile-name-big', user.custom_name || user.first_name);

    // Avatar Big
    const bigAv = document.getElementById('profile-avatar-big');
    if (bigAv && window.renderAvatar) {
        bigAv.innerHTML = window.renderAvatar(user, 'xxl');
    }

    // Also update "My Stats" if needed
    if (userChanged || document.getElementById('profile-name-big')?.textContent === '...') {
        loadMyProfileStats();
    }
}

function renderAchievements(achievements) {
    if (!achievements || achievements.length === 0) {
        return '<div class="text-muted small w-100 py-4 text-center">Пока нет достижений 🕸️</div>';
    }

    return `
    <div class="achievement-list">
        ${achievements.map(a => `
                <div class="achievement-card">
                    <div class="achievement-icon-container">
                        ${renderAchievementIconHtml(a, 'bi-trophy-fill')}
                    </div>
                    <div class="achievement-info">
                        <div class="achievement-name">${a.name || 'Achievement'}</div>
                        <div class="achievement-desc">${a.description}</div>
                    </div>
                </div>
            `).join('')}
    </div>
    `;
}

function openProfileEditor() {
    const user = window.globalUser || { first_name: 'Guest' };

    // Set name
    const nameInput = document.getElementById('profile-name-input');
    if (nameInput) nameInput.value = user.custom_name || user.first_name;

    // Show Edit Screen
    if (window.showScreen) window.showScreen('profile-edit');

    // Render Color Grid
    const colorGrid = document.getElementById('color-grid');
    if (colorGrid) {
        colorGrid.innerHTML = '';
        COLOR_OPTIONS.forEach(bg => {
            const el = document.createElement('div');
            el.className = 'color-option';
            el.style.background = bg;
            el.onclick = () => {
                // selectColor Logic inline or helper? Inline for now
                if (!pendingEmoji) pendingEmoji = { type: 'emoji', value: '😎', bg: bg };
                else pendingEmoji.bg = bg;
                updatePreview();
            };
            colorGrid.appendChild(el);
        });
    }

    // Render Emoji Picker
    renderEmojiPicker();

    // Reset pending
    const userConfig = user.custom_avatar ? JSON.parse(user.custom_avatar) : null;

    // Split into separated states to preserve user input when switching tabs
    if (userConfig && userConfig.type === 'image') {
        pendingImage = userConfig;
        pendingEmoji = { type: 'emoji', value: '😎', bg: COLOR_OPTIONS[0] };
        activeAvatarTab = 'photo';
    } else if (userConfig && userConfig.type === 'emoji') {
        pendingImage = null;
        pendingEmoji = userConfig;
        activeAvatarTab = 'emoji';
    } else {
        // No avatar/default
        pendingImage = null;
        pendingEmoji = { type: 'emoji', value: '😎', bg: COLOR_OPTIONS[0] };
        activeAvatarTab = 'emoji';
    }

    switchAvatarTab(activeAvatarTab);
    updatePreview();
}

let activeAvatarTab = 'emoji';
let pendingEmoji = null;
let pendingImage = null;

const POPULAR_EMOJIS = [
    '😎', '🤩', '🥳', '🤯', '🥶', '🤠', '👻', '💀', '👽', '🤖',
    '👾', '🎃', '😺', '🙈', '🙉', '🙊', '🐶', '🐺', '🦊', '🦁',
    '🐯', '🦄', '🐲', '🐹', '🐰', '🐻', '🐼', '🐨', '🐸', '🐙',
    '🔥', '✨', '⚡', '🌈', '💎', '👑', '🏆', '🎮', '🎨', '🚀'
];

function renderEmojiPicker() {
    const container = document.getElementById('emoji-picker-container');
    if (!container) return;

    container.innerHTML = '';
    POPULAR_EMOJIS.forEach(emoji => {
        const el = document.createElement('div');
        el.className = 'emoji-option';
        el.innerText = emoji;
        el.style.fontSize = '24px';
        el.style.cursor = 'pointer';
        el.style.textAlign = 'center';
        el.style.padding = '5px';
        el.style.borderRadius = '8px';
        el.style.transition = 'background 0.2s';

        el.onclick = () => selectEmoji(emoji, el);

        // Highlight if selected
        if (pendingEmoji && pendingEmoji.value === emoji) {
            el.classList.add('selected');
            el.style.background = 'var(--divider, #eee)';
        }

        container.appendChild(el);
    });
}

function switchAvatarTab(tab) {
    activeAvatarTab = tab;

    // UI Updates
    document.querySelectorAll('.avatar-tab-pane').forEach(el => el.style.display = 'none');

    const pane = document.querySelector(`#tab-pane-${tab}`);
    if (pane) pane.style.display = 'block';

    document.querySelectorAll('[id^="tab-btn-"]').forEach(el => {
        el.classList.remove('active', 'bg-white', 'shadow-sm', 'text-primary');
        el.classList.add('text-muted');
    });

    const btn = document.getElementById(`tab-btn-${tab}`);
    if (btn) {
        btn.classList.add('active');
        btn.classList.remove('text-muted');
    }

    updatePreview();
}

function updatePreview() {
    const preview = document.getElementById('avatar-preview-area');
    if (!preview) return;

    let configToShow = null;

    if (activeAvatarTab === 'emoji') {
        configToShow = pendingEmoji;
    } else if (activeAvatarTab === 'photo' || activeAvatarTab === 'draw') {
        configToShow = pendingImage;
    } else if (activeAvatarTab === 'ai') {
        configToShow = pendingImage; // AI result stored here after applyAIResult()
    }

    if (configToShow && configToShow.type === 'image') {
        preview.innerHTML = `<img src="${configToShow.src}" style="width: 100%; height: 100%; object-fit: cover;">`;
    }
    else if (configToShow && configToShow.type === 'emoji') {
        preview.innerHTML = `<div style="width:100%; height:100%; background: ${configToShow.bg}; display:flex; align-items:center; justify-content:center; font-size: 40px;">${configToShow.value}</div>`;
    }
    else {
        // Fallback for empty state based on tab
        if ((activeAvatarTab === 'photo' || activeAvatarTab === 'draw') && !pendingImage) {
            preview.innerHTML = `<div class="d-flex align-items-center justify-content-center w-100 h-100 bg-light text-muted"><i class="bi bi-image fs-1 opacity-25"></i></div>`;
        } else if (activeAvatarTab === 'emoji' && !pendingEmoji) {
            preview.innerHTML = `<div style="width:100%; height:100%; background: #ddd; display:flex; align-items:center; justify-content:center; font-size: 40px;">😎</div>`;
        } else {
            preview.innerHTML = `<div class="d-flex align-items-center justify-content-center w-100 h-100 bg-light text-muted"><i class="bi bi-person fs-1 opacity-25"></i></div>`;
        }
    }
}

function handleAvatarUpload(event) {
    const file = event.target.files[0];
    if (!file) return;

    // Resize image (simplified for brevity, assume similar logic to app.js)
    const reader = new FileReader();
    reader.onload = (e) => {
        const img = new Image();
        img.onload = () => {
            const canvas = document.createElement('canvas');
            const MAX_SIZE = 300;
            let width = img.width;
            let height = img.height;

            if (width > height) {
                if (width > MAX_SIZE) {
                    height *= MAX_SIZE / width;
                    width = MAX_SIZE;
                }
            } else {
                if (height > MAX_SIZE) {
                    width *= MAX_SIZE / height;
                    height = MAX_SIZE;
                }
            }
            canvas.width = width;
            canvas.height = height;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(img, 0, 0, width, height);

            canvas.toBlob((blob) => {
                const url = URL.createObjectURL(blob);
                pendingImage = {
                    type: 'image',
                    src: url,
                    blob: blob // keep blob for upload
                };
                // Auto switch to photo tab if uploaded
                switchAvatarTab('photo');
            }, 'image/jpeg', 0.85);
        };
        img.src = e.target.result;
    };
    reader.readAsDataURL(file);
}

// Avatar Editor Integration

window.avatarEditor = null;

function openAvatarEditorWrapper() {
    // Assuming window.openAvatarEditor is defined in app.js or we move it here?
    // We should move logic here.
    const overlay = document.getElementById('avatar-editor-overlay');
    if (!overlay) return;
    overlay.style.display = 'flex';

    // Check if script loaded
    if (typeof AvatarEditor === 'undefined') {
        if (window.showAlert) window.showAlert('Ошибка', 'Модуль редактора не загружен', 'error');
        return;
    }

    if (!window.avatarEditor) {
        window.avatarEditor = new AvatarEditor('avatar-canvas', 'avatar-canvas-container');
    } else {
        window.avatarEditor.resize();
    }
    document.body.style.overflow = 'hidden';
}

// NOTE: We'll stick to 'openAvatarEditor' global name if possible or update HTML.
// Currently app.js has window.openAvatarEditor. 
// We will assign window.openAvatarEditor = openAvatarEditorWrapper; in exports.

async function saveDrawnAvatar() {
    if (!window.avatarEditor) return;
    try {
        const blob = await window.avatarEditor.getBlob();
        const url = URL.createObjectURL(blob);
        pendingImage = {
            type: 'image',
            src: url,
            blob: blob
        };
        // For better UX during split tabs, we can just update preview.
        // The user stays on 'draw' tab but sees the result in the top preview.
        updatePreview();

        // Close editor
        const overlay = document.getElementById('avatar-editor-overlay');
        if (overlay) overlay.style.display = 'none';
        document.body.style.overflow = '';

        if (window.showToast) window.showToast('Аватар обновлен. Нажмите "Сохранить"!', 'success');
    } catch (e) {
        console.error("Avatar Save Error", e);
    }
}

// Stores AI-generated image result into pendingImage and updates the preview.
// Called from profile-edit.php after a successful API response.
// Does NOT open the canvas editor — keeps activeAvatarTab === 'ai' intact.
function applyAIResult(dataUrl) {
    pendingImage = { type: 'image', src: dataUrl };
    updatePreview();
    if (window.showToast) window.showToast('Готово! Нажмите «Сохранить»', 'success');
}

// ... (previous code)

function closeProfileEditor() {
    if (window.showScreen) window.showScreen('lobby');
    if (window.switchTab) window.switchTab('profile');
}

function selectEmoji(emoji, el) {
    document.querySelectorAll('.emoji-option').forEach(e => e.classList.remove('selected'));
    el.classList.add('selected');

    // Always update pendingEmoji
    if (!pendingEmoji) pendingEmoji = { type: 'emoji', value: emoji, bg: COLOR_OPTIONS[0] };
    else pendingEmoji.value = emoji;

    // Note: If user click emoji while in 'photo' tab, should we switch? Maybe not.
    // But preview will only update if on emoji tab.
    updatePreview();
}

function selectColor(bg, el) {
    document.querySelectorAll('.color-option').forEach(e => e.classList.remove('selected'));
    el.classList.add('selected');

    if (!pendingEmoji) pendingEmoji = { type: 'emoji', value: '😎', bg: bg };
    else pendingEmoji.bg = bg;

    updatePreview();
}

async function saveProfile() {
    const nameInput = document.getElementById('profile-name-input');
    const name = nameInput.value;

    const formData = new FormData();
    formData.append('action', 'update_profile');
    // Assuming authToken is global or accessible via AuthManager
    const token = window.AuthManager ? window.AuthManager.getAuthToken() : (window.authToken || localStorage.getItem('pg_token'));
    formData.append('token', token);
    formData.append('name', name);

    let avatarToSave = null;
    if (activeAvatarTab === 'emoji') {
        avatarToSave = pendingEmoji;
        // Fix: Ensure we fallback to defaults if null but user was on this tab?
        // Actually pendingEmoji is initialized in open.
    } else if (activeAvatarTab === 'photo' || activeAvatarTab === 'draw') {
        avatarToSave = pendingImage;
    } else if (activeAvatarTab === 'ai') {
        avatarToSave = pendingImage; // AI result stored here after applyAIResult()
    }

    if (avatarToSave) {
        // If it's an image with a blob, send as file
        if (avatarToSave.type === 'image' && avatarToSave.blob) {
            formData.append('avatar_image', avatarToSave.blob, 'avatar.jpg');
            // We send a config placeholder, the server will replace src with base64
            formData.append('avatar_config', JSON.stringify({ type: 'image', src: 'placeholder' }));
        } else {
            formData.append('avatar_config', JSON.stringify(avatarToSave));
        }
    } else {
        // No avatar selected for this tab?
        // Maybe user wants to clear it? Or just keep old?
        // Logic: if tab is active but empty, we might not send update?
        // Or send null? Let's check logic.
        // If photo tab active but no photo -> Don't update avatar?
    }

    if (window.apiRequest) {
        await window.apiRequest(formData);
        location.reload();
    }
}

// === FRIENDS TAB SWITCHING ===
function switchFriendsTab(tabName) {
    // 1. Remove active class from buttons
    document.querySelectorAll('#screen-friends .nav-link').forEach(el => el.classList.remove('active'));

    // 2. Hide all panes
    document.querySelectorAll('.friends-tab-pane').forEach(el => el.style.display = 'none');

    // 3. Activate selected
    if (tabName === 'my') {
        const btn = document.getElementById('btn-friends-my');
        if (btn) btn.classList.add('active');
        const tab = document.getElementById('tab-friends-my');
        if (tab) tab.style.display = 'block';
        if (window.loadFriendsList) window.loadFriendsList();
    } else if (tabName === 'find') {
        const btn = document.getElementById('btn-friends-find');
        if (btn) btn.classList.add('active');
        const tab = document.getElementById('tab-friends-find');
        if (tab) tab.style.display = 'block';
    } else {
        const btn = document.getElementById('btn-friends-requests');
        if (btn) btn.classList.add('active');
        const tab = document.getElementById('tab-friends-requests');
        if (tab) tab.style.display = 'block';
        switchRequestsSubTab(currentRequestsSubTab || 'incoming');
        if (window.loadFriendRequests) window.loadFriendRequests();
    }
}

function refreshFriendBadges() {
    if (!window.globalUser || typeof window.apiRequest !== 'function') return;
    window.apiRequest({ action: 'get_friends' }).then(res => {
        if (res && res.status === 'ok') {
            updateFriendBadges(
                res.requests ? res.requests.length : 0,
                res.friends_activity_summary || null
            );
            if (res.company_streak) {
                renderProfileCompanyStreak(res.company_streak);
            }
        }
    }).catch(() => {});
}

// === EXPORTS ===
window.SocialManager = {
    loadMyProfileStats,
    openDetailedStatsModal,
    fetchUserStats,
    openUserProfile,
    closeUserProfileModal,
    openFriendsModal,
    loadFriends,
    searchFriendsAction,
    addFriend,
    acceptFriend,
    rejectFriend,
    removeFriend,
    openLeaderboardScreen,
    closeLeaderboardScreen,
    setLeaderboardScope,
    setLeaderboardPeriod,
    loadLeaderboardList,
    openFriendsScreen,
    closeFriendsScreen,
    loadFriendsList,
    loadFriendRequests,
    switchRequestsSubTab,
    cancelFriendRequest,
    inviteFriendToPlay,
    quickInviteFriend,
    joinFriendRoom,
    handlePendingFriendInviteOnRoomCreated,
    updateFriendBadges,
    refreshFriendBadges,
    renderProfileCompanyStreak,
    getCachedUserStats: () => cachedUserStats,
    loadProfileDailyTasks,
    toggleProfileDailyTasks,
    showAllProfileDailyTasks,
    collapseProfileDailyTasks,
    claimProfileDailyTask,
    openDailyTasksModal,
    claimDailyTaskReward,
    setRewardsView,
    setRewardsAchievementFilter,
    resetRewardsView,
    closeRewardsModal,

    // NEW PROFILE LOGIC
    renderCurrentUser,
    openProfileEditor,
    handleAvatarUpload,
    saveDrawnAvatar,
    applyAIResult,
    renderAchievements,

    // MISSING LOGIC ADDED
    closeProfileEditor,
    selectEmoji,
    selectColor,
    saveProfile,
    switchAvatarTab,
    switchFriendsTab,
    toggleProfileBadgeSetting
};

// Global aliases
window.loadMyProfileStats = loadMyProfileStats;
window.loadProfileDailyTasks = loadProfileDailyTasks;
window.toggleProfileDailyTasks = toggleProfileDailyTasks;
window.showAllProfileDailyTasks = showAllProfileDailyTasks;
window.collapseProfileDailyTasks = collapseProfileDailyTasks;
window.claimProfileDailyTask = claimProfileDailyTask;
window.openDailyTasksModal = openDailyTasksModal;
window.claimDailyTaskReward = claimDailyTaskReward;
window.setRewardsView = setRewardsView;
window.setRewardsAchievementFilter = setRewardsAchievementFilter;
window.resetRewardsView = resetRewardsView;
window.closeRewardsModal = closeRewardsModal;
window.openDetailedStatsModal = openDetailedStatsModal;
window.fetchUserStats = fetchUserStats;
window.openUserProfile = openUserProfile;
window.openFriendsModal = openFriendsModal;
window.loadFriends = loadFriends;
window.searchFriendsAction = searchFriendsAction;
window.addFriend = addFriend;
window.acceptFriend = acceptFriend;
window.rejectFriend = rejectFriend;
window.removeFriend = removeFriend;
window.openLeaderboardScreen = openLeaderboardScreen;
window.closeLeaderboardScreen = closeLeaderboardScreen;
window.setLeaderboardScope = setLeaderboardScope;
window.setLeaderboardPeriod = setLeaderboardPeriod;
window.loadLeaderboardList = loadLeaderboardList;
window.loadLeaderboard = loadLeaderboardList; // compat alias
window.openFriendsScreen = openFriendsScreen;
window.closeFriendsScreen = closeFriendsScreen;
window.loadFriendsList = loadFriendsList;
window.loadFriendRequests = loadFriendRequests;
window.switchRequestsSubTab = switchRequestsSubTab;
window.cancelFriendRequest = cancelFriendRequest;
window.inviteFriendToPlay = inviteFriendToPlay;
window.quickInviteFriend = quickInviteFriend;
window.joinFriendRoom = joinFriendRoom;
window.handlePendingFriendInviteOnRoomCreated = handlePendingFriendInviteOnRoomCreated;
window.switchFriendsTab = switchFriendsTab;
window.updateFriendBadges = updateFriendBadges;
window.refreshFriendBadges = refreshFriendBadges;
window.renderProfileCompanyStreak = renderProfileCompanyStreak;
window.toggleProfileBadgeSetting = toggleProfileBadgeSetting;
window.getSafeUserDisplayName = getSafeUserDisplayName;

window.addEventListener('tabChanged', (event) => {
    if (event.detail && (event.detail.tabId === 'profile' || event.detail.tabId === 'home')) {
        refreshFriendBadges();
        if (event.detail.tabId === 'profile') {
            loadMyProfileStats();
        }
    }
});

// Profile Aliases
window.updateUserInfo = renderCurrentUser; // Alias for compat
window.openProfileEditor = openProfileEditor;
window.handleAvatarUpload = handleAvatarUpload;
window.saveDrawnAvatar = saveDrawnAvatar;
window.applyAIResult = applyAIResult;
window.renderAchievements = renderAchievements;
window.saveProfile = saveProfile;
window.closeProfileEditor = closeProfileEditor;
window.closeUserProfileModal = closeUserProfileModal;
window.selectEmoji = selectEmoji;
window.selectColor = selectColor;

// Close user profile modal on backdrop click
document.addEventListener('click', (e) => {
    if (e.target && e.target.id === 'userProfileModal') {
        closeUserProfileModal();
    }
});

const userProfileModalEl = document.getElementById('userProfileModal');
if (userProfileModalEl) {
    userProfileModalEl.addEventListener('hidden.bs.modal', () => {
        closeUserProfileModal();
    });
}
