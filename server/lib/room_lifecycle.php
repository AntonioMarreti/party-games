<?php

if (!class_exists('RoomJoinPasswordRequiredException')) {
    class RoomJoinPasswordRequiredException extends RuntimeException
    {
    }
}

function getRoomInviteSigningSecret(): string
{
    if (function_exists('moodRealtimeKey')) {
        $wsKey = (string) moodRealtimeKey();
        if ($wsKey !== '') {
            return $wsKey;
        }
    }

    $envWsKey = (string) getenv('MOODON_WS_KEY');
    if (strlen($envWsKey) >= 32) {
        return $envWsKey;
    }

    $parts = [];
    foreach (['BOT_TOKEN', 'IP_SALT', 'DB_PASS', 'DEV_LOGIN_SECRET'] as $constName) {
        if (defined($constName)) {
            $val = (string) constant($constName);
            if ($val !== '') {
                $parts[] = $constName . '=' . $val;
            }
        }
    }

    if (!empty($parts)) {
        return hash('sha256', 'moodon_room_invite_v1|' . implode('|', $parts));
    }

    // Isolated unit-test fallback when server/config.php is not loaded.
    return hash('sha256', 'moodon_room_invite_fallback|' . __DIR__ . '|' . php_uname('n'));
}

function buildRoomInviteToken(array $room): string
{
    $roomId = (int) ($room['id'] ?? 0);
    $roomCode = strtoupper(trim((string) ($room['room_code'] ?? '')));
    if ($roomId <= 0 || !preg_match('/^[A-Z0-9]{6}$/', $roomCode)) {
        return '';
    }

    $passwordHash = (string) ($room['password'] ?? '');
    $payload = 'inv|' . $roomId . '|' . $roomCode . '|' . $passwordHash;
    $sig16 = substr(hash_hmac('sha256', $payload, getRoomInviteSigningSecret()), 0, 16);

    return 'inv_' . $roomCode . '_' . $sig16;
}

function verifyRoomInviteToken(array $room, string $inviteToken): bool
{
    $token = trim($inviteToken);
    if (!preg_match('/^inv_([A-Z0-9]{6})_([a-f0-9]{16})$/', $token, $matches)) {
        return false;
    }

    $roomCode = strtoupper(trim((string) ($room['room_code'] ?? '')));
    if ($roomCode === '' || $matches[1] !== $roomCode) {
        return false;
    }

    $expected = buildRoomInviteToken($room);
    if ($expected === '') {
        return false;
    }

    return hash_equals($expected, $token);
}

function roomLifecycleFail(string $message): void
{
    throw new RuntimeException($message);
}

function isRoomWaitingState($room)
{
    return isset($room['status']) && $room['status'] === 'waiting';
}

function isRoomPlayingState($room)
{
    return isset($room['status']) && $room['status'] === 'playing';
}

function getRoomPlayerCounts($pdo, $roomId)
{
    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_players,
            SUM(CASE WHEN rp.is_bot = 0 THEN 1 ELSE 0 END) AS human_players,
            SUM(
                CASE
                    WHEN rp.is_bot = 0
                     AND COALESCE(rp.last_active, NOW()) > (NOW() - INTERVAL 10 MINUTE)
                    THEN 1
                    ELSE 0
                END
            ) AS active_humans
        FROM room_players rp
        WHERE rp.room_id = ?
    ");
    $stmt->execute([$roomId]);
    $counts = $stmt->fetch() ?: [];

    return [
        'total_players' => (int) ($counts['total_players'] ?? 0),
        'human_players' => (int) ($counts['human_players'] ?? 0),
        'active_humans' => (int) ($counts['active_humans'] ?? 0),
    ];
}

function logRoomLifecycle($action, $data = [], $message = '')
{
    $payload = array_merge([
        'action' => $action,
    ], $data);

    TelegramLogger::logEvent('room', $message !== '' ? $message : $action, $payload);
}

