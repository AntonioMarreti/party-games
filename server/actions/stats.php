<?php

require_once __DIR__ . '/../lib/gamification.php';
require_once __DIR__ . '/../lib/company_streak.php';

// === GAME HISTORY & STATS ===

function isGameFinishedState(string $gameType, array $state): bool
{
    if (!empty($state['stats_recorded'])) {
        return true;
    }

    $phase = (string) ($state['phase'] ?? '');
    $status = (string) ($state['status'] ?? '');
    $finished = !empty($state['finished']) || !empty($state['game_over']);

    switch ($gameType) {
        case 'bunker':
            return $phase === 'outro';
        case 'spyfall':
        case 'spy':
            return $phase === 'results';
        case 'wordclash':
        case 'wordclash_party':
            return $phase === 'game_over' || $finished;
        case 'brainbattle':
            return $phase === 'finished' || $status === 'finished';
        case 'partybattle':
            return $phase === 'finished';
        case 'minesweeper_br':
        case 'blokus':
        case 'backgammon_game':
            return $status === 'finished';
        case 'tictactoe':
        case 'tictactoe_ultimate':
            return $finished || $status === 'finished';
        default:
            return in_array($phase, ['finished', 'results', 'game_over', 'outro'], true)
                || $status === 'finished'
                || $finished;
    }
}

function statsResolveAuthoritativePlayersData(string $gameType, array $state, array $validRoomUserIds): ?array
{
    if ($gameType !== 'bunker') {
        return null;
    }

    if (!isset($state['kicked_players']) || !is_array($state['kicked_players'])) {
        return null;
    }

    $kicked = array_map('strval', $state['kicked_players']);
    $data = [];
    foreach ($validRoomUserIds as $uid) {
        $isKicked = in_array((string) $uid, $kicked, true);
        $data[$uid] = [
            'user_id' => $uid,
            'rank' => $isKicked ? 2 : 1,
            'score' => 0,
        ];
    }
    return $data;
}

function action_game_finished($pdo, $user, $data)
{
    $room = null;
    $gameType = null;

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
            $pdo->rollBack();
            sendError('No room');
        }

        // Only Host can submit results to prevent cheating/spam
        if (!$room['is_host']) {
            $pdo->rollBack();
            sendError('Only host can submit results');
        }

        if (($room['game_type'] ?? '') === 'durak') {
            $pdo->rollBack();
            sendError('Durak results are server-authoritative');
        }

        if (($room['status'] ?? '') !== 'playing' || ($room['game_type'] ?? '') === 'lobby') {
            $pdo->rollBack();
            sendError('Game is not active');
        }

        $gameType = $room['game_type'] ?? '';
        $state = json_decode($room['game_state'] ?? '', true);
        if (!is_array($state)) {
            $pdo->rollBack();
            sendError('Game state is missing or invalid');
        }

        if (!isGameFinishedState($gameType, $state)) {
            $pdo->rollBack();
            sendError('Game is not finished');
        }

        if (!empty($state['stats_recorded'])) {
            $pdo->commit();
            echo json_encode(['status' => 'ok', 'already_recorded' => true]);
            return;
        }

        // Only Bunker relies on client-initiated results recording.
        // All other games record statistics authoritatively on the server during gameplay.
        if ($gameType !== 'bunker') {
            $pdo->rollBack();
            sendError('Game results are server-authoritative');
        }

        $playersData = $data['players_data'] ?? []; // Array of {user_id, rank, score, ...}

        // If sent as JSON string from client
        if (is_string($playersData)) {
            $playersData = json_decode($playersData, true) ?? [];
        }

        // Validate playersData is array
        if (!is_array($playersData) || empty($playersData)) {
            $pdo->rollBack();
            sendError('Invalid players data');
        }

        // Ensure all submitted players are legitimate participants of this room
        $roomPlayersStmt = $pdo->prepare("SELECT user_id FROM room_players WHERE room_id = ?");
        $roomPlayersStmt->execute([$room['id']]);
        $validRoomUserIds = array_map('intval', $roomPlayersStmt->fetchAll(PDO::FETCH_COLUMN));

        if (empty($validRoomUserIds)) {
            $pdo->rollBack();
            sendError('No players in room');
        }

        $authoritativeMap = statsResolveAuthoritativePlayersData($gameType, $state, $validRoomUserIds);
        if ($authoritativeMap === null) {
            $pdo->rollBack();
            sendError('Game state is missing outcome data');
        }

        $seenUserIds = [];
        foreach ($playersData as $entry) {
            if (!is_array($entry) || !isset($entry['user_id'])) {
                $pdo->rollBack();
                sendError('Invalid players data format');
            }

            $pid = (int) $entry['user_id'];
            if ($pid <= 0 || !in_array($pid, $validRoomUserIds, true)) {
                $pdo->rollBack();
                sendError('Player does not belong to this room');
            }

            if (isset($seenUserIds[$pid])) {
                $pdo->rollBack();
                sendError('Duplicate players in game results');
            }
            $seenUserIds[$pid] = true;

            $auth = $authoritativeMap[$pid];
            $clientRank = isset($entry['rank']) ? (int) $entry['rank'] : null;
            if ($clientRank !== null && $clientRank !== (int) $auth['rank']) {
                $pdo->rollBack();
                sendError('Game results do not match server state (tampered rank)');
            }

            $clientScore = isset($entry['score']) ? (int) $entry['score'] : null;
            if ($clientScore !== null && $clientScore !== 0) {
                $pdo->rollBack();
                sendError('Game results do not match server state (tampered score)');
            }
        }

        if (count($seenUserIds) !== count($validRoomUserIds)) {
            $pdo->rollBack();
            sendError('Game results do not include all room players');
        }

        // Authoritative server state is the single source of truth for recording
        $effectivePlayersData = array_values($authoritativeMap);

        $duration = max(0, min(86400, (int) ($data['duration'] ?? 0)));

        // Use Helper
        recordGameStats($pdo, $room, $effectivePlayersData, $duration);

        $state['stats_recorded'] = true;
        $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")
            ->execute([json_encode($state), $room['id']]);

        // recordGameStats already handles the duration and history.
        // We REMOVE the automatic lobby jump here to allow users to see the results screen.
        // The transition back to the lobby should be explicitly triggered by the user via 'back_to_lobby'.
        // $pdo->prepare("UPDATE rooms SET game_type = 'lobby', status = 'waiting', game_state = NULL WHERE id = ?")->execute([$room['id']]);

        $pdo->commit();
        echo json_encode(['status' => 'ok']);

    } catch (Exception $e) {
        if ($pdo->inTransaction())
            $pdo->rollBack();
        TelegramLogger::log("Game Finish Error", ['error' => $e->getMessage(), 'room' => $room['room_code'] ?? null]);
        sendError('Stats Error');
    }
}

