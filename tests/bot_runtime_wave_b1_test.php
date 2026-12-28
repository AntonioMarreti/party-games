<?php

declare(strict_types=1);

/**
 * Wave B1 Automated Test & Full-Match Simulator Suite:
 *  - 48-bot pool self-healing (ensureBotUsersPool + fallback)
 *  - Lobby bot limits (15 bots in partybattle, spyfall rejection, auto-trim on game switch)
 *  - Registry parity between PHP (moodonGetBotGameConfig) and JS (games-config.js, lobby-stage.js)
 *  - Full host-independent BotRuntime simulations for all 6 games:
 *      1) tictactoe
 *      2) tictactoe_ultimate
 *      3) blokus (duo & standard)
 *      4) minesweeper_br (with stunned skip + bot opening)
 *      5) durak (1 human + 3 bots single-step progression via get_state)
 *      6) backgammon_game (paced step-by-step via BotRuntime)
 */

// Orchestrator mode: run each isolated case in a clean PHP process (mirrors PHP-FPM loading 1 game file per request)
$caseArg = null;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with((string) $arg, '--case=')) {
        $caseArg = substr((string) $arg, 7);
    }
}

if ($caseArg === null) {
    $cases = [
        'pool_and_lobby',
        'tictactoe',
        'tictactoe_ultimate',
        'blokus',
        'minesweeper_br',
        'durak',
        'backgammon_game',
    ];
    foreach ($cases as $c) {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg('--case=' . $c);
        passthru($cmd, $exitCode);
        if ($exitCode !== 0) {
            fwrite(STDERR, "FAILED case: {$c} (exit {$exitCode})\n");
            exit($exitCode);
        }
    }
    echo "ALL Wave B1 BotRuntime tests & 6 game simulations PASSED\n";
    exit(0);
}

// === SHARED TEST HARNESS ===

define('BOT_TOKEN', 'wave_b1_test_bot_token_123456789');
define('IP_SALT', 'wave_b1_test_ip_salt');
define('PUBLIC_BOT_USERNAME', 'moodonapp');

if (!class_exists('TelegramLogger')) {
    class TelegramLogger
    {
        public static ?string $lastError = null;
        public static function logEvent($channel, $message, $payload = []): void {}
        public static function logError($channel, $error = [], $context = []): void {}
        public static function log($message, $context = []): void {}
        public static function sendAnalytics($event, $details = ''): void {}
    }
}

class WaveB1TestError extends Error {}

function sendError($message): void
{
    throw new WaveB1TestError((string) $message);
}

function wb1Assert($cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException("ASSERTION FAILED: {$msg}");
    }
}

// Track moodNotifyRoom calls
$GLOBALS['__wsNotifiedRooms'] = [];
function moodNotifyRoom(int $roomId, int $uid = 0): void
{
    $GLOBALS['__wsNotifiedRooms'][] = ['room_id' => $roomId, 'uid' => $uid];
}

/**
 * Real SQLite PDO with lightweight MySQL syntax normalization (FOR UPDATE, INSERT IGNORE, NOW()).
 */
