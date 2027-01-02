<?php
declare(strict_types=1);

// Voice Wave 2 (LiveKit) integration & unit test:
// - HS256 JWT generation & signature verification (no external dependencies)
// - Video grant strictly enforces microphone-only publishing (canPublishSources=['microphone'], canPublishData=false)
// - Prefix isolation (prod_room_ vs dev_room_) and ws_url selection
// - Enabling voice_mode='live' via set_room_voice_mode and update_room_settings + get_state exposure
// - Guards: outsider denied, wrong room_id denied, solo (1 human or 1 human + bot) denied, non-live mode denied, missing config denied
// - Routing in server/api.php & token preservation in server/lib/beta.php

define('BOT_TOKEN', 'voice_wave2_unit_test_bot_token_12345');
define('IP_SALT', 'voice_wave2_unit_test_ip_salt_67890');
define('PUBLIC_BOT_USERNAME', 'moodonapp');

if (!class_exists('TelegramLogger')) {
    class TelegramLogger
    {
        public static array $logs = [];
        public static function logEvent($channel, $message, $payload = []): void {}
        public static function logError($channel, $error = [], $context = []): void {}
        public static function log($message, $context = []): void
        {
            self::$logs[] = ['message' => (string) $message, 'context' => is_array($context) ? $context : []];
        }
        public static function sendAnalytics($event, $details = ''): void {}
    }
}

class VoiceWave2TestError extends RuntimeException {}

if (!function_exists('sendError')) {
    function sendError($message): void
    {
        throw new VoiceWave2TestError((string) $message);
    }
}

require_once __DIR__ . '/../server/lib/shared_helpers.php';
require_once __DIR__ . '/../server/lib/room_lifecycle.php';
require_once __DIR__ . '/../server/lib/schema_ensure.php';
require_once __DIR__ . '/../server/actions/room.php';
require_once __DIR__ . '/../server/actions/voice.php';

function assertV2(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
}

function expectV2Error(callable $fn, string $expectedSubstr, string $label): void
{
    try {
        ob_start();
        $fn();
        $out = (string) ob_get_clean();
        throw new RuntimeException("FAIL [$label]: expected error containing '$expectedSubstr', got output: $out");
    } catch (VoiceWave2TestError $e) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        assertV2(
            mb_strpos($e->getMessage(), $expectedSubstr) !== false,
            "[$label] expected message containing '$expectedSubstr', got: '{$e->getMessage()}'"
        );
    }
}

function runV2JsonAction(callable $fn): array
{
    ob_start();
    try {
        $fn();
        $raw = (string) ob_get_clean();
    } catch (Throwable $e) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        throw $e;
    }
    $decoded = json_decode($raw, true);
    assertV2(is_array($decoded), 'Expected JSON response, got: ' . $raw);
    return $decoded;
}

function base64UrlDecodeStrict(string $b64): string
{
    $pad = strlen($b64) % 4;
    if ($pad > 0) {
        $b64 .= str_repeat('=', 4 - $pad);
    }
    $decoded = base64_decode(strtr($b64, '-_', '+/'), true);
    assertV2($decoded !== false, 'Valid base64url segment');
    return $decoded;
}

function verifyAndDecodeHs256Jwt(string $jwt, string $secret): array
{
    $parts = explode('.', $jwt);
    assertV2(count($parts) === 3, 'JWT has 3 dot-separated parts');
    [$hB64, $pB64, $sB64] = $parts;

    assertV2(strpos($hB64, '=') === false && strpos($pB64, '=') === false && strpos($sB64, '=') === false, 'JWT uses unpadded base64url');

    $header = json_decode(base64UrlDecodeStrict($hB64), true);
    $payload = json_decode(base64UrlDecodeStrict($pB64), true);
    $sig = base64UrlDecodeStrict($sB64);

    assertV2(is_array($header) && ($header['alg'] ?? '') === 'HS256' && ($header['typ'] ?? '') === 'JWT', 'JWT header is HS256/JWT');
    assertV2(is_array($payload), 'JWT payload is JSON object');

    $expectedSig = hash_hmac('sha256', $hB64 . '.' . $pB64, $secret, true);
    assertV2(hash_equals($expectedSig, $sig), 'JWT HS256 signature matches expected HMAC');

    return ['header' => $header, 'payload' => $payload];
}

