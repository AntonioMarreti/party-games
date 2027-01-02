<?php
// server/games/tictactoe.php

function getInitialState()
{
    return [
        'phase' => 'lobby', // lobby, playing, finished
        'board' => array_fill(0, 9, null),
        'current_turn' => null, // Will be set to the first player who joins or starts
        'winner' => null, // 'X', 'O', or 'draw'
        'winning_line' => null, // [a, b, c]
        'history' => [],
        'scores' => [], // {userId: score}
        'started_at' => null,
        'stats_recorded' => false
    ];
}

function tttNormalizePlayersOrder(array $players): array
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

function tttBuildSymbolsMap(array $playerIds): array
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

function tttFindPendingBotAction(array $state, array $players): ?array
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
                'delay_ms' => 1000,
            ];
        }
    }

    return null;
}

function tttFindWinningMove(array $board, string $symbol): int
{
    $lines = [
        [0, 1, 2], [3, 4, 5], [6, 7, 8],
        [0, 3, 6], [1, 4, 7], [2, 5, 8],
        [0, 4, 8], [2, 4, 6],
    ];
    foreach ($lines as $line) {
        $symCount = 0;
        $emptyIdx = -1;
        foreach ($line as $idx) {
            if (($board[$idx] ?? null) === $symbol) {
                $symCount++;
            } elseif (($board[$idx] ?? null) === null) {
                $emptyIdx = $idx;
            }
        }
        if ($symCount === 2 && $emptyIdx !== -1) {
            return $emptyIdx;
        }
    }
    return -1;
}

function tttMinimax(array &$board, int $depth, bool $isMaximizing, string $botSymbol, string $oppSymbol): int
{
    $win = checkWinner($board);
    if ($win !== null) {
        return $win['symbol'] === $botSymbol ? (10 - $depth) : ($depth - 10);
    }
    if (!in_array(null, $board, true)) {
        return 0;
    }

    if ($isMaximizing) {
        $best = -1000;
        for ($i = 0; $i < 9; $i++) {
            if ($board[$i] === null) {
                $board[$i] = $botSymbol;
                $score = tttMinimax($board, $depth + 1, false, $botSymbol, $oppSymbol);
                $board[$i] = null;
                if ($score > $best) {
                    $best = $score;
                }
            }
        }
        return $best;
    }

    $best = 1000;
    for ($i = 0; $i < 9; $i++) {
        if ($board[$i] === null) {
            $board[$i] = $oppSymbol;
            $score = tttMinimax($board, $depth + 1, true, $botSymbol, $oppSymbol);
            $board[$i] = null;
            if ($score < $best) {
                $best = $score;
            }
        }
    }
    return $best;
}

function tttChooseBotMove(array $board, string $botSymbol, string $difficulty = 'medium'): int
{
    $available = [];
    for ($i = 0; $i < 9; $i++) {
        if (($board[$i] ?? null) === null) {
            $available[] = $i;
        }
    }
    if (empty($available)) {
        return -1;
    }

    $oppSymbol = $botSymbol === 'X' ? 'O' : 'X';
    $diff = strtolower($difficulty);

    if ($diff === 'easy') {
        // Mostly random, occasionally spots a 1-move win or block (30%)
        if (mt_rand(1, 100) <= 30) {
            $winMove = tttFindWinningMove($board, $botSymbol);
            if ($winMove !== -1) {
                return $winMove;
            }
            $blockMove = tttFindWinningMove($board, $oppSymbol);
            if ($blockMove !== -1) {
                return $blockMove;
            }
        }
        return $available[array_rand($available)];
    }

    if ($diff === 'medium') {
        // 1. Win in 1
        $winMove = tttFindWinningMove($board, $botSymbol);
        if ($winMove !== -1) {
            return $winMove;
        }
        // 2. Block opponent win in 1
        $blockMove = tttFindWinningMove($board, $oppSymbol);
        if ($blockMove !== -1) {
            return $blockMove;
        }
        // 3. Prefer center (70%) or corners
        if (($board[4] ?? null) === null && mt_rand(1, 100) <= 70) {
            return 4;
        }
        $corners = array_values(array_filter([0, 2, 6, 8], static fn(int $c): bool => ($board[$c] ?? null) === null));
        if (!empty($corners)) {
            return $corners[array_rand($corners)];
        }
        return $available[array_rand($available)];
    }

    // HARD: Optimal minimax (with fast opening shortcut on empty board)
    if (count($available) === 9) {
        $openings = [0, 2, 4, 6, 8];
        return $openings[array_rand($openings)];
    }

    $bestScore = -1000;
    $bestMoves = [];
    $copy = $board;
    foreach ($available as $idx) {
        $copy[$idx] = $botSymbol;
        $score = tttMinimax($copy, 0, false, $botSymbol, $oppSymbol);
        $copy[$idx] = null;
        if ($score > $bestScore) {
            $bestScore = $score;
            $bestMoves = [$idx];
        } elseif ($score === $bestScore) {
            $bestMoves[] = $idx;
        }
    }

    return $bestMoves[array_rand($bestMoves)];
}

