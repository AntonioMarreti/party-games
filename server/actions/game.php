<?php

require_once __DIR__ . '/../lib/room_invite_cards.php';
require_once __DIR__ . '/../lib/bot_runtime.php';

function failGameLifecycle($message, $data = [], $pdo = null)
{
    if ($pdo && method_exists($pdo, 'inTransaction') && $pdo->inTransaction()) {
        try {
            $pdo->rollBack();
        } catch (Throwable $e) {
            // ignore
        }
    }
    logRoomLifecycle('game_guard_rejected', $data, $message);
    sendError($message);
}

function getMinPlayersForGame(string $gameName): int
{
    $minPlayers = [
        'bunker' => 4,
        'brainbattle' => 1,
        'partybattle' => 3,
        'tictactoe_ultimate' => 2,
        'blokus' => 2,
        'wordclash' => 1,
        'wordclash_party' => 2,
        'tictactoe' => 2,
        'spyfall' => 3,
        'minesweeper_br' => 1,
        'backgammon_game' => 2,
        'durak' => 2,
    ];

    return $minPlayers[$gameName] ?? 2;
}

function getPlayerNoun(int $count): string
{
    $mod100 = $count % 100;
    if ($mod100 >= 11 && $mod100 <= 14) {
        return 'игроков';
    }

    $mod10 = $count % 10;
    if ($mod10 === 1) {
        return 'игрок';
    }
    if ($mod10 >= 2 && $mod10 <= 4) {
        return 'игрока';
    }

    return 'игроков';
}

