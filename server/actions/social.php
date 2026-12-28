<?php

require_once __DIR__ . '/../lib/public_app_url.php';
require_once __DIR__ . '/../lib/room_lifecycle.php';
require_once __DIR__ . '/../lib/schema_ensure.php';
require_once __DIR__ . '/../lib/company_streak.php';

// === FRIENDSHIP ACTIONS ===

function action_search_users($pdo, $user, $data) {
    $query = trim((string) ($data['query'] ?? ''));
    if (mb_strlen($query) < 2) {
        echo json_encode(['status' => 'ok', 'users' => []]);
        return;
    }

    $like = '%' . $query . '%';

    try {
        $stmt = $pdo->prepare("
            SELECT u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_tester, u.hide_profile_badge
            FROM users u
            LEFT JOIN friendships f
                ON (
                    (f.user_id = ? AND f.friend_id = u.id)
                    OR (f.user_id = u.id AND f.friend_id = ?)
                )
            WHERE u.id != ?
              AND (
                    u.first_name LIKE ?
                    OR u.custom_name LIKE ?
                    OR u.username LIKE ?
                  )
              AND (f.id IS NULL OR f.status != 'accepted')
            ORDER BY
                CASE
                    WHEN u.custom_name = ? THEN 0
                    WHEN u.first_name = ? THEN 1
                    WHEN u.custom_name LIKE ? THEN 2
                    WHEN u.first_name LIKE ? THEN 3
                    ELSE 4
                END,
                u.id DESC
            LIMIT 20
        ");
        $stmt->execute([
            $user['id'],
            $user['id'],
            $user['id'],
            $like,
            $like,
            $like,
            $query,
            $query,
            $query . '%',
            $query . '%'
        ]);

        echo json_encode(['status' => 'ok', 'users' => normalize_user_public_list($stmt->fetchAll())]);
    } catch (Exception $e) {
        TelegramLogger::logError('database', [
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'stack' => $e->getTraceAsString()
        ], [
            'user_id' => $user['id'],
            'action' => 'search_users',
            'query' => $query
        ]);
        sendError('Database Error');
    }
}

// Presentation/transport only for the two existing friendship notifications.
function social_send_friendship_notification($chatId, $event, $senderName)
{
    $name = htmlspecialchars((string) $senderName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if ($event === 'friend_request') {
        $heading = '<tg-emoji emoji-id="6021678620123077295">➕</tg-emoji> Новая заявка в друзья';
        $body = '<b>' . $name . '</b> хочет добавить тебя.';
        $legacy = "👋 <b>Боец, у тебя новая заявка в друзья!</b>\n\n👤 " . $body;
    } elseif ($event === 'friend_accepted') {
        $heading = '<tg-emoji emoji-id="6023940002008799618">👍</tg-emoji> Заявка принята';
        $body = '<b>' . $name . '</b> принял(а) твою заявку в друзья.';
        $leaderboard = 'Теперь вы можете видеть друг друга в таблице лидеров друзей!';
        $legacy = "✅ <b>Ура! Новая дружба!</b>\n\n👤 " . $body . "\n\n" . $leaderboard;
        $body .= '</p><p>' . $leaderboard;
    } else {
        return false;
    }
    $publicUrl = configured_public_app_url() ?? 'https://lapin.live/mpg/';
    $html = '<h3>' . $heading . '</h3><p>' . $body . '</p>'
        . '<tg-button-row align="center"><tg-button type="web_app" style="primary" url="' . htmlspecialchars($publicUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">Открыть Mood On</tg-button></tg-button-row>';
    try {
        $result = TelegramLogger::sendRequest('sendRichMessage', [
            'chat_id' => $chatId, 'rich_message' => ['html' => $html],
        ]);
        $response = is_string($result) ? json_decode($result, true) : null;
        // Only an explicit API rejection is safe to follow with another message.
        if (is_array($response) && ($response['ok'] ?? null) === false) {
            $result = TelegramLogger::sendRequest('sendMessage', [
                'chat_id' => $chatId, 'text' => $legacy, 'parse_mode' => 'HTML',
                'reply_markup' => ['inline_keyboard' => [[[
                    'text' => '🎮 Открыть Mood On', 'web_app' => ['url' => $publicUrl],
                ]]]],
            ]);
            $response = is_string($result) ? json_decode($result, true) : null;
        }
        if (is_array($response) && ($response['ok'] ?? null) === true) return true;
        error_log('Friendship notification delivery rejected or ambiguous');
    } catch (Throwable $e) {
        // Never disclose raw transport errors or fail the completed friendship action.
        error_log('Friendship notification transport exception');
    }
    return false;
}

function action_add_friend($pdo, $user, $data) {
    $friendId = (int)($data['friend_id'] ?? 0);
    $myId = (int)($user['id'] ?? 0);
    
    // Validation: cannot add oneself or invalid user ID
    if (!$friendId || $friendId === $myId) sendError('Invalid user ID');
    
    // Check if target user exists
    $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ?");
    $stmt->execute([$friendId]);
    if (!$stmt->fetch()) sendError('User not found');
    
    try {
        // Check existing friendship
        $stmt = $pdo->prepare("SELECT * FROM friendships WHERE (user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?)");
        $stmt->execute([$myId, $friendId, $friendId, $myId]);
        $existing = $stmt->fetch();
        
        if ($existing) {
            if ($existing['status'] === 'blocked') sendError('Action not allowed');
            if ($existing['status'] === 'accepted') sendError('Already friends');
            if ($existing['status'] === 'pending') {
                if ((int)$existing['user_id'] === $myId) sendError('Request already sent');
                else sendError('Request pending');
            }
            sendError('Action not allowed');
        }
        
        // Create Request
        $stmt = $pdo->prepare("INSERT INTO friendships (user_id, friend_id, status) VALUES (?, ?, 'pending')");
        $stmt->execute([$myId, $friendId]);
        
        // Notify Target inside App
        createNotification($pdo, $friendId, 'friend_request', $user['id']);

        // Notify Target via Telegram
        try {
            $stmt = $pdo->prepare("SELECT telegram_id, first_name FROM users WHERE id = ?");
            $stmt->execute([$friendId]);
            $targetUser = $stmt->fetch();

            if ($targetUser && !empty($targetUser['telegram_id'])) {
                social_send_friendship_notification(
                    $targetUser['telegram_id'], 'friend_request', $user['custom_name'] ?? $user['first_name']
                );
            }
        } catch (Exception $e) {
            // Ignore telegram sending errors (blocked bot etc)
        }
        
        echo json_encode(['status' => 'ok', 'friendship_status' => 'pending']);
        
    } catch (Exception $e) {
        TelegramLogger::logError('database', [
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'stack' => $e->getTraceAsString()
        ], [
            'user_id' => $user['id'],
            'action' => 'add_friend',
            'friend_id' => $friendId
        ]);
        sendError('Database Error');
    }
}

function action_get_public_profile($pdo, $user, $data) {
    $targetId = (int)($data['user_id'] ?? 0);
    if (!$targetId) sendError('Invalid user ID');
    
    // 1. Get User Info
    $stmt = $pdo->prepare("SELECT id, first_name, custom_name, photo_url, custom_avatar, is_tester, hide_profile_badge FROM users WHERE id = ?");
    $stmt->execute([$targetId]);
    $targetUser = $stmt->fetch();
    
    if (!$targetUser) sendError('User not found');
    
    // 2. Get Stats
    $stmt = $pdo->prepare("SELECT total_wins, total_games_played, rating, total_points_earned FROM user_statistics WHERE user_id = ?");
    $stmt->execute([$targetId]);
    $stats = $stmt->fetch();
    if (!$stats) $stats = ['total_wins' => 0, 'total_games_played' => 0, 'rating' => 1000, 'total_points_earned' => 0];
    
    // Add Level
    $stats['level'] = calculateLevel($stats['total_points_earned'] ?? 0);
    
    // 3. Get Friendship Status
    $friendStatus = 'none'; // none, pending_out, pending_in, accepted, self
    
    if ($targetId == $user['id']) {
        $friendStatus = 'self';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM friendships WHERE (user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?)");
        $stmt->execute([$user['id'], $targetId, $targetId, $user['id']]);
        $rel = $stmt->fetch();
        
        if ($rel) {
            if ($rel['status'] === 'accepted') {
                $friendStatus = 'accepted';
            } elseif ($rel['status'] === 'pending') {
                if ($rel['user_id'] == $user['id']) $friendStatus = 'pending_out'; // I sent it
                else $friendStatus = 'pending_in'; // They sent it
            }
        }
    }
    
    // 4. Get Achievements
    $stmt = $pdo->prepare("
        SELECT a.*, ua.unlocked_at
        FROM achievements a
        JOIN user_achievements ua ON ua.achievement_id = a.id
        WHERE ua.user_id = ?
        ORDER BY COALESCE(a.sort_order, 100), a.id
    ");
    $stmt->execute([$targetId]);
    $achievements = $stmt->fetchAll();

    // 5. Joint Games History (only completed games where BOTH users were players)
    $jointStats = [
        'total_games' => 0,
        'last_played_at' => null,
        'games_by_type' => []
    ];

    if ($targetId != $user['id']) {
        try {
            $stmt = $pdo->prepare("
                SELECT
                    gh.game_type,
                    COUNT(*) AS games_count,
                    MAX(gh.created_at) AS last_played_at
                FROM game_history gh
                JOIN game_history_players p1 ON p1.game_history_id = gh.id AND p1.user_id = ?
                JOIN game_history_players p2 ON p2.game_history_id = gh.id AND p2.user_id = ?
                WHERE gh.created_at IS NOT NULL
                GROUP BY gh.game_type
                ORDER BY games_count DESC
            ");
            $stmt->execute([$user['id'], $targetId]);
            $rows = $stmt->fetchAll();

            if (!empty($rows)) {
                $total = 0;
                $latest = null;
                $byType = [];
                foreach ($rows as $r) {
                    $cnt = (int) $r['games_count'];
                    $total += $cnt;
                    $playedAt = $r['last_played_at'] ?? null;
                    if ($playedAt && (!$latest || strcmp($playedAt, $latest) > 0)) {
                        $latest = $playedAt;
                    }
                    $byType[] = [
                        'game_type' => (string) $r['game_type'],
                        'games_count' => $cnt,
                        'last_played_at' => $playedAt
                    ];
                }
                $jointStats = [
                    'total_games' => $total,
                    'last_played_at' => $latest,
                    'games_by_type' => $byType
                ];
            }
        } catch (Throwable $e) {
            // Graceful fallback for mock tests or environments without game_history table
            $jointStats = [
                'total_games' => 0,
                'last_played_at' => null,
                'games_by_type' => []
            ];
        }
    }

    echo json_encode([
        'status' => 'ok',
        'profile' => array_merge(normalize_user_public_fields($targetUser), $stats),
        'friend_status' => $friendStatus,
        'achievements' => $achievements,
        'joint_games' => $jointStats
    ]);
}

function action_accept_friend($pdo, $user, $data) {
    $requesterId = (int)($data['friend_id'] ?? 0);
    if (!$requesterId) sendError('Invalid ID');
    
    try {
        // Find the pending request where I am the friend_id
        $stmt = $pdo->prepare("SELECT id FROM friendships WHERE user_id = ? AND friend_id = ? AND status = 'pending'");
        $stmt->execute([$requesterId, $user['id']]);
        $request = $stmt->fetch();
        
        if (!$request) {
            TelegramLogger::logError('friend_debug', [
                'message' => 'No pending request found', 
                'requester_id' => $requesterId, 
                'my_id' => $user['id']
            ]);
            sendError('No pending request found');
        }
        
        // Update status
        $pdo->prepare("UPDATE friendships SET status = 'accepted' WHERE id = ?")->execute([$request['id']]);
        
        // Notify Requester inside App
        createNotification($pdo, $requesterId, 'friend_accepted', $user['id']);

        // Check Achievements for both
        check_achievements($pdo, $user['id']);
        check_achievements($pdo, $requesterId);

        // Notify Requester via Telegram
        try {
            $stmt = $pdo->prepare("SELECT telegram_id, first_name FROM users WHERE id = ?");
            $stmt->execute([$requesterId]);
            $requester = $stmt->fetch();

            if ($requester && !empty($requester['telegram_id'])) {
                social_send_friendship_notification(
                    $requester['telegram_id'], 'friend_accepted', $user['custom_name'] ?? $user['first_name']
                );
            }
        } catch (Exception $e) {}
        
        echo json_encode(['status' => 'ok']);
        
    } catch (Exception $e) {
        TelegramLogger::logError('database', [
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'stack' => $e->getTraceAsString()
        ], [
            'user_id' => $user['id'],
            'action' => 'accept_friend',
            'requester_id' => $requesterId
        ]);
        sendError('Database Error');
    }
}

function action_reject_friend($pdo, $user, $data) {
    $requesterId = (int)($data['friend_id'] ?? 0);
    if (!$requesterId || $requesterId === (int)$user['id']) sendError('Invalid ID');

    try {
        // Find the pending request where current user is the recipient (friend_id = user['id'])
        $stmt = $pdo->prepare("SELECT id FROM friendships WHERE user_id = ? AND friend_id = ? AND status = 'pending'");
        $stmt->execute([$requesterId, $user['id']]);
        $request = $stmt->fetch();

        if (!$request) {
            sendError('Заявка не найдена или уже обработана');
        }

        // Delete the pending request
        $pdo->prepare("DELETE FROM friendships WHERE id = ?")->execute([$request['id']]);

        // Clean up corresponding in-app notification if present
        try {
            $pdo->prepare("DELETE FROM notifications WHERE user_id = ? AND type = 'friend_request' AND actor_user_id = ?")
                ->execute([$user['id'], $requesterId]);
        } catch (Exception $e) {
            // Ignore notification table errors
        }

        echo json_encode(['status' => 'ok']);
    } catch (Exception $e) {
        TelegramLogger::logError('database', [
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'stack' => $e->getTraceAsString()
        ], [
            'user_id' => $user['id'],
            'action' => 'reject_friend',
            'requester_id' => $requesterId
        ]);
        sendError('Database Error');
    }
}

function action_remove_friend($pdo, $user, $data) {
    $targetId = (int)($data['friend_id'] ?? 0);
    if (!$targetId) sendError('Invalid ID');
    
    try {
        // Delete any friendship record between these two
        $stmt = $pdo->prepare("DELETE FROM friendships WHERE (user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?)");
        $stmt->execute([$user['id'], $targetId, $targetId, $user['id']]);
        
        echo json_encode(['status' => 'ok']);
    } catch (Exception $e) {
        sendError('Database Error');
    }
}

function action_cancel_friend_request($pdo, $user, $data) {
    $targetId = (int)($data['friend_id'] ?? 0);
    $myId = (int)($user['id'] ?? 0);
    if (!$targetId || $targetId === $myId) sendError('Invalid ID');

    try {
        // Find the pending request where current user is the requester (user_id = myId, friend_id = targetId)
        $stmt = $pdo->prepare("SELECT id FROM friendships WHERE user_id = ? AND friend_id = ? AND status = 'pending'");
        $stmt->execute([$myId, $targetId]);
        $request = $stmt->fetch();

        if (!$request) {
            sendError('Заявка не найдена или уже обработана');
        }

        // Delete the pending request
        $pdo->prepare("DELETE FROM friendships WHERE id = ?")->execute([$request['id']]);

        // Clean up corresponding in-app notification for the recipient if present
        try {
            $pdo->prepare("DELETE FROM notifications WHERE user_id = ? AND type = 'friend_request' AND actor_user_id = ?")
                ->execute([$targetId, $myId]);
        } catch (Exception $e) {
            // Ignore notification table errors
        }

        echo json_encode(['status' => 'ok']);
    } catch (Exception $e) {
        TelegramLogger::logError('database', [
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'stack' => $e->getTraceAsString()
        ], [
            'user_id' => $myId,
            'action' => 'cancel_friend_request',
            'target_id' => $targetId
        ]);
        sendError('Database Error');
    }
}

function socialParseTimestampSeconds($value): ?int
{
    if ($value === null || $value === '') {
        return null;
    }
    $ts = strtotime((string) $value);
    return $ts !== false ? $ts : null;
}

function action_get_friends($pdo, $user, $data) {
    try {
        $myId = (int) ($user['id'] ?? 0);
        ensurePhase4Schema($pdo);
        touchUserLastSeen($pdo, $myId);

        $hasLastSeenCol = usersHasLastSeenColumn($pdo);
        $lastSeenSelect = $hasLastSeenCol ? ', u.last_seen_at' : '';

        // Get all ACCEPTED friendships with stats in one query
        $sql = "
            SELECT u.id, u.first_name, u.custom_name, u.username, u.photo_url, u.custom_avatar,
                   u.is_tester, u.hide_profile_badge, f.status{$lastSeenSelect},
                   COALESCE(s.total_points_earned, 0) AS total_points_earned,
                   COALESCE(s.total_wins, 0) AS total_wins
            FROM friendships f
            JOIN users u ON (u.id = CASE WHEN f.user_id = ? THEN f.friend_id ELSE f.user_id END)
            LEFT JOIN user_statistics s ON s.user_id = u.id
            WHERE (f.user_id = ? OR f.friend_id = ?) AND f.status = 'accepted'
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$myId, $myId, $myId]);
        $friends = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $friendIds = array_values(array_unique(array_filter(array_map(
            static fn($row) => (int) ($row['id'] ?? 0),
            $friends
        ))));

        $liveRoomsByUser = [];
        $sessionLastUsedByUser = [];
        $activeInvitesByRoomId = [];

        if (!empty($friendIds)) {
            $in = implode(',', array_fill(0, count($friendIds), '?'));

            // 1. Batch-fetch live rooms for all accepted friends (no N+1)
            try {
                $roomSql = "
                    SELECT rp.user_id,
                           rp.last_active,
                           r.id AS room_id,
                           r.room_code,
                           r.game_type,
                           r.status AS room_status,
                           r.password,
                           r.created_at AS room_created_at,
                           (SELECT COUNT(*) FROM room_players rp2 WHERE rp2.room_id = r.id) AS players_count
                    FROM room_players rp
                    JOIN rooms r ON r.id = rp.room_id
                    WHERE rp.user_id IN ($in)
                      AND r.status IN ('waiting', 'playing')
                      AND COALESCE(rp.last_active, r.created_at) > (NOW() - INTERVAL 30 MINUTE)
                    ORDER BY COALESCE(rp.last_active, r.created_at) DESC, rp.id DESC
                ";
                $roomStmt = $pdo->prepare($roomSql);
                $roomStmt->execute($friendIds);
                $roomRows = $roomStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $candidateRoomIds = [];
                foreach ($roomRows as $rr) {
                    $fuid = (int) ($rr['user_id'] ?? 0);
                    if ($fuid > 0 && !isset($liveRoomsByUser[$fuid])) {
                        $liveRoomsByUser[$fuid] = $rr;
                        $rid = (int) ($rr['room_id'] ?? 0);
                        if ($rid > 0) {
                            $candidateRoomIds[$rid] = $rid;
                        }
                    }
                }

                // 2. Batch-fetch current user's explicit unread room_invite notifications for these rooms
                if (!empty($candidateRoomIds)) {
                    $roomIdsList = array_values($candidateRoomIds);
                    $roomIn = implode(',', array_fill(0, count($roomIdsList), '?'));
                    try {
                        $invStmt = $pdo->prepare("
                            SELECT related_id
                            FROM notifications
                            WHERE user_id = ?
                              AND type = 'room_invite'
                              AND is_read = 0
                              AND created_at > (NOW() - INTERVAL 30 MINUTE)
                              AND related_id IN ($roomIn)
                        ");
                        $invStmt->execute(array_merge([$myId], $roomIdsList));
                        foreach (($invStmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $invRow) {
                            $rid = (int) ($invRow['related_id'] ?? 0);
                            if ($rid > 0) {
                                $activeInvitesByRoomId[$rid] = true;
                            }
                        }
                    } catch (Throwable $e) {
                        $activeInvitesByRoomId = [];
                    }
                }
            } catch (Throwable $e) {
                $liveRoomsByUser = [];
            }

            // 3. Batch-fetch recent session timestamps for online presence fallback
            try {
                $sessStmt = $pdo->prepare("
                    SELECT user_id, MAX(last_used) AS last_used
                    FROM user_sessions
                    WHERE user_id IN ($in)
                    GROUP BY user_id
                ");
                $sessStmt->execute($friendIds);
                foreach (($sessStmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $sRow) {
                    $suid = (int) ($sRow['user_id'] ?? 0);
                    if ($suid > 0 && !empty($sRow['last_used'])) {
                        $sessionLastUsedByUser[$suid] = (string) $sRow['last_used'];
                    }
                }
            } catch (Throwable $e) {
                $sessionLastUsedByUser = [];
            }
        }

        $nowTs = time();
        $onlineWindowSec = 300; // 5 minutes
        $inRoomCount = 0;
        $onlineCount = 0;

        $normalizedFriends = [];
        foreach ($friends as $rawFriend) {
            $fid = (int) ($rawFriend['id'] ?? 0);
            $points = (int) ($rawFriend['total_points_earned'] ?? 0);
            $wins = (int) ($rawFriend['total_wins'] ?? 0);
            $friend = normalize_user_public_fields($rawFriend);
            $friend['total_points_earned'] = $points;
            $friend['total_wins'] = $wins;
            $friend['level'] = (int) calculateLevel($points);

            $liveRoom = $liveRoomsByUser[$fid] ?? null;

            // Compute most recent activity timestamp across users.last_seen_at, user_sessions.last_used, room_players.last_active
            $activityCandidates = [
                $rawFriend['last_seen_at'] ?? null,
                $sessionLastUsedByUser[$fid] ?? null,
                $liveRoom['last_active'] ?? null,
            ];
            $latestActivityTs = null;
            $latestActivityStr = null;
            foreach ($activityCandidates as $cand) {
                $ts = socialParseTimestampSeconds($cand);
                if ($ts !== null && ($latestActivityTs === null || $ts > $latestActivityTs)) {
                    $latestActivityTs = $ts;
                    $latestActivityStr = (string) $cand;
                }
            }

            $presence = 'offline';
            $roomCode = null;
            $gameType = null;
            $playersCount = null;
            $hasPassword = false;
            $hasActiveInvite = false;
            $inviteToken = null;

            if ($liveRoom) {
                $roomStatus = (string) ($liveRoom['room_status'] ?? '');
                $pCount = (int) ($liveRoom['players_count'] ?? 0);
                $roomId = (int) ($liveRoom['room_id'] ?? 0);
                $isPasswordProtected = !empty($liveRoom['password']);

                if ($roomStatus === 'waiting' && $pCount < 16) {
                    $presence = 'in_room_waiting';
                    $roomCode = (string) ($liveRoom['room_code'] ?? '');
                    $gameType = (string) ($liveRoom['game_type'] ?: 'lobby');
                    $playersCount = max(1, $pCount);
                    $hasPassword = $isPasswordProtected;
                    $hasActiveInvite = isset($activeInvitesByRoomId[$roomId]);
                    // Password privacy: NEVER emit invite_token for another user's passworded room unless explicitly invited.
                    if ($hasActiveInvite) {
                        $inviteToken = buildRoomInviteToken([
                            'id' => $roomId,
                            'room_code' => $roomCode,
                            'password' => $liveRoom['password'] ?? '',
                        ]);
                    }
                    $inRoomCount++;
                } elseif ($roomStatus === 'playing') {
                    $presence = 'in_room_playing';
                    $gameType = (string) ($liveRoom['game_type'] ?: 'lobby');
                    $playersCount = max(1, $pCount);
                    $inRoomCount++;
                }
            }

            if ($presence === 'offline' && $latestActivityTs !== null && ($nowTs - $latestActivityTs) <= $onlineWindowSec) {
                $presence = 'online';
                $onlineCount++;
            }

            $friend['presence'] = $presence;
            $friend['last_seen_at'] = $latestActivityStr;
            if ($presence === 'in_room_waiting') {
                $friend['room_code'] = $roomCode;
                $friend['game_type'] = $gameType;
                $friend['players_count'] = $playersCount;
                $friend['has_password'] = $hasPassword;
                $friend['has_active_invite'] = $hasActiveInvite;
                if ($hasActiveInvite && $inviteToken !== null && $inviteToken !== '') {
                    $friend['invite_token'] = $inviteToken;
                }
            } elseif ($presence === 'in_room_playing') {
                $friend['game_type'] = $gameType;
                $friend['players_count'] = $playersCount;
            }

            $normalizedFriends[] = $friend;
        }

        // Stable presence-first sorting: in_room_waiting -> in_room_playing -> online -> offline
        $presenceOrder = [
            'in_room_waiting' => 0,
            'in_room_playing' => 1,
            'online' => 2,
            'offline' => 3,
        ];
        usort($normalizedFriends, static function (array $a, array $b) use ($presenceOrder): int {
            $pa = $presenceOrder[$a['presence'] ?? 'offline'] ?? 3;
            $pb = $presenceOrder[$b['presence'] ?? 'offline'] ?? 3;
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }
            $xpA = (int) ($a['total_points_earned'] ?? 0);
            $xpB = (int) ($b['total_points_earned'] ?? 0);
            if ($xpA !== $xpB) {
                return $xpB <=> $xpA;
            }
            return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        });

        // Incoming pending requests
        $sqlPending = "
            SELECT u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_tester, u.hide_profile_badge
            FROM friendships f
            JOIN users u ON u.id = f.user_id
            WHERE f.friend_id = ? AND f.status = 'pending'
        ";
        $stmt = $pdo->prepare($sqlPending);
        $stmt->execute([$myId]);
        $requests = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // Outgoing pending requests
        $sqlOutgoing = "
            SELECT u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_tester, u.hide_profile_badge
            FROM friendships f
            JOIN users u ON u.id = f.friend_id
            WHERE f.user_id = ? AND f.status = 'pending'
        ";
        $stmt = $pdo->prepare($sqlOutgoing);
        $stmt->execute([$myId]);
        $outgoingRequests = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $companyStreak = computeCompanyWeeklyStreak($pdo, $myId);

        echo json_encode([
            'status' => 'ok',
            'friends' => $normalizedFriends,
            'requests' => normalize_user_public_list($requests),
            'outgoing_requests' => normalize_user_public_list($outgoingRequests),
            'friends_activity_summary' => [
                'pending_requests_count' => count($requests),
                'in_room_count' => $inRoomCount,
                'online_count' => $onlineCount,
                'active_friends_count' => $inRoomCount + $onlineCount,
                'total_friends_count' => count($normalizedFriends),
            ],
            'company_streak' => $companyStreak,
        ]);

    } catch (Exception $e) {
        TelegramLogger::logError('database', [
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'stack' => $e->getTraceAsString()
        ], [
            'user_id' => $user['id'],
            'action' => 'get_friends'
        ]);
        sendError('Database Error');
    }
}

// === SUBSCRIPTION ACTIONS ===

function action_subscribe($pdo, $user, $data) {
    $targetId = (int)($data['target_id'] ?? 0);
    if (!$targetId || $targetId == $user['id']) sendError('Invalid ID');
    
    try {
        // IGNORE to prevent duplicates
        $pdo->prepare("INSERT IGNORE INTO subscriptions (follower_id, following_id) VALUES (?, ?)")
            ->execute([$user['id'], $targetId]);
            
        createNotification($pdo, $targetId, 'new_follower', $user['id']);
        
        echo json_encode(['status' => 'ok']);
    } catch (Exception $e) {
        sendError('Database Error');
    }
}

function action_unsubscribe($pdo, $user, $data) {
    $targetId = (int)($data['target_id'] ?? 0);
    if (!$targetId) sendError('Invalid ID');
    
    $pdo->prepare("DELETE FROM subscriptions WHERE follower_id = ? AND following_id = ?")
        ->execute([$user['id'], $targetId]);
        
    echo json_encode(['status' => 'ok']);
}

function action_get_social_graph($pdo, $user, $data) {
    // Return followers and following counts/lists
    // For now, simpler version
    
    $followers = $pdo->prepare("SELECT COUNT(*) FROM subscriptions WHERE following_id = ?");
    $followers->execute([$user['id']]);
    $followersCount = $followers->fetchColumn();
    
    $following = $pdo->prepare("SELECT COUNT(*) FROM subscriptions WHERE follower_id = ?");
    $following->execute([$user['id']]);
    $followingCount = $following->fetchColumn();
    
    echo json_encode([
        'status' => 'ok', 
        'followers_count' => $followersCount, 
        'following_count' => $followingCount
    ]);
}

// === ACHIEVEMENTS ===

function action_get_achievements($pdo, $user, $data) {
    $stmt = $pdo->prepare("
        SELECT a.*, ua.unlocked_at
        FROM achievements a
        LEFT JOIN user_achievements ua
          ON ua.achievement_id = a.id
         AND ua.user_id = ?
        WHERE COALESCE(a.is_hidden, 0) = 0
           OR ua.unlocked_at IS NOT NULL
        ORDER BY COALESCE(a.sort_order, 100), a.id
    ");
    $stmt->execute([$user['id']]);
    echo json_encode(['status' => 'ok', 'achievements' => $stmt->fetchAll()]);
}


// === INVITE SYSTEM ===

require_once __DIR__ . '/../lib/room_invite_cards.php';

function action_send_room_invite_card_to_me($pdo, $user, $data) {
    $room = getRoom($user['id']);
    if (!$room) {
        sendError('Комната не найдена');
    }
    if (!isRoomWaitingState($room)) {
        sendError('Карточку можно отправить только до старта игры');
    }
    if (empty($user['telegram_id'])) {
        sendError('Привяжите Telegram, чтобы получить карточку от бота');
    }

    $senderName = !empty($user['custom_name']) ? $user['custom_name'] : ($user['first_name'] ?? '');
    $res = sendLiveRoomInviteCard($pdo, (int) $room['id'], $user['telegram_id'], $senderName);
    if (empty($res['ok'])) {
        sendError('Не удалось отправить карточку в чат с ботом');
    }

    echo json_encode([
        'status' => 'ok',
        'message_id' => $res['message_id'] ?? null,
        'is_rich' => !empty($res['is_rich']),
    ]);
}

function action_invite_friends($pdo, $user, $data) {
    if (!isset($data['friends']) || !is_array($data['friends']) || empty($data['friends'])) {
        sendError('Не выбраны друзья для приглашения');
    }
    if (!isset($data['room_id'])) {
        sendError('Не указана комната');
    }

    $roomId = intval($data['room_id']);
    // Check if room exists (waiting) AND get code, password hash, game_type
    $stmt = $pdo->prepare("SELECT id, room_code, password, game_type FROM rooms WHERE id = ? AND status = 'waiting'");
    $stmt->execute([$roomId]);
    $room = $stmt->fetch();

    if (!$room) {
        TelegramLogger::logError('invite_debug', ['message' => 'Room not found or inactive', 'room_id' => $roomId]);
        sendError('Комната не найдена (или закрыта)');
    }

    // Verify room access: user must be host or in room_players (both Host and Guests may invite)
    try {
        $accessStmt = $pdo->prepare("SELECT 1 FROM room_players WHERE room_id = ? AND user_id = ?");
        $accessStmt->execute([$roomId, $user['id']]);
        $hasAccess = (bool)$accessStmt->fetch();
        if (!$hasAccess) {
            $hostStmt = $pdo->prepare("SELECT 1 FROM rooms WHERE id = ? AND host_user_id = ?");
            $hostStmt->execute([$roomId, $user['id']]);
            $hasAccess = (bool)$hostStmt->fetch();
        }
        if (!$hasAccess) {
            sendError('У вас нет доступа к этой комнате');
        }
    } catch (Throwable $e) {
        if ($e instanceof RuntimeException && $e->getMessage() === 'У вас нет доступа к этой комнате') {
            throw $e;
        }
    }

    $currentUserId = (int) $user['id'];
    $rawFriends = is_array($data['friends'] ?? null) ? $data['friends'] : [];
    $friendIds = array_values(array_unique(array_filter(
        array_map('intval', $rawFriends),
        static function ($id) use ($currentUserId) {
            return $id > 0 && $id !== $currentUserId;
        }
    )));
    if (empty($friendIds)) {
        sendError('Не выбраны друзья для приглашения');
    }
    $friendIds = array_slice($friendIds, 0, 20);

    $sentCount = 0;

    // Fetch telegram_ids only for accepted friends (either direction in friendships)
    $in  = str_repeat('?,', count($friendIds) - 1) . '?';
    $sql = "SELECT DISTINCT u.id, u.telegram_id, u.first_name
            FROM users u
            JOIN friendships f
              ON f.status = 'accepted'
             AND ((f.user_id = ? AND f.friend_id = u.id) OR (f.friend_id = ? AND f.user_id = u.id))
            WHERE u.id IN ($in)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([$currentUserId, $currentUserId], $friendIds));
    $friends = $stmt->fetchAll();

    $inviteToken = buildRoomInviteToken($room);
    $startAppParam = $inviteToken !== '' ? $inviteToken : (string) $room['room_code'];

    foreach ($friends as $friend) {
        // Record in-app room_invite notification so friend sees invite card on Home
        try {
            $pdo->prepare("DELETE FROM notifications WHERE user_id = ? AND type = 'room_invite' AND related_id = ? AND is_read = 0")
                ->execute([(int) $friend['id'], $roomId]);
            if (function_exists('createNotification')) {
                createNotification($pdo, (int) $friend['id'], 'room_invite', $currentUserId, $roomId);
            } else {
                $pdo->prepare("INSERT INTO notifications (user_id, type, actor_user_id, related_id) VALUES (?, 'room_invite', ?, ?)")
                    ->execute([(int) $friend['id'], $currentUserId, $roomId]);
            }
        } catch (Throwable $e) {
            // Best-effort in-app invite notification; never block Telegram delivery
        }

        if (!empty($friend['telegram_id'])) {
            try {
                $senderName = !empty($user['custom_name']) ? $user['custom_name'] : $user['first_name'];
                $sendRes = sendLiveRoomInviteCard($pdo, $roomId, $friend['telegram_id'], $senderName, null, array_merge($room, ['status' => 'waiting']));

                if (empty($sendRes['ok'])) {
                    // Do not log raw transport data: it can contain tokens or personal data.
                    error_log('Room invite delivery: ' . ($sendRes['method'] ?? 'unknown') . ' '
                        . (!empty($sendRes['rejected']) ? 'rejected' : 'ambiguous'));
                    continue;
                }
                $sentCount++;
                TelegramLogger::sendAnalytics("Invite Sent", "User {$user['id']} invited friend {$friend['id']} to room $roomId");
            } catch (Throwable $e) {
                // Keep recipient failures isolated; an exception is not proof of non-delivery.
                error_log('Room invite transport/analytics exception');
            }
        }
    }

    echo json_encode(['status' => 'ok', 'sent_count' => $sentCount]);
}

// === NOTIFICATIONS ===

function action_get_notifications($pdo, $user, $data) {
    try {
        // Fetch unread + last 20 read
        $stmt = $pdo->prepare("
            SELECT n.*, u.first_name as actor_name, u.photo_url as actor_avatar
            FROM notifications n
            LEFT JOIN users u ON u.id = n.actor_user_id
            WHERE n.user_id = ?
            ORDER BY n.created_at DESC
            LIMIT 50
        ");
        $stmt->execute([$user['id']]);
        $notifs = $stmt->fetchAll();
        
        // Count unread
        $unread = 0;
        foreach ($notifs as $n) {
            if ($n['is_read'] == 0) $unread++;
        }
        
        echo json_encode(['status' => 'ok', 'notifications' => $notifs, 'unread_count' => $unread]);
    } catch (Exception $e) {
        TelegramLogger::logError('database', ['msg' => $e->getMessage()], ['user' => $user['id']]);
        sendError('Database Error');
    }
}

function action_mark_notification_read($pdo, $user, $data) {
    $nid = intval($data['notification_id'] ?? 0);
    if (!$nid) sendError('Invalid ID');
    
    $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?")
        ->execute([$nid, $user['id']]);
        
    echo json_encode(['status' => 'ok']);
}
