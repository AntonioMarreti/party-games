<?php
// Offline regression suite for Wave A security, privacy, and anti-cheat fixes.

function waveAssert($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
}

$sub = null;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--sub=')) {
        $sub = substr($arg, 6);
    }
}

// ─── Isolated sub-suite: Auth (dev_login bounds + session TTL) ───────────────
if ($sub === 'auth') {
    if (!defined('ADMIN_IDS')) {
        define('ADMIN_IDS', []);
    }
    require_once __DIR__ . '/../server/lib/shared_helpers.php';

    $authSrc = file_get_contents(__DIR__ . '/../server/auth.php');
    $authSrc = preg_replace('/^\s*<\?php\s*/', '', $authSrc);
    $authSrc = preg_replace('/\?>\s*$/', '', $authSrc);
    $authSrc = preg_replace('/require_once\s+[^;]*config\.php[^;]*;/', '', $authSrc);
    $authSrc = preg_replace('/require_once\s+[^;]*shared_helpers\.php[^;]*;/', '', $authSrc);
    eval($authSrc);

    // 1. dev_login bounds
    waveAssert(resolveDevLoginIndex(null) === 1, 'dev_login defaults to 1');
    waveAssert(resolveDevLoginIndex('1') === 1 && resolveDevLoginIndex('4') === 4, 'dev_login accepts 1..4');
    foreach (['0', '-1', '5', '10', '99999999', '1.5', 'abc'] as $badIdx) {
        waveAssert(resolveDevLoginIndex($badIdx) === null, "dev_login rejects invalid index: $badIdx");
    }

    // 5. getUserByToken session TTL enforcement
    $makeAuthPdo = static function (array $row) {
        return new class($row) {
            public array $queries = [];
            private array $row;
            public function __construct(array $row) { $this->row = $row; }
            public function prepare($sql) {
                $owner = $this;
                $row = $this->row;
                return new class($owner, $sql, $row) {
                    private $owner;
                    private string $sql;
                    private array $row;
                    public function __construct($owner, string $sql, array $row) {
                        $this->owner = $owner;
                        $this->sql = $sql;
                        $this->row = $row;
                    }
                    public function execute($params = []) {
                        $this->owner->queries[] = ['sql' => trim($this->sql), 'params' => $params];
                        return true;
                    }
                    public function fetch() {
                        return str_contains($this->sql, 'FROM users u') ? $this->row : false;
                    }
                };
            }
        };
    };

    // Expired session (TTL=7 days, last_used 10 days ago) -> deleted & returns false without UPDATE
    $pdo = $makeAuthPdo([
        'id' => 42,
        'telegram_id' => 123456,
        'first_name' => 'Alice',
        'session_id' => 999,
        'session_ttl_days' => 7,
        'session_last_used' => date('Y-m-d H:i:s', time() - 10 * 86400),
    ]);
    $expiredUser = getUserByToken('tok_expired');
    waveAssert($expiredUser === false, 'Expired session returns false');
    $executedSqls = array_column($pdo->queries, 'sql');
    waveAssert(count(array_filter($executedSqls, static fn($s) => str_starts_with($s, 'DELETE FROM user_sessions'))) === 1, 'Expired session is deleted');
    waveAssert(count(array_filter($executedSqls, static fn($s) => str_starts_with($s, 'UPDATE user_sessions'))) === 0, 'Expired session does not update last_used');

    // Active session (TTL=7 days, last_used 1 day ago) -> returns user & updates last_used
    $pdo = $makeAuthPdo([
        'id' => 42,
        'telegram_id' => 123456,
        'first_name' => 'Alice',
        'session_id' => 1000,
        'session_ttl_days' => 7,
        'session_last_used' => date('Y-m-d H:i:s', time() - 86400),
    ]);
    $activeUser = getUserByToken('tok_active');
    waveAssert(is_array($activeUser) && (int) $activeUser['id'] === 42, 'Active session returns user');

    // Never-expiring session (TTL=0, last_used 100 days ago) -> returns user
    $pdo = $makeAuthPdo([
        'id' => 42,
        'telegram_id' => 123456,
        'first_name' => 'Alice',
        'session_id' => 1001,
        'session_ttl_days' => 0,
        'session_last_used' => date('Y-m-d H:i:s', time() - 100 * 86400),
    ]);
    $neverExpUser = getUserByToken('tok_never');
    waveAssert(is_array($neverExpUser) && (int) $neverExpUser['id'] === 42, 'TTL=0 session does not expire');

    echo "PASS sub:auth\n";
    exit(0);
}

