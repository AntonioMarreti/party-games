<?php
// server/games/minesweeper_br.php

function getInitialState()
{
    return [
        'status' => 'setup', // setup, playing, finished
        'grid' => null,      // Will be initialized on first move
        'boardSize' => [10, 10], // rows, cols
        'mineCount' => 12,
        'revealed' => [],    // index -> user_id
        'flags' => [],       // index -> user_id
        'scores' => [],      // user_id -> int
        'playersInfo' => [], // user_id -> { name, avatar }
        'stunned' => [],     // user_id -> int (remaining turns to skip)
        'difficulty' => 'medium', // easy, medium, hard
        'turnOrder' => [],
        'currentTurnIndex' => 0,
        'safeCellsRemaining' => 0,
        'history' => [],
        'started_at' => 0,
        'stats_recorded' => false
    ];
}

function startMinesweeperRound($pdo, $room, &$state)
{
    if (!$room['is_host'])
        throw new Exception("Only host can start");

    // Re-fetch players to set turn order
    $stmt = $pdo->prepare("SELECT user_id FROM room_players WHERE room_id = ? ORDER BY id ASC");
    $stmt->execute([$room['id']]);
    $uids = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $state['turnOrder'] = $uids;
    $state['status'] = 'playing';
    $state['grid'] = null;
    $state['revealed'] = [];
    $state['flags'] = [];
    $state['currentTurnIndex'] = 0;
    $state['scores'] = array_fill_keys($uids, 0);
    $state['stunned'] = array_fill_keys($uids, 0);
    $state['history'] = [];
    $state['started_at'] = time();
    $state['stats_recorded'] = false;
    unset($state['gameResults'], $state['winner'], $state['finished_at'], $state['result']);

    // Board settings based on difficulty
    $rows = 9;
    $cols = 9;
    $mines = 14; // Medium
    if ($state['difficulty'] === 'easy') {
        $rows = 8;
        $cols = 8;
        $mines = 10;
    }
    if ($state['difficulty'] === 'hard') {
        $rows = 10;
        $cols = 12;
        $mines = 22;
    }

    $state['boardSize'] = [$rows, $cols];
    $state['mineCount'] = $mines;
    $state['safeCellsRemaining'] = ($rows * $cols) - $mines;

    updateGameState($room['id'], $state);
    return ['status' => 'ok', 'state' => $state];
}

