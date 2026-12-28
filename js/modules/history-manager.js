/**
 * History Manager Module
 * Owns the bottom-nav History screen: list rendering, result sheet and replay entrypoint.
 */

const HISTORY_GAME_NAMES = {
    bunker: 'Бункер',
    blokus: 'Блокус',
    brainbattle: 'Мозговая Битва',
    alias: 'Алиас',
    tictactoe: 'Крестики-Нолики',
    partybattle: 'Party Battle',
    tictactoe_ultimate: 'Крестики-нолики Ultimate',
    wordclash: 'Битва Слов',
    spyfall: 'Шпион',
    minesweeper_br: 'Сапёр Battle Royale',
    durak: 'Дурак',
    backgammon_game: 'Длинные Нарды',
    backgammon: 'Длинные Нарды'
};

const HISTORY_GAME_ICONS = {
    bunker: 'bi-shield-shaded text-danger',
    blokus: 'bi-grid-3x3-gap-fill text-primary',
    brainbattle: 'bi-lightning-charge-fill text-warning',
    alias: 'bi-chat-dots-fill text-success',
    tictactoe: 'bi-x-lg text-info',
    partybattle: 'bi-controller text-primary',
    tictactoe_ultimate: 'bi-grid-3x3-gap-fill text-primary',
    wordclash: 'bi-fonts text-success',
    spyfall: 'bi-incognito text-danger',
    minesweeper_br: 'bi-patch-exclamation-fill text-secondary',
    durak: 'bi-suit-spade-fill text-primary',
    backgammon_game: 'bi-dice-5-fill text-warning',
    backgammon: 'bi-dice-5-fill text-warning'
};

function formatPlayersCount(count) {
    const num = Number(count);
    if (!num) return '';
    const n = num % 10;
    const n100 = num % 100;
    const word = (n === 1 && n100 !== 11)
        ? 'игрок'
        : (n >= 2 && n <= 4 && (n100 < 12 || n100 > 14) ? 'игрока' : 'игроков');
    return `${num} ${word}`;
}

let historyBackTarget = null;
let historySheetBackButtonHandler = null;
let historyLoadRequestSeq = 0;

function setupHistorySheetBackButton() {
    const tg = window.Telegram?.WebApp;
    if (!tg?.BackButton) return;
    if (historySheetBackButtonHandler && typeof tg.BackButton.offClick === 'function') {
        tg.BackButton.offClick(historySheetBackButtonHandler);
    }
    historySheetBackButtonHandler = () => {
        closeHistoryDetails();
    };
    if (typeof tg.BackButton.show === 'function') {
        tg.BackButton.show();
    }
    if (typeof tg.BackButton.onClick === 'function') {
        tg.BackButton.onClick(historySheetBackButtonHandler);
    }
}

function removeHistorySheetBackButton() {
    const tg = window.Telegram?.WebApp;
    if (!tg?.BackButton) return;
    if (historySheetBackButtonHandler && typeof tg.BackButton.offClick === 'function') {
        tg.BackButton.offClick(historySheetBackButtonHandler);
    }
    historySheetBackButtonHandler = null;
    if (historyBackTarget !== 'profile' && typeof tg.BackButton.hide === 'function') {
        tg.BackButton.hide();
    }
}

function setHistoryBackTarget(target = null) {
    historyBackTarget = target === 'profile' ? 'profile' : null;
    updateHistoryBackButton();
}

function updateHistoryBackButton() {
    const button = document.querySelector('#screen-history .history-back-btn');
    if (!button) return;

    const shouldShow = historyBackTarget === 'profile';
    button.hidden = !shouldShow;
    button.setAttribute('aria-hidden', shouldShow ? 'false' : 'true');
}

