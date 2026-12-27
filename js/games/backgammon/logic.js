/* Backgammon Logic - Long Backgammon (Длинные Нарды)
 *
 * Board: 24 points, indexed 0-23.
 * Movement direction: DECREASING (counter-clockwise):
 *   from -> (from - die + 24) % 24
 *
 * WHITE: head at 23 (Top-Right in portrait layout)
 *   Path: 23 -> 22 -> ... -> 0 -> bear-off
 *   Home (last 6): indices 0-5 (progress 18..23)
 *   Progress: (23 - index + 24) % 24
 *
 * BLACK: head at 11 (Bottom-Left in White's view, Top-Right in Black's flipped view)
 *   Path: 11 -> 10 -> ... -> 0 -> 23 -> 22 -> ... -> 12 -> bear-off
 *   Home (last 6): indices 12-17 (progress 18..23)
 *   Progress: (11 - index + 24) % 24
 */
class BackgammonEngine {
    constructor() {
        this.reset();
    }

    reset() {
        this.matchId = null;
        this.board = Array(24).fill(null);
        this.board[23] = { player: 'white', count: 15 };
        this.board[11] = { player: 'black', count: 15 };
        this.turn = 'white';
        this.dice = [];
        this.movesLeft = [];
        this.status = 'starting'; // 'starting' | 'playing' | 'finished'
        this.whiteOff = 0;
        this.blackOff = 0;
        this.headMoved = 0;
        this.isFirstTurn = { white: true, black: true };
        this.winner = null;
        this.winType = null;
        this.version = 0;
        this.rollId = 0;
        this.startRollId = 0;
        this.lastRollBy = null;
        this.lastStartRollBy = null;
        this.botNextActionAt = null;
        this.startingRolls = { white: null, black: null };
        this.readyToStart = { white: false, black: false };
        this.lastMove = null;
        this.turnMoves = [];
        this.startedAt = null;
    }

    _cloneBoard(board = this.board) {
        return board.map(cell => (cell ? { player: cell.player, count: Number(cell.count) } : null));
    }

    _snapshotState(player = this.turn) {
        return {
            board: this._cloneBoard(this.board),
            turn: player,
            dice: Array.isArray(this.dice) ? this.dice.slice() : [],
            movesLeft: Array.isArray(this.movesLeft) ? this.movesLeft.slice() : [],
            whiteOff: Number(this.whiteOff || 0),
            blackOff: Number(this.blackOff || 0),
            headMoved: Number(this.headMoved || 0),
            isFirstTurn: {
                white: Boolean(this.isFirstTurn?.white),
                black: Boolean(this.isFirstTurn?.black)
            }
        };
    }

    getHeadIndex(player = this.turn) {
        return player === 'white' ? 23 : 11;
    }

    getHeadLimit(player = this.turn, state = this) {
        const isFirst = Boolean(state.isFirstTurn && state.isFirstTurn[player]);
        const diceArr = Array.isArray(state.dice) ? state.dice : [];
        if (isFirst && diceArr.length === 4 && [3, 4, 6].includes(Number(diceArr[0]))) {
            return 2;
        }
        return 1;
    }

    _progress(index) {
        return this._progressFor(this.turn, index);
    }

    _progressFor(player, index) {
        if (player === 'white') return (23 - index + 24) % 24;
        return (11 - index + 24) % 24;
    }

    _canLandOn(targetIndex, state = this, player = this.turn) {
        const cell = state.board[targetIndex];
        if (!cell || cell.count <= 0) return true;
        return cell.player === player;
    }

    canBearOff(player = this.turn, state = this) {
        const offCount = player === 'white' ? Number(state.whiteOff || 0) : Number(state.blackOff || 0);
        let inHome = offCount;
        for (let i = 0; i < 24; i++) {
            const cell = state.board[i];
            if (cell && cell.player === player && cell.count > 0) {
                const p = this._progressFor(player, i);
                if (p < 18) return false;
                inHome += Number(cell.count);
            }
        }
        return inHome === 15;
    }

    _hasCheckerBehind(index, player = this.turn, state = this) {
        const progress = this._progressFor(player, index);
        for (let i = 0; i < 24; i++) {
            const cell = state.board[i];
            if (cell && cell.player === player && cell.count > 0) {
                const otherProgress = this._progressFor(player, i);
                if (otherProgress >= 18 && otherProgress < progress) return true;
            }
        }
        return false;
    }