function action_start_game($pdo, $user, $data)
{
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT r.*, rp.is_host
            FROM room_players rp
            JOIN rooms r ON r.id = rp.room_id
            WHERE rp.user_id = ?
            ORDER BY rp.id DESC
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([$user['id']]);
        $room = $stmt->fetch();

        if (!$room) {
            failGameLifecycle('No room', ['actor_user_id' => (int) $user['id'], 'requested_action' => 'start_game'], $pdo);
        }
        if (!$room['is_host']) {
            failGameLifecycle('Not host', ['actor_user_id' => (int) $user['id'], 'room_id' => (int) $room['id'], 'room_code' => $room['room_code'] ?? null, 'requested_action' => 'start_game'], $pdo);
        }

        $gameName = preg_replace('/[^a-z0-9_]/', '', $data['game_name'] ?? '');
        if ($gameName === '') {
            failGameLifecycle('Game is required', ['actor_user_id' => (int) $user['id'], 'room_id' => (int) $room['id'], 'room_code' => $room['room_code'] ?? null, 'requested_action' => 'start_game'], $pdo);
        }

        if (!isRoomWaitingState($room)) {
            if (isRoomPlayingState($room) && ($room['game_type'] ?? '') === $gameName) {
                $pdo->commit();
                logRoomLifecycle('game_start_noop', [
                    'room_id' => (int) $room['id'],
                    'room_code' => $room['room_code'] ?? null,
                    'actor_user_id' => (int) $user['id'],
                    'host_user_id' => (int) $room['host_user_id'],
                    'game_type' => $room['game_type'] ?? null,
                    'status' => $room['status'] ?? null,
                ], 'Game start noop');
                echo json_encode(['status' => 'ok']);
                return;
            }

            failGameLifecycle('Game already started', ['actor_user_id' => (int) $user['id'], 'room_id' => (int) $room['id'], 'room_code' => $room['room_code'] ?? null, 'requested_action' => 'start_game', 'status' => $room['status'] ?? null, 'game_type' => $room['game_type'] ?? null], $pdo);
        }

        $trimmedBots = moodonTrimBotsForGame($pdo, (int) $room['id'], $gameName);
        $counts = getRoomPlayerCounts($pdo, $room['id']);
        $minPlayers = getMinPlayersForGame($gameName);
        if ($counts['total_players'] < $minPlayers) {
            failGameLifecycle("Для этой игры нужно минимум {$minPlayers} " . getPlayerNoun($minPlayers), [
                'actor_user_id' => (int) $user['id'],
                'room_id' => (int) $room['id'],
                'room_code' => $room['room_code'] ?? null,
                'requested_action' => 'start_game',
                'game_type' => $gameName,
                'min_players' => $minPlayers,
                'players_total' => $counts['total_players'],
                'humans_total' => $counts['human_players'],
            ], $pdo);
        }
        if ($gameName === 'durak') {
            $humanPlayers = (int) ($counts['human_players'] ?? 0);
            $totalPlayers = (int) ($counts['total_players'] ?? 0);
            if ($humanPlayers < 1 || $totalPlayers < 2 || $totalPlayers > 5) {
                failGameLifecycle('Для Дурака нужно 2–5 участников и хотя бы один живой игрок', [
                    'actor_user_id' => (int) $user['id'],
                    'room_id' => (int) $room['id'],
                    'room_code' => $room['room_code'] ?? null,
                    'requested_action' => 'start_game',
                    'game_type' => $gameName,
                    'players_total' => $totalPlayers,
                    'humans_total' => $humanPlayers,
                ], $pdo);
            }
        }

        $gameFile = __DIR__ . "/../games/$gameName.php";

        if (file_exists($gameFile)) {
            require_once $gameFile;
            if (function_exists('getInitialState')) {
                if ($gameName === 'durak' && function_exists('durakCreateInitialState')) {
                    try {
                        $initialState = durakCreateInitialState($pdo, $room, $data);
                    } catch (InvalidArgumentException $error) {
                        failGameLifecycle($error->getMessage(), [
                            'actor_user_id' => (int) $user['id'],
                            'room_id' => (int) $room['id'],
                            'room_code' => $room['room_code'] ?? null,
                            'requested_action' => 'start_game',
                            'game_type' => $gameName,
                        ], $pdo);
                    }
                } else {
                    $initialState = getInitialState();
                }

                $roomPlayers = botRuntimeSupportsGame($gameName)
                    ? botRuntimeFetchRoomPlayers($pdo, (int) $room['id'])
                    : [];

                if (($gameName === 'tictactoe' || $gameName === 'tictactoe_ultimate')
                    && ($initialState['phase'] ?? '') === 'lobby'
                    && !empty($roomPlayers)
                ) {
                    $initialState['phase'] = 'playing';
                    $initialState['current_turn'] = (string) ($roomPlayers[0]['user_id'] ?? $roomPlayers[0]['id'] ?? '');
                    $initialState['started_at'] = time();
                }

                $botNextDueMs = 0;
                if (botRuntimeSupportsGame($gameName) && is_array($initialState)) {
                    $botNextDueMs = botRuntimeScheduleOnState($gameName, $initialState, $roomPlayers);
                }
                if ($gameName === 'partybattle' && function_exists('pb_extractPersistedRecentCards')) {
                    $persistedRecentCards = pb_extractPersistedRecentCards($room['game_state'] ?? null);
                    if (!empty($persistedRecentCards)) {
                        $initialState['recent_cards'] = $persistedRecentCards;
                    }
                }
                $pdo->prepare("UPDATE rooms SET game_type = ?, status = 'playing', game_state = ? WHERE id = ?")
                    ->execute([$gameName, json_encode($initialState, JSON_UNESCAPED_UNICODE), $room['id']]);

                $pdo->commit();

                logRoomLifecycle('game_started', [
                    'room_id' => (int) $room['id'],
                    'room_code' => $room['room_code'] ?? null,
                    'actor_user_id' => (int) $user['id'],
                    'host_user_id' => (int) $room['host_user_id'],
                    'game_type' => $gameName,
                    'players_total' => $counts['total_players'],
                    'humans_total' => $counts['human_players'],
                    'trimmed_bots' => $trimmedBots,
                    'previous_status' => $room['status'] ?? null,
                    'new_status' => 'playing',
                ], 'Game started');
                syncRoomInviteCardsDeferred($pdo, (int) $room['id']);

                echo json_encode([
                    'status' => 'ok',
                    ...($trimmedBots > 0 ? ['trimmed_bots' => $trimmedBots] : []),
                    ...($botNextDueMs > 0 ? ['bot_next_due_ms' => $botNextDueMs] : []),
                ]);
            } else {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                TelegramLogger::log("Start Game Error: getInitialState not found", ['game' => $gameName]);
                echo json_encode(['status' => 'error', 'message' => 'Game state error']);
            }
        } else {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            TelegramLogger::log("Start Game Error: File not found", ['file' => $gameFile]);
            sendError('Game file not found');
        }
    } catch (Throwable $e) {
        if (method_exists($pdo, 'inTransaction') && $pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (Throwable $ignored) {}
        }
        throw $e;
    }
}