function handleGameAction($pdo, $room, $user, $data)
{
    $state = json_decode($room['game_state'], true);
    if (!$state)
        $state = getInitialState();

    $action = $data['type'] ?? $data['game_action'] ?? '';

    // Global action: back_to_lobby works from any state
    if ($action === 'back_to_lobby') {
        if ($room['is_host']) {
            $pdo->prepare("UPDATE rooms SET game_type = 'lobby', status = 'waiting', game_state = NULL WHERE id = ?")
                ->execute([$room['id']]);
        }
        return ['status' => 'ok'];
    }

    if ($action === 'start_game' && in_array((string) ($state['status'] ?? ''), ['setup', 'finished'], true)) {
        return startMinesweeperRound($pdo, $room, $state);
    }

    if ($state['status'] === 'setup') {
        if ($action === 'set_difficulty') {
            if (!$room['is_host'])
                throw new Exception("Only host can change difficulty");
            $diff = $data['difficulty'] ?? 'medium';
            if (!in_array($diff, ['easy', 'medium', 'hard']))
                $diff = 'medium';
            $state['difficulty'] = $diff;
            updateGameState($room['id'], $state);
            return ['status' => 'ok', 'state' => $state];
        }
        return ['status' => 'ok', 'state' => $state];
    }

    // --- PLAYING PHASE ---
    if ($state['status'] === 'finished') {
        return ['status' => 'error', 'message' => 'Игра уже завершена'];
    }

    $currentUid = $state['turnOrder'][$state['currentTurnIndex']];
    if ((string) $currentUid !== (string) $user['id']) {
        return ['status' => 'error', 'message' => 'Сейчас не ваш ход'];
    }

    if ($action === 'reveal_cell') {
        $idx = (int) ($data['index'] ?? -1);
        $totalCells = (int) ($state['boardSize'][0] ?? 9) * (int) ($state['boardSize'][1] ?? 9);
        if ($idx < 0 || $idx >= $totalCells) {
            return ['status' => 'error', 'message' => 'Неверная клетка'];
        }
        if (isset($state['revealed'][$idx])) {
            return ['status' => 'ok', 'state' => $state]; // Already revealed
        }

        minesweeperExecuteReveal($pdo, (int) $room['id'], $state, $user['id'], $idx);
        updateGameState($room['id'], $state);
        return ['status' => 'ok', 'state' => $state];
    }

    if ($action === 'toggle_flag') {
        $idx = (int) ($data['index'] ?? -1);

        if ($state['grid'] === null) {
            return ['status' => 'error', 'message' => 'Первый ход должен быть открытием клетки'];
        }

        if (isset($state['revealed'][$idx]))
            return ['status' => 'ok', 'state' => $state];

        minesweeperExecuteToggleFlag($state, $user['id'], $idx);
        updateGameState($room['id'], $state);
        return ['status' => 'ok', 'state' => $state];
    }

    if ($action === 'chord') {
        $idx = (int) $data['index'];
        if (!isset($state['revealed'][$idx]))
            return ['status' => 'error', 'message' => 'Клетка еще не открыта'];
        $val = $state['grid'][$idx];
        if ($val <= 0)
            return ['status' => 'error', 'message' => 'Здесь нельзя использовать аккорд'];

        $neighbors = getNeighbors($idx, $state['boardSize'][0], $state['boardSize'][1]);
        $flagCount = 0;
        foreach ($neighbors as $n) {
            if (isset($state['flags'][$n]))
                $flagCount++;
        }

        if ($flagCount === $val) {
            $before = $state['safeCellsRemaining'];
            $hitMine = false;
            foreach ($neighbors as $n) {
                if (!isset($state['revealed'][$n]) && !isset($state['flags'][$n])) {
                    if ($state['grid'][$n] === -1) {
                        $state['revealed'][$n] = $user['id'];
                        $state['scores'][$user['id']] = max(0, ($state['scores'][$user['id']] ?? 0) - 50);
                        
                        // SOLO MODE: Instant Game Over on chord hit
                        if (count($state['turnOrder']) === 1) {
                            $state['status'] = 'finished';
                            $state['history'][] = ['type' => 'mine_hit_solo', 'user_id' => $user['id'], 'index' => $n];
                            $hitMine = true;
                            break; 
                        } else {
                            $state['stunned'][$user['id']] = 1;
                            $hitMine = true;
                        }
                    } else {
                        revealRecursively($state, $n, $user['id']);
                    }
                }
            }

            $opened = $before - $state['safeCellsRemaining'];
            if ($opened > 0 && !$hitMine)
                $state['scores'][$user['id']] = ($state['scores'][$user['id']] ?? 0) + ($opened * 10);

            if ($state['status'] === 'finished') {
                finalizeMinesweeper($pdo, $room['id'], $state);
            } else {
                minesweeperAdvanceTurn($state);
            }
        }

        checkVictory($pdo, $room['id'], $state);
        updateGameState($room['id'], $state);
        return ['status' => 'ok', 'state' => $state];
    }

    return ['status' => 'error', 'message' => 'Unknown action'];
}

function generateSafeBoard($size, $mineCount, $firstClickIdx)
{
    list($rows, $cols) = $size;
    $totalCells = $rows * $cols;

    // Simple logic: keep trying until board is solvable and first click is 0.
    // Higher attempt limit. For small boards, 2000 attempts is near-instant.
    for ($attempt = 0; $attempt < 2000; $attempt++) {
        $grid = array_fill(0, $totalCells, 0);
        $minesPlaced = 0;

        // Define safety zone (3x3 around first click)
        $safety = getNeighbors($firstClickIdx, $rows, $cols);
        $safety[] = $firstClickIdx;

        while ($minesPlaced < $mineCount) {
            $r = rand(0, $totalCells - 1);
            if ($grid[$r] !== -1 && !in_array($r, $safety)) {
                $grid[$r] = -1;
                $minesPlaced++;
            }
        }

        // Calculate neighbors
        for ($i = 0; $i < $totalCells; $i++) {
            if ($grid[$i] === -1)
                continue;
            $count = 0;
            foreach (getNeighbors($i, $rows, $cols) as $n) {
                if ($grid[$n] === -1)
                    $count++;
            }
            $grid[$i] = $count;
        }

        if (isSolvable($grid, $size, $firstClickIdx)) {
            return $grid;
        }
    }

    // We never reduce mines anymore to keep difficulty honest.
    // 2000 attempts is practically guaranteed to find a solution for 9x9.
    return $grid;
}