function expireScheduledLiveRoom($pdo, $roomId): void
{
    try {
        $tableStmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $tableStmt->execute(['scheduled_games']);
        if (!$tableStmt->fetchColumn()) {
            return;
        }

        $columnStmt = $pdo->prepare("SHOW COLUMNS FROM scheduled_games LIKE ?");
        $columnStmt->execute(['room_id']);
        if (!$columnStmt->fetch()) {
            return;
        }

        $pdo->prepare("
            UPDATE scheduled_games
            SET status = 'expired'
            WHERE room_id = ?
              AND status = 'live'
        ")->execute([(int) $roomId]);
        $affected = $pdo->query("SELECT ROW_COUNT()")->fetchColumn();
        if ((int) $affected > 0 && class_exists('TelegramLogger')) {
            TelegramLogger::logEvent('scheduled_games', 'Orphaned live scheduled game expired', [
                'action' => 'scheduled_live_orphan_expired',
                'room_id' => (int) $roomId,
                'reason' => 'room_cleanup',
            ]);
        }
    } catch (Throwable $e) {
        if (class_exists('TelegramLogger')) {
            TelegramLogger::logError('scheduled_live_room_cleanup', [
                'room_id' => (int) $roomId,
                'message' => $e->getMessage(),
            ]);
        }
    }
}

function synchronizeGameStateOnPlayerLeave($pdo, $roomId, $userId, &$roomSnapshot, $remainingPlayersCount)
{
    $gameType = $roomSnapshot['game_type'] ?? '';
    if (($roomSnapshot['status'] ?? '') !== 'playing' || empty($roomSnapshot['game_state'])) {
        return;
    }

    $state = json_decode($roomSnapshot['game_state'], true);
    if (!is_array($state)) {
        return;
    }

    if ($gameType === 'minesweeper_br') {
        if (($state['status'] ?? '') !== 'playing') {
            return;
        }

        $turnOrder = $state['turnOrder'] ?? [];
        $activeUid = $turnOrder[$state['currentTurnIndex']] ?? null;

        $newTurnOrder = array_values(array_filter($turnOrder, fn($uid) => (int) $uid !== (int) $userId));
        unset($state['stunned'][$userId]);

        if (empty($newTurnOrder)) {
            return;
        }

        $state['turnOrder'] = $newTurnOrder;
        $totalOrder = count($newTurnOrder);

        if ((int) $activeUid === (int) $userId) {
            $newIdx = ($state['currentTurnIndex'] ?? 0) % $totalOrder;
            $state['currentTurnIndex'] = $newIdx;

            $checked = 0;
            while ($checked < $totalOrder) {
                $candidateUid = $state['turnOrder'][$state['currentTurnIndex']];
                if (($state['stunned'][$candidateUid] ?? 0) > 0) {
                    $state['stunned'][$candidateUid]--;
                    $state['currentTurnIndex'] = ($state['currentTurnIndex'] + 1) % $totalOrder;
                    $checked++;
                } else {
                    break;
                }
            }
        } else {
            $newIdx = array_search($activeUid, $newTurnOrder);
            $state['currentTurnIndex'] = ($newIdx !== false) ? $newIdx : 0;
        }

        $encoded = json_encode($state, JSON_UNESCAPED_UNICODE);
        $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")->execute([$encoded, $roomId]);
        $roomSnapshot['game_state'] = $encoded;

        logRoomLifecycle('minesweeper_roster_adjusted', [
            'room_id' => $roomId,
            'actor_user_id' => $userId,
            'remaining_turn_order' => $newTurnOrder,
            'current_turn_user_id' => $state['turnOrder'][$state['currentTurnIndex']] ?? null,
        ], 'Minesweeper turn order adjusted after participant left');
    } elseif ($gameType === 'spyfall') {
        if (($state['phase'] ?? '') !== 'playing') {
            return;
        }

        $spyId = (int) ($state['spy_id'] ?? 0);
        $isSpy = ($spyId === (int) $userId);

        if ($isSpy || $remainingPlayersCount < 3) {
            $pdo->prepare("UPDATE rooms SET game_type = 'lobby', status = 'waiting', game_state = NULL WHERE id = ?")
                ->execute([$roomId]);
            $roomSnapshot['game_type'] = 'lobby';
            $roomSnapshot['status'] = 'waiting';
            $roomSnapshot['game_state'] = null;

            logRoomLifecycle('spyfall_match_aborted', [
                'room_id' => $roomId,
                'actor_user_id' => $userId,
                'reason' => $isSpy ? 'spy_left' : 'insufficient_players',
                'remaining_players' => $remainingPlayersCount,
            ], 'Spyfall match aborted after participant left');
            return;
        }

        unset($state['roles'][(string) $userId]);
        unset($state['votes'][(string) $userId]);
        $state['votes'] = array_filter($state['votes'] ?? [], fn($tid) => (string) $tid !== (string) $userId);

        $state['round_queue'] = array_values(array_filter(
            $state['round_queue'] ?? [],
            fn($uid) => (string) $uid !== (string) $userId
        ));

        $asker = (string) ($state['active_pair']['asker'] ?? '');
        $answerer = (string) ($state['active_pair']['answerer'] ?? '');
        $uStr = (string) $userId;

        if ($answerer === $uStr || $asker === $uStr) {
            $available = $state['round_queue'];
            if (!empty($available)) {
                if ($answerer === $uStr) {
                    $nextAns = $available[0];
                    if ($nextAns === $asker && count($available) > 1) {
                        $nextAns = $available[1];
                    }
                    $state['active_pair']['answerer'] = (string) $nextAns;
                }
                if ($asker === $uStr) {
                    $nextAsk = $available[0];
                    if ($nextAsk === $answerer && count($available) > 1) {
                        $nextAsk = $available[1];
                    }
                    $state['active_pair']['asker'] = (string) $nextAsk;
                }
            }
        }

        $encoded = json_encode($state, JSON_UNESCAPED_UNICODE);
        $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")->execute([$encoded, $roomId]);
        $roomSnapshot['game_state'] = $encoded;

        logRoomLifecycle('spyfall_roster_adjusted', [
            'room_id' => $roomId,
            'actor_user_id' => $userId,
            'active_pair' => $state['active_pair'] ?? null,
            'remaining_players' => $remainingPlayersCount,
        ], 'Spyfall active pair adjusted after participant left');
    } elseif (in_array($gameType, ['tictactoe', 'tictactoe_ultimate', 'blokus', 'backgammon_game'], true)) {
        $isFinished = ($state['status'] ?? '') === 'finished'
            || ($state['phase'] ?? '') === 'finished'
            || !empty($state['winner'])
            || !empty($state['game_over']);
        if ($isFinished) {
            return;
        }

        $pdo->prepare("UPDATE rooms SET game_type = 'lobby', status = 'waiting', game_state = NULL WHERE id = ?")
            ->execute([$roomId]);
        $roomSnapshot['game_type'] = 'lobby';
        $roomSnapshot['status'] = 'waiting';
        $roomSnapshot['game_state'] = null;

        logRoomLifecycle('fixed_roster_match_aborted', [
            'room_id' => $roomId,
            'game_type' => $gameType,
            'actor_user_id' => $userId,
            'reason' => 'participant_left',
            'remaining_players' => $remainingPlayersCount,
        ], 'Fixed-roster match aborted after participant left');
    } elseif ($gameType === 'bunker') {
        if (($state['phase'] ?? '') === 'outro') {
            return;
        }

        $uStr = (string) $userId;
        unset($state['players_cards'][$uStr]);
        unset($state['votes'][$uStr]);
        unset($state['vote_query_result'][$uStr]);

        $cleanVotes = [];
        foreach (($state['votes'] ?? []) as $voterId => $targetId) {
            if ((string) $voterId === $uStr || (string) $targetId === $uStr) {
                continue;
            }
            $cleanVotes[(string) $voterId] = (string) $targetId;
        }
        $state['votes'] = $cleanVotes;

        $oldQueue = array_values(array_map('strval', $state['turn_queue'] ?? []));
        $oldIdx = array_search($uStr, $oldQueue, true);
        $newQueue = array_values(array_filter($oldQueue, static fn($uid) => $uid !== $uStr));
        $state['turn_queue'] = $newQueue;

        $state['tie_candidates'] = array_values(array_filter(
            array_map('strval', $state['tie_candidates'] ?? []),
            static fn($uid) => $uid !== $uStr
        ));
        $state['tie_revealed_players'] = array_values(array_filter(
            array_map('strval', $state['tie_revealed_players'] ?? []),
            static fn($uid) => $uid !== $uStr
        ));
        $state['tie_revealed_count'] = count($state['tie_revealed_players']);

        $kicked = array_map('strval', $state['kicked_players'] ?? []);
        $aliveFromCards = array_values(array_diff(
            array_map('strval', array_keys($state['players_cards'] ?? [])),
            $kicked
        ));

        if ($remainingPlayersCount < 2 || count($aliveFromCards) < 2) {
            $pdo->prepare("UPDATE rooms SET game_type = 'lobby', status = 'waiting', game_state = NULL WHERE id = ?")
                ->execute([$roomId]);
            $roomSnapshot['game_type'] = 'lobby';
            $roomSnapshot['status'] = 'waiting';
            $roomSnapshot['game_state'] = null;

            logRoomLifecycle('bunker_match_aborted', [
                'room_id' => $roomId,
                'actor_user_id' => $userId,
                'reason' => 'insufficient_players',
                'remaining_players' => $remainingPlayersCount,
            ], 'Bunker match aborted after participant left');
            return;
        }

        if (($state['phase'] ?? '') === 'round' && (string) ($state['current_player_id'] ?? '') === $uStr) {
            if ($oldIdx !== false && isset($newQueue[$oldIdx])) {
                $state['active_player_index'] = $oldIdx;
                $state['current_player_id'] = $newQueue[$oldIdx];
                $state['turn_phase'] = 'reveal';
                $state['timer_start'] = time();
            } else {
                $state['phase'] = 'voting';
                $state['votes'] = [];
                $state['current_player_id'] = null;
                $state['timer_start'] = time();
            }
        } elseif (in_array($state['phase'] ?? '', ['tie_reveal', 'tie_voting'], true) && count($state['tie_candidates']) < 2) {
            $state['phase'] = 'voting';
            $state['votes'] = [];
            $state['tie_candidates'] = [];
            $state['tie_revealed_players'] = [];
            $state['tie_revealed_count'] = 0;
            $state['current_player_id'] = null;
            $state['timer_start'] = time();
        }

        $encoded = json_encode($state, JSON_UNESCAPED_UNICODE);
        $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")->execute([$encoded, $roomId]);
        $roomSnapshot['game_state'] = $encoded;

        logRoomLifecycle('bunker_roster_adjusted', [
            'room_id' => $roomId,
            'actor_user_id' => $userId,
            'phase' => $state['phase'] ?? null,
            'current_player_id' => $state['current_player_id'] ?? null,
            'remaining_players' => $remainingPlayersCount,
        ], 'Bunker state adjusted after participant left');
    } elseif ($gameType === 'wordclash_party') {
        if (($state['phase'] ?? '') === 'game_over' || !empty($state['game_over'])) {
            return;
        }

        $uStr = (string) $userId;
        $players = array_values(array_filter(
            array_map('strval', $state['players'] ?? []),
            static fn($uid) => $uid !== $uStr
        ));
        unset($state['guesses'][$uStr], $state['guessed'][$uStr]);
        $state['players'] = $players;

        if ($remainingPlayersCount < 2 || count($players) < 2) {
            $pdo->prepare("UPDATE rooms SET game_type = 'lobby', status = 'waiting', game_state = NULL WHERE id = ?")
                ->execute([$roomId]);
            $roomSnapshot['game_type'] = 'lobby';
            $roomSnapshot['status'] = 'waiting';
            $roomSnapshot['game_state'] = null;

            logRoomLifecycle('wordclash_party_match_aborted', [
                'room_id' => $roomId,
                'actor_user_id' => $userId,
                'reason' => 'insufficient_players',
                'remaining_players' => $remainingPlayersCount,
            ], 'Wordclash Party match aborted after participant left');
            return;
        }

        if ((string) ($state['leader_id'] ?? '') === $uStr) {
            $state['leader_id'] = $players[0];
            if (in_array($state['phase'] ?? '', ['leader_choose', 'playing'], true)) {
                $state['phase'] = 'leader_choose';
                $state['secret_word'] = '';
                $state['guesses'] = [];
                $state['guessed'] = [];
                $state['round_results'] = [];
                $state['round_started_at'] = null;
            }
        }

        $encoded = json_encode($state, JSON_UNESCAPED_UNICODE);
        $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")->execute([$encoded, $roomId]);
        $roomSnapshot['game_state'] = $encoded;

        logRoomLifecycle('wordclash_party_roster_adjusted', [
            'room_id' => $roomId,
            'actor_user_id' => $userId,
            'leader_id' => $state['leader_id'] ?? null,
            'phase' => $state['phase'] ?? null,
            'remaining_players' => $remainingPlayersCount,
        ], 'Wordclash Party state adjusted after participant left');
    }
}

function clearUserRooms($pdo, $userId, $onlyRoomId = null, array $options = [])
{
    $removedRows = 0;
    $skipMemberLeftLog = !empty($options['skip_member_left_log']);
    $onlyRoomId = $onlyRoomId !== null ? (int) $onlyRoomId : null;
    if ($onlyRoomId !== null) {
        $stmt = $pdo->prepare("
            SELECT rp.room_id, rp.is_host
            FROM room_players rp
            WHERE rp.user_id = ?
              AND rp.room_id = ?
            ORDER BY rp.id ASC
        ");
        $stmt->execute([$userId, $onlyRoomId]);
    } else {
        $stmt = $pdo->prepare("
            SELECT rp.room_id, rp.is_host
            FROM room_players rp
            WHERE rp.user_id = ?
            ORDER BY rp.id ASC
        ");
        $stmt->execute([$userId]);
    }
    $memberships = $stmt->fetchAll();

    foreach ($memberships as $membership) {
        $roomId = (int) ($membership['room_id'] ?? 0);
        $wasHost = (int) ($membership['is_host'] ?? 0) === 1;
        if ($roomId <= 0) {
            continue;
        }
        if ($onlyRoomId !== null && $roomId !== $onlyRoomId) {
            continue;
        }

        $roomSnapshotStmt = $pdo->prepare("SELECT room_code, host_user_id, status, game_type, game_state FROM rooms WHERE id = ? FOR UPDATE");
        $roomSnapshotStmt->execute([$roomId]);
        $roomSnapshot = $roomSnapshotStmt->fetch() ?: ['room_code' => null, 'host_user_id' => null, 'status' => null];

        if (($roomSnapshot['game_type'] ?? '') === 'durak' && ($roomSnapshot['status'] ?? '') === 'playing') {
            $state = json_decode($roomSnapshot['game_state'] ?? '', true);
            if (!is_array($state) || ($state['phase'] ?? '') !== 'finished') {
                $pdo->prepare("UPDATE rooms SET game_type = 'lobby', status = 'waiting', game_state = NULL WHERE id = ?")
                    ->execute([$roomId]);
                $roomSnapshot['game_type'] = 'lobby';
                $roomSnapshot['status'] = 'waiting';
                $roomSnapshot['game_state'] = null;
                logRoomLifecycle('durak_match_aborted', [
                    'room_id' => $roomId,
                    'room_code' => $roomSnapshot['room_code'],
                    'actor_user_id' => $userId,
                    'reason' => 'participant_left',
                ], 'Durak match aborted after participant left');
            }
        }

        $botCountStmt = $pdo->prepare("SELECT COUNT(*) FROM room_players WHERE room_id = ? AND is_bot = 1");
        $botCountStmt->execute([$roomId]);
        $botCount = (int) $botCountStmt->fetchColumn();

        $deleteStmt = $pdo->prepare("DELETE FROM room_players WHERE room_id = ? AND user_id = ?");
        $deleteStmt->execute([$roomId, $userId]);
        $deletedCount = (int) $deleteStmt->rowCount();
        if ($deletedCount <= 0) {
            continue;
        }
        $removedRows += $deletedCount;

        $counts = getRoomPlayerCounts($pdo, $roomId);
        $humansLeft = $counts['human_players'];
        $totalPlayersLeft = $counts['total_players'];

        if (!$skipMemberLeftLog) {
            logRoomLifecycle('member_left', [
                'room_id' => $roomId,
                'room_code' => $roomSnapshot['room_code'],
                'actor_user_id' => $userId,
                'was_host' => $wasHost,
                'humans_left' => $humansLeft,
                'players_left' => $totalPlayersLeft,
                'bots_left' => max(0, $totalPlayersLeft - $humansLeft),
                'previous_status' => $roomSnapshot['status'],
            ], 'Room member left');
        }

        if ($humansLeft <= 0) {
            $pdo->prepare("DELETE FROM public_rooms WHERE room_id = ?")->execute([$roomId]);
            $pdo->prepare("DELETE FROM room_players WHERE room_id = ?")->execute([$roomId]);
            $pdo->prepare("DELETE FROM rooms WHERE id = ?")->execute([$roomId]);
            expireScheduledLiveRoom($pdo, $roomId);

            logRoomLifecycle('room_cleanup', [
                'room_id' => $roomId,
                'room_code' => $roomSnapshot['room_code'],
                'actor_user_id' => $userId,
                'previous_host_user_id' => $roomSnapshot['host_user_id'],
                'previous_status' => $roomSnapshot['status'],
                'bots_in_room' => $botCount,
            ], 'Room cleaned up');
            continue;
        }

        synchronizeGameStateOnPlayerLeave($pdo, $roomId, $userId, $roomSnapshot, $totalPlayersLeft);

        if ($wasHost) {
            $stmtNextHost = $pdo->prepare("
                SELECT rp.user_id
                FROM room_players rp
                JOIN users u ON u.id = rp.user_id
                WHERE rp.room_id = ?
                  AND rp.is_bot = 0
                  AND u.is_bot = 0
                  AND COALESCE(rp.last_active, NOW()) > (NOW() - INTERVAL 10 MINUTE)
                ORDER BY rp.id ASC
                LIMIT 1
            ");
            $stmtNextHost->execute([$roomId]);
            $nextHostId = $stmtNextHost->fetchColumn();

            if ($nextHostId) {
                $pdo->prepare("UPDATE room_players SET is_host = 0 WHERE room_id = ?")->execute([$roomId]);
                $pdo->prepare("UPDATE room_players SET is_host = 1 WHERE room_id = ? AND user_id = ?")->execute([$roomId, $nextHostId]);
                $pdo->prepare("UPDATE rooms SET host_user_id = ? WHERE id = ?")->execute([$nextHostId, $roomId]);

                logRoomLifecycle('host_transferred', [
                    'room_id' => $roomId,
                    'room_code' => $roomSnapshot['room_code'],
                    'actor_user_id' => $userId,
                    'previous_host_user_id' => $userId,
                    'new_host_user_id' => (int) $nextHostId,
                    'humans_left' => $humansLeft,
                    'players_left' => $totalPlayersLeft,
                ], 'Room host transferred');
            } else {
                $pdo->prepare("DELETE FROM public_rooms WHERE room_id = ?")->execute([$roomId]);
                $pdo->prepare("DELETE FROM room_players WHERE room_id = ?")->execute([$roomId]);
                $pdo->prepare("DELETE FROM rooms WHERE id = ?")->execute([$roomId]);
                expireScheduledLiveRoom($pdo, $roomId);

                logRoomLifecycle('room_cleanup_no_active_host', [
                    'room_id' => $roomId,
                    'room_code' => $roomSnapshot['room_code'],
                    'actor_user_id' => $userId,
                    'previous_host_user_id' => $userId,
                    'humans_left' => $humansLeft,
                    'players_left' => $totalPlayersLeft,
                    'bots_in_room' => $botCount,
                ], 'Room cleaned up: no active human host');
            }
        }
    }

    return $removedRows;
}

function performRoomJoin($pdo, array $user, string $roomCode, string $password = '', string $inviteToken = ''): array
{
    $token = trim($inviteToken);
    $code = strtoupper(trim($roomCode));
    if ($code === '' && preg_match('/^inv_([A-Za-z0-9]{6})_([a-fA-F0-9]{16})$/', $token, $m)) {
        $code = strtoupper($m[1]);
        $token = 'inv_' . $code . '_' . strtolower($m[2]);
    } elseif (preg_match('/^inv_([A-Za-z0-9]{6})_([a-fA-F0-9]{16})$/', $token, $m)) {
        $token = 'inv_' . strtoupper($m[1]) . '_' . strtolower($m[2]);
    }

    $userLockStmt = $pdo->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE");
    $userLockStmt->execute([$user['id']]);

    $stmt = $pdo->prepare("SELECT * FROM rooms WHERE room_code = ? FOR UPDATE");
    $stmt->execute([$code]);
    $room = $stmt->fetch();

    if (!$room) {
        roomLifecycleFail('Комната не найдена');
    }
    if (!isRoomWaitingState($room)) {
        roomLifecycleFail('В эту комнату сейчас нельзя войти');
    }

    $hasValidInvite = ($token !== '' && verifyRoomInviteToken($room, $token));
    if (!empty($room['password']) && !$hasValidInvite) {
        if ($password === '') {
            $msg = $token !== ''
                ? 'Ссылка устарела — введите пароль комнаты'
                : 'Для входа в комнату нужен пароль';
            throw new RoomJoinPasswordRequiredException($msg);
        }
        if (!password_verify($password, $room['password'])) {
            throw new RoomJoinPasswordRequiredException('Неверный пароль');
        }
    }

    $stmt = $pdo->prepare("SELECT room_id FROM room_players WHERE user_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE");
    $stmt->execute([$user['id']]);
    $currentRoomId = (int) $stmt->fetchColumn();

    if ($currentRoomId === (int) $room['id']) {
        return [
            'status' => 'ok',
            'room_code' => $code,
            'room' => $room,
            'counts' => getRoomPlayerCounts($pdo, $room['id']),
            'lifecycle_action' => 'join_noop',
            'lifecycle_message' => 'Room join noop',
        ];
    }

    $counts = getRoomPlayerCounts($pdo, $room['id']);
    if ($counts['total_players'] >= 16) {
        roomLifecycleFail('Комната заполнена');
    }

    clearUserRooms($pdo, $user['id']);
    $pdo->prepare("INSERT INTO room_players (room_id, user_id) VALUES (?, ?)")->execute([$room['id'], $user['id']]);

    return [
        'status' => 'ok',
        'room_code' => $code,
        'room' => $room,
        'counts' => getRoomPlayerCounts($pdo, $room['id']),
        'lifecycle_action' => 'joined',
        'lifecycle_message' => 'Room member joined',
    ];
}