function escapeHistoryHtml(value) {
    const stringValue = String(value ?? '');
    return typeof window.safeHTML === 'function'
        ? window.safeHTML(stringValue)
        : stringValue.replace(/[&<>"']/g, (match) => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        }[match]));
}

function escapeHistoryJsString(value) {
    return String(value ?? '')
        .replace(/\\/g, '\\\\')
        .replace(/'/g, "\\'");
}

function formatHistoryDate(value) {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';

    const today = new Date();
    const yesterday = new Date();
    yesterday.setDate(today.getDate() - 1);

    const sameDay = (a, b) => a.getFullYear() === b.getFullYear()
        && a.getMonth() === b.getMonth()
        && a.getDate() === b.getDate();

    const time = date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    if (sameDay(date, today)) return `Сегодня · ${time}`;
    if (sameDay(date, yesterday)) return `Вчера · ${time}`;
    return `${date.toLocaleDateString()} · ${time}`;
}

async function openGameHistory() {
    if (window.switchTab) {
        window.switchTab('history', { source: 'profile' });
        return;
    }

    setHistoryBackTarget('profile');
    if (window.showScreen) {
        window.showScreen('history');
    }
    updateHistoryBackButton();
    await loadGameHistory();
}

function goBackFromHistory() {
    document.body.classList.remove('history-details-open');
    const target = historyBackTarget || 'profile';

    if (target === 'profile' && window.switchTab) {
        window.switchTab('profile');
        return;
    }

    if (window.switchTab) {
        window.switchTab('profile');
    } else if (window.showScreen) {
        window.showScreen(target === 'lobby' ? 'lobby' : 'profile');
    }
}

async function loadGameHistory() {
    closeHistoryDetails();
    const container = document.getElementById('history-content-list');
    const loader = document.getElementById('history-loader');
    const emptyState = document.getElementById('history-empty');

    if (!container || !loader || !emptyState) return;

    const reqSeq = ++historyLoadRequestSeq;
    loader.style.display = 'block';
    container.innerHTML = '';
    emptyState.style.display = 'none';

    try {
        const res = await window.apiRequest({ action: 'get_history', limit: 50 });
        if (reqSeq !== historyLoadRequestSeq) return;
        loader.style.display = 'none';

        if (res.status === 'ok') {
            const history = (res.history || []).filter(item => item.game_type !== 'lobby');
            container.innerHTML = '';
            if (history.length === 0) {
                emptyState.style.display = 'block';
            } else {
                renderHistoryList(history, container);
            }
        } else {
            container.innerHTML = '<p class="text-danger text-center mt-4">Ошибка загрузки истории</p>';
        }
    } catch (e) {
        if (reqSeq !== historyLoadRequestSeq) return;
        loader.style.display = 'none';
        container.innerHTML = '<p class="text-danger text-center mt-4">Сетевая ошибка</p>';
        console.error("Game History parsing error", e);
    }
}

function buildHistoryResultText(item, pos, score) {
    if (item?.result_label) return String(item.result_label);
    if (item?.player_result_payload?.result_label) return String(item.player_result_payload.result_label);

    const isWin = pos === 1;
    const scoreText = `${score} очков`;
    const placeText = pos === '-' ? 'Итог партии' : (isWin ? 'Победа' : `${pos} место`);
    const labels = {
        partybattle: isWin ? 'Победа в Party Battle' : placeText,
        brainbattle: isWin ? 'Победа в турнире' : placeText,
        wordclash: isWin ? 'Победа в словесной дуэли' : placeText,
        bunker: isWin ? 'Выжил в бункере' : placeText,
        spyfall: isWin ? 'Победа в Шпионе' : placeText,
        tictactoe: isWin ? 'Победа в дуэли' : placeText,
        tictactoe_ultimate: isWin ? 'Победа в большой дуэли' : placeText,
        blokus: isWin ? 'Лучший контроль поля' : placeText,
        minesweeper_br: isWin ? 'Победа в забеге' : placeText,
        backgammon_game: isWin ? 'Победа в нардах' : placeText
    };
    const label = labels[item?.game_type] || placeText;
    return `${label} · ${scoreText}`;
}

function calculateHistoryXp(item, pos, score) {
    const storedXp = Number(item?.xp_gained ?? item?.player_result_payload?.xp_gained);
    if (Number.isFinite(storedXp) && storedXp > 0) return storedXp;

    let rankBonus = 0;
    if (pos === 1) { rankBonus = 100; }
    else if (pos === 2) { rankBonus = 50; }
    else if (pos === 3) { rankBonus = 20; }

    const scoreBonus = Math.min(150, Math.floor(Math.max(0, score) / 10));
    return 20 + rankBonus + scoreBonus;
}

const HISTORY_NIGHT_MAX_GAP_MS = 3 * 60 * 60 * 1000;

function parseHistoryTimestamp(value) {
    if (!value) return NaN;
    if (value instanceof Date) return value.getTime();
    const str = String(value).trim();
    if (!str) return NaN;
    const normalized = str.includes('T') ? str : str.replace(' ', 'T');
    const ts = Date.parse(normalized);
    return Number.isNaN(ts) ? Date.parse(str) : ts;
}

function getHistoryHumanIds(item) {
    if (Array.isArray(item?.human_player_ids) && item.human_player_ids.length > 0) {
        return Array.from(new Set(item.human_player_ids.map(Number).filter(id => Number.isFinite(id) && id > 0)));
    }
    if (Array.isArray(item?.participants) && item.participants.length > 0) {
        return Array.from(new Set(
            item.participants
                .filter(p => !p.is_bot && Number(p.id || p.user_id) > 0)
                .map(p => Number(p.id || p.user_id))
        ));
    }
    return [];
}

function countCommonIds(idsA, idsB) {
    if (!idsA.length || !idsB.length) return 0;
    const setB = new Set(idsB);
    let overlap = 0;
    for (const id of idsA) {
        if (setB.has(id)) overlap++;
    }
    return overlap;
}

function formatHistoryDayLabel(value) {
    const ts = parseHistoryTimestamp(value);
    if (Number.isNaN(ts)) return '';
    const date = new Date(ts);
    const today = new Date();
    const yesterday = new Date();
    yesterday.setDate(today.getDate() - 1);

    const sameDay = (a, b) => a.getFullYear() === b.getFullYear()
        && a.getMonth() === b.getMonth()
        && a.getDate() === b.getDate();

    if (sameDay(date, today)) return 'Сегодня';
    if (sameDay(date, yesterday)) return 'Вчера';
    return date.toLocaleDateString('ru-RU', { day: 'numeric', month: 'short' });
}

function pluralizeHistoryGames(count) {
    const num = Math.abs(Number(count) || 0);
    const mod10 = num % 10;
    const mod100 = num % 100;
    if (mod10 === 1 && mod100 !== 11) return `${num} партия`;
    if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) return `${num} партии`;
    return `${num} партий`;
}

function collectCrewFromItems(items) {
    const byId = new Map();
    const friendIds = new Set();
    const otherHumanIds = new Set();

    items.forEach((item) => {
        if (Array.isArray(item.friend_ids)) {
            item.friend_ids.forEach((fid) => {
                const n = Number(fid);
                if (Number.isFinite(n) && n > 0) friendIds.add(n);
            });
        }
        const participants = Array.isArray(item.participants) ? item.participants : [];
        participants.forEach((p) => {
            const uid = Number(p.id || p.user_id || 0);
            const isBot = Boolean(p.is_bot) || uid <= 0;
            if (isBot) return;
            if (!p.is_self) {
                otherHumanIds.add(uid);
                if (p.is_friend) friendIds.add(uid);
            }
            if (!byId.has(uid)) {
                byId.set(uid, {
                    id: uid,
                    display_name: p.display_name || p.custom_name || p.first_name || 'Игрок',
                    photo_url: p.photo_url || '',
                    custom_avatar: p.custom_avatar || '',
                    is_bot: 0,
                    is_self: Boolean(p.is_self),
                    is_friend: Boolean(p.is_friend)
                });
            }
        });
    });

    const participants = Array.from(byId.values()).sort((a, b) => {
        if (a.is_friend !== b.is_friend) return a.is_friend ? -1 : 1;
        if (a.is_self !== b.is_self) return a.is_self ? 1 : -1;
        return 0;
    });

    return {
        participants,
        friendIds: Array.from(friendIds),
        otherHumanIds: Array.from(otherHumanIds)
    };
}

function groupHistoryIntoGameNights(history) {
    if (!Array.isArray(history) || history.length === 0) return [];

    const groups = [];
    let current = null;

    history.forEach((item, originalIndex) => {
        const entry = { item, originalIndex };
        const ts = parseHistoryTimestamp(item.created_at);
        const humanIds = getHistoryHumanIds(item);

        if (!current) {
            current = {
                entries: [entry],
                lastTs: ts,
                lastHumanIds: humanIds
            };
            return;
        }

        const timeGap = (!Number.isNaN(current.lastTs) && !Number.isNaN(ts))
            ? Math.abs(current.lastTs - ts)
            : Infinity;
        const overlap = countCommonIds(current.lastHumanIds, humanIds);

        if (timeGap <= HISTORY_NIGHT_MAX_GAP_MS && overlap >= 2) {
            current.entries.push(entry);
            current.lastTs = ts;
            current.lastHumanIds = humanIds;
        } else {
            groups.push(current);
            current = {
                entries: [entry],
                lastTs: ts,
                lastHumanIds: humanIds
            };
        }
    });

    if (current) {
        groups.push(current);
    }

    return groups.map((g, groupIdx) => {
        const items = g.entries.map(e => e.item);
        const crew = collectCrewFromItems(items);

        if (g.entries.length < 2) {
            return {
                type: 'single',
                id: `single_${g.entries[0].originalIndex}`,
                entry: g.entries[0],
                crew
            };
        }

        const gameNames = [];
        items.forEach((it) => {
            const name = HISTORY_GAME_NAMES[it.game_type] || it.game_type;
            if (name && !gameNames.includes(name)) gameNames.push(name);
        });

        let winsCount = 0;
        let totalScore = 0;
        let totalXp = 0;
        items.forEach((it) => {
            const posVal = Number(it.final_position);
            const score = Number(it.final_score || 0);
            if (posVal === 1) winsCount++;
            totalScore += score;
            totalXp += calculateHistoryXp(it, Number.isFinite(posVal) && it.final_position !== null ? posVal : '-', score);
        });

        return {
            type: 'night',
            id: `night_${groupIdx}`,
            dateLabel: formatHistoryDayLabel(items[0].created_at),
            entries: g.entries,
            gamesCount: g.entries.length,
            uniqueGameNames: gameNames,
            winsCount,
            totalScore,
            totalXp,
            lastGameType: items[0].game_type || 'bunker',
            crew
        };
    });
}

function renderHistoryMiniAvatarStack(participants, maxShow = 4) {
    if (typeof window.renderRoomMiniAvatarStack === 'function') {
        return window.renderRoomMiniAvatarStack(participants, participants.length, maxShow, 'mini-avatar-stack-sm');
    }
    const list = Array.isArray(participants) ? participants.slice(0, maxShow) : [];
    if (list.length === 0) return '';
    const itemsHtml = list.map((p) => {
        const name = p.display_name || p.custom_name || p.first_name || 'Игрок';
        const inner = typeof window.renderAvatar === 'function'
            ? window.renderAvatar({
                id: p.id,
                first_name: name,
                custom_name: name,
                photo_url: p.photo_url || '',
                custom_avatar: p.custom_avatar || '',
                is_bot: p.is_bot ? 1 : 0
            }, 'sm', false, true)
            : `<span class="mini-avatar-fallback">${escapeHistoryHtml(String(name).charAt(0).toUpperCase() || 'И')}</span>`;
        return `<span class="mini-avatar-item" title="${escapeHistoryHtml(name)}">${inner}</span>`;
    }).join('');
    const overflow = Math.max(0, participants.length - list.length);
    const moreHtml = overflow > 0 ? `<span class="mini-avatar-more">+${overflow}</span>` : '';
    return `<div class="mini-avatar-stack mini-avatar-stack-sm" aria-hidden="true">${itemsHtml}${moreHtml}</div>`;
}

function toggleHistoryNightGames(nightId, btnEl) {
    const listEl = document.getElementById(`history-night-games-${nightId}`);
    if (!listEl) return;
    const isHidden = listEl.hidden;
    listEl.hidden = !isHidden;
    const card = listEl.closest('.history-night-card');
    if (card) card.classList.toggle('is-expanded', isHidden);
    if (btnEl) {
        btnEl.setAttribute('aria-expanded', isHidden ? 'true' : 'false');
        btnEl.classList.toggle('is-open', isHidden);
    }
}

async function gatherHistoryCrew(options = {}) {
    const gameType = options.gameType || 'bunker';
    const friendIds = Array.isArray(options.friendIds)
        ? options.friendIds.map(Number).filter(id => Number.isFinite(id) && id > 0)
        : [];
    const triggerEl = options.triggerEl instanceof Element ? options.triggerEl : null;

    if (typeof window.quickCreateRoom !== 'function') {
        replayHistoryGame(gameType);
        return;
    }

    const res = await window.quickCreateRoom({ gameType, triggerEl });
    if (!res || res.status !== 'ok') {
        return;
    }

    const roomId = Number(res.room_id || window.currentRoomId || 0);
    if (friendIds.length > 0 && roomId > 0 && typeof window.apiRequest === 'function') {
        try {
            const invRes = await window.apiRequest({
                action: 'invite_friends',
                room_id: roomId,
                friends: friendIds
            });
            const sentCount = Number(invRes?.sent_count || friendIds.length);
            if (typeof window.showToast === 'function') {
                window.showToast(`Стол открыт · приглашения отправлены (${sentCount})`, 'success');
            }
            return;
        } catch (e) {
            console.error('Gather crew invite error:', e);
        }
    }

    if (typeof window.openQrModal === 'function') {
        setTimeout(() => {
            window.openQrModal();
        }, 180);
    }
    if (typeof window.showToast === 'function') {
        window.showToast('Стол открыт · отправьте ссылку компании в чат', 'info');
    }
}

function renderSingleHistoryCard(item, index, crew) {
    const div = document.createElement('div');
    div.className = 'history-game-card clickable';
    div.style.cursor = 'pointer';
    div.onclick = () => showGameDetailsModal(item);

    const dateStr = formatHistoryDate(item.created_at);
    const gname = HISTORY_GAME_NAMES[item.game_type] || item.game_type;
    const gameConfig = Array.isArray(window.AVAILABLE_GAMES)
        ? window.AVAILABLE_GAMES.find(game => game.id === item.game_type)
        : null;
    const iconClass = gameConfig?.icon || (HISTORY_GAME_ICONS[item.game_type] || 'bi-controller').split(' ')[0];
    const iconBg = gameConfig?.color || 'var(--app-accent)';

    const score = Number(item.final_score || 0);
    const posValue = Number(item.final_position);
    const pos = Number.isFinite(posValue) && item.final_position !== null ? posValue : '-';
    const duration = Number(item.duration_seconds || 0);
    const durationText = duration > 0 ? `${Math.max(1, Math.round(duration / 60))} мин` : '';
    const playersText = formatPlayersCount(item.players_count);
    const canReplay = Boolean(item.game_type)
        && (!Array.isArray(window.AVAILABLE_GAMES) || window.AVAILABLE_GAMES.some(game => game.id === item.game_type));

    const xp = calculateHistoryXp(item, pos, score);
    const resultText = buildHistoryResultText(item, pos, score);
    const dateMeta = [dateStr, playersText, durationText].filter(Boolean).join(' · ');

    const participants = crew?.participants || [];
    const friendIds = crew?.friendIds || [];
    const otherHumanIds = crew?.otherHumanIds || [];
    const hasRealCrew = otherHumanIds.length > 0;
    const avatarStackHtml = participants.length > 0 ? renderHistoryMiniAvatarStack(participants, 4) : '';
    const otherParticipants = participants.filter(p => !p.is_self);
    const hasSelf = participants.some(p => p.is_self);
    const otherNames = otherParticipants.slice(0, 3).map(p => p.display_name).join(', ');
    const crewNamesWithSelf = otherNames ? (hasSelf ? `${otherNames} и вы` : otherNames) : '';
    const crewNote = pos === 1
        ? (crewNamesWithSelf ? `Играли: ${crewNamesWithSelf}` : '')
        : (item.winner_name ? `Победитель: ${item.winner_name}` : (crewNamesWithSelf ? `Играли: ${crewNamesWithSelf}` : ''));

    const primaryActionHtml = canReplay
        ? (hasRealCrew
            ? `<button type="button" class="btn-unstyled history-replay-btn" data-gather-single="${index}"><i class="bi bi-people-fill me-1" aria-hidden="true"></i>Собрать состав</button>`
            : `<button type="button" class="btn-unstyled history-replay-btn" onclick="event.stopPropagation(); replayHistoryGame('${escapeHistoryJsString(item.game_type)}')">Сыграть ещё</button>`)
        : '';

    div.innerHTML = `
        <div class="history-game-main">
            <div class="history-game-icon" style="background:${iconBg};">
                <i class="bi ${iconClass}"></i>
            </div>
            <div class="history-game-body">
                <div class="history-game-topline">
                    <div class="history-game-title">${escapeHistoryHtml(gname)}</div>
                    <div class="history-game-xp">+${xp} XP</div>
                </div>
                <div class="history-game-result">${escapeHistoryHtml(resultText)}</div>
                <div class="history-game-date">${escapeHistoryHtml(dateMeta)}</div>
            </div>
        </div>
        ${(avatarStackHtml || crewNote) ? `
            <div class="history-single-crew">
                ${avatarStackHtml}
                ${crewNote ? `<span class="history-single-winner text-truncate">${escapeHistoryHtml(crewNote)}</span>` : ''}
            </div>
        ` : ''}
        <div class="history-game-actions">
            ${primaryActionHtml}
            <button type="button" class="btn-unstyled history-details-btn" onclick="event.stopPropagation(); showGameDetailsModalById('${index}')">
                Итоги <i class="bi bi-chevron-right" aria-hidden="true"></i>
            </button>
        </div>
    `;

    const gatherBtn = div.querySelector(`[data-gather-single="${index}"]`);
    if (gatherBtn) {
        gatherBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            gatherHistoryCrew({
                gameType: item.game_type,
                friendIds,
                otherHumanIds,
                triggerEl: gatherBtn
            });
        });
    }

    div.dataset.historyIndex = String(index);
    return div;
}