function isSolvable($grid, $size, $startIdx)
{
    list($rows, $cols) = $size;
    $revealed = [];
    $flags = [];
    $safeToOpen = [$startIdx];

    while (!empty($safeToOpen)) {
        while (!empty($safeToOpen)) {
            $curr = array_pop($safeToOpen);
            if (isset($revealed[$curr]))
                continue;
            $revealed[$curr] = true;
            if ($grid[$curr] === 0) {
                foreach (getNeighbors($curr, $rows, $cols) as $n) {
                    if (!isset($revealed[$n]))
                        $safeToOpen[] = $n;
                }
            }
        }

        // Deduction
        $progress = false;
        foreach (array_keys($revealed) as $idx) {
            $val = $grid[$idx];
            if ($val <= 0)
                continue;

            $neighbors = getNeighbors($idx, $rows, $cols);
            $unrev = array_filter($neighbors, function ($n) use (&$revealed) {
                return !isset($revealed[$n]);
            });
            $f = array_filter($neighbors, function ($n) use (&$flags) {
                return isset($flags[$n]);
            });

            if (count($unrev) === $val) {
                foreach ($unrev as $u) {
                    if (!isset($flags[$u])) {
                        $flags[$u] = true;
                        $progress = true;
                    }
                }
            }

            if (count($f) === $val) {
                foreach ($unrev as $u) {
                    if (!isset($flags[$u]) && !isset($revealed[$u])) {
                        $safeToOpen[] = $u;
                        $progress = true;
                    }
                }
            }

            // ADVANCED: Subset/Double-constraint logic
            if (!$progress) {
                foreach (array_keys($revealed) as $idx2) {
                    if ($idx === $idx2) continue;
                    $val2 = $grid[$idx2];
                    if ($val2 <= 0) continue;

                    $neighbors2 = getNeighbors($idx2, $rows, $cols);
                    $unrev2 = array_filter($neighbors2, function ($n) use (&$revealed) {
                        return !isset($revealed[$n]);
                    });
                    $f2 = array_filter($neighbors2, function ($n) use (&$flags) {
                        return isset($flags[$n]);
                    });

                    $rem1 = $val - count($f);
                    $rem2 = $val2 - count($f2);

                    // If unrev2 is a subset of unrev
                    if (count($unrev2) > 0 && count(array_diff($unrev2, $unrev)) === 0) {
                        $diff = array_diff($unrev, $unrev2);
                        $remDiff = $rem1 - $rem2;

                        if ($remDiff === 0 && count($diff) > 0) {
                            foreach ($diff as $d) {
                                if (!isset($revealed[$d]) && !isset($flags[$d])) {
                                    $safeToOpen[] = $d;
                                    $progress = true;
                                }
                            }
                        } elseif ($remDiff === count($diff) && count($diff) > 0) {
                            foreach ($diff as $d) {
                                if (!isset($flags[$d])) {
                                    $flags[$d] = true;
                                    $progress = true;
                                }
                            }
                        }
                    }
                }
            }
        }
        if (!$progress)
            break;
    }

    $safeCount = 0;
    foreach ($grid as $v)
        if ($v !== -1)
            $safeCount++;
    return count($revealed) === $safeCount;
}

function getNeighbors($idx, $rows, $cols)
{
    $r = floor($idx / $cols);
    $c = $idx % $cols;
    $res = [];
    for ($dr = -1; $dr <= 1; $dr++) {
        for ($dc = -1; $dc <= 1; $dc++) {
            if ($dr === 0 && $dc === 0)
                continue;
            $nr = $r + $dr;
            $nc = $c + $dc;
            if ($nr >= 0 && $nr < $rows && $nc >= 0 && $nc < $cols) {
                $res[] = $nr * $cols + $nc;
            }
        }
    }
    return $res;
}

function revealRecursively(&$state, $idx, $uid)
{
    if (isset($state['revealed'][$idx]))
        return;
    if ($state['grid'][$idx] === -1)
        return; // Don't auto-reveal mines in flood fill

    $state['revealed'][$idx] = $uid;
    $state['safeCellsRemaining']--;
    unset($state['flags'][$idx]); // Clear flag if revealed

    if ($state['grid'][$idx] === 0) {
        foreach (getNeighbors($idx, $state['boardSize'][0], $state['boardSize'][1]) as $n) {
            revealRecursively($state, $n, $uid);
        }
    }
}

