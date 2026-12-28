<?php

declare(strict_types=1);

/**
 * Wave B2 Automated Test & Server-Driven BotRuntime Simulation Suite:
 *  - Verifies all 11 bot-enabled games are registered in botRuntimeSupportsGame()
 *  - Verifies client JS files no longer run legacy setInterval(... type='tick') timers
 *  - Full host-independent server BotRuntime simulations (NO host client, NO type='tick' calls)
 *    for all 5 Wave B2 games:
 *      1) bunker (reveal -> discussion -> vote_query -> voting -> tie_reveal -> tie_voting)
 *      2) partybattle (submit -> vote -> round_results via fast local answers, + 15-bot stress check)
 *      3) brainbattle (easy vs hard difficulty stats + bot auto-answer + server round timeout)
 *      4) wordclash (human enters 0 words; 2 bots medium/hard guess on schedule + solver + exhaustion)
 *      5) wordclash_party (Case A: bot leader chooses active word; Case B: human leader, 2 bots guess to intermission)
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
        'registry_and_js_guards',
        'bunker',
        'partybattle',
        'brainbattle',
        'wordclash',
        'wordclash_party',
    ];
    foreach ($cases as $c) {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg('--case=' . $c);
        passthru($cmd, $exitCode);
        if ($exitCode !== 0) {
            fwrite(STDERR, "FAILED case: {$c} (exit {$exitCode})\n");
            exit($exitCode);
        }
    }
    echo "ALL Wave B2 BotRuntime tests & 5 game simulations PASSED\n";
    exit(0);
}

// === SHARED TEST HARNESS ===

define('BOT_TOKEN', 'wave_b2_test_bot_token_123456789');
define('IP_SALT', 'wave_b2_test_ip_salt');
define('PUBLIC_BOT_USERNAME', 'moodonapp');

if (!class_exists('TelegramLogger')) {
    class TelegramLogger
    {
        public static ?string $lastError = null;
        public static function logEvent($channel, $message, $payload = []): void {}
        public static function logError($channel, $error = [], $context = []): void {}
        public static function log($message, $context = []): void {}
        public static function info($tag, $payload = []): void {}
        public static function sendAnalytics($event, $details = ''): void {}
    }
}

class WaveB2TestError extends Error {}

function sendError($message): void
{
    throw new WaveB2TestError((string) $message);
}

function wb2Assert($cond, string $msg): void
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
 * SQLite PDO with lightweight MySQL syntax normalization (FOR UPDATE, INSERT IGNORE, NOW()).
 */
class WaveB2SqlitePdo extends PDO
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

$pdo = new WaveB2SqlitePdo();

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

function createTestRoom(PDO $pdo, array $host, string $gameType, array $extraMembers = [], string $status = 'playing', ?array $initialState = null): array
{
    $code = 'B2' . strtoupper(substr(md5(uniqid('', true)), 0, 4));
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
    foreach ($extraMembers as $member) {
        $pdo->prepare("INSERT INTO room_players (room_id, user_id, is_host, is_bot, bot_difficulty) VALUES (?, ?, 0, ?, ?)")
            ->execute([$roomId, $member['id'], (int) ($member['is_bot'] ?? 0), $member['bot_difficulty'] ?? 'medium']);
    }
    return fetchRoomRow($pdo, $roomId);
}