// ─── Isolated sub-suite: Bunker private history projection ───────────────────
if ($sub === 'bunker') {
    require_once __DIR__ . '/../server/games/bunker.php';

    $baseState = [
        'phase' => 'playing',
        'bunker_features' => ['secret_feature'],
        'threats' => ['secret_threat'],
        'players_cards' => [
            '10' => ['profession' => ['value' => 'Doctor', 'revealed' => false]],
            '20' => ['profession' => ['value' => 'Pilot', 'revealed' => false]],
        ],
        'history' => [
            ['type' => 'public', 'text' => 'Round started'],
            ['type' => 'private', 'user_id' => 10, 'text' => 'Own private note'],
            ['type' => 'private', 'user_id' => '20', 'text' => 'Foreign private note'],
            ['type' => 'private', 'text' => 'Ownerless private note'],
        ],
    ];

    $proj = bunkerBuildPlayerProjection($baseState, 10);
    waveAssert(!isset($proj['bunker_features']) && !isset($proj['threats']), 'Bunker strips server-only decks');
    waveAssert(count($proj['history']) === 2, 'Bunker playing phase keeps only public and own private history');
    waveAssert($proj['history'][0]['type'] === 'public', 'Bunker keeps public history');
    waveAssert((string) $proj['history'][1]['user_id'] === '10', 'Bunker keeps viewer private history');

    $outroState = $baseState;
    $outroState['phase'] = 'outro';
    $outroProj = bunkerBuildPlayerProjection($outroState, 10);
    waveAssert(count($outroProj['history']) === 4, 'Bunker outro keeps full history');

    echo "PASS sub:bunker\n";
    exit(0);
}

// ─── Isolated sub-suite: WordClash Party report_word / block_word ────────────
if ($sub === 'wordclash_party') {
    if (!function_exists('updateGameState')) {
        function updateGameState($roomId, $state) {}
    }
    require_once __DIR__ . '/../server/games/wordclash_party.php';

    $reportPdo = new class {
        public array $inserts = [];
        public function prepare($sql) {
            $owner = $this;
            return new class($owner, $sql) {
                private $owner;
                private $sql;
                public function __construct($owner, $sql) { $this->owner = $owner; $this->sql = $sql; }
                public function execute($params = []) {
                    $this->owner->inserts[] = ['sql' => $this->sql, 'params' => $params];
                    return true;
                }
            };
        }
    };

    $leaderChooseState = [
        'phase' => 'leader_choose',
        'leader_id' => '1',
        'candidate_words' => ['карта', 'слово'],
        'secret_word' => '',
        'guesses' => [],
        'guessed' => [],
        'game_over' => false,
    ];
    $roomLeaderChoose = ['id' => 77, 'game_state' => json_encode($leaderChooseState, JSON_UNESCAPED_UNICODE)];

    // Leader can report candidate word during leader_choose
    $r1 = handleGameAction($reportPdo, $roomLeaderChoose, ['id' => 1], ['type' => 'report_word', 'word' => 'карта']);
    waveAssert(($r1['status'] ?? '') === 'ok' && !empty($r1['reported']), 'Leader can report candidate in leader_choose');

    // Non-leader cannot report candidate during leader_choose
    $r2 = handleGameAction($reportPdo, $roomLeaderChoose, ['id' => 2], ['type' => 'report_word', 'word' => 'карта']);
    waveAssert(($r2['status'] ?? '') === 'error', 'Non-leader cannot report in leader_choose');

    $playingState = [
        'phase' => 'playing',
        'leader_id' => '1',
        'candidate_words' => [],
        'secret_word' => 'карта',
        'guesses' => [],
        'guessed' => ['3' => true],
        'game_over' => false,
    ];
    $roomPlaying = ['id' => 77, 'game_state' => json_encode($playingState, JSON_UNESCAPED_UNICODE)];

    // Non-leader who has NOT guessed cannot probe secret_word via report_word
    $r3 = handleGameAction($reportPdo, $roomPlaying, ['id' => 2], ['type' => 'report_word', 'word' => 'карта']);
    $r4 = handleGameAction($reportPdo, $roomPlaying, ['id' => 2], ['type' => 'report_word', 'word' => 'домик']);
    waveAssert(($r3['status'] ?? '') === 'error' && ($r4['status'] ?? '') === 'error', 'Unrevealed player cannot report during playing');
    waveAssert(($r3['message'] ?? '') === ($r4['message'] ?? ''), 'Unrevealed report error does not act as oracle');

    // Non-admin cannot probe secret_word via block_word
    $r5 = handleGameAction($reportPdo, $roomPlaying, ['id' => 2, 'is_admin' => false], ['type' => 'block_word', 'word' => 'карта']);
    $r6 = handleGameAction($reportPdo, $roomPlaying, ['id' => 2, 'is_admin' => false], ['type' => 'block_word', 'word' => 'домик']);
    waveAssert(($r5['message'] ?? '') === 'Нет прав' && ($r6['message'] ?? '') === 'Нет прав', 'Non-admin block_word rejects before word check');

    // Player who already guessed CAN report secret_word
    $r7 = handleGameAction($reportPdo, $roomPlaying, ['id' => 3], ['type' => 'report_word', 'word' => 'карта']);
    waveAssert(($r7['status'] ?? '') === 'ok' && !empty($r7['reported']), 'Player who guessed can report secret word');

    // After reveal (intermission), non-leader can report secret_word
    $intermissionState = $playingState;
    $intermissionState['phase'] = 'intermission';
    $roomIntermission = ['id' => 77, 'game_state' => json_encode($intermissionState, JSON_UNESCAPED_UNICODE)];
    $r8 = handleGameAction($reportPdo, $roomIntermission, ['id' => 2], ['type' => 'report_word', 'word' => 'карта']);
    waveAssert(($r8['status'] ?? '') === 'ok' && !empty($r8['reported']), 'Any player can report secret word in intermission');

    echo "PASS sub:wordclash_party\n";
    exit(0);
}