function action_stop_game($pdo, $user, $data)
{
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT r.*, rp.is_host
            FROM room_players rp
            JOIN rooms r ON r.id = rp.room_id
            WHERE rp.user_id = ?
            ORDER BY rp.id DESC
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([$user['id']]);
        $room = $stmt->fetch();

        if (!$room) {
            failGameLifecycle('No room', ['actor_user_id' => (int) $user['id'], 'requested_action' => 'stop_game'], $pdo);
        }
        if (!$room['is_host']) {
            failGameLifecycle('Not host', ['actor_user_id' => (int) $user['id'], 'room_id' => (int) $room['id'], 'room_code' => $room['room_code'] ?? null, 'requested_action' => 'stop_game'], $pdo);
        }
        if (!isRoomPlayingState($room)) {
            $pdo->commit();
            logRoomLifecycle('game_stop_noop', [
                'room_id' => (int) $room['id'],
                'room_code' => $room['room_code'] ?? null,
                'actor_user_id' => (int) $user['id'],
                'game_type' => $room['game_type'] ?? null,
                'status' => $room['status'] ?? null,
            ], 'Game stop noop');
            echo json_encode(['status' => 'ok']);
            return;
        }
        $persistedState = null;
        if (($room['game_type'] ?? '') === 'partybattle') {
            $gameFile = __DIR__ . "/../games/partybattle.php";
            if (file_exists($gameFile)) {
                require_once $gameFile;
                if (function_exists('pb_buildPersistentLobbyState')) {
                    $decodedState = json_decode($room['game_state'] ?? '', true);
                    $persistedState = json_encode(pb_buildPersistentLobbyState(is_array($decodedState) ? $decodedState : []));
                }
            }
        }
        $pdo->prepare("UPDATE rooms SET game_type = 'lobby', status = 'waiting', game_state = ? WHERE id = ?")->execute([$persistedState, $room['id']]);

        $pdo->commit();

        logRoomLifecycle('game_stopped', [
            'room_id' => (int) $room['id'],
            'room_code' => $room['room_code'] ?? null,
            'actor_user_id' => (int) $user['id'],
            'host_user_id' => (int) $room['host_user_id'],
            'game_type' => $room['game_type'] ?? null,
            'previous_status' => $room['status'] ?? null,
            'new_status' => 'waiting',
        ], 'Game stopped');

        echo json_encode(['status' => 'ok']);
    } catch (Throwable $e) {
        if (method_exists($pdo, 'inTransaction') && $pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (Throwable $ignored) {}
        }
        throw $e;
    }
}