function renderGameNightCard(group) {
    const card = document.createElement('div');
    card.className = 'history-night-card';
    card.dataset.historyNightId = group.id;

    const crew = group.crew || { participants: [], friendIds: [], otherHumanIds: [] };
    const avatarStackHtml = renderHistoryMiniAvatarStack(crew.participants, 4);
    const otherParticipants = crew.participants.filter(p => !p.is_self);
    const hasSelf = crew.participants.some(p => p.is_self);
    const crewNames = otherParticipants
        .slice(0, 3)
        .map(p => p.display_name)
        .join(', ');
    const crewExtra = Math.max(0, otherParticipants.length - 3);
    const crewNamesText = crewNames
        ? (crewExtra > 0 ? `${crewNames} и ещё ${crewExtra}` : (hasSelf ? `${crewNames} и вы` : crewNames))
        : 'Компания';

    const gamesSummary = group.uniqueGameNames.slice(0, 3).join(', ')
        + (group.uniqueGameNames.length > 3 ? ` +${group.uniqueGameNames.length - 3}` : '');
    const winsSummary = group.winsCount > 0
        ? `Побед: ${group.winsCount} из ${group.gamesCount}`
        : `Счёт: ${group.totalScore} очков`;
    const hasRealCrew = crew.otherHumanIds.length > 0;

    const nestedGamesHtml = group.entries.map(({ item, originalIndex }) => {
        const gname = HISTORY_GAME_NAMES[item.game_type] || item.game_type;
        const gameConfig = Array.isArray(window.AVAILABLE_GAMES)
            ? window.AVAILABLE_GAMES.find(game => game.id === item.game_type)
            : null;
        const iconClass = gameConfig?.icon || (HISTORY_GAME_ICONS[item.game_type] || 'bi-controller').split(' ')[0];
        const iconBg = gameConfig?.color || 'var(--app-accent)';
        const score = Number(item.final_score || 0);
        const posVal = Number(item.final_position);
        const pos = Number.isFinite(posVal) && item.final_position !== null ? posVal : '-';
        const xp = calculateHistoryXp(item, pos, score);
        const fullResult = buildHistoryResultText(item, pos, score);
        const shortResult = fullResult.split(' · ')[0] || fullResult;
        const ts = parseHistoryTimestamp(item.created_at);
        const timeStr = !Number.isNaN(ts)
            ? new Date(ts).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
            : '';

        return `
            <button type="button" class="btn-unstyled history-night-game-row" onclick="showGameDetailsModalById('${originalIndex}')">
                <span class="history-night-game-icon" style="background:${iconBg};"><i class="bi ${iconClass}" aria-hidden="true"></i></span>
                <span class="history-night-game-copy">
                    <span class="history-night-game-title">${escapeHistoryHtml(gname)}</span>
                    <span class="history-night-game-meta">${escapeHistoryHtml([timeStr, shortResult].filter(Boolean).join(' · '))}</span>
                </span>
                <span class="history-night-game-tail">
                    <span class="history-night-game-xp">+${xp} XP</span>
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                </span>
            </button>
        `;
    }).join('');

    card.innerHTML = `
        <div class="history-night-header">
            <div class="history-night-title-wrap">
                <div class="history-night-title">Игровой вечер · ${escapeHistoryHtml(group.dateLabel || 'Серия')}</div>
                <div class="history-night-summary">${escapeHistoryHtml(pluralizeHistoryGames(group.gamesCount))} · ${escapeHistoryHtml(winsSummary)}</div>
            </div>
            <span class="history-night-xp-pill">+${group.totalXp} XP</span>
        </div>
        <div class="history-night-games-line text-truncate">Игры: ${escapeHistoryHtml(gamesSummary)}</div>
        <div class="history-night-crew">
            ${avatarStackHtml}
            <span class="history-night-crew-names text-truncate">${escapeHistoryHtml(crewNamesText)}</span>
        </div>
        <div class="history-night-actions">
            ${hasRealCrew ? `
                <button type="button" class="btn-unstyled history-gather-btn history-night-gather-btn" data-gather-night="${escapeHistoryHtml(group.id)}">
                    <i class="bi bi-people-fill me-1" aria-hidden="true"></i>Собрать этот состав
                </button>
            ` : ''}
            <button type="button" class="btn-unstyled history-expand-btn" aria-expanded="false"
                onclick="toggleHistoryNightGames('${escapeHistoryJsString(group.id)}', this)">
                <span>Партии</span>
                <i class="bi bi-chevron-down history-expand-chevron" aria-hidden="true"></i>
            </button>
        </div>
        <div id="history-night-games-${escapeHistoryHtml(group.id)}" class="history-night-games" hidden>
            ${nestedGamesHtml}
        </div>
    `;

    const gatherBtn = card.querySelector(`[data-gather-night="${group.id}"]`);
    if (gatherBtn) {
        gatherBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            gatherHistoryCrew({
                gameType: group.lastGameType,
                friendIds: crew.friendIds,
                otherHumanIds: crew.otherHumanIds,
                triggerEl: gatherBtn
            });
        });
    }

    return card;
}