// ─── Isolated sub-suite: WordClash submit_guess phase check ──────────────────
if ($sub === 'wordclash') {
    if (!function_exists('updateGameState')) {
        function updateGameState($roomId, $state) {}
    }
    require_once __DIR__ . '/../server/games/wordclash.php';

    $dummyPdo = new class {};
    $intermissionRoom = [
        'id' => 55,
        'game_state' => json_encode([
            'phase' => 'intermission',
            'game_over' => false,
            'word_length' => 5,
            'secret_word' => 'карта',
            'history' => [],
            'scores' => [],
        ], JSON_UNESCAPED_UNICODE),
    ];
    $res = handleGameAction($dummyPdo, $intermissionRoom, ['id' => 1], ['type' => 'submit_guess', 'word' => 'слово']);
    waveAssert(($res['status'] ?? '') === 'error', 'WordClash rejects submit_guess in intermission');

    $setupRoom = [
        'id' => 55,
        'game_state' => json_encode([
            'phase' => 'setup',
            'game_over' => false,
            'word_length' => 5,
            'secret_word' => 'карта',
            'history' => [],
            'scores' => [],
        ], JSON_UNESCAPED_UNICODE),
    ];
    $resSetup = handleGameAction($dummyPdo, $setupRoom, ['id' => 1], ['type' => 'submit_guess', 'word' => 'слово']);
    waveAssert(($resSetup['status'] ?? '') === 'error', 'WordClash rejects submit_guess in setup');

    echo "PASS sub:wordclash\n";
    exit(0);
}

// ─── Main suite ──────────────────────────────────────────────────────────────

if (!defined('ADMIN_IDS')) {
    define('ADMIN_IDS', []);
}
if (!defined('BOT_USERNAME')) {
    define('BOT_USERNAME', 'moodon_test_bot');
}
if (!defined('PUBLIC_BOT_USERNAME')) {
    define('PUBLIC_BOT_USERNAME', 'moodonapp');
}
if (!defined('TG_CLIENT_ID')) {
    define('TG_CLIENT_ID', 'test_client');
}

class WaveAValidationError extends RuntimeException {}

