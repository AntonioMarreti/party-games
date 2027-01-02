<?php

require_once __DIR__ . '/../lib/gamification.php';
require_once __DIR__ . '/../lib/room_invite_cards.php';
require_once __DIR__ . '/../lib/schema_ensure.php';
require_once __DIR__ . '/../lib/bot_runtime.php';

// TODO(scheduled-games): keep this file focused on live rooms only.
// Scheduled open games live in actions/scheduled_games.php and must not affect
// the existing room lifecycle until a later explicit open/start stage.

function getAllowedRoomGameTypes(): array
{
    return [
        'lobby',
        'backgammon_game',
        'blokus',
        'brainbattle',
        'bunker',
        'durak',
        'minesweeper_br',
        'partybattle',
        'spyfall',
        'tictactoe',
        'tictactoe_ultimate',
        'wordclash',
        'wordclash_party',
    ];
}

function normalizeRequestedRoomGameType($raw): ?string
{
    if (!is_string($raw) && !is_numeric($raw)) {
        return null;
    }
    $clean = strtolower(preg_replace('/[^a-z0-9_]/i', '', trim((string) $raw)));
    if ($clean === '') {
        return null;
    }
    return in_array($clean, getAllowedRoomGameTypes(), true) ? $clean : null;
}

function moodonIsValidTelegramCallUrl(string $url): bool
{
    return (bool) preg_match('/^https:\/\/t\.me\/call\/[A-Za-z0-9_-]{3,64}$/', $url);
}

function moodonNormalizeStoredVoiceMode($raw): string
{
    $mode = strtolower(trim((string) $raw));
    return in_array($mode, ['ptt', 'live', 'tg', 'off'], true) ? $mode : 'ptt';
}

function moodonNormalizeStoredVoiceCallUrl($raw): ?string
{
    $url = trim((string) $raw);
    if ($url === '') {
        return null;
    }
    return moodonIsValidTelegramCallUrl($url) ? $url : null;
}

/**
 * Validates requested room voice settings.
 * Returns ['ok' => true, 'voice_mode' => ..., 'voice_call_url' => ...]
 * or ['ok' => false, 'message' => ...].
 */
function moodonValidateRoomVoiceSettings($rawMode, bool $hasCallUrlParam, $rawCallUrl, ?string $existingCallUrl = null): array
{
    $mode = strtolower(trim((string) $rawMode));
    if (!in_array($mode, ['ptt', 'live', 'tg', 'off'], true)) {
        return ['ok' => false, 'message' => 'Некорректный режим общения'];
    }

    $candidateUrl = $hasCallUrlParam
        ? trim((string) $rawCallUrl)
        : trim((string) ($existingCallUrl ?? ''));

    if ($mode === 'tg') {
        if ($candidateUrl === '' || !moodonIsValidTelegramCallUrl($candidateUrl)) {
            return ['ok' => false, 'message' => 'Укажите корректную ссылку звонка Telegram вида https://t.me/call/...'];
        }
        return [
            'ok' => true,
            'voice_mode' => 'tg',
            'voice_call_url' => $candidateUrl,
        ];
    }

    if ($hasCallUrlParam) {
        if ($candidateUrl === '') {
            $storedUrl = null;
        } elseif (moodonIsValidTelegramCallUrl($candidateUrl)) {
            $storedUrl = $candidateUrl;
        } else {
            return ['ok' => false, 'message' => 'Ссылка звонка должна быть вида https://t.me/call/...'];
        }
    } else {
        $storedUrl = moodonNormalizeStoredVoiceCallUrl($existingCallUrl);
    }

    return [
        'ok' => true,
        'voice_mode' => $mode,
        'voice_call_url' => $storedUrl,
    ];
}

function action_create_room($pdo, $user, $data)
{
    global $currentUser; // Fallback if passed differently

    // 0. Garbage Collection (Clean old rooms)
    cleanupOldRooms($pdo);

    $requestedGameType = normalizeRequestedRoomGameType($data['game_type'] ?? null);

    try {
        $pdo->beginTransaction();

        $userLockStmt = $pdo->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE");
        $userLockStmt->execute([$user['id']]);

        $existingStmt = $pdo->prepare("
            SELECT r.*, rp.is_host
            FROM room_players rp
            JOIN rooms r ON r.id = rp.room_id
            WHERE rp.user_id = ?
            ORDER BY rp.id DESC
            LIMIT 1
            FOR UPDATE
        ");
        $existingStmt->execute([$user['id']]);
        $existingRoom = $existingStmt->fetch();

        if (
            $existingRoom
            && (int) ($existingRoom['is_host'] ?? 0) === 1
            && isRoomWaitingState($existingRoom)
            && !empty($existingRoom['created_at'])
        ) {
            $createdAtTs = strtotime($existingRoom['created_at']);
            if ($createdAtTs !== false && (time() - $createdAtTs) <= 10) {
                if ($requestedGameType !== null && ($existingRoom['game_type'] ?? '') !== $requestedGameType) {
                    $counts = getRoomPlayerCounts($pdo, (int) $existingRoom['id']);
                    if ($counts['total_players'] <= 1) {
                        $pdo->prepare("UPDATE rooms SET game_type = ? WHERE id = ?")
                            ->execute([$requestedGameType, (int) $existingRoom['id']]);
                        $existingRoom['game_type'] = $requestedGameType;
                    }
                }
                $pdo->commit();
                logRoomLifecycle('create_noop', [
                    'room_id' => (int) $existingRoom['id'],
                    'room_code' => $existingRoom['room_code'],
                    'actor_user_id' => (int) $user['id'],
                    'host_user_id' => (int) $existingRoom['host_user_id'],
                    'status' => $existingRoom['status'] ?? null,
                ], 'Room create noop');
                echo json_encode([
                    'status' => 'ok',
                    'room_code' => $existingRoom['room_code'],
                    'room_id' => (int) $existingRoom['id'],
                    'invite_token' => buildRoomInviteToken($existingRoom),
                ]);
                return;
            }
        }

        // 1. Сначала удаляем игрока из старых комнат
        clearUserRooms($pdo, $user['id']);

        $pass = !empty($data['password']) ? password_hash($data['password'], PASSWORD_DEFAULT) : null;

        // IP Hash for Local Discovery
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $ipHash = null;
        if ($ip && defined('IP_SALT')) {
            $ipHash = hash('sha256', $ip . IP_SALT);
        }

        if ($requestedGameType !== null) {
            $roomStmt = $pdo->prepare("INSERT INTO rooms (room_code, host_user_id, password, ip_hash, game_type) VALUES (?, ?, ?, ?, ?)");
        } else {
            $roomStmt = $pdo->prepare("INSERT INTO rooms (room_code, host_user_id, password, ip_hash) VALUES (?, ?, ?, ?)");
        }
        $rid = null;
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $code = generateAvailableRoomCode($pdo);
            try {
                if ($requestedGameType !== null) {
                    $roomStmt->execute([$code, $user['id'], $pass, $ipHash, $requestedGameType]);
                } else {
                    $roomStmt->execute([$code, $user['id'], $pass, $ipHash]);
                }
                $rid = $pdo->lastInsertId();
                break;
            } catch (PDOException $e) {
                if (isDuplicateKeyException($e)) {
                    continue;
                }
                throw $e;
            }
        }
        if (!$rid) {
            throw new RuntimeException('Unable to create room with a unique code');
        }

        $pdo->prepare("INSERT INTO room_players (room_id, user_id, is_host) VALUES (?, ?, 1)")->execute([$rid, $user['id']]);

        $pdo->commit();

        $inviteToken = buildRoomInviteToken([
            'id' => (int) $rid,
            'room_code' => $code,
            'password' => $pass,
        ]);

        logRoomLifecycle('created', [
            'room_id' => (int) $rid,
            'room_code' => $code,
            'actor_user_id' => (int) $user['id'],
            'host_user_id' => (int) $user['id'],
            'has_password' => $pass ? 1 : 0,
            'game_type' => $requestedGameType,
            'status' => 'waiting',
        ], 'Room created');
        recordGamificationEvent($pdo, (int) $user['id'], 'room_created', 'room', $rid, [
            'room_code' => $code,
            'has_password' => $pass ? 1 : 0,
        ]);

        echo json_encode([
            'status' => 'ok',
            'room_code' => $code,
            'room_id' => (int) $rid,
            'invite_token' => $inviteToken,
        ]);
    } catch (Exception $e) {
        $pdo->rollBack();
        TelegramLogger::log("Create Room Error", ['error' => $e->getMessage(), 'user_id' => $user['id']]);
        sendError('Database Error');
    }
}