function renderHistoryList(history, container) {
    window.currentHistoryItems = history;
    const grouped = groupHistoryIntoGameNights(history);

    grouped.forEach((group) => {
        if (group.type === 'night') {
            container.appendChild(renderGameNightCard(group));
        } else {
            container.appendChild(renderSingleHistoryCard(group.entry.item, group.entry.originalIndex, group.crew));
        }
    });
}

function replayHistoryGame(gameType) {
    if (!gameType) return;
    if (Array.isArray(window.AVAILABLE_GAMES) && !window.AVAILABLE_GAMES.some(game => game.id === gameType)) return;

    const gameConfig = Array.isArray(window.AVAILABLE_GAMES)
        ? window.AVAILABLE_GAMES.find(game => game.id === gameType)
        : null;
    const gameName = gameConfig?.name || gameType;

    window.pendingReplayFlow = {
        sourceTab: 'history',
        gameType,
        previousSelectedGameId: window.selectedGameId || null,
        completed: false
    };

    window.selectedGameId = gameType;
    const publicCheckbox = document.getElementById('create-room-public');
    if (publicCheckbox) publicCheckbox.checked = false;

    const titleEl = document.getElementById('create-modal-title');
    if (titleEl) titleEl.innerText = 'Сыграть ещё';

    const hintEl = document.getElementById('create-room-replay-hint');
    if (hintEl) {
        hintEl.hidden = false;
        hintEl.innerHTML = `<i class="bi bi-arrow-repeat" aria-hidden="true"></i><span>${escapeHistoryHtml(gameName)}</span>`;
    }

    if (typeof window.quickCreateRoom === 'function') {
        window.quickCreateRoom({ gameType });
        return;
    }

    if (window.switchTab) window.switchTab('home');
    if (window.showModal) {
        window.showModal('createModal');
    }
}