if (!function_exists('sendError')) {
    function sendError($message) {
        throw new WaveAValidationError((string) $message);
    }
}

class TelegramLogger {
    public static array $calls = [];
    public static function sendRequest($method, $params = []) {
        self::$calls[] = ['method' => $method, 'params' => $params];
        return json_encode(['ok' => true, 'result' => ['message_id' => 1]]);
    }
    public static function sendAnalytics(...$args) {}
    public static function log(...$args) {}
    public static function logError(...$args) {}
}

require_once __DIR__ . '/../server/lib/shared_helpers.php';
require_once __DIR__ . '/../server/lib/room_lifecycle.php';
require_once __DIR__ . '/../server/actions/social.php';
require_once __DIR__ . '/../server/actions/room.php';
require_once __DIR__ . '/../server/actions/user.php';
require_once __DIR__ . '/../server/actions/qr_auth.php';
require_once __DIR__ . '/../server/actions/stats.php';

// 1, 6, 7. api.php hardening static checks
$apiSrc = file_get_contents(__DIR__ . '/../server/api.php');
waveAssert(str_contains($apiSrc, "http_response_code(400);\n        sendError('Invalid dev index');"), 'api.php returns 400 Invalid dev index');
waveAssert(!str_contains($apiSrc, 'CREATE TABLE IF NOT EXISTS auth_sessions'), 'api.php removed runtime CREATE TABLE auth_sessions');
waveAssert(!preg_match('/log_client_error.*?TelegramLogger::logEvent/s', $apiSrc), 'log_client_error no longer calls TelegramLogger::logEvent');

// 2. action_invite_friends: max 20 IDs + JOIN friendships accepted both ways
$sqlite = new PDO('sqlite::memory:');
$sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sqlite->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$sqlite->exec("CREATE TABLE rooms (id INTEGER PRIMARY KEY, room_code TEXT, host_user_id INTEGER)");
$sqlite->exec("CREATE TABLE room_players (room_id INTEGER, user_id INTEGER)");
$sqlite->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, telegram_id INTEGER, first_name TEXT)");
$sqlite->exec("CREATE TABLE friendships (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, friend_id INTEGER, status TEXT)");

$sqlite->exec("INSERT INTO rooms VALUES (1, 'ROOM99', 1)");
$sqlite->exec("INSERT INTO room_players VALUES (1, 1)");
for ($i = 1; $i <= 30; $i++) {
    $sqlite->exec("INSERT INTO users VALUES ($i, " . (10000 + $i) . ", 'User$i')");
}
// Make users 2..12 accepted (user_id=1 -> friend_id=i), 13..24 accepted (reverse direction), 25 pending, 26..30 strangers
for ($i = 2; $i <= 12; $i++) {
    $sqlite->exec("INSERT INTO friendships (user_id, friend_id, status) VALUES (1, $i, 'accepted')");
}
for ($i = 13; $i <= 24; $i++) {
    $sqlite->exec("INSERT INTO friendships (user_id, friend_id, status) VALUES ($i, 1, 'accepted')");
}
$sqlite->exec("INSERT INTO friendships (user_id, friend_id, status) VALUES (1, 25, 'pending')");

// Inviting pending + stranger should send 0
TelegramLogger::$calls = [];
ob_start();
action_invite_friends($sqlite, ['id' => 1, 'first_name' => 'Host'], ['room_id' => 1, 'friends' => [25, 26, 27]]);
$outStrangers = json_decode(ob_get_clean(), true);
waveAssert(($outStrangers['sent_count'] ?? -1) === 0 && count(TelegramLogger::$calls) === 0, 'invite_friends rejects pending and non-friends');

// Inviting 25 accepted friends + duplicates + self should cap at 20
TelegramLogger::$calls = [];
ob_start();
action_invite_friends($sqlite, ['id' => 1, 'first_name' => 'Host'], ['room_id' => 1, 'friends' => array_merge([1, 2, 2], range(2, 24))]);
$outCap = json_decode(ob_get_clean(), true);
waveAssert(($outCap['sent_count'] ?? -1) === 20, 'invite_friends caps recipients at 20 and includes both friendship directions');
$sentChatIds = array_map(static fn($c) => $c['params']['chat_id'], TelegramLogger::$calls);
waveAssert(in_array(10002, $sentChatIds, true) && in_array(10015, $sentChatIds, true), 'invite_friends matches both user_id and friend_id directions');