// Isolated in-memory SQLite DB
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec("
    CREATE TABLE users (
        id INTEGER PRIMARY KEY,
        telegram_id INTEGER,
        first_name TEXT NOT NULL,
        photo_url TEXT DEFAULT NULL,
        custom_name TEXT DEFAULT NULL,
        custom_avatar TEXT DEFAULT NULL,
        is_tester INTEGER NOT NULL DEFAULT 0,
        hide_profile_badge INTEGER NOT NULL DEFAULT 0,
        is_bot INTEGER NOT NULL DEFAULT 0,
        last_seen_at TEXT DEFAULT NULL
    );
    CREATE TABLE rooms (
        id INTEGER PRIMARY KEY,
        room_code TEXT NOT NULL,
        host_user_id INTEGER NOT NULL,
        password TEXT DEFAULT NULL,
        ip_hash TEXT DEFAULT NULL,
        game_type TEXT NOT NULL DEFAULT 'durak',
        status TEXT NOT NULL DEFAULT 'waiting',
        game_state TEXT DEFAULT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE room_players (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        room_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        is_host INTEGER NOT NULL DEFAULT 0,
        score INTEGER NOT NULL DEFAULT 0,
        is_bot INTEGER NOT NULL DEFAULT 0,
        bot_difficulty TEXT DEFAULT NULL,
        is_ready INTEGER NOT NULL DEFAULT 0,
        last_active TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE room_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        room_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        type TEXT NOT NULL,
        payload TEXT NOT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE public_rooms (
        room_id INTEGER PRIMARY KEY,
        title TEXT DEFAULT '',
        description TEXT DEFAULT '',
        visibility TEXT DEFAULT 'public'
    );
    CREATE TABLE user_favorites (
        user_id INTEGER NOT NULL,
        game_id TEXT NOT NULL
    );
    CREATE TABLE notifications (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        type TEXT NOT NULL,
        is_read INTEGER NOT NULL DEFAULT 0
    );
");

if (!function_exists('getRoom')) {
    function getRoom($userId)
    {
        global $pdo;
        $stmt = $pdo->prepare("SELECT r.*, rp.is_host FROM room_players rp JOIN rooms r ON r.id = rp.room_id WHERE rp.user_id = ? ORDER BY rp.id DESC LIMIT 1");
        $stmt->execute([$userId]);
        return $stmt->fetch();
    }
}

$tmpStampDir = rtrim(sys_get_temp_dir(), '/\\') . '/moodon_voice_w2_test_' . bin2hex(random_bytes(5));
mkdir($tmpStampDir, 0770, true);

try {
    ensureVoiceWave1Schema($pdo, $tmpStampDir, 'w2_' . bin2hex(random_bytes(4)));

    $pdo->exec("
        INSERT INTO users (id, telegram_id, first_name, custom_name, is_bot) VALUES
            (1, 20001, 'Anton', 'Антон Хост', 0),
            (2, 20002, 'Maria', NULL, 0),
            (3, 20003, 'Outsider', NULL, 0),
            (99, 99901, 'BotAlpha', NULL, 1);
        INSERT INTO rooms (id, room_code, host_user_id, game_type, status) VALUES
            (42, 'LIVE42', 1, 'durak', 'waiting'),
            (43, 'OTHR43', 3, 'durak', 'waiting');
        INSERT INTO room_players (room_id, user_id, is_host, is_bot, is_ready) VALUES
            (42, 1, 1, 0, 1),
            (42, 99, 0, 1, 1),
            (43, 3, 1, 0, 1);
    ");

    $hostUser = ['id' => 1, 'first_name' => 'Anton', 'custom_name' => 'Антон Хост'];
    $guestUser = ['id' => 2, 'first_name' => 'Maria'];
    $outsiderUser = ['id' => 3, 'first_name' => 'Outsider'];

    $prodCfg = [
        'api_key' => 'APIprodtestkey12345',
        'api_secret' => 'prod_super_secret_hmac_key_0123456789abcdef',
        'ws_url' => 'wss://moodon.top/livekit',
        'room_prefix' => 'prod',
    ];
    $devCfg = [
        'api_key' => 'APIdevtestkey987654',
        'api_secret' => 'dev_super_secret_hmac_key_fedcba9876543210',
        'ws_url' => 'wss://dev.moodon.top/livekit',
        'room_prefix' => 'dev',
    ];

    // 1. Host switches voice_mode to 'live' via set_room_voice_mode AND update_room_settings
    $setLiveRes = runV2JsonAction(fn() => action_set_room_voice_mode($pdo, $hostUser, ['voice_mode' => 'live']));
    assertV2($setLiveRes['status'] === 'ok' && $setLiveRes['voice_mode'] === 'live', 'set_room_voice_mode allows live');

    $stateRes = runV2JsonAction(fn() => action_get_state($pdo, $hostUser, []));
    assertV2(($stateRes['room']['voice_mode'] ?? '') === 'live', 'get_state preserves voice_mode=live');

    $updOffRes = runV2JsonAction(fn() => action_update_room_settings($pdo, $hostUser, ['voice_mode' => 'ptt']));
    assertV2($updOffRes['voice_mode'] === 'ptt', 'update_room_settings switches to ptt');

    $updLiveRes = runV2JsonAction(fn() => action_update_room_settings($pdo, $hostUser, ['voice_mode' => 'live']));
    assertV2($updLiveRes['status'] === 'ok' && $updLiveRes['voice_mode'] === 'live', 'update_room_settings allows live');
    echo "✓ 1. Switching voice_mode='live' via set_room_voice_mode, update_room_settings, and get_state\n";

    // 2. Solo guard: 1 human + 1 bot must be rejected
    expectV2Error(
        fn() => action_get_live_voice_token($pdo, $hostUser, [], ['livekit_config' => $prodCfg, 'now' => 1700000000]),
        'минимум 2',
        'solo room (1 human + 1 bot) rejected'
    );

    // Add second human to room 42
    $pdo->exec("INSERT INTO room_players (room_id, user_id, is_host, is_bot, is_ready) VALUES (42, 2, 0, 0, 1)");

    // 3. Missing config guard (no constants defined and empty options) + TelegramLogger::log
    TelegramLogger::$logs = [];
    expectV2Error(
        fn() => action_get_live_voice_token($pdo, $hostUser, [], ['now' => 1700000000]),
        'временно недоступен',
        'missing LiveKit config rejected'
    );
    $foundMissingLog = false;
    foreach (TelegramLogger::$logs as $entry) {
        if ($entry['message'] === 'Voice Live Config Missing' && (($entry['context']['user_id'] ?? null) === 1)) {
            $foundMissingLog = true;
            break;
        }
    }
    assertV2($foundMissingLog, 'missing LiveKit config logs Voice Live Config Missing with user_id via TelegramLogger::log');

    // 4. Outsider guard: user 3 is in room 43, tries to request room 42
    expectV2Error(
        fn() => action_get_live_voice_token($pdo, $outsiderUser, ['room_id' => 42], ['livekit_config' => $prodCfg, 'now' => 1700000000]),
        'не находитесь в комнате',
        'outsider denied access to room 42'
    );

    // User without any room
    $noRoomUser = ['id' => 777, 'first_name' => 'Stranger'];
    expectV2Error(
        fn() => action_get_live_voice_token($pdo, $noRoomUser, [], ['livekit_config' => $prodCfg, 'now' => 1700000000]),
        'не находитесь в комнате',
        'user not in any room rejected'
    );

    // 5. Non-live room mode rejected
    $pdo->exec("UPDATE rooms SET voice_mode = 'ptt' WHERE id = 42");
    expectV2Error(
        fn() => action_get_live_voice_token($pdo, $hostUser, [], ['livekit_config' => $prodCfg, 'now' => 1700000000]),
        'не включён',
        'ptt mode rejected for live token'
    );
    $pdo->exec("UPDATE rooms SET voice_mode = 'live' WHERE id = 42");
    echo "✓ 2. Access guards (solo+bot, outsider, no room, non-live mode, missing config)\n";

    // 6. Valid prod token generation + strict HS256 JWT verification + mic-only grant
    $t0 = 1700000000;
    $prodRes = runV2JsonAction(fn() => action_get_live_voice_token($pdo, $hostUser, [], [
        'livekit_config' => $prodCfg,
        'now' => $t0,
    ]));

    assertV2($prodRes['status'] === 'ok', 'prod token status ok');
    assertV2($prodRes['ws_url'] === 'wss://moodon.top/livekit', 'prod ws_url matches');
    assertV2($prodRes['room_name'] === 'prod_room_42', 'prod room_name uses prod_room_ prefix');
    assertV2($prodRes['participant_identity'] === 'u_1', 'participant_identity is u_1');
    assertV2(is_string($prodRes['token']) && strlen($prodRes['token']) > 40, 'non-empty JWT returned');

    $prodJwt = verifyAndDecodeHs256Jwt($prodRes['token'], $prodCfg['api_secret']);
    $p = $prodJwt['payload'];
    assertV2($p['iss'] === $prodCfg['api_key'], 'JWT iss matches LIVEKIT_API_KEY');
    assertV2($p['sub'] === 'u_1', 'JWT sub is u_1');
    assertV2($p['name'] === 'Антон Хост', 'JWT name uses display name');
    assertV2($p['iat'] === $t0 && $p['nbf'] === $t0, 'JWT iat and nbf set to now');
    assertV2($p['exp'] === $t0 + 7200, 'JWT TTL is 2 hours (7200s)');

    $video = $p['video'] ?? [];
    assertV2(($video['roomJoin'] ?? false) === true, 'video.roomJoin is true');
    assertV2(($video['room'] ?? '') === 'prod_room_42', 'video.room is prod_room_42');
    assertV2(($video['canPublish'] ?? false) === true, 'video.canPublish is true');
    assertV2(($video['canSubscribe'] ?? false) === true, 'video.canSubscribe is true');
    assertV2(($video['canPublishData'] ?? true) === false, 'video.canPublishData is strictly false');
    assertV2(($video['canPublishSources'] ?? null) === ['microphone'], 'video.canPublishSources is strictly ["microphone"]');
    echo "✓ 3. HS256 JWT signature, 2h TTL, and strict microphone-only video grant verified\n";

    // 7. Prefix isolation: same room ID 42 on dev produces dev_room_42 and dev ws_url & signature
    $devRes = runV2JsonAction(fn() => action_get_live_voice_token($pdo, $guestUser, [], [
        'livekit_config' => $devCfg,
        'now' => $t0,
    ]));
    assertV2($devRes['status'] === 'ok', 'dev token status ok');
    assertV2($devRes['ws_url'] === 'wss://dev.moodon.top/livekit', 'dev ws_url matches');
    assertV2($devRes['room_name'] === 'dev_room_42', 'dev room_name uses dev_room_ prefix');
    assertV2($devRes['participant_identity'] === 'u_2', 'guest participant_identity is u_2');

    $devJwt = verifyAndDecodeHs256Jwt($devRes['token'], $devCfg['api_secret']);
    assertV2($devJwt['payload']['video']['room'] === 'dev_room_42', 'dev JWT room isolated from prod');
    assertV2($devJwt['payload']['name'] === 'Maria', 'guest JWT name matches first_name');
    assertV2($devRes['room_name'] !== $prodRes['room_name'], 'prod_room_ and dev_room_ are strictly disjoint');
    echo "✓ 4. Prefix isolation (prod_room_42 vs dev_room_42) verified\n";

    // 8. Static routing checks in server/api.php and server/lib/beta.php
    $apiSrc = (string) file_get_contents(__DIR__ . '/../server/api.php');
    assertV2(strpos($apiSrc, "'get_live_voice_token' => 'actions/voice.php'") !== false, 'server/api.php registers get_live_voice_token');

    $betaSrc = (string) file_get_contents(__DIR__ . '/../server/lib/beta.php');
    assertV2(strpos($betaSrc, "'get_live_voice_token'") !== false, 'server/lib/beta.php handles get_live_voice_token');
    assertV2(strpos($betaSrc, "\$action !== 'get_live_voice_token'") !== false, 'server/lib/beta.php preserves LiveKit token in betaForward');
    echo "✓ 5. Routing in server/api.php and token forwarding in server/lib/beta.php verified\n";

    echo "ALL VOICE WAVE 2 LIVEKIT PHP TESTS PASSED!\n";
} finally {
    foreach (scandir($tmpStampDir) ?: [] as $f) {
        if ($f !== '.' && $f !== '..') {
            @unlink($tmpStampDir . DIRECTORY_SEPARATOR . $f);
        }
    }
    @rmdir($tmpStampDir);
}