function showGameDetailsModalById(historyId) {
    const index = Number(historyId);
    if (!Number.isInteger(index) || index < 0 || !window.currentHistoryItems) return;
    showGameDetailsModal(window.currentHistoryItems[index]);
}

function openHistoryDetails(historyId) {
    if (historyId === undefined || historyId === null) return;

    if (typeof historyId === 'object') {
        showGameDetailsModal(historyId);
        return;
    }

    if (typeof historyId === 'number' || (typeof historyId === 'string' && historyId.trim() !== '' && !isNaN(Number(historyId)))) {
        showGameDetailsModalById(historyId);
    }
}

function getHistoryParticipantName(p) {
    if (!p) return 'Игрок';
    if (typeof window.getSafeUserDisplayName === 'function') {
        return window.getSafeUserDisplayName(p);
    }
    return p.custom_name || p.first_name || (p.username ? `@${p.username}` : (p.is_bot ? 'Бот' : 'Игрок'));
}

function buildParticipantMeta(p) {
    const parts = [];
    if (p.result_label) {
        parts.push(String(p.result_label));
    } else if (p.final_position !== null && p.final_position !== undefined) {
        const posNum = Number(p.final_position);
        if (posNum === 1) {
            parts.push('1 место (Победа)');
        } else if (posNum > 1) {
            parts.push(`${posNum} место`);
        }
    }
    if (p.final_score !== null && p.final_score !== undefined && Number(p.final_score) > 0) {
        parts.push(`${p.final_score} очков`);
    }
    if (p.xp_gained !== null && p.xp_gained !== undefined && Number(p.xp_gained) > 0) {
        parts.push(`+${p.xp_gained} XP`);
    }
    return parts.join(' · ');
}