function action_finish_game_session($pdo, $user, $data)
{
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT r.*, rp.is_host
            FROM room_players rp
            JOIN rooms r ON r.id = rp.room_id
            WHERE rp.user_id = ?
            ORDER BY rp.id DESC
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([$user['id']]);
        $room = $stmt->fetch();

        if (!$room) {
            failGameLifecycle('No room', ['actor_user_id' => (int) $user['id'], 'requested_action' => 'finish_game_session'], $pdo);
        }
        if (!$room['is_host']) {
            failGameLifecycle('Not host', ['actor_user_id' => (int) $user['id'], 'room_id' => (int) $room['id'], 'room_code' => $room['room_code'] ?? null, 'requested_action' => 'finish_game_session'], $pdo);
        }
        if (!isRoomPlayingState($room)) {
            $pdo->commit();
            logRoomLifecycle('game_finish_noop', [
                'room_id' => (int) $room['id'],
                'room_code' => $room['room_code'] ?? null,
                'actor_user_id' => (int) $user['id'],
                'game_type' => $room['game_type'] ?? null,
                'status' => $room['status'] ?? null,
            ], 'Game finish noop');
            echo json_encode(['status' => 'ok']);
            return;
        }

        $persistedState = null;
        if (($room['game_type'] ?? '') === 'partybattle') {
            $gameFile = __DIR__ . "/../games/partybattle.php";
            if (file_exists($gameFile)) {
                require_once $gameFile;
                if (function_exists('pb_buildPersistentLobbyState')) {
                    $decodedState = json_decode($room['game_state'] ?? '', true);
                    $persistedState = json_encode(pb_buildPersistentLobbyState(is_array($decodedState) ? $decodedState : []));
                }
            }
        }

        $pdo->prepare("UPDATE rooms SET game_type = 'lobby', status = 'waiting', game_state = ? WHERE id = ?")
            ->execute([$persistedState, $room['id']]);

        $pdo->commit();

        logRoomLifecycle('game_finished_session', [
            'room_id' => (int) $room['id'],
            'room_code' => $room['room_code'] ?? null,
            'actor_user_id' => (int) $user['id'],
            'host_user_id' => (int) $room['host_user_id'],
            'game_type' => $room['game_type'] ?? null,
            'previous_status' => $room['status'] ?? null,
            'new_status' => 'waiting',
        ], 'Game session finished');

        echo json_encode(['status' => 'ok']);
    } catch (Throwable $e) {
        if (method_exists($pdo, 'inTransaction') && $pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (Throwable $ignored) {}
        }
        throw $e;
    }
}

function sanitizeGameActionLogData($data)
{
    if (class_exists('TelegramLogger') && method_exists('TelegramLogger', 'sanitizeSensitiveData')) {
        return TelegramLogger::sanitizeSensitiveData($data);
    }
    if (!is_array($data)) {
        return $data;
    }
    $sensitive = ['token', 'password', 'initdata', 'init_data', 'secret', 'authorization'];
    $clean = [];
    foreach ($data as $key => $value) {
        if (in_array(strtolower((string) $key), $sensitive, true)) {
            continue;
        }
        $clean[$key] = is_array($value) ? sanitizeGameActionLogData($value) : $value;
    }
    return $clean;
}

function mapExpectedGameRuleExceptionMessage(Throwable $e): ?string
{
    $raw = trim((string) $e->getMessage());
    $map = [
        'not your turn' => 'Сейчас ход соперника',
        'only host can start' => 'Начать игру может только хост',
        'only host' => 'Действие доступно только хосту',
        'only host can change difficulty' => 'Менять сложность может только хост',
        'you are not a player' => 'Вы не участвуете в этой партии',
        'not a player' => 'Вы не участвуете в этой партии',
        'invalid move' => 'Недопустимый ход',
        'illegal move' => 'Недопустимый ход',
        'invalid piece shape' => 'Некорректная форма фигуры',
        'piece already used' => 'Эта фигура уже использована',
        'out of bounds' => 'Фигура выходит за пределы доски',
        'cell occupied' => 'Клетка уже занята',
        'cannot touch side of same color' => 'Фигуры одного цвета не могут касаться сторонами',
        'must touch corner of same color' => 'Фигура должна касаться углом вашей фигуры',
        'must start in corner' => 'Первый ход должен занять стартовый угол',
        'must cover starting point' => 'Первый ход должен покрыть стартовую клетку',
        'game is not in playing state' => 'Партия сейчас не активна',
        'game finished' => 'Партия уже завершена',
        'no dice rolled for this turn' => 'Сначала бросьте кости',
        'roll state changed' => 'Состояние хода обновилось, повторите действие',
        'invalid turn steps' => 'Некорректная последовательность ходов',
        'invalid step payload' => 'Некорректные данные хода',
        'invalid move payload' => 'Некорректные данные хода',
        'extra steps after win' => 'Партия уже выиграна',
        'turn is not complete' => 'Сначала завершите ход',
        'unknown action' => 'Неизвестное игровое действие',
    ];

    $lower = strtolower($raw);
    if (isset($map[$lower])) {
        return $map[$lower];
    }
    if ($e instanceof InvalidArgumentException && $raw !== '') {
        return $raw;
    }

    return null;
}

