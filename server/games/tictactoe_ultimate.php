<?php
// server/games/tictactoe_ultimate.php

function getInitialState()
{
    return [
        'phase' => 'lobby',
        'boards' => array_fill(0, 9, array_fill(0, 9, null)),
        'mini_wins' => array_fill(0, 9, null),
        'active_mini_board' => null, // null / -1 means any
        'current_turn' => null,
        'winner' => null,
        'winning_line' => null,
        'history' => [],
        'started_at' => null,
        'stats_recorded' => false
    ];
}

function tttuNormalizePlayersOrder(array $players): array
{
    $ids = [];
    foreach ($players as $p) {
        if (is_array($p)) {
            $id = (string) ($p['id'] ?? $p['user_id'] ?? '');
            if ($id !== '') {
                $ids[] = $id;
            }
        } else {
            $id = (string) $p;
            if ($id !== '') {
                $ids[] = $id;
            }
        }
    }
    return $ids;
}

function tttuBuildSymbolsMap(array $playerIds): array
{
    $symbols = [];
    if (isset($playerIds[0])) {
        $symbols[$playerIds[0]] = 'X';
    }
    if (isset($playerIds[1])) {
        $symbols[$playerIds[1]] = 'O';
    }
    return $symbols;
}

function tttuFindPendingBotAction(array $state, array $players): ?array
{
    if (($state['phase'] ?? '') !== 'playing') {
        return null;
    }
    $currentTurn = (string) ($state['current_turn'] ?? '');
    if ($currentTurn === '') {
        return null;
    }

    foreach ($players as $p) {
        $pid = (string) ($p['id'] ?? $p['user_id'] ?? '');
        if ($pid === $currentTurn && !empty($p['is_bot'])) {
            $diff = strtolower((string) ($p['bot_difficulty'] ?? 'medium'));
            if (!in_array($diff, ['easy', 'medium', 'hard'], true)) {
                $diff = 'medium';
            }
            return [
                'bot_user_id' => $pid,
                'difficulty' => $diff,
                'delay_ms' => 1100,
            ];
        }
    }

    return null;
}

function tttuListLegalMoves(array $state): array
{
    $moves = [];
    $active = $state['active_mini_board'] ?? null;
    $anyAllowed = ($active === null || (int) $active === -1);
    $boards = $state['boards'] ?? [];
    $miniWins = $state['mini_wins'] ?? [];

    for ($b = 0; $b < 9; $b++) {
        if (!$anyAllowed && (int) $active !== $b) {
            continue;
        }
        if (($miniWins[$b] ?? null) !== null) {
            continue;
        }
        $mini = $boards[$b] ?? [];
        for ($c = 0; $c < 9; $c++) {
            if (($mini[$c] ?? null) === null) {
                $moves[] = ['board_index' => $b, 'cell_index' => $c];
            }
        }
    }

    return $moves;
}

function tttuMiniHasImmediateWin(array $miniBoard, string $symbol): bool
{
    $lines = [[0, 1, 2], [3, 4, 5], [6, 7, 8], [0, 3, 6], [1, 4, 7], [2, 5, 8], [0, 4, 8], [2, 4, 6]];
    foreach ($lines as $line) {
        $sym = 0;
        $empty = 0;
        foreach ($line as $idx) {
            $v = $miniBoard[$idx] ?? null;
            if ($v === $symbol) {
                $sym++;
            } elseif ($v === null) {
                $empty++;
            }
        }
        if ($sym === 2 && $empty === 1) {
            return true;
        }
    }
    return false;
}

function tttuCountTwoInRow(array $board, string $symbol): int
{
    $lines = [[0, 1, 2], [3, 4, 5], [6, 7, 8], [0, 3, 6], [1, 4, 7], [2, 5, 8], [0, 4, 8], [2, 4, 6]];
    $count = 0;
    foreach ($lines as $line) {
        $sym = 0;
        $empty = 0;
        foreach ($line as $idx) {
            $v = $board[$idx] ?? null;
            if ($v === $symbol) {
                $sym++;
            } elseif ($v === null) {
                $empty++;
            }
        }
        if ($sym === 2 && $empty === 1) {
            $count++;
        }
    }
    return $count;
}

function tttuWouldCompleteLine(array $board, int $idx, string $symbol): bool
{
    if (($board[$idx] ?? null) !== null) {
        return false;
    }
    $copy = $board;
    $copy[$idx] = $symbol;
    $win = checkUltimateWinner($copy);
    return $win !== null && $win['symbol'] === $symbol;
}

