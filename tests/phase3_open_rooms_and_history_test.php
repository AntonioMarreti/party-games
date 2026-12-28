<?php
declare(strict_types=1);

// Phase 3 unit test:
// 1. ensurePhase2Schema idempotency & stamp file (0 SQL queries on second run)
// 2. action_get_public_rooms enrichment (players_preview, friend_names, has_friend priority, never leaks private rooms)
// 3. action_quick_play (joins best open non-password room; creates new public room when none available)

define('BOT_TOKEN', 'phase3_unit_test_bot_token_123456789');
define('IP_SALT', 'phase3_unit_test_ip_salt');
define('PUBLIC_BOT_USERNAME', 'moodonapp');

if (!class_exists('TelegramLogger')) {
    class TelegramLogger
    {
        public static function logEvent($channel, $message, $payload = []): void {}
        public static function logError($channel, $error = [], $context = []): void {}
        public static function log($message, $context = []): void {}
        public static function sendAnalytics($event, $details = ''): void {}
    }
}

if (!function_exists('sendError')) {
    function sendError($message): void
    {
        throw new RuntimeException((string) $message);
    }
}

require_once __DIR__ . '/../server/lib/shared_helpers.php';
require_once __DIR__ . '/../server/lib/room_lifecycle.php';
require_once __DIR__ . '/../server/lib/schema_ensure.php';
require_once __DIR__ . '/../server/actions/room.php';

function assertP3(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
}

class Phase3MockStmt
{
    private Phase3MockPdo $pdo;
    private string $sql;
    private array $rows = [];

    public function __construct(Phase3MockPdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = trim(preg_replace('/\s+/', ' ', $sql));
    }

    public function execute(array $params = []): bool
    {
        $this->rows = $this->pdo->run($this->sql, $params);
        return true;
    }

    public function fetch($mode = null)
    {
        return $this->rows[0] ?? false;
    }

    public function fetchAll($mode = null): array
    {
        return $this->rows;
    }

    public function fetchColumn(int $col = 0)
    {
        $row = $this->rows[0] ?? null;
        if (!is_array($row)) {
            return $row;
        }
        $vals = array_values($row);
        return $vals[$col] ?? false;
    }

    public function rowCount(): int
    {
        return count($this->rows);
    }
}

class Phase3MockPdo
{
    public bool $hasIsReadyCol = false;
    public bool $hasInviteTable = false;
    public int $queryCount = 0;
    public int $execCount = 0;
    public bool $inTx = false;

    public array $users = [];
    public array $friendships = [];
    public array $rooms = [];
    public array $roomPlayers = [];
    public array $publicRooms = [];
    private int $nextRoomId = 500;
    private int $nextRpId = 1000;
    private int $lastId = 0;

    public function beginTransaction(): void { $this->inTx = true; }
    public function commit(): void { $this->inTx = false; }
    public function rollBack(): void { $this->inTx = false; }
    public function inTransaction(): bool { return $this->inTx; }
    public function lastInsertId(): string { return (string) $this->lastId; }

    public function exec(string $sql): int
    {
        $this->execCount++;
        $clean = trim(preg_replace('/\s+/', ' ', $sql));
        if (str_contains($clean, 'ALTER TABLE room_players ADD COLUMN is_ready')) {
            $this->hasIsReadyCol = true;
        }
        if (str_contains($clean, 'CREATE TABLE IF NOT EXISTS room_invite_messages')) {
            $this->hasInviteTable = true;
        }
        return 0;
    }

    public function prepare(string $sql): Phase3MockStmt
    {
        return new Phase3MockStmt($this, $sql);
    }

    public function query(string $sql): Phase3MockStmt
    {
        $stmt = new Phase3MockStmt($this, $sql);
        $stmt->execute([]);
        return $stmt;
    }