// 3. action_get_state for wordclash_party hides other players' guesses during playing
$wcpState = [
    'phase' => 'playing',
    'leader_id' => '1',
    'secret_word' => 'карта',
    'candidate_words' => ['карта', 'слово'],
    'guesses' => [
        '2' => [['word' => 'домик', 'pattern' => [0, 0, 0, 0, 0]]],
        '3' => [['word' => 'карта', 'pattern' => [2, 2, 2, 2, 2]]],
    ],
    'guessed' => ['3' => true],
    'game_over' => false,
];

$makeWcpStatePdo = static function (array $state) {
    return new class($state) {
        private array $state;
        public function __construct(array $state) { $this->state = $state; }
        public function prepare($sql) {
            $stateJson = json_encode($this->state, JSON_UNESCAPED_UNICODE);
            return new class($sql, $stateJson) {
                private string $sql;
                private string $stateJson;
                private array $params = [];
                public function __construct(string $sql, string $stateJson) {
                    $this->sql = $sql;
                    $this->stateJson = $stateJson;
                }
                public function execute($params = []) { $this->params = $params; return true; }
                public function fetch() {
                    if (str_contains($this->sql, 'FROM room_players rp JOIN rooms r')) {
                        return [
                            'id' => 10,
                            'room_code' => 'WCP1',
                            'status' => 'playing',
                            'game_type' => 'wordclash_party',
                            'game_state' => $this->stateJson,
                            'is_host' => 0,
                        ];
                    }
                    return false;
                }
                public function fetchAll() {
                    if (str_contains($this->sql, 'FROM room_players rp')) {
                        return [
                            ['id' => 1, 'first_name' => 'L', 'is_host' => 1, 'score' => 0, 'is_bot' => 0],
                            ['id' => 2, 'first_name' => 'P2', 'is_host' => 0, 'score' => 0, 'is_bot' => 0],
                            ['id' => 3, 'first_name' => 'P3', 'is_host' => 0, 'score' => 0, 'is_bot' => 0],
                        ];
                    }
                    return [];
                }
            };
        }
    };
};

if (!function_exists('getRoom')) {
    function getRoom($userId) {
        global $pdo;
        $stmt = $pdo->prepare("SELECT r.*, rp.is_host FROM room_players rp JOIN rooms r ON r.id = rp.room_id WHERE rp.user_id = ? ORDER BY rp.id DESC LIMIT 1");
        $stmt->execute([$userId]);
        return $stmt->fetch();
    }
}

$pdo = $makeWcpStatePdo($wcpState);
ob_start();
action_get_state($pdo, ['id' => 2, 'first_name' => 'P2'], []);
$p2Resp = json_decode(ob_get_clean(), true);
$p2GameState = json_decode($p2Resp['room']['game_state'], true);
waveAssert(!isset($p2GameState['secret_word']), 'wordclash_party hides secret_word in playing');
waveAssert(array_map('strval', array_keys($p2GameState['guesses'])) === ['2'], 'wordclash_party non-leader sees only own guesses in playing');

ob_start();
action_get_state($pdo, ['id' => 1, 'first_name' => 'L'], []);
$leaderResp = json_decode(ob_get_clean(), true);
$leaderGameState = json_decode($leaderResp['room']['game_state'], true);
waveAssert(isset($leaderGameState['guesses']['2']) && isset($leaderGameState['guesses']['3']), 'wordclash_party leader sees all guesses in playing');

// 8. Avatar image re-encode & avatar_config validation
$img = imagecreatetruecolor(600, 400);
$c = imagecolorallocate($img, 40, 120, 220);
imagefilledrectangle($img, 0, 0, 599, 399, $c);
ob_start();
imagepng($img);
$pngData = ob_get_clean();

