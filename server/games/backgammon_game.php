<?php
// server/games/backgammon_game.php

function getInitialState()
{
    $board = array_fill(0, 24, null);
    $board[23] = ['player' => 'white', 'count' => 15];
    $board[11] = ['player' => 'black', 'count' => 15];

    return [
        'matchId' => uniqid('bg_', true),
        'status' => 'starting',
        'turn' => 'white',
        'board' => $board,
        'dice' => [],
        'movesLeft' => [],
        'whiteOff' => 0,
        'blackOff' => 0,
        'headMoved' => 0,
        'isFirstTurn' => ['white' => true, 'black' => true],
        'winner' => null,
        'winType' => null,
        'version' => 0,
        'rollId' => 0,
        'startRollId' => 0,
        'lastRollBy' => null,
        'lastStartRollBy' => null,
        'botNextActionAt' => null,
        'startingRolls' => ['white' => null, 'black' => null],
        'readyToStart' => ['white' => false, 'black' => false],
        'lastMove' => null,
        'turnMoves' => [],
        'started_at' => null,
        'stats_recorded' => false
    ];
}

function bgGetPlayers($pdo, $roomId)
{
    $stmt = $pdo->prepare("SELECT user_id, is_host, is_bot, bot_difficulty FROM room_players WHERE room_id = ? ORDER BY id ASC");
    $stmt->execute([$roomId]);
    return $stmt->fetchAll();
}

function bgGetPlayerColor($pdo, $roomId, $userId)
{
    $players = bgGetPlayers($pdo, $roomId);
    foreach ($players as $idx => $player) {
        if ((int) $player['user_id'] === (int) $userId) {
            return $idx === 0 ? 'white' : 'black';
        }
    }
    return null;
}

function bgIsBotSeat(array $players, string $color): bool
{
    $idx = $color === 'white' ? 0 : 1;
    return isset($players[$idx]) && !empty($players[$idx]['is_bot']);
}

function bgGetSeatDifficulty(array $players, string $color): string
{
    $idx = $color === 'white' ? 0 : 1;
    $diff = (string) ($players[$idx]['bot_difficulty'] ?? 'medium');
    return in_array($diff, ['easy', 'medium', 'hard'], true) ? $diff : 'medium';
}

function bgProgressFor($player, $index)
{
    if ($player === 'white') {
        return (23 - $index + 24) % 24;
    }
    return (11 - $index + 24) % 24;
}

function bgCanLandOn($state, $player, $targetIndex)
{
    $cell = $state['board'][$targetIndex] ?? null;
    if (!$cell) {
        return true;
    }
    return ($cell['player'] ?? null) === $player;
}

function bgCanBearOff($state, $player)
{
    $offCount = $player === 'white' ? (int) ($state['whiteOff'] ?? 0) : (int) ($state['blackOff'] ?? 0);
    $inHome = $offCount;

    for ($i = 0; $i < 24; $i++) {
        $cell = $state['board'][$i] ?? null;
        if ($cell && ($cell['player'] ?? null) === $player) {
            $progress = bgProgressFor($player, $i);
            if ($progress < 18) {
                return false;
            }
            $inHome += (int) $cell['count'];
        }
    }

    return $inHome === 15;
}

function bgHasCheckerBehind($state, $player, $index)
{
    $progress = bgProgressFor($player, $index);

    for ($i = 0; $i < 24; $i++) {
        $cell = $state['board'][$i] ?? null;
        if ($cell && ($cell['player'] ?? null) === $player && (int) ($cell['count'] ?? 0) > 0) {
            $otherProgress = bgProgressFor($player, $i);
            if ($otherProgress >= 18 && $otherProgress < $progress) {
                return true;
            }
        }
    }

    return false;
}

function bgGetHeadIndex($player)
{
    return $player === 'white' ? 23 : 11;
}

function bgGetHeadLimit($state, $player)
{
    if (
        !empty($state['isFirstTurn'][$player]) &&
        count($state['dice'] ?? []) === 4 &&
        in_array((int) $state['dice'][0], [3, 4, 6], true)
    ) {
        return 2;
    }
    return 1;
}

function bgSimulateStep($state, $player, $fromIndex, $targetIndex, $countHeadMove = true)
{
    $next = $state;
    $cell = $next['board'][$fromIndex] ?? null;
    if ($cell) {
        $newCount = (int) $cell['count'] - 1;
        if ($newCount <= 0) {
            $next['board'][$fromIndex] = null;
        } else {
            $next['board'][$fromIndex]['count'] = $newCount;
        }
    }

    if ($countHeadMove && $fromIndex === bgGetHeadIndex($player)) {
        $next['headMoved'] = (int) ($next['headMoved'] ?? 0) + 1;
    }

    if ($targetIndex === 'off') {
        if ($player === 'white') {
            $next['whiteOff'] = (int) ($next['whiteOff'] ?? 0) + 1;
        } else {
            $next['blackOff'] = (int) ($next['blackOff'] ?? 0) + 1;
        }
    } else {
        $tIdx = (int) $targetIndex;
        $dest = $next['board'][$tIdx] ?? null;
        if (!$dest) {
            $next['board'][$tIdx] = ['player' => $player, 'count' => 1];
        } else {
            $next['board'][$tIdx]['count'] = (int) $dest['count'] + 1;
        }
    }

    return $next;
}

