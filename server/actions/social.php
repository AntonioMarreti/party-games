<?php

require_once __DIR__ . '/../lib/public_app_url.php';
require_once __DIR__ . '/../lib/room_lifecycle.php';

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

function action_get_friends($pdo, $user, $data) {
    try {
        // Get all ACCEPTED friendships
        // We need to join users to get names/avatars
        // Complex query because user could be user_id OR friend_id
        
        $sql = "
            SELECT u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_tester, u.hide_profile_badge, f.status
            FROM friendships f
            JOIN users u ON (u.id = CASE WHEN f.user_id = ? THEN f.friend_id ELSE f.user_id END)
            WHERE (f.user_id = ? OR f.friend_id = ?) AND f.status = 'accepted'
        ";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$user['id'], $user['id'], $user['id']]);
        $friends = $stmt->fetchAll();
        
        // Also get pending requests (incoming)
        $sqlPending = "
            SELECT u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_tester, u.hide_profile_badge
            FROM friendships f
            JOIN users u ON u.id = f.user_id
            WHERE f.friend_id = ? AND f.status = 'pending'
        ";
        $stmt = $pdo->prepare($sqlPending);
        $stmt->execute([$user['id']]);
        $requests = $stmt->fetchAll();

        // Also get pending requests (outgoing)
        $sqlOutgoing = "
            SELECT u.id, u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_tester, u.hide_profile_badge
            FROM friendships f
            JOIN users u ON u.id = f.friend_id
            WHERE f.user_id = ? AND f.status = 'pending'
        ";
        $stmt = $pdo->prepare($sqlOutgoing);
        $stmt->execute([$user['id']]);
        $outgoingRequests = $stmt->fetchAll();
        
        echo json_encode([
            'status' => 'ok',
            'friends' => normalize_user_public_list($friends),
            'requests' => normalize_user_public_list($requests),
            'outgoing_requests' => normalize_user_public_list($outgoingRequests)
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
                $senderHtml = htmlspecialchars((string) $senderName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $publicBotUsername = defined('PUBLIC_BOT_USERNAME') && PUBLIC_BOT_USERNAME !== '' ? PUBLIC_BOT_USERNAME : 'moodonapp';
                $roomUrl = "https://t.me/" . $publicBotUsername . "/app?startapp={$startAppParam}";
                $urlHtml = htmlspecialchars($roomUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $richHtml = '<h3>🎮 Приглашение в игру</h3>'
                    . "<p>{$senderHtml} зовёт тебя поиграть!</p>"
                    . '<p>Заходи, пока место не заняли!</p>'
                    . '<tg-button-row align="center">'
                    . '<tg-button type="url" style="primary" url="' . $urlHtml . '">Зайти в комнату</tg-button>'
                    . '</tg-button-row>';

                $method = 'sendRichMessage';
                $result = TelegramLogger::sendRequest($method, [
                    'chat_id' => $friend['telegram_id'],
                    'rich_message' => ['html' => $richHtml],
                ]);
                $response = is_string($result) ? json_decode($result, true) : null;

                // Only an explicit API rejection is safe to retry with the legacy format.
                // A timeout or invalid response may hide a delivered message.
                if (is_array($response) && ($response['ok'] ?? null) === false) {
                    $message = "<tg-emoji emoji-id=\"6023852878597200124\">🎮</tg-emoji> <b>Приглашение в игру!</b>\n\n";
                    $message .= "{$senderHtml} зовет тебя поиграть!\n";
                    $message .= "Заходи, пока место не заняли!";
                    $method = 'sendMessage';
                    $result = TelegramLogger::sendRequest($method, [
                        'chat_id' => $friend['telegram_id'],
                        'text' => $message,
                        'parse_mode' => 'HTML',
                        'reply_markup' => ['inline_keyboard' => [[[
                            'text' => 'Зайти в комнату',
                            'url' => $roomUrl,
                        ]]]],
                    ]);
                    $response = is_string($result) ? json_decode($result, true) : null;
                }

                if (!is_array($response) || ($response['ok'] ?? null) !== true) {
                    // Do not log raw transport data: it can contain tokens or personal data.
                    error_log('Room invite delivery: ' . $method . ' '
                        . (is_array($response) && ($response['ok'] ?? null) === false ? 'rejected' : 'ambiguous'));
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