function renderHistoryParticipants(participants, listEl, countEl) {
    if (!listEl) return;
    if (!Array.isArray(participants) || participants.length === 0) {
        listEl.innerHTML = '<div class="text-muted small text-center py-3">Нет сохранённых участников</div>';
        if (countEl) countEl.style.display = 'none';
        return;
    }

    if (countEl) {
        countEl.textContent = String(participants.length);
        countEl.style.display = 'inline-block';
    }

    listEl.innerHTML = '';
    participants.forEach((p) => {
        const row = document.createElement('div');
        row.className = 'history-participant-row';
        if (p.has_profile) {
            row.classList.add('has-profile');
        }

        const name = getHistoryParticipantName(p);
        const meta = buildParticipantMeta(p);

        // Avatar
        const avatarWrapper = document.createElement('div');
        avatarWrapper.className = 'history-participant-avatar';
        if (typeof window.renderAvatar === 'function') {
            avatarWrapper.innerHTML = window.renderAvatar(p, 'sm', false, true);
        } else {
            const fallbackEmoji = p.is_bot ? '🤖' : '👤';
            avatarWrapper.innerHTML = `<div class="avatar-sm d-flex align-items-center justify-content-center bg-light rounded-circle" style="width:36px;height:36px;">${fallbackEmoji}</div>`;
        }

        // Info (Name + Meta)
        const infoEl = document.createElement('div');
        infoEl.className = 'history-participant-info';

        const nameRow = document.createElement('div');
        nameRow.className = 'history-participant-name-row';

        const nameEl = document.createElement('span');
        nameEl.className = 'history-participant-name';
        nameEl.textContent = name;
        nameRow.appendChild(nameEl);

        if (p.is_self) {
            const selfBadge = document.createElement('span');
            selfBadge.className = 'history-participant-badge badge-self';
            selfBadge.textContent = 'Вы';
            nameRow.appendChild(selfBadge);
        } else if (p.is_bot) {
            const botBadge = document.createElement('span');
            botBadge.className = 'history-participant-badge badge-bot';
            botBadge.textContent = 'Бот';
            nameRow.appendChild(botBadge);
        }

        infoEl.appendChild(nameRow);

        if (meta) {
            const metaEl = document.createElement('div');
            metaEl.className = 'history-participant-meta';
            metaEl.textContent = meta;
            infoEl.appendChild(metaEl);
        }

        // Left User block (Avatar + Info)
        const userEl = document.createElement('div');
        userEl.className = 'history-participant-user';
        userEl.appendChild(avatarWrapper);
        userEl.appendChild(infoEl);

        row.appendChild(userEl);

        if (p.has_profile && p.user_id) {
            const arrowEl = document.createElement('i');
            arrowEl.className = 'bi bi-chevron-right history-participant-arrow';
            arrowEl.setAttribute('aria-hidden', 'true');
            row.appendChild(arrowEl);

            row.addEventListener('click', (e) => {
                e.stopPropagation();
                if (typeof window.openUserProfile === 'function') {
                    window.openUserProfile(p.user_id);
                }
            });
        }

        listEl.appendChild(row);
    });
}

