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
        $idx = (int) $data['index'];
        if (isset($state['revealed'][$idx]))
            return ['status' => 'ok']; // Already revealed

        // 1. Initial Generation if needed
        if ($state['grid'] === null) {
            $state['grid'] = generateSafeBoard($state['boardSize'], $state['mineCount'], $idx);
        }

        // 2. Perform Reveal
        $cellValue = $state['grid'][$idx];
        if ($cellValue === -1) {
            $state['revealed'][$idx] = $user['id'];
            $state['scores'][$user['id']] = max(0, ($state['scores'][$user['id']] ?? 0) - 50);
            
            // SOLO MODE: Instant Game Over
            if (count($state['turnOrder']) === 1) {
                $state['status'] = 'finished';
                $state['history'][] = ['type' => 'mine_hit_solo', 'user_id' => $user['id'], 'index' => $idx];
                finalizeMinesweeper($pdo, $room['id'], $state);
            } else {
                $state['stunned'][$user['id']] = 1; // Stun for 1 turn in multiplayer
                $state['history'][] = ['type' => 'reveal', 'user_id' => $user['id'], 'index' => $idx, 'is_mine' => true];
                advanceTurn($state);
            }
        } else {
            $before = $state['safeCellsRemaining'];
            revealRecursively($state, $idx, $user['id']);
            $opened = $before - $state['safeCellsRemaining'];
            if ($opened > 0) {
                $state['scores'][$user['id']] = ($state['scores'][$user['id']] ?? 0) + ($opened * 10);
            }
            $state['history'][] = ['type' => 'reveal', 'user_id' => $user['id'], 'index' => $idx, 'is_mine' => false];
            advanceTurn($state);
        }

        checkVictory($pdo, $room['id'], $state);
        updateGameState($room['id'], $state);
        return ['status' => 'ok', 'state' => $state];
    }

    if ($action === 'toggle_flag') {
        $idx = (int) $data['index'];

        if ($state['grid'] === null) {
            return ['status' => 'error', 'message' => 'Первый ход должен быть открытием клетки'];
        }

        if (isset($state['revealed'][$idx]))
            return ['status' => 'ok'];

        if (isset($state['flags'][$idx])) {
            // Removing a flag is free (correction, not a move)
            unset($state['flags'][$idx]);
        } else {
            // Placing a flag costs a turn, but gives no points to prevent "sonar" exploit
            $state['flags'][$idx] = $user['id'];
            advanceTurn($state);
        }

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
                advanceTurn($state);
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

function advanceTurn(&$state)
{
    $state['currentTurnIndex'] = ($state['currentTurnIndex'] + 1) % count($state['turnOrder']);

    // Check if next player is stunned
    $nextUid = $state['turnOrder'][$state['currentTurnIndex']];
    if (($state['stunned'][$nextUid] ?? 0) > 0) {
        $state['stunned'][$nextUid]--;
        advanceTurn($state); // Skip this turn
    }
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