function bgHasForbiddenSixBlock($state, $player)
{
    $opponent = $player === 'white' ? 'black' : 'white';
    $oppOff = $opponent === 'white' ? (int) ($state['whiteOff'] ?? 0) : (int) ($state['blackOff'] ?? 0);
    if ($oppOff > 0) {
        return false;
    }

    $maxOppProg = -1;
    $playerOccInOppProg = array_fill(0, 24, false);

    for ($i = 0; $i < 24; $i++) {
        $cell = $state['board'][$i] ?? null;
        if (!$cell || (int) ($cell['count'] ?? 0) <= 0) {
            continue;
        }
        $oppProg = bgProgressFor($opponent, $i);
        if (($cell['player'] ?? null) === $opponent) {
            if ($oppProg > $maxOppProg) {
                $maxOppProg = $oppProg;
            }
        } elseif (($cell['player'] ?? null) === $player) {
            $playerOccInOppProg[$oppProg] = true;
        }
    }

    if ($maxOppProg < 0) {
        return false;
    }

    $run = 0;
    for ($p = $maxOppProg + 1; $p < 24; $p++) {
        if ($playerOccInOppProg[$p]) {
            $run++;
            if ($run >= 6) {
                return true;
            }
        } else {
            $run = 0;
        }
    }

    return false;
}

function bgGetSingleDieTargets($state, $player, $curIndex, $die)
{
    $targets = [];
    $die = (int) $die;
    $curProgress = bgProgressFor($player, $curIndex);

    $target = ($curIndex - $die + 24) % 24;
    $targetProgress = bgProgressFor($player, $target);
    if ($targetProgress > $curProgress && bgCanLandOn($state, $player, $target)) {
        $targets[] = (string) $target;
    }

    if (
        bgCanBearOff($state, $player) &&
        $curProgress >= 18 &&
        ($curProgress + $die === 24 || ($curProgress + $die > 24 && !bgHasCheckerBehind($state, $player, $curIndex)))
    ) {
        $targets[] = 'off';
    }

    return $targets;
}

function bgGetLegalStepTransitions($state, $player, $curIndex, $die, $countHeadMove = true)
{
    $transitions = [];
    $targets = bgGetSingleDieTargets($state, $player, $curIndex, $die);
    foreach ($targets as $targetKey) {
        $nextState = bgSimulateStep($state, $player, $curIndex, $targetKey, $countHeadMove);
        if (bgHasForbiddenSixBlock($nextState, $player)) {
            continue;
        }
        $transitions[] = [
            'targetKey' => $targetKey,
            'nextState' => $nextState
        ];
    }
    return $transitions;
}

function bgStateMemoKey($state, $player, $availDice)
{
    $parts = [];
    for ($i = 0; $i < 24; $i++) {
        $c = $state['board'][$i] ?? null;
        if ($c && (int) ($c['count'] ?? 0) > 0) {
            $parts[] = $i . ($c['player'] === 'white' ? 'w' : 'b') . (int) $c['count'];
        }
    }
    $sortedDice = $availDice;
    sort($sortedDice);
    $off = $player === 'white' ? (int) ($state['whiteOff'] ?? 0) : (int) ($state['blackOff'] ?? 0);
    return implode('.', $parts) . '|h' . (int) ($state['headMoved'] ?? 0) . '|o' . $off . '|d' . implode(',', $sortedDice);
}

function bgMaxDicePlayable($state, $player, $availDice, &$memo)
{
    $totalAvail = count($availDice);
    if ($totalAvail === 0) {
        return 0;
    }
    $offCount = $player === 'white' ? (int) ($state['whiteOff'] ?? 0) : (int) ($state['blackOff'] ?? 0);
    if ($offCount >= 15) {
        return $totalAvail;
    }

    $key = bgStateMemoKey($state, $player, $availDice);
    if (isset($memo[$key])) {
        return $memo[$key];
    }

    $headIndex = bgGetHeadIndex($player);
    $headLimit = bgGetHeadLimit($state, $player);
    $best = 0;

    $seenDieValues = [];
    foreach ($availDice as $dIdx => $dieVal) {
        $die = (int) $dieVal;
        if (isset($seenDieValues[$die])) {
            continue;
        }
        $seenDieValues[$die] = true;

        $remDice = $availDice;
        array_splice($remDice, $dIdx, 1);

        for ($pt = 0; $pt < 24; $pt++) {
            $cell = $state['board'][$pt] ?? null;
            if (!$cell || ($cell['player'] ?? null) !== $player || (int) ($cell['count'] ?? 0) <= 0) {
                continue;
            }
            if ($pt === $headIndex && (int) ($state['headMoved'] ?? 0) >= $headLimit) {
                continue;
            }

            $transitions = bgGetLegalStepTransitions($state, $player, $pt, $die, true);
            foreach ($transitions as $step) {
                $targetKey = $step['targetKey'];
                $nextState = $step['nextState'];
                $nextOff = $player === 'white' ? (int) ($nextState['whiteOff'] ?? 0) : (int) ($nextState['blackOff'] ?? 0);
                if ($targetKey === 'off' && $nextOff >= 15) {
                    $memo[$key] = $totalAvail;
                    return $totalAvail;
                }
                $sub = 1 + bgMaxDicePlayable($nextState, $player, $remDice, $memo);
                if ($sub > $best) {
                    $best = $sub;
                    if ($best >= $totalAvail) {
                        $memo[$key] = $totalAvail;
                        return $totalAvail;
                    }
                }
            }
        }
    }

    $memo[$key] = $best;
    return $best;
}