function action_game_action($pdo, $user, $data)
{
    $gameName = null;

    try {
        $pdo->beginTransaction();

        // BrainBattle and other JSON-state games mutate rooms.game_state in handlers.
        // Lock the room row before reading state so concurrent game_action requests
        // serialize and cannot overwrite each other's fresh JSON state.
        $stmt = $pdo->prepare("
            SELECT r.*, rp.is_host
            FROM room_players rp
            JOIN rooms r ON r.id = rp.room_id
            WHERE rp.user_id = ?
            ORDER BY rp.id DESC
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([$user['id']]);
        $room = $stmt->fetch();

        if (!$room) {
            $pdo->rollBack();
            sendError('No room');
        }

        if (!isRoomPlayingState($room)) {
            $pdo->rollBack();
            echo json_encode(['status' => 'error', 'message' => 'Игра не запущена']);
            return;
        }

        $gameName = $room['game_type'];
        $gameFile = __DIR__ . "/../games/$gameName.php";

        if (!file_exists($gameFile)) {
            $pdo->rollBack();
            sendError('Game file not found');
        }

        require_once $gameFile;
        if (!function_exists('handleGameAction')) {
            TelegramLogger::log("API Error: handleGameAction not found after require", ['gameFile' => $gameFile]);
            throw new Exception('Game action handler missing');
        }

        if ($gameName === 'durak') {
            $durakAction = $data['game_action'] ?? $data['type'] ?? '';
            if (!in_array($durakAction, ['start_match', 'attack_card', 'defend_card', 'pass_throw_in', 'take_cards', 'transfer_card', 'request_rematch', 'start_rematch', 'decline_rematch'], true)) {
                $pdo->rollBack();
                echo json_encode(['status' => 'error', 'message' => 'Unknown Durak action']);
                return;
            }
        }

        $result = handleGameAction($pdo, $room, $user, $data);
        if (($result['status'] ?? 'ok') === 'error') {
            $pdo->rollBack();
            echo json_encode($result);
            return;
        }

        $botNextDueMs = 0;
        if (botRuntimeSupportsGame($gameName)) {
            $roomPlayers = botRuntimeFetchRoomPlayers($pdo, (int) $room['id']);
            if (isset($result['state']) && is_array($result['state'])) {
                $botNextDueMs = botRuntimeScheduleOnState($gameName, $result['state'], $roomPlayers);
            } else {
                // Handlers like tictactoe/tictactoe_ultimate/blokus write state via updateGameState() directly
                $curStateStmt = $pdo->prepare("SELECT status, game_type, game_state FROM rooms WHERE id = ?");
                $curStateStmt->execute([$room['id']]);
                $curRow = $curStateStmt->fetch(PDO::FETCH_ASSOC);
                if ($curRow && ($curRow['status'] ?? '') === 'playing' && ($curRow['game_type'] ?? '') === $gameName && !empty($curRow['game_state'])) {
                    $decodedAfter = json_decode((string) $curRow['game_state'], true);
                    if (is_array($decodedAfter)) {
                        $beforeReady = botRuntimeReadReadyAtMs($gameName, $decodedAfter);
                        $botNextDueMs = botRuntimeScheduleOnState($gameName, $decodedAfter, $roomPlayers);
                        $afterReady = botRuntimeReadReadyAtMs($gameName, $decodedAfter);
                        if ($beforeReady !== $afterReady) {
                            $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")
                                ->execute([json_encode($decodedAfter, JSON_UNESCAPED_UNICODE), $room['id']]);
                        }
                    }
                }
            }
        }

        // Persist the state if the game handler returned it
        if (isset($result['state'])) {
            if ($gameName === 'durak' && ($result['state']['phase'] ?? '') === 'finished' && empty($result['state']['stats_recorded'])) {
                require_once __DIR__ . '/stats.php';
                $playersData = durakBuildResultPlayersData($result['state']);
                $startedAt = (int) ($result['state']['started_at'] ?? 0);
                $duration = $startedAt > 0 ? max(0, time() - $startedAt) : 0;
                recordGameStats($pdo, $room, $playersData, $duration);
                $result['state']['stats_recorded'] = true;
            }

            $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")
                ->execute([json_encode($result['state'], JSON_UNESCAPED_UNICODE), $room['id']]);
        }

        $pdo->commit();
        $response = $result ?? ['status' => 'ok'];
        if ($botNextDueMs > 0) {
            $response['bot_next_due_ms'] = $botNextDueMs;
        }
        if ($gameName === 'durak' && isset($response['state']) && function_exists('durakBuildPlayerProjection')) {
            $response['state'] = durakBuildPlayerProjection($response['state'], $user['id']);
        }
        if ($gameName === 'minesweeper_br' && isset($response['state']) && function_exists('minesweeperBuildPlayerProjection')) {
            $response['state'] = minesweeperBuildPlayerProjection($response['state'], $user['id']);
        }
        if ($gameName === 'bunker' && isset($response['state']) && function_exists('bunkerBuildPlayerProjection')) {
            $response['state'] = bunkerBuildPlayerProjection($response['state'], $user['id']);
        }
        if ($gameName === 'brainbattle' && isset($response['state']) && function_exists('bbBuildPlayerProjection')) {
            // No roster here: stay conservative and hide the answer until the next poll.
            $response['state'] = bbBuildPlayerProjection($response['state'], $user['id']);
        }
        if ($gameName === 'partybattle' && isset($response['state']) && function_exists('pbBuildPlayerProjection')) {
            $response['state'] = pbBuildPlayerProjection($response['state'], $user['id']);
        }
        echo json_encode($response);
    } catch (Throwable $e) {
        if (method_exists($pdo, 'inTransaction') && $pdo->inTransaction())
            $pdo->rollBack();
        $ruleMessage = mapExpectedGameRuleExceptionMessage($e);
        if ($ruleMessage !== null) {
            echo json_encode(['status' => 'error', 'message' => $ruleMessage], JSON_UNESCAPED_UNICODE);
            return;
        }
        $safeData = sanitizeGameActionLogData($data);
        TelegramLogger::log("Game Action Error", ['error' => $e->getMessage(), 'game' => $gameName, 'data' => $safeData]);
        echo json_encode(['status' => 'error', 'message' => 'Server Error']);
    }
}

function action_send_reaction($pdo, $user, $data)
{
    global $room; // Potentially needed if used inside game context, but here we get room explicitly.
    $room = getRoom($user['id']);
    if (!$room)
        sendError('No room');

    $type = preg_replace('/[^a-z0-9_]/i', '', (string) ($data['type'] ?? 'emoji')) ?: 'emoji';
    $payloadData = $data['payload'] ?? '[]';

    // If payload is a string (which it is from FormData), decode it first to avoid double encoding
    if (is_string($payloadData)) {
        $decoded = json_decode($payloadData, true);
        if ($decoded !== null) {
            $payloadData = $decoded;
        }
    }

    try {
        // Lightweight rate-limit for waiting-room emoji reactions
        if (($room['status'] ?? '') === 'waiting' && $type === 'emoji') {
            $rlStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM room_events
                WHERE room_id = ?
                  AND user_id = ?
                  AND type = 'emoji'
                  AND created_at > (NOW() - INTERVAL 2 SECOND)
            ");
            $rlStmt->execute([$room['id'], $user['id']]);
            if ((int) $rlStmt->fetchColumn() >= 3) {
                echo json_encode(['status' => 'ok', 'throttled' => true]);
                return;
            }
        }

        $encodedPayload = json_encode($payloadData, JSON_UNESCAPED_UNICODE);
        if (!is_string($encodedPayload) || strlen($encodedPayload) > 1024) {
            sendError('Invalid reaction payload');
        }

        $pdo->prepare("INSERT INTO room_events (room_id, user_id, type, payload) VALUES (?, ?, ?, ?)")
            ->execute([$room['id'], $user['id'], $type, $encodedPayload]);
        echo json_encode(['status' => 'ok']);
    } catch (Exception $e) {
        TelegramLogger::log("Reaction Error", ['error' => $e->getMessage()]);
        echo json_encode(['status' => 'error']);
    }
}