$reenc = avatar_reencode_image_bytes($pngData);
waveAssert($reenc['ok'] === true && str_starts_with($reenc['data_url'], 'data:image/'), 'Valid large PNG is re-encoded');
waveAssert(strlen($reenc['data_url']) <= AVATAR_MAX_DATA_URL_BYTES, 'Re-encoded data URI is within 120 KB');
$decodedOut = base64_decode(substr($reenc['data_url'], strpos($reenc['data_url'], ',') + 1), true);
$outInfo = getimagesizefromstring($decodedOut);
waveAssert($outInfo[0] <= 256 && $outInfo[1] <= 256, 'Re-encoded avatar resized to <= 256x256');

waveAssert(avatar_reencode_image_bytes('not an image')['ok'] === false, 'Non-image payload rejected');
waveAssert(avatar_reencode_image_bytes(str_repeat('A', AVATAR_MAX_UPLOAD_BYTES + 1))['ok'] === false, '>2MB avatar rejected');

waveAssert(avatar_validate_config(json_encode(['type' => 'emoji', 'value' => '😎', 'bg' => 'linear-gradient(135deg, #FF9A9E 0%, #FECFEF 100%)']))['ok'] === true, 'Valid emoji + gradient accepted');
waveAssert(avatar_validate_config('{invalid json')['ok'] === false, 'Invalid avatar_config JSON rejected');
waveAssert(avatar_validate_config(json_encode(['type' => 'image', 'src' => 'https://evil.example/a.png']))['ok'] === false, 'External http(s) avatar URL rejected');
waveAssert(avatar_validate_config(json_encode(['type' => 'emoji', 'value' => str_repeat('a', 3000)]))['ok'] === false, 'Oversized avatar_config rejected');
waveAssert(avatar_validate_config(json_encode(['type' => 'emoji', 'value' => '😎', 'bg' => 'url(https://evil.example/x)']))['ok'] === false, 'CSS url() in avatar bg rejected');

// 11. QR auth SHA-256 + bcrypt fallback
$secret = bin2hex(random_bytes(16));
$shaHash = qrHashSecret($secret);
waveAssert(strlen($shaHash) === 64 && qrVerifySecret($secret, $shaHash), 'QR secret verifies with sha256');
waveAssert(!qrVerifySecret('wrong', $shaHash), 'QR secret rejects mismatch');
$legacyBcrypt = password_hash($secret, PASSWORD_BCRYPT);
waveAssert(qrVerifySecret($secret, $legacyBcrypt), 'QR secret supports legacy $2y$ fallback');

// 12. action_get_history ignores spoofed user_id and clamps limit to 1..100
$historyPdo = new class {
    public array $queries = [];
    public function prepare($sql) {
        $owner = $this;
        return new class($owner, $sql) {
            private $owner;
            private string $sql;
            public function __construct($owner, string $sql) { $this->owner = $owner; $this->sql = $sql; }
            public function execute($params = []) {
                $this->owner->queries[] = ['sql' => $this->sql, 'params' => $params];
                return true;
            }
            public function fetch() { return false; }
            public function fetchColumn() { return 0; }
            public function fetchAll() { return []; }
        };
    }
};

foreach ([['limit' => -5, 'expected' => 'LIMIT 1'], ['limit' => 0, 'expected' => 'LIMIT 1'], ['limit' => 500, 'expected' => 'LIMIT 100']] as $case) {
    $historyPdo->queries = [];
    ob_start();
    action_get_history($historyPdo, ['id' => 77], ['user_id' => 999, 'limit' => $case['limit']]);
    $resp = json_decode(ob_get_clean(), true);
    waveAssert(($resp['status'] ?? '') === 'ok', 'get_history succeeds');
    $selectQuery = end($historyPdo->queries);
    waveAssert($selectQuery['params'] === [77], 'get_history ignores spoofed user_id and queries authenticated user');
    waveAssert(str_contains($selectQuery['sql'], $case['expected']), 'get_history clamps limit: ' . $case['expected']);
}

// Run isolated sub-suites
foreach (['auth', 'bunker', 'wordclash_party', 'wordclash'] as $suite) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg('--sub=' . $suite);
    $output = [];
    $code = 0;
    exec($cmd . ' 2>&1', $output, $code);
    waveAssert($code === 0, "Sub-suite $suite failed: " . implode("\n", $output));
}

echo "PASS security_wave_a: dev_login, invite_friends, wcp projection & report_word, bunker private history, wordclash intermission, session TTL, avatar validation, qr sha256, get_history\n";