    public function run(string $sql, array $params): array
    {
        $this->queryCount++;

        if (str_contains($sql, "SHOW COLUMNS FROM room_players LIKE 'is_ready'")) {
            return $this->hasIsReadyCol ? [['Field' => 'is_ready']] : [];
        }

        if (str_contains($sql, 'FROM public_rooms pr JOIN rooms r ON r.id = pr.room_id')) {
            $rows = [];
            foreach ($this->publicRooms as $pr) {
                $r = $this->rooms[(int) $pr['room_id']] ?? null;
                if (!$r || ($r['status'] ?? '') !== 'waiting') continue;
                if (($pr['visibility'] ?? '') !== 'public') continue;
                $host = $this->users[(int) $r['host_user_id']] ?? null;
                if (!$host || !empty($host['is_bot'])) continue;
                $playersInRoom = array_values(array_filter($this->roomPlayers, fn($rp) => (int) $rp['room_id'] === (int) $r['id']));
                $rows[] = [
                    'id' => (int) $pr['id'],
                    'room_id' => (int) $r['id'],
                    'title' => $pr['title'],
                    'description' => $pr['description'] ?? '',
                    'visibility' => $pr['visibility'],
                    'game_type' => $r['game_type'],
                    'room_code' => $r['room_code'],
                    'has_password' => empty($r['password']) ? 0 : 1,
                    'players_count' => count($playersInRoom),
                    'host_avatar' => $host['photo_url'] ?? '',
                    'host_name' => $host['first_name'] ?? 'Host',
                    'host_last_active' => $r['created_at'] ?? '2026-12-28 14:00:00',
                ];
            }
            return $rows;
        }

        if (str_contains($sql, 'FROM friendships WHERE status = \'accepted\'')) {
            $uid = (int) $params[0];
            $out = [];
            foreach ($this->friendships as $f) {
                if (($f['status'] ?? '') !== 'accepted') continue;
                if ((int) $f['user_id'] === $uid) {
                    $out[] = ['friend_uid' => (int) $f['friend_id']];
                } elseif ((int) $f['friend_id'] === $uid) {
                    $out[] = ['friend_uid' => (int) $f['user_id']];
                }
            }
            return $out;
        }

        if (str_contains($sql, 'SELECT rp.room_id, u.id, u.first_name, u.custom_name')) {
            $rids = array_map('intval', $params);
            $out = [];
            foreach ($this->roomPlayers as $rp) {
                if (!in_array((int) $rp['room_id'], $rids, true)) continue;
                $u = $this->users[(int) $rp['user_id']] ?? ['id' => $rp['user_id'], 'first_name' => 'Player'];
                $out[] = [
                    'room_id' => (int) $rp['room_id'],
                    'id' => (int) $u['id'],
                    'first_name' => $u['first_name'] ?? '',
                    'custom_name' => $u['custom_name'] ?? '',
                    'photo_url' => $u['photo_url'] ?? '',
                    'custom_avatar' => $u['custom_avatar'] ?? '',
                    'is_host' => (int) ($rp['is_host'] ?? 0),
                    'is_bot' => (int) ($rp['is_bot'] ?? 0),
                ];
            }
            return $out;
        }

        if (str_starts_with($sql, 'SELECT id FROM users WHERE id = ? FOR UPDATE')) {
            return [['id' => (int) $params[0]]];
        }

        if (str_starts_with($sql, 'SELECT * FROM rooms WHERE room_code = ? FOR UPDATE')) {
            $code = strtoupper((string) $params[0]);
            foreach ($this->rooms as $r) {
                if (strtoupper((string) $r['room_code']) === $code) {
                    return [$r];
                }
            }
            return [];
        }

        if (str_contains($sql, 'SELECT room_id FROM room_players WHERE user_id = ? ORDER BY id DESC LIMIT 1')) {
            $uid = (int) $params[0];
            $matches = array_values(array_filter($this->roomPlayers, fn($rp) => (int) $rp['user_id'] === $uid));
            if (!$matches) return [];
            $last = end($matches);
            return [[(int) $last['room_id']]];
        }

        if (str_contains($sql, 'SELECT rp.room_id, rp.is_host FROM room_players rp WHERE rp.user_id = ?')) {
            $uid = (int) $params[0];
            return array_values(array_filter($this->roomPlayers, fn($rp) => (int) $rp['user_id'] === $uid));
        }

        if (str_contains($sql, 'COUNT(*) AS total_players')) {
            $rid = (int) $params[0];
            $inRoom = array_values(array_filter($this->roomPlayers, fn($rp) => (int) $rp['room_id'] === $rid));
            $humans = count(array_filter($inRoom, fn($rp) => empty($rp['is_bot'])));
            return [[
                'total_players' => count($inRoom),
                'human_players' => $humans,
                'active_humans' => $humans,
            ]];
        }

        if (str_starts_with($sql, 'SELECT 1 FROM rooms WHERE room_code = ?')) {
            $code = (string) $params[0];
            foreach ($this->rooms as $r) {
                if ($r['room_code'] === $code) return [[1]];
            }
            return [];
        }

        if (str_starts_with($sql, 'INSERT INTO rooms (room_code, host_user_id, password, ip_hash, game_type)')) {
            $rid = $this->nextRoomId++;
            $this->lastId = $rid;
            $this->rooms[$rid] = [
                'id' => $rid,
                'room_code' => $params[0],
                'host_user_id' => (int) $params[1],
                'password' => $params[2],
                'ip_hash' => $params[3],
                'game_type' => $params[4],
                'status' => 'waiting',
                'created_at' => '2026-12-28 14:30:00',
            ];
            return [];
        }

        if (str_starts_with($sql, 'INSERT INTO room_players (room_id, user_id, is_host)')) {
            $this->roomPlayers[] = [
                'id' => $this->nextRpId++,
                'room_id' => (int) $params[0],
                'user_id' => (int) $params[1],
                'is_host' => 1,
                'is_bot' => 0,
            ];
            return [];
        }

        if (str_starts_with($sql, 'INSERT INTO room_players (room_id, user_id)')) {
            $this->roomPlayers[] = [
                'id' => $this->nextRpId++,
                'room_id' => (int) $params[0],
                'user_id' => (int) $params[1],
                'is_host' => 0,
                'is_bot' => 0,
            ];
            return [];
        }

        if (str_starts_with($sql, 'INSERT INTO public_rooms (room_id, title, description, visibility)')) {
            $rid = (int) $params[0];
            $this->publicRooms[$rid] = [
                'id' => $rid,
                'room_id' => $rid,
                'title' => $params[1],
                'description' => '',
                'visibility' => 'public',
            ];
            return [];
        }

        if (str_starts_with($sql, 'DELETE FROM room_players WHERE room_id = ? AND user_id = ?')) {
            $rid = (int) $params[0];
            $uid = (int) $params[1];
            $this->roomPlayers = array_values(array_filter(
                $this->roomPlayers,
                fn($rp) => !((int) $rp['room_id'] === $rid && (int) $rp['user_id'] === $uid)
            ));
            return [];
        }

        return [];
    }
}