function bgGetTurnCapability($state, $player, &$memo)
{
    $availDice = array_values($state['movesLeft'] ?? []);
    $maxDice = bgMaxDicePlayable($state, $player, $availDice, $memo);
    $maxSingleDie = 0;

    if ($maxDice === 1 && count($availDice) === 2 && (int) $availDice[0] !== (int) $availDice[1]) {
        $headIndex = bgGetHeadIndex($player);
        $headLimit = bgGetHeadLimit($state, $player);
        foreach ($availDice as $dieVal) {
            $die = (int) $dieVal;
            if ($die <= $maxSingleDie) {
                continue;
            }
            for ($pt = 0; $pt < 24; $pt++) {
                $cell = $state['board'][$pt] ?? null;
                if (!$cell || ($cell['player'] ?? null) !== $player || (int) ($cell['count'] ?? 0) <= 0) {
                    continue;
                }
                if ($pt === $headIndex && (int) ($state['headMoved'] ?? 0) >= $headLimit) {
                    continue;
                }
                if (!empty(bgGetLegalStepTransitions($state, $player, $pt, $die, true))) {
                    $maxSingleDie = max($maxSingleDie, $die);
                    break;
                }
            }
        }
    }

    return [
        'maxDice' => $maxDice,
        'maxSingleDie' => $maxSingleDie
    ];
}

function bgShouldReplaceMoveChoice($existingUsed, $newUsed, $availDice)
{
    if ($existingUsed === null) {
        return true;
    }
    $existingCount = count($existingUsed);
    $newCount = count($newUsed);
    if ($newCount !== $existingCount) {
        return $newCount < $existingCount;
    }
    $existingSum = 0;
    foreach ($existingUsed as $idx) {
        $existingSum += (int) ($availDice[$idx] ?? 0);
    }
    $newSum = 0;
    foreach ($newUsed as $idx) {
        $newSum += (int) ($availDice[$idx] ?? 0);
    }
    return $newSum < $existingSum;
}

function bgFindMovesRecursive($curState, $player, $fromIndex, $curIndex, $availDice, $usedIdx, &$found, $cap, &$memo)
{
    $maxDice = $cap['maxDice'];
    $maxSingleDie = $cap['maxSingleDie'];
    $isFirstStep = empty($usedIdx);

    $seenDieAtStep = [];
    foreach ($availDice as $i => $dieVal) {
        if (in_array($i, $usedIdx, true)) {
            continue;
        }
        $die = (int) $dieVal;
        if (isset($seenDieAtStep[$die])) {
            continue;
        }
        $seenDieAtStep[$die] = true;

        $transitions = bgGetLegalStepTransitions($curState, $player, $curIndex, $die, $isFirstStep);
        foreach ($transitions as $step) {
            $targetKey = $step['targetKey'];
            $nextState = $step['nextState'];
            $newUsed = $usedIdx;
            $newUsed[] = $i;

            $remDice = [];
            foreach ($availDice as $rIdx => $rDie) {
                if (!in_array($rIdx, $newUsed, true)) {
                    $remDice[] = (int) $rDie;
                }
            }

            $nextOff = $player === 'white' ? (int) ($nextState['whiteOff'] ?? 0) : (int) ($nextState['blackOff'] ?? 0);
            $isWinningBearOff = ($targetKey === 'off' && $nextOff >= 15);
            $remMax = $isWinningBearOff ? max(0, $maxDice - count($newUsed)) : bgMaxDicePlayable($nextState, $player, $remDice, $memo);

            if (count($newUsed) + $remMax < $maxDice) {
                continue;
            }
            if ($maxDice === 1 && $maxSingleDie > 0 && (int) $availDice[$newUsed[0]] !== $maxSingleDie) {
                continue;
            }

            if (bgShouldReplaceMoveChoice($found[$targetKey] ?? null, $newUsed, $availDice)) {
                $found[$targetKey] = $newUsed;
            }

            if ($targetKey !== 'off' && count($newUsed) < count($availDice)) {
                bgFindMovesRecursive($nextState, $player, $fromIndex, (int) $targetKey, $availDice, $newUsed, $found, $cap, $memo);
            }
        }
    }
}

function bgGetLegalMoves($state, $player, $fromIndex)
{
    if (($state['status'] ?? '') !== 'playing' || empty($state['movesLeft'])) {
        return [];
    }

    $cell = $state['board'][$fromIndex] ?? null;
    if (!$cell || ($cell['player'] ?? null) !== $player || (int) ($cell['count'] ?? 0) <= 0) {
        return [];
    }

    $headIndex = bgGetHeadIndex($player);
    $headLimit = bgGetHeadLimit($state, $player);
    if ($fromIndex === $headIndex && (int) ($state['headMoved'] ?? 0) >= $headLimit) {
        return [];
    }

    $memo = [];
    $cap = bgGetTurnCapability($state, $player, $memo);
    if ($cap['maxDice'] <= 0) {
        return [];
    }

    $availDice = array_values($state['movesLeft']);
    $found = [];
    bgFindMovesRecursive($state, $player, $fromIndex, $fromIndex, $availDice, [], $found, $cap, $memo);
    return $found;
}

function bgHasLegalMoves($state, $player)
{
    if (($state['status'] ?? '') !== 'playing' || empty($state['movesLeft'])) {
        return false;
    }
    $memo = [];
    $availDice = array_values($state['movesLeft']);
    return bgMaxDicePlayable($state, $player, $availDice, $memo) > 0;
}

function bgAdvanceTurn(&$state)
{
    $current = $state['turn'];
    $state['isFirstTurn'][$current] = false;
    $state['turn'] = $current === 'white' ? 'black' : 'white';
    $state['movesLeft'] = [];
    $state['dice'] = [];
    $state['headMoved'] = 0;
    $state['turnMoves'] = [];
    $state['draft'] = null;
    $state['version'] = (int) $state['version'] + 1;
}