function minesweeperExecuteReveal($pdo, int $roomId, array &$state, $userId, int $idx): void
{
    if ($state['grid'] === null) {
        $state['grid'] = generateSafeBoard($state['boardSize'], $state['mineCount'], $idx);
    }

    unset($state['flags'][$idx]);
    $cellValue = $state['grid'][$idx];
    if ($cellValue === -1) {
        $state['revealed'][$idx] = $userId;
        $state['scores'][$userId] = max(0, ($state['scores'][$userId] ?? 0) - 50);

        if (count($state['turnOrder']) === 1) {
            $state['status'] = 'finished';
            $state['history'][] = ['type' => 'mine_hit_solo', 'user_id' => $userId, 'index' => $idx];
            if ($pdo && $roomId > 0) {
                finalizeMinesweeper($pdo, $roomId, $state);
            }
        } else {
            $state['stunned'][$userId] = 1; // Stun for 1 turn in multiplayer
            $state['history'][] = ['type' => 'reveal', 'user_id' => $userId, 'index' => $idx, 'is_mine' => true];
            minesweeperAdvanceTurn($state);
        }
    } else {
        $before = $state['safeCellsRemaining'];
        revealRecursively($state, $idx, $userId);
        $opened = $before - $state['safeCellsRemaining'];
        if ($opened > 0) {
            $state['scores'][$userId] = ($state['scores'][$userId] ?? 0) + ($opened * 10);
        }
        $state['history'][] = ['type' => 'reveal', 'user_id' => $userId, 'index' => $idx, 'is_mine' => false];
        minesweeperAdvanceTurn($state);
    }

    checkVictory($pdo, $roomId, $state);
}

function minesweeperExecuteToggleFlag(array &$state, $userId, int $idx): void
{
    if (isset($state['flags'][$idx])) {
        unset($state['flags'][$idx]);
    } else {
        $state['flags'][$idx] = $userId;
        $state['history'][] = ['type' => 'flag', 'user_id' => $userId, 'index' => $idx];
        minesweeperAdvanceTurn($state);
    }
}

function minesweeperAdvanceTurn(&$state)
{
    $turnOrder = $state['turnOrder'] ?? [];
    $count = count($turnOrder);
    if ($count === 0) {
        return;
    }

    $maxSkips = $count * 3;
    for ($step = 0; $step < $maxSkips; $step++) {
        $state['currentTurnIndex'] = (((int) ($state['currentTurnIndex'] ?? 0)) + 1) % $count;
        $nextUid = $turnOrder[$state['currentTurnIndex']];
        if (($state['stunned'][$nextUid] ?? 0) > 0) {
            $state['stunned'][$nextUid]--;
            continue;
        }
        return;
    }
}

// === SERVER-SIDE MINESWEEPER BOT ENGINE (Wave B1) ===

function minesweeperFindPendingBotAction(array $state, array $players): ?array
{
    if (($state['status'] ?? '') !== 'playing') {
        return null;
    }
    $turnOrder = $state['turnOrder'] ?? [];
    $turnIndex = (int) ($state['currentTurnIndex'] ?? 0);
    if (!isset($turnOrder[$turnIndex])) {
        return null;
    }
    $currentUid = (string) $turnOrder[$turnIndex];

    foreach ($players as $p) {
        $pid = (string) ($p['id'] ?? $p['user_id'] ?? '');
        if ($pid === $currentUid && !empty($p['is_bot'])) {
            $diff = strtolower((string) ($p['bot_difficulty'] ?? 'medium'));
            if (!in_array($diff, ['easy', 'medium', 'hard'], true)) {
                $diff = 'medium';
            }
            return [
                'bot_user_id' => $pid,
                'difficulty' => $diff,
                'delay_ms' => 1050,
            ];
        }
    }

    return null;
}

/**
 * Fair deduction over ONLY revealed cells (never inspects hidden mine positions).
 *
 * @return array{safe: array<int, int>, mines: array<int, int>, frontierRisk: array<int, float>}
 */