// === TEST 1: ensurePhase2Schema idempotency & stamp file ===
$tmpDir = sys_get_temp_dir() . '/moodon_p3_test_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0775, true);
$pdo = new Phase3MockPdo();

$dbKey = 'phase3_test_db_' . bin2hex(random_bytes(4));
$stampPath = getPhase2SchemaStampPath($tmpDir, $dbKey);
assertP3(!is_file($stampPath), 'Stamp should not exist before first run');

$ok1 = ensurePhase2Schema($pdo, $tmpDir, $dbKey);
assertP3($ok1 === true, 'First ensurePhase2Schema should return true');
assertP3($pdo->hasIsReadyCol === true, 'First run should add is_ready column');
assertP3($pdo->hasInviteTable === true, 'First run should create room_invite_messages table');
assertP3(is_file($stampPath), 'Stamp file should be created');

$qBefore = $pdo->queryCount;
$eBefore = $pdo->execCount;
$ok2 = ensurePhase2Schema($pdo, $tmpDir, $dbKey);
assertP3($ok2 === true, 'Second ensurePhase2Schema should return true');
assertP3($pdo->queryCount === $qBefore && $pdo->execCount === $eBefore, 'Second ensurePhase2Schema must execute 0 SQL queries');
@unlink($stampPath);
@rmdir($tmpDir);

// === TEST 2: action_get_public_rooms enrichment, friend priority, and private room isolation ===
$pdo2 = new Phase3MockPdo();
$pdo2->users = [
    1 => ['id' => 1, 'first_name' => 'Антон', 'custom_name' => 'Антон', 'is_bot' => 0],
    2 => ['id' => 2, 'first_name' => 'Лена', 'custom_name' => 'Лена', 'is_bot' => 0],
    3 => ['id' => 3, 'first_name' => 'Макс', 'custom_name' => 'Макс', 'is_bot' => 0],
    4 => ['id' => 4, 'first_name' => 'Оля', 'custom_name' => 'Оля', 'is_bot' => 0],
    5 => ['id' => 5, 'first_name' => 'Дима', 'custom_name' => 'Дима', 'is_bot' => 0],
];
// User 1 is friends with User 3 (Макс)
$pdo2->friendships = [
    ['user_id' => 1, 'friend_id' => 3, 'status' => 'accepted'],
];
$pdo2->rooms = [
    10 => ['id' => 10, 'room_code' => 'AAAAAA', 'host_user_id' => 2, 'password' => null, 'game_type' => 'bunker', 'status' => 'waiting', 'created_at' => '2026-12-28 14:10:00'],
    11 => ['id' => 11, 'room_code' => 'BBBBBB', 'host_user_id' => 3, 'password' => null, 'game_type' => 'partybattle', 'status' => 'waiting', 'created_at' => '2026-12-28 14:05:00'],
    12 => ['id' => 12, 'room_code' => 'CCCCCC', 'host_user_id' => 4, 'password' => null, 'game_type' => 'spyfall', 'status' => 'waiting', 'created_at' => '2026-12-28 14:12:00'],
    13 => ['id' => 13, 'room_code' => 'DDDDDD', 'host_user_id' => 5, 'password' => password_hash('secret', PASSWORD_DEFAULT), 'game_type' => 'durak', 'status' => 'waiting', 'created_at' => '2026-12-28 14:15:00'],
];
$pdo2->publicRooms = [
    10 => ['id' => 1, 'room_id' => 10, 'title' => 'Открытый Бункер', 'visibility' => 'public'],
    11 => ['id' => 2, 'room_id' => 11, 'title' => 'Стол с другом', 'visibility' => 'public'],
    12 => ['id' => 3, 'room_id' => 12, 'title' => 'Секретный стол', 'visibility' => 'private'],
    13 => ['id' => 4, 'room_id' => 13, 'title' => 'Дурак с паролем', 'visibility' => 'public'],
];
$pdo2->roomPlayers = [
    ['id' => 1, 'room_id' => 10, 'user_id' => 2, 'is_host' => 1, 'is_bot' => 0],
    ['id' => 2, 'room_id' => 10, 'user_id' => 4, 'is_host' => 0, 'is_bot' => 0],
    ['id' => 3, 'room_id' => 10, 'user_id' => 5, 'is_host' => 0, 'is_bot' => 0],
    ['id' => 4, 'room_id' => 11, 'user_id' => 3, 'is_host' => 1, 'is_bot' => 0],
    ['id' => 5, 'room_id' => 12, 'user_id' => 4, 'is_host' => 1, 'is_bot' => 0],
    ['id' => 6, 'room_id' => 13, 'user_id' => 5, 'is_host' => 1, 'is_bot' => 0],
];