function bgDetermineWinType($state, $winner)
{
    if ($winner !== 'white' && $winner !== 'black') {
        return null;
    }

    $loser = $winner === 'white' ? 'black' : 'white';
    $loserOff = $loser === 'white' ? (int) ($state['whiteOff'] ?? 0) : (int) ($state['blackOff'] ?? 0);
    if ($loserOff > 0) {
        return 'oin';
    }

    $board = $state['board'] ?? [];
    for ($i = 0; $i < 24; $i++) {
        $cell = $board[$i] ?? null;
        if ($cell && ($cell['player'] ?? null) === $loser && (int) ($cell['count'] ?? 0) > 0) {
            // Koks: loser bore off 0 checkers and still has checkers in winner's home or own starting quadrant
            if (bgProgressFor($winner, $i) >= 18 || bgProgressFor($loser, $i) < 6) {
                return 'koks';
            }
        }
    }

    return 'mars';
}

function bgApplyMove(&$state, $player, $fromIndex, $targetIndex, $autoAdvance = true)
{
    $state['movesLeft'] = array_values($state['movesLeft'] ?? []);
    $legalMoves = bgGetLegalMoves($state, $player, $fromIndex);
    $targetKey = $targetIndex === 'off' ? 'off' : (string) (int) $targetIndex;
    if (!isset($legalMoves[$targetKey])) {
        throw new Exception('Illegal move');
    }

    $diceUsed = $legalMoves[$targetKey];
    $diceValues = array_map(function ($idx) use ($state) {
        return (int) $state['movesLeft'][$idx];
    }, $diceUsed);

    $rolledDiceSnapshot = array_values($state['dice'] ?? []);

    $diceIndices = $diceUsed;
    rsort($diceIndices);
    foreach ($diceIndices as $idx) {
        array_splice($state['movesLeft'], $idx, 1);
    }

    $newFromCount = (int) ($state['board'][$fromIndex]['count'] ?? 0) - 1;
    if ($newFromCount <= 0) {
        $state['board'][$fromIndex] = null;
    } else {
        $state['board'][$fromIndex]['count'] = $newFromCount;
    }

    $headIndex = bgGetHeadIndex($player);
    if ($fromIndex === $headIndex) {
        $state['headMoved'] = (int) $state['headMoved'] + 1;
    }

    if ($targetIndex === 'off') {
        if ($player === 'white') {
            $state['whiteOff'] = (int) $state['whiteOff'] + 1;
            if ((int) $state['whiteOff'] === 15) {
                $state['status'] = 'finished';
                $state['winner'] = 'white';
                $state['winType'] = bgDetermineWinType($state, 'white');
            }
        } else {
            $state['blackOff'] = (int) $state['blackOff'] + 1;
            if ((int) $state['blackOff'] === 15) {
                $state['status'] = 'finished';
                $state['winner'] = 'black';
                $state['winType'] = bgDetermineWinType($state, 'black');
            }
        }
    } else {
        $targetIndex = (int) $targetIndex;
        $dest = $state['board'][$targetIndex];
        if (!$dest) {
            $state['board'][$targetIndex] = ['player' => $player, 'count' => 1];
        } else {
            $state['board'][$targetIndex]['count'] = (int) $state['board'][$targetIndex]['count'] + 1;
        }
    }

    if (!isset($state['turnMoves']) || !is_array($state['turnMoves'])) {
        $state['turnMoves'] = [];
    }
    $stepEntry = [
        'from' => (int) $fromIndex,
        'to' => $targetIndex === 'off' ? 'off' : (int) $targetIndex,
        'dice' => $diceValues
    ];
    $state['turnMoves'][] = $stepEntry;

    $state['lastMove'] = [
        'player' => $player,
        'from' => (int) $fromIndex,
        'to' => $targetIndex === 'off' ? 'off' : (int) $targetIndex,
        'dice' => $diceValues,
        'rolledDice' => $rolledDiceSnapshot,
        'steps' => $state['turnMoves'],
        'version' => (int) $state['version'] + 1
    ];
    $state['version'] = (int) $state['version'] + 1;

    if ($autoAdvance && ($state['status'] ?? '') !== 'finished' && (empty($state['movesLeft']) || !bgHasLegalMoves($state, $player))) {
        bgAdvanceTurn($state);
    }
}

function bgExecuteCommitTurn(array &$state, string $playerColor, array $steps, ?int $expectedRollId = null): void
{
    if (($state['status'] ?? '') !== 'playing') {
        throw new Exception('Game is not in playing state');
    }
    if (($state['turn'] ?? '') !== $playerColor) {
        throw new Exception('Not your turn');
    }
    if (empty($state['movesLeft'])) {
        throw new Exception('No dice rolled for this turn');
    }
    if ($expectedRollId !== null && (int) ($state['rollId'] ?? 0) !== $expectedRollId) {
        throw new Exception('Roll state changed');
    }
    if (empty($steps) || count($steps) > 4) {
        throw new Exception('Invalid turn steps');
    }

    $draft = $state;
    $stepCount = count($steps);
    for ($i = 0; $i < $stepCount; $i++) {
        $step = $steps[$i];
        if (!is_array($step) || !isset($step['from']) || !array_key_exists('to', $step)) {
            throw new Exception('Invalid step payload');
        }
        $fromIndex = (int) $step['from'];
        $targetIndex = $step['to'] === 'off' ? 'off' : (int) $step['to'];
        if ($fromIndex < 0 || $fromIndex > 23 || ($targetIndex !== 'off' && ($targetIndex < 0 || $targetIndex > 23))) {
            throw new Exception('Invalid move payload');
        }

        bgApplyMove($draft, $playerColor, $fromIndex, $targetIndex, false);
        if (($draft['status'] ?? '') === 'finished') {
            if ($i < $stepCount - 1) {
                throw new Exception('Extra steps after win');
            }
            break;
        }
    }

    if (($draft['status'] ?? '') !== 'finished') {
        if (!empty($draft['movesLeft']) && bgHasLegalMoves($draft, $playerColor)) {
            throw new Exception('Turn is not complete');
        }
        bgAdvanceTurn($draft);
    }

    $draft['draft'] = null;
    $state = $draft;
}

