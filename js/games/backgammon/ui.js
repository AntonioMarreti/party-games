window._bgEngine = null;
window._bgLastRes = null;
window._bgIsRolling = false;
window._bgIsApplyingMove = false;
window._bgIsSyncing = false;
window._bgMyColor = 'white';
window._bgRollingFaces = [3, 6];
window._bgRollingTimer = null;
window._bgLastMove = null;
window._bgSelectedPoint = null;
window._bgShowPointNumbers = true;
window._bgRulesOpen = false;
window._bgMenuScreen = 'root';
window._bgToastTimer = null;
window._bgToastText = '';
window._bgLastAnimatedMoveVersion = 0;
window._bgLastAnimatedRollKey = '';
window._bgLastAnimatedStartRollKey = '';
window._bgDiceAnimActive = false;
window._bgDiceAnimToken = 0;
window._bgBotPollTimer = null;
window._bgLastRenderSignature = '';
window._bgSuppressClickUntil = 0;
window._bgDeferredRes = null;
window._bgDraftTurn = null;
window._bgLastAutoBearOffRollKey = '';
window._bgAutoBearOff = (() => {
    try {
        return typeof localStorage !== 'undefined' && localStorage.getItem('bg_auto_bearoff_v1') === '1';
    } catch (e) {
        return false;
    }
})();
window._bgPointNumbering = (() => {
    try {
        return (typeof localStorage !== 'undefined' && localStorage.getItem('bg_point_numbering_v1') === '0') ? '0' : '1';
    } catch (e) {
        return '1';
    }
})();
window._bgAutoRoll = (() => {
    try {
        return typeof localStorage !== 'undefined' && localStorage.getItem('bg_auto_roll_v1') === '1';
    } catch (e) {
        return false;
    }
})();

const BG_BOARD_THEMES = [
    { id: 'wood', label: 'Классический орех', frame: '#5d3e28', surface: '#ebd9c2', accent: '#7a5238' },
    { id: 'marble', label: 'Мрамор и терракота', frame: '#7b766e', surface: '#eeeae2', accent: '#b35c43' },
    { id: 'emerald', label: 'Изумрудный клуб', frame: '#5d2325', surface: '#145741', accent: '#e2d5bd' },
    { id: 'graphite', label: 'Ночной графит', frame: '#282c34', surface: '#15171a', accent: '#c29448' }
];

const BG_CHECKER_THEMES = [
    { id: 'classic', label: 'Кость и оникс', whiteName: 'Белые', blackName: 'Чёрные', whitePreview: '#f3ecdf', blackPreview: '#232a36' },
    { id: 'ruby', label: 'Рубин и жемчуг', whiteName: 'Белые', blackName: 'Красные', whitePreview: '#f5f1f8', blackPreview: '#a61a30' },
    { id: 'amber', label: 'Янтарь и обсидиан', whiteName: 'Янтарные', blackName: 'Чёрные', whitePreview: '#e79e2a', blackPreview: '#191d26' },
    { id: 'emerald', label: 'Малахит и серебро', whiteName: 'Светлые', blackName: 'Изумрудные', whitePreview: '#dde5f0', blackPreview: '#0e7d59' }
];

function bgNormalizeBoardTheme(theme) {
    return BG_BOARD_THEMES.some(t => t.id === theme) ? theme : 'wood';
}

function bgNormalizeCheckerTheme(theme) {
    return BG_CHECKER_THEMES.some(t => t.id === theme) ? theme : 'classic';
}

function bgGetCheckerThemeConfig(theme) {
    const id = bgNormalizeCheckerTheme(theme ?? window._bgCheckerTheme);
    return BG_CHECKER_THEMES.find(t => t.id === id) || BG_CHECKER_THEMES[0];
}

function bgGetColorLabel(color, options = {}) {
    const cfg = bgGetCheckerThemeConfig(options.theme);
    const label = color === 'white' ? cfg.whiteName : cfg.blackName;
    return options.lower ? label.toLowerCase() : label;
}
window.bgGetColorLabel = bgGetColorLabel;

window._bgBoardTheme = (() => {
    try {
        return bgNormalizeBoardTheme(typeof localStorage !== 'undefined' ? localStorage.getItem('bg_board_theme_v1') : 'wood');
    } catch (e) {
        return 'wood';
    }
})();
window._bgCheckerTheme = (() => {
    try {
        return bgNormalizeCheckerTheme(typeof localStorage !== 'undefined' ? localStorage.getItem('bg_checker_theme_v1') : 'classic');
    } catch (e) {
        return 'classic';
    }
})();
window._bgLastAutoRollKey = '';
window._bgAutoRollInFlightKey = '';
window._bgAutoRollRetryAfter = 0;
window._bgAutoRollTimer = null;
window._bgLastAutoPassKey = '';
window._bgFinishModalOpen = false;
window._bgFinishModalDismissedKey = '';
window._bgDraftRev = 0;
window._bgOppPreview = null;
window._bgOppRenderedTurn = null;
window._bgOppAnimQueue = [];
window._bgOppAnimRunning = false;
window._bgVisualQueue = [];
window._bgVisualAnimActive = false;
window._bgVisualAnimToken = 0;
window._bgDraftSyncInFlight = false;
window._bgDraftSyncPending = null;

function bgResolveParticipants(res, myColor) {
    const myIdStr = String(res?.user?.id || window.globalUser?.id || window.Telegram?.WebApp?.initDataUnsafe?.user?.id || '0');
    const players = res?.room?.players || res?.players || [];
    const me = players.find(p => {
        const pid = String(p?.id || p?.user_id || p);
        return pid === myIdStr;
    }) || (res?.is_host ? players[0] : players[1]) || { first_name: 'Вы' };
    const opponent = players.find(p => {
        const pid = String(p?.id || p?.user_id || p);
        return pid !== myIdStr;
    }) || (res?.is_host ? players[1] : players[0]) || { first_name: 'Соперник' };
    return { me, opponent };
}

function bgResetAutoActionState() {
    window._bgLastAutoRollKey = '';
    window._bgAutoRollInFlightKey = '';
    window._bgAutoRollRetryAfter = 0;
    window._bgLastAutoBearOffRollKey = '';
    window._bgLastAutoPassKey = '';
    if (window._bgAutoRollTimer) {
        clearTimeout(window._bgAutoRollTimer);
        window._bgAutoRollTimer = null;
    }
}

function bgResetVisualPlayback(wrapper = null) {
    window._bgVisualAnimToken = (window._bgVisualAnimToken || 0) + 1;
    window._bgVisualQueue = [];
    window._bgOppAnimQueue = [];
    window._bgVisualAnimActive = false;
    window._bgOppAnimRunning = false;
    const target = wrapper || (typeof document !== 'undefined' && typeof document.getElementById === 'function' ? document.getElementById('bg-wrapper') : null);
    if (target && typeof target.querySelectorAll === 'function') {
        target.querySelectorAll('.bg-flying-checker').forEach(el => el.remove?.());
        target.querySelectorAll('.bg-checker, .bg-tray-disc').forEach(el => {
            if (el.style && el.style.visibility === 'hidden') el.style.visibility = '';
            if (el.style && el.style.opacity === '0') el.style.opacity = '';
        });
    }
}

function bgCloneBoardState(engine) {
    if (!engine) return null;
    return {
        matchId: engine.matchId || null,
        board: typeof engine._cloneBoard === 'function'
            ? engine._cloneBoard(engine.board)
            : (Array.isArray(engine.board) ? engine.board.map(c => (c ? { player: c.player, count: Number(c.count) } : null)) : Array(24).fill(null)),
        turn: engine.turn || 'white',
        dice: Array.isArray(engine.dice) ? engine.dice.slice() : [],
        movesLeft: Array.isArray(engine.movesLeft) ? engine.movesLeft.slice() : [],
        status: engine.status || 'starting',
        whiteOff: Number(engine.whiteOff || 0),
        blackOff: Number(engine.blackOff || 0),
        headMoved: Number(engine.headMoved || 0),
        isFirstTurn: engine.isFirstTurn ? { white: Boolean(engine.isFirstTurn.white), black: Boolean(engine.isFirstTurn.black) } : { white: true, black: true },
        winner: engine.winner || null,
        version: Number(engine.version || 0),
        rollId: Number(engine.rollId || 0),
        startRollId: Number(engine.startRollId || 0),
        lastRollBy: engine.lastRollBy || null,
        lastStartRollBy: engine.lastStartRollBy || null,
        botNextActionAt: engine.botNextActionAt ? Number(engine.botNextActionAt) : null,
        startingRolls: engine.startingRolls ? { white: engine.startingRolls.white ?? null, black: engine.startingRolls.black ?? null } : { white: null, black: null },
        readyToStart: engine.readyToStart ? { white: Boolean(engine.readyToStart.white), black: Boolean(engine.readyToStart.black) } : { white: false, black: false },
        lastMove: engine.lastMove || null,
        turnMoves: Array.isArray(engine.turnMoves) ? engine.turnMoves.slice() : [],
        started_at: engine.startedAt || null
    };
}

function bgApplyVisualStepToEngine(visualEngine, step) {
    if (!visualEngine || !step || !step.player) return;
    const player = step.player;
    const from = step.from;
    const to = step.to;

    if (from === 'off') {
        if (player === 'white') visualEngine.whiteOff = Math.max(0, Number(visualEngine.whiteOff || 0) - 1);
        else visualEngine.blackOff = Math.max(0, Number(visualEngine.blackOff || 0) - 1);
    } else {
        const fIdx = Number(from);
        const fCell = visualEngine.board[fIdx];
        if (fCell && fCell.count > 0) {
            fCell.count -= 1;
            if (fCell.count <= 0) visualEngine.board[fIdx] = null;
        }
    }

    if (to === 'off') {
        if (player === 'white') visualEngine.whiteOff = Math.min(15, Number(visualEngine.whiteOff || 0) + 1);
        else visualEngine.blackOff = Math.min(15, Number(visualEngine.blackOff || 0) + 1);
    } else {
        const tIdx = Number(to);
        const tCell = visualEngine.board[tIdx];
        if (!tCell || tCell.count <= 0) {
            visualEngine.board[tIdx] = { player, count: 1 };
        } else {
            tCell.count += 1;
        }
    }
}

function bgExpandStepToSegments(step) {
    if (!step) return [];
    const dice = Array.isArray(step.dice) ? step.dice.map(Number).filter(d => Number.isFinite(d) && d > 0) : [];
    if (dice.length <= 1) {
        return [step];
    }

    const pauseMs = 120;
    if (!step.isUndo) {
        const segments = [];
        let cur = Number(step.from);
        if (!Number.isFinite(cur)) return [step];
        for (let i = 0; i < dice.length; i++) {
            const isLast = i === dice.length - 1;
            const next = (isLast && step.to === 'off') ? 'off' : ((cur - dice[i] + 24) % 24);
            segments.push({
                from: cur,
                to: next,
                player: step.player,
                isUndo: false,
                isCompoundSegment: true,
                pauseAfterMs: isLast ? 0 : pauseMs
            });
            cur = next;
        }
        if (String(cur) !== String(step.to)) {
            return [step];
        }
        return segments;
    }

    const origFrom = Number(step.to);
    if (!Number.isFinite(origFrom)) return [step];
    const forward = [];
    let cur = origFrom;
    for (let i = 0; i < dice.length; i++) {
        const isLast = i === dice.length - 1;
        const next = (isLast && step.from === 'off') ? 'off' : ((cur - dice[i] + 24) % 24);
        forward.push({ from: cur, to: next });
        cur = next;
    }
    if (String(cur) !== String(step.from)) {
        return [step];
    }
    const undoSegments = [];
    for (let j = forward.length - 1; j >= 0; j--) {
        const isLastRev = j === 0;
        undoSegments.push({
            from: forward[j].to,
            to: forward[j].from,
            player: step.player,
            isUndo: true,
            isCompoundSegment: true,
            pauseAfterMs: isLastRev ? 0 : pauseMs
        });
    }
    return undoSegments;
}

const _bgDragState = {
    tracking: false,
    active: false,
    pointerId: null,
    fromIndex: null,
    startX: 0,
    startY: 0,
    hoverTarget: null,
    ghostEl: null
};