function action_join_room($pdo, $user, $data)
{
    try {
        $pdo->beginTransaction();
        $result = performRoomJoin(
            $pdo,
            $user,
            (string) ($data['room_code'] ?? ''),
            (string) ($data['password'] ?? ''),
            (string) ($data['invite_token'] ?? '')
        );
        $pdo->commit();

        $room = $result['room'];
        $updatedCounts = $result['counts'];
        $code = $result['room_code'];
        logRoomLifecycle($result['lifecycle_action'], [
            'room_id' => (int) $room['id'],
            'room_code' => $code,
            'actor_user_id' => (int) $user['id'],
            'host_user_id' => (int) $room['host_user_id'],
            'status' => $room['status'],
            'players_total' => $updatedCounts['total_players'],
            'humans_total' => $updatedCounts['human_players'],
        ], $result['lifecycle_message']);
        syncRoomInviteCardsDeferred($pdo, (int) $room['id']);
        echo json_encode([
            'status' => 'ok',
            'room_code' => $code,
            'room_id' => (int) $room['id'],
            'already_in_room' => ($result['lifecycle_action'] === 'join_noop'),
        ]);
    } catch (RoomJoinPasswordRequiredException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo json_encode([
            'status' => 'error',
            'message' => $e->getMessage(),
            'password_required' => true,
        ]);
        return;
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        sendError($e->getMessage());
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        TelegramLogger::log("Join Room Error", ['error' => $e->getMessage(), 'user_id' => $user['id']]);
        sendError('Join Error');
    }
}

function action_leave_room($pdo, $user, $data)
{
    try {
        $pdo->beginTransaction();

        $userLockStmt = $pdo->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE");
        $userLockStmt->execute([$user['id']]);

        $membershipCheckStmt = $pdo->prepare("SELECT COUNT(*) FROM room_players WHERE user_id = ? FOR UPDATE");
        $membershipCheckStmt->execute([$user['id']]);
        $membershipsCount = (int) $membershipCheckStmt->fetchColumn();

        if ($membershipsCount <= 0) {
            $pdo->commit();
            logRoomLifecycle('leave_noop', [
                'actor_user_id' => (int) $user['id'],
            ], 'Room leave noop');
            echo json_encode(['status' => 'ok']);
            return;
        }

        $prevRoomStmt = $pdo->prepare("SELECT room_id FROM room_players WHERE user_id = ? ORDER BY id DESC LIMIT 1");
        $prevRoomStmt->execute([$user['id']]);
        $prevRoomId = (int) ($prevRoomStmt->fetchColumn() ?: 0);

        clearUserRooms($pdo, $user['id']);
        $pdo->commit();
        if ($prevRoomId > 0) {
            syncRoomInviteCardsDeferred($pdo, $prevRoomId);
        }
        echo json_encode(['status' => 'ok']);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        TelegramLogger::log("Leave Room Error", ['error' => $e->getMessage(), 'user_id' => $user['id']]);
        sendError('Leave Error');
    }
}