function bgExecuteSyncDraft(array &$state, string $playerColor, array $steps, int $rollId, int $rev): bool
{
    if (($state['status'] ?? '') !== 'playing' || ($state['turn'] ?? '') !== $playerColor) {
        return false;
    }
    if (empty($state['movesLeft']) || (int) ($state['rollId'] ?? 0) !== $rollId) {
        return false;
    }
    $curDraft = $state['draft'] ?? null;
    if (is_array($curDraft) && (int) ($curDraft['rollId'] ?? 0) === $rollId && $rev < (int) ($curDraft['rev'] ?? 0)) {
        return false;
    }
    if (count($steps) > 4) {
        throw new Exception('Invalid draft steps');
    }

    if (empty($steps)) {
        $state['draft'] = ['player' => $playerColor, 'rollId' => $rollId, 'rev' => $rev, 'steps' => []];
        return true;
    }

    $clone = $state;
    $validated = [];
    foreach ($steps as $step) {
        if (!is_array($step) || !isset($step['from']) || !array_key_exists('to', $step)) {
            throw new Exception('Invalid draft step payload');
        }
        $fromIndex = (int) $step['from'];
        $targetIndex = $step['to'] === 'off' ? 'off' : (int) $step['to'];
        if ($fromIndex < 0 || $fromIndex > 23 || ($targetIndex !== 'off' && ($targetIndex < 0 || $targetIndex > 23))) {
            throw new Exception('Invalid draft move payload');
        }
        bgApplyMove($clone, $playerColor, $fromIndex, $targetIndex, false);
        $validated[] = [
            'from' => $fromIndex,
            'to' => $targetIndex === 'off' ? 'off' : $targetIndex
        ];
        if (($clone['status'] ?? '') === 'finished') {
            break;
        }
    }

    $state['draft'] = [
        'player' => $playerColor,
        'rollId' => $rollId,
        'rev' => $rev,
        'steps' => $validated
    ];
    return true;
}

function bgExecuteRollForStart(array &$state, string $playerColor, ?int $forcedDie = null): bool
{
    if (($state['status'] ?? '') !== 'starting') {
        return false;
    }
    if (
        !empty($state['startingRolls']['white']) &&
        !empty($state['startingRolls']['black']) &&
        (int) $state['startingRolls']['white'] === (int) $state['startingRolls']['black']
    ) {
        $state['startingRolls'] = ['white' => null, 'black' => null];
        $state['readyToStart'] = ['white' => false, 'black' => false];
    }
    if (!empty($state['startingRolls'][$playerColor])) {
        return false;
    }

    $roll = $forcedDie !== null ? max(1, min(6, $forcedDie)) : random_int(1, 6);
    $state['startingRolls'][$playerColor] = $roll;
    $state['startRollId'] = (int) ($state['startRollId'] ?? 0) + 1;
    $state['lastStartRollBy'] = $playerColor;
    $state['version'] = (int) ($state['version'] ?? 0) + 1;

    if (!empty($state['startingRolls']['white']) && !empty($state['startingRolls']['black'])) {
        if ((int) $state['startingRolls']['white'] === (int) $state['startingRolls']['black']) {
            $state['version'] = (int) $state['version'] + 1;
            $state['readyToStart'] = ['white' => false, 'black' => false];
        } else {
            $state['turn'] = (int) $state['startingRolls']['white'] > (int) $state['startingRolls']['black'] ? 'white' : 'black';
        }
    }

    return true;
}

function bgExecuteRollDice(array &$state, string $playerColor, ?array $forcedDice = null): void
{
    if (
        ($state['status'] ?? '') === 'starting' &&
        !empty($state['startingRolls']['white']) &&
        !empty($state['startingRolls']['black']) &&
        (int) $state['startingRolls']['white'] !== (int) $state['startingRolls']['black']
    ) {
        $winnerColor = (int) $state['startingRolls']['white'] > (int) $state['startingRolls']['black'] ? 'white' : 'black';
        if ($playerColor === $winnerColor) {
            $state['readyToStart']['white'] = true;
            $state['readyToStart']['black'] = true;
            $state['status'] = 'playing';
            $state['turn'] = $winnerColor;
            $state['started_at'] = time();
            $state['stats_recorded'] = false;
        }
    }

    if (($state['status'] ?? '') !== 'playing') {
        throw new Exception('Game is not in playing state');
    }
    if (($state['turn'] ?? '') !== $playerColor) {
        throw new Exception('Not your turn');
    }
    if (!empty($state['movesLeft'])) {
        throw new Exception('Complete current turn first');
    }

    if ($forcedDice !== null && count($forcedDice) >= 2) {
        $d1 = max(1, min(6, (int) $forcedDice[0]));
        $d2 = max(1, min(6, (int) $forcedDice[1]));
    } else {
        $d1 = random_int(1, 6);
        $d2 = random_int(1, 6);
    }

    $state['dice'] = $d1 === $d2 ? [$d1, $d1, $d1, $d1] : [$d1, $d2];
    $state['movesLeft'] = $state['dice'];
    $state['headMoved'] = 0;
    $state['turnMoves'] = [];
    $state['rollId'] = (int) ($state['rollId'] ?? 0) + 1;
    $state['lastRollBy'] = $playerColor;
    $state['version'] = (int) ($state['version'] ?? 0) + 1;
}

