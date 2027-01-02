<?php
require_once __DIR__ . '/lib/opcache_sync.php';
moodonSyncOpcache();

$pgb_request_start = microtime(true);
register_shutdown_function(function() use ($pgb_request_start) {
    global $action, $currentUser, $userData;
    if ($action === 'login_tma' || $action === 'get_state') {
        $duration_ms = round((microtime(true) - $pgb_request_start) * 1000, 2);
        $mem_kb = round(memory_get_peak_usage() / 1024, 2);
        $userId = 'unknown';
        if ($action === 'login_tma' && isset($userData) && is_array($userData) && isset($userData['id'])) {
            $userId = 'tg_' . $userData['id'];
        } elseif (isset($currentUser['id'])) {
            $userId = $currentUser['id'];
        }
        error_log("API_TIMING: action={$action} duration={$duration_ms}ms memory={$mem_kb}kb user_id={$userId}");
    }
});

header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
require_once 'config.php';
require_once 'auth.php';
require_once 'lib/TelegramLogger.php';
require_once 'lib/room_lifecycle.php';

// Error Handling
ini_set('display_errors', 0);
ini_set('log_errors', 1);
set_exception_handler(function ($e) {
    TelegramLogger::logError('api', [
        'message' => $e->getMessage(),
        'code' => $e->getCode(),
        'stack' => $e->getTraceAsString()
    ], [
        'endpoint' => $_SERVER['REQUEST_URI'] ?? 'N/A',
        'method' => $_SERVER['REQUEST_METHOD'] ?? 'N/A'
    ]);
    echo json_encode(['status' => 'error', 'message' => 'Internal Server Error']);
});

$action = $_POST['action'] ?? '';
$token = $_POST['token'] ?? '';

// === AUTH ACTIONS (No Token Required) ===
if ($action === 'login_tma') {
    try {
        $userData = checkTmaAuth($_POST['initData']);
        if ($userData) {
            $platform = $_POST['platform'] ?? 'tma';
            $device = $_POST['device'] ?? null;
            $token = registerOrLoginUser($userData, $platform, $device);
            $user = getUserByToken($token);
            echo json_encode(['status' => 'ok', 'token' => $token, 'user' => $user]);
        } else {
            TelegramLogger::logError('auth', [
                'message' => 'TMA Auth Failed - Invalid signature',
                'code' => 'INVALID_SIGNATURE'
            ], [
                'action' => 'login_tma',
                'method' => 'POST'
            ]);
            echo json_encode(['status' => 'error', 'message' => 'Invalid TMA signature']);
        }
    } catch (Exception $e) {
        TelegramLogger::logError('auth', [
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'stack' => $e->getTraceAsString()
        ], [
            'action' => 'login_tma',
            'method' => 'POST'
        ]);
        echo json_encode(['status' => 'error', 'message' => 'Login Error']);
    }
    exit;
}

// === TELEGRAM LOGIN (NEW OIDC) ===
if ($action === 'login_telegram') {
    try {
        require_once 'auth_telegram_login.php';
        $idToken = $_POST['id_token'] ?? '';
        if (!$idToken) {
            echo json_encode(['status' => 'error', 'message' => 'Missing id_token']);
            exit;
        }
        $userData = validateTelegramIdToken($idToken);
        if ($userData && $userData['id']) {
            $platform = $_POST['platform'] ?? 'web';
            $device = $_POST['device'] ?? null;
            $token = registerOrLoginUser($userData, $platform, $device);
            $user = getUserByToken($token);
            TelegramLogger::logEvent('auth', "Telegram Login Success", ['user_id' => $userData['id'], 'name' => $userData['first_name']]);
            echo json_encode(['status' => 'ok', 'token' => $token, 'user' => $user]);
        } else {
            TelegramLogger::logError('auth', ['message' => 'Telegram Login Failed - Invalid id_token', 'code' => 'TG_LOGIN_INVALID']);
            echo json_encode(['status' => 'error', 'message' => 'Invalid Telegram token']);
        }
    } catch (Exception $e) {
        TelegramLogger::logError('auth', ['message' => $e->getMessage(), 'code' => $e->getCode(), 'stack' => $e->getTraceAsString()]);
        echo json_encode(['status' => 'error', 'message' => 'Login Error']);
    }
    exit;
}
if ($action === 'create_auth_session') {
    if (random_int(1, 20) === 1) {
        try {
            $pdo->exec("DELETE FROM auth_sessions WHERE expires_at < NOW() LIMIT 200");
        } catch (Throwable $e) {
            // Best-effort lazy cleanup of expired auth sessions
        }
    }

    $tempCode = 'auth_' . bin2hex(random_bytes(16));
    $stmt = $pdo->prepare("INSERT INTO auth_sessions (temp_code) VALUES (?)");
    $stmt->execute([$tempCode]);

    $botUrl = "https://t.me/" . BOT_USERNAME . "?start=" . $tempCode;
    echo json_encode(['status' => 'ok', 'temp_code' => $tempCode, 'bot_url' => $botUrl]);
    exit;
}