    _simulateStep(state, player, fromIndex, targetIndex, countHeadMove = true) {
        const nextBoard = this._cloneBoard(state.board);
        const cell = nextBoard[fromIndex];
        if (cell) {
            cell.count -= 1;
            if (cell.count <= 0) {
                nextBoard[fromIndex] = null;
            }
        }

        let nextHeadMoved = Number(state.headMoved || 0);
        if (countHeadMove && fromIndex === this.getHeadIndex(player)) {
            nextHeadMoved += 1;
        }

        let nextWhiteOff = Number(state.whiteOff || 0);
        let nextBlackOff = Number(state.blackOff || 0);

        if (targetIndex === 'off') {
            if (player === 'white') nextWhiteOff += 1;
            else nextBlackOff += 1;
        } else {
            const tIdx = Number(targetIndex);
            const dest = nextBoard[tIdx];
            if (!dest) {
                nextBoard[tIdx] = { player, count: 1 };
            } else {
                dest.count += 1;
            }
        }

        return {
            board: nextBoard,
            turn: player,
            dice: state.dice,
            movesLeft: state.movesLeft,
            whiteOff: nextWhiteOff,
            blackOff: nextBlackOff,
            headMoved: nextHeadMoved,
            isFirstTurn: state.isFirstTurn
        };
    }

    _getSingleDieTargets(state, player, curIndex, dieVal) {
        const targets = [];
        const die = Number(dieVal);
        const curProgress = this._progressFor(player, curIndex);

        const target = (curIndex - die + 24) % 24;
        const targetProgress = this._progressFor(player, target);
        if (targetProgress > curProgress && this._canLandOn(target, state, player)) {
            targets.push(target);
        }

        if (
            this.canBearOff(player, state) &&
            curProgress >= 18 &&
            (curProgress + die === 24 || (curProgress + die > 24 && !this._hasCheckerBehind(curIndex, player, state)))
        ) {
            targets.push('off');
        }

        return targets;
    }

    _hasForbiddenSixBlock(state, player) {
        const opponent = player === 'white' ? 'black' : 'white';
        const oppOff = opponent === 'white' ? Number(state.whiteOff || 0) : Number(state.blackOff || 0);
        if (oppOff > 0) return false;

        let maxOppProg = -1;
        const playerOccInOppProg = Array(24).fill(false);

        for (let i = 0; i < 24; i++) {
            const cell = state.board[i];
            if (!cell || cell.count <= 0) continue;
            const oppProg = this._progressFor(opponent, i);
            if (cell.player === opponent) {
                if (oppProg > maxOppProg) maxOppProg = oppProg;
            } else if (cell.player === player) {
                playerOccInOppProg[oppProg] = true;
            }
        }

        if (maxOppProg < 0) return false;

        let run = 0;
        for (let p = maxOppProg + 1; p < 24; p++) {
            if (playerOccInOppProg[p]) {
                run++;
                if (run >= 6) return true;
            } else {
                run = 0;
            }
        }
        return false;
    }

    _getLegalStepTransitions(state, player, curIndex, dieVal, countHeadMove = true) {
        const transitions = [];
        const targets = this._getSingleDieTargets(state, player, curIndex, dieVal);
        for (const targetKey of targets) {
            const nextState = this._simulateStep(state, player, curIndex, targetKey, countHeadMove);
            if (this._hasForbiddenSixBlock(nextState, player)) continue;
            transitions.push({ targetKey, nextState });
        }
        return transitions;
    }

    _stateMemoKey(state, player, availDice) {
        const parts = [];
        for (let i = 0; i < 24; i++) {
            const c = state.board[i];
            if (c && c.count > 0) {
                parts.push(`${i}${c.player === 'white' ? 'w' : 'b'}${c.count}`);
            }
        }
        const sortedDice = availDice.slice().sort((a, b) => a - b);
        const off = player === 'white' ? state.whiteOff : state.blackOff;
        return `${parts.join('.')}|h${state.headMoved}|o${off}|d${sortedDice.join(',')}`;
    }