function bgExecutePassTurn(array &$state, string $playerColor): void
{
    if (($state['status'] ?? '') !== 'playing') {
        throw new Exception('Game is not in playing state');
    }
    if (($state['turn'] ?? '') !== $playerColor) {
        throw new Exception('Not your turn');
    }
    if (empty($state['movesLeft'])) {
        throw new Exception('No active dice to pass');
    }
    if (bgHasLegalMoves($state, $playerColor)) {
        throw new Exception('Legal moves still available');
    }

    $state['lastMove'] = [
        'player' => $playerColor,
        'from' => null,
        'to' => 'pass',
        'dice' => [],
        'rolledDice' => array_values($state['dice'] ?? []),
        'steps' => $state['turnMoves'] ?? [],
        'version' => (int) ($state['version'] ?? 0) + 1
    ];
    bgAdvanceTurn($state);
}

function bgHasPendingBotAction(array $state, array $players): ?array
{
    $status = (string) ($state['status'] ?? '');
    if ($status === 'finished' || $status === 'setup' || $status === '') {
        return null;
    }

    $whiteIsBot = bgIsBotSeat($players, 'white');
    $blackIsBot = bgIsBotSeat($players, 'black');
    if (!$whiteIsBot && !$blackIsBot) {
        return null;
    }

    if ($status === 'starting') {
        $whiteRoll = $state['startingRolls']['white'] ?? null;
        $blackRoll = $state['startingRolls']['black'] ?? null;

        if (!empty($whiteRoll) && !empty($blackRoll)) {
            if ((int) $whiteRoll === (int) $blackRoll) {
                // On a tie, wait for human to click re-roll (unless both seats are bots)
                if ($whiteIsBot && $blackIsBot) {
                    return [
                        'color' => 'white',
                        'action' => 'roll_for_start',
                        'difficulty' => bgGetSeatDifficulty($players, 'white'),
                        'delayMs' => 850,
                    ];
                }
                return null;
            }

            $winnerColor = (int) $whiteRoll > (int) $blackRoll ? 'white' : 'black';
            if (bgIsBotSeat($players, $winnerColor)) {
                return [
                    'color' => $winnerColor,
                    'action' => 'roll_dice',
                    'difficulty' => bgGetSeatDifficulty($players, $winnerColor),
                    'delayMs' => 950,
                ];
            }
            return null;
        }

        if ($whiteIsBot && empty($whiteRoll)) {
            return [
                'color' => 'white',
                'action' => 'roll_for_start',
                'difficulty' => bgGetSeatDifficulty($players, 'white'),
                'delayMs' => 650,
            ];
        }
        if ($blackIsBot && empty($blackRoll)) {
            return [
                'color' => 'black',
                'action' => 'roll_for_start',
                'difficulty' => bgGetSeatDifficulty($players, 'black'),
                'delayMs' => 650,
            ];
        }
        return null;
    }

    if ($status === 'playing') {
        $turn = (string) ($state['turn'] ?? '');
        if (!in_array($turn, ['white', 'black'], true) || !bgIsBotSeat($players, $turn)) {
            return null;
        }

        $difficulty = bgGetSeatDifficulty($players, $turn);
        if (empty($state['movesLeft'])) {
            return [
                'color' => $turn,
                'action' => 'roll_dice',
                'difficulty' => $difficulty,
                'delayMs' => 750,
            ];
        }

        if (!bgHasLegalMoves($state, $turn)) {
            return [
                'color' => $turn,
                'action' => 'pass_turn',
                'difficulty' => $difficulty,
                'delayMs' => 750,
            ];
        }

        return [
            'color' => $turn,
            'action' => 'move_checker',
            'difficulty' => $difficulty,
            'delayMs' => 750,
        ];
    }

    return null;
}

function bgNeedBotTick(array $state, array $players, ?int $nowMs = null): bool
{
    $pending = bgHasPendingBotAction($state, $players);
    if (!$pending) {
        return !empty($state['botNextActionAt']);
    }
    $now = $nowMs ?? (int) round(microtime(true) * 1000);
    $nextAt = isset($state['botNextActionAt']) ? (int) $state['botNextActionAt'] : 0;
    return $nextAt <= 0 || $now >= $nextAt;
}

function bgScoreBotCandidate(array $state, string $botColor, int $from, $to, array $diceUsed, string $difficulty): float
{
    $score = 0.0;
    $fromProgress = bgProgressFor($botColor, $from);
    $headIdx = bgGetHeadIndex($botColor);
    $headCount = (int) ($state['board'][$headIdx]['count'] ?? 0);

    if ($to === 'off') {
        $score += 70.0;
        // Prefer bearing off from deeper home points when exact
        $score += (24 - $fromProgress) * 1.5;
    } else {
        $toIdx = (int) $to;
        $toProgress = bgProgressFor($botColor, $toIdx);
        $dist = max(1, $toProgress - $fromProgress);
        $score += $dist * 1.1;

        // Entering home quadrant
        if ($fromProgress < 18 && $toProgress >= 18) {
            $score += 26.0;
        }

        // Advancing checkers from head while head is heavy
        if ($from === $headIdx && $headCount >= 4) {
            $score += 11.0;
        }

        // Advancing trailing checkers
        if ($fromProgress < 12) {
            $score += (12 - $fromProgress) * 1.0;
        }

        // Reinforcing or extending a friendly point (especially in mid/home)
        $destCell = $state['board'][$toIdx] ?? null;
        if ($destCell && ($destCell['player'] ?? null) === $botColor) {
            $destCount = (int) ($destCell['count'] ?? 0);
            if ($destCount === 1) {
                $score += ($toProgress >= 12 ? 12.0 : 8.0);
            } elseif ($destCount <= 3) {
                $score += 4.0;
            } else {
                $score -= 2.5;
            }
        } else {
            // Occupying a new empty point in opponent/midfield builds primes
            $score += ($toProgress >= 6 && $toProgress <= 20) ? 7.5 : 4.0;
        }

        // Avoid vacating a strong point unnecessarily when leaving a single checker behind isn't relevant in Long Backgammon,
        // but prefer spreading into 2-4 adjacent points
        $prevNeighbor = ($toIdx + 1) % 24;
        $nextNeighbor = ($toIdx + 23) % 24;
        $hasAdjacentFriendly = (
            (($state['board'][$prevNeighbor]['player'] ?? null) === $botColor) ||
            (($state['board'][$nextNeighbor]['player'] ?? null) === $botColor)
        );
        if ($hasAdjacentFriendly) {
            $score += 5.5;
        }
    }

    // Difficulty jitter so easy/medium feel natural and varied
    $jitterMax = $difficulty === 'easy' ? 28 : ($difficulty === 'hard' ? 3 : 10);
    if ($jitterMax > 0) {
        $score += random_int(0, $jitterMax * 10) / 10.0;
    }

    return $score;
}