function bgEscapeHtml(value) {
    if (typeof window.safeHTML === 'function') {
        return window.safeHTML(value == null ? '' : String(value));
    }
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function bgHaptic(type = 'impact', detail = 'light') {
    if (typeof window.triggerHaptic === 'function') {
        window.triggerHaptic(type, detail);
    } else if (window.ThemeManager && typeof window.ThemeManager.triggerHaptic === 'function') {
        window.ThemeManager.triggerHaptic(type, detail);
    }
}

function bgIsReducedMotion() {
    try {
        if (document.body?.classList?.contains('no-animations')) return true;
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return true;
    } catch (e) {
        // ignore in mock environments
    }
    return false;
}

function bgIsLowEndMode() {
    try {
        if (document.body?.classList?.contains('low-end-mode')) return true;
        if (window.ThemeManager?.settings?.lowEndMode) return true;
    } catch (e) {
        // ignore in mock environments
    }
    return false;
}

function bgPlayerDisplayName(player, fallback = 'Игрок') {
    if (!player) return fallback;
    const raw = player.display_name || player.custom_name || player.first_name || player.username || fallback;
    return String(raw).trim() || fallback;
}

function bgRenderPlayerAvatar(player, isMe = false) {
    if (!player) {
        return `<div class="bg-avatar bg-avatar-fallback ${isMe ? 'is-me' : ''}"><span>${isMe ? 'В' : 'С'}</span></div>`;
    }
    const photoUrl = player.photo_url || player.avatar_url || '';
    if (typeof photoUrl === 'string' && /^https?:\/\//i.test(photoUrl.trim())) {
        const safeUrl = bgEscapeHtml(photoUrl.trim());
        const initial = bgEscapeHtml(bgPlayerDisplayName(player).charAt(0).toUpperCase() || '?');
        return `
            <div class="bg-avatar ${isMe ? 'is-me' : ''}">
                <img src="${safeUrl}" alt="" onerror="this.style.display='none';">
                <span class="bg-avatar-initial">${initial}</span>
            </div>
        `;
    }
    if (player.avatar_emoji) {
        return `<div class="bg-avatar bg-avatar-fallback ${isMe ? 'is-me' : ''}"><span>${bgEscapeHtml(player.avatar_emoji)}</span></div>`;
    }
    const name = bgPlayerDisplayName(player);
    const initial = bgEscapeHtml(name.charAt(0).toUpperCase() || '?');
    return `<div class="bg-avatar bg-avatar-fallback ${isMe ? 'is-me' : ''}"><span>${initial}</span></div>`;
}

function bgShowHintToast(message, durationMs = 2400) {
    if (!message) return;
    window._bgToastText = String(message);
    const toastEl = typeof document.getElementById === 'function' ? document.getElementById('bg-board-toast') : null;
    if (toastEl) {
        toastEl.textContent = window._bgToastText;
        toastEl.classList?.add?.('visible');
    }
    if (window._bgToastTimer) {
        clearTimeout(window._bgToastTimer);
    }
    window._bgToastTimer = setTimeout(() => {
        window._bgToastText = '';
        const currentEl = typeof document.getElementById === 'function' ? document.getElementById('bg-board-toast') : null;
        if (currentEl) {
            currentEl.classList?.remove?.('visible');
        }
        window._bgToastTimer = null;
    }, durationMs);
}

function bgPointDisplayNumber(index, myColor) {
    if (index === 'off') return 'ДОМ';
    const numIdx = Number(index);
    if (!Number.isFinite(numIdx) || numIdx < 0 || numIdx > 23) return '';
    // Display point numbers along the player's movement path (0..23 or 1..24)
    const offset = window._bgPointNumbering === '0' ? 0 : 1;
    if (myColor === 'white') {
        return String(((23 - numIdx + 24) % 24) + offset);
    }
    return String(((11 - numIdx + 24) % 24) + offset);
}

function bgFormatLastMoveSummary(lastMove, myColor) {
    if (!lastMove) return '';
    if (lastMove.to === 'pass') {
        const rolled = Array.isArray(lastMove.rolledDice) && lastMove.rolledDice.length > 0
            ? ` (${lastMove.rolledDice.join('+')})`
            : '';
        return `пас${rolled}`;
    }

    const steps = Array.isArray(lastMove.steps) && lastMove.steps.length > 0
        ? lastMove.steps
        : [{ from: lastMove.from, to: lastMove.to, dice: lastMove.dice || [] }];

    const lastStep = steps[steps.length - 1];
    const fromNum = bgPointDisplayNumber(steps[0].from, myColor);
    const toLabel = lastStep.to === 'off' ? 'дом' : bgPointDisplayNumber(lastStep.to, myColor);
    const allDice = steps.flatMap(s => Array.isArray(s.dice) ? s.dice : []);
    const diceStr = allDice.length > 0 ? ` (${allDice.join('+')})` : '';
    return `${fromNum}→${toLabel}${diceStr}`;
}

function bgComputeDiceStates(dice, movesLeft, dieColor = 'white') {
    const allDice = Array.isArray(dice) ? dice.map(Number) : [];
    const remaining = Array.isArray(movesLeft) ? movesLeft.map(Number) : [];
    const remainingPool = remaining.slice();
    const color = dieColor === 'black' ? 'black' : 'white';

    return allDice.map(value => {
        const poolIdx = remainingPool.indexOf(value);
        if (poolIdx !== -1) {
            remainingPool.splice(poolIdx, 1);
            return { value, used: false, color };
        }
        return { value, used: true, color };
    });
}

function bgSyncOrientationClass(wrapper) {
    if (!wrapper || !wrapper.classList) return;
    // Never force a 3-column desktop/landscape grid on a narrow portrait phone screen
    let isTrueLandscapeViewport = false;
    try {
        const w = Number(window.innerWidth || 0);
        const h = Number(window.innerHeight || 0);
        if (w > 0 && h > 0) {
            isTrueLandscapeViewport = w > h && w >= 620 && h <= 560;
        }
    } catch (e) {
        isTrueLandscapeViewport = false;
    }

    if (isTrueLandscapeViewport) {
        wrapper.classList.add?.('bg-landscape-mode');
    } else {
        wrapper.classList.remove?.('bg-landscape-mode');
    }
    wrapper.classList.toggle?.('bg-hide-point-numbers', !window._bgShowPointNumbers);
    bgSyncThemeAttributes(wrapper);
}

function bgSyncThemeAttributes(wrapper) {
    if (!wrapper) return;
    const boardTheme = bgNormalizeBoardTheme(window._bgBoardTheme);
    const checkerTheme = bgNormalizeCheckerTheme(window._bgCheckerTheme);
    window._bgBoardTheme = boardTheme;
    window._bgCheckerTheme = checkerTheme;
    if (wrapper.dataset) {
        if (wrapper.dataset.boardTheme !== boardTheme) {
            wrapper.dataset.boardTheme = boardTheme;
        }
        if (wrapper.dataset.checkerTheme !== checkerTheme) {
            wrapper.dataset.checkerTheme = checkerTheme;
        }
    } else if (typeof wrapper.setAttribute === 'function') {
        if (wrapper.getAttribute?.('data-board-theme') !== boardTheme) {
            wrapper.setAttribute('data-board-theme', boardTheme);
        }
        if (wrapper.getAttribute?.('data-checker-theme') !== checkerTheme) {
            wrapper.setAttribute('data-checker-theme', checkerTheme);
        }
    }
}

window.render_backgammon = function (res, options = {}) {
    if (!res || !res.room) return;

    bgBindDice3DLifecycle();

    if (bgIsLowEndMode()) {
        if (window._bgDice3DInstance) {
            window.bgDisposeDice3D();
        }
    } else if (!bgIsReducedMotion()) {
        bgEnsureDice3DLoaded();
    }

    if (window._bgVisualAnimActive && !options.visualOnly) {
        if (options.fromAction && !options.preserveVisualAnim) {
            bgResetVisualPlayback();
        } else {
            window._bgDeferredRes = res;
            return;
        }
    }

    if ((_bgDragState.active || window._bgIsRolling || window._bgDiceAnimActive) && !options.force && !options.visualOnly) {
        window._bgDeferredRes = res;
        return;
    }

    window._bgLastRes = res;

    let state = res.room.game_state
        ? (typeof res.room.game_state === 'string' ? JSON.parse(res.room.game_state) : res.room.game_state)
        : null;
    const container = document.getElementById('game-area');
    if (!container) return;

    if (!state && window._bgEngine && window._bgEngine.status !== 'starting') {
        window._bgEngine.reset();
    }

    if (!window._bgEngine) {
        window._bgEngine = new BackgammonEngine();
    }

    const myIdStr = String(res.user?.id || window.globalUser?.id || window.Telegram?.WebApp?.initDataUnsafe?.user?.id || '0');
    const players = res.room.players || res.players || [];

    const meIdx = players.findIndex(p => {
        if (!p) return false;
        const pid = String(p.id || p.user_id || p);
        return pid === myIdStr;
    });

    let myColor = 'black';
    if (meIdx === 0) {
        myColor = 'white';
    } else if (meIdx === 1) {
        myColor = 'black';
    } else {
        myColor = res.is_host ? 'white' : 'black';
    }

    window._bgMyColor = myColor;
    const engine = window._bgEngine;

    const { me, opponent } = bgResolveParticipants(res, myColor);

    const prevVersion = engine.version;
    const prevLastMoveVersion = engine.lastMove?.version || 0;
    const hadMatchContext = prevVersion > 0 || Boolean(engine.matchId);
    const preVisualSnapshot = hadMatchContext ? bgCloneBoardState(engine) : null;
    const queuedItems = [];

    if (state) {
        // Protect newer local state from being overwritten by a stale poll response from the same match
        const isSameMatch = !state.matchId || !engine.matchId || state.matchId === engine.matchId;
        if (!isSameMatch) {
            bgResetVisualPlayback();
            bgResetAutoActionState();
            window._bgOppRenderedTurn = null;
            window._bgOppPreview = null;
            window._bgLastAnimatedMoveVersion = 0;
        }
        const isStalePoll = !options.fromAction &&
            isSameMatch &&
            state.status === engine.status &&
            typeof state.version === 'number' &&
            state.version < engine.version;

        const draft = window._bgDraftTurn;
        const isActiveDraft = Boolean(
            draft &&
            !options.clearDraft &&
            isSameMatch &&
            state.status === 'playing' &&
            state.turn === myColor &&
            Number(state.rollId || 0) === Number(draft.rollId || 0) &&
            Number(state.version || 0) === Number(draft.baseVersion || 0)
        );

        if (isActiveDraft) {
            // Keep local draft steps intact while polling
        } else {
            if (!options.keepDraft) {
                window._bgDraftTurn = null;
            }
            if (!isStalePoll) {
                engine.syncState(state);

                const oppColor = myColor === 'white' ? 'black' : 'white';
                const srvDraft = state.draft;
                const hasOppDraft = Boolean(
                    state.status === 'playing' &&
                    state.turn === oppColor &&
                    srvDraft &&
                    srvDraft.player === oppColor &&
                    Number(srvDraft.rollId || 0) === Number(engine.rollId || 0) &&
                    Array.isArray(srvDraft.steps)
                );

                if (hasOppDraft) {
                    const prevTurn = window._bgOppRenderedTurn;
                    const sameRoll = Boolean(prevTurn && prevTurn.matchId === engine.matchId && Number(prevTurn.rollId) === Number(engine.rollId));
                    const prevSteps = sameRoll ? (prevTurn.steps || []) : [];
                    const srvRev = Number(srvDraft.rev || 0);
                    const isStaleDraftRev = Boolean(sameRoll && srvRev < Number(prevTurn.rev || 0));

                    const newSteps = isStaleDraftRev
                        ? prevSteps.map(s => ({
                            from: Number(s.from),
                            to: s.to === 'off' ? 'off' : Number(s.to),
                            dice: Array.isArray(s.dice) ? s.dice.slice() : []
                        }))
                        : srvDraft.steps.map(s => ({
                            from: Number(s.from),
                            to: s.to === 'off' ? 'off' : Number(s.to),
                            dice: Array.isArray(s.dice) ? s.dice.map(Number) : []
                        }));

                    for (const s of newSteps) {
                        const stepRes = engine.applyLocalStep(s.from, s.to);
                        if (stepRes && Array.isArray(stepRes.diceValues) && (!s.dice || s.dice.length === 0)) {
                            s.dice = stepRes.diceValues.slice();
                        }
                    }

                    if (hadMatchContext && !options.fromAction && !isStaleDraftRev) {
                        let common = 0;
                        while (common < prevSteps.length && common < newSteps.length &&
                            prevSteps[common].from === newSteps[common].from &&
                            prevSteps[common].to === newSteps[common].to) {
                            common++;
                        }
                        for (let k = prevSteps.length - 1; k >= common; k--) {
                            const undoSegs = bgExpandStepToSegments({
                                from: prevSteps[k].to,
                                to: prevSteps[k].from,
                                player: oppColor,
                                dice: prevSteps[k].dice,
                                isUndo: true
                            });
                            for (const seg of undoSegs) {
                                queuedItems.push({ type: 'move', ...seg });
                            }
                        }
                        for (let k = common; k < newSteps.length; k++) {
                            const fwdSegs = bgExpandStepToSegments({
                                from: newSteps[k].from,
                                to: newSteps[k].to,
                                player: oppColor,
                                dice: newSteps[k].dice,
                                isUndo: false
                            });
                            for (const seg of fwdSegs) {
                                queuedItems.push({ type: 'move', ...seg });
                            }
                        }
                    }

                    const nextRendered = {
                        matchId: engine.matchId,
                        rollId: engine.rollId,
                        rev: isStaleDraftRev ? Number(prevTurn.rev || 0) : srvRev,
                        steps: newSteps
                    };
                    window._bgOppRenderedTurn = nextRendered;
                    window._bgOppPreview = nextRendered;
                } else {
                    const prevTurn = window._bgOppRenderedTurn;
                    const lm = engine.lastMove;
                    const lmVer = Number(lm?.version || 0);
                    if (
                        hadMatchContext &&
                        !options.fromAction &&
                        lmVer > 0 &&
                        lmVer > Number(window._bgLastAnimatedMoveVersion || 0) &&
                        lm.player === oppColor
                    ) {
                        if (lm.to !== 'pass' && Array.isArray(lm.steps) && lm.steps.length > 0) {
                            const prevSteps = (prevTurn && prevTurn.matchId === engine.matchId) ? (prevTurn.steps || []) : [];
                            let common = 0;
                            while (common < prevSteps.length && common < lm.steps.length &&
                                Number(prevSteps[common].from) === Number(lm.steps[common].from) &&
                                String(prevSteps[common].to) === String(lm.steps[common].to)) {
                                common++;
                            }
                            for (let k = prevSteps.length - 1; k >= common; k--) {
                                const undoSegs = bgExpandStepToSegments({
                                    from: prevSteps[k].to,
                                    to: prevSteps[k].from,
                                    player: oppColor,
                                    dice: prevSteps[k].dice,
                                    isUndo: true
                                });
                                for (const seg of undoSegs) {
                                    queuedItems.push({ type: 'move', ...seg });
                                }
                            }
                            for (let k = common; k < lm.steps.length; k++) {
                                const fwdSegs = bgExpandStepToSegments({
                                    from: Number(lm.steps[k].from),
                                    to: lm.steps[k].to === 'off' ? 'off' : Number(lm.steps[k].to),
                                    player: oppColor,
                                    dice: Array.isArray(lm.steps[k].dice) ? lm.steps[k].dice.map(Number) : [],
                                    isUndo: false
                                });
                                for (const seg of fwdSegs) {
                                    queuedItems.push({ type: 'move', ...seg });
                                }
                            }
                            if (engine.turn !== oppColor || engine.status === 'finished') {
                                queuedItems.push({ type: 'turn_complete' });
                            }
                        }
                        window._bgLastAnimatedMoveVersion = lmVer;
                        if (engine.status === 'playing' && engine.turn === oppColor && Array.isArray(lm.steps)) {
                            const botRendered = {
                                matchId: engine.matchId,
                                rollId: engine.rollId,
                                rev: 0,
                                steps: lm.steps.map(s => ({
                                    from: Number(s.from),
                                    to: s.to === 'off' ? 'off' : Number(s.to),
                                    dice: Array.isArray(s.dice) ? s.dice.map(Number) : []
                                }))
                            };
                            window._bgOppRenderedTurn = botRendered;
                            window._bgOppPreview = botRendered;
                        } else {
                            window._bgOppRenderedTurn = null;
                            window._bgOppPreview = null;
                        }
                    } else if (!hadMatchContext && !options.fromAction) {
                        if (lmVer > 0) window._bgLastAnimatedMoveVersion = lmVer;
                        if (engine.status === 'playing' && engine.turn === oppColor && lm?.player === oppColor && Array.isArray(lm.steps)) {
                            const initRendered = {
                                matchId: engine.matchId,
                                rollId: engine.rollId,
                                rev: 0,
                                steps: lm.steps.map(s => ({
                                    from: Number(s.from),
                                    to: s.to === 'off' ? 'off' : Number(s.to),
                                    dice: Array.isArray(s.dice) ? s.dice.map(Number) : []
                                }))
                            };
                            window._bgOppRenderedTurn = initRendered;
                            window._bgOppPreview = initRendered;
                        } else {
                            window._bgOppRenderedTurn = null;
                            window._bgOppPreview = null;
                        }
                    } else if (engine.turn !== oppColor) {
                        window._bgOppRenderedTurn = null;
                        window._bgOppPreview = null;
                    }
                }
            }
        }
    }

    const isMyTurn = engine.turn === myColor;
    const isStarting = engine.status === 'starting';

    if (!isMyTurn && window._bgSelectedPoint !== null) {
        window._bgSelectedPoint = null;
    }

    if (window._bgSelectedPoint !== null && isMyTurn) {
        const stillValid = bgGetCachedLegalMoveDetails(engine, window._bgSelectedPoint).size > 0;
        if (!stillValid) {
            window._bgSelectedPoint = null;
        }
    }

    if (!state || (state.status === 'setup' && window._bgEngine.status !== 'playing')) {
        bgResetVisualPlayback();
        bgResetAutoActionState();
        window._bgOppRenderedTurn = null;
        window._bgOppPreview = null;
        window._bgLastAnimatedMoveVersion = 0;
        window._bgLastRenderSignature = '';
        bgClearBotPollTimer();
        renderBgSetup(container, res.is_host, players);
        return;
    }

    const rollKey = engine.rollId > 0 ? `${engine.matchId || ''}:r:${engine.rollId}` : '';
    const startRollKey = engine.startRollId > 0 ? `${engine.matchId || ''}:s:${engine.startRollId}` : '';

    if (!hadMatchContext && !options.fromAction) {
        if (rollKey) window._bgLastAnimatedRollKey = rollKey;
        if (startRollKey) window._bgLastAnimatedStartRollKey = startRollKey;
    }

    const shouldAnimateIncomingRoll =
        !window._bgIsRolling &&
        Boolean(rollKey) &&
        rollKey !== window._bgLastAnimatedRollKey &&
        engine.status === 'playing' &&
        Array.isArray(engine.dice) &&
        engine.dice.length >= 2;

    const shouldAnimateIncomingStartRoll =
        !window._bgIsRolling &&
        Boolean(startRollKey) &&
        startRollKey !== window._bgLastAnimatedStartRollKey &&
        engine.status === 'starting' &&
        Boolean(engine.lastStartRollBy) &&
        Boolean(engine.startingRolls?.[engine.lastStartRollBy]);

    if (shouldAnimateIncomingRoll && rollKey) {
        const rollerColor = (engine.lastRollBy === 'black' || engine.lastRollBy === 'white')
            ? engine.lastRollBy
            : (engine.turn === 'black' ? 'black' : 'white');
        queuedItems.push({
            type: 'roll',
            mode: 'playing',
            rollKey,
            values: [Number(engine.dice[0]), Number(engine.dice[1])],
            fromSide: engine.lastRollBy === myColor ? 'me' : 'opponent',
            dieColors: [rollerColor, rollerColor],
            diceStates: bgComputeDiceStates(engine.dice, engine.movesLeft, rollerColor)
        });
    } else if (shouldAnimateIncomingStartRoll && startRollKey) {
        const rollerColor = engine.lastStartRollBy;
        const rolledVal = Number(engine.startingRolls?.[rollerColor] || 0);
        if (rolledVal >= 1 && rolledVal <= 6) {
            queuedItems.push({
                type: 'roll',
                mode: 'starting',
                rollKey: startRollKey,
                values: [rolledVal],
                fromSide: rollerColor === myColor ? 'me' : 'opponent',
                dieColors: [rollerColor]
            });
        }
    }

    if (queuedItems.length > 0 && preVisualSnapshot) {
        window._bgVisualQueue.push(...queuedItems);
        bgRunVisualQueue(container, preVisualSnapshot, {
            engine,
            res,
            myColor,
            isMyTurn,
            isStarting,
            me,
            opponent
        });
        bgScheduleBotPollIfNeeded(engine, res, myColor, opponent);
        return;
    }

    renderBgBoard(container, engine, res, myColor, isMyTurn, isStarting, me, opponent, {
        force: Boolean(options.force),
        shouldAnimateIncomingRoll,
        shouldAnimateIncomingStartRoll,
        rollKey,
        startRollKey
    });

    bgScheduleBotPollIfNeeded(engine, res, myColor, opponent);
};

function bgClearBotPollTimer() {
    if (window._bgBotPollTimer) {
        clearTimeout(window._bgBotPollTimer);
        window._bgBotPollTimer = null;
    }
}

function bgScheduleBotPollIfNeeded(engine, res, myColor, opponent) {
    bgClearBotPollTimer();
    if (!engine || engine.status === 'finished' || engine.status === 'setup') return;
    const players = res?.room?.players || res?.players || [];
    const hasBot = Boolean(opponent?.is_bot) || players.some(p => Boolean(p?.is_bot));
    const oppColor = myColor === 'white' ? 'black' : 'white';

    let shouldPollSoon = false;
    if (hasBot) {
        shouldPollSoon = Boolean(engine.botNextActionAt)
            || (engine.status === 'playing' && engine.turn === oppColor)
            || (engine.status === 'starting' && (!engine.startingRolls?.[oppColor] || (engine.startingRolls?.[myColor] && Number(engine.startingRolls[oppColor]) > Number(engine.startingRolls[myColor]))));
    } else {
        // Live 2-player multiplayer: poll faster while waiting for opponent's roll or intermediate steps
        shouldPollSoon = (engine.status === 'playing' && engine.turn === oppColor)
            || (engine.status === 'starting' && !engine.startingRolls?.[oppColor]);
    }
    if (!shouldPollSoon) return;

    let delayMs = hasBot ? 780 : 900;
    if (hasBot && engine.botNextActionAt) {
        const diff = Number(engine.botNextActionAt) - Date.now();
        delayMs = Math.max(260, Math.min(1150, diff + 90));
    }

    window._bgBotPollTimer = setTimeout(() => {
        window._bgBotPollTimer = null;
        if (typeof window.checkState === 'function') {
            window.checkState();
        }
    }, delayMs);
}

window.bgSyncState = async function () {
    return;
};

function renderBgSetup(container, isHost) {
    container.innerHTML = `
        <div class="bg-setup-card text-center p-4">
            <div class="display-1 mb-3 text-primary"><i class="bi bi-dice-5"></i></div>
            <h2 class="fw-bold mb-1">Длинные Нарды</h2>
            <p class="text-muted small mb-4">Классическая партия для двух игроков</p>
            ${isHost
                ? `<button class="btn btn-primary btn-lg w-100 mb-3" onclick="bgStartLocal(event)">Начать игру</button>`
                : `<div class="text-muted mb-3">Ожидание хоста...</div>`
            }
        </div>
    `;
}

window.bgStartLocal = async function (event) {
    const btn = event?.currentTarget;
    const oldText = btn ? btn.innerHTML : '';
    if (btn) {
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Запуск...';
        btn.disabled = true;
    }

    try {
        const res = await window.apiRequest({ action: 'game_action', type: 'start_game' });
        if (res && res.status !== 'error') {
            if (res.state) {
                window._bgEngine.syncState(res.state);
                if (window._bgLastRes?.room) {
                    window._bgLastRes.room.game_state = res.state;
                    window.render_backgammon(window._bgLastRes, { force: true, fromAction: true });
                }
            }
        } else {
            if (btn) {
                btn.innerHTML = oldText;
                btn.disabled = false;
            }
        }
    } catch (e) {
        if (btn) {
            btn.innerHTML = oldText;
            btn.disabled = false;
        }
    }
};

function bgBuildRenderSignature(engine, res, myColor, isMyTurn, me, opponent) {
    const playersKey = `${bgPlayerDisplayName(me)}|${bgPlayerDisplayName(opponent)}|${Boolean(res.is_host)}`;
    const diceKey = (engine.dice || []).join(',');
    const movesKey = (engine.movesLeft || []).join(',');
    const startKey = `${engine.startingRolls?.white ?? ''}:${engine.startingRolls?.black ?? ''}:${Boolean(engine.readyToStart?.white)}:${Boolean(engine.readyToStart?.black)}`;
    const lastMoveKey = engine.lastMove ? `${engine.lastMove.version}:${engine.lastMove.from}:${engine.lastMove.to}` : '';
    const rollFacesKey = window._bgIsRolling ? window._bgRollingFaces.join(',') : '';
    const oppDraftKey = window._bgOppPreview ? `${window._bgOppPreview.rollId}:${window._bgOppPreview.rev}:${window._bgOppPreview.steps?.length || 0}` : '';
    return [
        engine.matchId || '',
        engine.version,
        engine.status,
        engine.turn,
        myColor,
        isMyTurn ? '1' : '0',
        window._bgSelectedPoint ?? 'none',
        window._bgIsRolling ? 'R' : 'S',
        rollFacesKey,
        window._bgIsApplyingMove ? 'M' : 'I',
        window._bgShowPointNumbers ? 'N1' : 'N0',
        window._bgPointNumbering,
        bgNormalizeBoardTheme(window._bgBoardTheme),
        bgNormalizeCheckerTheme(window._bgCheckerTheme),
        window._bgRulesOpen ? 'H1' : 'H0',
        window._bgMenuScreen || 'root',
        diceKey,
        movesKey,
        startKey,
        lastMoveKey,
        oppDraftKey,
        playersKey
    ].join('|');
}

function renderBgBoard(container, engine, res, myColor, isMyTurn, isStarting, me, opponent, renderOpts = {}) {
    let wrapper = container.querySelector('.bg-wrapper');
    if (!wrapper) {
        wrapper = document.createElement('div');
        wrapper.className = 'bg-wrapper';
        wrapper.id = 'bg-wrapper';
        wrapper.innerHTML = `
            <div class="bg-nav-header"></div>
            <div class="bg-board-container"></div>
            <div class="bg-player-section"></div>
            <div id="bg-game-menu" class="bg-menu-overlay" onclick="bgToggleMenu()"></div>
            <div id="bg-finish-modal" class="bg-menu-overlay" onclick="bgCloseFinishModal()"></div>
            <div class="bg-controls"></div>
            <div class="bg-anim-layer" id="bg-anim-layer" aria-hidden="true"></div>
        `;
        try {
            const savedNums = localStorage.getItem('bg_show_point_numbers');
            if (savedNums === '0') {
                window._bgShowPointNumbers = false;
            }
        } catch (e) {
            // ignore storage errors
        }

        container.innerHTML = '';
        container.appendChild(wrapper);
        bgBindBoardInteractions(wrapper);
    }

    bgSyncOrientationClass(wrapper);

    const signature = bgBuildRenderSignature(engine, res, myColor, isMyTurn, me, opponent);
    const navHeader = wrapper.querySelector('.bg-nav-header');
    const boardContainer = wrapper.querySelector('.bg-board-container');
    const playerSection = wrapper.querySelector('.bg-player-section');
    const menuOverlay = wrapper.querySelector('#bg-game-menu') || wrapper.querySelector('.bg-menu-overlay');
    const finishModal = wrapper.querySelector('#bg-finish-modal');
    const controls = wrapper.querySelector('.bg-controls');

    const hasBoardMounted = Boolean(
        boardContainer && (
            boardContainer._bgDom?.stageEl?.parentNode === boardContainer ||
            boardContainer.firstElementChild ||
            boardContainer.innerHTML
        )
    );
    if (!renderOpts.force && signature === window._bgLastRenderSignature && hasBoardMounted) {
        if (!renderOpts.visualOnly && !renderOpts.skipAnimations) {
            bgScheduleAutoTurnActions(engine, myColor, isMyTurn ? bgGetCachedMovablePoints(engine).length > 0 : false);
        }
        return;
    }
    window._bgLastRenderSignature = signature;

    const isFlipped = myColor === 'black';

    let tlIndices = [12, 13, 14, 15, 16, 17];
    let trIndices = [18, 19, 20, 21, 22, 23];
    let blIndices = [11, 10, 9, 8, 7, 6];
    let brIndices = [5, 4, 3, 2, 1, 0];

    if (isFlipped) {
        tlIndices = [0, 1, 2, 3, 4, 5];
        trIndices = [6, 7, 8, 9, 10, 11];
        blIndices = [23, 22, 21, 20, 19, 18];
        brIndices = [17, 16, 15, 14, 13, 12];
    }

    const hasIRolled = Boolean(isStarting && engine.startingRolls && engine.startingRolls[myColor]);
    const bothRolled = Boolean(isStarting && engine.startingRolls && engine.startingRolls.white && engine.startingRolls.black);
    const isTieRoll = Boolean(bothRolled && Number(engine.startingRolls.white) === Number(engine.startingRolls.black));
    const startingWinner = bothRolled && !isTieRoll
        ? (Number(engine.startingRolls.white) > Number(engine.startingRolls.black) ? 'white' : 'black')
        : null;
    const iWonStartingRoll = startingWinner === myColor;

    const movablePoints = isMyTurn ? bgGetCachedMovablePoints(engine) : [];
    const hasMovesAvailable = movablePoints.length > 0;
    const selectedMoveDetails = window._bgSelectedPoint !== null ? bgGetCachedLegalMoveDetails(engine, window._bgSelectedPoint) : new Map();
    const selectedMoves = Array.from(selectedMoveDetails.keys());
    const canBearOffActive = window._bgSelectedPoint !== null && isMyTurn && selectedMoves.includes('off');

    const myColorName = bgGetColorLabel(myColor);
    const opponentColor = myColor === 'white' ? 'black' : 'white';
    const opponentColorName = bgGetColorLabel(opponentColor);

    const myOff = myColor === 'white' ? Number(engine.whiteOff || 0) : Number(engine.blackOff || 0);
    const opponentOff = opponentColor === 'white' ? Number(engine.whiteOff || 0) : Number(engine.blackOff || 0);
    const myPips = typeof engine.getPipCount === 'function' ? engine.getPipCount(myColor) : 0;
    const opponentPips = typeof engine.getPipCount === 'function' ? engine.getPipCount(opponentColor) : 0;
    const myInBearOff = myOff > 0 || (myPips <= 90 && typeof engine.canBearOff === 'function' && engine.canBearOff(myColor));
    const oppInBearOff = opponentOff > 0 || (opponentPips <= 90 && typeof engine.canBearOff === 'function' && engine.canBearOff(opponentColor));

    const opponentNameSafe = bgEscapeHtml(bgPlayerDisplayName(opponent, 'Соперник'));
    const meRawName = bgPlayerDisplayName(me, 'Вы');
    const meNameSafe = bgEscapeHtml(meRawName === 'Вы' ? 'Вы' : `${meRawName} (Вы)`);

    const lastMove = engine.lastMove || window._bgLastMove;
    const lastMoveSummary = bgFormatLastMoveSummary(lastMove, myColor);
    const hasDraftSteps = Boolean(window._bgDraftTurn && Array.isArray(window._bgDraftTurn.steps) && window._bgDraftTurn.steps.length > 0);
    const showOpponentLastMove = Boolean(lastMove && lastMove.player === opponentColor && !hasDraftSteps);
    const oppLastMoveSources = new Set();
    const oppLastMoveTargets = new Set();
    if (showOpponentLastMove && lastMove.to !== 'pass') {
        const moveSteps = Array.isArray(lastMove.steps) && lastMove.steps.length > 0
            ? lastMove.steps
            : [{ from: lastMove.from, to: lastMove.to }];
        for (const s of moveSteps) {
            if (typeof s.from === 'number' && Number.isFinite(s.from)) {
                oppLastMoveSources.add(s.from);
            }
            if (typeof s.to === 'number' && Number.isFinite(s.to)) {
                oppLastMoveTargets.add(s.to);
            }
        }
    }
    const lastMoveHighlights = { oppLastMoveSources, oppLastMoveTargets };

    const activeDiceColor = (engine.turn === 'black' || engine.turn === 'white')
        ? engine.turn
        : (engine.lastRollBy === 'black' ? 'black' : 'white');
    const diceStates = bgComputeDiceStates(engine.dice, engine.movesLeft, activeDiceColor);
    const isDoublesStrip = diceStates.length === 4;
    const dicePillsHtml = (engine.status === 'playing' && diceStates.length > 0)
        ? `<div class="bg-player-dice-strip ${isDoublesStrip ? 'is-doubles' : ''}" aria-label="Кости текущего хода">
            ${diceStates.map(d => `<span class="bg-mini-die is-${d.color} ${d.used ? 'is-used' : 'is-active'}">${d.value}</span>`).join('')}
           </div>`
        : '';

    // 1. Update Top Header (Opponent Card + Utility Buttons)
    if (navHeader) {
        bgSetCachedInnerHtml(navHeader, `
            <div class="bg-header-bar">
                <div class="bg-player-card island ${!isMyTurn && engine.status === 'playing' ? 'bg-turn-active' : ''}" onclick="bgToggleMenu()">
                    <div class="bg-avatar-wrap">
                        ${bgRenderPlayerAvatar(opponent, false)}
                        ${!isMyTurn && engine.status === 'playing' ? '<div class="bg-turn-dot"></div>' : ''}
                    </div>
                    <div class="bg-player-meta">
                        <div class="bg-player-name-row">
                            <span class="bg-player-name">${opponentNameSafe}</span>
                            ${opponent?.is_bot ? '<span class="bg-bot-badge"><i class="bi bi-robot"></i>Бот</span>' : ''}
                            <span class="bg-color-tag is-${opponentColor}">
                                <span class="bg-checker-dot is-${opponentColor}"></span>${opponentColorName}
                            </span>
                        </div>
                        <div class="bg-player-score">
                            <span class="bg-pips-text" data-bg-pips-color="${opponentColor}">До финиша: <b>${opponentPips}</b></span>
                            ${!isMyTurn && engine.status === 'playing' ? '<span class="bg-meta-sep">·</span><span class="bg-turn-tag">Ходит</span>' : ''}
                        </div>
                    </div>
                </div>

                <div class="bg-header-actions">
                    <button type="button" class="bg-icon-btn ${window._bgRulesOpen ? 'active' : ''}" onclick="bgToggleRulesModal(event)" aria-label="Правила игры" title="Правила длинных нард">
                        <i class="bi bi-question-lg"></i>
                    </button>
                    <button type="button" class="bg-icon-btn" onclick="bgToggleMenu()" aria-label="Меню игры" title="Меню игры">
                        <i class="bi bi-three-dots-vertical"></i>
                    </button>
                </div>
            </div>
        `);
    }

    // 2. Update Board Container via persistent DOM skeleton + targeted patch
    const bearOffDiceUsed = canBearOffActive ? formatDiceUsed(selectedMoveDetails.get('off')) : '';

    if (boardContainer) {
        const boardDom = bgEnsureBoardSkeleton(boardContainer, {
            isFlipped,
            myColor,
            opponentColor,
            tlIndices,
            trIndices,
            blIndices,
            brIndices
        });
        bgPatchBoardSkeleton(boardDom, {
            engine,
            isFlipped,
            myColor,
            opponentColor,
            tlIndices,
            trIndices,
            blIndices,
            brIndices,
            isMyTurn,
            isStarting,
            hasIRolled,
            bothRolled,
            isTieRoll,
            iWonStartingRoll,
            diceStates,
            activeDiceColor,
            movablePoints,
            selectedMoveDetails,
            canBearOffActive,
            bearOffDiceUsed,
            myOff,
            opponentOff,
            lastMoveHighlights,
            hideSettledDice: Boolean(renderOpts.hideSettledDice)
        });
    }

    // 3. Update Bottom Player Section (My Info + Remaining Dice Chips)
    if (playerSection) {
        bgSetCachedInnerHtml(playerSection, `
            <div class="bg-player-card footer-island ${isMyTurn && engine.status === 'playing' ? 'bg-turn-active' : ''}">
                <div class="bg-avatar-wrap">
                    ${bgRenderPlayerAvatar(me, true)}
                    ${isMyTurn && engine.status === 'playing' ? '<div class="bg-turn-dot"></div>' : ''}
                </div>
                <div class="bg-player-meta">
                    <div class="bg-player-name-row">
                        <span class="bg-player-name">${meNameSafe}</span>
                        <span class="bg-color-tag is-${myColor}">
                            <span class="bg-checker-dot is-${myColor}"></span>${myColorName}
                        </span>
                    </div>
                    <div class="bg-player-score">
                        <span class="bg-pips-text" data-bg-pips-color="${myColor}">До финиша: <b>${myPips}</b></span>
                        ${isMyTurn && engine.status === 'playing' ? '<span class="bg-meta-sep">·</span><b class="bg-turn-tag-me">Ваш ход</b>' : ''}
                    </div>
                </div>
                ${isMyTurn && engine.status === 'playing' ? dicePillsHtml : ''}
            </div>
        `);
    }

    // 4. Update Menu, Rules & Finish Modals
    if (menuOverlay) {
        const isMenuActive = menuOverlay.classList?.contains?.('active');
        bgSetCachedInnerHtml(menuOverlay, renderBgMenuOverlayContent(res, myColorName));
        if (isMenuActive || window._bgRulesOpen) {
            menuOverlay.classList?.add?.('active');
        }
    }

    if (finishModal) {
        if (engine.status === 'finished') {
            const finishKey = `${engine.matchId || ''}:${engine.winner || ''}:${engine.whiteOff}:${engine.blackOff}`;
            if (window._bgFinishModalDismissedKey !== finishKey && !window._bgFinishModalOpen) {
                window._bgFinishModalOpen = true;
            }
            bgSetCachedInnerHtml(finishModal, renderBgFinishModalContent(engine, res, myColor));
            finishModal.classList?.toggle?.('active', Boolean(window._bgFinishModalOpen));
        } else {
            window._bgFinishModalOpen = false;
            finishModal.classList?.remove?.('active');
            bgSetCachedInnerHtml(finishModal, '');
        }
    }

    // 5. Update Bottom Action Controls
    const turnMessage = getBackgammonStatusText({
        engine,
        isMyTurn,
        isStarting,
        myColorName,
        opponentColorName,
        hasMovesAvailable
    });

    if (controls) {
        bgSetCachedInnerHtml(controls, renderBgControlsContent({
            engine,
            res,
            myColor,
            isMyTurn,
            isStarting,
            hasIRolled,
            bothRolled,
            isTieRoll,
            iWonStartingRoll,
            canBearOffActive,
            hasMovesAvailable,
            selectedMoveDetails,
            turnMessage
        }));
    }

    if (renderOpts.visualOnly) {
        if (!renderOpts.hideSettledDice) {
            bgSyncSettledWebGLDice(wrapper, engine, diceStates);
        }
        return;
    }

    if (renderOpts.skipAnimations) {
        bgSyncSettledWebGLDice(wrapper, engine, diceStates);
        return;
    }

    // 6. Trigger 3D physics dice animation for incoming opponent/bot rolls, or keep settled WebGL dice
    if (renderOpts.shouldAnimateIncomingRoll && renderOpts.rollKey) {
        window._bgLastAnimatedRollKey = renderOpts.rollKey;
        const rolledValues = [Number(engine.dice[0]), Number(engine.dice[1])];
        const fromSide = engine.lastRollBy === myColor ? 'me' : 'opponent';
        const rollerColor = (engine.lastRollBy === 'black' || engine.lastRollBy === 'white')
            ? engine.lastRollBy
            : activeDiceColor;
        bgPlay3DDiceLanding(wrapper, rolledValues, {
            fromSide,
            mode: 'playing',
            dieColors: [rollerColor, rollerColor],
            keepSettledWebGL: true,
            settledDiceStates: diceStates
        });
    } else if (renderOpts.shouldAnimateIncomingStartRoll && renderOpts.startRollKey) {
        window._bgLastAnimatedStartRollKey = renderOpts.startRollKey;
        const rollerColor = engine.lastStartRollBy;
        const rolledVal = Number(engine.startingRolls?.[rollerColor] || 0);
        if (rolledVal >= 1 && rolledVal <= 6) {
            const fromSide = rollerColor === myColor ? 'me' : 'opponent';
            bgPlay3DDiceLanding(wrapper, [rolledVal], {
                fromSide,
                mode: 'starting',
                dieColors: [rollerColor]
            });
        }
    } else {
        bgSyncSettledWebGLDice(wrapper, engine, diceStates);
    }

    // 8. Schedule automated turn actions (auto-pass when no legal moves, auto-roll when enabled)
    bgScheduleAutoTurnActions(engine, myColor, hasMovesAvailable);
}

function bgEngineMoveCacheKey(engine) {
    if (!engine || engine.status !== 'playing' || !Array.isArray(engine.movesLeft) || engine.movesLeft.length === 0) {
        return '';
    }
    let boardKey = '';
    const board = engine.board;
    for (let i = 0; i < 24; i++) {
        const c = board[i];
        if (c && c.count > 0) {
            boardKey += `${i}${c.player === 'white' ? 'w' : 'b'}${c.count}.`;
        }
    }
    const ft = engine.isFirstTurn;
    const ftKey = ft ? `${ft.white ? 1 : 0}${ft.black ? 1 : 0}` : '00';
    return `${engine.turn}|${engine.headMoved || 0}|${engine.whiteOff || 0}|${engine.blackOff || 0}|${ftKey}|${engine.movesLeft.join(',')}|${boardKey}`;
}

function bgGetEngineMoveCache(engine) {
    const key = bgEngineMoveCacheKey(engine);
    if (!key) return null;
    if (!engine._bgUiMoveCache || engine._bgUiMoveCache.key !== key) {
        engine._bgUiMoveCache = {
            key,
            movablePoints: null,
            detailsByPoint: new Map()
        };
    }
    return engine._bgUiMoveCache;
}

function bgGetCachedLegalMoveDetails(engine, fromIndex) {
    if (!engine || fromIndex === null || fromIndex === undefined) return new Map();
    const cache = bgGetEngineMoveCache(engine);
    if (!cache) return engine.getLegalMoveDetails(fromIndex);
    const idx = Number(fromIndex);
    if (cache.detailsByPoint.has(idx)) {
        return cache.detailsByPoint.get(idx);
    }
    const details = engine.getLegalMoveDetails(idx);
    cache.detailsByPoint.set(idx, details);
    return details;
}

function bgGetCachedMovablePoints(engine) {
    if (!engine) return [];
    const cache = bgGetEngineMoveCache(engine);
    if (!cache) return engine.getMovablePoints();
    if (cache.movablePoints === null) {
        cache.movablePoints = engine.getMovablePoints();
    }
    return cache.movablePoints;
}

function bgSetCachedInnerHtml(el, html) {
    if (!el) return false;
    const next = String(html || '');
    if (el._bgLastHtml === next) return false;
    el.innerHTML = next;
    el._bgLastHtml = next;
    return true;
}

function bgToggleClassIfChanged(el, cls, active) {
    if (!el || !el.classList || !cls) return;
    const want = Boolean(active);
    const has = Boolean(el.classList.contains(cls));
    if (has !== want) {
        el.classList.toggle(cls, want);
    }
}

function bgRenderPointSkeletons(indices, isTop, myHeadIdx) {
    const pointTriangleClass = isTop ? 'bg-point-top' : 'bg-point-bottom';
    return indices.map(i => {
        const pointColorClass = (i % 2 === 0) ? 'bg-color-dark' : 'bg-color-light';
        const headClass = i === myHeadIdx ? 'bg-head-point' : '';
        return `
        <div class="bg-point-wrapper ${headClass}"
             onclick="bgPointClick(${i})"
             data-id="${i}"
             data-bg-point="${i}"
             data-player=""
             data-count="0">
            <div class="bg-point-scallop"></div>
            <div class="bg-point ${pointTriangleClass} ${pointColorClass}"></div>
            <div class="checkers-container"></div>
        </div>`;
    }).join('');
}

function bgEnsureBoardSkeleton(boardContainer, { isFlipped, myColor, opponentColor, tlIndices, trIndices, blIndices, brIndices }) {
    const existing = boardContainer._bgDom;
    if (
        existing &&
        existing.flipped === isFlipped &&
        existing.stageEl &&
        existing.stageEl.parentNode === boardContainer
    ) {
        return existing;
    }

    const myHeadIdx = myColor === 'white' ? 23 : 11;
    boardContainer.innerHTML = `
        <div class="bg-board-stage" data-bg-flipped="${isFlipped ? '1' : '0'}">
            <div class="bg-board-rail bg-rail-top">
                <div class="bg-rail-half" data-bg-rail="tl"></div>
                <div class="bg-rail-bar"></div>
                <div class="bg-rail-half" data-bg-rail="tr"></div>
                <div class="bg-rail-tray">СБРОС</div>
            </div>

            <div class="bg-board-main-row">
                <div class="bg-board" id="bg-board-surface" onclick="bgBoardSurfaceClick(event)">
                    <div class="bg-board-half bg-half-left">
                        <div class="bg-row top-row d-flex">
                            ${bgRenderPointSkeletons(tlIndices, true, myHeadIdx)}
                        </div>
                        <div class="bg-row bottom-row d-flex">
                            ${bgRenderPointSkeletons(blIndices, false, myHeadIdx)}
                        </div>
                    </div>

                    <div class="bg-board-bar">
                        <div class="bg-bar-hinge top"></div>
                        <div class="bg-bar-hinge bottom"></div>
                    </div>

                    <div class="bg-board-half bg-half-right">
                        <div class="bg-row top-row d-flex">
                            ${bgRenderPointSkeletons(trIndices, true, myHeadIdx)}
                        </div>
                        <div class="bg-row bottom-row d-flex">
                            ${bgRenderPointSkeletons(brIndices, false, myHeadIdx)}
                        </div>
                    </div>

                    <div class="bg-dice-surface"></div>
                    <div class="bg-dice-roll-stage" id="bg-dice-roll-stage" aria-hidden="true"></div>
                    <div id="bg-board-toast" class="bg-board-toast"></div>
                </div>

                <div class="bg-bearoff-tray">
                    <div class="bg-tray-slot bg-tray-opponent" data-bg-tray-color="${opponentColor}" data-off-count="-1" title="Снятые шашки соперника: 0 из 15">
                        <div class="bg-tray-label" style="display:none;"></div>
                        <div class="bg-tray-stack"></div>
                    </div>
                    <div class="bg-tray-divider"></div>
                    <div class="bg-tray-slot bg-tray-me"
                         data-bg-point="off"
                         data-bg-tray-color="${myColor}"
                         data-off-count="-1"
                         data-footer-key=""
                         onclick="bgPointClick('off')"
                         role="button"
                         aria-label="Дом для сброса ваших шашек: 0 из 15">
                        <div class="bg-tray-stack"></div>
                    </div>
                </div>
            </div>

            <div class="bg-board-rail bg-rail-bottom">
                <div class="bg-rail-half" data-bg-rail="bl"></div>
                <div class="bg-rail-bar"></div>
                <div class="bg-rail-half" data-bg-rail="br"></div>
                <div class="bg-rail-tray">ДОМ</div>
            </div>
        </div>
    `;

    const stageEl = boardContainer.querySelector('.bg-board-stage');
    const boardEl = boardContainer.querySelector('.bg-board');
    const oppTrayEl = boardContainer.querySelector('.bg-tray-opponent');
    const myTrayEl = boardContainer.querySelector('.bg-tray-me');
    const points = new Array(24);
    for (let i = 0; i < 24; i++) {
        const ptEl = boardContainer.querySelector(`[data-bg-point="${i}"]`);
        const checkersEl = ptEl?.querySelector?.('.checkers-container') || null;
        const isTop = isFlipped ? (i >= 0 && i <= 11) : (i >= 12 && i <= 23);
        points[i] = {
            el: ptEl,
            checkersEl,
            isTop,
            overlayEl: null,
            overlaySpanEl: null,
            overlayType: '',
            overlayKey: ''
        };
    }

    const dom = {
        flipped: isFlipped,
        numberingKey: '',
        stageEl,
        boardEl,
        railTL: boardContainer.querySelector('[data-bg-rail="tl"]'),
        railTR: boardContainer.querySelector('[data-bg-rail="tr"]'),
        railBL: boardContainer.querySelector('[data-bg-rail="bl"]'),
        railBR: boardContainer.querySelector('[data-bg-rail="br"]'),
        diceSurfaceEl: boardContainer.querySelector('.bg-dice-surface'),
        diceStageEl: boardContainer.querySelector('.bg-dice-roll-stage'),
        toastEl: boardContainer.querySelector('#bg-board-toast'),
        oppTrayEl,
        oppTrayLabelEl: oppTrayEl?.querySelector?.('.bg-tray-label') || null,
        oppTrayStackEl: oppTrayEl?.querySelector?.('.bg-tray-stack') || null,
        myTrayEl,
        myTrayStackEl: myTrayEl?.querySelector?.('.bg-tray-stack') || null,
        myTrayFooterEl: null,
        myTrayFooterType: '',
        myTrayBadgeSpanEl: null,
        points
    };
    boardContainer._bgDom = dom;
    return dom;
}

function bgPatchBoardSkeleton(dom, ctx) {
    if (!dom) return;
    const {
        engine,
        myColor,
        opponentColor,
        tlIndices,
        trIndices,
        blIndices,
        brIndices,
        isMyTurn,
        isStarting,
        hasIRolled,
        bothRolled,
        isTieRoll,
        iWonStartingRoll,
        diceStates,
        activeDiceColor,
        movablePoints,
        selectedMoveDetails,
        canBearOffActive,
        bearOffDiceUsed,
        myOff,
        opponentOff,
        lastMoveHighlights,
        hideSettledDice
    } = ctx;

    // 1. Rails (update only when point numbering mode changes)
    const numberingMode = window._bgPointNumbering === '0' ? '0' : '1';
    if (dom.numberingKey !== numberingMode) {
        dom.numberingKey = numberingMode;
        if (dom.railTL) dom.railTL.innerHTML = tlIndices.map(idx => `<span>${bgPointDisplayNumber(idx, myColor)}</span>`).join('');
        if (dom.railTR) dom.railTR.innerHTML = trIndices.map((idx, pos) => `<span class="${pos === 5 ? 'is-head-mark' : ''}">${pos === 5 ? `${bgPointDisplayNumber(idx, myColor)}★` : bgPointDisplayNumber(idx, myColor)}</span>`).join('');
        if (dom.railBL) dom.railBL.innerHTML = blIndices.map(idx => `<span>${bgPointDisplayNumber(idx, myColor)}</span>`).join('');
        if (dom.railBR) dom.railBR.innerHTML = brIndices.map((idx, pos) => `<span class="is-home-mark">${pos === 5 ? `${bgPointDisplayNumber(idx, myColor)}•` : bgPointDisplayNumber(idx, myColor)}</span>`).join('');
    }

    // 2. Patch 24 points incrementally (classes, checkers only when player/count changed, overlays only when changed)
    bgPatchBoardPoints(dom, engine, {
        myColor,
        isMyTurn,
        movablePoints,
        selectedMoveDetails,
        lastMoveHighlights
    });

    // 3. Patch center dice surface only when its state changed
    if (dom.diceSurfaceEl) {
        const nextSurface = bgBuildCenterBoardSurfaceState({
            engine,
            myColor,
            isMyTurn,
            isStarting,
            hasIRolled,
            bothRolled,
            isTieRoll,
            iWonStartingRoll,
            diceStates,
            activeDiceColor
        });
        const surfaceKey = `${nextSurface.className}\0${nextSurface.innerHTML}`;
        if (dom.diceSurfaceEl._bgSurfaceKey !== surfaceKey) {
            const keepHidden = Boolean(hideSettledDice) || (
                Boolean(dom.diceSurfaceEl.classList?.contains?.('is-animating-hidden')) &&
                !isStarting &&
                !window._bgIsRolling &&
                diceStates.length > 0 &&
                !bgIsLowEndMode() &&
                !bgIsReducedMotion()
            );
            dom.diceSurfaceEl.className = keepHidden
                ? `${nextSurface.className} is-animating-hidden`
                : nextSurface.className;
            dom.diceSurfaceEl.innerHTML = nextSurface.innerHTML;
            dom.diceSurfaceEl._bgSurfaceKey = surfaceKey;
        } else if (hideSettledDice) {
            bgToggleClassIfChanged(dom.diceSurfaceEl, 'is-animating-hidden', true);
        }
    }

    // 4. Patch board toast
    if (dom.toastEl) {
        const nextToast = window._bgToastText ? String(window._bgToastText) : '';
        if (dom.toastEl.textContent !== nextToast) {
            dom.toastEl.textContent = nextToast;
        }
        bgToggleClassIfChanged(dom.toastEl, 'visible', Boolean(nextToast));
    }

    // 5. Patch bear-off trays only when count or target badge changed
    if (dom.oppTrayEl) {
        const prevOppOff = Number(dom.oppTrayEl.getAttribute('data-off-count'));
        if (prevOppOff !== opponentOff) {
            dom.oppTrayEl.setAttribute('data-off-count', String(opponentOff));
            dom.oppTrayEl.setAttribute('title', `Снятые шашки соперника: ${opponentOff} из 15`);
            if (dom.oppTrayStackEl) {
                dom.oppTrayStackEl.innerHTML = renderTrayCheckers(opponentOff, opponentColor);
            }
            if (dom.oppTrayLabelEl) {
                dom.oppTrayLabelEl.textContent = opponentOff > 0 ? `${opponentOff}/15` : '';
                if (dom.oppTrayLabelEl.style) {
                    dom.oppTrayLabelEl.style.display = opponentOff > 0 ? '' : 'none';
                }
            }
        }
    }

    if (dom.myTrayEl) {
        bgToggleClassIfChanged(dom.myTrayEl, 'is-legal-bearoff', canBearOffActive);
        const prevMyOff = Number(dom.myTrayEl.getAttribute('data-off-count'));
        if (prevMyOff !== myOff) {
            dom.myTrayEl.setAttribute('data-off-count', String(myOff));
            dom.myTrayEl.setAttribute('aria-label', `Дом для сброса ваших шашек: ${myOff} из 15`);
            if (dom.myTrayStackEl) {
                dom.myTrayStackEl.innerHTML = renderTrayCheckers(myOff, myColor);
            }
        }
        const nextFooterKey = canBearOffActive
            ? `badge:${bearOffDiceUsed}`
            : (myOff > 0 ? `label:${myOff}` : '');
        const prevFooterKey = dom.myTrayEl.getAttribute('data-footer-key') || '';
        if (prevFooterKey !== nextFooterKey) {
            if (canBearOffActive) {
                if (dom.myTrayFooterEl && dom.myTrayFooterType === 'badge' && dom.myTrayBadgeSpanEl) {
                    dom.myTrayBadgeSpanEl.textContent = `+${bearOffDiceUsed}`;
                } else {
                    if (dom.myTrayFooterEl) dom.myTrayFooterEl.remove?.();
                    const strayLabel = dom.myTrayEl.querySelector?.('.bg-tray-label');
                    if (strayLabel) strayLabel.remove?.();
                    const badge = document.createElement('div');
                    badge.className = 'bg-tray-target-badge';
                    const icon = document.createElement('i');
                    icon.className = 'bi bi-box-arrow-right';
                    const span = document.createElement('span');
                    span.textContent = `+${bearOffDiceUsed}`;
                    badge.appendChild(icon);
                    badge.appendChild(span);
                    dom.myTrayEl.appendChild(badge);
                    dom.myTrayFooterEl = badge;
                    dom.myTrayFooterType = 'badge';
                    dom.myTrayBadgeSpanEl = span;
                }
            } else if (myOff > 0) {
                if (dom.myTrayFooterEl && dom.myTrayFooterType === 'label') {
                    dom.myTrayFooterEl.textContent = `${myOff}/15`;
                    if (dom.myTrayFooterEl.style) dom.myTrayFooterEl.style.display = '';
                } else {
                    if (dom.myTrayFooterEl) dom.myTrayFooterEl.remove?.();
                    let label = dom.myTrayEl.querySelector?.('.bg-tray-label');
                    if (!label) {
                        label = document.createElement('div');
                        label.className = 'bg-tray-label';
                        dom.myTrayEl.appendChild(label);
                    }
                    label.textContent = `${myOff}/15`;
                    if (label.style) label.style.display = '';
                    dom.myTrayFooterEl = label;
                    dom.myTrayFooterType = 'label';
                    dom.myTrayBadgeSpanEl = null;
                }
            } else {
                if (dom.myTrayFooterEl) {
                    dom.myTrayFooterEl.remove?.();
                    dom.myTrayFooterEl = null;
                    dom.myTrayFooterType = '';
                    dom.myTrayBadgeSpanEl = null;
                }
                const strayLabel = dom.myTrayEl.querySelector?.('.bg-tray-label');
                if (strayLabel) strayLabel.remove?.();
            }
            dom.myTrayEl.setAttribute('data-footer-key', nextFooterKey);
        }
    }
}

function renderTrayCheckers(offCount, color) {
    const count = Math.max(0, Math.min(15, Number(offCount || 0)));
    if (count === 0) {
        return '';
    }
    let html = '';
    for (let i = 0; i < count; i++) {
        html += `<div class="bg-tray-disc is-${color}"></div>`;
    }
    return html;
}

function bgBuildCenterBoardSurfaceState({
    engine,
    myColor,
    isMyTurn,
    isStarting,
    hasIRolled,
    bothRolled,
    isTieRoll,
    iWonStartingRoll,
    diceStates,
    activeDiceColor
}) {
    if (isStarting) {
        const myRoll = engine.startingRolls?.[myColor];
        const oppColor = myColor === 'white' ? 'black' : 'white';
        const oppRoll = engine.startingRolls?.[oppColor];
        const rollingFace = window._bgRollingFaces?.[0] || 5;

        return {
            className: 'bg-dice-surface starting visible',
            innerHTML: `
                <div class="bg-starting-card">
                    <div class="bg-starting-title">
                        ${isTieRoll
                            ? `Ничья ${myRoll}:${oppRoll} — переброс`
                            : bothRolled
                                ? (iWonStartingRoll ? 'Первый ход за вами!' : 'Первый ход у соперника')
                                : 'Розыгрыш первого хода'
                        }
                    </div>
                    <div class="bg-starting-dice-row">
                        <div class="bg-start-die-box">
                            <span class="bg-die-label">ВЫ</span>
                            <div class="bg-die-setup ${myColor} ${(myRoll || window._bgIsRolling) ? 'visible' : 'is-placeholder'} ${window._bgIsRolling ? 'rolling' : ''}">
                                ${window._bgIsRolling
                                    ? getDiceDots(rollingFace)
                                    : (myRoll ? getDiceDots(myRoll) : '<span class="bg-die-q">?</span>')
                                }
                            </div>
                        </div>
                        <div class="bg-start-vs">VS</div>
                        <div class="bg-start-die-box">
                            <span class="bg-die-label">СОПЕРНИК</span>
                            <div class="bg-die-setup ${oppColor} ${oppRoll ? 'visible' : 'is-placeholder'}">
                                ${oppRoll ? getDiceDots(oppRoll) : '<span class="bg-die-q">?</span>'}
                            </div>
                        </div>
                    </div>
                </div>
            `
        };
    }

    const dieOwnerColor = activeDiceColor === 'black' ? 'black' : (activeDiceColor === 'white' ? 'white' : (engine.turn === 'black' ? 'black' : 'white'));

    if (window._bgIsRolling) {
        const rollColor = (engine.turn === 'black' || engine.turn === 'white') ? engine.turn : myColor;
        return {
            className: 'bg-dice-surface rolling visible',
            innerHTML: `
                <div class="bg-die is-${rollColor} die-${window._bgRollingFaces[0]}">${getDiceDots(window._bgRollingFaces[0])}</div>
                <div class="bg-die is-${rollColor} die-${window._bgRollingFaces[1]}">${getDiceDots(window._bgRollingFaces[1])}</div>
            `
        };
    }

    if (diceStates.length > 0) {
        const isDoubles = diceStates.length === 4;
        return {
            className: `bg-dice-surface visible${isDoubles ? ' is-doubles' : ''}`,
            innerHTML: diceStates.map((d, idx) => {
                const tilt = isDoubles
                    ? (idx % 2 === 0 ? '-4deg' : '4deg')
                    : (idx === 0 ? '-5deg' : '6deg');
                const yOff = isDoubles
                    ? (idx % 2 === 0 ? '-2px' : '2px')
                    : (idx === 0 ? '-3px' : '3px');
                const dieColorClass = (d.color || dieOwnerColor) === 'black' ? 'is-black' : 'is-white';
                return `
                    <div class="bg-die ${dieColorClass} die-${d.value} ${d.used ? 'bg-die--used' : 'bg-die--active'}" style="--die-tilt:${tilt};--die-y:${yOff};">
                        ${getDiceDots(d.value)}
                    </div>`;
            }).join('')
        };
    }

    if (isMyTurn && engine.status === 'playing' && engine.movesLeft.length === 0) {
        return {
            className: 'bg-dice-surface bg-roll-prompt-surface visible',
            innerHTML: `
                <button type="button" class="bg-onboard-roll-btn" onclick="bgRollDice()">
                    <i class="bi bi-dice-5-fill"></i>
                    <span>Бросить кубики</span>
                </button>
            `
        };
    }

    return {
        className: 'bg-dice-surface',
        innerHTML: ''
    };
}

function renderCenterBoardSurface(params) {
    const state = bgBuildCenterBoardSurfaceState(params);
    return `<div class="${state.className}">${state.innerHTML}</div>`;
}

function renderBgControlsContent({
    engine,
    res,
    myColor,
    isMyTurn,
    isStarting,
    hasIRolled,
    bothRolled,
    isTieRoll,
    iWonStartingRoll,
    canBearOffActive,
    hasMovesAvailable,
    selectedMoveDetails,
    turnMessage
}) {
    const renderStableBar = (statusText, actionsHtml = '', extraHtml = '') => {
        const hasActions = Boolean(actionsHtml && actionsHtml.trim());
        const rightHtml = hasActions
            ? `<div class="bg-controls-actions-row">${actionsHtml}</div>`
            : (extraHtml ? `<div class="bg-controls-extra-row">${extraHtml}</div>` : '');
        return `
        <div class="bg-controls-bar is-stable ${hasActions ? 'has-actions' : 'is-compact'}">
            <div class="bg-turn-info">${bgEscapeHtml(statusText)}</div>
            ${rightHtml}
        </div>
    `;
    };

    if (engine.status === 'finished') {
        const winText = engine.winner === myColor ? 'Вы выиграли' : `Победили ${bgGetColorLabel(engine.winner, { lower: true })}`;
        return renderStableBar(
            `${winText} · ${engine.whiteOff}/15 : ${engine.blackOff}/15`,
            `<button class="bg-btn bg-btn-primary" onclick="bgOpenFinishModal()">
                <i class="bi bi-trophy-fill"></i><span>Результат</span>
            </button>
            ${res.is_host ? `<button class="bg-btn bg-btn-secondary" onclick="bgConfirmRestartGame()">Заново</button>` : ''}`
        );
    }

    if (isStarting) {
        if (isTieRoll) {
            return renderStableBar(
                `Ничья ${engine.startingRolls.white}:${engine.startingRolls.black} — переброс`,
                `<button class="bg-btn bg-btn-primary" onclick="bgRollForStart()" ${window._bgIsRolling ? 'disabled' : ''}>
                    <i class="bi bi-arrow-repeat"></i>
                    <span>Бросить</span>
                </button>`
            );
        }
        if (bothRolled) {
            if (iWonStartingRoll) {
                return renderStableBar(
                    'Ваш первый ход',
                    `<button class="bg-btn bg-btn-primary" onclick="bgRollDice()" ${window._bgIsRolling ? 'disabled' : ''}>
                        <i class="bi bi-dice-5-fill"></i>
                        <span>Бросить</span>
                    </button>`
                );
            }
            const iAmReady = Boolean(engine.readyToStart && engine.readyToStart[myColor]);
            return renderStableBar(
                turnMessage,
                !iAmReady ? `<button class="bg-btn bg-btn-secondary" onclick="bgAcknowledgeStart()">Готов</button>` : ''
            );
        }
        return renderStableBar(
            hasIRolled ? 'Ожидание соперника' : 'Жеребьёвка первого хода',
            `<button class="bg-btn bg-btn-primary" onclick="bgRollForStart()" ${(hasIRolled || window._bgIsRolling) ? 'disabled' : ''}>
                <i class="bi bi-dice-3-fill"></i>
                <span>${hasIRolled ? 'Ожидаем...' : 'Бросить'}</span>
            </button>`
        );
    }

    const draftStepsCount = (isMyTurn && window._bgDraftTurn && window._bgDraftTurn.rollId === engine.rollId)
        ? (window._bgDraftTurn.steps?.length || 0)
        : 0;
    const isTurnComplete = engine.status === 'finished' || engine.movesLeft.length === 0 || !hasMovesAvailable;
    const diceLeftBadge = engine.movesLeft.length > 0
        ? `<div class="bg-dice-left ${!isMyTurn ? 'muted' : ''}">${bgEscapeHtml(formatDiceLeft(engine.movesLeft))}</div>`
        : '';

    if (canBearOffActive) {
        const diceUsedText = formatDiceUsed(selectedMoveDetails.get('off'));
        return renderStableBar(
            turnMessage,
            `<button class="bg-btn bg-btn-bearoff" onclick="bgPointClick('off')">
                <i class="bi bi-box-arrow-right"></i>
                <span>Выбросить (${bgEscapeHtml(diceUsedText)})</span>
            </button>
            <button class="bg-btn bg-btn-secondary bg-btn-icon-compact" onclick="bgClearSelection()" aria-label="Отменить выбор">✕</button>`,
            diceLeftBadge
        );
    }

    if (isMyTurn && draftStepsCount > 0) {
        if (window._bgSelectedPoint !== null) {
            return renderStableBar(
                turnMessage,
                `<button class="bg-btn bg-btn-secondary" onclick="bgUndoLastStep()">
                    <i class="bi bi-arrow-counterclockwise"></i><span>Шаг</span>
                </button>
                <button class="bg-btn bg-btn-secondary" onclick="bgResetTurnDraft()">
                    <i class="bi bi-arrow-repeat"></i><span>Заново</span>
                </button>
                <button class="bg-btn bg-btn-secondary bg-btn-icon-compact" onclick="bgClearSelection()" aria-label="Отменить выбор">✕</button>`,
                diceLeftBadge
            );
        }
        if (isTurnComplete) {
            return renderStableBar(
                window._bgIsApplyingMove
                    ? 'Передаём ход...'
                    : 'Ошибка отправки хода',
                `<button class="bg-btn bg-btn-secondary" onclick="bgUndoLastStep()" ${window._bgIsApplyingMove ? 'disabled' : ''}>
                    <i class="bi bi-arrow-counterclockwise"></i><span>Шаг</span>
                </button>
                <button class="bg-btn bg-btn-secondary" onclick="bgResetTurnDraft()" ${window._bgIsApplyingMove ? 'disabled' : ''}>
                    <i class="bi bi-arrow-repeat"></i><span>Заново</span>
                </button>
                ${!window._bgIsApplyingMove ? `<button class="bg-btn bg-btn-primary" onclick="bgConfirmTurn()">Повторить</button>` : ''}`
            );
        }
        return renderStableBar(
            turnMessage,
            `<button class="bg-btn bg-btn-secondary" onclick="bgUndoLastStep()">
                <i class="bi bi-arrow-counterclockwise"></i><span>Шаг</span>
            </button>
            <button class="bg-btn bg-btn-secondary" onclick="bgResetTurnDraft()">
                <i class="bi bi-arrow-repeat"></i><span>Заново</span>
            </button>`,
            diceLeftBadge
        );
    }

    if (isMyTurn && engine.movesLeft.length === 0) {
        return renderStableBar(
            'Ваш ход — бросьте кубики',
            `<button class="bg-btn bg-btn-primary" onclick="bgRollDice()" ${window._bgIsRolling ? 'disabled' : ''}>
                <i class="bi bi-dice-5-fill"></i>
                <span>${window._bgIsRolling ? 'Бросаем...' : 'Бросить'}</span>
            </button>`
        );
    }

    if (isMyTurn && engine.movesLeft.length > 0 && !hasMovesAvailable) {
        return renderStableBar(
            `Нет ходов (${engine.movesLeft.join(' + ')}) — передаём...`,
            ''
        );
    }

    if (isMyTurn && window._bgSelectedPoint !== null) {
        return renderStableBar(
            turnMessage,
            `<button class="bg-btn bg-btn-secondary bg-btn-icon-compact" onclick="bgClearSelection()" aria-label="Отменить выбор">✕</button>`,
            diceLeftBadge
        );
    }

    return renderStableBar(turnMessage, '', diceLeftBadge);
}

function renderBgMenuOverlayContent(res, myColorName) {
    if (window._bgRulesOpen) {
        return `
            <div class="bg-menu-content bg-rules-modal" onclick="event.stopPropagation()">
                <div class="bg-menu-header">
                    <i class="bi bi-book-half"></i>
                    <span>Правила длинных нард</span>
                </div>
                <div class="bg-rules-list">
                    <div class="bg-rule-item">
                        <div class="bg-rule-badge">1</div>
                        <div><b>Цель и движение:</b> Вы играете за <b>${bgEscapeHtml(myColorName.toLowerCase())}</b>. Все 15 шашек стартуют с <b>Головы</b> (правый верхний угол, пункт 1) и идут против часовой стрелки (↺) в ваш <b>Дом</b> (правый нижний сектор, пункты 19–24).</div>
                    </div>
                    <div class="bg-rule-item">
                        <div class="bg-rule-badge">2</div>
                        <div><b>Правило головы:</b> За один ход с головы можно снять только <b>одну шашку</b>. Исключение: первый ход в партии при дубле <b>6-6, 4-4 или 3-3</b> позволяет снять две шашки.</div>
                    </div>
                    <div class="bg-rule-item">
                        <div class="bg-rule-badge">3</div>
                        <div><b>Блокировка и полный ход:</b> В длинных нардах шашки не бьют друг друга. Даже одна шашка соперника закрывает пункт. Нельзя строить блок из 6 пунктов подряд перед всеми 15 шашками соперника. Игрок обязан использовать максимальное число выпавших костей (или большую кость, если возможен только один ход).</div>
                    </div>
                    <div class="bg-rule-item">
                        <div class="bg-rule-badge">4</div>
                        <div><b>Выброс из дома:</b> Когда все 15 ваших шашек зашли в дом (пункты 19–24), их можно выбрасывать за доску по значению костей. Побеждает тот, кто первым снимет все 15 шашек.</div>
                    </div>
                </div>
                <button class="bg-btn bg-btn-primary w-100 mt-3" onclick="bgToggleRulesModal(event)">
                    Понятно, к игре
                </button>
            </div>
        `;
    }

    const screen = ['root', 'theme', 'gameplay', 'display'].includes(window._bgMenuScreen)
        ? window._bgMenuScreen
        : 'root';

    const activeBoardTheme = BG_BOARD_THEMES.find(t => t.id === bgNormalizeBoardTheme(window._bgBoardTheme)) || BG_BOARD_THEMES[0];
    const activeCheckerTheme = BG_CHECKER_THEMES.find(t => t.id === bgNormalizeCheckerTheme(window._bgCheckerTheme)) || BG_CHECKER_THEMES[0];
    const lowEndEnabled = bgIsLowEndMode();
    const gameplaySummary = `Автобросок: ${window._bgAutoRoll ? 'вкл' : 'выкл'} · Автоснятие: ${window._bgAutoBearOff ? 'вкл' : 'выкл'}`;
    const displayBaseSummary = window._bgShowPointNumbers
        ? `Номера: вкл (от ${window._bgPointNumbering === '0' ? '0' : '1'})`
        : 'Номера пунктов: выкл';
    const displaySummary = lowEndEnabled
        ? `${displayBaseSummary} · Лёгкая графика`
        : displayBaseSummary;

    if (screen === 'theme') {
        return `
            <div class="bg-menu-content bg-settings-sheet" onclick="event.stopPropagation()">
                <div class="bg-menu-subhead">
                    <button type="button" class="bg-menu-back-btn" onclick="bgSetMenuScreen('root', event)" aria-label="Назад">
                        <i class="bi bi-chevron-left"></i><span>Назад</span>
                    </button>
                    <div class="bg-menu-subhead-title">Оформление</div>
                    <span class="bg-menu-subhead-spacer" aria-hidden="true"></span>
                </div>

                <div class="bg-settings-group">
                    <div class="bg-settings-item is-stacked">
                        <div class="bg-settings-row-title">Вид поля</div>
                        <div class="bg-theme-grid" role="group" aria-label="Вид поля">
                            ${BG_BOARD_THEMES.map(t => `
                                <button type="button" class="bg-theme-card ${bgNormalizeBoardTheme(window._bgBoardTheme) === t.id ? 'is-active' : ''}" data-board-theme-option="${t.id}" onclick="bgSetBoardTheme('${t.id}')">
                                    <span class="bg-theme-swatch" style="--swatch-frame:${t.frame};--swatch-a:${t.surface};--swatch-b:${t.accent};"></span>
                                    <span class="bg-theme-label">${bgEscapeHtml(t.label)}</span>
                                </button>
                            `).join('')}
                        </div>
                    </div>
                    <div class="bg-settings-item is-last is-stacked">
                        <div class="bg-settings-row-title">Вид шашек</div>
                        <div class="bg-theme-grid" role="group" aria-label="Вид шашек">
                            ${BG_CHECKER_THEMES.map(t => `
                                <button type="button" class="bg-theme-card ${bgNormalizeCheckerTheme(window._bgCheckerTheme) === t.id ? 'is-active' : ''}" data-checker-theme-option="${t.id}" onclick="bgSetCheckerTheme('${t.id}')">
                                    <span class="bg-theme-swatch-pair" style="--chip-a:${t.whitePreview};--chip-b:${t.blackPreview};">
                                        <span class="bg-theme-chip is-primary"></span>
                                        <span class="bg-theme-chip is-secondary"></span>
                                    </span>
                                    <span class="bg-theme-label">${bgEscapeHtml(t.label)}</span>
                                </button>
                            `).join('')}
                        </div>
                    </div>
                </div>

                <div class="bg-menu-actions">
                    <button type="button" class="bg-btn bg-btn-primary w-100" onclick="bgToggleMenu()">Готово</button>
                </div>
            </div>
        `;
    }

    if (screen === 'gameplay') {
        return `
            <div class="bg-menu-content bg-settings-sheet" onclick="event.stopPropagation()">
                <div class="bg-menu-subhead">
                    <button type="button" class="bg-menu-back-btn" onclick="bgSetMenuScreen('root', event)" aria-label="Назад">
                        <i class="bi bi-chevron-left"></i><span>Назад</span>
                    </button>
                    <div class="bg-menu-subhead-title">Игровой процесс</div>
                    <span class="bg-menu-subhead-spacer" aria-hidden="true"></span>
                </div>

                <div class="bg-settings-group">
                    <label class="bg-settings-item">
                        <div class="bg-settings-label-wrap">
                            <div class="bg-settings-row-title">Автоматический бросок</div>
                            <div class="bg-settings-row-subtitle">Бросать кости в начале вашего хода</div>
                        </div>
                        <input type="checkbox" class="bg-settings-switch" ${window._bgAutoRoll ? 'checked' : ''} onchange="bgToggleAutoRoll()">
                    </label>
                    <label class="bg-settings-item is-last">
                        <div class="bg-settings-label-wrap">
                            <div class="bg-settings-row-title">Автоматически снимать шашки</div>
                            <div class="bg-settings-row-subtitle">Автовыброс в доме при наличии хода</div>
                        </div>
                        <input type="checkbox" class="bg-settings-switch" ${window._bgAutoBearOff ? 'checked' : ''} onchange="bgToggleAutoBearOff()">
                    </label>
                </div>

                <div class="bg-menu-actions">
                    <button type="button" class="bg-btn bg-btn-primary w-100" onclick="bgToggleMenu()">Готово</button>
                </div>
            </div>
        `;
    }

    if (screen === 'display') {
        return `
            <div class="bg-menu-content bg-settings-sheet" onclick="event.stopPropagation()">
                <div class="bg-menu-subhead">
                    <button type="button" class="bg-menu-back-btn" onclick="bgSetMenuScreen('root', event)" aria-label="Назад">
                        <i class="bi bi-chevron-left"></i><span>Назад</span>
                    </button>
                    <div class="bg-menu-subhead-title">Отображение</div>
                    <span class="bg-menu-subhead-spacer" aria-hidden="true"></span>
                </div>

                <div class="bg-settings-group">
                    <label class="bg-settings-item">
                        <div class="bg-settings-label-wrap">
                            <div class="bg-settings-row-title">Лёгкая графика</div>
                            <div class="bg-settings-row-subtitle">2D-кубики и облегчённые эффекты</div>
                        </div>
                        <input type="checkbox" class="bg-settings-switch" id="bg-setting-lowEndMode" ${lowEndEnabled ? 'checked' : ''} onchange="bgToggleLowEndMode(this.checked)">
                    </label>
                    <label class="bg-settings-item">
                        <div class="bg-settings-label-wrap">
                            <div class="bg-settings-row-title">Номера пунктов на доске</div>
                            <div class="bg-settings-row-subtitle">Показывать подписи над и под полем</div>
                        </div>
                        <input type="checkbox" class="bg-settings-switch" ${window._bgShowPointNumbers ? 'checked' : ''} onchange="bgTogglePointNumbers()">
                    </label>
                    <div class="bg-settings-item is-last is-stacked">
                        <div class="bg-settings-row-title">Нумерация пунктов</div>
                        <div class="bg-segment-control" role="group" aria-label="Нумерация пунктов">
                            <button type="button" class="bg-segment-btn ${window._bgPointNumbering === '0' ? 'is-active' : ''}" onclick="bgSetPointNumbering('0')">От 0</button>
                            <button type="button" class="bg-segment-btn ${window._bgPointNumbering !== '0' ? 'is-active' : ''}" onclick="bgSetPointNumbering('1')">От 1</button>
                        </div>
                    </div>
                </div>

                <div class="bg-menu-actions">
                    <button type="button" class="bg-btn bg-btn-primary w-100" onclick="bgToggleMenu()">Готово</button>
                </div>
            </div>
        `;
    }

    return `
        <div class="bg-menu-content bg-settings-sheet" onclick="event.stopPropagation()">
            <div class="bg-menu-header">
                <i class="bi bi-sliders"></i>
                <span>Настройки нард</span>
            </div>

            <div class="bg-settings-group bg-menu-nav-group">
                <button type="button" class="bg-menu-nav-row" onclick="bgSetMenuScreen('theme', event)">
                    <span class="bg-menu-nav-icon is-theme"><i class="bi bi-palette2"></i></span>
                    <span class="bg-settings-label-wrap">
                        <span class="bg-settings-row-title">Оформление стола</span>
                        <span class="bg-settings-row-subtitle">${bgEscapeHtml(activeBoardTheme.label)} · ${bgEscapeHtml(activeCheckerTheme.label)}</span>
                    </span>
                    <i class="bi bi-chevron-right bg-menu-nav-chevron"></i>
                </button>
                <button type="button" class="bg-menu-nav-row" onclick="bgSetMenuScreen('gameplay', event)">
                    <span class="bg-menu-nav-icon is-gameplay"><i class="bi bi-dice-5"></i></span>
                    <span class="bg-settings-label-wrap">
                        <span class="bg-settings-row-title">Игровой процесс</span>
                        <span class="bg-settings-row-subtitle">${bgEscapeHtml(gameplaySummary)}</span>
                    </span>
                    <i class="bi bi-chevron-right bg-menu-nav-chevron"></i>
                </button>
                <button type="button" class="bg-menu-nav-row is-last" onclick="bgSetMenuScreen('display', event)">
                    <span class="bg-menu-nav-icon is-display"><i class="bi bi-eye"></i></span>
                    <span class="bg-settings-label-wrap">
                        <span class="bg-settings-row-title">Отображение</span>
                        <span class="bg-settings-row-subtitle">${bgEscapeHtml(displaySummary)}</span>
                    </span>
                    <i class="bi bi-chevron-right bg-menu-nav-chevron"></i>
                </button>
            </div>

            <div class="bg-menu-actions">
                <button type="button" class="bg-btn bg-btn-secondary w-100" onclick="bgToggleRulesModal(event)">
                    <i class="bi bi-book"></i>
                    <span>Правила длинных нард</span>
                </button>
                ${res.is_host ? `
                <button type="button" class="bg-btn bg-btn-secondary w-100" onclick="bgConfirmRestartGame()">
                    <i class="bi bi-arrow-clockwise"></i>
                    <span>Начать партию заново</span>
                </button>
                ` : ''}
                ${window.backToLobby ? `
                <button type="button" class="bg-btn bg-btn-danger-outline w-100" onclick="window.backToLobby()">
                    <i class="bi bi-box-arrow-left"></i>
                    <span>${res.is_host ? 'Вернуться в комнату' : 'Покинуть партию'}</span>
                </button>
                ` : ''}
                <button type="button" class="bg-btn bg-btn-primary w-100" onclick="bgToggleMenu()">
                    Продолжить игру
                </button>
            </div>
        </div>
    `;
}

function renderBgFinishModalContent(engine, res, myColor) {
    const summary = window.GameSummaryProvider?.remember('backgammon_game', engine, {
        players: res.room.players || [],
        isHost: Boolean(res.is_host)
    });
    const isWin = engine.winner === myColor;
    const title = isWin ? 'Вы выиграли!' : `Победили ${bgGetColorLabel(engine.winner, { lower: true })}`;
    const winTypeLabels = {
        koks: 'Кокс (×3)',
        mars: 'Марс (×2)',
        oin: 'Оин (×1)'
    };
    const winTypeLabel = engine.winType && winTypeLabels[engine.winType] ? winTypeLabels[engine.winType] : '';

    return `
        <div class="bg-menu-content bg-finish-modal-card" onclick="event.stopPropagation()">
            <div class="bg-finish-modal-head">
                <div class="bg-finish-trophy ${isWin ? 'is-win' : ''}">
                    <i class="bi ${isWin ? 'bi-trophy-fill' : 'bi-flag-fill'}"></i>
                </div>
                <div class="bg-finish-title">${bgEscapeHtml(title)}</div>
                ${winTypeLabel ? `<div class="bg-finish-win-type fw-bold text-primary small mb-1">${bgEscapeHtml(winTypeLabel)}</div>` : ''}
                <div class="bg-finish-score">Снято: ${bgEscapeHtml(bgGetColorLabel('white', { lower: true }))} ${engine.whiteOff}/15 · ${bgEscapeHtml(bgGetColorLabel('black', { lower: true }))} ${engine.blackOff}/15</div>
            </div>
            ${summary ? window.GameSummaryProvider.render(summary, {
                playAgainLabel: res.is_host ? 'Начать заново' : 'Выйти',
                playAgainAction: res.is_host ? 'restart-game' : 'return-to-room',
                roomActionLabel: res.is_host ? 'Вернуться в лобби' : '',
                roomAction: 'return-to-room'
            }) : `<div class="bg-finish-actions">
                ${res.is_host ? `<button class="bg-btn bg-btn-primary w-100" onclick="bgConfirmRestartGame()">Начать заново</button>` : ''}
            </div>`}
            <button type="button" class="bg-btn bg-btn-secondary w-100 mt-2" onclick="bgCloseFinishModal()">
                <i class="bi bi-eye"></i>
                <span>Посмотреть доску</span>
            </button>
        </div>
    `;
}

function formatDiceLeft(movesLeft) {
    if (!movesLeft || movesLeft.length === 0) return '';
    return `Осталось: ${movesLeft.join(' + ')}`;
}

function formatDiceUsed(dice) {
    if (!dice || dice.length === 0) return '';
    if (dice.length >= 2 && dice.every(v => Number(v) === Number(dice[0]))) {
        return `${dice[0]}×${dice.length}`;
    }
    return dice.join('+');
}

function getBackgammonStatusText({ engine, isMyTurn, isStarting, myColorName, opponentColorName, hasMovesAvailable }) {
    if (engine.status === 'finished') {
        return engine.winner === window._bgMyColor ? 'Партия выиграна' : 'Партия завершена';
    }

    if (isStarting) {
        if (engine.startingRolls?.white && engine.startingRolls?.black) {
            if (Number(engine.startingRolls.white) === Number(engine.startingRolls.black)) {
                return 'Ничья — бросаем заново';
            }
            const whiteWon = Number(engine.startingRolls.white) > Number(engine.startingRolls.black);
            const winnerColor = whiteWon ? 'white' : 'black';
            return winnerColor === window._bgMyColor
                ? `Первый ход за вами (${myColorName.toLowerCase()})`
                : `Первый ход у соперника (${opponentColorName.toLowerCase()})`;
        }
        return 'Определяем, кто ходит первым';
    }

    if (isMyTurn && engine.movesLeft.length === 0) {
        return 'Ваш ход — бросьте кубики';
    }

    if (isMyTurn && engine.movesLeft.length > 0 && !hasMovesAvailable) {
        return 'Нет допустимых ходов — передайте ход';
    }

    if (isMyTurn && window._bgSelectedPoint !== null) {
        const selectedPtNum = bgPointDisplayNumber(window._bgSelectedPoint, window._bgMyColor);
        return `Пункт ${selectedPtNum}: выберите зелёную цель`;
    }

    if (isMyTurn && engine.movesLeft.length > 0) {
        return 'Выберите шашку или перетащите её';
    }

    if (!isMyTurn && engine.movesLeft.length > 0) {
        return `Ход соперника (${opponentColorName.toLowerCase()})`;
    }

    return isMyTurn ? 'Ваш ход' : 'Ожидание броска соперника...';
}

function getDiceDots(value) {
    if (!value) return '';
    const dotPositions = {
        1: [4],
        2: [0, 8],
        3: [0, 4, 8],
        4: [0, 2, 6, 8],
        5: [0, 2, 4, 6, 8],
        6: [0, 2, 3, 5, 6, 8]
    };
    let dots = '';
    const positions = dotPositions[value] || [4];
    for (let i = 0; i < 9; i++) {
        const hasDot = positions.includes(i);
        dots += `<div class="die-dot ${hasDot ? 'active' : ''}"></div>`;
    }
    return dots;
}

window.bgClearSelection = function () {
    if (window._bgSelectedPoint !== null) {
        window._bgSelectedPoint = null;
        bgHaptic('selection');
        if (window._bgLastRes) {
            window.render_backgammon(window._bgLastRes, { force: true });
        }
    }
};

function bgSyncDraftToServer(rollId, steps) {
    if (window._bgIsApplyingMove || !rollId) return;
    window._bgDraftRev = (window._bgDraftRev || 0) + 1;
    const rev = window._bgDraftRev;
    const payload = {
        rollId,
        rev,
        steps: Array.isArray(steps) ? steps.map(s => ({ from: s.from, to: s.to })) : []
    };

    if (window._bgDraftSyncInFlight) {
        window._bgDraftSyncPending = payload;
        return;
    }

    const flush = async (item) => {
        window._bgDraftSyncInFlight = true;
        try {
            if (window._bgIsApplyingMove || !window._bgEngine || window._bgEngine.turn !== window._bgMyColor) {
                return;
            }
            if (Number(window._bgEngine.rollId || 0) !== Number(item.rollId || 0)) {
                return;
            }
            await window.apiRequest({
                action: 'game_action',
                type: 'sync_draft',
                rollId: item.rollId,
                rev: item.rev,
                steps: JSON.stringify(item.steps)
            });
        } catch (e) {
            // Non-blocking best-effort intermediate sync; commit_turn remains authoritative
        } finally {
            window._bgDraftSyncInFlight = false;
            const next = window._bgDraftSyncPending;
            window._bgDraftSyncPending = null;
            if (next && !window._bgIsApplyingMove) {
                flush(next);
            }
        }
    };

    flush(payload);
}

window.bgExecuteMove = async function (fromIndex, targetIndex) {
    const engine = window._bgEngine;
    if (!engine || !window._bgLastRes || window._bgIsApplyingMove) return false;

    const myColor = window._bgMyColor;
    if (engine.turn !== myColor || engine.status !== 'playing') return false;

    const moves = engine.getLegalMoves(fromIndex);
    if (!moves.includes(targetIndex)) return false;

    // Initialize draft turn from current post-roll server state if needed
    if (!window._bgDraftTurn || window._bgDraftTurn.rollId !== engine.rollId || window._bgDraftTurn.matchId !== engine.matchId) {
        window._bgDraftTurn = {
            matchId: engine.matchId,
            rollId: engine.rollId,
            baseVersion: engine.version,
            baseSnapshot: engine.exportDraftSnapshot(),
            snapshots: [],
            steps: []
        };
    }

    const prevSnapshot = engine.exportDraftSnapshot();
    const stepRes = engine.applyLocalStep(fromIndex, targetIndex);
    if (!stepRes) return false;

    window._bgDraftTurn.snapshots.push(prevSnapshot);
    window._bgDraftTurn.steps.push({
        from: Number(fromIndex),
        to: targetIndex === 'off' ? 'off' : Number(targetIndex)
    });

    bgHaptic('impact', 'light');
    window._bgLastMove = engine.lastMove;
    if (engine.lastMove?.version) {
        window._bgLastAnimatedMoveVersion = engine.lastMove.version;
    }
    window._bgSelectedPoint = null;
    if (window.audioManager) window.audioManager.play('move');
    if (engine.status === 'finished') {
        bgHaptic('notification', engine.winner === myColor ? 'success' : 'warning');
    }

    window.render_backgammon(window._bgLastRes, {
        force: true,
        fromAction: true,
        keepDraft: true
    });

    if (engine.status === 'finished' || engine.movesLeft.length === 0 || !engine.hasLegalMoves()) {
        window._bgDraftSyncPending = null;
        await window.bgConfirmTurn();
    } else {
        bgSyncDraftToServer(window._bgDraftTurn.rollId, window._bgDraftTurn.steps);
    }
    return true;
};

window.bgUndoLastStep = function () {
    const engine = window._bgEngine;
    const draft = window._bgDraftTurn;
    if (!engine || !draft || !draft.snapshots?.length || window._bgIsApplyingMove) return;

    const rollId = draft.rollId;
    const prev = draft.snapshots.pop();
    draft.steps.pop();
    engine.restoreDraftSnapshot(prev);
    window._bgLastMove = engine.lastMove;
    window._bgSelectedPoint = null;
    const nextSteps = draft.steps.slice();
    if (draft.steps.length === 0) {
        window._bgDraftTurn = null;
    }
    bgHaptic('selection');
    if (window._bgLastRes) {
        window.render_backgammon(window._bgLastRes, { force: true, keepDraft: Boolean(window._bgDraftTurn) });
    }
    bgSyncDraftToServer(rollId, nextSteps);
};

window.bgResetTurnDraft = function () {
    const engine = window._bgEngine;
    const draft = window._bgDraftTurn;
    if (!engine || !draft || !draft.baseSnapshot || window._bgIsApplyingMove) return;

    const rollId = draft.rollId;
    engine.restoreDraftSnapshot(draft.baseSnapshot);
    window._bgLastMove = engine.lastMove;
    window._bgSelectedPoint = null;
    window._bgDraftTurn = null;
    bgHaptic('selection');
    if (window._bgLastRes) {
        window.render_backgammon(window._bgLastRes, { force: true, clearDraft: true });
    }
    bgSyncDraftToServer(rollId, []);
};

window.bgConfirmTurn = async function () {
    const engine = window._bgEngine;
    const draft = window._bgDraftTurn;
    if (!engine || !draft || !draft.steps?.length || window._bgIsApplyingMove) return false;
    if (engine.turn !== window._bgMyColor && engine.status !== 'finished') return false;

    window._bgIsApplyingMove = true;
    bgHaptic('impact', 'medium');
    if (window._bgLastRes) {
        window.render_backgammon(window._bgLastRes, { force: true, keepDraft: true, preserveVisualAnim: true });
    }

    try {
        const res = await window.apiRequest({
            action: 'game_action',
            type: 'commit_turn',
            steps: JSON.stringify(draft.steps),
            expectedRollId: draft.rollId
        });
        if (res?.status === 'ok' && res.state) {
            window._bgDraftTurn = null;
            window._bgSelectedPoint = null;
            engine.syncState(res.state);
            window._bgLastMove = engine.lastMove;
            if (engine.lastMove?.version) {
                window._bgLastAnimatedMoveVersion = engine.lastMove.version;
            }
            if (window._bgLastRes?.room) {
                window._bgLastRes.room.game_state = res.state;
            }
            if (engine.status === 'finished') {
                bgHaptic('notification', engine.winner === window._bgMyColor ? 'success' : 'warning');
            }
            window.render_backgammon(window._bgLastRes, {
                force: true,
                fromAction: true,
                clearDraft: true,
                preserveVisualAnim: true
            });
            return true;
        } else {
            bgHaptic('notification', 'error');
            bgShowHintToast(res?.message || 'Ход не подтверждён, обновляем доску');
            if (typeof window.checkState === 'function') window.checkState();
            return false;
        }
    } catch (e) {
        bgHaptic('notification', 'error');
        bgShowHintToast('Ошибка соединения — проверяем состояние партии');
        if (typeof window.checkState === 'function') window.checkState();
        return false;
    } finally {
        window._bgIsApplyingMove = false;
        if (window._bgLastRes && window._bgDraftTurn) {
            window.render_backgammon(window._bgLastRes, { force: true, keepDraft: true });
        }
    }
};

window.bgBoardSurfaceClick = function (event) {
    if (Date.now() < window._bgSuppressClickUntil || _bgDragState.active) return;
    if (event?.target?.closest?.('button, .bg-menu-overlay, .bg-board-toast')) return;

    const engine = window._bgEngine;
    if (!engine || window._bgIsRolling || window._bgIsApplyingMove) return;
    if (window._bgDraftTurn && window._bgDraftTurn.steps?.length > 0) return;

    const rawServerState = window._bgLastRes?.room?.game_state;
    const serverState = typeof rawServerState === 'string'
        ? (() => { try { return JSON.parse(rawServerState); } catch (e) { return null; } })()
        : rawServerState;

    if (engine.status === 'starting') {
        if (serverState && serverState.status !== 'starting') return;
        const myRoll = engine.startingRolls?.[window._bgMyColor];
        const oppColor = window._bgMyColor === 'white' ? 'black' : 'white';
        const oppRoll = engine.startingRolls?.[oppColor];
        const isTie = Boolean(myRoll && oppRoll && Number(myRoll) === Number(oppRoll));
        const bothRolled = Boolean(myRoll && oppRoll);
        if (!myRoll || isTie) {
            window.bgRollForStart();
        } else if (bothRolled && Number(myRoll) > Number(oppRoll)) {
            window.bgRollDice();
        }
        return;
    }

    const serverAllowsRoll = !serverState || (
        serverState.status === 'playing' &&
        serverState.turn === window._bgMyColor &&
        (!Array.isArray(serverState.movesLeft) || serverState.movesLeft.length === 0)
    );

    if (
        serverAllowsRoll &&
        engine.status === 'playing' &&
        engine.turn === window._bgMyColor &&
        engine.movesLeft.length === 0
    ) {
        window.bgRollDice();
    }
};

window.bgTogglePointNumbering = function () {
    window.bgSetPointNumbering(window._bgPointNumbering === '0' ? '1' : '0');
};

window.bgSetPointNumbering = function (mode) {
    const next = mode === '0' ? '0' : '1';
    if (window._bgPointNumbering === next) return;
    window._bgPointNumbering = next;
    try {
        if (typeof localStorage !== 'undefined') {
            localStorage.setItem('bg_point_numbering_v1', next);
        }
    } catch (e) {
        // ignore storage errors
    }
    bgHaptic('selection');
    if (window._bgLastRes) {
        window.render_backgammon(window._bgLastRes, { force: true, keepDraft: Boolean(window._bgDraftTurn) });
    }
};

window.bgSetBoardTheme = function (theme) {
    const next = bgNormalizeBoardTheme(theme);
    const changed = window._bgBoardTheme !== next;
    window._bgBoardTheme = next;
    try {
        if (typeof localStorage !== 'undefined') {
            localStorage.setItem('bg_board_theme_v1', next);
        }
    } catch (e) {
        // ignore storage errors
    }
    const wrapper = typeof document !== 'undefined' && typeof document.getElementById === 'function'
        ? document.getElementById('bg-wrapper')
        : null;
    if (wrapper) {
        bgSyncThemeAttributes(wrapper);
    }
    if (changed) {
        bgHaptic('selection');
    }
    if (window._bgLastRes) {
        window.render_backgammon(window._bgLastRes, { force: true, keepDraft: Boolean(window._bgDraftTurn) });
    }
};

window.bgSetCheckerTheme = function (theme) {
    const next = bgNormalizeCheckerTheme(theme);
    const changed = window._bgCheckerTheme !== next;
    window._bgCheckerTheme = next;
    try {
        if (typeof localStorage !== 'undefined') {
            localStorage.setItem('bg_checker_theme_v1', next);
        }
    } catch (e) {
        // ignore storage errors
    }
    const wrapper = typeof document !== 'undefined' && typeof document.getElementById === 'function'
        ? document.getElementById('bg-wrapper')
        : null;
    if (wrapper) {
        bgSyncThemeAttributes(wrapper);
    }
    if (changed) {
        bgHaptic('selection');
    }
    if (window._bgLastRes) {
        window.render_backgammon(window._bgLastRes, { force: true, keepDraft: Boolean(window._bgDraftTurn) });
    }
};

window.bgToggleAutoRoll = function () {
    window._bgAutoRoll = !window._bgAutoRoll;
    window._bgAutoRollRetryAfter = 0;
    if (!window._bgAutoRoll && window._bgAutoRollTimer) {
        clearTimeout(window._bgAutoRollTimer);
        window._bgAutoRollTimer = null;
    }
    try {
        if (typeof localStorage !== 'undefined') {
            localStorage.setItem('bg_auto_roll_v1', window._bgAutoRoll ? '1' : '0');
        }
    } catch (e) {
        // ignore storage errors
    }
    bgHaptic('selection');
    if (window._bgLastRes) {
        window.render_backgammon(window._bgLastRes, { force: true, keepDraft: Boolean(window._bgDraftTurn) });
    }
};

window.bgOpenFinishModal = function () {
    window._bgFinishModalOpen = true;
    const modal = document.getElementById('bg-finish-modal');
    if (modal) modal.classList?.add?.('active');
};

window.bgCloseFinishModal = function () {
    const engine = window._bgEngine;
    if (engine && engine.status === 'finished') {
        window._bgFinishModalDismissedKey = `${engine.matchId || ''}:${engine.winner || ''}:${engine.whiteOff}:${engine.blackOff}`;
    }
    window._bgFinishModalOpen = false;
    const modal = document.getElementById('bg-finish-modal');
    if (modal) modal.classList?.remove?.('active');
};

window.bgAutoPassTurn = async function () {
    const engine = window._bgEngine;
    const myColor = window._bgMyColor;
    if (!engine || window._bgIsApplyingMove || window._bgIsRolling || window._bgDiceAnimActive || window._bgVisualAnimActive) return false;
    if (engine.status !== 'playing' || engine.turn !== myColor || engine.movesLeft.length === 0) return false;
    if (engine.getMovablePoints().length > 0) return false;

    const passKey = `${engine.matchId || ''}:r:${engine.rollId || 0}:v:${engine.version || 0}`;
    if (window._bgLastAutoPassKey === passKey) return false;
    window._bgLastAutoPassKey = passKey;

    window._bgIsApplyingMove = true;
    window._bgSelectedPoint = null;
    window._bgDraftTurn = null;
    bgShowHintToast('Нет допустимых ходов');
    bgHaptic('notification', 'warning');

    try {
        const res = await window.apiRequest({ action: 'game_action', type: 'pass_turn' });
        if (res?.status === 'ok' && res.state) {
            engine.syncState(res.state);
            window._bgLastMove = engine.lastMove;
            if (window._bgLastRes?.room) {
                window._bgLastRes.room.game_state = res.state;
            }
            if (window._bgLastRes) {
                window.render_backgammon(window._bgLastRes, { force: true, fromAction: true, clearDraft: true });
            }
            return true;
        }
    } catch (e) {
        if (typeof window.checkState === 'function') window.checkState();
    } finally {
        window._bgIsApplyingMove = false;
    }
    return false;
};

window.bgTryAutoRoll = async function () {
    const engine = window._bgEngine;
    const myColor = window._bgMyColor;
    if (!window._bgAutoRoll || !engine || window._bgIsRolling || window._bgIsApplyingMove || window._bgDiceAnimActive || window._bgVisualAnimActive) return false;
    if (window._bgDraftTurn && window._bgDraftTurn.steps?.length > 0) return false;
    if (engine.status !== 'playing' || engine.turn !== myColor || engine.movesLeft.length > 0) return false;

    const rawServerState = window._bgLastRes?.room?.game_state;
    const serverState = typeof rawServerState === 'string'
        ? (() => { try { return JSON.parse(rawServerState); } catch (e) { return null; } })()
        : rawServerState;
    if (serverState && (serverState.status !== 'playing' || serverState.turn !== myColor || (Array.isArray(serverState.movesLeft) && serverState.movesLeft.length > 0))) {
        return false;
    }

    const autoRollKey = `${engine.matchId || ''}:turn:${engine.version || 0}:${engine.rollId || 0}`;
    if (window._bgLastAutoRollKey === autoRollKey || window._bgAutoRollInFlightKey === autoRollKey) return false;
    if (window._bgAutoRollRetryAfter && Date.now() < window._bgAutoRollRetryAfter) return false;

    window._bgAutoRollInFlightKey = autoRollKey;
    try {
        const rolled = await window.bgRollDice();
        if (rolled) {
            window._bgLastAutoRollKey = autoRollKey;
            window._bgAutoRollRetryAfter = 0;
            return true;
        }
        window._bgAutoRollRetryAfter = Date.now() + 1200;
        return false;
    } finally {
        if (window._bgAutoRollInFlightKey === autoRollKey) {
            window._bgAutoRollInFlightKey = '';
        }
    }
};

function bgScheduleAutoTurnActions(engine, myColor, hasMovesAvailable) {
    if (!engine || engine.status !== 'playing' || engine.turn !== myColor) return;
    if (window._bgIsRolling || window._bgIsApplyingMove || window._bgDiceAnimActive || window._bgVisualAnimActive) return;

    if (engine.movesLeft.length > 0 && !hasMovesAvailable) {
        setTimeout(() => { window.bgAutoPassTurn(); }, 50);
    } else if (engine.movesLeft.length === 0 && window._bgAutoRoll) {
        const autoRollKey = `${engine.matchId || ''}:turn:${engine.version || 0}:${engine.rollId || 0}`;
        if (window._bgLastAutoRollKey === autoRollKey || window._bgAutoRollInFlightKey === autoRollKey) return;
        if (window._bgAutoRollTimer) return;
        const retryWait = window._bgAutoRollRetryAfter ? Math.max(0, window._bgAutoRollRetryAfter - Date.now()) : 0;
        const delay = Math.max(50, retryWait);
        window._bgAutoRollTimer = setTimeout(() => {
            window._bgAutoRollTimer = null;
            window.bgTryAutoRoll();
        }, delay);
    }
}

window.bgToggleAutoBearOff = function () {
    window._bgAutoBearOff = !window._bgAutoBearOff;
    try {
        if (typeof localStorage !== 'undefined') {
            localStorage.setItem('bg_auto_bearoff_v1', window._bgAutoBearOff ? '1' : '0');
        }
    } catch (e) {
        // ignore storage errors
    }
    bgHaptic('selection');
    if (window._bgLastRes) {
        window.render_backgammon(window._bgLastRes, { force: true, keepDraft: Boolean(window._bgDraftTurn) });
    }
};

window.bgTryAutoBearOff = async function () {
    const engine = window._bgEngine;
    const myColor = window._bgMyColor;
    if (!window._bgAutoBearOff || !engine || window._bgIsApplyingMove || window._bgIsRolling || window._bgVisualAnimActive) return false;
    if (engine.status !== 'playing' || engine.turn !== myColor || engine.movesLeft.length === 0) return false;
    if (window._bgDraftTurn && window._bgDraftTurn.steps?.length > 0) return false;
    if (typeof engine.findBestAutoBearOffSequence !== 'function' || !engine.canBearOff(myColor)) return false;

    const rollKey = `${engine.matchId || ''}:r:${engine.rollId || 0}`;
    if (window._bgLastAutoBearOffRollKey === rollKey) return false;
    window._bgLastAutoBearOffRollKey = rollKey;

    const steps = engine.findBestAutoBearOffSequence(myColor);
    if (!Array.isArray(steps) || steps.length === 0) return false;

    const preVisualSnapshot = bgCloneBoardState(engine);
    window._bgIsApplyingMove = true;
    try {
        const res = await window.apiRequest({
            action: 'game_action',
            type: 'commit_turn',
            steps: JSON.stringify(steps),
            expectedRollId: engine.rollId
        });
        if (res?.status === 'ok' && res.state) {
            window._bgDraftTurn = null;
            window._bgSelectedPoint = null;
            engine.syncState(res.state);
            window._bgLastMove = engine.lastMove;
            if (engine.lastMove?.version) {
                window._bgLastAnimatedMoveVersion = engine.lastMove.version;
            }
            if (window._bgLastRes?.room) {
                window._bgLastRes.room.game_state = res.state;
            }
            if (window.audioManager) window.audioManager.play('move');
            bgHaptic('impact', 'light');

            const committedSteps = (Array.isArray(engine.lastMove?.steps) && engine.lastMove.steps.length > 0)
                ? engine.lastMove.steps
                : steps;
            const queuedItems = [];
            for (const rawStep of committedSteps) {
                const segs = bgExpandStepToSegments({
                    from: Number(rawStep.from),
                    to: rawStep.to === 'off' ? 'off' : Number(rawStep.to),
                    player: myColor,
                    dice: Array.isArray(rawStep.dice) ? rawStep.dice.map(Number) : [],
                    isUndo: false
                });
                for (const seg of segs) {
                    queuedItems.push({ type: 'move', ...seg });
                }
            }
            const moveIndices = [];
            for (let i = 0; i < queuedItems.length; i++) {
                if (queuedItems[i].type === 'move') moveIndices.push(i);
            }
            for (let j = 0; j < moveIndices.length - 1; j++) {
                const idx = moveIndices[j];
                if (!queuedItems[idx].pauseAfterMs) {
                    queuedItems[idx].pauseAfterMs = 70;
                }
            }
            if (queuedItems.length > 0 && (engine.turn !== myColor || engine.status === 'finished')) {
                queuedItems.push({ type: 'turn_complete' });
            }

            const container = typeof document !== 'undefined' && typeof document.getElementById === 'function'
                ? document.getElementById('game-area')
                : null;
            const { me, opponent } = bgResolveParticipants(window._bgLastRes, myColor);
            window._bgIsApplyingMove = false;

            if (container && preVisualSnapshot && queuedItems.length > 0 && !bgIsReducedMotion()) {
                window._bgVisualQueue.push(...queuedItems);
                bgScheduleBotPollIfNeeded(engine, window._bgLastRes, myColor, opponent);
                await bgRunVisualQueue(container, preVisualSnapshot, {
                    engine,
                    res: window._bgLastRes,
                    myColor,
                    isMyTurn: engine.turn === myColor,
                    isStarting: engine.status === 'starting',
                    me,
                    opponent
                });
            } else {
                window.render_backgammon(window._bgLastRes, {
                    force: true,
                    fromAction: true,
                    clearDraft: true
                });
            }
            return true;
        }
    } catch (e) {
        // Fallback to manual play if auto commit fails
    } finally {
        window._bgIsApplyingMove = false;
    }
    return false;
};

window.bgPointClick = async function (idx) {
    if (Date.now() < window._bgSuppressClickUntil) return;

    const engine = window._bgEngine;
    if (!engine || !window._bgLastRes || window._bgIsApplyingMove) return;

    const myColor = window._bgMyColor;
    if (engine.turn !== myColor) {
        if (engine.status === 'playing') {
            bgShowHintToast('Сейчас ход соперника');
        }
        return;
    }

    if (engine.movesLeft.length === 0) {
        // Allow click to bubble up to bgBoardSurfaceClick for tap-to-roll
        return;
    }

    if (window._bgSelectedPoint !== null) {
        const moveDetails = bgGetCachedLegalMoveDetails(engine, window._bgSelectedPoint);
        if (moveDetails.has(idx)) {
            await window.bgExecuteMove(window._bgSelectedPoint, idx);
            return;
        }
    }

    if (idx === 'off') {
        if (window._bgSelectedPoint === null && engine.canBearOff(myColor)) {
            bgShowHintToast('Сначала выберите шашку в доме для выброса');
        }
        return;
    }

    const cell = engine.board[idx];
    if (cell && cell.player === myColor) {
        if (bgGetCachedLegalMoveDetails(engine, idx).size > 0) {
            window._bgSelectedPoint = window._bgSelectedPoint === idx ? null : idx;
            bgHaptic('selection');
        } else {
            window._bgSelectedPoint = null;
            bgHaptic('notification', 'warning');
            const reason = typeof engine.getMoveRejectionReason === 'function'
                ? engine.getMoveRejectionReason(idx, myColor)
                : 'Для этой шашки нет доступных ходов';
            if (reason) bgShowHintToast(reason);
        }
    } else {
        window._bgSelectedPoint = null;
    }

    window.render_backgammon(window._bgLastRes, { force: true });
};

window.bgPassTurn = async function () {
    const engine = window._bgEngine;
    if (!engine || engine.turn !== window._bgMyColor || window._bgIsApplyingMove) return;
    if (engine.movesLeft.length === 0 || engine.getMovablePoints().length > 0) return;

    window._bgIsApplyingMove = true;
    window._bgSelectedPoint = null;
    bgHaptic('impact', 'light');

    try {
        const res = await window.apiRequest({ action: 'game_action', type: 'pass_turn' });
        if (res?.status === 'ok' && res.state) {
            engine.syncState(res.state);
            if (window._bgLastRes?.room) {
                window._bgLastRes.room.game_state = res.state;
            }
            if (window._bgLastRes) {
                window.render_backgammon(window._bgLastRes, { force: true, fromAction: true });
            }
        } else {
            bgShowHintToast(res?.message || 'Не удалось передать ход');
        }
    } catch (e) {
        bgShowHintToast('Ошибка соединения при передаче хода');
    } finally {
        window._bgIsApplyingMove = false;
    }
};

window.bgConfirmRestartGame = function () {
    const restart = () => window.bgRestartGame();
    if (window.showConfirmation) {
        window.showConfirmation(
            'Начать заново',
            'Текущая партия будет сброшена для обоих игроков.',
            restart,
            { confirmText: 'Начать заново', isDanger: true }
        );
        return;
    }

    if (window.confirm('Начать партию заново?')) restart();
};

window.bgRestartGame = async function () {
    if (!window._bgLastRes?.is_host) return;

    const menu = typeof document.getElementById === 'function' ? document.getElementById('bg-game-menu') : null;
    if (menu) menu.classList?.remove?.('active');
    window._bgRulesOpen = false;

    window._bgSelectedPoint = null;
    window._bgLastMove = null;
    window._bgIsRolling = false;
    stopBackgammonDiceAnimation();

    try {
        const res = await window.apiRequest({ action: 'game_action', type: 'restart_game' });
        if (res?.status === 'ok' && res.state) {
            if (!window._bgEngine) {
                window._bgEngine = new BackgammonEngine();
            }
            window._bgEngine.reset();
            window._bgLastAnimatedMoveVersion = 0;
            window._bgEngine.syncState(res.state);
            if (window._bgLastRes?.room) {
                window._bgLastRes.room.game_state = res.state;
            }
            if (window._bgLastRes) {
                window.render_backgammon(window._bgLastRes, { force: true, fromAction: true });
            }
        } else if (window.showAlert) {
            window.showAlert('Ошибка', res?.message || 'Не удалось начать заново', 'error');
        }
    } catch (e) {
        if (window.showAlert) {
            window.showAlert('Ошибка', 'Не удалось перезапустить партию', 'error');
        }
    }
};

const BG_DIE_FACE_ROTATIONS = {
    1: { x: 0, y: 0 },
    2: { x: 0, y: -90 },
    3: { x: -90, y: 0 },
    4: { x: 90, y: 0 },
    5: { x: 0, y: 90 },
    6: { x: 0, y: 180 }
};

function bgBuild3DCubeHTML(dieColor = 'white') {
    const colorClass = dieColor === 'black' ? 'is-black' : 'is-white';
    return `
        <div class="bg-die-3d-cube ${colorClass}">
            <div class="bg-die-3d-core bg-die-3d-core--xy"></div>
            <div class="bg-die-3d-core bg-die-3d-core--yz"></div>
            <div class="bg-die-3d-core bg-die-3d-core--xz"></div>
            <div class="bg-die-3d-bevel bg-die-3d-bevel--1"></div>
            <div class="bg-die-3d-bevel bg-die-3d-bevel--2"></div>
            <div class="bg-die-3d-bevel bg-die-3d-bevel--3"></div>
            <div class="bg-die-3d-bevel bg-die-3d-bevel--4"></div>
            <div class="bg-die-3d-bevel bg-die-3d-bevel--5"></div>
            <div class="bg-die-3d-bevel bg-die-3d-bevel--6"></div>
            <div class="bg-die-3d-face bg-die-3d-face--1">${getDiceDots(1)}</div>
            <div class="bg-die-3d-face bg-die-3d-face--2">${getDiceDots(2)}</div>
            <div class="bg-die-3d-face bg-die-3d-face--3">${getDiceDots(3)}</div>
            <div class="bg-die-3d-face bg-die-3d-face--4">${getDiceDots(4)}</div>
            <div class="bg-die-3d-face bg-die-3d-face--5">${getDiceDots(5)}</div>
            <div class="bg-die-3d-face bg-die-3d-face--6">${getDiceDots(6)}</div>
        </div>
    `;
}

function bgGetDiceRollStage(wrapper) {
    const root = wrapper || (typeof document.querySelector === 'function' ? document.querySelector('.bg-wrapper') : null);
    if (!root || typeof root.querySelector !== 'function') return { stage: null, surface: null, board: null, controls: null };
    return {
        stage: root.querySelector('.bg-dice-roll-stage'),
        surface: root.querySelector('.bg-dice-surface'),
        board: root.querySelector('.bg-board'),
        controls: root.querySelector('.bg-controls')
    };
}

function bgSetBottomRollButtonRolling(wrapper, isRolling) {
    const { controls } = bgGetDiceRollStage(wrapper);
    if (!controls || typeof controls.querySelector !== 'function') return;
    const btn = controls.querySelector('.bg-primary-btn');
    if (!btn) return;
    controls._bgLastHtml = '';
    if (isRolling) {
        btn.disabled = true;
        btn.dataset.prevHtml = btn.dataset.prevHtml || btn.innerHTML;
        btn.innerHTML = '<i class="bi bi-dice-5-fill"></i> Бросаем...';
    } else if (btn.dataset.prevHtml) {
        btn.disabled = false;
        btn.innerHTML = btn.dataset.prevHtml;
        delete btn.dataset.prevHtml;
    }
}

function bgFlushDeferredRender() {
    if (window._bgDeferredRes && !window._bgIsRolling && !window._bgDiceAnimActive && !window._bgVisualAnimActive && !_bgDragState.active) {
        const nextRes = window._bgDeferredRes;
        window._bgDeferredRes = null;
        window.render_backgammon(nextRes);
    }
}

function bgCancelDiceRaf() {
    if (window._bgDiceRafId && typeof cancelAnimationFrame === 'function') {
        cancelAnimationFrame(window._bgDiceRafId);
    }
    window._bgDiceRafId = null;
}

window._bgDice3DInstance = null;
window._bgDice3DLoadPromise = null;
window._bgDice3DLifecycleBound = false;

function bgEnsureDice3DLoaded() {
    if (typeof window.BackgammonDice3D === 'function' && typeof window.CANNON === 'object') {
        return Promise.resolve(true);
    }
    if (window._bgDice3DLoadPromise) {
        return window._bgDice3DLoadPromise;
    }
    if (typeof document === 'undefined' || typeof document.createElement !== 'function' || !document.head) {
        return Promise.resolve(false);
    }
    const loadScript = (src) => new Promise(resolve => {
        const s = document.createElement('script');
        s.src = src;
        s.async = true;
        s.onload = () => resolve(true);
        s.onerror = () => resolve(false);
        document.head.appendChild(s);
    });
    window._bgDice3DLoadPromise = (async () => {
        try {
            const existingScript = typeof document.querySelector === 'function'
                ? document.querySelector('script[src*="games/backgammon/ui.js"]')
                : null;
            const existingCss = typeof document.querySelector === 'function'
                ? document.querySelector('link[href*="games/backgammon.css"]')
                : null;
            const versionMatch = existingScript?.src?.match(/\?v=([^&]+)/)
                || existingCss?.href?.match(/\?v=([^&]+)/);
            const suffix = versionMatch ? `?v=${versionMatch[1]}` : '';
            if (typeof window.CANNON !== 'object') {
                const cannonOk = await loadScript(`js/games/backgammon/cannon-es.min.js${suffix}`);
                if (!cannonOk || typeof window.CANNON !== 'object') {
                    return false;
                }
            }
            if (typeof window.BackgammonDice3D !== 'function') {
                const diceOk = await loadScript(`js/games/backgammon/dice3d.js${suffix}`);
                if (!diceOk) return false;
            }
            const ready = typeof window.BackgammonDice3D === 'function' && typeof window.CANNON === 'object';
            if (ready && !bgIsLowEndMode() && !bgIsReducedMotion()) {
                const wrapper = typeof document.querySelector === 'function' ? document.querySelector('.bg-wrapper') : null;
                const { stage } = bgGetDiceRollStage(wrapper);
                if (stage) {
                    const prewarmDice = bgGetOrCreateDice3D(stage);
                    prewarmDice?.schedulePrewarm?.(40);
                }
            }
            return ready;
        } catch (e) {
            return false;
        }
    })();
    return window._bgDice3DLoadPromise;
}

window.bgDisposeDice3D = function () {
    if (window._bgDice3DInstance) {
        try {
            window._bgDice3DInstance.dispose();
        } catch (e) {
            // ignore
        }
        window._bgDice3DInstance = null;
    }
};

function bgBindDice3DLifecycle() {
    if (window._bgDice3DLifecycleBound || typeof window.addEventListener !== 'function') return;
    window._bgDice3DLifecycleBound = true;
    window.addEventListener('screenChanged', (e) => {
        if (e?.detail?.screenId && e.detail.screenId !== 'screen-game') {
            window.bgDisposeDice3D();
        }
    });
    window.addEventListener('resize', () => {
        if (window._bgDice3DInstance && window._bgDice3DInstance.isReady()) {
            window._bgDice3DInstance.resize();
        }
    });
    window.addEventListener('lowEndModeChanged', (e) => {
        const enabled = Boolean(e?.detail?.enabled ?? bgIsLowEndMode());
        if (enabled) {
            window.bgDisposeDice3D();
            const wrapper = typeof document.querySelector === 'function' ? document.querySelector('.bg-wrapper') : null;
            const { stage, surface } = bgGetDiceRollStage(wrapper);
            if (stage) stage.innerHTML = '';
            if (surface) surface.classList?.remove?.('is-animating-hidden');
        } else if (!bgIsReducedMotion()) {
            bgEnsureDice3DLoaded();
        }
        const bgSwitch = typeof document.getElementById === 'function' ? document.getElementById('bg-setting-lowEndMode') : null;
        if (bgSwitch) bgSwitch.checked = enabled;
        if (window._bgLastRes) {
            window.render_backgammon(window._bgLastRes, { force: true, skipAnimations: true, keepDraft: Boolean(window._bgDraftTurn) });
        }
    });
}

function bgGetOrCreateDice3D(stage) {
    if (bgIsLowEndMode()) {
        if (window._bgDice3DInstance) {
            window.bgDisposeDice3D();
        }
        return null;
    }
    if (!stage || typeof window.BackgammonDice3D !== 'function') return null;
    bgBindDice3DLifecycle();
    if (window._bgDice3DInstance && window._bgDice3DInstance.isReady()) {
        window._bgDice3DInstance.attachTo(stage);
        return window._bgDice3DInstance;
    }
    if (window._bgDice3DInstance) {
        window.bgDisposeDice3D();
    }
    const inst = new window.BackgammonDice3D(stage);
    if (!inst.isReady()) {
        inst.dispose();
        return null;
    }
    window._bgDice3DInstance = inst;
    return inst;
}

function bgSyncSettledWebGLDice(wrapper, engine, diceStates) {
    const { stage, surface } = bgGetDiceRollStage(wrapper);
    if (!stage) return false;

    if (bgIsLowEndMode()) {
        if (window._bgDice3DInstance) {
            window.bgDisposeDice3D();
        }
        stage.innerHTML = '';
        if (surface) {
            surface.classList?.remove?.('is-animating-hidden');
        }
        return false;
    }

    const shouldRenderWebGL = !bgIsReducedMotion()
        && !bgIsLowEndMode()
        && !window._bgDiceAnimActive
        && engine
        && engine.status === 'playing'
        && Array.isArray(diceStates)
        && diceStates.length > 0;

    if (!shouldRenderWebGL) {
        if (window._bgDice3DInstance && !window._bgDiceAnimActive) {
            window._bgDice3DInstance.clear();
            if (engine && (engine.status === 'playing' || engine.status === 'starting')) {
                window._bgDice3DInstance.schedulePrewarm?.(40);
            }
        } else if (
            !bgIsReducedMotion() &&
            !bgIsLowEndMode() &&
            !window._bgDiceAnimActive &&
            engine &&
            (engine.status === 'playing' || engine.status === 'starting') &&
            typeof window.BackgammonDice3D === 'function' &&
            typeof window.CANNON === 'object'
        ) {
            const prewarmDice = bgGetOrCreateDice3D(stage);
            prewarmDice?.schedulePrewarm?.(40);
        }
        if (surface && !window._bgDiceAnimActive) {
            surface.classList?.remove?.('is-animating-hidden');
        }
        return false;
    }

    const webglDice = bgGetOrCreateDice3D(stage);
    if (!webglDice) {
        if (surface) surface.classList?.remove?.('is-animating-hidden');
        return false;
    }

    webglDice.setContextLostCallback(() => {
        const cur = bgGetDiceRollStage(wrapper);
        if (cur.surface) cur.surface.classList?.remove?.('is-animating-hidden');
    });

    if (webglDice.renderSettled(diceStates)) {
        if (surface) surface.classList?.add?.('is-animating-hidden');
        return true;
    }

    if (surface) surface.classList?.remove?.('is-animating-hidden');
    return false;
}

function bgClearDiceStage(wrapper, flushDeferred = true) {
    bgCancelDiceRaf();
    if (window._bgDice3DInstance && window._bgDice3DInstance.isReady()) {
        window._bgDice3DInstance.clear();
    }
    const { stage, surface } = bgGetDiceRollStage(wrapper);
    if (stage && (!window._bgDice3DInstance || !window._bgDice3DInstance.canvas || window._bgDice3DInstance.canvas.parentNode !== stage)) {
        stage.innerHTML = '';
    }
    if (surface) surface.classList?.remove?.('is-animating-hidden');
    window._bgDiceAnimActive = false;
    if (flushDeferred) {
        bgFlushDeferredRender();
    }
}

function bgBounceHeight(u) {
    // 3 parabolic arcs: main flight [0..0.52], bounce 1 [0.52..0.78], bounce 2 [0.78..0.93], settle [0.93..1]
    if (u < 0.52) {
        const p = u / 0.52;
        return Math.sin(p * Math.PI) * 1.0;
    }
    if (u < 0.78) {
        const p = (u - 0.52) / 0.26;
        return Math.sin(p * Math.PI) * 0.42;
    }
    if (u < 0.93) {
        const p = (u - 0.78) / 0.15;
        return Math.sin(p * Math.PI) * 0.15;
    }
    return 0;
}

function bgStartContinuousDiceRoll(wrapper, options = {}) {
    const noopController = {
        resolve: () => {},
        cancel: () => { bgClearDiceStage(wrapper, false); },
        finished: Promise.resolve()
    };

    if (bgIsReducedMotion() || typeof document.createElement !== 'function') {
        return noopController;
    }

    const { stage, surface, board } = bgGetDiceRollStage(wrapper);
    if (!stage) return noopController;

    // In low-end mode («Лёгкая графика»), never spawn WebGL or CSS 3D cubes; use lightweight 2D dice surface
    if (bgIsLowEndMode()) {
        if (window._bgDice3DInstance) {
            window.bgDisposeDice3D();
        }
        stage.innerHTML = '';
        if (surface) surface.classList?.remove?.('is-animating-hidden');
        if (!surface || options.mode === 'starting') {
            return noopController;
        }
        const count = Array.isArray(options.initialValues) && options.initialValues.length > 0
            ? options.initialValues.length
            : (Number(options.count) || 2);
        const dieColors = options.dieColors || Array.from({ length: count }, () => 'white');
        const render2DFaces = (faces) => {
            surface._bgSurfaceKey = '';
            surface.className = 'bg-dice-surface rolling visible';
            surface.innerHTML = faces.map((val, idx) => {
                const c = (dieColors[idx] || dieColors[0] || 'white') === 'black' ? 'is-black' : 'is-white';
                const v = Math.max(1, Math.min(6, Number(val) || 1));
                return `<div class="bg-die ${c} die-${v}">${getDiceDots(v)}</div>`;
            }).join('');
        };

        let cancelled = false;
        let resolvedValues = Array.isArray(options.initialValues) && options.initialValues.length > 0
            ? options.initialValues.map(v => Math.max(1, Math.min(6, Number(v) || 1)))
            : null;
        let tickTimer = null;
        let initialTimer = null;
        let finishTimer = null;
        let resolveFinished;
        const finished = new Promise(res => { resolveFinished = res; });

        const cleanup = () => {
            if (tickTimer) { clearInterval(tickTimer); tickTimer = null; }
            if (initialTimer) { clearTimeout(initialTimer); initialTimer = null; }
            if (finishTimer) { clearTimeout(finishTimer); finishTimer = null; }
            window._bgDiceAnimActive = false;
        };

        const scheduleSettle = (vals) => {
            if (cancelled || finishTimer) return;
            if (tickTimer) { clearInterval(tickTimer); tickTimer = null; }
            render2DFaces(vals);
            finishTimer = setTimeout(() => {
                cleanup();
                surface.classList?.remove?.('rolling');
                bgHaptic('impact', 'light');
                if (!options.skipDeferredFlush) {
                    bgFlushDeferredRender();
                }
                resolveFinished();
            }, 130);
        };

        window._bgDiceAnimActive = true;
        render2DFaces(Array.from({ length: count }, () => 1 + Math.floor(Math.random() * 6)));
        if (resolvedValues) {
            initialTimer = setTimeout(() => {
                initialTimer = null;
                if (!cancelled) scheduleSettle(resolvedValues);
            }, 110);
        } else {
            tickTimer = setInterval(() => {
                if (cancelled) return;
                render2DFaces(Array.from({ length: count }, () => 1 + Math.floor(Math.random() * 6)));
            }, 85);
        }

        return {
            resolve: (vals) => {
                if (cancelled || !Array.isArray(vals) || vals.length === 0) return;
                resolvedValues = vals.map(v => Math.max(1, Math.min(6, Number(v) || 1)));
                scheduleSettle(resolvedValues);
            },
            cancel: () => {
                cancelled = true;
                cleanup();
                surface.classList?.remove?.('rolling');
                resolveFinished();
            },
            finished
        };
    }

    // Prefer native WebGL watertight rounded-cube 3D dice when available
    const webglDice = bgGetOrCreateDice3D(stage);
    if (webglDice) {
        const mode = options.mode || 'playing';
        const keepStageUntilClear = Boolean(options.keepStageUntilClear);
        const keepSettledWebGL = Boolean(options.keepSettledWebGL) && mode === 'playing';
        window._bgDiceAnimActive = true;
        if (surface && mode !== 'starting') {
            surface.classList?.add?.('is-animating-hidden');
        }
        webglDice.setContextLostCallback(() => {
            const cur = bgGetDiceRollStage(wrapper);
            if (cur.surface) cur.surface.classList?.remove?.('is-animating-hidden');
        });
        const ctrl = webglDice.startRoll({
            ...options,
            onLanded: () => bgHaptic('impact', 'light')
        });
        const wrappedFinished = ctrl.finished.then(() => {
            if (keepSettledWebGL) {
                window._bgDiceAnimActive = false;
                if (Array.isArray(options.settledDiceStates) && options.settledDiceStates.length > 0) {
                    webglDice.renderSettled(options.settledDiceStates);
                }
                if (!options.skipDeferredFlush) {
                    bgFlushDeferredRender();
                }
            } else if (!keepStageUntilClear) {
                bgClearDiceStage(wrapper, !options.skipDeferredFlush);
            }
        });
        return {
            resolve: ctrl.resolve,
            cancel: () => {
                ctrl.cancel();
                bgClearDiceStage(wrapper, false);
            },
            finished: wrappedFinished
        };
    }

    bgCancelDiceRaf();
    const token = ++window._bgDiceAnimToken;
    const mode = options.mode || 'playing';
    const fromSide = options.fromSide || 'me';
    const initialValues = Array.isArray(options.initialValues) && options.initialValues.length > 0
        ? options.initialValues.map(v => Math.max(1, Math.min(6, Number(v) || 1)))
        : null;
    const count = initialValues ? initialValues.length : (Number(options.count) || 2);
    const dieColors = options.dieColors || Array.from({ length: count }, () => 'white');
    const dieSize = mode === 'starting' ? 44 : 40;
    const keepStageUntilClear = Boolean(options.keepStageUntilClear);

    const boardRect = typeof board?.getBoundingClientRect === 'function'
        ? board.getBoundingClientRect()
        : { width: 320, height: 380 };

    const spreadX = Math.min(boardRect.width * 0.36, 118);
    const launchY = (fromSide === 'opponent' ? -1 : 1) * Math.min(boardRect.height * 0.36, 138);

    window._bgDiceAnimActive = true;
    if (surface && mode !== 'starting') {
        surface.classList?.add?.('is-animating-hidden');
    }

    stage.innerHTML = '';

    const actors = Array.from({ length: count }, (_, idx) => {
        const color = dieColors[idx] || 'white';
        const startX = count === 1
            ? (fromSide === 'opponent' ? -spreadX * 0.5 : spreadX * 0.5)
            : (idx === 0 ? -spreadX : spreadX * 0.42);
        const endX = count === 1 ? 0 : (idx === 0 ? -27 : 27);
        const endY = mode === 'starting' ? 14 : (idx === 0 ? -3 : 3);
        const curveX = count === 1 ? (fromSide === 'opponent' ? 16 : -16) : (idx === 0 ? -22 : 24);
        const finalZ = count === 1 ? 0 : (idx === 0 ? -5 : 6);
        const dir = idx % 2 === 0 ? 1 : -1;

        const shadow = document.createElement('div');
        shadow.className = 'bg-die-3d-shadow';
        shadow.style.setProperty('--die-size', `${dieSize}px`);

        const carrier = document.createElement('div');
        carrier.className = `bg-die-3d-carrier ${color === 'black' ? 'is-black' : 'is-white'}`;
        carrier.style.setProperty('--die-size', `${dieSize}px`);
        carrier.style.setProperty('--die-half', `${dieSize / 2}px`);
        carrier.innerHTML = bgBuild3DCubeHTML(color);
        const cube = carrier.querySelector('.bg-die-3d-cube');

        stage.appendChild(shadow);
        stage.appendChild(carrier);

        return {
            shadow,
            carrier,
            cube,
            startX,
            endX,
            launchY,
            endY,
            curveX,
            finalZ,
            dir,
            delayMs: idx * 70,
            durationMs: mode === 'starting' ? 860 : 940,
            // Current rotation while waiting for server result
            curRx: dir * 60,
            curRy: -dir * 45,
            curRz: -dir * 42,
            // Locked landing interpolation parameters once server values arrive
            locked: false,
            lockU: 0,
            lockRx: 0,
            lockRy: 0,
            lockRz: 0,
            targetRx: 0,
            targetRy: 0,
            targetRz: finalZ,
            lastU: 0
        };
    });

    const lockActorTargets = (vals) => {
        actors.forEach((actor, idx) => {
            const val = Math.max(1, Math.min(6, Number(vals[idx] ?? vals[0]) || 1));
            const faceRot = BG_DIE_FACE_ROTATIONS[val] || BG_DIE_FACE_ROTATIONS[1];
            const lockU = Math.max(0, Math.min(0.45, actor.lastU));
            const remainingFrac = Math.max(0.4, 1 - lockU);
            const extraTurns = remainingFrac > 0.65 ? 2 : 1;

            // Pick target angle congruent to faceRot (mod 360) continuing in the actor's current spin direction
            const snapToDirection = (cur, base, dir, turns) => {
                const mod = ((base - cur) % 360 + 360) % 360;
                if (dir > 0) {
                    return cur + mod + 360 * turns;
                }
                const negMod = mod === 0 ? 0 : mod - 360;
                return cur + negMod - 360 * turns;
            };

            actor.locked = true;
            actor.lockU = lockU;
            actor.lockRx = actor.curRx;
            actor.lockRy = actor.curRy;
            actor.lockRz = actor.curRz;
            actor.targetRx = snapToDirection(actor.curRx, faceRot.x, actor.dir, extraTurns);
            actor.targetRy = snapToDirection(actor.curRy, faceRot.y, -actor.dir, extraTurns);
            actor.targetRz = actor.finalZ;
        });
    };

    let resolvedValues = initialValues;
    let resolvedAtMs = null;
    let cancelled = false;
    let resolveFinished;
    const finished = new Promise(res => { resolveFinished = res; });

    const renderActor = (actor, u, hoverPhaseMs) => {
        const clamped = Math.max(0, Math.min(1, u));
        actor.lastU = clamped;

        const travel = 1 - Math.pow(1 - clamped, 2.55);
        const lateralArc = Math.sin(clamped * Math.PI) * actor.curveX * (1 - clamped * 0.45);
        const x = actor.startX + (actor.endX - actor.startX) * travel + lateralArc;
        const groundY = actor.launchY + (actor.endY - actor.launchY) * travel;

        const h = bgBounceHeight(clamped);
        const liftY = h * 42;
        const liftZ = h * 115 - (1 - h) * (dieSize / 2);

        let rx, ry, rz;
        if (actor.locked) {
            const span = Math.max(0.001, 1 - actor.lockU);
            const localP = Math.max(0, Math.min(1, (clamped - actor.lockU) / span));
            const ease = 1 - Math.pow(1 - localP, 2.4);
            rx = actor.lockRx + (actor.targetRx - actor.lockRx) * ease;
            ry = actor.lockRy + (actor.targetRy - actor.lockRy) * ease;
            rz = actor.lockRz + (actor.targetRz - actor.lockRz) * ease;
        } else {
            // Smooth continuous air spin while server response is still in flight
            const spinSec = hoverPhaseMs / 1000;
            rx = actor.dir * (60 + spinSec * 780);
            ry = -actor.dir * (45 + spinSec * 680);
            rz = -actor.dir * 42 + Math.sin(spinSec * 7) * 28;
        }

        actor.curRx = rx;
        actor.curRy = ry;
        actor.curRz = rz;

        // Pure 3D translate3d (no 2D scale or opacity on preserve-3d carrier — prevents WebKit flattening)
        actor.carrier.style.transform = `translate3d(${x.toFixed(1)}px, ${(groundY - liftY).toFixed(1)}px, ${liftZ.toFixed(1)}px)`;
        if (actor.cube) {
            actor.cube.style.transform = `rotateX(${rx.toFixed(1)}deg) rotateY(${ry.toFixed(1)}deg) rotateZ(${rz.toFixed(1)}deg)`;
        }

        const shadowScale = 0.88 + h * 0.42;
        const shadowOpacity = Math.max(0.14, 0.44 - h * 0.28);
        actor.shadow.style.transform = `translate3d(${(x + h * 8).toFixed(1)}px, ${(groundY + 6 + h * 14).toFixed(1)}px, 0px) scale(${shadowScale.toFixed(3)})`;
        actor.shadow.style.opacity = shadowOpacity.toFixed(2);
    };

    if (resolvedValues) {
        lockActorTargets(resolvedValues);
    }

    // Paint initial launch frame synchronously
    for (const actor of actors) {
        renderActor(actor, 0, 0);
    }

    if (typeof requestAnimationFrame !== 'function') {
        const finishSync = (vals) => {
            if (vals) lockActorTargets(vals);
            for (const actor of actors) renderActor(actor, 1, 0);
            if (!keepStageUntilClear) {
                bgClearDiceStage(wrapper, !options.skipDeferredFlush);
            }
            resolveFinished();
        };
        if (resolvedValues) {
            setTimeout(() => finishSync(resolvedValues), 220);
        }
        return {
            resolve: (vals) => {
                if (cancelled) return;
                resolvedValues = vals;
                setTimeout(() => finishSync(vals), 180);
            },
            cancel: () => {
                cancelled = true;
                bgClearDiceStage(wrapper, false);
                resolveFinished();
            },
            finished
        };
    }

    const startedAt = typeof performance !== 'undefined' ? performance.now() : Date.now();
    const holdCapU = 0.34; // Peak of first parabolic arc if server response is delayed
    let pausedElapsedMs = 0;
    let lastFrameNow = startedAt;
    let settledHoldUntil = 0;

    const step = (now) => {
        if (cancelled || token !== window._bgDiceAnimToken) {
            resolveFinished();
            return;
        }

        const dtMs = Math.max(0, Math.min(50, now - lastFrameNow));
        lastFrameNow = now;
        const rawElapsed = now - startedAt;

        let allDone = Boolean(resolvedValues);
        for (const actor of actors) {
            const effectiveElapsed = rawElapsed - pausedElapsedMs - actor.delayMs;
            let u = effectiveElapsed / actor.durationMs;

            if (!resolvedValues && u >= holdCapU) {
                // Gently hold near arc apex while waiting for slow network
                u = holdCapU;
                allDone = false;
            } else if (u < 1) {
                allDone = false;
            }

            renderActor(actor, Math.max(0, Math.min(1, u)), rawElapsed);
        }

        if (!resolvedValues) {
            const leadU = (rawElapsed - pausedElapsedMs) / actors[0].durationMs;
            if (leadU >= holdCapU) {
                pausedElapsedMs += dtMs;
            }
        }

        if (!allDone) {
            window.ThemeManager?.recordGameAnimationFrame?.(now);
            window._bgDiceRafId = requestAnimationFrame(step);
            return;
        }

        // Brief 80ms settle beat on exact final server faces
        if (!settledHoldUntil) {
            settledHoldUntil = now + 80;
            bgHaptic('impact', 'light');
        }
        if (now < settledHoldUntil) {
            window._bgDiceRafId = requestAnimationFrame(step);
            return;
        }

        bgCancelDiceRaf();
        if (!keepStageUntilClear) {
            bgClearDiceStage(wrapper, !options.skipDeferredFlush);
        }
        resolveFinished();
    };

    window._bgDiceRafId = requestAnimationFrame(step);

    return {
        resolve: (vals) => {
            if (cancelled || token !== window._bgDiceAnimToken) return;
            if (!Array.isArray(vals) || vals.length === 0) return;
            resolvedValues = vals.map(v => Math.max(1, Math.min(6, Number(v) || 1)));
            resolvedAtMs = typeof performance !== 'undefined' ? performance.now() : Date.now();
            lockActorTargets(resolvedValues);
        },
        cancel: () => {
            cancelled = true;
            if (token === window._bgDiceAnimToken) {
                bgClearDiceStage(wrapper, false);
            }
            resolveFinished();
        },
        finished
    };
}

function bgPlay3DDiceLanding(wrapper, values, options = {}) {
    if (!Array.isArray(values) || values.length === 0) return Promise.resolve();
    const ctrl = bgStartContinuousDiceRoll(wrapper, {
        ...options,
        count: values.length,
        initialValues: values
    });
    return ctrl.finished.then(() => {
        if (options.skipPostRollCallbacks) return;
        bgScheduleAutoTurnActions(window._bgEngine, window._bgMyColor, Boolean(window._bgEngine?.hasLegalMoves?.()));
    });
}

window.bgRollForStart = async function () {
    if (window._bgIsRolling || window._bgIsApplyingMove) return;
    if (!window._bgEngine || window._bgEngine.status !== 'starting') return;

    window._bgIsRolling = true;
    bgHaptic('impact', 'medium');
    startBackgammonDiceAnimation();
    const wrapper = typeof document.querySelector === 'function' ? document.querySelector('.bg-wrapper') : null;
    bgSetBottomRollButtonRolling(wrapper, true);

    const rollCtrl = bgStartContinuousDiceRoll(wrapper, {
        count: 1,
        fromSide: 'me',
        mode: 'starting',
        dieColors: [window._bgMyColor],
        keepStageUntilClear: true,
        skipDeferredFlush: true
    });

    try {
        const res = await window.apiRequest({ action: 'game_action', type: 'roll_for_start' });
        if (res?.status === 'ok' && res.state) {
            window._bgEngine.syncState(res.state);
            if (window._bgLastRes?.room) {
                window._bgLastRes.room.game_state = res.state;
            }
            const startKey = window._bgEngine.startRollId > 0
                ? `${window._bgEngine.matchId || ''}:s:${window._bgEngine.startRollId}`
                : '';
            if (startKey) window._bgLastAnimatedStartRollKey = startKey;

            const rolledVal = Number(res.state.startingRolls?.[window._bgMyColor] || 0);
            if (rolledVal >= 1 && rolledVal <= 6 && !bgIsReducedMotion()) {
                rollCtrl.resolve([rolledVal]);
                await rollCtrl.finished;
            } else {
                rollCtrl.cancel();
                bgHaptic('impact', 'light');
            }
        } else {
            rollCtrl.cancel();
            bgShowHintToast(res?.message || 'Не удалось бросить кубик');
        }
    } catch (e) {
        rollCtrl.cancel();
        bgShowHintToast('Ошибка сети при броске кубика');
    } finally {
        bgCancelDiceRaf();
        window._bgIsRolling = false;
        window._bgDiceAnimActive = false;
        stopBackgammonDiceAnimation();
        if (window._bgLastRes) {
            window.render_backgammon(window._bgLastRes, { force: true, fromAction: true });
        } else {
            bgSetBottomRollButtonRolling(wrapper, false);
            bgClearDiceStage(wrapper, false);
        }
        bgFlushDeferredRender();
    }
};

window.bgRollDice = async function () {
    if (window._bgIsRolling || window._bgIsApplyingMove || window._bgVisualAnimActive) return false;

    const engine = window._bgEngine;
    if (!engine) return false;

    // Allow winner of starting roll to roll directly or active player in playing state
    const canRollFromStart = engine.status === 'starting' &&
        engine.startingRolls?.white &&
        engine.startingRolls?.black &&
        Number(engine.startingRolls.white) !== Number(engine.startingRolls.black) &&
        ((Number(engine.startingRolls.white) > Number(engine.startingRolls.black) ? 'white' : 'black') === window._bgMyColor);

    if (!canRollFromStart && (engine.status !== 'playing' || engine.turn !== window._bgMyColor || engine.movesLeft.length > 0)) {
        return false;
    }

    let rollSucceeded = false;
    window._bgIsRolling = true;
    bgHaptic('impact', 'medium');
    startBackgammonDiceAnimation();
    const wrapper = typeof document.querySelector === 'function' ? document.querySelector('.bg-wrapper') : null;
    bgSetBottomRollButtonRolling(wrapper, true);

    const myRollColor = window._bgMyColor === 'black' ? 'black' : 'white';
    const rollCtrl = bgStartContinuousDiceRoll(wrapper, {
        count: 2,
        fromSide: 'me',
        mode: 'playing',
        dieColors: [myRollColor, myRollColor],
        keepStageUntilClear: true,
        skipDeferredFlush: true
    });

    try {
        const res = await window.apiRequest({ action: 'game_action', type: 'roll_dice' });
        if (res?.status === 'ok' && res.state) {
            rollSucceeded = true;
            engine.syncState(res.state);
            if (window._bgLastRes?.room) {
                window._bgLastRes.room.game_state = res.state;
            }
            const rollKey = engine.rollId > 0 ? `${engine.matchId || ''}:r:${engine.rollId}` : '';
            if (rollKey) window._bgLastAnimatedRollKey = rollKey;

            const diceArr = Array.isArray(res.state.dice) ? res.state.dice : [];
            if (diceArr.length >= 2 && !bgIsReducedMotion()) {
                rollCtrl.resolve([Number(diceArr[0]), Number(diceArr[1])]);
                await rollCtrl.finished;
            } else {
                rollCtrl.cancel();
                bgHaptic('impact', 'light');
            }
        } else {
            rollCtrl.cancel();
            bgShowHintToast(res?.message || 'Не удалось бросить кубики');
        }
    } catch (e) {
        rollCtrl.cancel();
        bgShowHintToast('Ошибка соединения при броске кубиков');
    } finally {
        bgCancelDiceRaf();
        window._bgIsRolling = false;
        window._bgDiceAnimActive = false;
        stopBackgammonDiceAnimation();
        if (window._bgLastRes) {
            window.render_backgammon(window._bgLastRes, { force: true, fromAction: true });
        } else {
            bgSetBottomRollButtonRolling(wrapper, false);
            bgClearDiceStage(wrapper, false);
        }
        bgFlushDeferredRender();
    }
    if (rollSucceeded) {
        if (engine.status === 'playing' && engine.turn === window._bgMyColor && engine.movesLeft.length > 0 && !engine.hasLegalMoves()) {
            await window.bgAutoPassTurn();
        } else {
            await window.bgTryAutoBearOff();
        }
    }
    return rollSucceeded;
};

function startBackgammonDiceAnimation() {
    stopBackgammonDiceAnimation();
    window._bgRollingFaces = [
        1 + Math.floor(Math.random() * 6),
        1 + Math.floor(Math.random() * 6)
    ];
}

function stopBackgammonDiceAnimation() {
    if (window._bgRollingTimer) {
        clearInterval(window._bgRollingTimer);
        window._bgRollingTimer = null;
    }
}

window.bgSetMenuScreen = function (screen, event) {
    if (event) event.stopPropagation();
    window._bgMenuScreen = ['root', 'theme', 'gameplay', 'display'].includes(screen) ? screen : 'root';
    bgHaptic('selection');
    const menu = typeof document.getElementById === 'function' ? document.getElementById('bg-game-menu') : null;
    if (menu && window._bgLastRes) {
        bgSetCachedInnerHtml(menu, renderBgMenuOverlayContent(window._bgLastRes, bgGetColorLabel(window._bgMyColor)));
    }
};

window.bgToggleMenu = function (forceOpen) {
    const menu = typeof document.getElementById === 'function' ? document.getElementById('bg-game-menu') : null;
    if (!menu) return;
    if (window._bgRulesOpen) {
        window._bgRulesOpen = false;
        window._bgMenuScreen = 'root';
        menu.classList?.remove?.('active');
        if (window._bgLastRes) window.render_backgammon(window._bgLastRes, { force: true });
        return;
    }
    const willOpen = typeof forceOpen === 'boolean' ? forceOpen : !menu.classList?.contains?.('active');
    window._bgMenuScreen = 'root';
    if (willOpen) {
        if (window._bgLastRes) {
            bgSetCachedInnerHtml(menu, renderBgMenuOverlayContent(window._bgLastRes, bgGetColorLabel(window._bgMyColor)));
        }
        menu.classList?.add?.('active');
    } else {
        menu.classList?.remove?.('active');
    }
};

window.bgToggleRulesModal = function (event) {
    if (event) event.stopPropagation();
    window._bgRulesOpen = !window._bgRulesOpen;
    if (!window._bgRulesOpen) {
        window._bgMenuScreen = 'root';
    }
    const menu = typeof document.getElementById === 'function' ? document.getElementById('bg-game-menu') : null;
    if (menu) {
        if (window._bgRulesOpen) menu.classList?.add?.('active');
        else menu.classList?.remove?.('active');
    }
    bgHaptic('selection');
    if (window._bgLastRes) window.render_backgammon(window._bgLastRes, { force: true });
};

window.bgTogglePointNumbers = function () {
    window._bgShowPointNumbers = !window._bgShowPointNumbers;
    try {
        localStorage.setItem('bg_show_point_numbers', window._bgShowPointNumbers ? '1' : '0');
    } catch (e) {
        // ignore
    }
    bgHaptic('selection');
    if (window._bgLastRes) window.render_backgammon(window._bgLastRes, { force: true });
};

window.bgToggleLowEndMode = function (checked) {
    const next = typeof checked === 'boolean' ? checked : !bgIsLowEndMode();
    if (typeof window.toggleSetting === 'function') {
        window.toggleSetting('lowEndMode', next);
    } else if (window.ThemeManager && typeof window.ThemeManager.toggleSetting === 'function') {
        window.ThemeManager.toggleSetting('lowEndMode', next);
    } else if (document.body?.classList) {
        document.body.classList.toggle('low-end-mode', next);
    }
    if (next && window._bgDice3DInstance) {
        window.bgDisposeDice3D();
    }
    if (window._bgLastRes) {
        window.render_backgammon(window._bgLastRes, { force: true, skipAnimations: true, keepDraft: Boolean(window._bgDraftTurn) });
    }
};

window.bgAcknowledgeStart = async function () {
    if (window._bgEngine && window._bgEngine.status === 'starting') {
        try {
            const res = await window.apiRequest({ action: 'game_action', type: 'acknowledge_start' });
            if (res?.status === 'ok' && res.state) {
                window._bgEngine.syncState(res.state);
                if (window._bgLastRes?.room) {
                    window._bgLastRes.room.game_state = res.state;
                }
            }
        } catch (e) {
            // ignore transient error
        }
        if (window._bgLastRes) window.render_backgammon(window._bgLastRes, { force: true, fromAction: true });
    }
};

window.bgToggleOrientation = function () {
    // Legacy handler preserved for compatibility: toggles point numbering without forcing broken 3-column layout on portrait phones
    window.bgTogglePointNumbers();
};

function bgRenderCheckersStackHtml(cell, isTop) {
    if (!cell || cell.count <= 0) {
        return { piecesHTML: '', stackCount: 0, denseStackClass: '' };
    }
    const total = Math.max(0, Math.min(15, Number(cell.count)));
    const denseStackClass = total >= 8 ? 'is-dense-stack' : '';
    const maxStackSpan = 74;
    const idealStep = 14.2;
    const step = total > 1 ? Math.min(idealStep, maxStackSpan / (total - 1)) : 0;

    let piecesHTML = '';
    for (let p = 0; p < total; p++) {
        const colorClass = cell.player === 'white' ? 'bg-checker-white' : 'bg-checker-black';
        const offsetPercent = (p * step).toFixed(2);
        const posStyle = isTop ? `top: ${offsetPercent}%;` : `bottom: ${offsetPercent}%;`;
        const zIndex = p + 10;
        const isTopDisc = p === total - 1;

        piecesHTML += `
                    <div class="bg-checker ${colorClass} ${isTopDisc ? 'is-top-disc' : ''}" style="${posStyle} z-index:${zIndex};">
                        <div class="bg-checker-inner"></div>
                    </div>`;
    }
    return { piecesHTML, stackCount: total, denseStackClass };
}

function bgPatchBoardPoints(dom, engine, { myColor, isMyTurn, movablePoints, selectedMoveDetails, lastMoveHighlights }) {
    const selectedPt = window._bgSelectedPoint;
    const legalMoveDetails = selectedMoveDetails || (selectedPt !== null ? engine.getLegalMoveDetails(selectedPt) : new Map());
    const movableSet = new Set(isMyTurn ? (movablePoints || engine.getMovablePoints()) : []);
    const oppLastMoveSources = lastMoveHighlights?.oppLastMoveSources || null;
    const oppLastMoveTargets = lastMoveHighlights?.oppLastMoveTargets || null;

    // Collect intermediate waypoints for multi-die moves directly from already-computed legalMoveDetails
    const waypointSet = new Set();
    if (selectedPt !== null) {
        for (const [target, diceSeq] of legalMoveDetails.entries()) {
            if (!Array.isArray(diceSeq) || diceSeq.length <= 1) continue;
            let cur = Number(selectedPt);
            if (!Number.isFinite(cur)) continue;
            for (let s = 0; s < diceSeq.length - 1; s++) {
                cur = (cur - Number(diceSeq[s]) + 24) % 24;
                waypointSet.add(cur);
            }
        }
    }

    const myHeadIdx = myColor === 'white' ? 23 : 11;

    for (let i = 0; i < 24; i++) {
        const pt = dom.points[i];
        if (!pt || !pt.el) continue;

        const ptEl = pt.el;
        const isTop = pt.isTop;
        const cell = engine.board[i];
        const isSelected = selectedPt === i;
        const isLegalTarget = legalMoveDetails.has(i);
        const isWaypoint = !isLegalTarget && waypointSet.has(i);
        const isMovableSource = movableSet.has(i);
        const isMyHead = i === myHeadIdx;
        const isLastMoveSource = Boolean(oppLastMoveSources && oppLastMoveSources.has(i));
        const isLastMoveTarget = Boolean(oppLastMoveTargets && oppLastMoveTargets.has(i));

        bgToggleClassIfChanged(ptEl, 'bg-selected-point-top', isSelected && isTop);
        bgToggleClassIfChanged(ptEl, 'bg-selected-point', isSelected && !isTop);
        bgToggleClassIfChanged(ptEl, 'bg-movable-point', isMovableSource);
        bgToggleClassIfChanged(ptEl, 'bg-is-target-point', isLegalTarget);
        bgToggleClassIfChanged(ptEl, 'bg-head-point', isMyHead);
        bgToggleClassIfChanged(ptEl, 'bg-last-move-source', isLastMoveSource);
        bgToggleClassIfChanged(ptEl, 'bg-recent-move', isLastMoveTarget);

        const nextCount = (cell && cell.count > 0) ? Math.max(0, Math.min(15, Number(cell.count))) : 0;
        const nextPlayer = nextCount > 0 ? (cell.player === 'white' ? 'white' : 'black') : '';
        const prevPlayer = ptEl.getAttribute('data-player') || '';
        const prevCount = ptEl.getAttribute('data-count');

        if (prevPlayer !== nextPlayer || prevCount !== String(nextCount)) {
            const { piecesHTML, stackCount, denseStackClass } = bgRenderCheckersStackHtml(cell, isTop);
            if (pt.checkersEl) {
                pt.checkersEl.innerHTML = piecesHTML;
                bgToggleClassIfChanged(pt.checkersEl, 'is-dense-stack', Boolean(denseStackClass));
            }
            ptEl.setAttribute('data-player', nextPlayer);
            ptEl.setAttribute('data-count', String(stackCount));
        }

        const diceLabel = isLegalTarget ? formatDiceUsed(legalMoveDetails.get(i)) : '';
        const nextOverlayKey = isLegalTarget ? `t:${diceLabel}` : (isWaypoint ? 'w' : '');
        if (pt.overlayKey !== nextOverlayKey) {
            if (isLegalTarget) {
                if (pt.overlayEl && pt.overlayType === 'target' && pt.overlaySpanEl) {
                    pt.overlaySpanEl.textContent = diceLabel;
                } else {
                    if (pt.overlayEl) pt.overlayEl.remove?.();
                    const targetEl = document.createElement('div');
                    targetEl.className = `bg-legal-target ${isTop ? 'is-top' : 'is-bottom'}`;
                    const pipEl = document.createElement('div');
                    pipEl.className = 'bg-target-pip';
                    const spanEl = document.createElement('span');
                    spanEl.textContent = diceLabel;
                    targetEl.appendChild(pipEl);
                    targetEl.appendChild(spanEl);
                    ptEl.appendChild(targetEl);
                    pt.overlayEl = targetEl;
                    pt.overlaySpanEl = spanEl;
                    pt.overlayType = 'target';
                }
            } else if (isWaypoint) {
                if (pt.overlayEl) pt.overlayEl.remove?.();
                const wpEl = document.createElement('div');
                wpEl.className = 'bg-waypoint-marker';
                ptEl.appendChild(wpEl);
                pt.overlayEl = wpEl;
                pt.overlaySpanEl = null;
                pt.overlayType = 'waypoint';
            } else {
                if (pt.overlayEl) pt.overlayEl.remove?.();
                pt.overlayEl = null;
                pt.overlaySpanEl = null;
                pt.overlayType = '';
            }
            pt.overlayKey = nextOverlayKey;
        }
    }
}

function bgMeasureTopCheckerRect(wrapper, pointAttr, player) {
    if (!wrapper || typeof wrapper.querySelector !== 'function') return null;
    if (pointAttr === null || pointAttr === undefined) return null;
    const pointEl = (pointAttr === 'off' && player)
        ? (wrapper.querySelector(`.bg-tray-slot[data-bg-tray-color="${player}"]`) || wrapper.querySelector('[data-bg-point="off"]'))
        : wrapper.querySelector(`[data-bg-point="${pointAttr}"]`);
    if (!pointEl || typeof pointEl.getBoundingClientRect !== 'function') return null;

    const el = pointAttr === 'off'
        ? (pointEl.querySelector?.('.bg-tray-disc:last-child') || pointEl.querySelector?.('.bg-tray-stack'))
        : pointEl.querySelector?.('.bg-checker:last-child');
    const rect = (el && typeof el.getBoundingClientRect === 'function')
        ? el.getBoundingClientRect()
        : pointEl.getBoundingClientRect();
    if (!rect || !rect.width) return null;
    return { el: el || null, pointEl, rect };
}

function bgSyncTrayLabel(wrapper, playerColor, offCount) {
    if (!wrapper || typeof wrapper.querySelector !== 'function') return;
    const trayEl = wrapper.querySelector(`.bg-tray-slot[data-bg-tray-color="${playerColor}"]`);
    if (!trayEl) return;
    if (trayEl.querySelector?.('.bg-tray-target-badge')) return;
    let labelEl = trayEl.querySelector?.('.bg-tray-label');
    if (offCount > 0) {
        if (!labelEl && typeof document !== 'undefined' && typeof document.createElement === 'function') {
            labelEl = document.createElement('div');
            labelEl.className = 'bg-tray-label';
            if (trayEl.classList?.contains?.('bg-tray-opponent')) {
                trayEl.insertBefore?.(labelEl, trayEl.firstChild);
            } else {
                trayEl.appendChild?.(labelEl);
            }
        }
        if (labelEl) {
            labelEl.textContent = `${offCount}/15`;
            if (labelEl.style) labelEl.style.display = '';
        }
    } else if (labelEl) {
        labelEl.textContent = '';
        if (labelEl.style) labelEl.style.display = 'none';
    }
    if (trayEl.classList?.contains?.('bg-tray-me')) {
        trayEl.setAttribute?.('data-footer-key', offCount > 0 ? `label:${offCount}` : '');
        const boardContainer = wrapper.querySelector?.('.bg-board-container');
        const dom = boardContainer?._bgDom;
        if (dom && dom.myTrayEl === trayEl) {
            if (offCount > 0 && labelEl) {
                dom.myTrayFooterEl = labelEl;
                dom.myTrayFooterType = 'label';
                dom.myTrayBadgeSpanEl = null;
            } else {
                dom.myTrayFooterEl = null;
                dom.myTrayFooterType = '';
                dom.myTrayBadgeSpanEl = null;
            }
        }
    }
}

function bgPatchVisualMovePoints(wrapper, visualEngine, step, myColor) {
    if (!wrapper || !visualEngine || !step || typeof wrapper.querySelector !== 'function') return false;
    const isFlipped = myColor === 'black';
    const patchOne = (attr, isDestination) => {
        if (attr === 'off') {
            const trayEl = wrapper.querySelector(`.bg-tray-slot[data-bg-tray-color="${step.player}"]`) || wrapper.querySelector('[data-bg-point="off"]');
            if (!trayEl) return false;
            const offCount = step.player === 'white' ? Number(visualEngine.whiteOff || 0) : Number(visualEngine.blackOff || 0);
            const stackEl = trayEl.querySelector?.('.bg-tray-stack');
            if (!stackEl) return false;
            stackEl.innerHTML = renderTrayCheckers(offCount, step.player);
            trayEl.setAttribute?.('data-off-count', String(offCount));
            if (!isDestination) {
                bgSyncTrayLabel(wrapper, step.player, offCount);
            }
            return true;
        }
        const idx = Number(attr);
        if (!Number.isFinite(idx)) return false;
        const ptEl = wrapper.querySelector(`[data-bg-point="${idx}"]`);
        const checkersEl = ptEl?.querySelector?.('.checkers-container');
        if (!ptEl || !checkersEl) return false;
        const isTop = isFlipped ? (idx >= 0 && idx <= 11) : (idx >= 12 && idx <= 23);
        const cell = visualEngine.board[idx];
        const { piecesHTML, stackCount, denseStackClass } = bgRenderCheckersStackHtml(cell, isTop);
        checkersEl.innerHTML = piecesHTML;
        ptEl.setAttribute?.('data-player', stackCount > 0 ? (cell?.player === 'white' ? 'white' : 'black') : '');
        ptEl.setAttribute?.('data-count', String(stackCount));
        checkersEl.classList?.toggle?.('is-dense-stack', Boolean(denseStackClass));
        return true;
    };
    const okFrom = patchOne(step.from, false);
    const okTo = patchOne(step.to, true);
    if (okFrom && okTo && typeof visualEngine.getPipCount === 'function') {
        for (const color of ['white', 'black']) {
            const pipsEl = wrapper.querySelector(`[data-bg-pips-color="${color}"] b`);
            if (pipsEl) {
                pipsEl.textContent = String(visualEngine.getPipCount(color));
            }
        }
        const navHeader = wrapper.querySelector('.bg-nav-header');
        if (navHeader) navHeader._bgLastHtml = '';
        const playerSection = wrapper.querySelector('.bg-player-section');
        if (playerSection) playerSection._bgLastHtml = '';
    }
    return okFrom && okTo;
}

function bgAnimateCheckerFlight(wrapper, step, startRect, targetRect, landedChecker, animOpts = {}) {
    return new Promise((resolve) => {
        const done = () => {
            if (landedChecker && landedChecker.style) landedChecker.style.visibility = '';
            if (typeof animOpts.onDone === 'function') animOpts.onDone();
            resolve();
        };

        if (!wrapper || !step || !startRect || !targetRect || bgIsReducedMotion() || typeof document.createElement !== 'function') {
            done();
            return;
        }

        const startX = startRect.left;
        const startY = startRect.top;
        const startW = Math.max(18, Math.round(startRect.width || 28));
        const startH = Math.max(18, Math.round(startRect.height || startW));
        const endW = Math.max(12, Math.round(targetRect.width || startW));
        const endH = Math.max(8, Math.round(targetRect.height || startH));
        const startCenterX = startX + startW / 2;
        const startCenterY = startY + startH / 2;
        const endCenterX = targetRect.left + endW / 2;
        const endCenterY = targetRect.top + endH / 2;
        const endX = targetRect.left + (endW - startW) / 2;
        const endY = targetRect.top + (endH - startH) / 2;

        const dx = endCenterX - startCenterX;
        const dy = endCenterY - startCenterY;
        const dist = Math.hypot(dx, dy);
        const boardWidth = wrapper.querySelector?.('.bg-board')?.getBoundingClientRect?.().width || 360;
        const normDist = Math.min(1, dist / Math.max(240, boardWidth * 1.15));
        const isCompoundSegment = Boolean(animOpts.isCompoundSegment);
        const lowEnd = bgIsLowEndMode();
        const duration = lowEnd
            ? (isCompoundSegment ? Math.round(200 + normDist * 25) : Math.round(205 + normDist * 35))
            : (isCompoundSegment
                ? Math.round(420 + normDist * 220)
                : Math.round(460 + normDist * 270));
        const arcLift = isCompoundSegment
            ? Math.round(12 + normDist * 8)
            : Math.round(14 + normDist * 10);

        const flyer = document.createElement('div');
        const colorClass = step.player === 'white' ? 'bg-checker-white' : 'bg-checker-black';
        flyer.className = `bg-flying-checker ${colorClass}`;
        flyer.style.width = `${startW}px`;
        flyer.style.height = `${startH}px`;
        flyer.style.transform = `translate3d(${startX.toFixed(2)}px, ${startY.toFixed(2)}px, 0) scale(1, 1)`;
        if (flyer.dataset) {
            flyer.dataset.animDuration = String(duration);
            flyer.dataset.from = String(step.from);
            flyer.dataset.to = String(step.to);
        }
        flyer.innerHTML = '<div class="bg-checker-inner"></div>';

        if (landedChecker && landedChecker.style) {
            landedChecker.style.visibility = 'hidden';
        }

        const animLayer = wrapper.querySelector?.('.bg-anim-layer') || wrapper;
        animLayer.appendChild(flyer);

        const finish = () => {
            if (landedChecker && landedChecker.style) landedChecker.style.visibility = '';
            flyer.remove?.();
            if (typeof animOpts.onDone === 'function') animOpts.onDone();
            resolve();
        };

        const token = animOpts.token;
        if (typeof requestAnimationFrame === 'function') {
            let startTime = null;
            const stepFrame = (now) => {
                if (token !== undefined && token !== window._bgVisualAnimToken) {
                    finish();
                    return;
                }
                window.ThemeManager?.recordGameAnimationFrame?.(now);
                if (startTime === null) startTime = now;
                const u = Math.max(0, Math.min(1, (now - startTime) / duration));
                const eased = u < 0.5
                    ? 4 * u * u * u
                    : 1 - Math.pow(-2 * u + 2, 3) / 2;
                const arc = Math.sin(Math.PI * u);
                const liftScale = 1 + arc * 0.1;
                const sx = (startW > 0 ? (1 + ((endW - startW) / startW) * eased) : 1) * liftScale;
                const sy = (startH > 0 ? (1 + ((endH - startH) / startH) * eased) : 1) * liftScale;
                const centerX = startCenterX + dx * eased;
                const centerY = startCenterY + dy * eased - arc * arcLift;
                const x = centerX - startW / 2;
                const y = centerY - startH / 2;

                flyer.style.transform = `translate3d(${x.toFixed(2)}px, ${y.toFixed(2)}px, 0) scale(${sx.toFixed(4)}, ${sy.toFixed(4)})`;

                if (u < 1) {
                    requestAnimationFrame(stepFrame);
                } else {
                    finish();
                }
            };
            requestAnimationFrame(stepFrame);
        } else if (typeof flyer.animate === 'function') {
            const anim = flyer.animate([
                { transform: `translate3d(${startX}px, ${startY}px, 0) scale(1)` },
                { transform: `translate3d(${startX + dx * 0.5}px, ${startY + dy * 0.5 - arcLift}px, 0) scale(1.1)`, offset: 0.5 },
                { transform: `translate3d(${endX}px, ${endY}px, 0) scale(1)` }
            ], {
                duration,
                easing: 'cubic-bezier(0.45, 0, 0.55, 1)',
                fill: 'forwards'
            });
            anim.onfinish = finish;
            anim.oncancel = finish;
        } else {
            setTimeout(finish, duration);
        }
    });
}

function bgAnimateRecentMove(wrapper, lastMove, onDone = null, animOpts = {}) {
    if (!wrapper || !lastMove || bgIsReducedMotion()) {
        if (typeof onDone === 'function') onDone();
        return;
    }
    const startInfo = bgMeasureTopCheckerRect(wrapper, lastMove.from, lastMove.player);
    const endInfo = bgMeasureTopCheckerRect(wrapper, lastMove.to, lastMove.player);
    if (!startInfo || !endInfo) {
        if (typeof onDone === 'function') onDone();
        return;
    }
    bgAnimateCheckerFlight(wrapper, lastMove, startInfo.rect, endInfo.rect, endInfo.el, {
        ...animOpts,
        onDone
    });
}

async function bgRunVisualQueue(container, preVisualSnapshot, finalCtx) {
    if (window._bgVisualAnimActive) return;
    if (!container || !preVisualSnapshot || !finalCtx?.engine) return;

    window._bgVisualAnimActive = true;
    window._bgOppAnimRunning = true;
    const token = ++window._bgVisualAnimToken;

    const visualEngine = new window.BackgammonEngine();
    visualEngine.syncState(preVisualSnapshot);

    const ensureWrapperRendered = () => {
        let wrapper = container.querySelector?.('.bg-wrapper') || (typeof document.getElementById === 'function' ? document.getElementById('bg-wrapper') : null);
        if (!wrapper || !wrapper.querySelector?.('.bg-board') || !wrapper.querySelector?.('.bg-anim-layer')) {
            renderBgBoard(
                container,
                visualEngine,
                finalCtx.res,
                finalCtx.myColor,
                visualEngine.turn === finalCtx.myColor,
                visualEngine.status === 'starting',
                finalCtx.me,
                finalCtx.opponent,
                { force: true, visualOnly: true }
            );
            wrapper = container.querySelector?.('.bg-wrapper') || (typeof document.getElementById === 'function' ? document.getElementById('bg-wrapper') : null);
        }
        return wrapper;
    };

    try {
        while (window._bgVisualQueue && window._bgVisualQueue.length > 0) {
            if (token !== window._bgVisualAnimToken) return;
            const item = window._bgVisualQueue.shift();
            if (!item) continue;

            if (item.type === 'move') {
                const wrapper = ensureWrapperRendered();
                const startInfo = bgMeasureTopCheckerRect(wrapper, item.from, item.player);
                bgApplyVisualStepToEngine(visualEngine, item);
                const patched = bgPatchVisualMovePoints(wrapper, visualEngine, item, finalCtx.myColor);
                if (!patched) {
                    renderBgBoard(
                        container,
                        visualEngine,
                        finalCtx.res,
                        finalCtx.myColor,
                        visualEngine.turn === finalCtx.myColor,
                        visualEngine.status === 'starting',
                        finalCtx.me,
                        finalCtx.opponent,
                        { force: true, visualOnly: true }
                    );
                }
                const liveWrapper = container.querySelector?.('.bg-wrapper') || wrapper;
                const endInfo = bgMeasureTopCheckerRect(liveWrapper, item.to, item.player);
                const syncLandedTray = () => {
                    if (item.to === 'off') {
                        const offCount = item.player === 'white'
                            ? Number(visualEngine.whiteOff || 0)
                            : Number(visualEngine.blackOff || 0);
                        bgSyncTrayLabel(liveWrapper, item.player, offCount);
                    }
                };
                if (startInfo && endInfo) {
                    await bgAnimateCheckerFlight(liveWrapper, item, startInfo.rect, endInfo.rect, endInfo.el, {
                        isCompoundSegment: Boolean(item.isCompoundSegment),
                        token,
                        onDone: syncLandedTray
                    });
                } else {
                    syncLandedTray();
                }
                if (token !== window._bgVisualAnimToken) return;
                if (item.pauseAfterMs > 0 && !bgIsReducedMotion()) {
                    await new Promise(resolve => setTimeout(resolve, item.pauseAfterMs));
                    if (token !== window._bgVisualAnimToken) return;
                }
            } else if (item.type === 'turn_complete') {
                visualEngine.dice = [];
                visualEngine.movesLeft = [];
                visualEngine.turn = finalCtx.engine.turn;
                visualEngine.status = finalCtx.engine.status;
                visualEngine.winner = finalCtx.engine.winner;
                renderBgBoard(
                    container,
                    visualEngine,
                    finalCtx.res,
                    finalCtx.myColor,
                    visualEngine.turn === finalCtx.myColor,
                    visualEngine.status === 'starting',
                    finalCtx.me,
                    finalCtx.opponent,
                    { force: true, visualOnly: true }
                );
                if (!bgIsReducedMotion()) {
                    await new Promise(resolve => setTimeout(resolve, 110));
                    if (token !== window._bgVisualAnimToken) return;
                }
            } else if (item.type === 'roll') {
                visualEngine.syncState(bgCloneBoardState(finalCtx.engine));
                renderBgBoard(
                    container,
                    visualEngine,
                    finalCtx.res,
                    finalCtx.myColor,
                    visualEngine.turn === finalCtx.myColor,
                    visualEngine.status === 'starting',
                    finalCtx.me,
                    finalCtx.opponent,
                    { force: true, visualOnly: true, hideSettledDice: true }
                );
                const wrapper = container.querySelector?.('.bg-wrapper') || (typeof document.getElementById === 'function' ? document.getElementById('bg-wrapper') : null);
                if (item.mode === 'playing') {
                    window._bgLastAnimatedRollKey = item.rollKey;
                    await bgPlay3DDiceLanding(wrapper, item.values, {
                        fromSide: item.fromSide,
                        mode: 'playing',
                        dieColors: item.dieColors,
                        keepSettledWebGL: true,
                        settledDiceStates: item.diceStates,
                        skipDeferredFlush: true,
                        skipPostRollCallbacks: true
                    });
                } else if (item.mode === 'starting') {
                    window._bgLastAnimatedStartRollKey = item.rollKey;
                    await bgPlay3DDiceLanding(wrapper, item.values, {
                        fromSide: item.fromSide,
                        mode: 'starting',
                        dieColors: item.dieColors,
                        skipDeferredFlush: true,
                        skipPostRollCallbacks: true
                    });
                }
                if (token !== window._bgVisualAnimToken) return;
            }
        }
    } finally {
        if (token === window._bgVisualAnimToken) {
            window._bgVisualAnimActive = false;
            window._bgOppAnimRunning = false;

            const curEngine = window._bgEngine || finalCtx.engine;
            const curRes = window._bgLastRes || finalCtx.res;
            const curIsMyTurn = curEngine.turn === finalCtx.myColor;
            renderBgBoard(
                container,
                curEngine,
                curRes,
                finalCtx.myColor,
                curIsMyTurn,
                curEngine.status === 'starting',
                finalCtx.me,
                finalCtx.opponent,
                { force: true, skipAnimations: true }
            );

            if (window._bgDeferredRes) {
                bgFlushDeferredRender();
            }
            const latestEngine = window._bgEngine || curEngine;
            if (!window._bgVisualAnimActive && !window._bgDiceAnimActive && !window._bgIsRolling) {
                bgScheduleAutoTurnActions(latestEngine, finalCtx.myColor, latestEngine.getMovablePoints().length > 0);
            }
        }
    }
}

function bgFlushOppAnimQueue(wrapper) {
    if (window._bgVisualAnimActive) return;
    const container = typeof document.getElementById === 'function' ? document.getElementById('game-area') : null;
    if (container && window._bgVisualQueue && window._bgVisualQueue.length > 0 && window._bgEngine && window._bgLastRes) {
        const myColor = window._bgMyColor;
        const players = window._bgLastRes?.room?.players || window._bgLastRes?.players || [];
        bgRunVisualQueue(container, bgCloneBoardState(window._bgEngine), {
            engine: window._bgEngine,
            res: window._bgLastRes,
            myColor,
            isMyTurn: window._bgEngine.turn === myColor,
            isStarting: window._bgEngine.status === 'starting',
            me: players[0] || { first_name: 'Вы' },
            opponent: players[1] || { first_name: 'Соперник' }
        });
    }
}

function bgBindBoardInteractions(wrapper) {
    if (!wrapper || typeof wrapper.addEventListener !== 'function') return;
    if (wrapper.dataset && wrapper.dataset.bgGesturesBound === '1') return;
    if (wrapper.dataset) wrapper.dataset.bgGesturesBound = '1';

    const onResize = () => {
        bgSyncOrientationClass(wrapper);
    };
    if (typeof window.addEventListener === 'function') {
        window.addEventListener('resize', onResize, { passive: true });
    }

    const cleanupDrag = () => {
        if (_bgDragState.ghostEl) {
            _bgDragState.ghostEl.remove?.();
            _bgDragState.ghostEl = null;
        }
        if (typeof wrapper.querySelectorAll === 'function') {
            wrapper.querySelectorAll('.bg-drop-hover').forEach(el => el.classList?.remove?.('bg-drop-hover'));
        }
        _bgDragState.tracking = false;
        _bgDragState.active = false;
        _bgDragState.pointerId = null;
        _bgDragState.fromIndex = null;
        _bgDragState.hoverTarget = null;
    };

    wrapper.addEventListener('pointerdown', (e) => {
        if (e.button !== undefined && e.button !== 0) return;
        const engine = window._bgEngine;
        if (!engine || engine.status !== 'playing' || engine.turn !== window._bgMyColor || window._bgIsApplyingMove) return;

        const pointEl = e.target?.closest?.('[data-bg-point]');
        if (!pointEl) return;

        const rawAttr = pointEl.getAttribute('data-bg-point');
        if (rawAttr === 'off') return;
        const ptIdx = Number(rawAttr);
        if (!Number.isFinite(ptIdx)) return;

        const movable = bgGetCachedMovablePoints(engine);
        if (!movable.includes(ptIdx)) return;

        _bgDragState.tracking = true;
        _bgDragState.active = false;
        _bgDragState.pointerId = e.pointerId;
        _bgDragState.fromIndex = ptIdx;
        _bgDragState.startX = e.clientX;
        _bgDragState.startY = e.clientY;
        _bgDragState.hoverTarget = null;
    });

    wrapper.addEventListener('pointermove', (e) => {
        if (!_bgDragState.tracking || e.pointerId !== _bgDragState.pointerId) return;

        const dx = e.clientX - _bgDragState.startX;
        const dy = e.clientY - _bgDragState.startY;
        const dist = Math.hypot(dx, dy);

        if (!_bgDragState.active && dist > 10) {
            _bgDragState.active = true;
            window._bgSelectedPoint = _bgDragState.fromIndex;
            bgHaptic('selection');
            if (window._bgLastRes) {
                window.render_backgammon(window._bgLastRes, { force: true });
            }

            const ghost = document.createElement('div');
            const colorClass = window._bgMyColor === 'white' ? 'bg-checker-white' : 'bg-checker-black';
            ghost.className = `bg-drag-ghost ${colorClass}`;
            ghost.innerHTML = '<div class="bg-checker-inner"></div>';
            wrapper.appendChild(ghost);
            _bgDragState.ghostEl = ghost;
        }

        if (_bgDragState.active && _bgDragState.ghostEl) {
            _bgDragState.ghostEl.style.transform = `translate3d(${e.clientX}px, ${e.clientY}px, 0) translate(-50%, -50%) scale(1.16)`;

            const hitEl = typeof document.elementFromPoint === 'function'
                ? document.elementFromPoint(e.clientX, e.clientY)?.closest?.('[data-bg-point]')
                : null;

            if (typeof wrapper.querySelectorAll === 'function') {
                wrapper.querySelectorAll('.bg-drop-hover').forEach(el => el.classList?.remove?.('bg-drop-hover'));
            }

            _bgDragState.hoverTarget = null;
            if (hitEl && window._bgEngine) {
                const rawTarget = hitEl.getAttribute('data-bg-point');
                const normalizedTarget = rawTarget === 'off' ? 'off' : Number(rawTarget);
                const legalDetails = bgGetCachedLegalMoveDetails(window._bgEngine, _bgDragState.fromIndex);
                if (legalDetails.has(normalizedTarget)) {
                    _bgDragState.hoverTarget = normalizedTarget;
                    hitEl.classList?.add?.('bg-drop-hover');
                }
            }
        }
    });

    const onPointerEnd = async (e) => {
        if (!_bgDragState.tracking || e.pointerId !== _bgDragState.pointerId) return;

        const wasActive = _bgDragState.active;
        const fromIndex = _bgDragState.fromIndex;
        const dropTarget = _bgDragState.hoverTarget;

        cleanupDrag();

        if (wasActive) {
            window._bgSuppressClickUntil = Date.now() + 260;
            if (e.type === 'pointerup' && dropTarget !== null && fromIndex !== null) {
                await window.bgExecuteMove(fromIndex, dropTarget);
            } else if (window._bgLastRes) {
                window.render_backgammon(window._bgLastRes, { force: true });
            }
        }

        if (window._bgDeferredRes) {
            const deferred = window._bgDeferredRes;
            window._bgDeferredRes = null;
            window.render_backgammon(deferred);
        }
    };

    wrapper.addEventListener('pointerup', onPointerEnd);
    wrapper.addEventListener('pointercancel', onPointerEnd);
}

if (window.GameSummaryProvider) {
    window.GameSummaryProvider.register('backgammon_game', {
        buildSummary: function (gameState, context = {}) {
            const players = context.players || [];
            const winnerIndex = gameState?.winner === 'white' ? 0 : gameState?.winner === 'black' ? 1 : -1;
            const player = winnerIndex >= 0 ? players[winnerIndex] : null;
            const name = value => value?.display_name || value?.custom_name || value?.first_name || value?.username || 'Игрок';
            const offValue = value => (typeof value === 'number' || (typeof value === 'string' && value.trim() !== ''))
                && Number.isFinite(Number(value)) ? Number(value) : null;
            const whiteOff = offValue(gameState?.whiteOff);
            const blackOff = offValue(gameState?.blackOff);
            const score = gameState?.winner === 'white' ? whiteOff : gameState?.winner === 'black' ? blackOff : null;
            const winner = player
                ? { id: player.id ?? player.user_id, name: name(player), score } : null;
            const awards = [];
            if (winner) awards.push({ title: 'Победитель партии', player: `${winner.name} · ${winner.score} шашек снято` });
            if (whiteOff !== null && blackOff !== null) {
                awards.push({ title: 'Итог по шашкам', player: `${bgGetColorLabel('white')} ${whiteOff}/15 · ${bgGetColorLabel('black')} ${blackOff}/15` });
            }
            return {
                gameId: 'backgammon_game',
                participants: players.map(item => ({ id: item.id ?? item.user_id, name: name(item) })),
                winner,
                outcome: winner ? `${winner.name} первым снял все 15 шашек.` : 'Партия завершена.',
                awards
            };
        },
        'restart-game': function () { return window.bgConfirmRestartGame(); },
        'return-to-room': function () { return window.backToLobby?.(); }
    });
}