class WaveB1SqlitePdo extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->initSchema();
    }

    private function initSchema(): void
    {
        $this->exec("
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                telegram_id INTEGER UNIQUE,
                first_name TEXT DEFAULT '',
                username TEXT DEFAULT NULL,
                photo_url TEXT DEFAULT NULL,
                custom_name TEXT DEFAULT NULL,
                custom_avatar TEXT DEFAULT NULL,
                is_bot INTEGER DEFAULT 0,
                is_tester INTEGER DEFAULT 0,
                hide_profile_badge INTEGER DEFAULT 0,
                is_hidden_in_leaderboard INTEGER DEFAULT 0,
                xp INTEGER DEFAULT 0,
                games_played INTEGER DEFAULT 0,
                games_won INTEGER DEFAULT 0,
                last_seen_at TEXT DEFAULT NULL
            );
            CREATE TABLE rooms (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                room_code TEXT UNIQUE,
                host_user_id INTEGER,
                password TEXT DEFAULT NULL,
                ip_hash TEXT DEFAULT NULL,
                game_type TEXT DEFAULT 'lobby',
                status TEXT DEFAULT 'waiting',
                game_state TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE room_players (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                room_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                is_host INTEGER DEFAULT 0,
                score INTEGER DEFAULT 0,
                is_bot INTEGER DEFAULT 0,
                bot_difficulty TEXT DEFAULT 'medium',
                is_ready INTEGER DEFAULT 0,
                last_active TEXT DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE public_rooms (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                room_id INTEGER UNIQUE,
                title TEXT,
                description TEXT,
                visibility TEXT DEFAULT 'public'
            );
            CREATE TABLE room_invite_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                room_id INTEGER NOT NULL,
                chat_id INTEGER NOT NULL,
                message_id INTEGER NOT NULL,
                is_rich INTEGER DEFAULT 0,
                last_rendered_hash TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE game_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                room_code TEXT,
                game_type TEXT,
                host_user_id INTEGER,
                players_count INTEGER DEFAULT 0,
                duration_seconds INTEGER DEFAULT 0,
                winner_user_id INTEGER DEFAULT NULL,
                winner_name TEXT DEFAULT NULL,
                summary_text TEXT DEFAULT NULL,
                result_payload TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE game_history_players (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                game_history_id INTEGER,
                user_id INTEGER,
                score INTEGER DEFAULT 0,
                rank INTEGER DEFAULT 0,
                final_position INTEGER DEFAULT 0,
                final_score INTEGER DEFAULT 0,
                xp_gained INTEGER DEFAULT 0,
                result_label TEXT DEFAULT NULL,
                result_payload TEXT DEFAULT NULL
            );
            CREATE TABLE user_statistics (
                user_id INTEGER PRIMARY KEY,
                total_games_played INTEGER DEFAULT 0,
                total_wins INTEGER DEFAULT 0,
                total_losses INTEGER DEFAULT 0,
                win_streak INTEGER DEFAULT 0,
                longest_win_streak INTEGER DEFAULT 0,
                total_points_earned INTEGER DEFAULT 0,
                rating INTEGER DEFAULT 1000,
                last_played_at TEXT DEFAULT NULL
            );
            CREATE TABLE gamification_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                event_type TEXT,
                entity_type TEXT,
                entity_id INTEGER,
                payload TEXT,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE user_favorites (
                user_id INTEGER,
                game_id TEXT
            );
            CREATE TABLE notifications (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                type TEXT,
                related_id INTEGER,
                actor_user_id INTEGER,
                is_read INTEGER DEFAULT 0,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE room_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                room_id INTEGER,
                user_id INTEGER,
                type TEXT,
                payload TEXT,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE achievements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code TEXT
            );
            CREATE TABLE user_achievements (
                user_id INTEGER,
                achievement_id INTEGER,
                unlocked_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
        ");
    }

    private function rewriteSql(string $sql): string
    {
        $sql = preg_replace('/\bFOR\s+UPDATE\b/i', '', $sql);
        $sql = preg_replace('/\bINSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', $sql);
        $sql = preg_replace('/NOW\(\)\s*-\s*INTERVAL\s+\d+\s+\w+/i', "datetime('now', '-1 hour')", $sql);
        $sql = preg_replace('/NOW\(\)/i', 'CURRENT_TIMESTAMP', $sql);
        if (preg_match('/^\s*SHOW\s+COLUMNS\s+FROM\s+`?([a-z0-9_]+)`?\s+LIKE\s+\?/i', $sql, $m)) {
            return "SELECT name AS Field FROM pragma_table_info('{$m[1]}') WHERE name = ?";
        }
        if (preg_match('/^\s*SHOW\s+COLUMNS\s+FROM\s+room_players\s+LIKE\s+\'is_ready\'/i', $sql)) {
            return "SELECT 'is_ready' AS Field";
        }
        if (preg_match('/^\s*SHOW\s+COLUMNS\s+FROM\s+users\s+LIKE\s+\'last_seen_at\'/i', $sql)) {
            return "SELECT 'last_seen_at' AS Field";
        }
        if (preg_match('/^\s*SHOW\s+COLUMNS\s+FROM\s+users\b/i', $sql)) {
            return "SELECT name AS Field FROM pragma_table_info('users')";
        }
        if (preg_match('/^\s*SHOW\s+INDEX\s+FROM\s+users/i', $sql)) {
            return "SELECT 'idx_users_last_seen_at' AS Key_name";
        }
        return $sql;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare($this->rewriteSql($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $rewritten = $this->rewriteSql($query);
        if ($fetchMode === null) {
            return parent::query($rewritten);
        }
        return parent::query($rewritten, $fetchMode, ...$fetchModeArgs);
    }
}

$pdo = new WaveB1SqlitePdo();

function getRoom($userId)
{
    global $pdo;
    $stmt = $pdo->prepare("SELECT r.*, rp.is_host FROM room_players rp JOIN rooms r ON r.id = rp.room_id WHERE rp.user_id = ? ORDER BY rp.id DESC LIMIT 1");
    $stmt->execute([$userId]);
    return $stmt->fetch();
}

function updateGameState($roomId, $state): void
{
    global $pdo;
    $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")
        ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), $roomId]);
}

require_once __DIR__ . '/../server/lib/shared_helpers.php';
require_once __DIR__ . '/../server/lib/room_lifecycle.php';
require_once __DIR__ . '/../server/lib/schema_ensure.php';
require_once __DIR__ . '/../server/lib/bot_runtime.php';
require_once __DIR__ . '/../server/actions/stats.php';
require_once __DIR__ . '/../server/actions/room.php';
require_once __DIR__ . '/../server/actions/game.php';

function createTestUser(PDO $pdo, int $tgId, string $name, int $isBot = 0): array
{
    $pdo->prepare("INSERT INTO users (telegram_id, first_name, custom_name, is_bot) VALUES (?, ?, ?, ?)")
        ->execute([$tgId, $name, $name, $isBot]);
    $id = (int) $pdo->lastInsertId();
    return ['id' => $id, 'telegram_id' => $tgId, 'first_name' => $name, 'custom_name' => $name, 'is_bot' => $isBot];
}

function createTestRoom(PDO $pdo, array $host, string $gameType, array $extraMembers = [], string $status = 'waiting', ?array $initialState = null): array
{
    $code = 'T' . strtoupper(substr(md5(uniqid('', true)), 0, 5));
    $pdo->prepare("INSERT INTO rooms (room_code, host_user_id, game_type, status, game_state) VALUES (?, ?, ?, ?, ?)")
        ->execute([
            $code,
            $host['id'],
            $gameType,
            $status,
            $initialState !== null ? json_encode($initialState, JSON_UNESCAPED_UNICODE) : null,
        ]);
    $roomId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO room_players (room_id, user_id, is_host, is_bot, bot_difficulty) VALUES (?, ?, 1, ?, ?)")
        ->execute([$roomId, $host['id'], (int) ($host['is_bot'] ?? 0), $host['bot_difficulty'] ?? 'medium']);

    foreach ($extraMembers as $m) {
        $pdo->prepare("INSERT INTO room_players (room_id, user_id, is_host, is_bot, bot_difficulty) VALUES (?, ?, 0, ?, ?)")
            ->execute([$roomId, $m['id'], (int) ($m['is_bot'] ?? 0), $m['bot_difficulty'] ?? 'medium']);
    }

    $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
    $stmt->execute([$roomId]);
    $room = $stmt->fetch();
    $room['is_host'] = 1;
    return $room;
}

function fetchRoomRow(PDO $pdo, int $roomId): array
{
    $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
    $stmt->execute([$roomId]);
    return $stmt->fetch();
}

function fetchPlayersForRuntime(PDO $pdo, int $roomId): array
{
    $stmt = $pdo->prepare("
        SELECT u.id, u.first_name, rp.user_id, rp.is_host, rp.is_bot, rp.bot_difficulty
        FROM room_players rp
        JOIN users u ON u.id = rp.user_id
        WHERE rp.room_id = ?
        ORDER BY rp.id ASC
    ");
    $stmt->execute([$roomId]);
    return $stmt->fetchAll();
}

function callJsonAction(callable $fn): array
{
    ob_start();
    $fn();
    $raw = (string) ob_get_clean();
    $decoded = json_decode($raw, true);
    wb1Assert(is_array($decoded), "Action must output valid JSON, got: {$raw}");
    return $decoded;
}

// =====================================================================
// CASE 1: 48-BOT POOL, REGISTRY PARITY, ADD_BOT LIMITS & AUTO-TRIMMING
// =====================================================================
if ($caseArg === 'pool_and_lobby') {
    $tmpStampDir = sys_get_temp_dir() . '/moodon_wb1_stamps_' . getmypid();
    @mkdir($tmpStampDir, 0777, true);

    // Preserve legacy -100, -200, -300 bot rows before seeding
    $pdo->prepare("INSERT INTO users (telegram_id, first_name, custom_name, is_bot) VALUES (-100, 'LegacyEasy', 'LegacyEasy', 1)")->execute();
    $pdo->prepare("INSERT INTO users (telegram_id, first_name, custom_name, is_bot) VALUES (-200, 'LegacyMed', 'LegacyMed', 1)")->execute();
    $pdo->prepare("INSERT INTO users (telegram_id, first_name, custom_name, is_bot) VALUES (-300, 'LegacyHard', 'LegacyHard', 1)")->execute();

    wb1Assert(ensureBotUsersPool($pdo, $tmpStampDir, 'wb1_test_db'), 'ensureBotUsersPool should succeed');

    $easyCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE telegram_id BETWEEN -116 AND -101 AND is_bot = 1")->fetchColumn();
    $medCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE telegram_id BETWEEN -216 AND -201 AND is_bot = 1")->fetchColumn();
    $hardCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE telegram_id BETWEEN -316 AND -301 AND is_bot = 1")->fetchColumn();
    wb1Assert($easyCount === 16 && $medCount === 16 && $hardCount === 16, "Pool must seed 16/16/16 bots, got {$easyCount}/{$medCount}/{$hardCount}");

    $legacyName = (string) $pdo->query("SELECT first_name FROM users WHERE telegram_id = -100")->fetchColumn();
    wb1Assert($legacyName === 'LegacyEasy', 'Legacy -100 bot row must remain untouched');

    // Verify seeded bots have NULL custom_avatar (no emoji JSON) and stamp uses bot_pool_48_v2
    $stampFile = getBotPoolStampPath($tmpStampDir, 'wb1_test_db');
    wb1Assert(str_contains(basename($stampFile), 'moodon_bot_pool_48_v2_'), "Stamp path must use bot_pool_48_v2, got: {$stampFile}");
    $sampleAvatar = $pdo->query("SELECT custom_avatar FROM users WHERE telegram_id = -101")->fetchColumn();
    wb1Assert($sampleAvatar === null || $sampleAvatar === false, 'Seeded bots must have NULL custom_avatar for DiceBear portraits');

    // Verify applyBotUsersPoolSeed idempotently clears old emoji custom_avatar on bots without touching humans
    $humanWithEmoji = createTestUser($pdo, 50099, 'HumanEmoji', 0);
    $emojiJson = '{"type":"emoji","value":"🦊","bg":"#10b981"}';
    $pdo->prepare("UPDATE users SET custom_avatar = ? WHERE telegram_id IN (-101, -201, -301) OR id = ?")
        ->execute([$emojiJson, $humanWithEmoji['id']]);
    applyBotUsersPoolSeed($pdo);
    $remainingBotEmoji = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE is_bot = 1 AND custom_avatar IS NOT NULL AND custom_avatar != ''")->fetchColumn();
    wb1Assert($remainingBotEmoji === 0, "applyBotUsersPoolSeed must clear all bot emoji custom_avatar rows to NULL (remaining: {$remainingBotEmoji})");
    $humanAvatarAfter = (string) $pdo->query("SELECT custom_avatar FROM users WHERE id = {$humanWithEmoji['id']}")->fetchColumn();
    wb1Assert($humanAvatarAfter === $emojiJson, 'applyBotUsersPoolSeed must NOT clear emoji custom_avatar on human users');

    // Add 15 bots of SAME difficulty (easy) to partybattle (1 host + 15 bots = 16)
    $host = createTestUser($pdo, 50001, 'HostOne');
    $pbRoom = createTestRoom($pdo, $host, 'partybattle');
    for ($i = 1; $i <= 15; $i++) {
        $res = callJsonAction(static fn() => action_add_bot($pdo, $host, ['difficulty' => 'easy']));
        wb1Assert(($res['status'] ?? '') === 'ok', "PartyBattle bot #{$i} add should succeed");
    }
    $pbCount = (int) $pdo->query("SELECT COUNT(*) FROM room_players WHERE room_id = {$pbRoom['id']}")->fetchColumn();
    wb1Assert($pbCount === 16, "PartyBattle must hold 16 total players (got {$pbCount})");

    // 16th bot must be rejected (max 16)
    $fullRejected = false;
    try {
        callJsonAction(static fn() => action_add_bot($pdo, $host, ['difficulty' => 'easy']));
    } catch (WaveB1TestError $e) {
        $fullRejected = str_contains($e->getMessage(), '16');
    }
    wb1Assert($fullRejected, '17th player in PartyBattle must be rejected');

    // Fallback auto-reseed inside action_add_bot if pool rows disappear
    $host2 = createTestUser($pdo, 50002, 'HostTwo');
    $tttRoom = createTestRoom($pdo, $host2, 'tictactoe');
    $pdo->exec("DELETE FROM users WHERE telegram_id BETWEEN -316 AND -300");
    $resFallback = callJsonAction(static fn() => action_add_bot($pdo, $host2, ['difficulty' => 'hard']));
    wb1Assert(($resFallback['status'] ?? '') === 'ok', 'action_add_bot must self-heal empty candidate pool');

    // Spyfall rejects add_bot with exact friendly Russian error
    $host3 = createTestUser($pdo, 50003, 'HostThree');
    $spyRoom = createTestRoom($pdo, $host3, 'spyfall');
    $spyRejectedMsg = '';
    try {
        callJsonAction(static fn() => action_add_bot($pdo, $host3, ['difficulty' => 'medium']));
    } catch (WaveB1TestError $e) {
        $spyRejectedMsg = $e->getMessage();
    }
    wb1Assert($spyRejectedMsg === 'В «Шпионе» участвуют только живые игроки', "Unexpected spyfall error: {$spyRejectedMsg}");

    // Auto-trim bots on game switch: bunker (1 human + 3 bots) -> backgammon_game (max 2) => trims 2 bots
    $host4 = createTestUser($pdo, 50004, 'HostFour');
    $guest4 = createTestUser($pdo, 50005, 'GuestFour');
    $trimRoom = createTestRoom($pdo, $host4, 'bunker');
    for ($i = 0; $i < 3; $i++) {
        callJsonAction(static fn() => action_add_bot($pdo, $host4, ['difficulty' => 'medium']));
    }
    $sw1 = callJsonAction(static fn() => action_update_room_settings($pdo, $host4, ['game_type' => 'backgammon_game']));
    wb1Assert(($sw1['status'] ?? '') === 'ok' && (int) ($sw1['trimmed_bots'] ?? -1) === 2, 'bunker(1+3) -> backgammon_game must trim 2 bots');
    $afterSw1 = fetchPlayersForRuntime($pdo, (int) $trimRoom['id']);
    wb1Assert(count($afterSw1) === 2 && (int) $afterSw1[0]['is_bot'] === 0 && (int) $afterSw1[1]['is_bot'] === 1, 'After trim, 1 human + 1 bot must remain');

    // Switch back to bunker, add 1 human guest + 2 more bots, then switch to spyfall -> ALL bots removed, BOTH humans kept!
    callJsonAction(static fn() => action_update_room_settings($pdo, $host4, ['game_type' => 'bunker']));
    $pdo->prepare("INSERT INTO room_players (room_id, user_id, is_host, is_bot) VALUES (?, ?, 0, 0)")->execute([$trimRoom['id'], $guest4['id']]);
    callJsonAction(static fn() => action_add_bot($pdo, $host4, ['difficulty' => 'easy']));
    callJsonAction(static fn() => action_add_bot($pdo, $host4, ['difficulty' => 'hard']));
    $sw2 = callJsonAction(static fn() => action_update_room_settings($pdo, $host4, ['game_type' => 'spyfall']));
    wb1Assert(($sw2['status'] ?? '') === 'ok' && (int) ($sw2['trimmed_bots'] ?? -1) === 3, 'bunker(2 humans + 3 bots) -> spyfall must trim all 3 bots');
    $afterSw2 = fetchPlayersForRuntime($pdo, (int) $trimRoom['id']);
    wb1Assert(count($afterSw2) === 2 && (int) $afterSw2[0]['is_bot'] === 0 && (int) $afterSw2[1]['is_bot'] === 0, 'Spyfall trim must keep all human players');

    // Registry parity check: PHP moodonGetBotGameConfig vs JS games-config.js & lobby-stage.js
    $gamesConfigJs = (string) file_get_contents(__DIR__ . '/../js/config/games-config.js');
    $lobbyStageJs = (string) file_get_contents(__DIR__ . '/../js/modules/lobby-stage.js');
    $expectedGames = [
        'bunker', 'partybattle', 'brainbattle', 'wordclash', 'wordclash_party',
        'durak', 'blokus', 'minesweeper_br', 'backgammon_game', 'tictactoe',
        'tictactoe_ultimate', 'spyfall',
    ];
    foreach ($expectedGames as $gid) {
        $phpCfg = moodonGetBotGameConfig($gid);
        $supStr = $phpCfg['supported'] ? 'true' : 'false';
        $diffStr = $phpCfg['supportsDifficulty'] ? 'true' : 'false';
        $maxP = (int) $phpCfg['maxTotalPlayers'];
        $pattern = "/id:\s*'" . preg_quote($gid, '/') . "'[\s\S]*?botConfig:\s*\{\s*supported:\s*{$supStr},\s*maxTotalPlayers:\s*{$maxP},\s*supportsDifficulty:\s*{$diffStr}\s*\}/";
        wb1Assert(preg_match($pattern, $gamesConfigJs) === 1, "games-config.js botConfig mismatch for {$gid}");
        if ($phpCfg['supported']) {
            wb1Assert(preg_match('/\b' . preg_quote($gid, '/') . ':\s*' . $maxP . '\b/', $lobbyStageJs) === 1, "lobby-stage.js GAME_BOT_LIMITS mismatch for {$gid}");
        }
    }

    // JS runtime smoke check: LobbyStage (+ Позвать / + Бот / Свободно) & display-avatars (DiceBear bot portraits)
    $repoRoot = realpath(__DIR__ . '/..');
    $nodeScript = <<<'JS'
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const root = process.argv[2];
const gamesConfigSrc = fs.readFileSync(path.join(root, 'js/config/games-config.js'), 'utf8');
const lobbyStageSrc = fs.readFileSync(path.join(root, 'js/modules/lobby-stage.js'), 'utf8');
const displayAvatarsSrc = fs.readFileSync(path.join(root, 'js/modules/display-avatars.js'), 'utf8');

const sandbox = {
    window: { location: { href: 'https://moodon.top/' } },
    document: {
        addEventListener() {},
        getElementById() { return null; }
    },
    URL,
    console,
    setTimeout,
    clearTimeout,
};
sandbox.window.window = sandbox.window;
vm.createContext(sandbox);
vm.runInContext(gamesConfigSrc, sandbox);
vm.runInContext(lobbyStageSrc, sandbox);

// Load ES module display-avatars.js by stripping export keywords for vm smoke evaluation
const displayAvatarsCommon = displayAvatarsSrc.replace(/^\s*export\s+/gm, '');
vm.runInContext(displayAvatarsCommon, sandbox);

const LobbyStage = sandbox.window.LobbyStage;
const renderAvatar = sandbox.window.renderAvatar;
const openAvatarViewer = sandbox.window.openAvatarViewer;
assert(LobbyStage && typeof LobbyStage.mount === 'function', 'LobbyStage must mount');
assert(typeof renderAvatar === 'function', 'renderAvatar must be exposed');

function makePlayers(count) {
    const arr = [{ id: 1, first_name: 'Host', is_host: 1, is_bot: 0, is_ready: 1 }];
    for (let i = 2; i <= count; i++) {
        arr.push({ id: i, first_name: 'Bot' + i, is_host: 0, is_bot: 1, bot_difficulty: 'medium', is_ready: 1 });
    }
    return arr;
}

function renderLobbyHtml(gameId, playerCount, isHost = true) {
    const container = {
        dataset: {},
        innerHTML: '',
        querySelectorAll() { return []; },
        querySelector() { return null; }
    };
    LobbyStage.mount(container, {
        gameId,
        isHost,
        myUserId: 1,
        players: makePlayers(playerCount)
    });
    return container.innerHTML;
}

// 1. Durak: at 2/5, 3/5, 4/5 Host sees BOTH "+ Позвать" and "+ Бот"; at 5/5 both disappear
for (const cnt of [2, 3, 4]) {
    const html = renderLobbyHtml('durak', cnt, true);
    assert(html.includes('+ Позвать'), `durak ${cnt}/5 must render + Позвать`);
    assert(html.includes('+ Бот'), `durak ${cnt}/5 must render + Бот`);
    assert(!html.includes('Свободно'), `durak ${cnt}/5 must not render Свободно after minPlayers`);
}
const durakFull = renderLobbyHtml('durak', 5, true);
assert(!durakFull.includes('+ Позвать'), 'durak 5/5 must hide + Позвать');
assert(!durakFull.includes('+ Бот'), 'durak 5/5 must hide + Бот');

// 2. Min-1 games (brainbattle, minesweeper_br, wordclash) at 1 player: Host sees BOTH "+ Позвать" and "+ Бот"
for (const gid of ['brainbattle', 'minesweeper_br', 'wordclash']) {
    const html = renderLobbyHtml(gid, 1, true);
    assert(html.includes('+ Позвать'), `${gid} 1/N must render + Позвать`);
    assert(html.includes('+ Бот'), `${gid} 1/N must render + Бот`);
}

// 3. Bunker at 1/12 (needed=3): Host sees "+ Позвать", "+ Бот" and 1 "Свободно" (capped at 3)
const bunker1 = renderLobbyHtml('bunker', 1, true);
assert(bunker1.includes('+ Позвать') && bunker1.includes('+ Бот') && bunker1.includes('Свободно'), 'bunker 1/12 host must render invite, bot, and placeholder');

// 4. Bot avatar rendering ignores emoji JSON and renders DiceBear Adventurer with hidden initials behind SVG
const botWithOldEmoji = {
    id: 42,
    first_name: 'Дима',
    is_bot: 1,
    custom_avatar: JSON.stringify({ type: 'emoji', value: '🚀', bg: '#3b82f6' }),
    photo_url: null
};
const botHtml = renderAvatar(botWithOldEmoji, 'sm', false, true);
assert(botHtml.includes('https://api.dicebear.com/9.x/adventurer/svg?seed=42_'), 'Bot must render DiceBear Adventurer portrait');
assert(!botHtml.includes('🚀'), 'Bot must NOT render emoji avatar even if custom_avatar has emoji JSON');
assert(botHtml.includes('display:none;'), 'Bot initials span must be hidden behind transparent SVG');
assert(botHtml.includes("previousElementSibling.style.display='flex'"), 'Bot img onerror must reveal initials fallback');

const botLink = renderAvatar(botWithOldEmoji, 'sm', true, true);
assert(botLink.includes('https://api.dicebear.com/9.x/adventurer/svg?seed=42_'), 'Bot isLink must return DiceBear Adventurer URL');

let viewerContainer = { style: {}, innerHTML: '' };
sandbox.document.getElementById = (id) => id === 'avatar-view-container' ? viewerContainer : null;
sandbox.window.showModal = () => {};
openAvatarViewer(botWithOldEmoji);
assert(viewerContainer.innerHTML.startsWith('<img ') && viewerContainer.innerHTML.includes('https://api.dicebear.com/9.x/adventurer/svg?seed=42_'), 'Bot openAvatarViewer must render DiceBear Adventurer img');
assert(!viewerContainer.innerHTML.includes('font-size:120px'), 'Bot openAvatarViewer must not render emoji fallback div');

// 5. Human emoji avatar remains untouched
const humanEmoji = {
    id: 7,
    first_name: 'Анна',
    is_bot: 0,
    custom_avatar: JSON.stringify({ type: 'emoji', value: '🦊', bg: '#10b981' }),
    photo_url: null
};
const humanHtml = renderAvatar(humanEmoji, 'sm', false, true);
assert(humanHtml.includes('🦊') && !humanHtml.includes('dicebear.com'), 'Human emoji custom_avatar must still render emoji');
JS;
    $tmpNodeFile = $tmpStampDir . '/lobby_and_avatar_smoke.js';
    file_put_contents($tmpNodeFile, $nodeScript);
    $nodeOut = [];
    $nodeExit = 0;
    exec('node ' . escapeshellarg($tmpNodeFile) . ' ' . escapeshellarg((string) $repoRoot) . ' 2>&1', $nodeOut, $nodeExit);
    wb1Assert($nodeExit === 0, "JS LobbyStage/display-avatars smoke test failed:\n" . implode("\n", $nodeOut));

    // Cleanup temp stamps
    array_map('unlink', glob($tmpStampDir . '/*') ?: []);
    @rmdir($tmpStampDir);

    echo "PASS [pool_and_lobby]: 48-bot pool, limits, auto-trim, registry parity, JS LobbyStage & bot avatars\n";
    exit(0);
}

// =====================================================================
// CASE 2: TICTACTOE (Human vs Hard Bot + Bot vs Bot + Rematch + Pacing)
// =====================================================================
if ($caseArg === 'tictactoe') {
    require_once __DIR__ . '/../server/games/tictactoe.php';

    $human = createTestUser($pdo, 61001, 'HumanTTT');
    $hardBot = createTestUser($pdo, -301, 'HardBot', 1);
    $hardBot['bot_difficulty'] = 'hard';

    $room = createTestRoom($pdo, $human, 'tictactoe', [$hardBot]);
    $startRes = callJsonAction(static fn() => action_start_game($pdo, $human, ['game_name' => 'tictactoe']));
    wb1Assert(($startRes['status'] ?? '') === 'ok', 'TTT start_game ok');

    $roomRow = fetchRoomRow($pdo, (int) $room['id']);
    $st = json_decode((string) $roomRow['game_state'], true);
    wb1Assert(($st['phase'] ?? '') === 'playing' && (string) $st['current_turn'] === (string) $human['id'], 'TTT starts directly in playing with host turn');

    // Play full game: Human (X) vs Hard Bot (O), bot driven strictly by BotRuntime with realistic timestamps
    $players = fetchPlayersForRuntime($pdo, (int) $room['id']);
    $turns = 0;
    while ($turns < 20) {
        $roomRow = fetchRoomRow($pdo, (int) $room['id']);
        $st = json_decode((string) $roomRow['game_state'], true);
        if (($st['phase'] ?? '') === 'finished') {
            break;
        }
        if ((string) $st['current_turn'] === (string) $human['id']) {
            // Human picks first free cell
            $idx = array_search(null, $st['board'], true);
            wb1Assert($idx !== false, 'Human must have a free cell');
            $moveRes = callJsonAction(static fn() => action_game_action($pdo, $human, ['type' => 'make_move', 'index' => $idx]));
            wb1Assert(($moveRes['status'] ?? '') === 'ok', 'Human TTT move accepted');
        } else {
            $readyAt = botRuntimeReadReadyAtMs('tictactoe', $st);
            wb1Assert($readyAt > 0, 'TTT bot_ready_at must be scheduled after human move');
            // 1. Poll early -> must NOT act yet, must return next_due_ms > 0
            $early = botRuntimeAdvanceRoom($pdo, $roomRow, $players, ['now_ms' => $readyAt - 250]);
            wb1Assert($early['acted'] === false && $early['next_due_ms'] >= 200, 'TTT bot must wait for bot_ready_at');
            // 2. Poll after ready_at (as non-host guest!) -> executes 1 bot move + WS notify
            $due = botRuntimeAdvanceRoom($pdo, $roomRow, $players, ['now_ms' => $readyAt + 50, 'actor_user_id' => 99999]);
            wb1Assert($due['acted'] === true, 'TTT bot must act when due');
        }
        $turns++;
    }
    $finalRoom = fetchRoomRow($pdo, (int) $room['id']);
    $finalSt = json_decode((string) $finalRoom['game_state'], true);
    wb1Assert(($finalSt['phase'] ?? '') === 'finished', 'Human vs Hard Bot TTT must finish');
    wb1Assert(($finalSt['winner'] ?? '') !== 'X', 'Hard minimax TTT bot must NEVER lose (got winner=' . ($finalSt['winner'] ?? 'null') . ')');
    wb1Assert(!empty($GLOBALS['__wsNotifiedRooms']), 'BotRuntime must call moodNotifyRoom');

    // Rematch test
    $rematchRes = callJsonAction(static fn() => action_game_action($pdo, $human, ['type' => 'restart_game']));
    wb1Assert(($rematchRes['status'] ?? '') === 'ok', 'TTT restart_game ok');
    $afterRematch = json_decode((string) fetchRoomRow($pdo, (int) $room['id'])['game_state'], true);
    wb1Assert(($afterRematch['phase'] ?? '') === 'playing', 'TTT restart_game must immediately enter playing phase');

    // Bot vs Bot (Hard vs Hard -> guaranteed draw, no host involved)
    $botA = createTestUser($pdo, -302, 'BotA', 1);
    $botA['bot_difficulty'] = 'hard';
    $botB = createTestUser($pdo, -303, 'BotB', 1);
    $botB['bot_difficulty'] = 'hard';
    $bvbRoom = createTestRoom($pdo, $botA, 'tictactoe', [$botB]);
    callJsonAction(static fn() => action_start_game($pdo, $botA, ['game_name' => 'tictactoe']));
    $bvbPlayers = fetchPlayersForRuntime($pdo, (int) $bvbRoom['id']);
    for ($step = 0; $step < 12; $step++) {
        $r = fetchRoomRow($pdo, (int) $bvbRoom['id']);
        $s = json_decode((string) $r['game_state'], true);
        if (($s['phase'] ?? '') === 'finished') {
            break;
        }
        $res = botRuntimeAdvanceRoom($pdo, $r, $bvbPlayers, ['immediate' => true]);
        wb1Assert($res['acted'] === true, "TTT bot-vs-bot step {$step} must advance");
    }
    $bvbFinal = json_decode((string) fetchRoomRow($pdo, (int) $bvbRoom['id'])['game_state'], true);
    wb1Assert(($bvbFinal['phase'] ?? '') === 'finished' && ($bvbFinal['winner'] ?? '') === 'draw', 'Hard vs Hard TTT must finish in draw');

    echo "PASS [tictactoe]: human vs hard minimax, rematch, and hard-vs-hard draw\n";
    exit(0);
}

// =====================================================================
// CASE 3: TICTACTOE ULTIMATE (Smart AI + Full Bot-vs-Bot to Finished)
// =====================================================================
if ($caseArg === 'tictactoe_ultimate') {
    require_once __DIR__ . '/../server/games/tictactoe_ultimate.php';

    // Strategic test: bot must NOT send opponent to a board where opponent wins the macro-game!
    $dangerState = getInitialState();
    $dangerState['phase'] = 'playing';
    $dangerState['active_mini_board'] = 0;
    $dangerState['mini_wins'] = [null, 'O', 'O', null, null, null, null, null, null]; // O needs board 0? No, let's make O need board 3 -> (0,3,6)
    $dangerState['mini_wins'] = [null, null, null, null, null, null, 'O', null, null];
    $dangerState['mini_wins'][0] = null;
    $dangerState['mini_wins'][6] = 'O';
    $dangerState['mini_wins'][7] = 'O'; // O needs board 8 to win macro row (6,7,8)!
    $dangerState['boards'][8] = ['O', 'O', null, null, null, null, null, null, null]; // O has immediate win in board 8!
    $dangerState['boards'][0] = [null, null, null, null, null, null, null, null, null];
    $chosen = tttuChooseBotMove($dangerState, 'X', 'hard');
    wb1Assert($chosen !== null && (int) $chosen['cell_index'] !== 8, 'Hard Ultimate TTT bot must avoid sending opponent to their macro-winning board (8)');

    // Full bot-vs-bot match to finished without hangs
    $botX = createTestUser($pdo, -301, 'UltHard', 1);
    $botX['bot_difficulty'] = 'hard';
    $botO = createTestUser($pdo, -201, 'UltMed', 1);
    $botO['bot_difficulty'] = 'medium';
    $room = createTestRoom($pdo, $botX, 'tictactoe_ultimate', [$botO]);
    callJsonAction(static fn() => action_start_game($pdo, $botX, ['game_name' => 'tictactoe_ultimate']));

    $players = fetchPlayersForRuntime($pdo, (int) $room['id']);
    $steps = 0;
    while ($steps < 90) {
        $r = fetchRoomRow($pdo, (int) $room['id']);
        $s = json_decode((string) $r['game_state'], true);
        if (($s['phase'] ?? '') === 'finished') {
            break;
        }
        $adv = botRuntimeAdvanceRoom($pdo, $r, $players, ['immediate' => true]);
        wb1Assert($adv['acted'] === true, "Ultimate TTT step {$steps} must progress");
        $steps++;
    }
    $final = json_decode((string) fetchRoomRow($pdo, (int) $room['id'])['game_state'], true);
    wb1Assert(($final['phase'] ?? '') === 'finished' && in_array($final['winner'] ?? null, ['X', 'O', 'draw'], true), "Ultimate TTT must finish cleanly (steps={$steps})");

    echo "PASS [tictactoe_ultimate]: tactical destination avoidance + full match finished in {$steps} steps (winner={$final['winner']})\n";
    exit(0);
}

// =====================================================================
// CASE 4: BLOKUS (Duo 1+1 and Standard 1+3 full matches to finished!)
// =====================================================================
if ($caseArg === 'blokus') {
    require_once __DIR__ . '/../server/games/blokus.php';

    // 4a. DUO mode: 1 human (simulated via server move finder) + 1 medium bot via BotRuntime
    $h1 = createTestUser($pdo, 64001, 'HumanBlokus');
    $b1 = createTestUser($pdo, -201, 'BotDuo', 1);
    $b1['bot_difficulty'] = 'medium';
    $duoRoom = createTestRoom($pdo, $h1, 'blokus', [$b1]);
    callJsonAction(static fn() => action_start_game($pdo, $h1, ['game_name' => 'blokus']));
    callJsonAction(static fn() => action_game_action($pdo, $h1, ['game_action' => 'start_match', 'mode' => 'duo']));

    $duoPlayers = fetchPlayersForRuntime($pdo, (int) $duoRoom['id']);
    $duoSteps = 0;
    while ($duoSteps < 120) {
        $r = fetchRoomRow($pdo, (int) $duoRoom['id']);
        $s = json_decode((string) $r['game_state'], true);
        if (($s['status'] ?? '') === 'finished') {
            break;
        }
        $curColor = $s['turnOrder'][$s['currentTurnIndex']];
        if ($curColor === 'BLUE') {
            $hm = blokusChooseBotMove($s, 'BLUE', 'easy');
            if ($hm !== null) {
                $res = callJsonAction(static fn() => action_game_action($pdo, $h1, [
                    'game_action' => 'place_piece',
                    'piece_id' => $hm['piece_id'],
                    'shape' => $hm['shape'],
                    'x' => $hm['x'],
                    'y' => $hm['y'],
                ]));
                wb1Assert(($res['status'] ?? '') === 'ok', 'Human Blokus duo move accepted');
            } else {
                callJsonAction(static fn() => action_game_action($pdo, $h1, ['game_action' => 'pass_turn']));
            }
        } else {
            $adv = botRuntimeAdvanceRoom($pdo, $r, $duoPlayers, ['immediate' => true]);
            wb1Assert($adv['acted'] === true, "Blokus duo bot step {$duoSteps} must advance");
        }
        $duoSteps++;
    }
    $duoFinal = json_decode((string) fetchRoomRow($pdo, (int) $duoRoom['id'])['game_state'], true);
    wb1Assert(($duoFinal['status'] ?? '') === 'finished', "Blokus duo must finish cleanly (steps={$duoSteps})");
    wb1Assert(!empty($duoFinal['finalScores']) && count($duoFinal['gameResults'] ?? []) === 2, 'Blokus duo must produce finalScores and 2 gameResults');

    // 4b. STANDARD mode: 1 human + 3 bots (easy, medium, hard) full match to finished!
    $h2 = createTestUser($pdo, 64002, 'HumanStd');
    $bs1 = createTestUser($pdo, -101, 'BotEasy', 1);
    $bs1['bot_difficulty'] = 'easy';
    $bs2 = createTestUser($pdo, -202, 'BotMed', 1);
    $bs2['bot_difficulty'] = 'medium';
    $bs3 = createTestUser($pdo, -301, 'BotHard', 1);
    $bs3['bot_difficulty'] = 'hard';

    $stdRoom = createTestRoom($pdo, $h2, 'blokus', [$bs1, $bs2, $bs3]);
    callJsonAction(static fn() => action_start_game($pdo, $h2, ['game_name' => 'blokus']));
    callJsonAction(static fn() => action_game_action($pdo, $h2, ['game_action' => 'start_match', 'mode' => 'standard']));

    $stdPlayers = fetchPlayersForRuntime($pdo, (int) $stdRoom['id']);
    $stdSteps = 0;
    while ($stdSteps < 220) {
        $r = fetchRoomRow($pdo, (int) $stdRoom['id']);
        $s = json_decode((string) $r['game_state'], true);
        if (($s['status'] ?? '') === 'finished') {
            break;
        }
        $curColor = $s['turnOrder'][$s['currentTurnIndex']];
        if ($curColor === 'BLUE') {
            $hm = blokusChooseBotMove($s, 'BLUE', 'easy');
            if ($hm !== null) {
                callJsonAction(static fn() => action_game_action($pdo, $h2, [
                    'game_action' => 'place_piece',
                    'piece_id' => $hm['piece_id'],
                    'shape' => $hm['shape'],
                    'x' => $hm['x'],
                    'y' => $hm['y'],
                ]));
            } else {
                callJsonAction(static fn() => action_game_action($pdo, $h2, ['game_action' => 'pass_turn']));
            }
        } else {
            $adv = botRuntimeAdvanceRoom($pdo, $r, $stdPlayers, ['immediate' => true]);
            wb1Assert($adv['acted'] === true, "Blokus standard bot step {$stdSteps} must advance");
        }
        $stdSteps++;
    }
    $stdFinal = json_decode((string) fetchRoomRow($pdo, (int) $stdRoom['id'])['game_state'], true);
    wb1Assert(($stdFinal['status'] ?? '') === 'finished', "Blokus standard (1+3) must finish cleanly (steps={$stdSteps})");
    wb1Assert(count($stdFinal['gameResults'] ?? []) === 4, 'Blokus standard must compute 4 ranked gameResults');

    echo "PASS [blokus]: duo finished in {$duoSteps} steps, standard (1+3 bots) finished in {$stdSteps} steps\n";
    exit(0);
}

// =====================================================================
// CASE 5: MINESWEEPER BR (New Server Bot + Stun Skip + Full Match)
// =====================================================================
if ($caseArg === 'minesweeper_br') {
    require_once __DIR__ . '/../server/games/minesweeper_br.php';

    // 5a. Bot first-move opening (grid === null -> generates safe board) + stunned skip test
    $botLead = createTestUser($pdo, -201, 'MsBotLead', 1);
    $botLead['bot_difficulty'] = 'medium';
    $human = createTestUser($pdo, 65001, 'HumanMs');
    $botHard = createTestUser($pdo, -301, 'MsBotHard', 1);
    $botHard['bot_difficulty'] = 'hard';

    $room = createTestRoom($pdo, $botLead, 'minesweeper_br', [$human, $botHard]);
    callJsonAction(static fn() => action_start_game($pdo, $botLead, ['game_name' => 'minesweeper_br']));
    callJsonAction(static fn() => action_game_action($pdo, $botLead, ['type' => 'set_difficulty', 'difficulty' => 'easy']));
    callJsonAction(static fn() => action_game_action($pdo, $botLead, ['type' => 'start_game']));

    $players = fetchPlayersForRuntime($pdo, (int) $room['id']);

    // Step 1: BotLead opens the board when grid === null!
    $r0 = fetchRoomRow($pdo, (int) $room['id']);
    $adv0 = botRuntimeAdvanceRoom($pdo, $r0, $players, ['immediate' => true]);
    wb1Assert($adv0['acted'] === true, 'Minesweeper bot must open first move safely');
    $st1 = json_decode((string) fetchRoomRow($pdo, (int) $room['id'])['game_state'], true);
    wb1Assert(is_array($st1['grid']) && !empty($st1['revealed']), 'First bot click must generate safe grid and reveal cells');
    wb1Assert((string) $st1['turnOrder'][$st1['currentTurnIndex']] === (string) $human['id'], 'Turn must pass to human after bot opening');

    // Step 2: Explicitly test mine hit + stunned skip! Have human click an actual mine
    $mineIdx = array_search(-1, $st1['grid'], true);
    wb1Assert($mineIdx !== false, 'Board must contain at least one mine');
    callJsonAction(static fn() => action_game_action($pdo, $human, ['type' => 'reveal_cell', 'index' => $mineIdx]));
    $stAfterMine = json_decode((string) fetchRoomRow($pdo, (int) $room['id'])['game_state'], true);
    wb1Assert((int) ($stAfterMine['stunned'][$human['id']] ?? 0) === 1, 'Hitting mine must stun human for 1 turn');
    wb1Assert((string) $stAfterMine['turnOrder'][$stAfterMine['currentTurnIndex']] === (string) $botHard['id'], 'Turn advances to botHard after mine hit');

    // BotHard acts -> turn passes to BotLead -> BotLead acts -> human is STUNNED so turn MUST skip human back to BotHard!
    $r1 = fetchRoomRow($pdo, (int) $room['id']);
    botRuntimeAdvanceRoom($pdo, $r1, $players, ['immediate' => true]);
    $r2 = fetchRoomRow($pdo, (int) $room['id']);
    botRuntimeAdvanceRoom($pdo, $r2, $players, ['immediate' => true]);
    $stAfterSkip = json_decode((string) fetchRoomRow($pdo, (int) $room['id'])['game_state'], true);
    if (($stAfterSkip['status'] ?? '') === 'playing') {
        wb1Assert((int) ($stAfterSkip['stunned'][$human['id']] ?? 0) === 0, 'Human stun must decrement when skipped');
        wb1Assert((string) $stAfterSkip['turnOrder'][$stAfterSkip['currentTurnIndex']] === (string) $botHard['id'], 'Turn must skip stunned human without stalling');
    }

    // Play the rest of the match to finished!
    $steps = 0;
    while ($steps < 200) {
        $r = fetchRoomRow($pdo, (int) $room['id']);
        $s = json_decode((string) $r['game_state'], true);
        if (($s['status'] ?? '') === 'finished') {
            break;
        }
        $curUid = (string) $s['turnOrder'][$s['currentTurnIndex']];
        if ($curUid === (string) $human['id']) {
            // Human picks a valid unrevealed safe cell (using hard bot logic)
            $choice = minesweeperChooseBotAction($s, 'hard');
            wb1Assert($choice !== null, 'Human must have a valid minesweeper action');
            callJsonAction(static fn() => action_game_action($pdo, $human, [
                'type' => $choice['type'],
                'index' => $choice['index'],
            ]));
        } else {
            $adv = botRuntimeAdvanceRoom($pdo, $r, $players, ['immediate' => true]);
            wb1Assert($adv['acted'] === true, "Minesweeper bot step {$steps} must progress");
        }
        $steps++;
    }
    $msFinal = json_decode((string) fetchRoomRow($pdo, (int) $room['id'])['game_state'], true);
    wb1Assert(($msFinal['status'] ?? '') === 'finished' && (int) $msFinal['safeCellsRemaining'] === 0, "Minesweeper must finish with 0 safe cells left (steps={$steps})");
    wb1Assert(count($msFinal['gameResults'] ?? []) === 3, 'Minesweeper must produce 3 ranked gameResults');

    echo "PASS [minesweeper_br]: bot safe opening, mine stun-skip, and full match finished in {$steps} steps\n";
    exit(0);
}

// =====================================================================
// CASE 6: DURAK (1 Human + 3 Bots, Single-Step via get_state by Guest!)
// =====================================================================
if ($caseArg === 'durak') {
    require_once __DIR__ . '/../server/games/durak.php';

    $hostHuman = createTestUser($pdo, 66001, 'HostDurak');
    $bot1 = createTestUser($pdo, -101, 'DurakEasy', 1);
    $bot1['bot_difficulty'] = 'easy';
    $bot2 = createTestUser($pdo, -201, 'DurakMed', 1);
    $bot2['bot_difficulty'] = 'medium';
    $bot3 = createTestUser($pdo, -301, 'DurakHard', 1);
    $bot3['bot_difficulty'] = 'hard';

    $room = createTestRoom($pdo, $hostHuman, 'durak', [$bot1, $bot2, $bot3]);
    callJsonAction(static fn() => action_start_game($pdo, $hostHuman, ['game_name' => 'durak']));
    $startMatch = callJsonAction(static fn() => action_game_action($pdo, $hostHuman, [
        'type' => 'start_match',
        'deck_profile_id' => 'durak_36',
        'allow_throw_in' => true,
        'allow_transfer' => true,
    ]));
    wb1Assert(($startMatch['status'] ?? '') === 'ok', 'Durak start_match ok');

    $players = fetchPlayersForRuntime($pdo, (int) $room['id']);
    $steps = 0;
    $botStepsExecuted = 0;
    $sawChainedBotPacing = false;

    while ($steps < 600) {
        $r = fetchRoomRow($pdo, (int) $room['id']);
        $s = json_decode((string) $r['game_state'], true);
        if (($s['phase'] ?? '') === 'finished') {
            break;
        }
        $actorId = (string) ($s['actor_id'] ?? '');
        if ($actorId === (string) $hostHuman['id']) {
            // Human chooses a legal action using Durak's legal action lister
            $legal = durakListLegalBotActions($s, $actorId);
            wb1Assert(!empty($legal), 'Human in Durak must have at least one legal action');
            $chosen = $legal[0];
            $payload = ['type' => $chosen['type']];
            if (isset($chosen['card_id'])) {
                $payload['card_id'] = $chosen['card_id'];
            }
            if (isset($chosen['attack_card_id'])) {
                $payload['attack_card_id'] = $chosen['attack_card_id'];
            }
            $res = callJsonAction(static fn() => action_game_action($pdo, $hostHuman, $payload));
            wb1Assert(($res['status'] ?? '') === 'ok', 'Human Durak action ok: ' . ($res['message'] ?? ''));
        } else {
            // Bot turn -> simulate a non-host observer calling BotRuntime!
            $beforeSig = durakBotStateSignature($s);
            $readyAt = botRuntimeReadReadyAtMs('durak', $s);
            if ($readyAt > 0) {
                $early = botRuntimeAdvanceRoom($pdo, $r, $players, ['now_ms' => $readyAt - 200]);
                wb1Assert($early['acted'] === false && $early['next_due_ms'] >= 150, 'Early Durak poll must wait for bot_ready_at');
                $dueAt = $readyAt + 50;
            } else {
                $dueAt = (int) round(microtime(true) * 1000) + 2000;
            }
            $r = fetchRoomRow($pdo, (int) $room['id']);
            $adv = botRuntimeAdvanceRoom($pdo, $r, $players, ['now_ms' => $dueAt, 'actor_user_id' => $bot1['id']]);
            wb1Assert($adv['acted'] === true, "Durak bot step {$steps} must advance exactly 1 step");
            $botStepsExecuted++;
            if ($adv['next_due_ms'] > 0) {
                $sawChainedBotPacing = true;
            }
            $afterS = json_decode((string) fetchRoomRow($pdo, (int) $room['id'])['game_state'], true);
            wb1Assert(durakBotStateSignature($afterS) !== $beforeSig, 'Durak bot step must mutate state');
        }
        $steps++;
    }

    $durakFinal = json_decode((string) fetchRoomRow($pdo, (int) $room['id'])['game_state'], true);
    wb1Assert(($durakFinal['phase'] ?? '') === 'finished', "Durak (1+3 bots) must finish cleanly (steps={$steps})");
    wb1Assert($botStepsExecuted >= 5, "Expected multiple stepped bot actions (got {$botStepsExecuted})");
    wb1Assert($sawChainedBotPacing, 'Chained bot turns in 4-player Durak must emit next_due_ms > 0 between steps');

    echo "PASS [durak]: 1 human + 3 bots finished in {$steps} steps ({$botStepsExecuted} paced single bot steps)\n";
    exit(0);
}

// =====================================================================
// CASE 7: BACKGAMMON (BotRuntime pacing + full Bot-vs-Bot match)
// =====================================================================
if ($caseArg === 'backgammon_game') {
    require_once __DIR__ . '/../server/games/backgammon_game.php';

    $botW = createTestUser($pdo, -201, 'BgWhite', 1);
    $botW['bot_difficulty'] = 'medium';
    $botB = createTestUser($pdo, -301, 'BgBlack', 1);
    $botB['bot_difficulty'] = 'hard';

    $room = createTestRoom($pdo, $botW, 'backgammon_game', [$botB]);
    $startRes = callJsonAction(static fn() => action_start_game($pdo, $botW, ['game_name' => 'backgammon_game']));
    wb1Assert(($startRes['status'] ?? '') === 'ok' && (int) ($startRes['bot_next_due_ms'] ?? 0) > 0, 'Backgammon start_game schedules first bot step');

    $players = fetchPlayersForRuntime($pdo, (int) $room['id']);

    // Verify pacing: poll early via BotRuntime -> must not act prematurely
    $r0 = fetchRoomRow($pdo, (int) $room['id']);
    $st0 = json_decode((string) $r0['game_state'], true);
    $readyMs = botRuntimeReadReadyAtMs('backgammon_game', $st0);
    wb1Assert($readyMs > 0, 'Backgammon initial state must have ready timestamp');
    $early = botRuntimeAdvanceRoom($pdo, $r0, $players, ['now_ms' => $readyMs - 200]);
    wb1Assert($early['acted'] === false && $early['next_due_ms'] >= 80, 'Early Backgammon poll must wait and return remaining ms');

    // Poll when due -> advances 1 step
    $due = botRuntimeAdvanceRoom($pdo, $r0, $players, ['now_ms' => $readyMs + 50, 'actor_user_id' => $botB['id']]);
    wb1Assert($due['acted'] === true, 'Due Backgammon poll must execute 1 bot step');

    // Run full match via BotRuntime (immediate mode) to finished
    $steps = 1;
    while ($steps < 1800) {
        $r = fetchRoomRow($pdo, (int) $room['id']);
        $s = json_decode((string) $r['game_state'], true);
        if (($s['status'] ?? '') === 'finished') {
            break;
        }
        $adv = botRuntimeAdvanceRoom($pdo, $r, $players, ['immediate' => true]);
        wb1Assert($adv['acted'] === true, "Backgammon bot step {$steps} must advance");
        $steps++;
    }

    $bgFinal = json_decode((string) fetchRoomRow($pdo, (int) $room['id'])['game_state'], true);
    wb1Assert(($bgFinal['status'] ?? '') === 'finished' && in_array($bgFinal['winner'] ?? null, ['white', 'black'], true), "Backgammon must finish cleanly via BotRuntime (steps={$steps})");

    echo "PASS [backgammon_game]: paced start + full match finished via BotRuntime in {$steps} steps (winner={$bgFinal['winner']})\n";
    exit(0);
}

fwrite(STDERR, "Unknown test case: {$caseArg}\n");
exit(2);