function bgChooseBotMove(array $state, string $botColor, string $difficulty = 'medium'): ?array
{
    $singleDieCandidates = [];
    $allCandidates = [];

    for ($from = 0; $from < 24; $from++) {
        $cell = $state['board'][$from] ?? null;
        if (!$cell || ($cell['player'] ?? null) !== $botColor || (int) ($cell['count'] ?? 0) <= 0) {
            continue;
        }

        $legal = bgGetLegalMoves($state, $botColor, $from);
        if (empty($legal)) {
            continue;
        }

        foreach ($legal as $targetKey => $diceUsed) {
            $target = $targetKey === 'off' ? 'off' : (int) $targetKey;
            $candidate = [
                'from' => $from,
                'to' => $target,
                'dice' => $diceUsed,
                'score' => bgScoreBotCandidate($state, $botColor, $from, $target, $diceUsed, $difficulty),
            ];
            $allCandidates[] = $candidate;
            if (count($diceUsed) === 1) {
                $singleDieCandidates[] = $candidate;
            }
        }
    }

    $pool = !empty($singleDieCandidates) ? $singleDieCandidates : $allCandidates;
    if (empty($pool)) {
        return null;
    }

    usort($pool, static function ($a, $b) {
        if ($a['score'] === $b['score']) {
            return 0;
        }
        return $a['score'] > $b['score'] ? -1 : 1;
    });

    return [
        'from' => $pool[0]['from'],
        'to' => $pool[0]['to'],
        'dice' => $pool[0]['dice'],
    ];
}

function bgAdvanceBotStep($pdo, array $room, array $state, array $options = []): array
{
    $players = $options['players'] ?? ($pdo ? bgGetPlayers($pdo, $room['id']) : []);
    $nowMs = isset($options['nowMs']) ? (int) $options['nowMs'] : (int) round(microtime(true) * 1000);
    $immediate = !empty($options['immediate']);

    $pending = bgHasPendingBotAction($state, $players);
    if (!$pending) {
        if (!empty($state['botNextActionAt'])) {
            $state['botNextActionAt'] = null;
            return ['state' => $state, 'changed' => true, 'acted' => false];
        }
        return ['state' => $state, 'changed' => false, 'acted' => false];
    }

    if (!$immediate) {
        $nextAt = isset($state['botNextActionAt']) ? (int) $state['botNextActionAt'] : 0;
        if ($nextAt <= 0) {
            $state['botNextActionAt'] = $nowMs + (int) ($pending['delayMs'] ?? 750);
            return ['state' => $state, 'changed' => true, 'acted' => false];
        }
        if ($nowMs < $nextAt) {
            return ['state' => $state, 'changed' => false, 'acted' => false];
        }
    }

    $botColor = $pending['color'];
    $botAction = $pending['action'];
    $difficulty = $pending['difficulty'] ?? 'medium';
    $justRolled = false;

    if ($botAction === 'roll_for_start') {
        bgExecuteRollForStart($state, $botColor);
        $justRolled = true;
    } elseif ($botAction === 'roll_dice') {
        bgExecuteRollDice($state, $botColor);
        $justRolled = true;
    } elseif ($botAction === 'pass_turn') {
        bgExecutePassTurn($state, $botColor);
    } elseif ($botAction === 'move_checker') {
        $chosen = bgChooseBotMove($state, $botColor, $difficulty);
        if ($chosen) {
            bgApplyMove($state, $botColor, (int) $chosen['from'], $chosen['to']);
            if (($state['status'] ?? '') === 'finished' && $pdo) {
                bgRecordFinalStatsIfNeeded($pdo, $room, $state);
            }
        } else {
            bgExecutePassTurn($state, $botColor);
        }
    }

    // Schedule next bot step if bot still has a pending action
    $nextPending = bgHasPendingBotAction($state, $players);
    if ($nextPending) {
        $nextDelay = $justRolled ? 1050 : (int) ($nextPending['delayMs'] ?? 750);
        $state['botNextActionAt'] = $nowMs + $nextDelay;
    } else {
        $state['botNextActionAt'] = null;
    }

    return ['state' => $state, 'changed' => true, 'acted' => true];
}

