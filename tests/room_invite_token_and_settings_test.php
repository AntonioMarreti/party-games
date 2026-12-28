<?php
declare(strict_types=1);

// Isolated unit & lifecycle regression test for Phase 1:
// - buildRoomInviteToken / verifyRoomInviteToken
// - performRoomJoin & action_join_room password bypass via valid invite_token
// - password change invalidates old invite_token (-> password_required) and issues valid new token
// - action_update_room_settings keeps private room custom_title out of action_get_public_rooms

define('BOT_TOKEN', 'phase1_unit_test_bot_token_secret_987654321');
define('IP_SALT', 'phase1_unit_test_ip_salt_abcdef');

if (!class_exists('TelegramLogger')) {
    class TelegramLogger
    {
        public static function logEvent($channel, $message, $payload = []): void {}
        public static function logError($channel, $error = [], $context = []): void {}
        public static function log($message, $context = []): void {}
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
require_once __DIR__ . '/../server/actions/room.php';

function assertPhase1(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
}

class Phase1MockStmt
{
    private Phase1MockPdo $pdo;
    private string $sql;
    private array $rows = [];

    public function __construct(Phase1MockPdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = trim(preg_replace('/\s+/', ' ', $sql));
    }

    public function execute(array $params = []): bool
    {
        $this->rows = $this->pdo->run($this->sql, $params);
        return true;
    }

    public function fetch()
    {
        return $this->rows[0] ?? false;
    }

    public function fetchAll(): array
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
}

class Phase1MockPdo
{
    public array $users = [];
    public array $rooms = [];
    public array $roomPlayers = [];
    public array $publicRooms = [];
    public bool $inTx = false;
    private int $nextRpId = 10;

    public function __construct(array $users, array $rooms, array $roomPlayers, array $publicRooms = [])
    {
        $this->users = $users;
        $this->rooms = $rooms;
        $this->roomPlayers = $roomPlayers;
        $this->publicRooms = $publicRooms;
    }

    public function beginTransaction(): void { $this->inTx = true; }
    public function commit(): void { $this->inTx = false; }
    public function rollBack(): void { $this->inTx = false; }
    public function inTransaction(): bool { return $this->inTx; }

    public function prepare(string $sql): Phase1MockStmt
    {
        return new Phase1MockStmt($this, $sql);
    }

    public function query(string $sql): Phase1MockStmt
    {
        $stmt = new Phase1MockStmt($this, $sql);
        $stmt->execute([]);
        return $stmt;
    }

    public function run(string $sql, array $params): array
    {
        if (str_contains($sql, 'SELECT id FROM users WHERE id = ? FOR UPDATE')) {
            $uid = (int) $params[0];
            return isset($this->users[$uid]) ? [['id' => $uid]] : [];
        }

        if (str_contains($sql, 'SELECT * FROM rooms WHERE room_code = ? FOR UPDATE')) {
            $code = strtoupper((string) $params[0]);
            foreach ($this->rooms as $r) {
                if (strtoupper((string) $r['room_code']) === $code) {
                    return [$r];
                }
            }
            return [];
        }

        if (str_contains($sql, 'SELECT r.*, rp.is_host FROM room_players rp JOIN rooms r ON r.id = rp.room_id WHERE rp.user_id = ?')) {
            $uid = (int) $params[0];
            $matches = array_values(array_filter($this->roomPlayers, static fn($rp) => (int) $rp['user_id'] === $uid));
            if (!$matches) {
                return [];
            }
            usort($matches, static fn($a, $b) => ($b['id'] ?? 0) <=> ($a['id'] ?? 0));
            $top = $matches[0];
            $room = $this->rooms[(int) $top['room_id']] ?? null;
            if (!$room) {
                return [];
            }
            $room['is_host'] = (int) $top['is_host'];
            return [$room];
        }

        if (str_contains($sql, 'SELECT room_id FROM room_players WHERE user_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE')) {
            $uid = (int) $params[0];
            $matches = array_values(array_filter($this->roomPlayers, static fn($rp) => (int) $rp['user_id'] === $uid));
            if (!$matches) {
                return [];
            }
            usort($matches, static fn($a, $b) => ($b['id'] ?? 0) <=> ($a['id'] ?? 0));
            return [['room_id' => $matches[0]['room_id']]];
        }

        if (str_contains($sql, 'SELECT rp.room_id, rp.is_host FROM room_players rp WHERE rp.user_id = ?')) {
            $uid = (int) $params[0];
            $matches = array_values(array_filter($this->roomPlayers, static fn($rp) => (int) $rp['user_id'] === $uid));
            return array_map(static fn($rp) => ['room_id' => $rp['room_id'], 'is_host' => $rp['is_host']], $matches);
        }

        if (str_contains($sql, 'COUNT(*) AS total_players')) {
            $rid = (int) $params[0];
            $members = array_filter($this->roomPlayers, static fn($rp) => (int) $rp['room_id'] === $rid);
            $total = count($members);
            $humans = count(array_filter($members, static fn($rp) => (int) ($rp['is_bot'] ?? 0) === 0));
            return [['total_players' => $total, 'human_players' => $humans, 'active_humans' => $humans]];
        }

        if (str_starts_with($sql, 'INSERT INTO room_players (room_id, user_id) VALUES (?, ?)')) {
            $this->roomPlayers[] = [
                'id' => $this->nextRpId++,
                'room_id' => (int) $params[0],
                'user_id' => (int) $params[1],
                'is_host' => 0,
                'is_bot' => 0,
            ];
            return [];
        }

        if (str_starts_with($sql, 'UPDATE rooms SET password = ?, game_type = ? WHERE id = ?')) {
            $rid = (int) $params[2];
            $this->rooms[$rid]['password'] = $params[0];
            $this->rooms[$rid]['game_type'] = $params[1];
            return [];
        }

        if (str_starts_with($sql, 'UPDATE rooms SET password = ? WHERE id = ?')) {
            $rid = (int) $params[1];
            $this->rooms[$rid]['password'] = $params[0];
            return [];
        }

        if (str_starts_with($sql, 'UPDATE rooms SET game_type = ? WHERE id = ?')) {
            $rid = (int) $params[1];
            $this->rooms[$rid]['game_type'] = $params[0];
            return [];
        }

        if (str_contains($sql, 'SELECT title, description, visibility FROM public_rooms WHERE room_id = ?')) {
            $rid = (int) $params[0];
            return isset($this->publicRooms[$rid]) ? [$this->publicRooms[$rid]] : [];
        }

        if (str_contains($sql, 'INSERT INTO public_rooms (room_id, title, description, visibility)')) {
            $rid = (int) $params[0];
            $visibility = 'public';
            if (str_contains($sql, "'private'")) {
                $visibility = 'private';
            } elseif (str_contains($sql, "'friends_only'")) {
                $visibility = 'friends_only';
            }
            $this->publicRooms[$rid] = [
                'id' => $rid,
                'room_id' => $rid,
                'title' => (string) $params[1],
                'description' => (string) $params[2],
                'visibility' => $visibility,
            ];
            return [];
        }

        if (str_starts_with($sql, 'DELETE FROM public_rooms WHERE room_id = ?')) {
            unset($this->publicRooms[(int) $params[0]]);
            return [];
        }

        if (str_contains($sql, 'FROM public_rooms pr') && str_contains($sql, "AND pr.visibility = 'public'")) {
            $rows = [];
            foreach ($this->publicRooms as $rid => $pr) {
                $room = $this->rooms[$rid] ?? null;
                if (!$room || ($room['status'] ?? '') !== 'waiting') {
                    continue;
                }
                if (($pr['visibility'] ?? '') !== 'public') {
                    continue;
                }
                $host = $this->users[(int) $room['host_user_id']] ?? ['first_name' => 'Host', 'photo_url' => null];
                $rows[] = [
                    'id' => $pr['id'],
                    'room_id' => $rid,
                    'title' => $pr['title'],
                    'description' => $pr['description'],
                    'visibility' => $pr['visibility'],
                    'game_type' => $room['game_type'],
                    'room_code' => $room['room_code'],
                    'has_password' => empty($room['password']) ? 0 : 1,
                    'players_count' => count(array_filter($this->roomPlayers, static fn($rp) => (int) $rp['room_id'] === $rid)),
                    'host_avatar' => $host['photo_url'] ?? null,
                    'host_name' => $host['first_name'] ?? 'Host',
                    'host_last_active' => date('Y-m-d H:i:s'),
                ];
            }
            return $rows;
        }

        throw new LogicException('Unexpected mock SQL: ' . $sql);
    }
}

function captureJson(callable $fn): array
{
    ob_start();
    try {
        $fn();
        $out = ob_get_contents();
        return json_decode((string) $out, true, 512, JSON_THROW_ON_ERROR);
    } finally {
        ob_end_clean();
    }
}

// === 1. Token build & verify ===
$pass1Hash = password_hash('secret123', PASSWORD_DEFAULT);
$room = [
    'id' => 42,
    'room_code' => 'M4K9T2',
    'host_user_id' => 1,
    'status' => 'waiting',
    'game_type' => 'bunker',
    'password' => $pass1Hash,
];

$token1 = buildRoomInviteToken($room);
assertPhase1(preg_match('/^inv_M4K9T2_[a-f0-9]{16}$/', $token1) === 1, 'Token matches inv_<CODE>_<sig16>');
assertPhase1(verifyRoomInviteToken($room, $token1) === true, 'Valid token verifies');
assertPhase1(verifyRoomInviteToken($room, 'inv_M4K9T2_0000000000000000') === false, 'Tampered signature rejected');
assertPhase1(verifyRoomInviteToken($room, 'inv_OTHER1_' . substr($token1, -16)) === false, 'Wrong room code rejected');
assertPhase1(verifyRoomInviteToken($room, 'M4K9T2') === false, 'Bare room code is not an invite token');

// === 2. performRoomJoin with valid invite_token bypasses password ===
$users = [
    1 => ['id' => 1, 'first_name' => 'Host', 'is_bot' => 0],
    2 => ['id' => 2, 'first_name' => 'GuestA', 'is_bot' => 0],
    3 => ['id' => 3, 'first_name' => 'GuestB', 'is_bot' => 0],
];
$pdo = new Phase1MockPdo(
    $users,
    [42 => $room],
    [['id' => 1, 'room_id' => 42, 'user_id' => 1, 'is_host' => 1, 'is_bot' => 0]]
);

$joinRes = performRoomJoin($pdo, $users[2], 'M4K9T2', '', $token1);
assertPhase1($joinRes['status'] === 'ok' && $joinRes['lifecycle_action'] === 'joined', 'Valid invite_token enters password-protected room without password');

// === 3. Host changes password -> old invite_token rejected (password_required), new invite_token works ===
$updateRes = captureJson(static function () use ($pdo, $users) {
    action_update_room_settings($pdo, $users[1], [
        'title' => 'Секретный вечер',
        'password' => 'newpass999',
        'is_public' => '0',
    ]);
});
assertPhase1($updateRes['status'] === 'ok', 'update_room_settings succeeds for host');
assertPhase1($updateRes['has_password'] === true, 'has_password reflects new password');
assertPhase1($updateRes['is_public'] === false, 'is_public is false');
assertPhase1($updateRes['custom_title'] === 'Секретный вечер', 'custom_title returned');
$token2 = (string) ($updateRes['invite_token'] ?? '');
assertPhase1(preg_match('/^inv_M4K9T2_[a-f0-9]{16}$/', $token2) === 1, 'New invite_token issued');
assertPhase1($token2 !== $token1, 'Password change rotates invite_token');

// Old token via action_join_room must return password_required: true
$oldJoinJson = captureJson(static function () use ($pdo, $users, $token1) {
    action_join_room($pdo, $users[3], [
        'room_code' => 'M4K9T2',
        'password' => '',
        'invite_token' => $token1,
    ]);
});
assertPhase1(($oldJoinJson['status'] ?? '') === 'error', 'Old token fails after password change');
assertPhase1(($oldJoinJson['password_required'] ?? false) === true, 'Old token returns password_required=true');

// New token via performRoomJoin succeeds without password
$newJoinRes = performRoomJoin($pdo, $users[3], 'M4K9T2', '', $token2);
assertPhase1($newJoinRes['status'] === 'ok' && $newJoinRes['lifecycle_action'] === 'joined', 'New invite_token works without password');

// === 4. Private room with custom_title NEVER leaks into get_public_rooms ===
$publicListPrivate = captureJson(static function () use ($pdo, $users) {
    action_get_public_rooms($pdo, $users[2], []);
});
assertPhase1($publicListPrivate['status'] === 'ok', 'get_public_rooms ok');
assertPhase1(count($publicListPrivate['rooms']) === 0, 'Private room with custom_title must NOT appear in get_public_rooms');

// Turning is_public=1 makes it appear, turning is_public=0 hides it again
$makePublicRes = captureJson(static function () use ($pdo, $users) {
    action_update_room_settings($pdo, $users[1], [
        'title' => 'Вечерний Бункер',
        'is_public' => '1',
    ]);
});
assertPhase1($makePublicRes['is_public'] === true, 'Room became public');
$publicListOpen = captureJson(static function () use ($pdo, $users) {
    action_get_public_rooms($pdo, $users[2], []);
});
assertPhase1(count($publicListOpen['rooms']) === 1 && $publicListOpen['rooms'][0]['title'] === 'Вечерний Бункер', 'Public room appears in get_public_rooms');

$makePrivateAgain = captureJson(static function () use ($pdo, $users) {
    action_update_room_settings($pdo, $users[1], [
        'title' => 'Вечерний Бункер',
        'is_public' => '0',
    ]);
});
assertPhase1($makePrivateAgain['is_public'] === false, 'Room became private again');
$publicListAfter = captureJson(static function () use ($pdo, $users) {
    action_get_public_rooms($pdo, $users[2], []);
});
assertPhase1(count($publicListAfter['rooms']) === 0, 'Room hidden from get_public_rooms after disabling is_public');

echo "PASS phase1 invite tokens, password rotation, and private room visibility isolation\n";