    _maxDicePlayable(state, player, availDice, memo) {
        const totalAvail = availDice.length;
        if (totalAvail === 0) return 0;

        const offCount = player === 'white' ? state.whiteOff : state.blackOff;
        if (offCount >= 15) return totalAvail;

        const key = this._stateMemoKey(state, player, availDice);
        if (memo.has(key)) return memo.get(key);

        const headIndex = this.getHeadIndex(player);
        const headLimit = this.getHeadLimit(player, state);
        let best = 0;

        const seenDieValues = new Set();
        for (let dIdx = 0; dIdx < totalAvail; dIdx++) {
            const die = Number(availDice[dIdx]);
            if (seenDieValues.has(die)) continue;
            seenDieValues.add(die);

            const remDice = availDice.slice();
            remDice.splice(dIdx, 1);

            for (let pt = 0; pt < 24; pt++) {
                const cell = state.board[pt];
                if (!cell || cell.player !== player || cell.count <= 0) continue;
                if (pt === headIndex && state.headMoved >= headLimit) continue;

                const transitions = this._getLegalStepTransitions(state, player, pt, die, true);
                for (const { targetKey, nextState } of transitions) {
                    const nextOff = player === 'white' ? nextState.whiteOff : nextState.blackOff;
                    if (targetKey === 'off' && nextOff >= 15) {
                        memo.set(key, totalAvail);
                        return totalAvail;
                    }
                    const sub = 1 + this._maxDicePlayable(nextState, player, remDice, memo);
                    if (sub > best) {
                        best = sub;
                        if (best >= totalAvail) {
                            memo.set(key, totalAvail);
                            return totalAvail;
                        }
                    }
                }
            }
        }

        memo.set(key, best);
        return best;
    }

    _getTurnCapability(state, player, memo) {
        const availDice = state.movesLeft.map(Number);
        const maxDice = this._maxDicePlayable(state, player, availDice, memo);
        let maxSingleDie = 0;

        if (maxDice === 1 && availDice.length === 2 && availDice[0] !== availDice[1]) {
            const headIndex = this.getHeadIndex(player);
            const headLimit = this.getHeadLimit(player, state);
            for (const die of availDice) {
                if (die <= maxSingleDie) continue;
                for (let pt = 0; pt < 24; pt++) {
                    const cell = state.board[pt];
                    if (!cell || cell.player !== player || cell.count <= 0) continue;
                    if (pt === headIndex && state.headMoved >= headLimit) continue;
                    if (this._getLegalStepTransitions(state, player, pt, die, true).length > 0) {
                        maxSingleDie = Math.max(maxSingleDie, die);
                        break;
                    }
                }
            }
        }

        return { maxDice, maxSingleDie };
    }

    _shouldReplaceMoveChoice(existingUsed, newUsed, availDice) {
        if (!existingUsed) return true;
        if (newUsed.length !== existingUsed.length) {
            return newUsed.length < existingUsed.length;
        }
        const existingSum = existingUsed.reduce((sum, idx) => sum + Number(availDice[idx] || 0), 0);
        const newSum = newUsed.reduce((sum, idx) => sum + Number(availDice[idx] || 0), 0);
        return newSum < existingSum;
    }

    _findMoves(curState, player, fromIndex, curIndex, availDice, usedIdx, found, cap, memo) {
        const { maxDice, maxSingleDie } = cap;
        const isFirstStep = usedIdx.length === 0;
        const seenDieAtStep = new Set();

        for (let i = 0; i < availDice.length; i++) {
            if (usedIdx.includes(i)) continue;
            const die = Number(availDice[i]);
            if (seenDieAtStep.has(die)) continue;
            seenDieAtStep.add(die);

            const transitions = this._getLegalStepTransitions(curState, player, curIndex, die, isFirstStep);
            for (const { targetKey, nextState } of transitions) {
                const newUsed = [...usedIdx, i];
                const remDice = availDice.filter((_, rIdx) => !newUsed.includes(rIdx));

                const nextOff = player === 'white' ? nextState.whiteOff : nextState.blackOff;
                const isWinningBearOff = targetKey === 'off' && nextOff >= 15;
                const remMax = isWinningBearOff
                    ? Math.max(0, maxDice - newUsed.length)
                    : this._maxDicePlayable(nextState, player, remDice, memo);

                if (newUsed.length + remMax < maxDice) continue;
                if (maxDice === 1 && maxSingleDie > 0 && Number(availDice[newUsed[0]]) !== maxSingleDie) continue;

                const normalizedTarget = targetKey === 'off' ? 'off' : Number(targetKey);
                if (this._shouldReplaceMoveChoice(found.get(normalizedTarget), newUsed, availDice)) {
                    found.set(normalizedTarget, newUsed);
                }

                if (normalizedTarget !== 'off' && newUsed.length < availDice.length) {
                    this._findMoves(nextState, player, fromIndex, normalizedTarget, availDice, newUsed, found, cap, memo);
                }
            }
        }
    }