function lockRoomForRosterMutation($pdo, $userId)
{
    $stmt = $pdo->prepare("
        SELECT r.*, rp.is_host
        FROM room_players rp
        JOIN rooms r ON r.id = rp.room_id
        WHERE rp.user_id = ?
        ORDER BY rp.id DESC
        LIMIT 1
        FOR UPDATE
    ");
    $stmt->execute([$userId]);
    return $stmt->fetch();
}

function isRoomRosterFrozen($room)
{
    return ($room['status'] ?? '') === 'playing';
}

function isDurakRosterFrozen($room)
{
    return ($room['game_type'] ?? '') === 'durak'
        && ($room['status'] ?? '') === 'playing';
}

function action_kick_player($pdo, $user, $data)
{
    $room = null;
    try {
        $pdo->beginTransaction();

        $room = lockRoomForRosterMutation($pdo, $user['id']);
        if (!$room) {
            $pdo->rollBack();
            sendError('No room');
        }
        if (!(int) ($room['is_host'] ?? 0)) {
            $pdo->rollBack();
            sendError('Not host');
        }
        if (isRoomRosterFrozen($room)) {
            $pdo->rollBack();
            sendError('Нельзя менять состав комнаты во время активной игры');
        }

        $targetId = (int) ($data['target_id'] ?? 0);
        if ($targetId <= 0 || $targetId === (int) $user['id']) {
            $pdo->commit();
            echo json_encode(['status' => 'ok']);
            return; // Cannot kick self or invalid target here, use leave
        }

        $targetInRoomStmt = $pdo->prepare("SELECT id FROM room_players WHERE room_id = ? AND user_id = ?");
        $targetInRoomStmt->execute([$room['id'], $targetId]);
        if (!$targetInRoomStmt->fetch()) {
            $pdo->commit();
            echo json_encode(['status' => 'ok']);
            return;
        }

        $removedRows = clearUserRooms($pdo, $targetId, (int) $room['id'], ['skip_member_left_log' => true]);
        $pdo->commit();
        syncRoomInviteCardsDeferred($pdo, (int) $room['id']);

        if ($removedRows > 0) {
            logRoomLifecycle('member_kicked', [
                'room_id' => (int) $room['id'],
                'room_code' => $room['room_code'] ?? null,
                'actor_user_id' => (int) $user['id'],
                'target_user_id' => (int) $targetId,
                'status' => $room['status'] ?? null,
            ], 'Room member kicked');
        }

        echo json_encode(['status' => 'ok']);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        TelegramLogger::log("Kick Player Error", ['error' => $e->getMessage()]);
        sendError('Could not kick player');
    }
}

function action_add_bot($pdo, $user, $data)
{
    ensureBotUsersPool($pdo);
    $room = null;
    try {
        $pdo->beginTransaction();

        $room = lockRoomForRosterMutation($pdo, $user['id']);
        if (!$room) {
            $pdo->rollBack();
            sendError('No room');
        }
        if (!(int) ($room['is_host'] ?? 0)) {
            $pdo->rollBack();
            sendError('Not host');
        }
        if (isRoomRosterFrozen($room)) {
            $pdo->rollBack();
            sendError('Нельзя менять состав комнаты во время активной игры');
        }

        $roomGameType = (string) ($room['game_type'] ?? 'lobby');
        $botConfig = moodonGetBotGameConfig($roomGameType);
        if (!$botConfig['supported']) {
            $pdo->rollBack();
            if (strtolower(trim($roomGameType)) === 'spyfall') {
                sendError('В «Шпионе» участвуют только живые игроки');
            }
            sendError('Эта игра не поддерживает ботов');
        }

        // Check game-specific maxTotalPlayers limit
        $maxTotalPlayers = (int) ($botConfig['maxTotalPlayers'] ?? 12);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM room_players WHERE room_id = ?");
        $stmt->execute([$room['id']]);
        if ((int) $stmt->fetchColumn() >= $maxTotalPlayers) {
            $pdo->rollBack();
            sendError("Комната заполнена (максимум {$maxTotalPlayers})");
        }

        $difficulty = $data['difficulty'] ?? 'medium';
        if (!in_array($difficulty, ['easy', 'medium', 'hard'], true)) {
            $difficulty = 'medium';
        }
        if (!$botConfig['supportsDifficulty'] && !isset($data['difficulty'])) {
            $difficulty = 'medium';
        }

        [$min, $max] = moodonGetBotDifficultyRange($difficulty);

        // Get the bot users already in the room.
        $stmt = $pdo->prepare("SELECT user_id FROM room_players WHERE room_id = ? AND is_bot = 1");
        $stmt->execute([$room['id']]);
        $existingBotUserIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        // Find an unused bot from the selected difficulty pool.
        $stmt = $pdo->prepare("SELECT id FROM users WHERE telegram_id BETWEEN ? AND ? AND is_bot = 1");
        $stmt->execute([$min, $max]);
        $allPoolIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $candidates = array_diff($allPoolIds, $existingBotUserIds);

        // Self-healing fallback: seed missing pool bots if candidates unexpectedly empty
        if (empty($candidates)) {
            try {
                applyBotUsersPoolSeed($pdo);
                $stmt = $pdo->prepare("SELECT id FROM users WHERE telegram_id BETWEEN ? AND ? AND is_bot = 1");
                $stmt->execute([$min, $max]);
                $allPoolIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
                $candidates = array_diff($allPoolIds, $existingBotUserIds);
            } catch (Throwable $seedErr) {
                // Keep empty candidates and fall through to clean error
            }
        }

        if (empty($candidates)) {
            $pdo->rollBack();
            sendError("No more $difficulty bots available in pool!");
        }

        $botUserId = $candidates[array_rand($candidates)];
        $pdo->prepare("INSERT INTO room_players (room_id, user_id, is_bot, bot_difficulty) VALUES (?, ?, 1, ?)")
            ->execute([$room['id'], $botUserId, $difficulty]);

        logRoomLifecycle('bot_added', [
            'room_id' => (int) $room['id'],
            'room_code' => $room['room_code'] ?? null,
            'actor_user_id' => (int) $user['id'],
            'target_user_id' => (int) $botUserId,
            'difficulty' => $difficulty,
            'game_type' => $roomGameType,
        ], 'Bot added to room');

        $pdo->commit();
        syncRoomInviteCardsDeferred($pdo, (int) $room['id']);
        echo json_encode(['status' => 'ok', 'user_id' => $botUserId]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        TelegramLogger::log("Add Bot Error", ['error' => $e->getMessage()]);
        sendError('Could not add bot');
    }
}

function action_remove_bot($pdo, $user, $data)
{
    $room = null;
    try {
        $pdo->beginTransaction();

        $room = lockRoomForRosterMutation($pdo, $user['id']);
        if (!$room) {
            $pdo->rollBack();
            sendError('No room');
        }
        if (!(int) ($room['is_host'] ?? 0)) {
            $pdo->rollBack();
            sendError('Not host');
        }
        if (isRoomRosterFrozen($room)) {
            $pdo->rollBack();
            sendError('Нельзя менять состав комнаты во время активной игры');
        }

        $targetId = $data['target_id'] ?? 0;

        // Verify it is a bot
        $stmt = $pdo->prepare("SELECT is_bot FROM room_players WHERE room_id = ? AND user_id = ?");
        $stmt->execute([$room['id'], $targetId]);
        $isBot = $stmt->fetchColumn();

        $stmt = $pdo->prepare("SELECT is_bot FROM users WHERE id = ?");
        $stmt->execute([$targetId]);
        $globalIsBot = $stmt->fetchColumn();

        if (!$isBot && !$globalIsBot) {
            $pdo->rollBack();
            sendError('Target is not a bot');
        }

        $deleteBotStmt = $pdo->prepare("DELETE FROM room_players WHERE room_id = ? AND user_id = ?");
        $deleteBotStmt->execute([$room['id'], $targetId]);

        if ($deleteBotStmt->rowCount() > 0) {
            logRoomLifecycle('bot_removed', [
                'room_id' => (int) $room['id'],
                'room_code' => $room['room_code'] ?? null,
                'actor_user_id' => (int) $user['id'],
                'target_user_id' => (int) $targetId,
            ], 'Bot removed from room');
        }

        $pdo->commit();
        syncRoomInviteCardsDeferred($pdo, (int) $room['id']);
        echo json_encode(['status' => 'ok']);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        TelegramLogger::log("Remove Bot Error", ['error' => $e->getMessage()]);
        sendError('Could not remove bot');
    }
}

function roomPlayersHasIsReadyColumn($pdo): bool
{
    static $cache = [];
    $key = is_object($pdo) ? spl_object_id($pdo) : 0;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM room_players LIKE 'is_ready'");
        $cache[$key] = (bool) ($stmt ? $stmt->fetch() : false);
    } catch (Throwable $e) {
        $cache[$key] = false;
    }

    return $cache[$key];
}

function action_toggle_room_ready($pdo, $user, $data)
{
    ensurePhase2Schema($pdo);
    try {
        $pdo->beginTransaction();

        $room = lockRoomForRosterMutation($pdo, $user['id']);
        if (!$room) {
            $pdo->rollBack();
            sendError('No room');
        }
        if (!isRoomWaitingState($room)) {
            $pdo->rollBack();
            sendError('Готовность доступна только до старта игры');
        }

        $roomId = (int) $room['id'];
        if ((int) ($room['is_host'] ?? 0) === 1) {
            $pdo->commit();
            echo json_encode([
                'status' => 'ok',
                'room_id' => $roomId,
                'is_ready' => 1,
            ]);
            return;
        }

        $hasCol = roomPlayersHasIsReadyColumn($pdo);
        $hasExplicit = array_key_exists('is_ready', $data) && $data['is_ready'] !== '' && $data['is_ready'] !== null;
        $explicitVal = null;
        if ($hasExplicit) {
            $raw = $data['is_ready'];
            $explicitVal = is_bool($raw)
                ? ($raw ? 1 : 0)
                : (in_array(strtolower(trim((string) $raw)), ['1', 'true', 'yes', 'on'], true) ? 1 : 0);
        }

        if (!$hasCol) {
            $pdo->commit();
            echo json_encode([
                'status' => 'ok',
                'room_id' => $roomId,
                'is_ready' => $explicitVal ?? 1,
                'fallback' => true,
            ]);
            return;
        }

        $curStmt = $pdo->prepare("SELECT is_ready FROM room_players WHERE room_id = ? AND user_id = ? LIMIT 1");
        $curStmt->execute([$roomId, $user['id']]);
        $currentReady = (int) ($curStmt->fetchColumn() ?: 0);
        $nextReady = $explicitVal !== null ? $explicitVal : ($currentReady ? 0 : 1);

        $pdo->prepare("UPDATE room_players SET is_ready = ? WHERE room_id = ? AND user_id = ?")
            ->execute([$nextReady, $roomId, $user['id']]);

        $pdo->commit();

        echo json_encode([
            'status' => 'ok',
            'room_id' => $roomId,
            'is_ready' => $nextReady,
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        TelegramLogger::log("Toggle Room Ready Error", ['error' => $e->getMessage(), 'user_id' => $user['id']]);
        sendError('Не удалось обновить готовность');
    }
}

function action_get_state($pdo, $user, $data)
{
    ensurePhase2Schema($pdo);
    ensureVoiceWave1Schema($pdo);
    touchUserLastSeen($pdo, (int) ($user['id'] ?? 0));
    $room = getRoom($user['id']);

    // Get User Favorites (Always needed)
    $favorites = [];
    try {
        $fStmt = $pdo->prepare("SELECT game_id FROM user_favorites WHERE user_id = ?");
        $fStmt->execute([$user['id']]);
        $favorites = $fStmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
    }

    // Если комнаты нет
    if (!$room) {
        $activeInvite = null;
        try {
            $invStmt = $pdo->prepare("
                SELECT n.id AS notification_id,
                       r.id AS id,
                       r.room_code,
                       r.password,
                       r.game_type,
                       u.first_name AS inviter_first_name,
                       u.custom_name AS inviter_custom_name,
                       (SELECT COUNT(*) FROM room_players rp WHERE rp.room_id = r.id) AS players_count
                FROM notifications n
                JOIN rooms r ON r.id = n.related_id
                LEFT JOIN users u ON u.id = n.actor_user_id
                WHERE n.user_id = ?
                  AND n.type = 'room_invite'
                  AND n.is_read = 0
                  AND n.created_at > (NOW() - INTERVAL 30 MINUTE)
                  AND r.status = 'waiting'
                ORDER BY n.created_at DESC, n.id DESC
                LIMIT 5
            ");
            $invStmt->execute([$user['id']]);
            $inviteRows = $invStmt->fetchAll() ?: [];
            foreach ($inviteRows as $invRow) {
                $pCount = (int) ($invRow['players_count'] ?? 0);
                if ($pCount > 0 && $pCount < 16) {
                    $activeInvite = [
                        'notification_id' => (int) $invRow['notification_id'],
                        'room_code' => (string) $invRow['room_code'],
                        'invite_token' => buildRoomInviteToken($invRow),
                        'inviter_name' => sanitize_display_name(
                            $invRow['inviter_custom_name'] ?? '',
                            '',
                            $invRow['inviter_first_name'] ?? '',
                            'Друг'
                        ),
                        'game_type' => (string) ($invRow['game_type'] ?? 'lobby'),
                        'players_count' => $pCount,
                    ];
                    break;
                }
            }
        } catch (Throwable $e) {
            $activeInvite = null;
        }

        echo json_encode([
            'status' => 'no_room',
            'user' => normalize_current_user_fields($user),
            'favorites' => $favorites,
            'active_invite' => $activeInvite,
        ]);
        return;
    }

    // Optimisation: Update last_active at most once every 60 seconds.
    // Best-effort with a short InnoDB lock wait timeout so concurrent game_action
    // transactions never stall or fail get_state with 1205 Lock wait timeout.
    $prevLockWaitTimeout = null;
    $isMysql = false;
    try {
        $isMysql = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql');
        if ($isMysql) {
            $prevLockWaitTimeout = $pdo->query("SELECT @@SESSION.innodb_lock_wait_timeout")->fetchColumn();
            $pdo->exec("SET SESSION innodb_lock_wait_timeout = 1");
        }
        $pdo->prepare("UPDATE room_players SET last_active = NOW() WHERE room_id = ? AND user_id = ? AND last_active < (NOW() - INTERVAL 60 SECOND)")
            ->execute([$room['id'], $user['id']]);
    } catch (Throwable $e) {
        // Non-critical heartbeat update; skip when row is briefly locked by game_action
    } finally {
        if ($isMysql && $prevLockWaitTimeout !== null && is_numeric($prevLockWaitTimeout)) {
            try {
                $pdo->exec("SET SESSION innodb_lock_wait_timeout = " . max(1, (int) $prevLockWaitTimeout));
            } catch (Throwable $e) {
            }
        }
    }

    $hasReadyCol = roomPlayersHasIsReadyColumn($pdo);
    $readySelect = $hasReadyCol ? ', rp.is_ready' : '';
    $stmt = $pdo->prepare("SELECT u.id, u.first_name, u.photo_url, u.custom_name, u.custom_avatar, u.is_tester, u.hide_profile_badge, rp.is_host, rp.score, rp.is_bot, rp.bot_difficulty{$readySelect}
                    FROM room_players rp 
                    JOIN users u ON u.id = rp.user_id 
                    WHERE rp.room_id = ?
                    ORDER BY rp.id ASC");
    $stmt->execute([$room['id']]);
    $players = normalize_user_public_list($stmt->fetchAll());
    foreach ($players as &$pl) {
        $isHostOrBot = ((int) ($pl['is_host'] ?? 0) === 1) || ((int) ($pl['is_bot'] ?? 0) === 1);
        $pl['is_ready'] = $isHostOrBot ? 1 : (int) ($pl['is_ready'] ?? 0);
    }
    unset($pl);

    // Optimized Polling: Insert Notifications
    // We fetch unread notifications here to avoid separate polling request in game
    $notifs = [];
    try {
        $nStmt = $pdo->prepare("SELECT type FROM notifications WHERE user_id = ? AND is_read = 0");
        $nStmt->execute([$user['id']]);
        $notifs = $nStmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
    }

    // Get Recent Room Events (Live Reactions + 12s Voice PTT clips)
    $events = [];
    try {
        $driver = '';
        if (method_exists($pdo, 'getAttribute')) {
            try {
                $driver = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            } catch (Throwable $e) {
                $driver = '';
            }
        }
        if ($driver === 'sqlite') {
            $eStmt = $pdo->prepare("
                SELECT id, type, payload, user_id, created_at
                FROM room_events
                WHERE room_id = ?
                  AND (
                      (type = 'voice_ptt' AND created_at > datetime('now', '-12 seconds'))
                      OR (type <> 'voice_ptt' AND created_at > datetime('now', '-3 seconds'))
                  )
                ORDER BY id ASC
            ");
        } else {
            $eStmt = $pdo->prepare("
                SELECT id, type, payload, user_id, created_at
                FROM room_events
                WHERE room_id = ?
                  AND (
                      (type = 'voice_ptt' AND created_at > (NOW() - INTERVAL 12 SECOND))
                      OR (type <> 'voice_ptt' AND created_at > (NOW() - INTERVAL 3 SECOND))
                  )
                ORDER BY id ASC
            ");
        }
        $eStmt->execute([$room['id']]);
        $events = $eStmt->fetchAll();
    } catch (Exception $e) {
        // Table might not exist yet if migration didn't run
    }

    // Get Recent Achievements
    $newAchievements = [];
    try {
        $aStmt = $pdo->prepare("SELECT a.* FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id WHERE ua.user_id = ? AND ua.unlocked_at > (NOW() - INTERVAL 10 SECOND)");
        $aStmt->execute([$user['id']]);
        $newAchievements = $aStmt->fetchAll();
    } catch (Exception $e) {
    }

    // Compute safe room metadata and invite token BEFORE removing password hash
    $room['has_password'] = !empty($room['password']);
    $room['invite_token'] = buildRoomInviteToken($room);
    $room['voice_mode'] = moodonNormalizeStoredVoiceMode($room['voice_mode'] ?? 'ptt');
    $room['voice_call_url'] = moodonNormalizeStoredVoiceCallUrl($room['voice_call_url'] ?? null);
    $room['custom_title'] = '';
    $room['is_public'] = false;
    try {
        $prStmt = $pdo->prepare("SELECT title, visibility FROM public_rooms WHERE room_id = ? LIMIT 1");
        $prStmt->execute([$room['id']]);
        $prRow = $prStmt->fetch();
        if ($prRow) {
            $room['is_public'] = (($prRow['visibility'] ?? '') === 'public');
            $rawTitle = trim((string) ($prRow['title'] ?? ''));
            if ($rawTitle !== '' && $rawTitle !== 'Открытая комната' && $rawTitle !== 'Party Game') {
                $room['custom_title'] = $rawTitle;
            }
        }
    } catch (Throwable $e) {
    }

    // STATE SANITIZATION (Hide secrets from clients)
    // Never expose credentials or internal fingerprints of the room row.
    unset($room['password'], $room['ip_hash']);

    $gameType = strtolower($room['game_type'] ?? '');
    $botNextDueMs = 0;
    $botActed = false;
    if (isRoomPlayingState($room) && !empty($room['game_state']) && botRuntimeSupportsGame($gameType)) {
        $botAdvance = botRuntimeAdvanceRoom($pdo, $room, $players, [
            'actor_user_id' => (int) ($user['id'] ?? 0),
        ]);
        $botNextDueMs = (int) ($botAdvance['next_due_ms'] ?? 0);
        $botActed = !empty($botAdvance['acted']);
    }

    if (($gameType === 'spyfall' || $gameType === 'spy') && !empty($room['game_state'])) {
        $state = json_decode($room['game_state'], true);
        if ($state && $state['phase'] === 'playing') {
            $myId = (string) $user['id'];
            $spyId = isset($state['spy_id']) ? (string) $state['spy_id'] : '';
            $isSpy = ($myId === $spyId);

            if ($isSpy) {
                // The spy should not know the location or the actual roles
                $state['location'] = '???';
                // Only keep their own role to avoid revealing others' roles
                $state['roles'] = [$myId => 'Шпион'];
            } else {
                // Locals should only see their own role, not others
                $myRole = $state['roles'][$myId] ?? 'Местный житель';
                $state['roles'] = [$myId => $myRole];
                // Hide the spy's identity from locals
                unset($state['spy_id']);
            }
            $room['game_state'] = json_encode($state, JSON_UNESCAPED_UNICODE);
        }
    } elseif ($gameType === 'bunker' && !empty($room['game_state'])) {
        $state = json_decode($room['game_state'], true);
        if (is_array($state)) {
            require_once __DIR__ . '/../games/bunker.php';
            if (function_exists('bunkerBuildPlayerProjection')) {
                $room['game_state'] = json_encode(bunkerBuildPlayerProjection($state, $user['id']), JSON_UNESCAPED_UNICODE);
            }
        }
    } elseif ($gameType === 'brainbattle' && !empty($room['game_state'])) {
        $state = json_decode($room['game_state'], true);
        if (is_array($state)) {
            require_once __DIR__ . '/../games/brainbattle.php';
            if (function_exists('bbBuildPlayerProjection')) {
                $room['game_state'] = json_encode(bbBuildPlayerProjection($state, $user['id'], $players), JSON_UNESCAPED_UNICODE);
            }
        }
    } elseif ($gameType === 'partybattle' && !empty($room['game_state'])) {
        $state = json_decode($room['game_state'], true);
        if (is_array($state)) {
            require_once __DIR__ . '/../games/partybattle.php';
            if (function_exists('pbBuildPlayerProjection')) {
                $room['game_state'] = json_encode(pbBuildPlayerProjection($state, $user['id']), JSON_UNESCAPED_UNICODE);
            }
        }
    } elseif ($gameType === 'wordclash' && !empty($room['game_state'])) {
        $state = json_decode($room['game_state'], true);
        if (is_array($state)) {
            $phase = (string) ($state['phase'] ?? '');
            $shouldRevealSecret = in_array($phase, ['intermission', 'game_over'], true)
                || !empty($state['game_over']);

            if (!$shouldRevealSecret) {
                unset($state['secret_word']);
            }

            $room['game_state'] = json_encode($state, JSON_UNESCAPED_UNICODE);
        }
    } elseif ($gameType === 'wordclash_party' && !empty($room['game_state'])) {
        $state = json_decode($room['game_state'], true);
        if (is_array($state)) {
            $phase = (string) ($state['phase'] ?? '');
            $myId = (string) $user['id'];
            $leaderId = (string) ($state['leader_id'] ?? '');
            $shouldRevealSecret = in_array($phase, ['intermission', 'game_over'], true)
                || !empty($state['game_over']);

            if (!$shouldRevealSecret) {
                unset($state['secret_word']);
            }

            if (!($phase === 'leader_choose' && $myId === $leaderId)) {
                unset($state['candidate_words']);
            }

            if ($phase === 'playing' && $myId !== $leaderId && isset($state['guesses']) && is_array($state['guesses'])) {
                $state['guesses'] = array_key_exists($myId, $state['guesses'])
                    ? [$myId => $state['guesses'][$myId]]
                    : [];
            }

            $room['game_state'] = json_encode($state, JSON_UNESCAPED_UNICODE);
        }
    } elseif ($gameType === 'durak' && !empty($room['game_state'])) {
        $state = json_decode($room['game_state'], true);
        if (is_array($state)) {
            require_once __DIR__ . '/../games/durak.php';
            if (function_exists('durakBuildPlayerProjection')) {
                $room['game_state'] = json_encode(durakBuildPlayerProjection($state, $user['id']), JSON_UNESCAPED_UNICODE);
            }
        }
    } elseif ($gameType === 'minesweeper_br' && !empty($room['game_state'])) {
        $state = json_decode($room['game_state'], true);
        if (is_array($state)) {
            require_once __DIR__ . '/../games/minesweeper_br.php';
            if (function_exists('minesweeperBuildPlayerProjection')) {
                $room['game_state'] = json_encode(minesweeperBuildPlayerProjection($state, $user['id']), JSON_UNESCAPED_UNICODE);
            }
        }
    }

    echo json_encode([
        'status' => 'in_room',
        ...(function_exists('moodRealtimeKey') && ($wsKey = moodRealtimeKey())
            ? ['ws_ticket' => moodSign('sub', (int)$room['id'], (int)$user['id'], $wsKey)] : []),
        ...($botNextDueMs > 0 ? ['bot_next_due_ms' => $botNextDueMs] : []),
        ...($botActed ? ['bot_acted' => true] : []),
        'user' => normalize_current_user_fields($user),
        'room' => $room,
        'players' => $players,
        'is_host' => $room['is_host'],
        'notifications' => $notifs,
        'events' => $events,
        'new_achievements' => $newAchievements,
        'favorites' => $favorites // NEW
    ]);
}

function cleanupOldRooms($pdo)
{
    if (rand(1, 20) !== 1)
        return; // 5% chance to run
    try {
        // 1. Delete old rooms (assuming FK Cascade might not exist)
        // We use a multi-table delete or just delete orphans after.
        // Let's delete rooms, then delete orphans.

        $pdo->exec("DELETE FROM rooms WHERE created_at < (NOW() - INTERVAL 24 HOUR)");

        // 2. Delete orphaned room_players (where room_id no longer exists)
        // This ensures bots (and humans) are removed from the mapping table if the room is gone.
        $pdo->exec("DELETE FROM room_players WHERE room_id NOT IN (SELECT id FROM rooms)");
        $pdo->exec("DELETE FROM public_rooms WHERE room_id NOT IN (SELECT id FROM rooms)");

    } catch (Exception $e) {
        // Ignore cleanup errors
    }
}

function action_set_room_voice_mode($pdo, $user, $data)
{
    ensureVoiceWave1Schema($pdo);
    $driver = '';
    if (method_exists($pdo, 'getAttribute')) {
        try {
            $driver = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $e) {
            $driver = '';
        }
    }

    $explicitError = null;
    try {
        $pdo->beginTransaction();

        if ($driver === 'sqlite') {
            $rStmt = $pdo->prepare("
                SELECT r.*, rp.is_host
                FROM room_players rp
                JOIN rooms r ON r.id = rp.room_id
                WHERE rp.user_id = ?
                ORDER BY rp.id DESC
                LIMIT 1
            ");
            $rStmt->execute([$user['id']]);
            $room = $rStmt->fetch();
        } else {
            $room = lockRoomForRosterMutation($pdo, $user['id']);
        }

        if (!$room) {
            $pdo->rollBack();
            $explicitError = 'Вы не находитесь в комнате';
            sendError($explicitError);
            return;
        }
        if (!(int) ($room['is_host'] ?? 0)) {
            $pdo->rollBack();
            $explicitError = 'Только хост может менять режим общения';
            sendError($explicitError);
            return;
        }

        $roomId = (int) $room['id'];
        $hasCallUrl = array_key_exists('voice_call_url', $data);
        $rawMode = $data['voice_mode'] ?? ($room['voice_mode'] ?? 'ptt');
        $validated = moodonValidateRoomVoiceSettings(
            $rawMode,
            $hasCallUrl,
            $hasCallUrl ? $data['voice_call_url'] : null,
            isset($room['voice_call_url']) ? (string) $room['voice_call_url'] : null
        );

        if (!$validated['ok']) {
            $pdo->rollBack();
            $explicitError = (string) $validated['message'];
            sendError($explicitError);
            return;
        }

        $currentMode = strtolower(trim((string) ($room['voice_mode'] ?? 'ptt')));
        $currentUrl = isset($room['voice_call_url']) ? trim((string) $room['voice_call_url']) : '';
        $currentUrl = $currentUrl !== '' ? $currentUrl : null;
        $nextMode = strtolower(trim((string) $validated['voice_mode']));
        $nextUrl = $validated['voice_call_url'] !== null ? trim((string) $validated['voice_call_url']) : null;
        $nextUrl = $nextUrl !== '' ? $nextUrl : null;

        if ($currentMode === $nextMode && ($nextMode !== 'tg' || $currentUrl === $nextUrl)) {
            $pdo->commit();
            echo json_encode([
                'status' => 'ok',
                'room_id' => $roomId,
                'voice_mode' => $currentMode,
                'voice_call_url' => $currentUrl,
                'unchanged' => true,
            ]);
            return;
        }

        $pdo->prepare("UPDATE rooms SET voice_mode = ?, voice_call_url = ? WHERE id = ?")
            ->execute([$validated['voice_mode'], $validated['voice_call_url'], $roomId]);

        $pdo->commit();

        logRoomLifecycle('room_voice_mode_updated', [
            'room_id' => $roomId,
            'room_code' => $room['room_code'] ?? null,
            'actor_user_id' => (int) $user['id'],
            'voice_mode' => $validated['voice_mode'],
            'has_voice_call_url' => $validated['voice_call_url'] !== null ? 1 : 0,
        ], 'Room voice mode updated');

        echo json_encode([
            'status' => 'ok',
            'room_id' => $roomId,
            'voice_mode' => $validated['voice_mode'],
            'voice_call_url' => $validated['voice_call_url'],
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($explicitError !== null) {
            throw $e;
        }
        TelegramLogger::log("Set Room Voice Mode Error", ['error' => $e->getMessage(), 'user_id' => $user['id']]);
        sendError('Не удалось обновить режим общения');
    }
}

function action_update_room_settings($pdo, $user, $data)
{
    $hasVoiceModeParam = array_key_exists('voice_mode', $data);
    $hasVoiceCallUrlParam = array_key_exists('voice_call_url', $data);
    if ($hasVoiceModeParam || $hasVoiceCallUrlParam) {
        ensureVoiceWave1Schema($pdo);
    }

    $driver = '';
    if (method_exists($pdo, 'getAttribute')) {
        try {
            $driver = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $e) {
            $driver = '';
        }
    }

    $validationError = null;
    try {
        $pdo->beginTransaction();

        if ($driver === 'sqlite') {
            $rStmt = $pdo->prepare("
                SELECT r.*, rp.is_host
                FROM room_players rp
                JOIN rooms r ON r.id = rp.room_id
                WHERE rp.user_id = ?
                ORDER BY rp.id DESC
                LIMIT 1
            ");
            $rStmt->execute([$user['id']]);
            $room = $rStmt->fetch();
        } else {
            $room = lockRoomForRosterMutation($pdo, $user['id']);
        }
        if (!$room) {
            $pdo->rollBack();
            sendError('No room');
        }
        if (!(int) ($room['is_host'] ?? 0)) {
            $pdo->rollBack();
            sendError('Not host');
        }
        if (!isRoomWaitingState($room)) {
            $pdo->rollBack();
            sendError('Настройки комнаты доступны только до старта игры');
        }

        $roomId = (int) $room['id'];
        $newPasswordHash = $room['password'] ?? null;
        $passwordChanged = false;

        $removePassRaw = $data['remove_password'] ?? null;
        $shouldRemovePass = is_bool($removePassRaw)
            ? $removePassRaw
            : in_array(strtolower(trim((string) $removePassRaw)), ['1', 'true', 'yes', 'on'], true);

        if ($shouldRemovePass) {
            $newPasswordHash = null;
            $passwordChanged = true;
        } elseif (array_key_exists('password', $data) && trim((string) $data['password']) !== '') {
            $plainPass = (string) $data['password'];
            if (mb_strlen($plainPass) > 64) {
                $plainPass = mb_substr($plainPass, 0, 64);
            }
            $newPasswordHash = password_hash($plainPass, PASSWORD_DEFAULT);
            $passwordChanged = true;
        }

        $updatedGameType = (string) ($room['game_type'] ?? 'lobby');
        $gameTypeChanged = false;
        if (array_key_exists('game_type', $data)) {
            $normalizedGame = normalizeRequestedRoomGameType($data['game_type']);
            if ($normalizedGame !== null && $normalizedGame !== $updatedGameType) {
                $updatedGameType = $normalizedGame;
                $gameTypeChanged = true;
            }
        }

        if ($passwordChanged && $gameTypeChanged) {
            $pdo->prepare("UPDATE rooms SET password = ?, game_type = ? WHERE id = ?")
                ->execute([$newPasswordHash, $updatedGameType, $roomId]);
        } elseif ($passwordChanged) {
            $pdo->prepare("UPDATE rooms SET password = ? WHERE id = ?")
                ->execute([$newPasswordHash, $roomId]);
        } elseif ($gameTypeChanged) {
            $pdo->prepare("UPDATE rooms SET game_type = ? WHERE id = ?")
                ->execute([$updatedGameType, $roomId]);
        }

        $updatedVoiceMode = moodonNormalizeStoredVoiceMode($room['voice_mode'] ?? 'ptt');
        $updatedVoiceCallUrl = moodonNormalizeStoredVoiceCallUrl($room['voice_call_url'] ?? null);
        if ($hasVoiceModeParam || $hasVoiceCallUrlParam) {
            $voiceValidated = moodonValidateRoomVoiceSettings(
                $hasVoiceModeParam ? $data['voice_mode'] : $updatedVoiceMode,
                $hasVoiceCallUrlParam,
                $hasVoiceCallUrlParam ? $data['voice_call_url'] : null,
                $updatedVoiceCallUrl
            );
            if (!$voiceValidated['ok']) {
                $pdo->rollBack();
                $validationError = (string) $voiceValidated['message'];
                sendError($validationError);
                return;
            }
            $updatedVoiceMode = $voiceValidated['voice_mode'];
            $updatedVoiceCallUrl = $voiceValidated['voice_call_url'];
            $pdo->prepare("UPDATE rooms SET voice_mode = ?, voice_call_url = ? WHERE id = ?")
                ->execute([$updatedVoiceMode, $updatedVoiceCallUrl, $roomId]);
        }

        $trimmedBots = 0;
        if ($gameTypeChanged) {
            if (roomPlayersHasIsReadyColumn($pdo)) {
                $pdo->prepare("UPDATE room_players SET is_ready = 0 WHERE room_id = ? AND is_host = 0 AND is_bot = 0")
                    ->execute([$roomId]);
            }
            $trimmedBots = moodonTrimBotsForGame($pdo, $roomId, $updatedGameType);
        }

        // Load existing public_rooms metadata if present
        $existingPr = null;
        try {
            $prStmt = $pdo->prepare("SELECT title, description, visibility FROM public_rooms WHERE room_id = ? LIMIT 1");
            $prStmt->execute([$roomId]);
            $existingPr = $prStmt->fetch() ?: null;
        } catch (Throwable $e) {
            $existingPr = null;
        }

        $existingPublic = (($existingPr['visibility'] ?? '') === 'public');
        $existingRawTitle = trim((string) ($existingPr['title'] ?? ''));
        $existingTitle = ($existingRawTitle !== '' && $existingRawTitle !== 'Открытая комната' && $existingRawTitle !== 'Party Game')
            ? $existingRawTitle
            : '';

        $hasTitleParam = array_key_exists('title', $data);
        $customTitle = $hasTitleParam ? sanitize_public_text($data['title'], 60) : $existingTitle;

        $hasPublicParam = array_key_exists('is_public', $data);
        if ($hasPublicParam) {
            $rawPublic = $data['is_public'];
            $isPublic = is_bool($rawPublic)
                ? $rawPublic
                : in_array(strtolower(trim((string) $rawPublic)), ['1', 'true', 'yes', 'on'], true);
        } else {
            $isPublic = $existingPublic;
        }

        if ($hasTitleParam || $hasPublicParam) {
            if ($isPublic) {
                $storedTitle = $customTitle !== '' ? $customTitle : 'Открытая комната';
                $storedDesc = (string) ($existingPr['description'] ?? '');
                $pdo->prepare("
                    INSERT INTO public_rooms (room_id, title, description, visibility)
                    VALUES (?, ?, ?, 'public')
                    ON DUPLICATE KEY UPDATE title = VALUES(title), visibility = 'public'
                ")->execute([$roomId, $storedTitle, $storedDesc]);
            } elseif ($customTitle !== '') {
                $storedDesc = (string) ($existingPr['description'] ?? '');
                try {
                    $pdo->prepare("
                        INSERT INTO public_rooms (room_id, title, description, visibility)
                        VALUES (?, ?, ?, 'private')
                        ON DUPLICATE KEY UPDATE title = VALUES(title), visibility = 'private'
                    ")->execute([$roomId, $customTitle, $storedDesc]);
                } catch (PDOException $e) {
                    // Fallback if visibility column is ENUM('public', 'friends_only')
                    $pdo->prepare("
                        INSERT INTO public_rooms (room_id, title, description, visibility)
                        VALUES (?, ?, ?, 'friends_only')
                        ON DUPLICATE KEY UPDATE title = VALUES(title), visibility = 'friends_only'
                    ")->execute([$roomId, $customTitle, $storedDesc]);
                }
            } else {
                $pdo->prepare("DELETE FROM public_rooms WHERE room_id = ?")->execute([$roomId]);
            }
        }

        $pdo->commit();

        $updatedRoom = array_merge($room, [
            'password' => $newPasswordHash,
            'game_type' => $updatedGameType,
        ]);
        $inviteToken = buildRoomInviteToken($updatedRoom);

        logRoomLifecycle('room_settings_updated', [
            'room_id' => $roomId,
            'room_code' => $room['room_code'] ?? null,
            'actor_user_id' => (int) $user['id'],
            'has_password' => !empty($newPasswordHash) ? 1 : 0,
            'is_public' => $isPublic ? 1 : 0,
            'has_custom_title' => $customTitle !== '' ? 1 : 0,
            'game_type' => $updatedGameType,
        ], 'Room settings updated');
        syncRoomInviteCardsDeferred($pdo, $roomId);

        echo json_encode([
            'status' => 'ok',
            'room_id' => $roomId,
            'room_code' => (string) $room['room_code'],
            'has_password' => !empty($newPasswordHash),
            'is_public' => $isPublic,
            'custom_title' => $customTitle,
            'game_type' => $updatedGameType,
            'voice_mode' => $updatedVoiceMode,
            'voice_call_url' => $updatedVoiceCallUrl,
            'trimmed_bots' => $trimmedBots,
            'invite_token' => $inviteToken,
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($validationError !== null) {
            throw $e;
        }
        TelegramLogger::log("Update Room Settings Error", ['error' => $e->getMessage(), 'user_id' => $user['id']]);
        sendError('Не удалось сохранить настройки комнаты');
    }
}

// === PUBLIC ROOMS ===

function action_make_room_public($pdo, $user, $data)
{
    $room = getRoom($user['id']);
    if (!$room || !$room['is_host'])
        sendError('Not host');
    if (!isRoomWaitingState($room))
        sendError('Публичной может быть только waiting-комната');

    $counts = getRoomPlayerCounts($pdo, $room['id']);
    if ($counts['active_humans'] <= 0)
        sendError('Для публичной комнаты нужен активный хост');

    $title = trim($data['title'] ?? 'Party Game');
    $desc = trim($data['description'] ?? '');
    $visibility = $data['visibility'] ?? 'public'; // public, friends_only

    if (mb_strlen($title) > 64)
        $title = mb_substr($title, 0, 64);
    if (mb_strlen($desc) > 255)
        $desc = mb_substr($desc, 0, 255);

    try {
        $stmt = $pdo->prepare("INSERT INTO public_rooms (room_id, title, description, visibility) VALUES (?, ?, ?, ?) 
                               ON DUPLICATE KEY UPDATE title=VALUES(title), description=VALUES(description), visibility=VALUES(visibility)");
        $stmt->execute([$room['id'], $title, $desc, $visibility]);

        echo json_encode(['status' => 'ok']);
    } catch (Exception $e) {
        TelegramLogger::log("Make Public Error", ['error' => $e->getMessage()]);
        sendError('Database Error');
    }
}

function getRoomGameMetaServer(string $gameType): array
{
    static $map = [
        'bunker' => ['name' => 'Бункер', 'min' => 4, 'max' => 16],
        'brainbattle' => ['name' => 'Мозговая Битва', 'min' => 1, 'max' => 16],
        'partybattle' => ['name' => 'Party Battle', 'min' => 3, 'max' => 16],
        'tictactoe_ultimate' => ['name' => 'Крестики-нолики Ultimate', 'min' => 2, 'max' => 2],
        'blokus' => ['name' => 'Blokus', 'min' => 2, 'max' => 4],
        'wordclash' => ['name' => 'Битва Слов', 'min' => 1, 'max' => 8],
        'wordclash_party' => ['name' => 'Загадай слово', 'min' => 2, 'max' => 8],
        'durak' => ['name' => 'Дурак', 'min' => 2, 'max' => 5],
        'tictactoe' => ['name' => 'Крестики-Нолики', 'min' => 2, 'max' => 2],
        'spyfall' => ['name' => 'Шпион', 'min' => 3, 'max' => 10],
        'minesweeper_br' => ['name' => 'Сапёр Battle Royale', 'min' => 1, 'max' => 8],
        'backgammon_game' => ['name' => 'Длинные Нарды', 'min' => 2, 'max' => 2],
        'lobby' => ['name' => 'Выбор игры', 'min' => 2, 'max' => 16],
    ];
    return $map[$gameType] ?? ['name' => 'Игра', 'min' => 2, 'max' => 16];
}

function fetchEnrichedPublicRooms($pdo, array $user, ?string $filterGameType = null, bool $excludePassword = false): array
{
    $stmt = $pdo->query("
        SELECT pr.id, pr.room_id, pr.title, pr.description, pr.visibility,
               r.game_type, r.room_code,
               CASE WHEN r.password IS NULL OR r.password = '' THEN 0 ELSE 1 END as has_password,
               COUNT(rp_count.user_id) as players_count,
               u.photo_url as host_avatar, u.first_name as host_name,
               COALESCE(host_rp.last_active, r.created_at) as host_last_active
        FROM public_rooms pr
        JOIN rooms r ON r.id = pr.room_id
        JOIN room_players host_rp ON host_rp.room_id = r.id AND host_rp.user_id = r.host_user_id AND host_rp.is_host = 1
        LEFT JOIN room_players rp_count ON rp_count.room_id = r.id
        JOIN users u ON u.id = host_rp.user_id
        WHERE r.status = 'waiting' 
        AND pr.visibility = 'public'
        AND u.is_bot = 0
        AND COALESCE(host_rp.last_active, r.created_at) > (NOW() - INTERVAL 10 MINUTE)
        GROUP BY pr.id, pr.room_id, pr.title, pr.description, pr.visibility,
                 r.game_type, r.room_code, r.password, u.photo_url, u.first_name,
                 host_rp.last_active, r.created_at
        ORDER BY players_count DESC, host_last_active DESC, pr.id DESC
        LIMIT 30
    ");
    $rawRooms = normalize_user_public_list($stmt->fetchAll() ?: []);

    $filtered = [];
    $roomIds = [];
    foreach ($rawRooms as $row) {
        if (($row['visibility'] ?? '') !== 'public') {
            continue;
        }
        $gameType = (string) ($row['game_type'] ?? 'lobby');
        $meta = getRoomGameMetaServer($gameType);
        $maxPlayers = min(16, (int) $meta['max']);
        $playersCount = (int) ($row['players_count'] ?? 0);
        if ($playersCount >= $maxPlayers) {
            continue;
        }
        $hasPassword = ((int) ($row['has_password'] ?? 0)) === 1;
        if ($excludePassword && $hasPassword) {
            continue;
        }
        if ($filterGameType !== null && $filterGameType !== '' && $filterGameType !== 'lobby' && $gameType !== $filterGameType) {
            continue;
        }

        $row['room_id'] = (int) ($row['room_id'] ?? 0);
        $row['players_count'] = $playersCount;
        $row['has_password'] = $hasPassword;
        $row['min_players'] = (int) $meta['min'];
        $row['max_players'] = $maxPlayers;
        $filtered[] = $row;
        if ($row['room_id'] > 0) {
            $roomIds[] = $row['room_id'];
        }
    }

    if (empty($filtered)) {
        return [];
    }

    $currentUserId = (int) ($user['id'] ?? 0);
    $friendIdsSet = [];
    if ($currentUserId > 0) {
        try {
            $fStmt = $pdo->prepare("
                SELECT CASE WHEN user_id = ? THEN friend_id ELSE user_id END AS friend_uid
                FROM friendships
                WHERE status = 'accepted' AND (user_id = ? OR friend_id = ?)
            ");
            $fStmt->execute([$currentUserId, $currentUserId, $currentUserId]);
            foreach (($fStmt->fetchAll() ?: []) as $fRow) {
                $fid = (int) ($fRow['friend_uid'] ?? ($fRow[0] ?? 0));
                if ($fid > 0 && $fid !== $currentUserId) {
                    $friendIdsSet[$fid] = true;
                }
            }
        } catch (Throwable $e) {
            $friendIdsSet = [];
        }
    }

    $playersByRoom = [];
    if (!empty($roomIds)) {
        try {
            $placeholders = implode(',', array_fill(0, count($roomIds), '?'));
            $pStmt = $pdo->prepare("
                SELECT rp.room_id, u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, rp.is_host, rp.is_bot
                FROM room_players rp
                JOIN users u ON u.id = rp.user_id
                WHERE rp.room_id IN ($placeholders)
                ORDER BY rp.room_id ASC, rp.is_host DESC, rp.id ASC
            ");
            $pStmt->execute($roomIds);
            foreach (($pStmt->fetchAll() ?: []) as $pRow) {
                $rid = (int) ($pRow['room_id'] ?? 0);
                if ($rid > 0) {
                    $playersByRoom[$rid][] = $pRow;
                }
            }
        } catch (Throwable $e) {
            $playersByRoom = [];
        }
    }

    foreach ($filtered as &$room) {
        $rid = (int) $room['room_id'];
        $roomPlayers = $playersByRoom[$rid] ?? [];
        $preview = [];
        $friendNames = [];

        foreach ($roomPlayers as $pRow) {
            $pid = (int) ($pRow['id'] ?? 0);
            $displayName = sanitize_display_name(
                $pRow['custom_name'] ?? '',
                '',
                $pRow['first_name'] ?? '',
                !empty($pRow['is_bot']) ? 'Бот' : 'Игрок'
            );
            if (count($preview) < 4) {
                $preview[] = [
                    'id' => $pid,
                    'display_name' => $displayName,
                    'photo_url' => (string) ($pRow['photo_url'] ?? ''),
                    'custom_avatar' => (string) ($pRow['custom_avatar'] ?? ''),
                    'is_host' => (int) ($pRow['is_host'] ?? 0),
                    'is_bot' => (int) ($pRow['is_bot'] ?? 0),
                ];
            }
            if ($pid > 0 && isset($friendIdsSet[$pid]) && empty($pRow['is_bot'])) {
                $friendNames[] = $displayName;
            }
        }

        $room['players_preview'] = $preview;
        $room['friend_names'] = array_values(array_unique($friendNames));
        $room['has_friend'] = !empty($room['friend_names']);
    }
    unset($room);

    usort($filtered, static function (array $a, array $b): int {
        $friendDiff = ($b['has_friend'] ? 1 : 0) <=> ($a['has_friend'] ? 1 : 0);
        if ($friendDiff !== 0) {
            return $friendDiff;
        }

        $aNeeded = max(0, ((int) $a['min_players']) - ((int) $a['players_count']));
        $bNeeded = max(0, ((int) $b['min_players']) - ((int) $b['players_count']));
        $aNearStart = ($aNeeded <= 2) ? 1 : 0;
        $bNearStart = ($bNeeded <= 2) ? 1 : 0;
        if ($aNearStart !== $bNearStart) {
            return $bNearStart <=> $aNearStart;
        }

        if ($aNearStart === 1 && $aNeeded !== $bNeeded) {
            return $aNeeded <=> $bNeeded;
        }

        $countDiff = ((int) $b['players_count']) <=> ((int) $a['players_count']);
        if ($countDiff !== 0) {
            return $countDiff;
        }

        $timeDiff = strcmp((string) ($b['host_last_active'] ?? ''), (string) ($a['host_last_active'] ?? ''));
        if ($timeDiff !== 0) {
            return $timeDiff;
        }

        return ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
    });

    return array_slice($filtered, 0, 20);
}

function action_get_public_rooms($pdo, $user, $data)
{
    $rooms = fetchEnrichedPublicRooms($pdo, $user);
    echo json_encode(['status' => 'ok', 'rooms' => $rooms]);
}

function action_quick_play($pdo, $user, $data)
{
    cleanupOldRooms($pdo);
    $requestedGameType = normalizeRequestedRoomGameType($data['game_type'] ?? null);
    $filterGameType = ($requestedGameType !== null && $requestedGameType !== 'lobby') ? $requestedGameType : null;

    $candidates = fetchEnrichedPublicRooms($pdo, $user, $filterGameType, true);
    foreach ($candidates as $candidate) {
        $roomCode = (string) ($candidate['room_code'] ?? '');
        if ($roomCode === '') {
            continue;
        }
        try {
            $pdo->beginTransaction();
            $result = performRoomJoin($pdo, $user, $roomCode, '', '');
            $pdo->commit();

            $room = $result['room'];
            $updatedCounts = $result['counts'];
            logRoomLifecycle($result['lifecycle_action'], [
                'room_id' => (int) $room['id'],
                'room_code' => $result['room_code'],
                'actor_user_id' => (int) $user['id'],
                'host_user_id' => (int) $room['host_user_id'],
                'status' => $room['status'],
                'players_total' => $updatedCounts['total_players'],
                'humans_total' => $updatedCounts['human_players'],
                'source' => 'quick_play',
            ], 'Quick play joined open room');
            syncRoomInviteCardsDeferred($pdo, (int) $room['id']);

            echo json_encode([
                'status' => 'ok',
                'mode' => 'joined',
                'room_code' => $result['room_code'],
                'room_id' => (int) $room['id'],
                'game_type' => (string) ($room['game_type'] ?? 'lobby'),
                'invite_token' => buildRoomInviteToken($room),
            ]);
            return;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            continue;
        }
    }

    // No suitable open room without password: create a new public room immediately
    $createGameType = $filterGameType ?? 'bunker';
    $meta = getRoomGameMetaServer($createGameType);
    $publicTitle = 'Открытый стол · ' . $meta['name'];

    try {
        $pdo->beginTransaction();

        $userLockStmt = $pdo->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE");
        $userLockStmt->execute([$user['id']]);

        clearUserRooms($pdo, $user['id']);

        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $ipHash = ($ip && defined('IP_SALT')) ? hash('sha256', $ip . IP_SALT) : null;

        $roomStmt = $pdo->prepare("INSERT INTO rooms (room_code, host_user_id, password, ip_hash, game_type) VALUES (?, ?, ?, ?, ?)");
        $rid = null;
        $code = '';
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $code = generateAvailableRoomCode($pdo);
            try {
                $roomStmt->execute([$code, $user['id'], null, $ipHash, $createGameType]);
                $rid = $pdo->lastInsertId();
                break;
            } catch (PDOException $e) {
                if (isDuplicateKeyException($e)) {
                    continue;
                }
                throw $e;
            }
        }
        if (!$rid) {
            throw new RuntimeException('Unable to create public room with a unique code');
        }

        $pdo->prepare("INSERT INTO room_players (room_id, user_id, is_host) VALUES (?, ?, 1)")
            ->execute([$rid, $user['id']]);

        $pdo->prepare("
            INSERT INTO public_rooms (room_id, title, description, visibility)
            VALUES (?, ?, '', 'public')
            ON DUPLICATE KEY UPDATE title = VALUES(title), visibility = 'public'
        ")->execute([$rid, $publicTitle]);

        $pdo->commit();

        $inviteToken = buildRoomInviteToken([
            'id' => (int) $rid,
            'room_code' => $code,
            'password' => null,
        ]);

        logRoomLifecycle('created_public_quick_play', [
            'room_id' => (int) $rid,
            'room_code' => $code,
            'actor_user_id' => (int) $user['id'],
            'host_user_id' => (int) $user['id'],
            'game_type' => $createGameType,
            'status' => 'waiting',
        ], 'Quick play created public room');
        recordGamificationEvent($pdo, (int) $user['id'], 'room_created', 'room', $rid, [
            'room_code' => $code,
            'has_password' => 0,
            'quick_play' => 1,
        ]);

        echo json_encode([
            'status' => 'ok',
            'mode' => 'created_public',
            'room_code' => $code,
            'room_id' => (int) $rid,
            'game_type' => $createGameType,
            'invite_token' => $inviteToken,
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        TelegramLogger::log("Quick Play Error", ['error' => $e->getMessage(), 'user_id' => $user['id']]);
        sendError('Не удалось подобрать стол');
    }
}

function action_get_local_rooms($pdo, $user, $data)
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';

    if (!$ip || !defined('IP_SALT')) {
        echo json_encode(['status' => 'ok', 'rooms' => []]);
        return;
    }

    $ipHash = hash('sha256', $ip . IP_SALT);

    // Get rooms created with Same IP Hash
    // AND specify status=waiting
    // AND specify not locked/private? (Maybe allow private too if they have password)
    // AND limit to recent? (already handled by creating_at cleanup)

    $stmt = $pdo->prepare("
        SELECT r.room_code, r.game_type, r.game_state,
               CASE WHEN r.password IS NULL OR r.password = '' THEN 0 ELSE 1 END as has_password,
               (SELECT COUNT(*) FROM room_players WHERE room_id = r.id) as players_count,
               u.photo_url as host_avatar, u.first_name as host_name,
               COALESCE(host_rp.last_active, r.created_at) as host_last_active
        FROM rooms r
        JOIN room_players host_rp ON host_rp.room_id = r.id AND host_rp.user_id = r.host_user_id AND host_rp.is_host = 1
        JOIN users u ON u.id = host_rp.user_id
        WHERE r.ip_hash = ? 
        AND r.status = 'waiting'
        AND u.is_bot = 0
        AND COALESCE(host_rp.last_active, r.created_at) > (NOW() - INTERVAL 10 MINUTE)
        ORDER BY players_count DESC, host_last_active DESC, r.id DESC
        LIMIT 10
    ");
    $stmt->execute([$ipHash]);
    $rooms = normalize_user_public_list($stmt->fetchAll());

    echo json_encode(['status' => 'ok', 'rooms' => $rooms]);
}