function minesweeperAnalyzeVisibleBoard(array $state, bool $useSubsetLogic): array
{
    [$rows, $cols] = $state['boardSize'];
    $grid = $state['grid'];
    $revealed = $state['revealed'] ?? [];

    $deducedSafe = [];
    $deducedMines = [];

    // Iterate deduction until fixed point
    for ($pass = 0; $pass < 12; $pass++) {
        $progress = false;
        $constraints = [];

        foreach ($revealed as $idx => $_owner) {
            $i = (int) $idx;
            $val = (int) ($grid[$i] ?? 0);
            if ($val <= 0) {
                continue;
            }

            $neighbors = getNeighbors($i, $rows, $cols);
            $revealedMines = 0;
            $knownMines = 0;
            $unknown = [];

            foreach ($neighbors as $n) {
                if (isset($revealed[$n])) {
                    if ((int) ($grid[$n] ?? 0) === -1) {
                        $revealedMines++;
                    }
                } elseif (isset($deducedMines[$n])) {
                    $knownMines++;
                } elseif (!isset($deducedSafe[$n])) {
                    $unknown[] = $n;
                }
            }

            $rem = $val - $revealedMines - $knownMines;
            if (empty($unknown)) {
                continue;
            }

            if ($rem <= 0) {
                foreach ($unknown as $u) {
                    if (!isset($deducedSafe[$u])) {
                        $deducedSafe[$u] = true;
                        $progress = true;
                    }
                }
            } elseif ($rem === count($unknown)) {
                foreach ($unknown as $u) {
                    if (!isset($deducedMines[$u])) {
                        $deducedMines[$u] = true;
                        $progress = true;
                    }
                }
            } else {
                $constraints[] = ['unknown' => $unknown, 'rem' => $rem];
            }
        }

        // Subset constraint resolution (for hard, or when basic pass stalled)
        if ($useSubsetLogic && !$progress && count($constraints) > 1) {
            $cCount = count($constraints);
            for ($a = 0; $a < $cCount; $a++) {
                $uA = $constraints[$a]['unknown'];
                $remA = $constraints[$a]['rem'];
                for ($b = 0; $b < $cCount; $b++) {
                    if ($a === $b) {
                        continue;
                    }
                    $uB = $constraints[$b]['unknown'];
                    if (count($uB) >= count($uA)) {
                        continue;
                    }
                    // Check if uB is a strict subset of uA
                    if (empty(array_diff($uB, $uA))) {
                        $diff = array_values(array_diff($uA, $uB));
                        $remDiff = $remA - $constraints[$b]['rem'];
                        if ($remDiff === 0) {
                            foreach ($diff as $d) {
                                if (!isset($deducedSafe[$d])) {
                                    $deducedSafe[$d] = true;
                                    $progress = true;
                                }
                            }
                        } elseif ($remDiff === count($diff)) {
                            foreach ($diff as $d) {
                                if (!isset($deducedMines[$d])) {
                                    $deducedMines[$d] = true;
                                    $progress = true;
                                }
                            }
                        }
                    }
                }
            }
        }

        if (!$progress) {
            break;
        }
    }

    // Estimate frontier mine risk per unknown cell
    $frontierRisk = [];
    foreach ($revealed as $idx => $_owner) {
        $i = (int) $idx;
        $val = (int) ($grid[$i] ?? 0);
        if ($val <= 0) {
            continue;
        }
        $neighbors = getNeighbors($i, $rows, $cols);
        $revealedMines = 0;
        $knownMines = 0;
        $unknown = [];
        foreach ($neighbors as $n) {
            if (isset($revealed[$n])) {
                if ((int) ($grid[$n] ?? 0) === -1) {
                    $revealedMines++;
                }
            } elseif (isset($deducedMines[$n])) {
                $knownMines++;
            } elseif (!isset($deducedSafe[$n])) {
                $unknown[] = $n;
            }
        }
        if (!empty($unknown)) {
            $prob = max(0.0, min(1.0, ($val - $revealedMines - $knownMines) / count($unknown)));
            foreach ($unknown as $u) {
                if (!isset($frontierRisk[$u]) || $prob > $frontierRisk[$u]) {
                    $frontierRisk[$u] = $prob;
                }
            }
        }
    }

    return [
        'safe' => array_keys($deducedSafe),
        'mines' => array_keys($deducedMines),
        'frontierRisk' => $frontierRisk,
    ];
}