    _collectMoveMap(fromIndex) {
        if (this.status !== 'playing' || !Array.isArray(this.movesLeft) || this.movesLeft.length === 0) {
            return new Map();
        }
        const cell = this.board[fromIndex];
        if (!cell || cell.player !== this.turn || cell.count <= 0) {
            return new Map();
        }

        const headIndex = this.getHeadIndex(this.turn);
        const headLimit = this.getHeadLimit(this.turn, this);
        if (fromIndex === headIndex && this.headMoved >= headLimit) {
            return new Map();
        }

        const snapshot = this._snapshotState(this.turn);
        const memo = new Map();
        const cap = this._getTurnCapability(snapshot, this.turn, memo);
        if (cap.maxDice <= 0) {
            return new Map();
        }

        const availDice = snapshot.movesLeft.map(Number);
        const found = new Map();
        this._findMoves(snapshot, this.turn, fromIndex, fromIndex, availDice, [], found, cap, memo);
        return found;
    }

    getMovablePoints() {
        if (this.status !== 'playing' || !Array.isArray(this.movesLeft) || this.movesLeft.length === 0) return [];
        const points = [];
        for (let i = 0; i < 24; i++) {
            if (this.getLegalMoves(i).length > 0) points.push(i);
        }
        return points;
    }

    getLegalMoveDetails(fromIndex) {
        const found = this._collectMoveMap(fromIndex);
        const details = new Map();
        for (const [target, usedIdx] of found.entries()) {
            details.set(target, usedIdx.map(idx => Number(this.movesLeft[idx])));
        }
        return details;
    }

    getLegalMoves(fromIndex) {
        return Array.from(this._collectMoveMap(fromIndex).keys());
    }

    getIntermediateSteps(fromIndex, targetIndex) {
        const details = this.getLegalMoveDetails(fromIndex);
        const diceSeq = details.get(targetIndex);
        if (!diceSeq || diceSeq.length === 0) return [];
        const steps = [];
        let cur = Number(fromIndex);
        for (let i = 0; i < diceSeq.length; i++) {
            const die = Number(diceSeq[i]);
            if (i === diceSeq.length - 1 && targetIndex === 'off') {
                steps.push('off');
            } else {
                cur = (cur - die + 24) % 24;
                steps.push(cur);
            }
        }
        return steps;
    }

    getPipCount(player = this.turn) {
        let pips = 0;
        for (let i = 0; i < 24; i++) {
            const cell = this.board[i];
            if (cell && cell.player === player && cell.count > 0) {
                const distanceRemaining = 24 - this._progressFor(player, i);
                pips += distanceRemaining * Number(cell.count);
            }
        }
        return pips;
    }

    getMoveRejectionReason(fromIndex, playerColor = this.turn) {
        if (this.status !== 'playing') return null;
        if (this.turn !== playerColor) return 'Сейчас ход соперника';
        if (!this.movesLeft || this.movesLeft.length === 0) return 'Сначала бросьте кубики';

        const cell = this.board[fromIndex];
        if (!cell || cell.count <= 0) return null;
        if (cell.player !== playerColor) return 'Это шашки соперника';

        const headIndex = this.getHeadIndex(playerColor);
        const headLimit = this.getHeadLimit(playerColor, this);
        if (fromIndex === headIndex && this.headMoved >= headLimit) {
            return headLimit === 2
                ? 'С головы в первый ход дублем можно снять не более 2 шашек'
                : 'С головы можно снять только 1 шашку за ход';
        }

        // Check if raw single-die move exists, and whether it was blocked by 6-point prime vs full-move rule
        const snapshot = this._snapshotState(playerColor);
        let hasRawTarget = false;
        let hasNonPrimeTarget = false;
        for (const die of snapshot.movesLeft) {
            if (this._getSingleDieTargets(snapshot, playerColor, fromIndex, die).length > 0) {
                hasRawTarget = true;
            }
            if (this._getLegalStepTransitions(snapshot, playerColor, fromIndex, die, true).length > 0) {
                hasNonPrimeTarget = true;
            }
        }
        if (hasRawTarget && !hasNonPrimeTarget) {
            return 'Нельзя строить блок из 6 пунктов, запирающий все 15 шашек соперника';
        }
        if (hasNonPrimeTarget) {
            return 'По правилу полного хода нужно использовать обе кости или большую кость';
        }

        return 'Нет доступных пунктов для этой шашки';
    }