function recordGameStats($pdo, $room, $playersData, $duration)
{
    $duration = (int) $duration;
    $room['host_user_id'] = (int) $room['host_user_id'];
    $playersData = statsNormalizePlayersData($playersData);

    if (empty($playersData)) {
        return;
    }

    $playerNames = statsLoadPlayerNames($pdo, array_column($playersData, 'user_id'));
    $winnerData = statsFindWinnerData($playersData, $playerNames);
    $historyPayload = statsBuildHistoryPayload($room, $playersData, $winnerData, $duration);
    $replayPayload = [
        'game_type' => $room['game_type'] ?? null,
        'source_room_code' => $room['room_code'] ?? null,
    ];

    // 2. Create Game History
    $stmt = $pdo->prepare("INSERT INTO game_history (room_code, game_type, host_user_id, players_count, duration_seconds) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([
        $room['room_code'],
        $room['game_type'],
        $room['host_user_id'],
        count($playersData),
        $duration
    ]);
    $gameHistoryId = $pdo->lastInsertId();

    $historyUpdates = [];
    $historyParams = [];
    if (statsColumnExists($pdo, 'game_history', 'winner_user_id')) {
        $historyUpdates[] = 'winner_user_id = ?';
        $historyParams[] = $winnerData['user_id'];
    }
    if (statsColumnExists($pdo, 'game_history', 'winner_name')) {
        $historyUpdates[] = 'winner_name = ?';
        $historyParams[] = $winnerData['name'];
    }
    if (statsColumnExists($pdo, 'game_history', 'summary_text')) {
        $historyUpdates[] = 'summary_text = ?';
        $historyParams[] = $historyPayload['summary_text'];
    }
    if (statsColumnExists($pdo, 'game_history', 'result_payload')) {
        $historyUpdates[] = 'result_payload = ?';
        $historyParams[] = statsJsonEncode($historyPayload);
    }
    if (statsColumnExists($pdo, 'game_history', 'replay_payload')) {
        $historyUpdates[] = 'replay_payload = ?';
        $historyParams[] = statsJsonEncode($replayPayload);
    }
    if ($historyUpdates) {
        $historyParams[] = $gameHistoryId;
        $pdo->prepare("UPDATE game_history SET " . implode(', ', $historyUpdates) . " WHERE id = ?")
            ->execute($historyParams);
    }

    // 3. Process Each Player
    foreach ($playersData as $pData) {
        $pid = (int) $pData['user_id'];
        $rank = (int) $pData['rank']; // 1 = winner
        $dScore = (int) ($pData['score'] ?? 0);
        $xpGained = calculateXP($rank, $dScore);
        $playerPayload = statsBuildPlayerResultPayload($pData, $playerNames, $winnerData, count($playersData), $xpGained);

        // A. Record History Player
        $columns = ['game_history_id', 'user_id', 'final_position', 'final_score'];
        $placeholders = ['?', '?', '?', '?'];
        $params = [$gameHistoryId, $pid, $rank, $dScore];
        if (statsColumnExists($pdo, 'game_history_players', 'xp_gained')) {
            $columns[] = 'xp_gained';
            $placeholders[] = '?';
            $params[] = $xpGained;
        }
        if (statsColumnExists($pdo, 'game_history_players', 'result_label')) {
            $columns[] = 'result_label';
            $placeholders[] = '?';
            $params[] = $playerPayload['result_label'];
        }
        if (statsColumnExists($pdo, 'game_history_players', 'result_payload')) {
            $columns[] = 'result_payload';
            $placeholders[] = '?';
            $params[] = statsJsonEncode($playerPayload);
        }

        $pdo->prepare("INSERT INTO game_history_players (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $placeholders) . ")")
            ->execute($params);

        // B. Update User Stats (Atomic Update)
        updateUserStats($pdo, $pid, $rank, $dScore, $gameHistoryId);

        recordGamificationEvent($pdo, $pid, 'game_finished', 'game_history', $gameHistoryId, [
            'game_type' => $room['game_type'] ?? null,
            'rank' => $rank,
            'score' => $dScore,
        ]);
        if ($rank === 1) {
            recordGamificationEvent($pdo, $pid, 'win', 'game_history', $gameHistoryId, [
                'game_type' => $room['game_type'] ?? null,
                'score' => $dScore,
            ]);
        }
    }

    TelegramLogger::logEvent('game', "Game Finished", [
        'id' => $gameHistoryId,
        'type' => $room['game_type'],
        'players' => count($playersData)
    ]);

    // 5. Trigger Achievements for ALL players
    foreach ($playersData as $pData) {
        if (function_exists('check_achievements')) {
            $context = $pData;
            $context['game_type'] = $room['game_type'];
            check_achievements($pdo, $pData['user_id'], $context);
        }
    }
}