function minesweeperChooseBotAction(array $state, string $difficulty = 'medium'): ?array
{
    [$rows, $cols] = $state['boardSize'];
    $totalCells = $rows * $cols;

    // First click of the game -> safe center opening
    if ($state['grid'] === null) {
        $centerR = (int) floor($rows / 2) + mt_rand(-1, 1);
        $centerC = (int) floor($cols / 2) + mt_rand(-1, 1);
        $centerR = max(0, min($rows - 1, $centerR));
        $centerC = max(0, min($cols - 1, $centerC));
        return ['type' => 'reveal_cell', 'index' => ($centerR * $cols) + $centerC];
    }

    $revealed = $state['revealed'] ?? [];
    $flags = $state['flags'] ?? [];
    $diff = strtolower($difficulty);

    $unrevealed = [];
    for ($i = 0; $i < $totalCells; $i++) {
        if (!isset($revealed[$i])) {
            $unrevealed[] = $i;
        }
    }
    if (empty($unrevealed)) {
        return null;
    }

    $analysis = minesweeperAnalyzeVisibleBoard($state, $diff === 'hard');
    $safe = $analysis['safe'];
    $deducedMines = $analysis['mines'];
    $deducedMineSet = array_fill_keys($deducedMines, true);
    $frontierRisk = $analysis['frontierRisk'];

    // Prevent consecutive flag loops (always reveal after a flag or near endgame)
    $lastHist = !empty($state['history']) ? end($state['history']) : null;
    $lastWasFlag = is_array($lastHist) && (($lastHist['type'] ?? '') === 'flag');
    $allowFlag = !$lastWasFlag
        && ((int) ($state['safeCellsRemaining'] ?? 0) > 4)
        && (count($flags) < (int) ($state['mineCount'] ?? 10));

    $unflaggedMines = array_values(array_filter(
        $deducedMines,
        static fn(int $m): bool => !isset($flags[$m]) && !isset($revealed[$m])
    ));

    if ($diff === 'easy') {
        // Easy: 60% uses safe deduction, 12% flags a deduced mine, 28% gambles on frontier/unrevealed
        $roll = mt_rand(1, 100);
        if (!empty($safe) && $roll <= 60) {
            return ['type' => 'reveal_cell', 'index' => $safe[array_rand($safe)]];
        }
        if ($allowFlag && !empty($unflaggedMines) && $roll > 60 && $roll <= 72) {
            return ['type' => 'toggle_flag', 'index' => $unflaggedMines[array_rand($unflaggedMines)]];
        }
        $nonFlagged = array_values(array_filter($unrevealed, static fn(int $c): bool => !isset($flags[$c])));
        $frontierPool = array_values(array_filter(array_keys($frontierRisk), static fn(int $c): bool => !isset($flags[$c])));
        if (!empty($frontierPool)) {
            return ['type' => 'reveal_cell', 'index' => $frontierPool[array_rand($frontierPool)]];
        }
        $pool = !empty($nonFlagged) ? $nonFlagged : $unrevealed;
        return ['type' => 'reveal_cell', 'index' => $pool[array_rand($pool)]];
    }

    if ($diff === 'medium') {
        if (!empty($safe)) {
            if ($allowFlag && !empty($unflaggedMines) && mt_rand(1, 100) <= 14) {
                return ['type' => 'toggle_flag', 'index' => $unflaggedMines[array_rand($unflaggedMines)]];
            }
            return ['type' => 'reveal_cell', 'index' => $safe[array_rand($safe)]];
        }
    } else {
        // HARD: always take 100% deduced safe cells immediately
        if (!empty($safe)) {
            return ['type' => 'reveal_cell', 'index' => $safe[array_rand($safe)]];
        }
    }

    // No 100% safe cell deduced: pick lowest estimated mine probability (excluding deduced mines)
    $revealedMinesCount = 0;
    foreach ($revealed as $idx => $_owner) {
        if ((int) ($state['grid'][(int) $idx] ?? 0) === -1) {
            $revealedMinesCount++;
        }
    }
    $remainingPool = array_values(array_filter(
        $unrevealed,
        static fn(int $c): bool => !isset($deducedMineSet[$c])
    ));
    if (empty($remainingPool)) {
        $remainingPool = $unrevealed;
    }

    $remMinesEst = max(0, (int) ($state['mineCount'] ?? 0) - $revealedMinesCount - count($deducedMines));
    $interiorPrior = min(0.95, $remMinesEst / max(1, count($remainingPool)));

    $bestRisk = 2.0;
    $bestCandidates = [];
    foreach ($remainingPool as $cellIdx) {
        $risk = array_key_exists($cellIdx, $frontierRisk) ? $frontierRisk[$cellIdx] : $interiorPrior;
        if (isset($flags[$cellIdx])) {
            $risk = min(0.99, $risk + 0.35);
        }
        if ($risk < $bestRisk - 0.001) {
            $bestRisk = $risk;
            $bestCandidates = [$cellIdx];
        } elseif (abs($risk - $bestRisk) <= 0.001) {
            $bestCandidates[] = $cellIdx;
        }
    }

    return ['type' => 'reveal_cell', 'index' => $bestCandidates[array_rand($bestCandidates)]];
}