    async applyMove(fromIndex, targetIndex) {
        if (this.status !== 'playing' || this.movesLeft.length === 0) return false;

        const found = this._collectMoveMap(fromIndex);
        const normalizedTarget = targetIndex === 'off' ? 'off' : Number(targetIndex);
        const diceUsed = found.get(normalizedTarget);
        if (!diceUsed) return false;

        const sorted = [...diceUsed].sort((a, b) => b - a);
        for (const idx of sorted) this.movesLeft.splice(idx, 1);

        const cell = this.board[fromIndex];
        cell.count--;
        if (cell.count <= 0) this.board[fromIndex] = null;

        const headIndex = this.getHeadIndex(this.turn);
        if (fromIndex === headIndex) this.headMoved++;

        if (normalizedTarget === 'off') {
            if (this.turn === 'white') this.whiteOff++;
            else this.blackOff++;
            if (this.whiteOff === 15) { this.status = 'finished'; this.winner = 'white'; }
            if (this.blackOff === 15) { this.status = 'finished'; this.winner = 'black'; }
        } else {
            const dest = this.board[normalizedTarget];
            if (!dest) this.board[normalizedTarget] = { player: this.turn, count: 1 };
            else dest.count++;
        }

        this.version++;
        if (window.bgSyncState) await window.bgSyncState();

        if (this.movesLeft.length === 0 || !this.hasLegalMoves()) {
            setTimeout(() => this.nextTurn(), 1000);
        }
        return true;
    }

    exportDraftSnapshot() {
        return {
            matchId: this.matchId,
            rollId: this.rollId,
            version: this.version,
            status: this.status,
            turn: this.turn,
            dice: [...this.dice],
            movesLeft: [...this.movesLeft],
            board: this._cloneBoard(this.board),
            whiteOff: this.whiteOff,
            blackOff: this.blackOff,
            headMoved: this.headMoved,
            isFirstTurn: { white: Boolean(this.isFirstTurn?.white), black: Boolean(this.isFirstTurn?.black) },
            winner: this.winner,
            lastMove: this.lastMove ? JSON.parse(JSON.stringify(this.lastMove)) : null,
            turnMoves: Array.isArray(this.turnMoves) ? JSON.parse(JSON.stringify(this.turnMoves)) : []
        };
    }

    restoreDraftSnapshot(snap) {
        if (!snap) return;
        this.matchId = snap.matchId;
        this.rollId = snap.rollId;
        this.version = snap.version;
        this.status = snap.status;
        this.turn = snap.turn;
        this.dice = [...(snap.dice || [])];
        this.movesLeft = [...(snap.movesLeft || [])];
        this.board = this._cloneBoard(snap.board);
        this.whiteOff = Number(snap.whiteOff || 0);
        this.blackOff = Number(snap.blackOff || 0);
        this.headMoved = Number(snap.headMoved || 0);
        this.isFirstTurn = snap.isFirstTurn
            ? { white: Boolean(snap.isFirstTurn.white), black: Boolean(snap.isFirstTurn.black) }
            : { white: true, black: true };
        this.winner = snap.winner || null;
        this.lastMove = snap.lastMove ? JSON.parse(JSON.stringify(snap.lastMove)) : null;
        this.turnMoves = Array.isArray(snap.turnMoves) ? JSON.parse(JSON.stringify(snap.turnMoves)) : [];
    }