function handleGameAction($pdo, $room, $user, $data)
{
    $state = json_decode($room['game_state'] ?? '', true);
    if (!$state) {
        $state = getInitialState();
    }

    $action = $data['type'] ?? $data['game_action'] ?? '';
    $playerColor = bgGetPlayerColor($pdo, $room['id'], $user['id']);

    if (!$playerColor && $action !== 'back_to_lobby') {
        throw new Exception('Player is not part of the game');
    }

    if ($action === 'back_to_lobby') {
        if ($room['is_host']) {
            if (($state['status'] ?? '') === 'finished') {
                bgRecordFinalStatsIfNeeded($pdo, $room, $state);
            }
            $pdo->prepare("UPDATE rooms SET game_type = 'lobby', status = 'waiting', game_state = NULL WHERE id = ?")
                ->execute([$room['id']]);
        }
        return ['status' => 'ok'];
    }

    if ($action === 'start_game' || $action === 'restart_game') {
        if (!$room['is_host']) {
            throw new Exception('Only host can start');
        }
        $state = getInitialState();
        return ['status' => 'ok', 'state' => $state];
    }

    if ($action === 'roll_for_start') {
        bgExecuteRollForStart($state, $playerColor);
        return ['status' => 'ok', 'state' => $state];
    }

    if ($action === 'acknowledge_start') {
        if (($state['status'] ?? '') === 'playing') {
            return ['status' => 'ok', 'state' => $state];
        }
        if (($state['status'] ?? '') !== 'starting') {
            throw new Exception('Game already started');
        }
        if (empty($state['startingRolls']['white']) || empty($state['startingRolls']['black'])) {
            throw new Exception('Starting rolls not finished');
        }
        if ((int) $state['startingRolls']['white'] === (int) $state['startingRolls']['black']) {
            throw new Exception('Need a new starting roll');
        }

        $state['readyToStart']['white'] = true;
        $state['readyToStart']['black'] = true;
        $state['status'] = 'playing';
        $state['dice'] = [];
        $state['movesLeft'] = [];
        $state['headMoved'] = 0;
        $state['turnMoves'] = [];
        $state['started_at'] = time();
        $state['stats_recorded'] = false;
        $state['turn'] = (int) $state['startingRolls']['white'] > (int) $state['startingRolls']['black'] ? 'white' : 'black';
        $state['version'] = (int) $state['version'] + 1;

        return ['status' => 'ok', 'state' => $state];
    }

    if ($action === 'roll_dice') {
        bgExecuteRollDice($state, $playerColor);
        return ['status' => 'ok', 'state' => $state];
    }

    if ($action === 'move_checker') {
        if (($state['status'] ?? '') !== 'playing') {
            throw new Exception('Game is not in playing state');
        }
        if ($state['turn'] !== $playerColor) {
            throw new Exception('Not your turn');
        }

        $fromIndex = isset($data['from']) ? (int) $data['from'] : null;
        $targetIndex = ($data['to'] ?? null) === 'off' ? 'off' : (int) ($data['to'] ?? -1);
        if ($fromIndex === null || $fromIndex < 0 || $fromIndex > 23 || ($targetIndex !== 'off' && ($targetIndex < 0 || $targetIndex > 23))) {
            throw new Exception('Invalid move payload');
        }

        bgApplyMove($state, $playerColor, $fromIndex, $targetIndex);
        if (($state['status'] ?? '') === 'finished') {
            bgRecordFinalStatsIfNeeded($pdo, $room, $state);
        }
        return ['status' => 'ok', 'state' => $state];
    }

    if ($action === 'sync_draft') {
        $rawSteps = $data['steps'] ?? [];
        if (is_string($rawSteps)) {
            $decodedSteps = json_decode($rawSteps, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decodedSteps)) {
                throw new Exception('Invalid draft step payload');
            }
            $steps = $decodedSteps;
        } else {
            $steps = is_array($rawSteps) ? $rawSteps : [];
        }
        $rollId = (int) ($data['rollId'] ?? 0);
        $rev = (int) ($data['rev'] ?? 0);
        bgExecuteSyncDraft($state, $playerColor, $steps, $rollId, $rev);
        return ['status' => 'ok', 'state' => $state];
    }

    if ($action === 'commit_turn') {
        $rawSteps = $data['steps'] ?? [];
        if (is_string($rawSteps)) {
            $decodedSteps = json_decode($rawSteps, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decodedSteps)) {
                throw new Exception('Invalid step payload');
            }
            $steps = $decodedSteps;
        } else {
            $steps = is_array($rawSteps) ? $rawSteps : [];
        }
        $expectedRollId = isset($data['expectedRollId']) ? (int) $data['expectedRollId'] : null;
        bgExecuteCommitTurn($state, $playerColor, $steps, $expectedRollId);
        if (($state['status'] ?? '') === 'finished') {
            bgRecordFinalStatsIfNeeded($pdo, $room, $state);
        }
        return ['status' => 'ok', 'state' => $state];
    }

    if ($action === 'pass_turn') {
        bgExecutePassTurn($state, $playerColor);
        return ['status' => 'ok', 'state' => $state];
    }

    return ['status' => 'error', 'message' => 'Unknown action'];
}

function bgRecordFinalStatsIfNeeded($pdo, $room, &$state)
{
    if (!empty($state['stats_recorded']) || ($state['status'] ?? '') !== 'finished') {
        return;
    }

    $players = bgGetPlayers($pdo, $room['id']);
    if (empty($players)) {
        return;
    }

    $winner = $state['winner'] ?? null;
    if ($winner && empty($state['winType'])) {
        $state['winType'] = bgDetermineWinType($state, $winner);
    }
    $playersData = [];
    foreach ($players as $index => $player) {
        $color = $index === 0 ? 'white' : 'black';
        $isWinner = $winner === $color;
        $offCount = $color === 'white' ? (int) ($state['whiteOff'] ?? 0) : (int) ($state['blackOff'] ?? 0);
        $playersData[] = [
            'user_id' => (int) $player['user_id'],
            'rank' => $isWinner ? 1 : 2,
            'score' => $offCount,
        ];
    }

    require_once __DIR__ . '/../actions/stats.php';

    $startedAt = (int) ($state['started_at'] ?? 0);
    $duration = $startedAt > 0 ? max(0, time() - $startedAt) : 0;
    recordGameStats($pdo, $room, $playersData, $duration);
    $state['stats_recorded'] = true;
}