if ($action === 'poll_auth_session') {
    $tempCode = $_POST['temp_code'] ?? '';
    $stmt = $pdo->prepare("SELECT * FROM auth_sessions WHERE temp_code = ? AND expires_at > NOW()");
    $stmt->execute([$tempCode]);
    $session = $stmt->fetch();

    if ($session && $session['status'] === 'authorized') {
        $user = getUserByToken($session['auth_token']);
        echo json_encode(['status' => 'ok', 'token' => $session['auth_token'], 'user' => $user]);
        // Опционально: удалить сессию после успеха
        $pdo->prepare("DELETE FROM auth_sessions WHERE id = ?")->execute([$session['id']]);
    } elseif ($session) {
        echo json_encode(['status' => 'pending']);
    } elseif ($tempCode !== '') {
        $expiredStmt = $pdo->prepare("SELECT id FROM auth_sessions WHERE temp_code = ? LIMIT 1");
        $expiredStmt->execute([$tempCode]);
        echo json_encode(['status' => $expiredStmt->fetch() ? 'expired' : 'pending']);
    } else {
        echo json_encode(['status' => 'pending']);
    }
    exit;
}

// === DEV LOGIN (TEMPORARY - REMOVE IN PRODUCTION) ===
if ($action === 'dev_login') {
    $providedSecret = $_POST['dev_secret'] ?? '';
    $expectedSecret = defined('DEV_LOGIN_SECRET') ? DEV_LOGIN_SECRET : (getenv('DEV_LOGIN_SECRET') ?: '');

    if (!$expectedSecret || !hash_equals($expectedSecret, $providedSecret)) {
        sendError('Dev login is disabled or invalid secret');
    }

    $index = resolveDevLoginIndex($_POST['index'] ?? null);
    if ($index === null) {
        http_response_code(400);
        sendError('Invalid dev index');
    }

    try {
        $tgId = 999999990 + $index; // 999999991..999999994

        $tgUser = [
            'id' => $tgId,
            'first_name' => "DevPlayer " . $index,
            'username' => "dev" . $index,
            'photo_url' => ''
        ];

        // Ensure user exists and get token from new session system
        require_once 'auth.php';
        $token = registerOrLoginUser($tgUser, 'dev', 'Dev Device ' . $index);

        // Ensure username and custom_name are set
        $pdo->prepare("UPDATE users SET username = ?, custom_name = ? WHERE telegram_id = ?")
            ->execute([$tgUser['username'], $tgUser['first_name'], $tgId]);

        $testUser = getUserByToken($token);

        echo json_encode(['status' => 'ok', 'token' => $token, 'user' => $testUser]);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

// === CLIENT ERROR LOGGING (Unauthenticated) ===
function moodonShouldForwardClientErrorToTelegram(
    string $errorMsg,
    ?string $stateFile = null,
    int $maxPerWindow = 3,
    int $windowSec = 60,
    ?int $now = null
): bool {
    $nowTs = $now ?? time();
    $file = $stateFile ?? (rtrim(sys_get_temp_dir(), '/\\') . '/pgb_client_err_tg_rl.json');
    $normalized = function_exists('mb_strtolower')
        ? mb_strtolower(trim($errorMsg), 'UTF-8')
        : strtolower(trim($errorMsg));
    if (strpos($normalized, 'auth_bot_auth_poll_') === 0) {
        return false;
    }
    foreach (['auth_bot_auth_started', 'auth_tma_session_recovery_attempt', 'auth_tma_session_recovery_success'] as $benignAuthEvent) {
        if ($normalized === $benignAuthEvent || preg_match('/^' . preg_quote($benignAuthEvent, '/') . '(?:[\s:\-\(\[]|$)/', $normalized)) {
            return false;
        }
    }
    $fingerprint = substr(hash('sha256', $normalized), 0, 16);

    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        return false;
    }

    $allowed = false;
    if (@flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        $state = $raw ? json_decode($raw, true) : null;
        if (!is_array($state) || !isset($state['window_start'], $state['count']) || ($nowTs - (int) $state['window_start']) >= $windowSec) {
            $state = [
                'window_start' => $nowTs,
                'count' => 0,
                'recent' => is_array($state['recent'] ?? null) ? $state['recent'] : [],
            ];
        }

        $recent = is_array($state['recent'] ?? null) ? $state['recent'] : [];
        foreach ($recent as $key => $ts) {
            if (($nowTs - (int) $ts) >= $windowSec) {
                unset($recent[$key]);
            }
        }

        if (!isset($recent[$fingerprint]) && (int) $state['count'] < $maxPerWindow) {
            $allowed = true;
            $state['count'] = (int) $state['count'] + 1;
            $recent[$fingerprint] = $nowTs;
            if (count($recent) > 50) {
                asort($recent);
                $recent = array_slice($recent, -50, null, true);
            }
        }

        $state['recent'] = $recent;
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($state));
        fflush($fp);
        @flock($fp, LOCK_UN);
    }
    fclose($fp);

    return $allowed;
}