function minesweeperAdvanceBotStep($pdo, array $room, array $state, array $players): array
{
    $pending = minesweeperFindPendingBotAction($state, $players);
    if ($pending === null) {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $botUid = $pending['bot_user_id'];
    // Safety guard: if current bot still has stun counter > 0, consume stun and advance turn
    if ((int) ($state['stunned'][$botUid] ?? 0) > 0) {
        $state['stunned'][$botUid]--;
        minesweeperAdvanceTurn($state);
        return ['changed' => true, 'acted' => true, 'state' => $state];
    }

    $chosen = minesweeperChooseBotAction($state, $pending['difficulty']);
    if ($chosen === null) {
        checkVictory($pdo, (int) ($room['id'] ?? 0), $state);
        return ['changed' => true, 'acted' => false, 'state' => $state];
    }

    $roomId = (int) ($room['id'] ?? 0);
    if (($chosen['type'] ?? '') === 'toggle_flag') {
        minesweeperExecuteToggleFlag($state, $botUid, (int) $chosen['index']);
    } else {
        minesweeperExecuteReveal($pdo, $roomId, $state, $botUid, (int) $chosen['index']);
    }

    return ['changed' => true, 'acted' => true, 'state' => $state];
}

function checkVictory($pdo, $roomId, &$state)
{
    if ($state['safeCellsRemaining'] <= 0) {
        $state['status'] = 'finished';
        finalizeMinesweeper($pdo, $roomId, $state);
    }
}

function finalizeMinesweeper($pdo, $roomId, &$state)
{
    if (!empty($state['stats_recorded'])) {
        return;
    }

    $scores = $state['scores'];
    arsort($scores);

    $playersData = [];
    $rank = 1;
    $prevScore = null;
    $realRank = 1;

    foreach ($scores as $uid => $score) {
        if ($prevScore !== null && $score < $prevScore) {
            $rank = $realRank;
        }
        $playersData[] = [
            'user_id' => $uid,
            'score' => $score,
            'rank' => $rank
        ];
        $prevScore = $score;
        $realRank++;
    }

    $state['gameResults'] = $playersData;

    // Save Stats
    if ($pdo && $roomId > 0) {
        $statsFile = __DIR__ . '/../actions/stats.php';
        if (file_exists($statsFile)) {
            require_once $statsFile;
            if (function_exists('recordGameStats')) {
                $roomStmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
                $roomStmt->execute([$roomId]);
                $roomInfo = $roomStmt->fetch(PDO::FETCH_ASSOC);
                if ($roomInfo) {
                    $startedAt = (int) ($state['started_at'] ?? 0);
                    $duration = $startedAt > 0 ? max(0, time() - $startedAt) : 0;
                    recordGameStats($pdo, $roomInfo, $playersData, $duration);
                    $state['stats_recorded'] = true;
                }
            }
        }
    }
}

function minesweeperBuildPlayerProjection(array $state, $viewerId = null): array
{
    $projection = $state;

    // Only mask closed cells while the round is actively playing.
    // In 'setup' grid is null anyway; in 'finished' the complete board is preserved
    // to display unrevealed mines on the end-game summary screen.
    if (($projection['status'] ?? '') === 'playing' && is_array($projection['grid'] ?? null)) {
        $revealed = is_array($projection['revealed'] ?? null) ? $projection['revealed'] : [];
        $maskedGrid = [];
        $totalCells = count($projection['grid']);
        for ($i = 0; $i < $totalCells; $i++) {
            $isRevealed = isset($revealed[$i]) || isset($revealed[(string) $i]);
            $maskedGrid[$i] = $isRevealed ? (int) $projection['grid'][$i] : null;
        }
        $projection['grid'] = $maskedGrid;
    }

    return $projection;
}