function showGameDetailsModal(item) {
    if (!item) return;

    try {
        const score = Number(item.final_score || 0);
        const posValue = Number(item.final_position);
        const pos = Number.isFinite(posValue) && item.final_position !== null ? posValue : '-';

        let rankBonus = 0;
        if (pos === 1) rankBonus = 100;
        else if (pos === 2) rankBonus = 50;
        else if (pos === 3) rankBonus = 20;
        const scoreBonus = Math.min(150, Math.floor(Math.max(0, score) / 10));
        const xp = calculateHistoryXp(item, pos, score);

        const gname = HISTORY_GAME_NAMES[item.game_type] || item.game_type;
        const gameConfig = Array.isArray(window.AVAILABLE_GAMES)
            ? window.AVAILABLE_GAMES.find(game => game.id === item.game_type)
            : null;
        const gicon = gameConfig?.icon || (HISTORY_GAME_ICONS[item.game_type] || 'bi-controller').split(' ')[0];
        const iconBg = gameConfig?.color || 'var(--primary-color)';
        const dateObj = new Date(item.created_at);
        const dateStr = dateObj.toLocaleDateString() + ' ' + dateObj.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        const playersText = formatPlayersCount(item.players_count);
        const duration = Number(item.duration_seconds || 0);
        const durationText = duration > 0 ? `${Math.max(1, Math.round(duration / 60))} мин` : '';
        const metaText = [dateStr, playersText, durationText].filter(Boolean).join(' · ');
        const resultText = buildHistoryResultText(item, pos, score);
        const winnerName = item.winner_name ? String(item.winner_name) : '';
        const outcomeText = winnerName
            ? `Победитель: ${winnerName}`
            : (pos === '-' ? 'Итоги партии' : `Ваш результат: ${pos} место`);
        const resultBadge = pos === 1 ? 'Победа' : (pos === '-' ? 'Итог' : `${pos} место`);
        const canReplay = Boolean(item.game_type)
            && (!Array.isArray(window.AVAILABLE_GAMES) || window.AVAILABLE_GAMES.some(game => game.id === item.game_type));

        if (window.safeText) {
            window.safeText('history-details-title', gname);
            window.safeText('history-details-meta', metaText);
            window.safeText('history-details-result', resultText);
            window.safeText('history-details-outcome', outcomeText);
            window.safeText('history-details-badge', resultBadge);
            window.safeText('history-details-xp', '+' + xp + ' XP');
            window.safeText('history-details-rank-label', pos === '-' ? 'За результат' : (pos === 1 ? 'За победу' : `За ${pos} место`));
            window.safeText('history-details-rank-bonus', '+' + rankBonus + ' XP');
            window.safeText('history-details-score-bonus', '+' + scoreBonus + ' XP');
        }

        const iconWrap = document.getElementById('history-details-icon');
        const iconEl = iconWrap?.querySelector('i');
        if (iconWrap) iconWrap.style.background = iconBg;
        if (iconEl) {
            iconEl.className = 'bi ' + gicon;
        }

        const resultIconEl = document.getElementById('history-details-result-icon');
        if (resultIconEl) {
            resultIconEl.className = `bi ${pos === 1 ? 'bi-trophy-fill' : 'bi-flag-fill'} history-details-result-icon`;
        }

        const replayBtn = document.getElementById('history-details-replay');
        const actionsEl = replayBtn?.closest('.history-details-actions');
        if (replayBtn) {
            replayBtn.style.display = canReplay ? '' : 'none';
            replayBtn.dataset.gameType = item.game_type || '';
        }
        if (actionsEl) actionsEl.classList.toggle('single', !canReplay);

        const sheet = document.getElementById('history-details-sheet');
        if (sheet) {
            sheet.dataset.currentHistoryId = String(item.id || '');
            document.body.classList.add('history-details-open');
            sheet.style.display = 'flex';
            const dialog = sheet.querySelector('.history-details-sheet');
            if (dialog) dialog.scrollTop = 0;
            void sheet.offsetWidth;
            sheet.classList.add('active');
            sheet.setAttribute('aria-hidden', 'false');
            setupHistorySheetBackButton();
        }

        // Participants rendering & async fetch
        const listEl = document.getElementById('history-participants-list');
        const countEl = document.getElementById('history-participants-count');

        if (listEl) {
            if (item.cachedParticipants) {
                renderHistoryParticipants(item.cachedParticipants, listEl, countEl);
            } else if (!item.id) {
                renderHistoryParticipants([], listEl, countEl);
            } else {
                if (countEl) countEl.style.display = 'none';
                listEl.innerHTML = `
                    <div class="text-center py-3 text-muted small">
                        <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                        Загрузка участников...
                    </div>
                `;

                if (typeof window.apiRequest === 'function') {
                    window.apiRequest({
                        action: 'get_history_details',
                        game_history_id: item.id
                    }).then((res) => {
                        if (sheet?.dataset.currentHistoryId !== String(item.id)) return;
                        if (res?.status === 'ok') {
                            item.cachedParticipants = res.participants || [];
                            renderHistoryParticipants(item.cachedParticipants, listEl, countEl);
                        } else {
                            listEl.innerHTML = `<div class="text-muted small text-center py-3">${escapeHistoryHtml(res?.message || 'Не удалось загрузить участников')}</div>`;
                        }
                    }).catch((err) => {
                        console.error('Error fetching game history details:', err);
                        if (sheet?.dataset.currentHistoryId !== String(item.id)) return;
                        listEl.innerHTML = '<div class="text-muted small text-center py-3">Не удалось загрузить участников</div>';
                    });
                } else {
                    renderHistoryParticipants([], listEl, countEl);
                }
            }
        }
    } catch (e) {
        console.error('Error opening history details:', e);
        closeHistoryDetails();
    }
}