function statsNormalizePlayersData($playersData)
{
    if (!is_array($playersData)) {
        return [];
    }

    $normalized = [];
    foreach ($playersData as $entry) {
        if (!is_array($entry) || empty($entry['user_id'])) {
            continue;
        }

        $rank = max(1, (int) ($entry['rank'] ?? $entry['final_position'] ?? 999));
        $score = (int) ($entry['score'] ?? $entry['final_score'] ?? 0);
        $normalized[] = [
            'user_id' => (int) $entry['user_id'],
            'rank' => $rank,
            'score' => $score,
        ];
    }

    usort($normalized, function ($a, $b) {
        if ($a['rank'] === $b['rank']) {
            return $b['score'] <=> $a['score'];
        }
        return $a['rank'] <=> $b['rank'];
    });

    return $normalized;
}

function statsColumnExists($pdo, $table, $column)
{
    static $cache = [];
    $allowed = ['game_history', 'game_history_players'];
    if (!in_array($table, $allowed, true)) {
        return false;
    }

    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $stmt->execute([$column]);
        $cache[$key] = (bool) $stmt->fetch();
    } catch (Exception $e) {
        $cache[$key] = false;
    }

    return $cache[$key];
}

function statsJsonEncode($value)
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function statsLoadPlayerNames($pdo, $userIds)
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    if (empty($ids)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("
        SELECT id, COALESCE(NULLIF(custom_name, ''), NULLIF(first_name, ''), username, CONCAT('Игрок ', id)) AS display_name
        FROM users
        WHERE id IN ($placeholders)
    ");
    $stmt->execute($ids);

    $names = [];
    foreach ($stmt->fetchAll() as $row) {
        $names[(int) $row['id']] = $row['display_name'];
    }

    return $names;
}

function statsFindWinnerData($playersData, $playerNames)
{
    $winner = $playersData[0] ?? null;
    if (!$winner) {
        return ['user_id' => null, 'name' => null, 'score' => 0];
    }

    $winnerId = (int) $winner['user_id'];
    return [
        'user_id' => $winnerId,
        'name' => $playerNames[$winnerId] ?? null,
        'score' => (int) ($winner['score'] ?? 0),
    ];
}

function statsBuildHistoryPayload($room, $playersData, $winnerData, $duration)
{
    $topScore = (int) ($winnerData['score'] ?? 0);
    $winnerName = $winnerData['name'] ?? null;

    return [
        'game_type' => $room['game_type'] ?? null,
        'winner_user_id' => $winnerData['user_id'] ?? null,
        'winner_name' => $winnerName,
        'top_score' => $topScore,
        'players_count' => count($playersData),
        'duration_seconds' => (int) $duration,
        'summary_text' => $winnerName
            ? "Победитель: {$winnerName} · {$topScore} очков"
            : "Итог партии · {$topScore} очков",
    ];
}

function statsBuildPlayerResultPayload($playerData, $playerNames, $winnerData, $playersCount, $xpGained)
{
    $rank = (int) ($playerData['rank'] ?? 0);
    $score = (int) ($playerData['score'] ?? 0);
    $playerId = (int) ($playerData['user_id'] ?? 0);
    $isWin = $rank === 1;
    $resultLabel = $isWin ? "Победа · {$score} очков" : "{$rank} место · {$score} очков";

    return [
        'player_user_id' => $playerId,
        'player_name' => $playerNames[$playerId] ?? null,
        'place' => $rank,
        'score' => $score,
        'xp_gained' => (int) $xpGained,
        'is_win' => $isWin,
        'winner_user_id' => $winnerData['user_id'] ?? null,
        'winner_name' => $winnerData['name'] ?? null,
        'players_count' => (int) $playersCount,
        'result_label' => $resultLabel,
    ];
}

function updateUserStats($pdo, $userId, $rank, $score, $gameId)
{
    // Get current stats (for Elo and Streak)
    $stmt = $pdo->prepare("SELECT * FROM user_statistics WHERE user_id = ?");
    $stmt->execute([(int) $userId]);
    $stats = $stmt->fetch();

    if (!$stats) {
        $pdo->prepare("INSERT IGNORE INTO user_statistics (user_id) VALUES (?)")->execute([(int) $userId]);
        $stats = ['total_wins' => 0, 'total_losses' => 0, 'win_streak' => 0, 'longest_win_streak' => 0, 'rating' => 1000, 'total_points_earned' => 0];
    }

    // Ensure rank and score are integers
    $rank = (int) $rank;
    $score = (int) $score;
    $isWin = ($rank === 1);

    // Calc New Stats - explicitly cast to int to prevent string issues
    $newWins = (int) $stats['total_wins'] + ($isWin ? 1 : 0);
    $newLosses = (int) $stats['total_losses'] + ($isWin ? 0 : 1);
    $newStreak = $isWin ? ((int) $stats['win_streak'] + 1) : 0;
    $newMaxStreak = max((int) ($stats['longest_win_streak'] ?? 0), $newStreak);

    // Use the balanced helper
    $xpGained = calculateXP($rank, $score);
    $newPoints = (int) $stats['total_points_earned'] + (int) $xpGained;

    // ELO CALCULATION (Simplified)
    // Real Elo needs opponent rating. Here we assume "Environment Rating" = 1200 or Average of room?
    // Let's use simple constant gain/loss for now to keep it robust
    $k = 32;
    $ratingChange = 0;
    if ($isWin)
        $ratingChange = $k;
    else
        $ratingChange = -$k / 2; // Lose less than win

    $newRating = max(0, (int) $stats['rating'] + $ratingChange); // No negative rating

    // UPDATE DB - all parameters explicitly cast to ensure proper types
    $sql = "UPDATE user_statistics SET 
        total_games_played = total_games_played + 1,
        total_wins = ?,
        total_losses = ?,
        win_streak = ?,
        longest_win_streak = ?,
        total_points_earned = ?,
        rating = ?
        WHERE user_id = ?";

    $pdo->prepare($sql)->execute([
        (int) $newWins,
        (int) $newLosses,
        (int) $newStreak,
        (int) $newMaxStreak,
        (int) $newPoints,
        (int) $newRating,
        (int) $userId
    ]);
}

// === LEADERBOARDS ===

function leaderboardDisplayName(array $entry): string
{
    return sanitize_display_name(
        $entry['custom_name'] ?? '',
        '',
        $entry['first_name'] ?? '',
        'Игрок'
    );
}

function leaderboardBuildWeeklyXpExpr($pdo): string
{
    $computedExpr = "(20 + CASE WHEN ghp.final_position = 1 THEN 100 WHEN ghp.final_position = 2 THEN 50 WHEN ghp.final_position = 3 THEN 20 ELSE 0 END + LEAST(150, FLOOR(GREATEST(0, COALESCE(ghp.final_score, 0)) / 10)))";
    if (statsColumnExists($pdo, 'game_history_players', 'xp_gained')) {
        return "CASE WHEN ghp.xp_gained IS NOT NULL AND ghp.xp_gained > 0 THEN ghp.xp_gained ELSE {$computedExpr} END";
    }
    return $computedExpr;
}

function leaderboardNormalizeRow(array $row, int $rank, int $currentUserId, string $period): array
{
    $allXp = (int) ($row['total_points_earned'] ?? 0);
    $allWins = (int) ($row['total_wins'] ?? 0);
    $allGames = (int) ($row['total_games_played'] ?? 0);
    $periodXp = $period === 'week' ? (int) ($row['period_xp'] ?? 0) : $allXp;
    $periodWins = $period === 'week' ? (int) ($row['period_wins'] ?? 0) : $allWins;
    $periodGames = $period === 'week' ? (int) ($row['period_games'] ?? 0) : $allGames;

    $entry = normalize_user_public_fields($row);
    $entry['id'] = (int) ($row['id'] ?? 0);
    $entry['rank'] = $rank;
    $entry['rating'] = (int) ($row['rating'] ?? 1000);
    $entry['total_points_earned'] = $allXp;
    $entry['total_wins'] = $allWins;
    $entry['total_games_played'] = $allGames;
    $entry['xp'] = $periodXp;
    $entry['wins'] = $periodWins;
    $entry['games_played'] = $periodGames;
    $entry['level'] = (int) calculateLevel($allXp);
    $entry['is_current_user'] = ($entry['id'] === $currentUserId);
    unset($entry['period_xp'], $entry['period_wins'], $entry['period_games']);

    return $entry;
}

function action_get_leaderboard($pdo, $user, $data)
{
    $myId = (int) ($user['id'] ?? 0);
    $rawScope = strtolower(trim((string) ($data['scope'] ?? $data['type'] ?? 'friends')));
    $scope = in_array($rawScope, ['friends', 'global'], true) ? $rawScope : 'friends';

    $rawPeriod = strtolower(trim((string) ($data['period'] ?? 'all')));
    $period = in_array($rawPeriod, ['week', 'all'], true) ? $rawPeriod : 'all';

    $limit = max(1, min(100, (int) ($data['limit'] ?? 50)));

    try {
        $xpExpr = $period === 'week' ? leaderboardBuildWeeklyXpExpr($pdo) : '';
        $board = [];
        $currentUserEntry = null;
        $nextRival = null;
        $friendsCount = 0;

        if ($scope === 'friends') {
            $friendsSql = "
                SELECT CASE WHEN user_id = ? THEN friend_id ELSE user_id END AS uid
                FROM friendships
                WHERE (user_id = ? OR friend_id = ?) AND status = 'accepted'
            ";
            $stmt = $pdo->prepare($friendsSql);
            $stmt->execute([$myId, $myId, $myId]);
            $friendOnlyIds = array_values(array_unique(array_filter(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []))));
            $friendOnlyIds = array_values(array_filter($friendOnlyIds, static fn($id) => $id > 0 && $id !== $myId));
            $friendsCount = count($friendOnlyIds);

            $participantIds = array_merge([$myId], $friendOnlyIds);
            $placeholders = implode(',', array_fill(0, count($participantIds), '?'));

            if ($period === 'week') {
                $sql = "
                    SELECT u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_tester, u.hide_profile_badge,
                           COALESCE(s.rating, 1000) AS rating,
                           COALESCE(s.total_wins, 0) AS total_wins,
                           COALESCE(s.total_games_played, 0) AS total_games_played,
                           COALESCE(s.total_points_earned, 0) AS total_points_earned,
                           COALESCE(w.period_xp, 0) AS period_xp,
                           COALESCE(w.period_wins, 0) AS period_wins,
                           COALESCE(w.period_games, 0) AS period_games
                    FROM users u
                    LEFT JOIN user_statistics s ON s.user_id = u.id
                    LEFT JOIN (
                        SELECT ghp.user_id,
                               SUM({$xpExpr}) AS period_xp,
                               SUM(CASE WHEN ghp.final_position = 1 THEN 1 ELSE 0 END) AS period_wins,
                               COUNT(*) AS period_games
                        FROM game_history_players ghp
                        JOIN game_history gh ON gh.id = ghp.game_history_id
                        WHERE ghp.user_id IN ($placeholders)
                          AND gh.created_at >= (NOW() - INTERVAL 7 DAY)
                        GROUP BY ghp.user_id
                    ) w ON w.user_id = u.id
                    WHERE u.id IN ($placeholders)
                    ORDER BY period_xp DESC, period_wins DESC, total_points_earned DESC, u.id ASC
                    LIMIT ?
                ";
                $stmt = $pdo->prepare($sql);
                $paramIdx = 1;
                foreach ($participantIds as $pid) {
                    $stmt->bindValue($paramIdx++, (int) $pid, PDO::PARAM_INT);
                }
                foreach ($participantIds as $pid) {
                    $stmt->bindValue($paramIdx++, (int) $pid, PDO::PARAM_INT);
                }
                $stmt->bindValue($paramIdx, $limit, PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } else {
                $sql = "
                    SELECT u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_tester, u.hide_profile_badge,
                           COALESCE(s.rating, 1000) AS rating,
                           COALESCE(s.total_wins, 0) AS total_wins,
                           COALESCE(s.total_games_played, 0) AS total_games_played,
                           COALESCE(s.total_points_earned, 0) AS total_points_earned
                    FROM users u
                    LEFT JOIN user_statistics s ON s.user_id = u.id
                    WHERE u.id IN ($placeholders)
                    ORDER BY total_points_earned DESC, total_wins DESC, u.id ASC
                    LIMIT ?
                ";
                $stmt = $pdo->prepare($sql);
                $paramIdx = 1;
                foreach ($participantIds as $pid) {
                    $stmt->bindValue($paramIdx++, (int) $pid, PDO::PARAM_INT);
                }
                $stmt->bindValue($paramIdx, $limit, PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }

            $myIndex = -1;
            foreach ($rows as $idx => $row) {
                $normalized = leaderboardNormalizeRow($row, $idx + 1, $myId, $period);
                if ($normalized['is_current_user']) {
                    $myIndex = $idx;
                    $currentUserEntry = array_merge($normalized, ['in_top_list' => true]);
                }
                $board[] = $normalized;
            }

            if ($friendsCount > 0 && $myIndex >= 0 && count($board) > 1) {
                if ($myIndex === 0) {
                    $second = $board[1];
                    $leadDelta = max(0, (int) $board[0]['xp'] - (int) $second['xp']);
                    $nextRival = [
                        'is_leader' => true,
                        'my_rank' => 1,
                        'total_participants' => count($board),
                        'lead_delta' => $leadDelta,
                        'second_name' => leaderboardDisplayName($second),
                    ];
                } else {
                    $rival = $board[$myIndex - 1];
                    $me = $board[$myIndex];
                    $xpDelta = max(0, (int) $rival['xp'] - (int) $me['xp']);
                    $winsDelta = max(0, (int) $rival['wins'] - (int) $me['wins']);
                    $rivalXp = (int) $rival['xp'];
                    $myXp = (int) $me['xp'];
                    $progressPct = $rivalXp > 0
                        ? (int) min(100, max(0, round(($myXp / $rivalXp) * 100)))
                        : 100;

                    $nextRival = [
                        'is_leader' => false,
                        'my_rank' => $myIndex + 1,
                        'total_participants' => count($board),
                        'rival_id' => (int) $rival['id'],
                        'name' => leaderboardDisplayName($rival),
                        'xp_delta' => $xpDelta,
                        'wins_delta' => $winsDelta,
                        'rival_xp' => $rivalXp,
                        'my_xp' => $myXp,
                        'progress_pct' => $progressPct,
                    ];
                }
            }
        } else {
            // Global top
            if ($period === 'week') {
                $sql = "
                    SELECT u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_tester, u.hide_profile_badge,
                           COALESCE(s.rating, 1000) AS rating,
                           COALESCE(s.total_wins, 0) AS total_wins,
                           COALESCE(s.total_games_played, 0) AS total_games_played,
                           COALESCE(s.total_points_earned, 0) AS total_points_earned,
                           w.period_xp,
                           w.period_wins,
                           w.period_games
                    FROM (
                        SELECT ghp.user_id,
                               SUM({$xpExpr}) AS period_xp,
                               SUM(CASE WHEN ghp.final_position = 1 THEN 1 ELSE 0 END) AS period_wins,
                               COUNT(*) AS period_games
                        FROM game_history_players ghp
                        JOIN game_history gh ON gh.id = ghp.game_history_id
                        WHERE gh.created_at >= (NOW() - INTERVAL 7 DAY)
                        GROUP BY ghp.user_id
                    ) w
                    JOIN users u ON u.id = w.user_id
                    LEFT JOIN user_statistics s ON s.user_id = u.id
                    WHERE u.is_hidden_in_leaderboard = 0
                      AND COALESCE(u.is_bot, 0) = 0
                    ORDER BY w.period_xp DESC, w.period_wins DESC, u.id ASC
                    LIMIT ?
                ";
                $stmt = $pdo->prepare($sql);
                $stmt->bindValue(1, $limit, PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } else {
                $sql = "
                    SELECT u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_tester, u.hide_profile_badge,
                           COALESCE(s.rating, 1000) AS rating,
                           COALESCE(s.total_wins, 0) AS total_wins,
                           COALESCE(s.total_games_played, 0) AS total_games_played,
                           COALESCE(s.total_points_earned, 0) AS total_points_earned
                    FROM user_statistics s
                    JOIN users u ON u.id = s.user_id
                    WHERE u.is_hidden_in_leaderboard = 0
                      AND COALESCE(u.is_bot, 0) = 0
                    ORDER BY s.total_points_earned DESC, s.total_wins DESC, s.user_id ASC
                    LIMIT ?
                ";
                $stmt = $pdo->prepare($sql);
                $stmt->bindValue(1, $limit, PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }

            foreach ($rows as $idx => $row) {
                $normalized = leaderboardNormalizeRow($row, $idx + 1, $myId, $period);
                if ($normalized['is_current_user']) {
                    $currentUserEntry = array_merge($normalized, ['in_top_list' => true]);
                }
                $board[] = $normalized;
            }

            // Compute current_user_entry even when outside the top-N list
            if ($currentUserEntry === null && $myId > 0) {
                try {
                    if ($period === 'week') {
                        $meStmt = $pdo->prepare("
                            SELECT u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_tester, u.hide_profile_badge,
                                   COALESCE(s.rating, 1000) AS rating,
                                   COALESCE(s.total_wins, 0) AS total_wins,
                                   COALESCE(s.total_games_played, 0) AS total_games_played,
                                   COALESCE(s.total_points_earned, 0) AS total_points_earned,
                                   COALESCE(w.period_xp, 0) AS period_xp,
                                   COALESCE(w.period_wins, 0) AS period_wins,
                                   COALESCE(w.period_games, 0) AS period_games
                            FROM users u
                            LEFT JOIN user_statistics s ON s.user_id = u.id
                            LEFT JOIN (
                                SELECT ghp.user_id,
                                       SUM({$xpExpr}) AS period_xp,
                                       SUM(CASE WHEN ghp.final_position = 1 THEN 1 ELSE 0 END) AS period_wins,
                                       COUNT(*) AS period_games
                                FROM game_history_players ghp
                                JOIN game_history gh ON gh.id = ghp.game_history_id
                                WHERE ghp.user_id = ?
                                  AND gh.created_at >= (NOW() - INTERVAL 7 DAY)
                                GROUP BY ghp.user_id
                            ) w ON w.user_id = u.id
                            WHERE u.id = ?
                            LIMIT 1
                        ");
                        $meStmt->execute([$myId, $myId]);
                        $meRow = $meStmt->fetch(PDO::FETCH_ASSOC);

                        if ($meRow) {
                            $myPeriodXp = (int) ($meRow['period_xp'] ?? 0);
                            $myPeriodWins = (int) ($meRow['period_wins'] ?? 0);
                            $rankStmt = $pdo->prepare("
                                SELECT COUNT(*) FROM (
                                    SELECT ghp.user_id,
                                           SUM({$xpExpr}) AS period_xp,
                                           SUM(CASE WHEN ghp.final_position = 1 THEN 1 ELSE 0 END) AS period_wins
                                    FROM game_history_players ghp
                                    JOIN game_history gh ON gh.id = ghp.game_history_id
                                    JOIN users u ON u.id = ghp.user_id
                                    WHERE gh.created_at >= (NOW() - INTERVAL 7 DAY)
                                      AND u.is_hidden_in_leaderboard = 0
                                      AND COALESCE(u.is_bot, 0) = 0
                                    GROUP BY ghp.user_id
                                ) ranked
                                WHERE ranked.period_xp > ?
                                   OR (ranked.period_xp = ? AND ranked.period_wins > ?)
                                   OR (ranked.period_xp = ? AND ranked.period_wins = ? AND ranked.user_id < ?)
                            ");
                            $rankStmt->execute([$myPeriodXp, $myPeriodXp, $myPeriodWins, $myPeriodXp, $myPeriodWins, $myId]);
                            $myRank = (int) ($rankStmt->fetchColumn() ?: 0) + 1;
                            $currentUserEntry = array_merge(
                                leaderboardNormalizeRow($meRow, $myRank, $myId, $period),
                                ['in_top_list' => false]
                            );
                        }
                    } else {
                        $meStmt = $pdo->prepare("
                            SELECT u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_tester, u.hide_profile_badge,
                                   COALESCE(s.rating, 1000) AS rating,
                                   COALESCE(s.total_wins, 0) AS total_wins,
                                   COALESCE(s.total_games_played, 0) AS total_games_played,
                                   COALESCE(s.total_points_earned, 0) AS total_points_earned
                            FROM users u
                            LEFT JOIN user_statistics s ON s.user_id = u.id
                            WHERE u.id = ?
                            LIMIT 1
                        ");
                        $meStmt->execute([$myId]);
                        $meRow = $meStmt->fetch(PDO::FETCH_ASSOC);

                        if ($meRow) {
                            $myXp = (int) ($meRow['total_points_earned'] ?? 0);
                            $myWins = (int) ($meRow['total_wins'] ?? 0);
                            $rankStmt = $pdo->prepare("
                                SELECT COUNT(*)
                                FROM user_statistics s
                                JOIN users u ON u.id = s.user_id
                                WHERE u.is_hidden_in_leaderboard = 0
                                  AND COALESCE(u.is_bot, 0) = 0
                                  AND (
                                      s.total_points_earned > ?
                                      OR (s.total_points_earned = ? AND s.total_wins > ?)
                                      OR (s.total_points_earned = ? AND s.total_wins = ? AND s.user_id < ?)
                                  )
                            ");
                            $rankStmt->execute([$myXp, $myXp, $myWins, $myXp, $myWins, $myId]);
                            $myRank = (int) ($rankStmt->fetchColumn() ?: 0) + 1;
                            $currentUserEntry = array_merge(
                                leaderboardNormalizeRow($meRow, $myRank, $myId, $period),
                                ['in_top_list' => false]
                            );
                        }
                    }
                } catch (Throwable $e) {
                    $currentUserEntry = null;
                }
            }
        }

        echo json_encode([
            'status' => 'ok',
            'scope' => $scope,
            'period' => $period,
            'friends_count' => $friendsCount,
            'leaderboard' => $board,
            'current_user_entry' => $currentUserEntry,
            'next_rival' => $nextRival,
        ]);

    } catch (Exception $e) {
        TelegramLogger::log("Leaderboard Error", ['error' => $e->getMessage()]);
        sendError('Database Error');
    }
}

function action_get_stats($pdo, $user, $data)
{
    $targetId = (int) ($data['user_id'] ?? $user['id']);

    $stmt = $pdo->prepare("SELECT * FROM user_statistics WHERE user_id = ?");
    $stmt->execute([$targetId]);
    $stats = $stmt->fetch();

    if (!$stats) {
        // Return empty stats if not played yet, but strictly formatted
        $stats = [
            'user_id' => $targetId,
            'total_games_played' => 0,
            'total_wins' => 0,
            'total_losses' => 0,
            'win_streak' => 0,
            'longest_win_streak' => 0,
            'rating' => 1000,
            'total_points_earned' => 0
        ];
    }

    $stats['level'] = calculateLevel($stats['total_points_earned'] ?? 0);

    // Add Achievements
    $stmt = $pdo->prepare("
        SELECT a.*, ua.unlocked_at
        FROM achievements a
        JOIN user_achievements ua ON ua.achievement_id = a.id
        WHERE ua.user_id = ?
        ORDER BY COALESCE(a.sort_order, 100), a.id
    ");
    $stmt->execute([$targetId]);
    $stats['achievements'] = $stmt->fetchAll();

    // Weekly social streak ("Серия компании")
    $stats['company_streak'] = computeCompanyWeeklyStreak($pdo, $targetId);

    echo json_encode(['status' => 'ok', 'stats' => $stats]);
}

function action_get_history($pdo, $user, $data)
{
    $targetId = (int) $user['id'];
    $limit = max(1, min(100, (int) ($data['limit'] ?? 50)));

    try {
        $historyWinnerName = statsColumnExists($pdo, 'game_history', 'winner_name')
            ? "COALESCE(NULLIF(gh.winner_name, ''), (
                       SELECT GROUP_CONCAT(COALESCE(NULLIF(u.custom_name, ''), u.first_name) SEPARATOR ', ')
                       FROM game_history_players winners
                       JOIN users u ON u.id = winners.user_id
                       WHERE winners.game_history_id = gh.id
                         AND winners.final_position = 1
                   )) AS winner_name"
            : "(
                       SELECT GROUP_CONCAT(COALESCE(NULLIF(u.custom_name, ''), u.first_name) SEPARATOR ', ')
                       FROM game_history_players winners
                       JOIN users u ON u.id = winners.user_id
                       WHERE winners.game_history_id = gh.id
                         AND winners.final_position = 1
                   ) AS winner_name";

        $optionalHistoryFields = [
            statsColumnExists($pdo, 'game_history', 'winner_user_id') ? 'gh.winner_user_id' : 'NULL AS winner_user_id',
            statsColumnExists($pdo, 'game_history', 'summary_text') ? 'gh.summary_text' : 'NULL AS summary_text',
            statsColumnExists($pdo, 'game_history', 'result_payload') ? 'gh.result_payload AS game_result_payload' : 'NULL AS game_result_payload',
            statsColumnExists($pdo, 'game_history', 'replay_payload') ? 'gh.replay_payload' : 'NULL AS replay_payload',
            statsColumnExists($pdo, 'game_history_players', 'xp_gained') ? 'ghp.xp_gained' : 'NULL AS xp_gained',
            statsColumnExists($pdo, 'game_history_players', 'result_label') ? 'ghp.result_label' : 'NULL AS result_label',
            statsColumnExists($pdo, 'game_history_players', 'result_payload') ? 'ghp.result_payload AS player_result_payload' : 'NULL AS player_result_payload',
        ];

        $stmt = $pdo->prepare("
            SELECT gh.id, gh.game_type, gh.duration_seconds, gh.created_at, gh.players_count,
                   ghp.final_position, ghp.final_score,
                   $historyWinnerName,
                   " . implode(",\n                   ", $optionalHistoryFields) . "
            FROM game_history_players ghp
            JOIN game_history gh ON gh.id = ghp.game_history_id
            WHERE ghp.user_id = ?
            ORDER BY gh.created_at DESC
            LIMIT $limit
        ");
        $stmt->execute([$targetId]);
        $history = $stmt->fetchAll();

        foreach ($history as &$item) {
            foreach (['game_result_payload', 'player_result_payload', 'replay_payload'] as $field) {
                if (!empty($item[$field]) && is_string($item[$field])) {
                    $decoded = json_decode($item[$field], true);
                    $item[$field] = is_array($decoded) ? $decoded : null;
                }
            }
            $item['participants'] = [];
            $item['friend_ids'] = [];
            $item['human_player_ids'] = [];
        }
        unset($item);

        // Batch-fetch co-players and accepted friends for all history rows (no N+1)
        $historyIds = array_values(array_unique(array_filter(array_map(
            static fn($row) => (int) ($row['id'] ?? 0),
            $history
        ))));

        if (!empty($historyIds)) {
            $friendIdsSet = [];
            try {
                $fStmt = $pdo->prepare("
                    SELECT CASE WHEN user_id = ? THEN friend_id ELSE user_id END AS friend_uid
                    FROM friendships
                    WHERE status = 'accepted' AND (user_id = ? OR friend_id = ?)
                ");
                $fStmt->execute([$targetId, $targetId, $targetId]);
                foreach (($fStmt->fetchAll() ?: []) as $fRow) {
                    $fid = (int) ($fRow['friend_uid'] ?? ($fRow[0] ?? 0));
                    if ($fid > 0 && $fid !== $targetId) {
                        $friendIdsSet[$fid] = true;
                    }
                }
            } catch (Throwable $e) {
                $friendIdsSet = [];
            }

            $participantsByHistory = [];
            try {
                $placeholders = implode(',', array_fill(0, count($historyIds), '?'));
                $pStmt = $pdo->prepare("
                    SELECT ghp.game_history_id, ghp.user_id, ghp.final_position, ghp.final_score,
                           u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_bot
                    FROM game_history_players ghp
                    LEFT JOIN users u ON u.id = ghp.user_id
                    WHERE ghp.game_history_id IN ($placeholders)
                    ORDER BY ghp.game_history_id ASC,
                             CASE WHEN ghp.final_position IS NULL OR ghp.final_position <= 0 THEN 9999 ELSE ghp.final_position END ASC,
                             ghp.user_id ASC
                ");
                $pStmt->execute($historyIds);
                foreach (($pStmt->fetchAll() ?: []) as $pRow) {
                    $hid = (int) ($pRow['game_history_id'] ?? 0);
                    if ($hid > 0) {
                        $participantsByHistory[$hid][] = $pRow;
                    }
                }
            } catch (Throwable $e) {
                $participantsByHistory = [];
            }

            foreach ($history as &$item) {
                $hid = (int) ($item['id'] ?? 0);
                $rows = $participantsByHistory[$hid] ?? [];
                $participants = [];
                $friendIds = [];
                $humanIds = [];

                foreach ($rows as $pRow) {
                    $uid = (int) ($pRow['user_id'] ?? 0);
                    $isBot = !empty($pRow['is_bot']) || $uid <= 0;
                    $isSelf = ($uid > 0 && $uid === $targetId);
                    $isFriend = (!$isBot && !$isSelf && isset($friendIdsSet[$uid]));
                    $displayName = sanitize_display_name(
                        $pRow['custom_name'] ?? '',
                        '',
                        $pRow['first_name'] ?? '',
                        $isBot ? 'Бот' : 'Игрок'
                    );

                    $participants[] = [
                        'id' => $uid,
                        'display_name' => $displayName,
                        'photo_url' => (string) ($pRow['photo_url'] ?? ''),
                        'custom_avatar' => (string) ($pRow['custom_avatar'] ?? ''),
                        'is_bot' => $isBot ? 1 : 0,
                        'is_self' => $isSelf,
                        'is_friend' => $isFriend,
                    ];

                    if (!$isBot && $uid > 0) {
                        $humanIds[] = $uid;
                        if ($isFriend) {
                            $friendIds[] = $uid;
                        }
                    }
                }

                $item['participants'] = $participants;
                $item['friend_ids'] = array_values(array_unique($friendIds));
                $item['human_player_ids'] = array_values(array_unique($humanIds));
            }
            unset($item);
        }

        echo json_encode(['status' => 'ok', 'history' => $history]);
    } catch (Exception $e) {
        TelegramLogger::log("History Error", ['error' => $e->getMessage()]);
        sendError('Database Error');
    }
}

function action_get_history_details($pdo, $user, $data)
{
    $historyId = (int) ($data['game_history_id'] ?? $data['id'] ?? 0);
    if ($historyId <= 0) {
        sendError('Invalid history ID');
    }

    $currentUserId = (int) $user['id'];

    try {
        // 1. Verify access: caller must be a participant in this game
        $checkStmt = $pdo->prepare("SELECT 1 FROM game_history_players WHERE game_history_id = ? AND user_id = ?");
        $checkStmt->execute([$historyId, $currentUserId]);
        if (!$checkStmt->fetch()) {
            sendError('Access denied', 403);
        }

        // 2. Fetch game history record
        $ghStmt = $pdo->prepare("
            SELECT id, room_code, game_type, host_user_id, players_count, duration_seconds, created_at
            FROM game_history
            WHERE id = ?
        ");
        $ghStmt->execute([$historyId]);
        $game = $ghStmt->fetch();
        if (!$game) {
            sendError('Game not found', 404);
        }

        // Optional columns check on game_history
        $optCols = [];
        foreach (['winner_user_id', 'winner_name', 'summary_text', 'result_payload'] as $col) {
            if (statsColumnExists($pdo, 'game_history', $col)) {
                $optCols[] = $col;
            }
        }
        if (!empty($optCols)) {
            $optStmt = $pdo->prepare("SELECT " . implode(', ', $optCols) . " FROM game_history WHERE id = ?");
            $optStmt->execute([$historyId]);
            $optData = $optStmt->fetch();
            if ($optData) {
                $game = array_merge($game, $optData);
                if (!empty($game['result_payload']) && is_string($game['result_payload'])) {
                    $decoded = json_decode($game['result_payload'], true);
                    $game['result_payload'] = is_array($decoded) ? $decoded : null;
                }
            }
        }

        // 3. Fetch all participants from game_history_players
        $playerOptCols = [];
        foreach (['xp_gained', 'result_label', 'result_payload'] as $col) {
            if (statsColumnExists($pdo, 'game_history_players', $col)) {
                $playerOptCols[] = 'ghp.' . $col;
            }
        }
        $extraCols = !empty($playerOptCols) ? ', ' . implode(', ', $playerOptCols) : '';

        $stmt = $pdo->prepare("
            SELECT ghp.user_id, ghp.final_position, ghp.final_score $extraCols,
                   u.id AS u_id, u.first_name, u.custom_name, u.username, u.photo_url, u.custom_avatar,
                   u.is_tester, u.hide_profile_badge, u.is_bot
            FROM game_history_players ghp
            LEFT JOIN users u ON u.id = ghp.user_id
            WHERE ghp.game_history_id = ?
            ORDER BY
                CASE WHEN ghp.final_position IS NULL OR ghp.final_position <= 0 THEN 9999 ELSE ghp.final_position END ASC,
                ghp.final_score DESC,
                ghp.user_id ASC
        ");
        $stmt->execute([$historyId]);
        $rows = $stmt->fetchAll();

        $participants = [];
        foreach ($rows as $row) {
            $pUserId = !empty($row['user_id']) ? (int) $row['user_id'] : null;
            $hasUser = !empty($row['u_id']);
            $isBot = !empty($row['is_bot']) || $pUserId === null || $pUserId < 0;

            $pData = [
                'user_id' => $pUserId,
                'has_profile' => $hasUser && !$isBot && $pUserId !== null && $pUserId > 0,
                'is_self' => ($pUserId !== null && $pUserId === $currentUserId),
                'is_bot' => $isBot ? 1 : 0,
                'final_position' => $row['final_position'] !== null ? (int) $row['final_position'] : null,
                'final_score' => (int) ($row['final_score'] ?? 0),
                'xp_gained' => isset($row['xp_gained']) && $row['xp_gained'] !== null ? (int) $row['xp_gained'] : null,
                'result_label' => $row['result_label'] ?? null,
                // User public fields for avatar and name
                'id' => $hasUser ? (int) $row['u_id'] : $pUserId,
                'first_name' => $row['first_name'] ?? null,
                'custom_name' => $row['custom_name'] ?? null,
                'username' => $row['username'] ?? null,
                'photo_url' => $row['photo_url'] ?? null,
                'custom_avatar' => $row['custom_avatar'] ?? null,
                'is_tester' => (int) ($row['is_tester'] ?? 0),
                'hide_profile_badge' => (int) ($row['hide_profile_badge'] ?? 0),
            ];

            if (!empty($row['result_payload']) && is_string($row['result_payload'])) {
                $decoded = json_decode($row['result_payload'], true);
                $pData['result_payload'] = is_array($decoded) ? $decoded : null;
            }

            $participants[] = $pData;
        }

        echo json_encode([
            'status' => 'ok',
            'game' => $game,
            'participants' => $participants
        ]);
    } catch (Exception $e) {
        TelegramLogger::log("History Details Error", ['error' => $e->getMessage()]);
        sendError('Database Error');
    }
}