function fetchRoomRow(PDO $pdo, int $roomId): array
{
    $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
    $stmt->execute([$roomId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function decodeRoomState(PDO $pdo, int $roomId): array
{
    $row = fetchRoomRow($pdo, $roomId);
    return json_decode((string) ($row['game_state'] ?? '{}'), true) ?: [];
}

/**
 * Simulates a non-host Guest polling get_state / botRuntimeAdvanceRoom while advancing simulated clock.
 */
function advanceGuestBotStep(PDO $pdo, int $roomId, int $guestUserId, int &$nowMs): array
{
    $room = fetchRoomRow($pdo, $roomId);
    $players = botRuntimeFetchRoomPlayers($pdo, $roomId);
    $res = botRuntimeAdvanceRoom($pdo, $room, $players, [
        'now_ms' => $nowMs,
        'actor_user_id' => $guestUserId,
    ]);
    if (!$res['acted'] && $res['next_due_ms'] > 0) {
        $nowMs += (int) $res['next_due_ms'] + 25;
        $room = fetchRoomRow($pdo, $roomId);
        $res = botRuntimeAdvanceRoom($pdo, $room, $players, [
            'now_ms' => $nowMs,
            'actor_user_id' => $guestUserId,
        ]);
    }
    return $res;
}

// === CASE 0: Registry & Client Tick Timer Guards ===
if ($caseArg === 'registry_and_js_guards') {
    $expectedSupported = [
        'tictactoe',
        'tictactoe_ultimate',
        'blokus',
        'minesweeper_br',
        'durak',
        'backgammon_game',
        'bunker',
        'partybattle',
        'brainbattle',
        'wordclash',
        'wordclash_party',
    ];
    foreach ($expectedSupported as $g) {
        wb2Assert(botRuntimeSupportsGame($g) === true, "botRuntimeSupportsGame must support {$g}");
    }
    wb2Assert(botRuntimeSupportsGame('spyfall') === false, 'spyfall must NOT be supported by BotRuntime');

    // Verify legacy setInterval tick timers are disabled in Wave B2 JS files
    $bunkerJs = (string) file_get_contents(__DIR__ . '/../js/games/bunker/index.js');
    wb2Assert(!str_contains($bunkerJs, 'setInterval(runBunkerTick'), 'bunker/index.js must not schedule setInterval(runBunkerTick)');

    $bbJs = (string) file_get_contents(__DIR__ . '/../js/games/brainbattle.js');
    wb2Assert(!str_contains($bbJs, 'setInterval(runBrainBattleAutoTick'), 'brainbattle.js must not schedule setInterval(runBrainBattleAutoTick)');

    $wcpJs = (string) file_get_contents(__DIR__ . '/../js/games/wordclash_party/ui.js');
    wb2Assert(!str_contains($wcpJs, 'setInterval(runWordClashPartyTick'), 'wordclash_party/ui.js must not schedule setInterval(runWordClashPartyTick)');

    echo "PASS [registry_and_js_guards]: all 11 games registered & client tick timers disabled\n";
    exit(0);
}

// === CASE 1: BUNKER ===
if ($caseArg === 'bunker') {
    require_once __DIR__ . '/../server/games/bunker.php';

    $host = createTestUser($pdo, 50001, 'HumanHost', 0);
    $bot1 = createTestUser($pdo, -201, 'Макс', 1) + ['bot_difficulty' => 'medium'];
    $bot2 = createTestUser($pdo, -202, 'Алиса', 1) + ['bot_difficulty' => 'medium'];
    $bot3 = createTestUser($pdo, -203, 'Артём', 1) + ['bot_difficulty' => 'medium'];

    $room = createTestRoom($pdo, $host, 'bunker', [$bot1, $bot2, $bot3], 'playing', getInitialState());
    $roomId = (int) $room['id'];
    $hostRoom = array_merge($room, ['is_host' => 1]);

    // Init & start Round 1
    $initRes = handleGameAction($pdo, $hostRoom, $host, ['type' => 'init_bunker', 'mode' => 'normal', 'ai_mode' => 'false']);
    wb2Assert(($initRes['status'] ?? '') === 'ok', 'bunker init_bunker must succeed');
    $hostRoom = array_merge(fetchRoomRow($pdo, $roomId), ['is_host' => 1]);
    $introRes = handleGameAction($pdo, $hostRoom, $host, ['type' => 'finish_intro']);
    wb2Assert(($introRes['status'] ?? '') === 'ok', 'bunker finish_intro must succeed');

    $nowMs = (int) round(microtime(true) * 1000);
    $guestActorId = 99999; // Simulate non-host participant calling get_state
    $botSteps = 0;

    // Drive Round 1: bots reveal professions + discuss; human takes their single turn
    $humanTurnCompleted = false;
    for ($i = 0; $i < 40; $i++) {
        $st = decodeRoomState($pdo, $roomId);
        if (($st['phase'] ?? '') !== 'round') {
            break;
        }
        if ((string) ($st['current_player_id'] ?? '') === (string) $host['id']) {
            // Confirm BotRuntime does NOT act on human's turn
            $noOp = botRuntimeAdvanceRoom($pdo, $room, botRuntimeFetchRoomPlayers($pdo, $roomId), ['now_ms' => $nowMs]);
            wb2Assert(!$noOp['acted'] && $noOp['next_due_ms'] === 0, 'bunker BotRuntime must stay idle on human turn');

            $hr = array_merge(fetchRoomRow($pdo, $roomId), ['is_host' => 0]);
            $rev = handleGameAction($pdo, $hr, $host, ['type' => 'reveal_card', 'card_type' => 'professions']);
            wb2Assert(($rev['status'] ?? '') === 'ok', 'human reveal profession must succeed');
            $hr = array_merge(fetchRoomRow($pdo, $roomId), ['is_host' => 0]);
            $end = handleGameAction($pdo, $hr, $host, ['type' => 'end_turn']);
            wb2Assert(($end['status'] ?? '') === 'ok', 'human end_turn must succeed');
            $humanTurnCompleted = true;
            continue;
        }

        $res = advanceGuestBotStep($pdo, $roomId, $guestActorId, $nowMs);
        wb2Assert($res['acted'] === true, "bunker bot step must act on iteration {$i}");
        $botSteps++;
    }

    wb2Assert($humanTurnCompleted, 'human should have taken a turn in Round 1');
    wb2Assert($botSteps >= 6, "3 bots should take at least 6 steps (reveal+discussion each), got {$botSteps}");

    // Verify all 3 bots revealed their profession card
    $st = decodeRoomState($pdo, $roomId);
    foreach ([$bot1, $bot2, $bot3] as $b) {
        wb2Assert(!empty($st['players_cards'][(string) $b['id']]['professions']['revealed']), "bot {$b['id']} must reveal profession first");
    }

    // Round 1 post-round is vote_query (optional vote)
    wb2Assert(($st['phase'] ?? '') === 'vote_query', 'Round 1 should transition to vote_query, got ' . ($st['phase'] ?? ''));

    // Bots answer vote_query automatically via BotRuntime (Guest polling)
    for ($i = 0; $i < 5; $i++) {
        $res = advanceGuestBotStep($pdo, $roomId, $guestActorId, $nowMs);
        if (!$res['acted']) {
            break;
        }
    }
    $st = decodeRoomState($pdo, $roomId);
    foreach ([$bot1, $bot2, $bot3] as $b) {
        wb2Assert(($st['vote_query_result'][(string) $b['id']] ?? '') === 'yes', "bot {$b['id']} must answer vote_query");
    }
    wb2Assert(($st['phase'] ?? '') === 'vote_query', 'vote_query must wait for human answer');

    // Human answers 'yes' -> enters voting
    $hr = array_merge(fetchRoomRow($pdo, $roomId), ['is_host' => 0]);
    $vq = handleGameAction($pdo, $hr, $host, ['type' => 'vote_query_answer', 'answer' => 'yes']);
    wb2Assert(($vq['status'] ?? '') === 'ok', 'human vote_query_answer must succeed');
    $st = decodeRoomState($pdo, $roomId);
    wb2Assert(($st['phase'] ?? '') === 'voting', 'phase must enter voting after unanimous yes');

    // Bots cast votes via BotRuntime (never voting for self)
    for ($i = 0; $i < 5; $i++) {
        $res = advanceGuestBotStep($pdo, $roomId, $guestActorId, $nowMs);
        if (!$res['acted']) {
            break;
        }
    }
    $st = decodeRoomState($pdo, $roomId);
    foreach ([$bot1, $bot2, $bot3] as $b) {
        $bid = (string) $b['id'];
        wb2Assert(isset($st['votes'][$bid]), "bot {$bid} must cast vote");
        wb2Assert((string) $st['votes'][$bid] !== $bid, "bot {$bid} must never vote for self");
    }

    // Human votes -> resolves voting into vote_results, outro, or tie_reveal
    $hr = array_merge(fetchRoomRow($pdo, $roomId), ['is_host' => 0]);
    $vk = handleGameAction($pdo, $hr, $host, ['type' => 'vote_kick', 'target_id' => (string) $bot1['id']]);
    wb2Assert(($vk['status'] ?? '') === 'ok', 'human vote_kick must succeed');
    $st = decodeRoomState($pdo, $roomId);
    wb2Assert(in_array($st['phase'] ?? '', ['vote_results', 'outro', 'tie_reveal'], true), 'voting must resolve to vote_results/outro/tie_reveal, got ' . ($st['phase'] ?? ''));

    // Explicitly verify tie_reveal -> tie_voting -> resolved with bot candidates via BotRuntime
    $st['phase'] = 'tie_reveal';
    $st['kicked_players'] = [];
    $st['tie_candidates'] = [(string) $bot1['id'], (string) $bot2['id']];
    $st['tie_revealed_players'] = [];
    $st['tie_revealed_count'] = 0;
    $st['votes'] = [];
    $st['players_cards'][(string) $bot1['id']]['facts']['revealed'] = false;
    $st['players_cards'][(string) $bot2['id']]['luggage']['revealed'] = false;
    updateGameState($roomId, $st);

    for ($i = 0; $i < 6; $i++) {
        $stCheck = decodeRoomState($pdo, $roomId);
        if (($stCheck['phase'] ?? '') === 'tie_voting') {
            break;
        }
        $res = advanceGuestBotStep($pdo, $roomId, $guestActorId, $nowMs);
        wb2Assert($res['acted'] === true, 'bot tie_reveal must advance');
    }
    $st = decodeRoomState($pdo, $roomId);
    wb2Assert(($st['phase'] ?? '') === 'tie_voting', 'tie_reveal with bot candidates must advance to tie_voting, got ' . ($st['phase'] ?? ''));
    wb2Assert(count($st['tie_revealed_players'] ?? []) === 2, 'both bot tie candidates must have revealed a duel card');

    // Bots vote in tie_voting too
    for ($i = 0; $i < 5; $i++) {
        $res = advanceGuestBotStep($pdo, $roomId, $guestActorId, $nowMs);
        if (!$res['acted']) {
            break;
        }
    }
    $st = decodeRoomState($pdo, $roomId);
    wb2Assert(count($st['votes'] ?? []) === 3, 'all 3 bots must vote in tie_voting');
    wb2Assert(!empty($GLOBALS['__wsNotifiedRooms']), 'WS notifications must fire on bot steps');

    echo "PASS [bunker]: reveal/discussion/vote_query/voting/tie_reveal/tie_voting all driven by BotRuntime\n";
    exit(0);
}

// === CASE 2: PARTYBATTLE ===
if ($caseArg === 'partybattle') {
    require_once __DIR__ . '/../server/games/partybattle.php';

    $host = createTestUser($pdo, 50101, 'HumanPlayer', 0);
    $bot1 = createTestUser($pdo, -201, 'Макс', 1) + ['bot_difficulty' => 'medium'];
    $bot2 = createTestUser($pdo, -202, 'Алиса', 1) + ['bot_difficulty' => 'medium'];

    $room = createTestRoom($pdo, $host, 'partybattle', [$bot1, $bot2], 'playing', getInitialState());
    $roomId = (int) $room['id'];
    $hostRoom = array_merge($room, ['is_host' => 1]);

    // Start game in joke mode (has_submission = true, no external GIF network needed)
    $startRes = handleGameAction($pdo, $hostRoom, $host, [
        'type' => 'start_game',
        'rounds' => 2,
        'mode' => ['joke'],
        'theme' => 'base',
        'ai_mode' => 'false',
    ]);
    wb2Assert(($startRes['status'] ?? '') === 'ok', 'partybattle start_game must succeed');

    $st = decodeRoomState($pdo, $roomId);
    wb2Assert(($st['round']['step'] ?? '') === 'submit', 'joke round must start in submit step');

    $nowMs = (int) round(microtime(true) * 1000);
    $guestActorId = 99999;
    $t0 = microtime(true);

    // Bots submit locally via BotRuntime BEFORE human submits (proves fast local answers, no LLM block)
    $botSubmitCount = 0;
    for ($i = 0; $i < 5; $i++) {
        $res = advanceGuestBotStep($pdo, $roomId, $guestActorId, $nowMs);
        if (!$res['acted']) {
            break;
        }
        $botSubmitCount++;
    }
    $elapsedSec = microtime(true) - $t0;
    wb2Assert($botSubmitCount === 2, "expected 2 bot submissions, got {$botSubmitCount}");
    wb2Assert($elapsedSec < 1.0, "local bot submissions must be fast (<1s), took {$elapsedSec}s");

    $st = decodeRoomState($pdo, $roomId);
    wb2Assert(($st['round']['step'] ?? '') === 'submit', 'must remain in submit while human has not answered');
    wb2Assert(isset($st['round']['submissions']['entries'][(string) $bot1['id']]), 'bot1 must have submitted');
    wb2Assert(isset($st['round']['submissions']['entries'][(string) $bot2['id']]), 'bot2 must have submitted');

    // Human submits -> automatically closes submit and transitions to vote
    $hr = array_merge(fetchRoomRow($pdo, $roomId), ['is_host' => 0]);
    $subRes = handleGameAction($pdo, $hr, $host, ['type' => 'submit_answer', 'answer' => 'Смешной ответ человека']);
    wb2Assert(($subRes['status'] ?? '') === 'ok', 'human submit_answer must succeed');

    $st = decodeRoomState($pdo, $roomId);
    wb2Assert(($st['round']['step'] ?? '') === 'vote', 'submit must close into vote once all 3 submitted');

    // Bots vote via BotRuntime (never self)
    $botVoteCount = 0;
    for ($i = 0; $i < 5; $i++) {
        $res = advanceGuestBotStep($pdo, $roomId, $guestActorId, $nowMs);
        if (!$res['acted']) {
            break;
        }
        $botVoteCount++;
    }
    wb2Assert($botVoteCount === 2, "expected 2 bot votes, got {$botVoteCount}");

    $st = decodeRoomState($pdo, $roomId);
    foreach ([$bot1, $bot2] as $b) {
        $bid = (string) $b['id'];
        wb2Assert(isset($st['round']['voting']['votes'][$bid]), "bot {$bid} must vote");
        wb2Assert((string) $st['round']['voting']['votes'][$bid] !== $bid, "bot {$bid} must not self-vote");
    }

    // Human votes using opaque public ballot ID -> closes voting into results
    $publicTarget = pbPublicBallotId($st['round'], (string) $bot1['id']);
    $hr = array_merge(fetchRoomRow($pdo, $roomId), ['is_host' => 0]);
    $voteRes = handleGameAction($pdo, $hr, $host, ['type' => 'vote', 'target_id' => $publicTarget]);
    wb2Assert(($voteRes['status'] ?? '') === 'ok', 'human vote must succeed');

    $st = decodeRoomState($pdo, $roomId);
    wb2Assert(($st['round']['step'] ?? '') === 'results', 'voting must close into results');
    wb2Assert(($st['phase'] ?? '') === 'round_results', 'phase must become round_results');
    wb2Assert(array_sum($st['scores'] ?? []) >= 300, 'scores must be awarded for 3 votes');

    // Stress check: 15 bots across all text modes + meme fallback must produce non-empty valid answers
    foreach (['joke', 'advice', 'acronym', 'caption', 'bluff', 'meme'] as $mode) {
        $mockRound = [
            'mode' => $mode,
            'prompt' => ['body' => 'Тестовая ситуация', 'truth' => 'секретная правда'],
            'submissions' => ['entries' => []],
        ];
        $mockState = ['round' => $mockRound, 'hands' => []];
        for ($k = 1; $k <= 15; $k++) {
            $bid = (string) (-200 - $k);
            $ans = pb_pickLocalBotSubmission($mockState, $mockRound, $bid);
            wb2Assert(is_string($ans) && trim($ans) !== '', "15-bot local answer for {$mode} #{$k} must not be empty");
            $mockRound['submissions']['entries'][$bid] = ['id' => $bid, 'author_id' => $bid, 'value' => $ans];
        }
    }

    echo "PASS [partybattle]: submit -> vote -> results driven locally by BotRuntime + 15-bot stress check\n";
    exit(0);
}

// === CASE 3: BRAINBATTLE ===
if ($caseArg === 'brainbattle') {
    require_once __DIR__ . '/../server/games/brainbattle.php';

    $host = createTestUser($pdo, 50201, 'HumanPlayer', 0);
    $botEasy = createTestUser($pdo, -101, 'Лёха', 1) + ['bot_difficulty' => 'easy'];
    $botHard = createTestUser($pdo, -301, 'Магнус', 1) + ['bot_difficulty' => 'hard'];

    $room = createTestRoom($pdo, $host, 'brainbattle', [$botEasy, $botHard], 'playing', getInitialState());
    $roomId = (int) $room['id'];
    $hostRoom = array_merge($room, ['is_host' => 1]);

    // Start match with deterministic non-AI category (logic)
    $setupRes = handleGameAction($pdo, $hostRoom, $host, [
        'type' => 'setup_game',
        'rounds' => 3,
        'categories' => json_encode(['logic']),
        'selected_games' => json_encode(['math_blitz']),
    ]);
    wb2Assert(($setupRes['status'] ?? '') === 'ok', 'brainbattle setup_game must succeed');

    $st = decodeRoomState($pdo, $roomId);
    wb2Assert(($st['phase'] ?? '') === 'playing', 'brainbattle must enter playing phase');

    // Statistical check: easy vs hard difficulty genuinely affects accuracy, speed & blind_timer error
    $easyCorrect = 0;
    $hardCorrect = 0;
    $easyTimeSum = 0;
    $hardTimeSum = 0;
    $easyBlindErr = 0;
    $hardBlindErr = 0;
    $blindState = [
        'phase' => 'playing',
        'previous_game_type' => 'blind_timer',
        'round_data' => ['type' => 'blind_timer', 'target' => 5000],
    ];
    for ($s = 0; $s < 120; $s++) {
        $re = bbGenerateBotRoundResult(['bot_difficulty' => 'easy'], $st);
        $rh = bbGenerateBotRoundResult(['bot_difficulty' => 'hard'], $st);
        if (!empty($re['correct'])) $easyCorrect++;
        if (!empty($rh['correct'])) $hardCorrect++;
        $easyTimeSum += (int) $re['time'];
        $hardTimeSum += (int) $rh['time'];

        $be = bbGenerateBotRoundResult(['bot_difficulty' => 'easy'], $blindState);
        $bh = bbGenerateBotRoundResult(['bot_difficulty' => 'hard'], $blindState);
        $easyBlindErr += (int) $be['time'];
        $hardBlindErr += (int) $bh['time'];
    }
    wb2Assert($hardCorrect > $easyCorrect + 25, "hard accuracy ({$hardCorrect}/120) must clearly exceed easy ({$easyCorrect}/120)");
    wb2Assert($hardTimeSum < $easyTimeSum, "hard bots must answer faster than easy bots");
    wb2Assert($hardBlindErr < $easyBlindErr / 2, "hard blind_timer error must be much smaller than easy");

    // Now simulate Guest polling BotRuntime without any client tick and without human answering
    $nowMs = ((int) $st['round_started_at']) * 1000 + 200;
    $guestActorId = 99999;

    // Step 1 & 2: both bots answer automatically
    $r1 = advanceGuestBotStep($pdo, $roomId, $guestActorId, $nowMs);
    $r2 = advanceGuestBotStep($pdo, $roomId, $guestActorId, $nowMs);
    wb2Assert($r1['acted'] === true && $r2['acted'] === true, 'both bots must answer via BotRuntime');

    $st = decodeRoomState($pdo, $roomId);
    wb2Assert(isset($st['round_results'][(string) $botEasy['id']]), 'easy bot must have answered');
    wb2Assert(isset($st['round_results'][(string) $botHard['id']]), 'hard bot must have answered');
    wb2Assert(!isset($st['round_results'][(string) $host['id']]), 'human must not be timed out before deadline');

    // Step 3: BotRuntime schedules round_timeout until deadline
    $roomNow = fetchRoomRow($pdo, $roomId);
    $players = botRuntimeFetchRoomPlayers($pdo, $roomId);
    $waitRes = botRuntimeAdvanceRoom($pdo, $roomNow, $players, ['now_ms' => $nowMs, 'actor_user_id' => $guestActorId]);
    wb2Assert(!$waitRes['acted'] && $waitRes['next_due_ms'] > 0, 'BotRuntime must schedule next_due_ms for round timeout');

    // Jump clock past round_timeout_seconds -> server closes missing human via BotRuntime!
    $nowMs = ((int) $st['round_started_at'] + (int) $st['round_timeout_seconds'] + 1) * 1000;
    $roomNow = fetchRoomRow($pdo, $roomId);
    $timeoutRes = botRuntimeAdvanceRoom($pdo, $roomNow, $players, ['now_ms' => $nowMs, 'actor_user_id' => $guestActorId]);
    wb2Assert($timeoutRes['acted'] === true, 'BotRuntime must fire server round_timeout when deadline passes');
    wb2Assert($timeoutRes['next_due_ms'] === 0, 'no further pending bot action after everyone answered/timed out');

    $st = decodeRoomState($pdo, $roomId);
    wb2Assert(!empty($st['round_results'][(string) $host['id']]['timed_out']), 'unanswered human must be marked timed_out=true');

    echo "PASS [brainbattle]: difficulty profiles verified + bots answer & round times out via BotRuntime\n";
    exit(0);
}

// === CASE 4: WORDCLASH ===
if ($caseArg === 'wordclash') {
    require_once __DIR__ . '/../server/games/wordclash.php';

    $host = createTestUser($pdo, 50301, 'SilentHuman', 0);
    $botMed = createTestUser($pdo, -201, 'Макс', 1) + ['bot_difficulty' => 'medium'];
    $botHard = createTestUser($pdo, -301, 'Эйнштейн', 1) + ['bot_difficulty' => 'hard'];

    $room = createTestRoom($pdo, $host, 'wordclash', [$botMed, $botHard], 'playing', getInitialState());
    $roomId = (int) $room['id'];
    $hostRoom = array_merge($room, ['is_host' => 1]);

    // Start 1-round game (5-letter words)
    $cfgRes = handleGameAction($pdo, $hostRoom, $host, [
        'type' => 'configure_game',
        'word_length' => 5,
        'round_count' => 1,
        'start' => 'true',
    ]);
    wb2Assert(($cfgRes['status'] ?? '') === 'ok', 'wordclash configure_game start must succeed');

    $st = decodeRoomState($pdo, $roomId);
    wb2Assert(($st['phase'] ?? '') === 'playing' && !empty($st['secret_word']), 'wordclash must enter playing with secret_word');

    // Verify smart solver directly: hard respects green, yellow (present & not at bad pos), grey & no duplicates
    $dict = loadWords(5);
    $targets = loadTargetWords(5);
    $sampleSecret = $targets[0];
    $sampleGuess = $targets[1] !== $sampleSecret ? $targets[1] : $targets[2];
    $samplePattern = wcCalculatePattern($sampleSecret, $sampleGuess);
    $hardPick = wcPickBotGuess('hard', [['word' => $sampleGuess, 'pattern' => $samplePattern]], [$sampleGuess], $dict, $targets);
    wb2Assert($hardPick !== null && $hardPick !== $sampleGuess, 'hard solver must return a new unused word');
    $pickChars = mb_str_split($hardPick);
    $guessChars = mb_str_split($sampleGuess);
    foreach ($samplePattern as $idx => $p) {
        if ($p === 2) {
            wb2Assert(($pickChars[$idx] ?? '') === $guessChars[$idx], 'hard solver must keep green letters in position');
        } elseif ($p === 1) {
            wb2Assert(mb_strpos($hardPick, $guessChars[$idx], 0, 'UTF-8') !== false, 'hard solver must include yellow letter');
            wb2Assert(($pickChars[$idx] ?? '') !== $guessChars[$idx], 'hard solver must not repeat yellow letter at same pos');
        }
    }

    // Human NEVER submits a single word! Guest polls BotRuntime until bots guess the word or exhaust 6 attempts each.
    $nowMs = (int) round(microtime(true) * 1000);
    $guestActorId = 99999;
    $steps = 0;

    for ($i = 0; $i < 20; $i++) {
        $res = advanceGuestBotStep($pdo, $roomId, $guestActorId, $nowMs);
        if (!$res['acted']) {
            break;
        }
        $steps++;
    }

    $st = decodeRoomState($pdo, $roomId);
    wb2Assert($steps >= 1 && $steps <= 12, "bots should make between 1 and 12 total guesses, got {$steps}");

    $medCount = 0;
    $hardCount = 0;
    $usedWords = [];
    foreach ($st['history'] as $h) {
        wb2Assert(!isset($usedWords[$h['word']]), 'wordclash bots must never submit duplicate words');
        $usedWords[$h['word']] = true;
        if ((string) $h['user_id'] === (string) $botMed['id']) $medCount++;
        if ((string) $h['user_id'] === (string) $botHard['id']) $hardCount++;
    }

    if (!empty($st['winner_id'])) {
        wb2Assert(($st['phase'] ?? '') === 'game_over' && !empty($st['game_over']), 'bot winning final round must transition to game_over');
        wb2Assert(!empty($st['stats_recorded']), 'final round win must record stats');
    } else {
        wb2Assert($medCount === 6 && $hardCount === 6, "if not guessed, both bots must exhaust 6 attempts each (got med={$medCount}, hard={$hardCount})");
        // Verify zero pending action remains for bots now
        $roomNow = fetchRoomRow($pdo, $roomId);
        $afterExhaust = botRuntimeAdvanceRoom($pdo, $roomNow, botRuntimeFetchRoomPlayers($pdo, $roomId), ['now_ms' => $nowMs]);
        wb2Assert(!$afterExhaust['acted'] && $afterExhaust['next_due_ms'] === 0, 'bots must stop cleanly after exhausting 6 attempts');
    }

    // Also test all-players-exhausted transition (bot-only room of 2 bots with hard-to-guess word or forced exhaustion)
    $soloRoom = createTestRoom($pdo, $botMed, 'wordclash', [$botHard], 'playing', [
        'phase' => 'playing',
        'word_length' => 5,
        'round_count' => 2,
        'attempt_limit' => 2,
        'current_round' => 1,
        'secret_word' => $sampleSecret,
        'history' => [],
        'scores' => [],
        'winner_id' => null,
        'game_over' => false,
        'started_at' => time(),
        'stats_recorded' => false,
    ]);
    $soloId = (int) $soloRoom['id'];
    for ($i = 0; $i < 6; $i++) {
        $r = advanceGuestBotStep($pdo, $soloId, $guestActorId, $nowMs);
        if (!$r['acted']) break;
    }
    $soloState = decodeRoomState($pdo, $soloId);
    wb2Assert(($soloState['phase'] ?? '') === 'intermission', 'round must move to intermission when all players exhaust attempts or win');

    echo "PASS [wordclash]: bots guess independently without human input (steps={$steps}, med={$medCount}, hard={$hardCount})\n";
    exit(0);
}

// === CASE 5: WORDCLASH PARTY ===
if ($caseArg === 'wordclash_party') {
    require_once __DIR__ . '/../server/games/wordclash_party.php';

    // --- Case A: Bot is leader -> picks valid active target word and moves to playing ---
    $botLeader = createTestUser($pdo, -201, 'Макс', 1) + ['bot_difficulty' => 'medium'];
    $humanGuesser = createTestUser($pdo, 50401, 'HumanGuesser', 0);

    $roomA = createTestRoom($pdo, $botLeader, 'wordclash_party', [$humanGuesser], 'playing', getInitialState());
    $roomAId = (int) $roomA['id'];
    $roomARow = array_merge($roomA, ['is_host' => 1]);
    $startA = handleGameAction($pdo, $roomARow, $botLeader, ['type' => 'start_game']);
    wb2Assert(($startA['status'] ?? '') === 'ok', 'wordclash_party Case A start_game must succeed');

    $stA = decodeRoomState($pdo, $roomAId);
    wb2Assert(($stA['phase'] ?? '') === 'leader_choose', 'Case A must start in leader_choose');
    wb2Assert((string) ($stA['leader_id'] ?? '') === (string) $botLeader['id'], 'Case A leader must be bot');
    $origCandidates = $stA['candidate_words'] ?? [];
    wb2Assert(!empty($origCandidates), 'Case A must have candidate_words');

    $nowMs = (int) round(microtime(true) * 1000);
    $resA = advanceGuestBotStep($pdo, $roomAId, (int) $humanGuesser['id'], $nowMs);
    wb2Assert($resA['acted'] === true, 'Case A bot leader must choose word via BotRuntime');

    $stA = decodeRoomState($pdo, $roomAId);
    wb2Assert(($stA['phase'] ?? '') === 'playing', 'Case A must transition to playing after bot leader picks word');
    wb2Assert(!empty($stA['secret_word']), 'Case A must set secret_word');
    wb2Assert(wcpIsActiveTargetWord($stA['secret_word'], (int) $stA['word_length']), 'Case A chosen word must satisfy wcpIsActiveTargetWord');
    wb2Assert(empty($stA['candidate_words']), 'Case A candidate_words must be cleared');

    // --- Case B: Human is leader, 2 bots guess with letter filtering until intermission ---
    $humanLeader = createTestUser($pdo, 50402, 'HumanLeader', 0);
    $botMed = createTestUser($pdo, -202, 'Алиса', 1) + ['bot_difficulty' => 'medium'];
    $botHard = createTestUser($pdo, -302, 'Афина', 1) + ['bot_difficulty' => 'hard'];

    $roomB = createTestRoom($pdo, $humanLeader, 'wordclash_party', [$botMed, $botHard], 'playing', getInitialState());
    $roomBId = (int) $roomB['id'];
    $roomBRow = array_merge($roomB, ['is_host' => 1]);
    $startB = handleGameAction($pdo, $roomBRow, $humanLeader, ['type' => 'start_game']);
    wb2Assert(($startB['status'] ?? '') === 'ok', 'wordclash_party Case B start_game must succeed');

    $stB = decodeRoomState($pdo, $roomBId);
    wb2Assert(($stB['phase'] ?? '') === 'leader_choose' && (string) $stB['leader_id'] === (string) $humanLeader['id'], 'Case B human must be leader');

    // Human picks a candidate word
    $chosenWord = $stB['candidate_words'][0];
    $roomBRow = array_merge(fetchRoomRow($pdo, $roomBId), ['is_host' => 1]);
    $chooseRes = handleGameAction($pdo, $roomBRow, $humanLeader, ['type' => 'choose_word', 'word' => $chosenWord]);
    wb2Assert(($chooseRes['status'] ?? '') === 'ok', 'Case B human choose_word must succeed');

    // Bots guess via BotRuntime (no client tick!) until round finishes into intermission
    $guestActorId = 99999;
    $guessSteps = 0;
    for ($i = 0; $i < 20; $i++) {
        $stCheck = decodeRoomState($pdo, $roomBId);
        if (($stCheck['phase'] ?? '') !== 'playing') {
            break;
        }
        $r = advanceGuestBotStep($pdo, $roomBId, $guestActorId, $nowMs);
        wb2Assert($r['acted'] === true, "Case B bot guess must act on step {$i}");
        $guessSteps++;
    }

    $stB = decodeRoomState($pdo, $roomBId);
    wb2Assert(($stB['phase'] ?? '') === 'intermission', 'Case B must reach intermission once both bots finish guessing, got ' . ($stB['phase'] ?? ''));
    wb2Assert($guessSteps >= 2 && $guessSteps <= 12, "Case B total bot guesses should be 2..12, got {$guessSteps}");
    wb2Assert(count($stB['round_results'] ?? []) === 2, 'Case B must record round_results for both guessing bots');

    // Verify each bot never repeated its own guess words
    foreach ([$botMed, $botHard] as $b) {
        $bid = (string) $b['id'];
        $gList = array_column($stB['guesses'][$bid] ?? [], 'word');
        wb2Assert(count($gList) === count(array_unique($gList)), "bot {$bid} must not repeat its own words");
        wb2Assert(count($gList) >= 1 && count($gList) <= 6, "bot {$bid} attempts must be 1..6");
    }

    echo "PASS [wordclash_party]: Case A (bot leader) & Case B (2 bots guess to intermission in {$guessSteps} steps)\n";
    exit(0);
}

fwrite(STDERR, "Unknown case: {$caseArg}\n");
exit(2);