    applyLocalStep(fromIndex, targetIndex) {
        if (this.status !== 'playing' || this.movesLeft.length === 0) return null;

        const found = this._collectMoveMap(fromIndex);
        const normalizedTarget = targetIndex === 'off' ? 'off' : Number(targetIndex);
        const diceUsed = found.get(normalizedTarget);
        if (!diceUsed) return null;

        const diceValues = diceUsed.map(idx => Number(this.movesLeft[idx]));
        const rolledDiceSnapshot = [...this.dice];

        const sorted = [...diceUsed].sort((a, b) => b - a);
        for (const idx of sorted) this.movesLeft.splice(idx, 1);

        const cell = this.board[fromIndex];
        cell.count--;
        if (cell.count <= 0) this.board[fromIndex] = null;

        const headIndex = this.getHeadIndex(this.turn);
        if (fromIndex === headIndex) this.headMoved++;

        if (normalizedTarget === 'off') {
            if (this.turn === 'white') this.whiteOff++;
            else this.blackOff++;
            if (this.whiteOff === 15) { this.status = 'finished'; this.winner = 'white'; }
            if (this.blackOff === 15) { this.status = 'finished'; this.winner = 'black'; }
        } else {
            const dest = this.board[normalizedTarget];
            if (!dest) this.board[normalizedTarget] = { player: this.turn, count: 1 };
            else dest.count++;
        }

        if (!Array.isArray(this.turnMoves)) this.turnMoves = [];
        this.turnMoves.push({
            from: Number(fromIndex),
            to: normalizedTarget === 'off' ? 'off' : Number(normalizedTarget),
            dice: diceValues
        });

        this.lastMove = {
            player: this.turn,
            from: Number(fromIndex),
            to: normalizedTarget === 'off' ? 'off' : Number(normalizedTarget),
            dice: diceValues,
            rolledDice: rolledDiceSnapshot,
            steps: JSON.parse(JSON.stringify(this.turnMoves)),
            version: this.version
        };

        return { diceValues };
    }

    findBestAutoBearOffSequence(player = this.turn) {
        if (this.status !== 'playing' || this.turn !== player || !this.canBearOff(player)) {
            return null;
        }
        if (!this.hasLegalMoves()) return null;

        const startSnap = this.exportDraftSnapshot();
        let best = null;
        let nodesVisited = 0;
        const MAX_NODES = 160;

        const scoreAndPick = (steps, offCount, diceUsedCount, progressSum) => {
            if (steps.length === 0) return;
            if (
                !best ||
                offCount > best.offCount ||
                (offCount === best.offCount && diceUsedCount > best.diceUsedCount) ||
                (offCount === best.offCount && diceUsedCount === best.diceUsedCount && progressSum > best.progressSum)
            ) {
                best = { steps: steps.map(s => ({ ...s })), offCount, diceUsedCount, progressSum };
            }
        };

        const dfs = (engine, steps, offCount, diceUsedCount, progressSum) => {
            if (nodesVisited >= MAX_NODES) return;
            nodesVisited++;

            if (engine.status === 'finished' || engine.movesLeft.length === 0 || !engine.hasLegalMoves()) {
                scoreAndPick(steps, offCount, diceUsedCount, progressSum);
                return;
            }

            const sources = engine.getMovablePoints();
            for (const from of sources) {
                const targets = engine.getLegalMoves(from);
                // Prefer 'off' targets first so we find optimal bear-off lines quickly
                const orderedTargets = [...targets].sort((a, b) => (a === 'off' ? -1 : (b === 'off' ? 1 : 0)));
                for (const to of orderedTargets) {
                    const snap = engine.exportDraftSnapshot();
                    const res = engine.applyLocalStep(from, to);
                    if (!res) continue;

                    const stepOff = to === 'off' ? 1 : 0;
                    const stepProg = to === 'off' ? 30 : this._progressFor(player, to);
                    steps.push({ from, to });
                    dfs(engine, steps, offCount + stepOff, diceUsedCount + res.diceValues.length, progressSum + stepProg);
                    steps.pop();
                    engine.restoreDraftSnapshot(snap);
                }
            }
        };

        const simEngine = new BackgammonEngine();
        simEngine.restoreDraftSnapshot(startSnap);
        dfs(simEngine, [], 0, 0, 0);

        return best ? best.steps : null;
    }

    async rollDice(playerColor) {
        if (this.status === 'starting') {
            if (this.startingRolls[playerColor]) return false;
            const roll = Math.floor(Math.random() * 6) + 1;
            this.startingRolls[playerColor] = roll;

            if (this.startingRolls.white && this.startingRolls.black) {
                if (this.startingRolls.white === this.startingRolls.black) {
                    this.version++;
                    if (window.bgSyncState) window.bgSyncState();
                    setTimeout(() => {
                        this.startingRolls = { white: null, black: null };
                        this.version++;
                        if (window.bgSyncState) window.bgSyncState();
                    }, 2000);
                    return true;
                } else {
                    this.version++;
                    if (window.bgSyncState) window.bgSyncState();
                    return true;
                }
            } else {
                this.version++;
            }
            if (window.bgSyncState) window.bgSyncState();
            return true;
        }

        if (this.status !== 'playing' || this.turn !== playerColor || this.movesLeft.length > 0) return false;
        const d1 = Math.floor(Math.random() * 6) + 1;
        const d2 = Math.floor(Math.random() * 6) + 1;
        this.dice = d1 === d2 ? [d1, d1, d1, d1] : [d1, d2];
        this.movesLeft = [...this.dice];
        this.headMoved = 0;
        this.version++;
        if (window.bgSyncState) await window.bgSyncState();
        if (!this.hasLegalMoves()) setTimeout(() => this.nextTurn(), 1500);
        return true;
    }