function tttApplyMove($pdo, array $room, array &$state, array $players, array $symbols, string $actorId, int $index): array
{
    if (count($players) < 2) {
        return ['status' => 'error', 'message' => 'Нужно 2 игрока для продолжения партии'];
    }
    if (($state['phase'] ?? '') !== 'playing') {
        return ['status' => 'error', 'message' => 'Game finished'];
    }
    if ((string) ($state['current_turn'] ?? '') !== $actorId) {
        return ['status' => 'error', 'message' => 'Not your turn'];
    }
    if ($index < 0 || $index > 8 || ($state['board'][$index] ?? null) !== null) {
        return ['status' => 'error', 'message' => 'Invalid move'];
    }

    $symbol = $symbols[$actorId] ?? null;
    if (!$symbol) {
        return ['status' => 'error', 'message' => 'Not a player'];
    }

    $state['board'][$index] = $symbol;
    $state['history'][] = ['user_id' => $actorId, 'symbol' => $symbol, 'index' => $index];

    $win = checkWinner($state['board']);
    if ($win) {
        $state['phase'] = 'finished';
        $state['winner'] = $win['symbol'];
        $state['winning_line'] = $win['line'];
    } elseif (!in_array(null, $state['board'], true)) {
        $state['phase'] = 'finished';
        $state['winner'] = 'draw';
        $state['winning_line'] = null;
    } else {
        $state['current_turn'] = ($actorId === $players[0]) ? $players[1] : $players[0];
    }

    if ($state['phase'] === 'finished') {
        $results = tttBuildPlayersData($players, $symbols, $state['winner']);
        if ($pdo && count($players) >= 2) {
            tttRecordFinalStatsIfNeeded($pdo, $room, $state, $results);
        }
        return ['status' => 'ok', 'game_over' => true, 'players_data' => $results, 'state' => $state];
    }

    return ['status' => 'ok', 'state' => $state];
}

function tttAdvanceBotStep($pdo, array $room, array $state, array $players): array
{
    $pending = tttFindPendingBotAction($state, $players);
    if ($pending === null) {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $playerIds = tttNormalizePlayersOrder($players);
    $symbols = tttBuildSymbolsMap($playerIds);
    $botId = (string) $pending['bot_user_id'];
    $botSymbol = $symbols[$botId] ?? null;
    if ($botSymbol === null) {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $moveIdx = tttChooseBotMove($state['board'] ?? array_fill(0, 9, null), $botSymbol, $pending['difficulty']);
    if ($moveIdx < 0) {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $res = tttApplyMove($pdo, $room, $state, $playerIds, $symbols, $botId, $moveIdx);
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

    // 1. Get Players (Ordered by join date/ID in room_players)
    $stmt = $pdo->prepare("SELECT user_id, is_bot FROM room_players WHERE room_id = ? ORDER BY id ASC");
    $stmt->execute([$room['id']]);
    $playersData = $stmt->fetchAll();
    $players = array_map(static function ($p) {
        return strval($p['user_id']);
    }, $playersData);

    if (empty($players)) {
        return ['status' => 'error', 'message' => 'No players'];
    }

    $symbols = tttBuildSymbolsMap($players);

    // 2. Actions
    if ($type === 'start_game' || $type === 'restart_game') {
        if (empty($room['is_host'])) {
            return ['status' => 'error', 'message' => 'Only host'];
        }
        if (count($players) < 2) {
            return ['status' => 'error', 'message' => 'Нужно 2 игрока для начала партии'];
        }

        $state = getInitialState();
        $state['current_turn'] = $players[0]; // X starts
        $state['phase'] = 'playing';
        $state['started_at'] = time();
        return ['status' => 'ok', 'state' => $state];
    }

    if ($type === 'make_move') {
        $index = (int) ($postData['index'] ?? -1);
        return tttApplyMove($pdo, $room, $state, $players, $symbols, $userId, $index);
    }

    return ['status' => 'ok', 'state' => $state];
}

function tttBuildPlayersData($players, $symbols, $winner)
{
    $results = [];
    foreach ($players as $pid) {
        $sym = $symbols[$pid] ?? null;
        $rank = 2;
        $score = 0;
        if ($winner === 'draw') {
            $rank = 2;
            $score = 1;
        } elseif ($winner === $sym) {
            $rank = 1;
        }
        $results[] = [
            'user_id' => $pid,
            'rank' => $rank,
            'score' => $score
        ];
    }
    return $results;
}

function tttRecordFinalStatsIfNeeded($pdo, $room, &$state, $playersData)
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

function checkWinner($board)
{
    $lines = [
        [0, 1, 2],
        [3, 4, 5],
        [6, 7, 8], // Rows
        [0, 3, 6],
        [1, 4, 7],
        [2, 5, 8], // Cols
        [0, 4, 8],
        [2, 4, 6]             // Diagonals
    ];

    foreach ($lines as $line) {
        $a = $line[0];
        $b = $line[1];
        $c = $line[2];
        if (!empty($board[$a]) && $board[$a] === $board[$b] && $board[$a] === $board[$c]) {
            return ['symbol' => $board[$a], 'line' => $line];
        }
    }
    return null;
}