let suspendedHistoryDetailsState = null;

function suspendHistoryDetailsForProfile() {
    const sheet = document.getElementById('history-details-sheet');
    if (!sheet || !sheet.classList.contains('active')) {
        return false;
    }
    const dialog = sheet.querySelector('.history-details-sheet') || sheet;
    suspendedHistoryDetailsState = {
        historyId: sheet.dataset.currentHistoryId || null,
        scrollTop: dialog ? dialog.scrollTop : 0
    };
    sheet.classList.remove('active');
    sheet.classList.add('suspended-for-profile');
    sheet.style.display = 'none';
    sheet.setAttribute('aria-hidden', 'true');
    removeHistorySheetBackButton();
    return true;
}

function restoreHistoryDetailsFromProfile() {
    if (!suspendedHistoryDetailsState) return false;
    const sheet = document.getElementById('history-details-sheet');
    if (!sheet) {
        suspendedHistoryDetailsState = null;
        return false;
    }
    const savedState = suspendedHistoryDetailsState;
    suspendedHistoryDetailsState = null;

    sheet.classList.remove('suspended-for-profile');
    sheet.classList.add('active');
    sheet.style.display = 'flex';
    sheet.removeAttribute('aria-hidden');
    document.body.classList.add('history-details-open');

    const dialog = sheet.querySelector('.history-details-sheet') || sheet;
    if (dialog && typeof savedState.scrollTop === 'number') {
        requestAnimationFrame(() => {
            dialog.scrollTop = savedState.scrollTop;
        });
    }

    setupHistorySheetBackButton();
    return true;
}

function hasSuspendedHistoryDetails() {
    return Boolean(suspendedHistoryDetailsState);
}

function closeHistoryDetails() {
    suspendedHistoryDetailsState = null;
    const sheet = document.getElementById('history-details-sheet');
    if (sheet) {
        sheet.classList.remove('active');
        sheet.classList.remove('suspended-for-profile');
        sheet.setAttribute('aria-hidden', 'true');
        sheet.style.display = 'none';
        delete sheet.dataset.currentHistoryId;
    }
    document.body.classList.remove('history-details-open');
    removeHistorySheetBackButton();
}

function cleanupHistoryDetailsForScreen(screenId = '') {
    if (screenId && screenId !== 'screen-history') {
        closeHistoryDetails();
    }
}

function replayHistoryGameFromSheet(event) {
    if (event) event.stopPropagation();
    const replayBtn = document.getElementById('history-details-replay');
    const gameType = replayBtn?.dataset.gameType;
    closeHistoryDetails();
    replayHistoryGame(gameType);
}

if (typeof window !== 'undefined') {
    window.HistoryManager = {
        openGameHistory,
        goBackFromHistory,
        setHistoryBackTarget,
        loadGameHistory,
        openHistoryDetails,
        replayHistoryGame,
        gatherHistoryCrew,
        toggleHistoryNightGames,
        groupHistoryIntoGameNights,
        closeHistoryDetails,
        renderHistoryList,
        showGameDetailsModal,
        showGameDetailsModalById,
        replayHistoryGameFromSheet,
        suspendHistoryDetailsForProfile,
        restoreHistoryDetailsFromProfile,
        hasSuspendedHistoryDetails
    };

    window.openGameHistory = openGameHistory;
    window.goBackFromHistory = goBackFromHistory;
    window.setHistoryBackTarget = setHistoryBackTarget;
    window.loadGameHistory = loadGameHistory;
    window.openHistoryDetails = openHistoryDetails;
    window.replayHistoryGame = replayHistoryGame;
    window.gatherHistoryCrew = gatherHistoryCrew;
    window.toggleHistoryNightGames = toggleHistoryNightGames;
    window.groupHistoryIntoGameNights = groupHistoryIntoGameNights;
    window.showGameDetailsModal = showGameDetailsModal;
    window.showGameDetailsModalById = showGameDetailsModalById;
    window.closeHistoryDetails = closeHistoryDetails;
    window.replayHistoryGameFromSheet = replayHistoryGameFromSheet;
    window.suspendHistoryDetailsForProfile = suspendHistoryDetailsForProfile;
    window.restoreHistoryDetailsFromProfile = restoreHistoryDetailsFromProfile;
    window.hasSuspendedHistoryDetails = hasSuspendedHistoryDetails;

    window.addEventListener('screenChanged', (event) => {
        cleanupHistoryDetailsForScreen(event?.detail?.screenId || '');
        if (event?.detail?.screenId === 'screen-history') {
            updateHistoryBackButton();
        }
    });

    window.addEventListener('tabChanged', (event) => {
        const tabId = event?.detail?.tabId || '';
        if (tabId !== 'history') {
            closeHistoryDetails();
        }
    });
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
        groupHistoryIntoGameNights,
        parseHistoryTimestamp,
        getHistoryHumanIds,
        countCommonIds
    };
}