if ($action === 'log_client_error') {
    $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $rateKey = hash('sha256', $clientIp);
    $rateFile = rtrim(sys_get_temp_dir(), '/\\') . '/pgb_client_err_rl_' . substr($rateKey, 0, 24) . '.json';
    $now = time();
    $rateWindowSec = 60;
    $rateMaxPerWindow = 10;
    $isRateLimited = false;

    $fp = @fopen($rateFile, 'c+');
    if ($fp !== false) {
        if (@flock($fp, LOCK_EX)) {
            $rawRl = stream_get_contents($fp);
            $rl = $rawRl ? json_decode($rawRl, true) : null;
            if (!is_array($rl) || !isset($rl['window_start'], $rl['count']) || ($now - (int) $rl['window_start']) >= $rateWindowSec) {
                $rl = ['window_start' => $now, 'count' => 1];
            } else {
                $rl['count'] = (int) $rl['count'] + 1;
                if ($rl['count'] > $rateMaxPerWindow) {
                    $isRateLimited = true;
                }
            }
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($rl));
            fflush($fp);
            @flock($fp, LOCK_UN);
        }
        fclose($fp);
    }

    if (!$isRateLimited) {
        $truncateLogField = static function ($value, int $maxLen): string {
            $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value);
            $str = str_replace(["\r", "\n"], ' ', (string) $str);
            return mb_substr(trim($str), 0, $maxLen, 'UTF-8');
        };

        $errorMsg = $truncateLogField($_POST['message'] ?? 'Unknown Client Error', 500);
        $stack = $truncateLogField($_POST['stack'] ?? 'No stack trace', 1500);
        $contextRaw = (string) ($_POST['context'] ?? '{}');
        $contextDecoded = @json_decode($contextRaw, true);
        $contextStr = is_array($contextDecoded)
            ? json_encode($contextDecoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : $contextRaw;
        $context = $truncateLogField($contextStr ?: '{}', 1000);

        error_log('CLIENT_ERROR: ' . json_encode([
            'ip_hash' => substr($rateKey, 0, 12),
            'message' => $errorMsg,
            'stack' => $stack,
            'context' => $context,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $isAuthPollInfoEvent = is_array($contextDecoded)
            && isset($contextDecoded['event'])
            && stripos(trim((string) $contextDecoded['event']), 'auth_bot_auth_poll_') === 0;

        if (!$isAuthPollInfoEvent && class_exists('TelegramLogger') && moodonShouldForwardClientErrorToTelegram($errorMsg, null, 3, 60, $now)) {
            TelegramLogger::logError('validation', [
                'message' => 'Client JS: ' . $errorMsg,
                'stack' => $stack . "\nContext: " . $context,
            ], [
                'action' => 'log_client_error',
                'endpoint' => 'client',
            ]);
        }
    }

    echo json_encode(['status' => 'ok']);
    exit;
}

// === HELPER FUNCTIONS (Available to Actions) ===
require_once 'lib/shared_helpers.php';
// getUserByToken and registerOrLoginUser are now in auth.php

function getRoom($userId)
{
    global $pdo;
    $stmt = $pdo->prepare("SELECT r.*, rp.is_host FROM room_players rp JOIN rooms r ON r.id = rp.room_id WHERE rp.user_id = ? ORDER BY rp.id DESC LIMIT 1");
    $stmt->execute([$userId]);
    return $stmt->fetch();
}

/**
 * Обновляет состояние игры в базе данных
 */
function updateGameState($roomId, $state)
{
    global $pdo;
    $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")
        ->execute([json_encode($state), $roomId]);
}

function sendError($message)
{
    $res = ['status' => 'error', 'message' => $message];
    if (class_exists('TelegramLogger') && TelegramLogger::$lastError) {
        $res['debug_log_error'] = TelegramLogger::$lastError;
    }
    echo json_encode($res);
    exit;
}

// === AUTHENTICATION ===

$publicActions = [
    'create_qr_login_intent',
    'poll_qr_login_intent',
    'redeem_qr_login_intent'
];

$currentUser = getUserByToken($token);
if (!$currentUser && !in_array($action, $publicActions)) {
    echo json_encode(['status' => 'auth_error']);
    exit;
}

// Lazy cleanup of expired sessions (only on get_state to avoid overhead on every action)
if ($action === 'get_state' && random_int(1, 100) === 1) {
    cleanupExpiredSessions($currentUser['id']);
}

// === ACTION ROUTING ===

$routes = [
    'create_room' => 'actions/room.php',
    'join_room' => 'actions/room.php',
    'leave_room' => 'actions/room.php',
    'kick_player' => 'actions/room.php',
    'get_state' => 'actions/room.php',
    'add_bot' => 'actions/room.php',
    'remove_bot' => 'actions/room.php',
    'toggle_room_ready' => 'actions/room.php',
    'send_room_invite_card_to_me' => 'actions/social.php',

    // Sessions
    'get_sessions' => 'actions/sessions.php',
    'revoke_session' => 'actions/sessions.php',
    'revoke_all_sessions' => 'actions/sessions.php',
    'update_session_ttl' => 'actions/sessions.php',
    'update_session_info' => 'actions/sessions.php',
    'submit_qa_bug_report' => 'actions/qa.php',

    'start_game' => 'actions/game.php',
    'stop_game' => 'actions/game.php',
    'finish_game_session' => 'actions/game.php',
    'game_action' => 'actions/game.php',

    'update_profile' => 'actions/user.php',
    'update_settings' => 'actions/user.php',
    'get_me' => 'actions/user.php', // NEW
    'toggle_like' => 'actions/user.php', // NEW
    'get_favorites' => 'actions/user.php', // NEW

    // Social
    'search_users' => 'actions/social.php', // NEW
    'add_friend' => 'actions/social.php',
    'accept_friend' => 'actions/social.php',
    'reject_friend' => 'actions/social.php',
    'cancel_friend_request' => 'actions/social.php',
    'remove_friend' => 'actions/social.php',
    'get_friends' => 'actions/social.php',
    'get_public_profile' => 'actions/social.php', // NEW
    'invite_friends' => 'actions/social.php', // NEW
    'subscribe' => 'actions/social.php',
    'unsubscribe' => 'actions/social.php',
    'get_social_graph' => 'actions/social.php',
    'get_notifications' => 'actions/social.php', // NEW
    'mark_notification_read' => 'actions/social.php', // NEW

    'get_achievements' => 'actions/social.php',

    'game_finished' => 'actions/stats.php',
    'get_leaderboard' => 'actions/stats.php',
    'get_stats' => 'actions/stats.php',
    'get_history' => 'actions/stats.php',
    'get_history_details' => 'actions/stats.php',
    'get_daily_tasks' => 'actions/gamification.php',
    'claim_daily_task' => 'actions/gamification.php',
    'generate_share_card' => 'actions/share.php',

    'make_room_public' => 'actions/room.php',
    'update_room_settings' => 'actions/room.php',
    'get_public_rooms' => 'actions/room.php',
    'quick_play' => 'actions/room.php',
    'get_local_rooms' => 'actions/room.php',
    'create_scheduled_game' => 'actions/scheduled_games.php',
    'get_scheduled_games' => 'actions/scheduled_games.php',
    'reschedule_scheduled_game' => 'actions/scheduled_games.php',
    'subscribe_scheduled_game' => 'actions/scheduled_games.php',
    'unsubscribe_scheduled_game' => 'actions/scheduled_games.php',
    'open_scheduled_game' => 'actions/scheduled_games.php',
    'cancel_scheduled_game' => 'actions/scheduled_games.php',
    'send_scheduled_game_manual_reminder' => 'actions/scheduled_games.php',
    'wordclash_dictionary_get' => 'actions/wordclash_dictionary.php',
    'wordclash_dictionary_action' => 'actions/wordclash_dictionary.php',
    'wordclash_dictionary_suggest' => 'actions/wordclash_dictionary.php',
    'wordclash_dictionary_review_suggestion' => 'actions/wordclash_dictionary.php',

    'admin_stats' => 'actions/admin.php',
    'admin_telegram_logger_check' => 'actions/admin.php',
    'reset_leaderboard' => 'actions/admin.php',
    'seed_achievements' => 'actions/admin.php',
    'setup_reactions' => 'actions/admin.php', // NEW
    'db_doctor' => 'actions/admin.php', // NEW
    'db_repair' => 'actions/admin.php', // NEW

    // QR Auth
    'create_qr_login_intent' => 'actions/qr_auth.php',
    'poll_qr_login_intent' => 'actions/qr_auth.php',
    'scan_qr_login_intent' => 'actions/qr_auth.php',
    'approve_qr_login_intent' => 'actions/qr_auth.php',
    'deny_qr_login_intent' => 'actions/qr_auth.php',
    'redeem_qr_login_intent' => 'actions/qr_auth.php',

    // AI
    'generate_content' => 'actions/ai.php',

    // REACTIONS
    'send_reaction' => 'actions/game.php', // NEW

    // VOICE WAVE 1 & 2
    'set_room_voice_mode' => 'actions/room.php',
    'send_voice_clip' => 'actions/voice.php',
    'get_voice_clip' => 'actions/voice.php',
    'get_live_voice_token' => 'actions/voice.php',

    // PAYMENTS
    'create_invoice' => 'actions/payment.php',
];

if (isset($routes[$action])) {
    $routeFile = $routes[$action];
    if (file_exists($routeFile)) {
        require_once $routeFile;
        $funcName = "action_$action";

        if (function_exists($funcName)) {
            try {
                require_once __DIR__ . '/lib/realtime.php';
                moodWatchMutation($pdo, $action, $currentUser);
                $funcName($pdo, $currentUser, $_POST);
            } catch (Throwable $e) {
                TelegramLogger::logError('api', [
                    'message' => $e->getMessage(),
                    'code' => $e->getCode(),
                    'stack' => $e->getTraceAsString()
                ], [
                    'user_id' => $currentUser['id'] ?? null,
                    'action' => $action,
                    'endpoint' => $_SERVER['REQUEST_URI'] ?? '/server/api.php'
                ]);
                sendError('Server Error');
            }
        } else {
            TelegramLogger::log("Action Not Found in File", [
                'action' => $action,
                'func' => $funcName,
                'file' => $routeFile,
                'file_exists' => true,
                'files_included' => get_included_files()
            ]);
            sendError('Action not implemented');
        }
    } else {
        TelegramLogger::log("Route File Not Found", ['action' => $action, 'file' => $routeFile]);
        sendError('Action file missing');
    }
} else {
    $safeAction = preg_replace('/[^a-zA-Z0-9_.-]/', '', (string) $action);
    if ($safeAction === '') {
        $safeAction = '(empty)';
    }
    if (mb_strlen($safeAction, 'UTF-8') > 64) {
        $safeAction = mb_substr($safeAction, 0, 64, 'UTF-8');
    }
    $rateKey = hash('sha256', ($safeAction) . '|' . (string) ($_SERVER['HTTP_HOST'] ?? 'cli'));
    $rateFile = rtrim(sys_get_temp_dir(), '/\\') . '/pgb_unknown_action_rl_' . substr($rateKey, 0, 20) . '.txt';
    $now = time();
    $lastLogged = is_file($rateFile) ? (int) @file_get_contents($rateFile) : 0;
    if (($now - $lastLogged) >= 60) {
        @file_put_contents($rateFile, (string) $now, LOCK_EX);
        TelegramLogger::logError('api', [
            'message' => 'Unknown action: ' . $safeAction,
            'code' => 'UNKNOWN_ACTION',
        ], [
            'user_id' => $currentUser['id'] ?? null,
            'action' => $safeAction,
            'endpoint' => $_SERVER['REQUEST_URI'] ?? '/server/api.php',
            'method' => $_SERVER['REQUEST_METHOD'] ?? 'POST',
        ]);
    }
    sendError('Unknown action');
}