function tttuChooseBotMove(array $state, string $botSymbol, string $difficulty = 'medium'): ?array
{
    $moves = tttuListLegalMoves($state);
    if (empty($moves)) {
        return null;
    }

    $oppSymbol = $botSymbol === 'X' ? 'O' : 'X';
    $diff = strtolower($difficulty);

    if ($diff === 'easy') {
        // Easy: 30% chance to grab an immediate mini-board win, otherwise random
        if (mt_rand(1, 100) <= 30) {
            foreach ($moves as $m) {
                if (tttuWouldCompleteLine($state['boards'][$m['board_index']], $m['cell_index'], $botSymbol)) {
                    return $m;
                }
            }
        }
        return $moves[array_rand($moves)];
    }

    $isHard = ($diff === 'hard');
    $scored = [];

    foreach ($moves as $m) {
        $bIdx = $m['board_index'];
        $cIdx = $m['cell_index'];
        $score = 0.0;

        $mini = $state['boards'][$bIdx];
        $nextMini = $mini;
        $nextMini[$cIdx] = $botSymbol;

        $nextMiniWins = $state['mini_wins'];
        $wonThisMini = false;
        $miniWinRes = checkUltimateWinner($nextMini);
        if ($miniWinRes !== null && $miniWinRes['symbol'] === $botSymbol) {
            $wonThisMini = true;
            $nextMiniWins[$bIdx] = $botSymbol;
        } elseif (!in_array(null, $nextMini, true)) {
            $nextMiniWins[$bIdx] = 'draw';
        }

        // 1. Immediate macro victory -> take immediately
        $macroWin = checkUltimateWinner($nextMiniWins);
        if ($macroWin !== null && $macroWin['symbol'] === $botSymbol) {
            return $m;
        }

        // 2. Macro board positional importance of bIdx
        $macroBoardWeight = ($bIdx === 4) ? 2.0 : (in_array($bIdx, [0, 2, 6, 8], true) ? 1.4 : 1.0);
        $bIsMacroWinForOpp = tttuWouldCompleteLine($state['mini_wins'], $bIdx, $oppSymbol);
        $bIsMacroWinForBot = tttuWouldCompleteLine($state['mini_wins'], $bIdx, $botSymbol);

        // 3. Winning this mini-board
        if ($wonThisMini) {
            $score += 1200.0 * $macroBoardWeight;
            if ($bIsMacroWinForOpp) {
                $score += $isHard ? 4500.0 : 2500.0;
            }
            if ($bIsMacroWinForBot) {
                $score += 1800.0;
            }
            $score += tttuCountTwoInRow($nextMiniWins, $botSymbol) * ($isHard ? 900.0 : 450.0);
        }

        // 4. Blocking opponent's immediate win inside this mini-board
        if (tttuWouldCompleteLine($mini, $cIdx, $oppSymbol)) {
            $score += 950.0 * $macroBoardWeight;
            if ($bIsMacroWinForOpp) {
                $score += $isHard ? 6000.0 : 3000.0;
            }
        }

        // 5. Creating two-in-a-row threats inside this mini-board
        $beforeTwo = tttuCountTwoInRow($mini, $botSymbol);
        $afterTwo = tttuCountTwoInRow($nextMini, $botSymbol);
        if ($afterTwo > $beforeTwo) {
            $score += ($afterTwo - $beforeTwo) * 190.0 * $macroBoardWeight;
        }

        // 6. Local cell value (center > corners > edges)
        if ($cIdx === 4) {
            $score += 110.0;
        } elseif (in_array($cIdx, [0, 2, 6, 8], true)) {
            $score += 55.0;
        } else {
            $score += 15.0;
        }

        // 7. CRITICAL Ultimate TTT tactic: evaluate where we send the opponent!
        $targetBoard = $cIdx;
        if (($nextMiniWins[$targetBoard] ?? null) !== null) {
            // Sending opponent to an already-decided board gives them FREE CHOICE (-1)!
            $score -= $isHard ? 1800.0 : 900.0;

            // Check how dangerous free choice is right now
            for ($ob = 0; $ob < 9; $ob++) {
                if (($nextMiniWins[$ob] ?? null) !== null) {
                    continue;
                }
                $oppBoard = ($ob === $bIdx) ? $nextMini : $state['boards'][$ob];
                if (tttuMiniHasImmediateWin($oppBoard, $oppSymbol)) {
                    $score -= $isHard ? 2200.0 : 1000.0;
                    if (tttuWouldCompleteLine($nextMiniWins, $ob, $oppSymbol)) {
                        $score -= 35000.0; // Handing opponent a macro win!
                    }
                }
            }
        } else {
            // Opponent is forced into $targetBoard
            $targetGrid = ($targetBoard === $bIdx) ? $nextMini : $state['boards'][$targetBoard];
            if (tttuMiniHasImmediateWin($targetGrid, $oppSymbol)) {
                $score -= $isHard ? 1900.0 : 1000.0;
                if (tttuWouldCompleteLine($nextMiniWins, $targetBoard, $oppSymbol)) {
                    $score -= 35000.0; // Never send opponent to their macro winning board!
                }
            } else {
                // Slight bonus for sending opponent to a board where they have no threats or where we lead
                $oppTwos = tttuCountTwoInRow($targetGrid, $oppSymbol);
                if ($oppTwos === 0) {
                    $score += $isHard ? 110.0 : 50.0;
                }
            }
        }

        // Small jitter for variety (very tight on hard, softer on medium)
        $score += $isHard ? (mt_rand(0, 15)) : (mt_rand(0, 240));
        $scored[] = ['move' => $m, 'score' => $score];
    }

    usort($scored, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

    if (!$isHard && count($scored) > 1 && ($scored[0]['score'] - $scored[1]['score']) < 250) {
        return $scored[mt_rand(0, 1)]['move'];
    }

    return $scored[0]['move'];
}

function tttuApplyMove($pdo, array $room, array &$state, array $players, array $symbols, string $actorId, int $boardIdx, int $cellIdx): array
{
    if (($state['phase'] ?? '') !== 'playing') {
        return ['status' => 'error', 'message' => 'Game finished'];
    }
    if ((string) ($state['current_turn'] ?? '') !== $actorId) {
        return ['status' => 'error', 'message' => 'Not your turn'];
    }
    if ($boardIdx < 0 || $boardIdx > 8 || $cellIdx < 0 || $cellIdx > 8) {
        return ['status' => 'error', 'message' => 'Invalid coordinates'];
    }

    // Validate board_index
    if ($state['active_mini_board'] !== null && (int) $state['active_mini_board'] !== -1) {
        if ($boardIdx !== (int) $state['active_mini_board']) {
            return ['status' => 'error', 'message' => 'Wrong board'];
        }
    }

    // Validate if board is already won/drawn
    if (($state['mini_wins'][$boardIdx] ?? null) !== null) {
        return ['status' => 'error', 'message' => 'Board already won'];
    }

    // Validate if cell is empty
    if (($state['boards'][$boardIdx][$cellIdx] ?? null) !== null) {
        return ['status' => 'error', 'message' => 'Occupied'];
    }

    $symbol = $symbols[$actorId] ?? null;
    if (!$symbol) {
        return ['status' => 'error', 'message' => 'Not a player'];
    }

    // Make move
    $state['boards'][$boardIdx][$cellIdx] = $symbol;
    $state['history'][] = ['user_id' => $actorId, 'symbol' => $symbol, 'board_index' => $boardIdx, 'cell_index' => $cellIdx];

    // 1. Check mini-board win or mini-draw
    $win = checkUltimateWinner($state['boards'][$boardIdx]);
    if ($win) {
        $state['mini_wins'][$boardIdx] = $win['symbol'];
        // 2. Check macro-board win
        $macroWin = checkUltimateWinner($state['mini_wins']);
        if ($macroWin) {
            $state['phase'] = 'finished';
            $state['winner'] = $macroWin['symbol'];
            $state['winning_line'] = $macroWin['line'];
        }
    } elseif (!in_array(null, $state['boards'][$boardIdx], true)) {
        $state['mini_wins'][$boardIdx] = 'draw';
    }

    // 2b. Check macro-board draw when all 9 mini-boards are resolved with no macro winner
    if ($state['phase'] !== 'finished' && !in_array(null, $state['mini_wins'], true)) {
        $state['phase'] = 'finished';
        $state['winner'] = 'draw';
        $state['winning_line'] = null;
    }

    // 3. Set next active_mini_board and toggle turn
    if ($state['phase'] !== 'finished') {
        if (($state['mini_wins'][$cellIdx] ?? null) !== null) {
            $state['active_mini_board'] = -1; // Any board if target is won/drawn
        } else {
            $state['active_mini_board'] = $cellIdx;
        }
        $state['current_turn'] = ($actorId === $players[0]) ? ($players[1] ?? $players[0]) : $players[0];
    }

    // 4. Finalize stats when finished
    if ($state['phase'] === 'finished') {
        $results = tttuBuildPlayersData($players, $symbols, $state['winner']);
        if ($pdo) {
            tttuRecordFinalStatsIfNeeded($pdo, $room, $state, $results);
        }
        return ['status' => 'ok', 'game_over' => true, 'players_data' => $results, 'state' => $state];
    }

    return ['status' => 'ok', 'state' => $state];
}

function tttuAdvanceBotStep($pdo, array $room, array $state, array $players): array
{
    $pending = tttuFindPendingBotAction($state, $players);
    if ($pending === null) {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $playerIds = tttuNormalizePlayersOrder($players);
    $symbols = tttuBuildSymbolsMap($playerIds);
    $botId = (string) $pending['bot_user_id'];
    $botSymbol = $symbols[$botId] ?? null;
    if ($botSymbol === null) {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $move = tttuChooseBotMove($state, $botSymbol, $pending['difficulty']);
    if ($move === null) {
        // Safety fallback: if no legal moves exist anywhere, end as draw
        $state['phase'] = 'finished';
        $state['winner'] = 'draw';
        $state['winning_line'] = null;
        $results = tttuBuildPlayersData($playerIds, $symbols, 'draw');
        if ($pdo) {
            tttuRecordFinalStatsIfNeeded($pdo, $room, $state, $results);
        }
        return ['changed' => true, 'acted' => true, 'state' => $state];
    }

    $res = tttuApplyMove($pdo, $room, $state, $playerIds, $symbols, $botId, (int) $move['board_index'], (int) $move['cell_index']);
    if (($res['status'] ?? '') !== 'ok') {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    return ['changed' => true, 'acted' => true, 'state' => $state];
}

function handleGameAction($pdo, $room, $user, $postData)
{
    $state = json_decode($room['game_state'] ?? '', true);
    if (!is_array($state)) {
        $state = getInitialState();
    }
    $type = $postData['type'] ?? $postData['game_action'] ?? '';
    $userId = (string) $user['id'];

    $stmt = $pdo->prepare("SELECT user_id, is_bot FROM room_players WHERE room_id = ? ORDER BY id ASC");
    $stmt->execute([$room['id']]);
    $playersData = $stmt->fetchAll();
    $players = array_map(static function ($p) {
        return strval($p['user_id']);
    }, $playersData);

    if (empty($players)) {
        return ['status' => 'error', 'message' => 'No players'];
    }

    $symbols = tttuBuildSymbolsMap($players);

    if ($type === 'start_game' || $type === 'restart_game') {
        if (empty($room['is_host'])) {
            return ['status' => 'error', 'message' => 'Only host'];
        }
        $state = getInitialState();
        $state['current_turn'] = $players[0];
        $state['phase'] = 'playing';
        $state['started_at'] = time();
        return ['status' => 'ok', 'state' => $state];
    }

    if ($type === 'make_move') {
        $boardIdx = (int) ($postData['board_index'] ?? -1);
        $cellIdx = (int) ($postData['cell_index'] ?? -1);
        return tttuApplyMove($pdo, $room, $state, $players, $symbols, $userId, $boardIdx, $cellIdx);
    }

    return ['status' => 'ok', 'state' => $state];
}

function tttuBuildPlayersData($players, $symbols, $winner)
{
    $results = [];
    foreach ($players as $pid) {
        $results[] = [
            'user_id' => $pid,
            'rank' => ($winner === ($symbols[$pid] ?? null)) ? 1 : 2,
            'score' => ($winner === 'draw') ? 1 : 0
        ];
    }
    return $results;
}

function tttuRecordFinalStatsIfNeeded($pdo, $room, &$state, $playersData)
{
    if (!empty($state['stats_recorded']) || empty($playersData)) {
        return;
    }

    require_once __DIR__ . '/../actions/stats.php';

    $startedAt = (int) ($state['started_at'] ?? 0);
    $duration = $startedAt > 0 ? max(0, time() - $startedAt) : 0;
    recordGameStats($pdo, $room, $playersData, $duration);
    $state['stats_recorded'] = true;
}

function checkUltimateWinner($board)
{
    $lines = [[0, 1, 2], [3, 4, 5], [6, 7, 8], [0, 3, 6], [1, 4, 7], [2, 5, 8], [0, 4, 8], [2, 4, 6]];
    foreach ($lines as $line) {
        $a = $line[0];
        $b = $line[1];
        $c = $line[2];
        if (!empty($board[$a]) && $board[$a] !== 'draw' && $board[$a] === $board[$b] && $board[$a] === $board[$c]) {
            return ['symbol' => $board[$a], 'line' => $line];
        }
    }
    return null;
}