ob_start();
action_get_public_rooms($pdo2, $pdo2->users[1], []);
$pubResp = json_decode((string) ob_get_clean(), true);

assertP3(($pubResp['status'] ?? '') === 'ok', 'get_public_rooms must succeed');
assertP3(count($pubResp['rooms']) === 3, 'Private room must NOT be returned (expected 3 public rooms)');
foreach ($pubResp['rooms'] as $r) {
    assertP3($r['room_code'] !== 'CCCCCC', 'Private room CCCCCC leaked into public rooms');
}
assertP3($pubResp['rooms'][0]['room_code'] === 'BBBBBB', 'Room with friend must be sorted first');
assertP3($pubResp['rooms'][0]['has_friend'] === true, 'has_friend must be true for room with friend');
assertP3($pubResp['rooms'][0]['friend_names'] === ['Макс'], 'friend_names must list Макс');
assertP3(count($pubResp['rooms'][1]['players_preview']) === 3, 'Room AAAAAA must return 3 players in players_preview');
assertP3($pubResp['rooms'][2]['has_password'] === true, 'Room DDDDDD must expose has_password = true');

// === TEST 3: action_quick_play joins best open non-password room ===
ob_start();
action_quick_play($pdo2, $pdo2->users[1], []);
$qpJoin = json_decode((string) ob_get_clean(), true);
assertP3(($qpJoin['status'] ?? '') === 'ok', 'quick_play join must succeed');
assertP3(($qpJoin['mode'] ?? '') === 'joined', 'quick_play must join existing open room');
assertP3(($qpJoin['room_code'] ?? '') === 'BBBBBB', 'quick_play must prioritize room with friend');

// === TEST 4: action_quick_play creates new public room when only passworded/no rooms exist ===
$pdo3 = new Phase3MockPdo();
$pdo3->users = [
    1 => ['id' => 1, 'first_name' => 'Антон', 'custom_name' => 'Антон', 'is_bot' => 0],
    5 => ['id' => 5, 'first_name' => 'Дима', 'custom_name' => 'Дима', 'is_bot' => 0],
];
$pdo3->rooms = [
    13 => ['id' => 13, 'room_code' => 'DDDDDD', 'host_user_id' => 5, 'password' => password_hash('secret', PASSWORD_DEFAULT), 'game_type' => 'durak', 'status' => 'waiting', 'created_at' => '2026-12-28 14:15:00'],
];
$pdo3->publicRooms = [
    13 => ['id' => 4, 'room_id' => 13, 'title' => 'Дурак с паролем', 'visibility' => 'public'],
];
$pdo3->roomPlayers = [
    ['id' => 6, 'room_id' => 13, 'user_id' => 5, 'is_host' => 1, 'is_bot' => 0],
];

ob_start();
action_quick_play($pdo3, $pdo3->users[1], ['game_type' => 'partybattle']);
$qpCreate = json_decode((string) ob_get_clean(), true);
assertP3(($qpCreate['status'] ?? '') === 'ok', 'quick_play create must succeed');
assertP3(($qpCreate['mode'] ?? '') === 'created_public', 'quick_play must create new public room when no open non-password room exists');
assertP3(($qpCreate['game_type'] ?? '') === 'partybattle', 'created public room must use requested game_type');
assertP3(!empty($qpCreate['invite_token']), 'created public room must return invite_token');
$createdRid = (int) $qpCreate['room_id'];
assertP3(isset($pdo3->publicRooms[$createdRid]) && $pdo3->publicRooms[$createdRid]['visibility'] === 'public', 'created room must be registered as public');

echo "PASS: phase3_open_rooms_and_history_test\n";
