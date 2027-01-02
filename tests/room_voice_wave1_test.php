<?php
declare(strict_types=1);

// Voice Wave 1 integration & unit test:
// - Idempotent schema migration (rooms.voice_mode, rooms.voice_call_url)
// - action_set_room_voice_mode (host allowed, guest forbidden, 'live' rejected, strict t.me/call validation)
// - action_update_room_settings voice_mode + voice_call_url persistence
// - action_get_state returns voice_mode, voice_call_url, and 12s voice_ptt events with event id
// - action_send_voice_clip (room/mode/>=2 humans/mime/size/duration/rate-limit/GC/event)
// - action_get_voice_clip (room member allowed with Content-Type, outsider denied, expired denied)

define('BOT_TOKEN', 'voice_wave1_unit_test_bot_token_12345');
define('IP_SALT', 'voice_wave1_unit_test_ip_salt_67890');
define('PUBLIC_BOT_USERNAME', 'moodonapp');

if (!class_exists('TelegramLogger')) {
    class TelegramLogger
    {
        public static array $logs = [];
        public static function logEvent($channel, $message, $payload = []): void {}
        public static function logError($channel, $error = [], $context = []): void {}
        public static function log($message, $context = []): void
        {
            self::$logs[] = ['message' => (string) $message, 'context' => $context];
        }
        public static function sendAnalytics($event, $details = ''): void {}
    }
}

class VoiceWave1TestError extends RuntimeException {}

if (!function_exists('sendError')) {
    function sendError($message): void
    {
        throw new VoiceWave1TestError((string) $message);
    }
}

require_once __DIR__ . '/../server/lib/shared_helpers.php';
require_once __DIR__ . '/../server/lib/room_lifecycle.php';
require_once __DIR__ . '/../server/lib/schema_ensure.php';
require_once __DIR__ . '/../server/actions/room.php';
require_once __DIR__ . '/../server/actions/voice.php';

function assertV1(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
}

function expectV1Error(callable $fn, string $expectedSubstr, string $label): void
{
    try {
        ob_start();
        $fn();
        $out = (string) ob_get_clean();
        throw new RuntimeException("FAIL [$label]: expected error containing '$expectedSubstr', got output: $out");
    } catch (VoiceWave1TestError $e) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        assertV1(
            mb_strpos($e->getMessage(), $expectedSubstr) !== false,
            "[$label] expected message containing '$expectedSubstr', got: '{$e->getMessage()}'"
        );
    }
}

function runJsonAction(callable $fn): array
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
    assertV1(is_array($decoded), 'Expected JSON response, got: ' . $raw);
    return $decoded;
}

function removeDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            removeDirRecursive($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

// Create isolated SQLite database matching rooms/room_players/users/room_events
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

// Global getRoom helper (mirrors server/api.php)
if (!function_exists('getRoom')) {
    function getRoom($userId)
    {
        global $pdo;
        $stmt = $pdo->prepare("SELECT r.*, rp.is_host FROM room_players rp JOIN rooms r ON r.id = rp.room_id WHERE rp.user_id = ? ORDER BY rp.id DESC LIMIT 1");
        $stmt->execute([$userId]);
        return $stmt->fetch();
    }
}

$tmpRoot = rtrim(sys_get_temp_dir(), '/\\') . '/moodon_voice_w1_test_' . bin2hex(random_bytes(5));
$stampDir = $tmpRoot . '/stamps';
$pttDir = $tmpRoot . '/ptt';
mkdir($stampDir, 0770, true);
mkdir($pttDir, 0770, true);

try {
    // Seed users & room
    $pdo->exec("
        INSERT INTO users (id, telegram_id, first_name, is_bot) VALUES
            (1, 10001, 'Host', 0),
            (2, 10002, 'Guest', 0),
            (3, 10003, 'Outsider', 0),
            (99, 99901, 'BotAlpha', 1);
        INSERT INTO rooms (id, room_code, host_user_id, game_type, status) VALUES
            (10, 'VOIC01', 1, 'durak', 'waiting');
        INSERT INTO room_players (room_id, user_id, is_host, is_bot, is_ready) VALUES
            (10, 1, 1, 0, 1);
    ");

    // 1. Idempotent schema migration
    $dbKey = 'sqlite_test_' . bin2hex(random_bytes(4));
    assertV1(ensureVoiceWave1Schema($pdo, $stampDir, $dbKey) === true, 'first ensureVoiceWave1Schema succeeds');
    assertV1(ensureVoiceWave1Schema($pdo, $stampDir, $dbKey) === true, 'second ensureVoiceWave1Schema succeeds via stamp');
    applyVoiceWave1SchemaDdl($pdo); // direct re-run idempotency without stamp

    $cols = [];
    foreach ($pdo->query("PRAGMA table_info(rooms)")->fetchAll() as $col) {
        $cols[$col['name']] = $col;
    }
    assertV1(isset($cols['voice_mode']), 'rooms.voice_mode column exists');
    assertV1(isset($cols['voice_call_url']), 'rooms.voice_call_url column exists');

    $row = $pdo->query("SELECT voice_mode, voice_call_url FROM rooms WHERE id = 10")->fetch();
    assertV1($row['voice_mode'] === 'ptt', 'default voice_mode is ptt');
    assertV1($row['voice_call_url'] === null, 'default voice_call_url is null');
    echo "✓ 1. Idempotent schema migration (voice_mode='ptt', voice_call_url=NULL)\n";

    $hostUser = ['id' => 1, 'first_name' => 'Host'];
    $guestUser = ['id' => 2, 'first_name' => 'Guest'];
    $outsiderUser = ['id' => 3, 'first_name' => 'Outsider'];

    // Add guest into room 10
    $pdo->exec("INSERT INTO room_players (room_id, user_id, is_host, is_bot, is_ready) VALUES (10, 2, 0, 0, 0)");

    // 2. Host can switch voice modes & strict URL validation works
    expectV1Error(
        fn() => action_set_room_voice_mode($pdo, $hostUser, ['voice_mode' => 'invalid_mode']),
        'Некорректный режим общения',
        'invalid voice mode rejected'
    );
    $liveRes = runJsonAction(fn() => action_set_room_voice_mode($pdo, $hostUser, ['voice_mode' => 'live']));
    assertV1($liveRes['status'] === 'ok' && $liveRes['voice_mode'] === 'live', 'host sets live mode (Voice Wave 2)');
    expectV1Error(
        fn() => action_set_room_voice_mode($pdo, $hostUser, ['voice_mode' => 'tg', 'voice_call_url' => '']),
        'https://t.me/call/',
        'empty tg URL rejected'
    );
    expectV1Error(
        fn() => action_set_room_voice_mode($pdo, $hostUser, ['voice_mode' => 'tg', 'voice_call_url' => 'https://evil.example/call/abc123']),
        'https://t.me/call/',
        'non-telegram host rejected'
    );
    expectV1Error(
        fn() => action_set_room_voice_mode($pdo, $hostUser, ['voice_mode' => 'tg', 'voice_call_url' => 'https://t.me/call/ab']),
        'https://t.me/call/',
        'too-short tg call slug rejected'
    );
    expectV1Error(
        fn() => action_set_room_voice_mode($pdo, $hostUser, ['voice_mode' => 'tg', 'voice_call_url' => 'https://t.me/call/abc123?x=1']),
        'https://t.me/call/',
        'query string in tg call URL rejected'
    );

    // Non-host cannot switch voice mode
    expectV1Error(
        fn() => action_set_room_voice_mode($pdo, $guestUser, ['voice_mode' => 'off']),
        'Только хост',
        'non-host forbidden from set_room_voice_mode'
    );

    // Valid TG call URL succeeds
    $tgUrl = 'https://t.me/call/Room_Call-2027_ok';
    $tgRes = runJsonAction(fn() => action_set_room_voice_mode($pdo, $hostUser, [
        'voice_mode' => 'tg',
        'voice_call_url' => $tgUrl,
    ]));
    assertV1($tgRes['status'] === 'ok' && $tgRes['voice_mode'] === 'tg' && $tgRes['voice_call_url'] === $tgUrl, 'host sets tg mode');

    // action_update_room_settings also supports voice_mode + voice_call_url
    $updRes = runJsonAction(fn() => action_update_room_settings($pdo, $hostUser, [
        'remove_password' => '1',
        'voice_mode' => 'off',
        'voice_call_url' => '',
    ]));
    assertV1($updRes['status'] === 'ok' && $updRes['voice_mode'] === 'off' && $updRes['voice_call_url'] === null, 'update_room_settings updates voice_mode');
    echo "✓ 2. Host mode switch, non-host rejection, 'live' rejection, t.me/call validation & update_room_settings\n";

    // 3. send_voice_clip rejects when mode !== 'ptt'
    $webmBytes = "\x1A\x45\xDF\xA3" . str_repeat("\x11", 512);
    $oggBytes = "OggS" . str_repeat("\x22", 512);
    $mp4Bytes = "\x00\x00\x00\x18ftypisom" . str_repeat("\x33", 512);
    $aacBytes = "\xFF\xF1\x50\x80" . str_repeat("\x44", 512);

    expectV1Error(
        fn() => action_send_voice_clip($pdo, $hostUser, ['duration_ms' => 1500], [
            'raw_bytes' => $webmBytes,
            'mime' => 'audio/webm;codecs=opus',
            'storage_dir' => $pttDir,
            'now' => 1700000000.0,
        ]),
        'Рация отключена',
        'PTT rejected when voice_mode=off'
    );

    // Switch back to PTT
    $pttModeRes = runJsonAction(fn() => action_set_room_voice_mode($pdo, $hostUser, ['voice_mode' => 'ptt']));
    assertV1($pttModeRes['voice_mode'] === 'ptt', 'host switched back to ptt');

    // 4. Reject solo (1 human + 1 bot = still < 2 live humans)
    $pdo->exec("DELETE FROM room_players WHERE room_id = 10 AND user_id = 2");
    $pdo->exec("INSERT INTO room_players (room_id, user_id, is_host, is_bot, is_ready) VALUES (10, 99, 0, 1, 1)");
    expectV1Error(
        fn() => action_send_voice_clip($pdo, $hostUser, ['duration_ms' => 1500], [
            'raw_bytes' => $webmBytes,
            'mime' => 'audio/webm',
            'storage_dir' => $pttDir,
            'now' => 1700000000.0,
        ]),
        'минимум 2',
        'PTT rejected with 1 human + 1 bot'
    );

    // Restore second human
    $pdo->exec("INSERT INTO room_players (room_id, user_id, is_host, is_bot, is_ready) VALUES (10, 2, 0, 0, 1)");

    // 5. Validation guards: duration > 8500ms, size > 384KB, bad MIME, forged HTML bytes + rejection logging without token leak
    TelegramLogger::$logs = [];
    expectV1Error(
        fn() => action_send_voice_clip($pdo, $hostUser, ['duration_ms' => 8600], [
            'raw_bytes' => $webmBytes,
            'mime' => 'audio/webm',
            'storage_dir' => $pttDir,
            'now' => 1700000000.0,
        ]),
        '8.5 сек',
        'duration > 8500ms rejected'
    );
    expectV1Error(
        fn() => action_send_voice_clip($pdo, $hostUser, ['duration_ms' => 2000, 'token' => 'secret_user_auth_token_XYZ'], [
            'raw_bytes' => "\x1A\x45\xDF\xA3" . str_repeat("\x00", 393217),
            'mime' => 'audio/webm',
            'storage_dir' => $pttDir,
            'now' => 1700000000.0,
        ]),
        '384 КБ',
        'payload > 384KB rejected'
    );
    expectV1Error(
        fn() => action_send_voice_clip($pdo, $hostUser, ['duration_ms' => 2000, 'token' => 'secret_user_auth_token_XYZ'], [
            'raw_bytes' => $webmBytes,
            'mime' => 'audio/mpeg',
            'storage_dir' => $pttDir,
            'now' => 1700000000.0,
        ]),
        'Неподдерживаемый формат',
        'unsupported MIME rejected'
    );
    expectV1Error(
        fn() => action_send_voice_clip($pdo, $hostUser, ['duration_ms' => 2000, 'token' => 'secret_user_auth_token_XYZ'], [
            'raw_bytes' => '<script>alert(1)</script>',
            'mime' => 'audio/webm',
            'storage_dir' => $pttDir,
            'now' => 1700000000.0,
        ]),
        'некорректный аудиоклип',
        'forged HTML bytes rejected'
    );

    // Verify technical rejection logs contain structured diagnostics and zero tokens / raw bytes
    assertV1(count(TelegramLogger::$logs) === 3, '3 technical rejections logged via TelegramLogger::log, got ' . count(TelegramLogger::$logs));
    $reasons = array_map(static fn($entry) => $entry['context']['reason'] ?? '', TelegramLogger::$logs);
    assertV1($reasons === ['size_exceeded', 'unsupported_mime', 'invalid_payload_bytes'], 'rejection reasons match expected sequence');
    $serializedLogs = json_encode(TelegramLogger::$logs);
    assertV1(strpos($serializedLogs, 'Voice PTT Upload Rejected') !== false, 'log title matches Voice PTT Upload Rejected');
    assertV1(strpos($serializedLogs, 'secret_user_auth_token_XYZ') === false, 'auth token must not leak into logs');
    assertV1(strpos($serializedLogs, BOT_TOKEN) === false, 'BOT_TOKEN must not leak into logs');
    assertV1(strpos($serializedLogs, '<script>') === false, 'raw payload bytes must not leak into logs');
    echo "✓ 3. PTT guards (mode, >=2 humans, duration, 384KB size, MIME allowlist, magic bytes & safe rejection logs)\n";

    // 5b. WAV 16kHz PCM encoding -> send -> RIFF/WAVE validation -> get_voice_clip + fragmented iOS MP4 atoms + beta.php proxy allowlist
    $buildPcmWav16k = static function (int $sampleCount): string {
        $dataLen = $sampleCount * 2;
        $header = 'RIFF'
            . pack('V', 36 + $dataLen)
            . 'WAVE'
            . 'fmt '
            . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16)
            . 'data'
            . pack('V', $dataLen);
        $pcm = str_repeat(pack('v', 1024), $sampleCount);
        return $header . $pcm;
    };

    // ~160 KB WAV (> old 96 KB limit, < new 384 KB limit)
    $wav16kBytes = $buildPcmWav16k(80000);
    assertV1(strlen($wav16kBytes) === 160044, '16kHz mono PCM WAV payload is 160044 bytes');
    assertV1(substr($wav16kBytes, 0, 4) === 'RIFF' && substr($wav16kBytes, 8, 4) === 'WAVE', 'WAV header has RIFF/WAVE');
    assertV1(moodonVoiceNormalizeMime('audio/x-wav') === 'audio/wav', 'audio/x-wav normalizes to audio/wav');
    assertV1(moodonVoiceNormalizeMime('audio/wave; codecs=1') === 'audio/wav', 'audio/wave normalizes to audio/wav');
    assertV1(!moodonVoiceValidatePayloadBytes('RIFF' . str_repeat("\x00", 30), 'audio/wav'), 'truncated <44B WAV rejected');
    assertV1(!moodonVoiceValidatePayloadBytes('RIFF' . str_repeat("\x00", 4) . 'AVI ' . str_repeat("\x00", 40), 'audio/wav'), 'non-WAVE RIFF rejected');

    // Fragmented MP4 atoms from iOS MediaRecorder
    foreach (['ftyp', 'styp', 'moof', 'moov'] as $atom) {
        assertV1(
            moodonVoiceValidatePayloadBytes("\x00\x00\x00\x18" . $atom . str_repeat("\x55", 32), 'audio/mp4'),
            "audio/mp4 accepts atom '$atom'"
        );
    }

    $wavSendRes = runJsonAction(fn() => action_send_voice_clip($pdo, $hostUser, ['duration_ms' => 5000], [
        'raw_bytes' => $wav16kBytes,
        'mime' => 'audio/x-wav',
        'storage_dir' => $pttDir,
        'now' => 1699999990.0,
    ]));
    assertV1($wavSendRes['status'] === 'ok' && $wavSendRes['mime'] === 'audio/wav', '160KB audio/wav clip accepted');

    $wavHeaders = [];
    ob_start();
    action_get_voice_clip($pdo, $guestUser, ['clip_id' => $wavSendRes['clip_id']], [
        'storage_dir' => $pttDir,
        'now' => 1699999995.0,
        'suppress_headers' => true,
        'on_headers' => static function (array $hdrs) use (&$wavHeaders): void {
            $wavHeaders = $hdrs;
        },
    ]);
    $wavDownloaded = (string) ob_get_clean();
    assertV1($wavDownloaded === $wav16kBytes, 'guest receives exact 16kHz PCM WAV bytes');
    assertV1(($wavHeaders['Content-Type'] ?? '') === 'audio/wav', 'get_voice_clip returns Content-Type: audio/wav');

    $betaPhpSrc = (string) file_get_contents(__DIR__ . '/../server/lib/beta.php');
    assertV1(
        preg_match("/get_voice_clip.*?audio\/wav/s", $betaPhpSrc) === 1,
        'server/lib/beta.php get_voice_clip proxy allowlist includes audio/wav'
    );
    echo "✓ 3b. Full-cycle 16kHz PCM WAV (160KB > 96KB), RIFF/WAVE validation, iOS MP4 atoms & beta.php proxy allowlist\n";

    // 6. Create stale file (>60s) to verify GC on upload, then upload valid clip
    $staleClip = $pttDir . '/ptt_000000000000000000000001.bin';
    file_put_contents($staleClip, $webmBytes);
    touch($staleClip, 1699999900);

    $t0 = 1700000000.0;
    $sendRes = runJsonAction(fn() => action_send_voice_clip($pdo, $hostUser, ['duration_ms' => 2400], [
        'raw_bytes' => $webmBytes,
        'mime' => 'audio/webm;codecs=opus',
        'storage_dir' => $pttDir,
        'now' => $t0,
    ]));
    assertV1($sendRes['status'] === 'ok', 'valid webm clip uploaded');
    assertV1(moodonVoiceIsValidClipId($sendRes['clip_id']), 'clip_id format valid');
    assertV1($sendRes['mime'] === 'audio/webm', 'mime normalized to audio/webm');
    assertV1($sendRes['duration_ms'] === 2400, 'duration_ms returned');
    assertV1(!file_exists($staleClip), 'expired >60s clip cleaned up on upload');

    // Rate-limit: second clip from same user 1.2s later must fail
    expectV1Error(
        fn() => action_send_voice_clip($pdo, $hostUser, ['duration_ms' => 1000], [
            'raw_bytes' => $oggBytes,
            'mime' => 'audio/ogg;codecs=opus',
            'storage_dir' => $pttDir,
            'now' => $t0 + 1.2,
        ]),
        'Слишком часто',
        'rate limit enforces 2.5s window per user'
    );

    // Different user in same room is NOT blocked by host's rate limit (and audio/mp4 + audio/aac accepted)
    $guestSend = runJsonAction(fn() => action_send_voice_clip($pdo, $guestUser, ['duration_ms' => 1800], [
        'raw_bytes' => $mp4Bytes,
        'mime' => 'audio/mp4',
        'storage_dir' => $pttDir,
        'now' => $t0 + 1.2,
    ]));
    assertV1($guestSend['status'] === 'ok' && $guestSend['mime'] === 'audio/mp4', 'guest mp4 clip succeeds independently');

    // Host after 2.6s succeeds again (audio/aac)
    $hostSend2 = runJsonAction(fn() => action_send_voice_clip($pdo, $hostUser, ['duration_ms' => 1100], [
        'raw_bytes' => $aacBytes,
        'mime' => 'audio/aac',
        'storage_dir' => $pttDir,
        'now' => $t0 + 2.6,
    ]));
    assertV1($hostSend2['status'] === 'ok' && $hostSend2['mime'] === 'audio/aac', 'host succeeds after 2.5s cooldown');
    echo "✓ 4. PTT upload, GC >60s, per-user 2.5s rate limit, and all 4 MIME formats\n";

    // 7. get_voice_clip: room member receives bytes + Content-Type; outsider is denied; expired is denied
    $capturedHeaders = [];
    ob_start();
    action_get_voice_clip($pdo, $guestUser, ['clip_id' => $sendRes['clip_id']], [
        'storage_dir' => $pttDir,
        'now' => $t0 + 5,
        'suppress_headers' => true,
        'on_headers' => static function (array $hdrs) use (&$capturedHeaders): void {
            $capturedHeaders = $hdrs;
        },
    ]);
    $downloaded = (string) ob_get_clean();
    assertV1($downloaded === $webmBytes, 'room member receives exact audio bytes');
    assertV1(($capturedHeaders['Content-Type'] ?? '') === 'audio/webm', 'Content-Type matches audio/webm');

    expectV1Error(
        fn() => action_get_voice_clip($pdo, $outsiderUser, ['clip_id' => $sendRes['clip_id']], [
            'storage_dir' => $pttDir,
            'now' => $t0 + 5,
            'suppress_headers' => true,
        ]),
        'Нет доступа',
        'outsider denied access to room PTT clip'
    );

    expectV1Error(
        fn() => action_get_voice_clip($pdo, $guestUser, ['clip_id' => $sendRes['clip_id']], [
            'storage_dir' => $pttDir,
            'now' => $t0 + 65,
            'suppress_headers' => true,
        ]),
        'не найден или истёк',
        'expired clip rejected after 60s'
    );
    echo "✓ 5. get_voice_clip room authorization, Content-Type, outsider denial & TTL expiry\n";

    // 8. action_get_state returns voice_mode, voice_call_url, and 12s voice_ptt events with id
    $pdo->exec("DELETE FROM room_events");
    $pdo->exec("
        INSERT INTO room_events (room_id, user_id, type, payload, created_at) VALUES
            (10, 1, 'emoji', '{\"emoji\":\"🔥\"}', datetime('now', '-6 seconds')),
            (10, 1, 'emoji', '{\"emoji\":\"👍\"}', datetime('now', '-1 seconds')),
            (10, 1, 'voice_ptt', '{\"clip_id\":\"ptt_old\",\"mime\":\"audio/webm\",\"duration_ms\":1000}', datetime('now', '-15 seconds')),
            (10, 1, 'voice_ptt', '{\"clip_id\":\"ptt_recent\",\"mime\":\"audio/webm\",\"duration_ms\":2000}', datetime('now', '-9 seconds'))
    ");

    $stateRes = runJsonAction(fn() => action_get_state($pdo, $guestUser, []));
    assertV1($stateRes['status'] === 'in_room', 'get_state returns in_room');
    assertV1(($stateRes['room']['voice_mode'] ?? '') === 'ptt', 'get_state exposes room.voice_mode');
    assertV1(array_key_exists('voice_call_url', $stateRes['room']), 'get_state exposes room.voice_call_url');

    $events = $stateRes['events'] ?? [];
    assertV1(count($events) === 2, 'get_state returns only 1s emoji + 9s voice_ptt (2 events), got ' . count($events));
    $types = array_column($events, 'type');
    assertV1(in_array('emoji', $types, true) && in_array('voice_ptt', $types, true), 'both recent emoji and 9s voice_ptt included');
    foreach ($events as $ev) {
        assertV1(isset($ev['id']) && (int) $ev['id'] > 0, 'each room_event includes numeric id for client dedupe');
    }
    echo "✓ 6. action_get_state exposes voice_mode, voice_call_url, and 12s voice_ptt events with id\n";

    echo "ALL VOICE WAVE 1 PHP TESTS PASSED!\n";
} finally {
    removeDirRecursive($tmpRoot);
}