    hasLegalMoves() {
        if (this.status !== 'playing' || !Array.isArray(this.movesLeft) || this.movesLeft.length === 0) return false;
        const snapshot = this._snapshotState(this.turn);
        const memo = new Map();
        return this._maxDicePlayable(snapshot, this.turn, snapshot.movesLeft.map(Number), memo) > 0;
    }

    async nextTurn() {
        this.isFirstTurn[this.turn] = false;
        this.turn = this.turn === 'white' ? 'black' : 'white';
        this.movesLeft = [];
        this.dice = [];
        this.headMoved = 0;
        this.turnMoves = [];
        this.version++;
        if (window.bgSyncState) await window.bgSyncState();
    }

    syncState(serverState) {
        if (!serverState) return;

        const isNewMatchId = Boolean(serverState.matchId && this.matchId && serverState.matchId !== this.matchId);
        const isReenteredStarting = serverState.status === 'starting' && this.status !== 'starting';
        const isFreshReset = serverState.version === 0 && serverState.status === 'starting' && this.version > 0;

        if (isNewMatchId || isReenteredStarting || isFreshReset) {
            this.reset();
        }

        this.matchId = serverState.matchId || this.matchId || null;
        this.board = Array.isArray(serverState.board) ? this._cloneBoard(serverState.board) : this.board;
        this.turn = serverState.turn || 'white';
        this.dice = Array.isArray(serverState.dice) ? serverState.dice.map(Number) : [];
        this.movesLeft = Array.isArray(serverState.movesLeft) ? serverState.movesLeft.map(Number) : [];
        this.status = serverState.status || 'starting';
        this.whiteOff = Number(serverState.whiteOff || 0);
        this.blackOff = Number(serverState.blackOff || 0);
        this.headMoved = Number(serverState.headMoved || 0);
        this.isFirstTurn = serverState.isFirstTurn
            ? { white: Boolean(serverState.isFirstTurn.white), black: Boolean(serverState.isFirstTurn.black) }
            : { white: true, black: true };
        this.winner = serverState.winner || null;
        this.winType = serverState.winType || null;
        this.startingRolls = serverState.startingRolls
            ? { white: serverState.startingRolls.white ?? null, black: serverState.startingRolls.black ?? null }
            : { white: null, black: null };
        this.version = Number(serverState.version || 0);
        this.rollId = Number(serverState.rollId || 0);
        this.startRollId = Number(serverState.startRollId || 0);
        this.lastRollBy = serverState.lastRollBy || null;
        this.lastStartRollBy = serverState.lastStartRollBy || null;
        this.botNextActionAt = serverState.botNextActionAt ? Number(serverState.botNextActionAt) : null;
        this.readyToStart = serverState.readyToStart
            ? { white: Boolean(serverState.readyToStart.white), black: Boolean(serverState.readyToStart.black) }
            : { white: false, black: false };
        this.lastMove = serverState.lastMove || null;
        this.turnMoves = Array.isArray(serverState.turnMoves) ? serverState.turnMoves : [];
        this.startedAt = serverState.started_at || null;
    }

    async acknowledgeStart(playerColor) {
        if (this.status !== 'starting') return;
        if (!this.startingRolls.white || !this.startingRolls.black) return;

        this.readyToStart[playerColor] = true;
        this.readyToStart.white = true;
        this.readyToStart.black = true;
        this.version++;

        const whiteStarted = this.startingRolls.white > this.startingRolls.black;
        this.turn = whiteStarted ? 'white' : 'black';
        this.dice = [];
        this.movesLeft = [];
        this.status = 'playing';

        if (window.bgSyncState) await window.bgSyncState();
    }
}
window.BackgammonEngine = BackgammonEngine;
