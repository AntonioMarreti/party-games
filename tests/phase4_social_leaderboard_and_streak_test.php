<?php
declare(strict_types=1);

// Phase 4 unit test:
// 1. ensurePhase4Schema idempotency & stamp file (0 SQL queries on second run)
// 2. action_get_friends presence classification (in_room_waiting w/o password, in_room_waiting w/ password privacy,
//    in_room_waiting w/ explicit invite, in_room_playing, online, offline) + friends_activity_summary
// 3. action_get_leaderboard (friends default, next_rival xp_delta, leader lead_delta, weekly slice, global current_user_entry)
// 4. computeCompanyWeeklyStreak (ignores solo & bot-only games, counts real multiplayer games & consecutive weeks)

define('BOT_TOKEN', 'phase4_unit_test_bot_token_123456789');
define('IP_SALT', 'phase4_unit_test_ip_salt');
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
require_once __DIR__ . '/../server/lib/company_streak.php';
require_once __DIR__ . '/../server/actions/social.php';
require_once __DIR__ . '/../server/actions/stats.php';

function assertP4(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
}

class Phase4MockStmt
{
    private Phase4MockPdo $pdo;
    private string $sql;
    private array $rows = [];
    private array $bound = [];

    public function __construct(Phase4MockPdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = trim(preg_replace('/\s+/', ' ', $sql));
    }

    public function bindValue($param, $value, $type = null): bool
    {
        $this->bound[$param] = $value;
        return true;
    }

    public function execute(?array $params = null): bool
    {
        if ($params === null) {
            ksort($this->bound);
            $params = array_values($this->bound);
        }
        $this->rows = $this->pdo->run($this->sql, $params);
        return true;
    }

    public function fetch($mode = null)
    {
        return $this->rows[0] ?? false;
    }

    public function fetchAll($mode = null): array
    {
        if ($mode === PDO::FETCH_COLUMN) {
            return array_map(static function ($row) {
                if (!is_array($row)) return $row;
                $vals = array_values($row);
                return $vals[0] ?? null;
            }, $this->rows);
        }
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

class Phase4MockPdo
{
    public bool $hasLastSeenCol = false;
    public bool $hasLastSeenIdx = false;
    public int $queryCount = 0;
    public int $execCount = 0;

    public array $users = [];
    public array $stats = [];
    public array $friendships = [];
    public array $rooms = [];
    public array $roomPlayers = [];
    public array $sessions = [];
    public array $notifications = [];
    public array $gameHistory = [];
    public array $gameHistoryPlayers = [];

    public function exec(string $sql): int
    {
        $this->execCount++;
        $clean = trim(preg_replace('/\s+/', ' ', $sql));
        if (str_contains($clean, 'ALTER TABLE users ADD COLUMN last_seen_at')) {
            $this->hasLastSeenCol = true;
        }
        if (str_contains($clean, 'ALTER TABLE users ADD INDEX idx_users_last_seen_at')) {
            $this->hasLastSeenIdx = true;
        }
        return 0;
    }

    public function prepare(string $sql): Phase4MockStmt
    {
        return new Phase4MockStmt($this, $sql);
    }

    public function query(string $sql): Phase4MockStmt
    {
        $stmt = new Phase4MockStmt($this, $sql);
        $stmt->execute([]);
        return $stmt;
    }

    private function computeRowXp(array $ghp): int
    {
        if (isset($ghp['xp_gained']) && (int) $ghp['xp_gained'] > 0) {
            return (int) $ghp['xp_gained'];
        }
        return calculateXP((int) ($ghp['final_position'] ?? 99), (int) ($ghp['final_score'] ?? 0));
    }

    public function run(string $sql, array $params): array
    {
        $this->queryCount++;

        if (str_contains($sql, "SHOW COLUMNS FROM users LIKE 'last_seen_at'")) {
            return $this->hasLastSeenCol ? [['Field' => 'last_seen_at']] : [];
        }
        if (str_contains($sql, "SHOW INDEX FROM users WHERE Key_name = 'idx_users_last_seen_at'")) {
            return $this->hasLastSeenIdx ? [['Key_name' => 'idx_users_last_seen_at']] : [];
        }
        if (str_contains($sql, "SHOW COLUMNS FROM `game_history_players` LIKE ?")) {
            $col = (string) ($params[0] ?? '');
            return $col === 'xp_gained' ? [['Field' => 'xp_gained']] : [];
        }
        if (str_starts_with($sql, 'UPDATE users SET last_seen_at = NOW()')) {
            $uid = (int) ($params[0] ?? 0);
            if (isset($this->users[$uid])) {
                $this->users[$uid]['last_seen_at'] = date('Y-m-d H:i:s');
            }
            return [];
        }

        // Accepted friendships for action_get_friends
        if (str_contains($sql, "FROM friendships f JOIN users u") && str_contains($sql, "f.status = 'accepted'")) {
            $myId = (int) $params[0];
            $out = [];
            foreach ($this->friendships as $f) {
                if (($f['status'] ?? '') !== 'accepted') continue;
                $otherId = null;
                if ((int) $f['user_id'] === $myId) $otherId = (int) $f['friend_id'];
                elseif ((int) $f['friend_id'] === $myId) $otherId = (int) $f['user_id'];
                if ($otherId && isset($this->users[$otherId])) {
                    $u = $this->users[$otherId];
                    $st = $this->stats[$otherId] ?? [];
                    $out[] = array_merge($u, [
                        'status' => 'accepted',
                        'total_points_earned' => (int) ($st['total_points_earned'] ?? 0),
                        'total_wins' => (int) ($st['total_wins'] ?? 0),
                    ]);
                }
            }
            return $out;
        }

        // Incoming pending requests
        if (str_contains($sql, "WHERE f.friend_id = ? AND f.status = 'pending'")) {
            $myId = (int) $params[0];
            $out = [];
            foreach ($this->friendships as $f) {
                if (($f['status'] ?? '') === 'pending' && (int) $f['friend_id'] === $myId) {
                    $u = $this->users[(int) $f['user_id']] ?? null;
                    if ($u) $out[] = $u;
                }
            }
            return $out;
        }

        // Outgoing pending requests
        if (str_contains($sql, "WHERE f.user_id = ? AND f.status = 'pending'")) {
            $myId = (int) $params[0];
            $out = [];
            foreach ($this->friendships as $f) {
                if (($f['status'] ?? '') === 'pending' && (int) $f['user_id'] === $myId) {
                    $u = $this->users[(int) $f['friend_id']] ?? null;
                    if ($u) $out[] = $u;
                }
            }
            return $out;
        }

        // Live rooms batch query in action_get_friends
        if (str_contains($sql, "FROM room_players rp JOIN rooms r ON r.id = rp.room_id WHERE rp.user_id IN")) {
            $targetIds = array_map('intval', $params);
            $out = [];
            $cutoff = time() - 1800;
            foreach ($this->roomPlayers as $rp) {
                $uid = (int) $rp['user_id'];
                if (!in_array($uid, $targetIds, true)) continue;
                $room = $this->rooms[(int) $rp['room_id']] ?? null;
                if (!$room || !in_array($room['status'], ['waiting', 'playing'], true)) continue;
                $lastActive = $rp['last_active'] ?? ($room['created_at'] ?? date('Y-m-d H:i:s'));
                if (strtotime($lastActive) < $cutoff) continue;
                $pCount = count(array_filter($this->roomPlayers, fn($x) => (int) $x['room_id'] === (int) $room['id']));
                $out[] = [
                    'user_id' => $uid,
                    'last_active' => $lastActive,
                    'room_id' => (int) $room['id'],
                    'room_code' => $room['room_code'],
                    'game_type' => $room['game_type'],
                    'room_status' => $room['status'],
                    'password' => $room['password'] ?? '',
                    'room_created_at' => $room['created_at'] ?? date('Y-m-d H:i:s'),
                    'players_count' => $pCount,
                ];
            }
            return $out;
        }

        // Explicit room_invite notifications batch query
        if (str_contains($sql, "FROM notifications WHERE user_id = ? AND type = 'room_invite'")) {
            $myId = (int) $params[0];
            $roomIds = array_map('intval', array_slice($params, 1));
            $out = [];
            foreach ($this->notifications as $n) {
                if ((int) $n['user_id'] === $myId
                    && ($n['type'] ?? '') === 'room_invite'
                    && (int) ($n['is_read'] ?? 0) === 0
                    && in_array((int) ($n['related_id'] ?? 0), $roomIds, true)) {
                    $out[] = ['related_id' => (int) $n['related_id']];
                }
            }
            return $out;
        }

        // user_sessions batch query
        if (str_contains($sql, "FROM user_sessions WHERE user_id IN")) {
            $targetIds = array_map('intval', $params);
            $byUser = [];
            foreach ($this->sessions as $s) {
                $uid = (int) $s['user_id'];
                if (!in_array($uid, $targetIds, true)) continue;
                if (!isset($byUser[$uid]) || strcmp($s['last_used'], $byUser[$uid]) > 0) {
                    $byUser[$uid] = $s['last_used'];
                }
            }
            $out = [];
            foreach ($byUser as $uid => $lu) {
                $out[] = ['user_id' => $uid, 'last_used' => $lu];
            }
            return $out;
        }

        // Friend IDs list for leaderboard
        if (str_contains($sql, "SELECT CASE WHEN user_id = ? THEN friend_id ELSE user_id END AS uid FROM friendships")) {
            $myId = (int) $params[0];
            $out = [];
            foreach ($this->friendships as $f) {
                if (($f['status'] ?? '') !== 'accepted') continue;
                if ((int) $f['user_id'] === $myId) $out[] = ['uid' => (int) $f['friend_id']];
                elseif ((int) $f['friend_id'] === $myId) $out[] = ['uid' => (int) $f['user_id']];
            }
            return $out;
        }

        // Leaderboard: friends weekly
        if (str_contains($sql, "FROM users u LEFT JOIN user_statistics s ON s.user_id = u.id LEFT JOIN ( SELECT ghp.user_id") && str_contains($sql, "WHERE u.id IN")) {
            $limit = (int) end($params);
            $half = (int) ((count($params) - 1) / 2);
            $uids = array_map('intval', array_slice($params, 0, $half));
            $cutoff = time() - 7 * 86400;
            $weekly = [];
            foreach ($this->gameHistoryPlayers as $ghp) {
                $gh = $this->gameHistory[(int) $ghp['game_history_id']] ?? null;
                if (!$gh || strtotime($gh['created_at']) < $cutoff) continue;
                $uid = (int) $ghp['user_id'];
                if (!in_array($uid, $uids, true)) continue;
                $weekly[$uid]['xp'] = ($weekly[$uid]['xp'] ?? 0) + $this->computeRowXp($ghp);
                $weekly[$uid]['wins'] = ($weekly[$uid]['wins'] ?? 0) + ((int) $ghp['final_position'] === 1 ? 1 : 0);
                $weekly[$uid]['games'] = ($weekly[$uid]['games'] ?? 0) + 1;
            }
            $rows = [];
            foreach ($uids as $uid) {
                if (!isset($this->users[$uid])) continue;
                $u = $this->users[$uid];
                $st = $this->stats[$uid] ?? [];
                $rows[] = array_merge($u, [
                    'rating' => (int) ($st['rating'] ?? 1000),
                    'total_wins' => (int) ($st['total_wins'] ?? 0),
                    'total_games_played' => (int) ($st['total_games_played'] ?? 0),
                    'total_points_earned' => (int) ($st['total_points_earned'] ?? 0),
                    'period_xp' => (int) ($weekly[$uid]['xp'] ?? 0),
                    'period_wins' => (int) ($weekly[$uid]['wins'] ?? 0),
                    'period_games' => (int) ($weekly[$uid]['games'] ?? 0),
                ]);
            }
            usort($rows, static fn($a, $b) =>
                ($b['period_xp'] <=> $a['period_xp'])
                ?: ($b['period_wins'] <=> $a['period_wins'])
                ?: ($b['total_points_earned'] <=> $a['total_points_earned'])
                ?: ($a['id'] <=> $b['id'])
            );
            return array_slice($rows, 0, $limit);
        }

        // Leaderboard: friends all-time
        if (str_contains($sql, "FROM users u LEFT JOIN user_statistics s ON s.user_id = u.id WHERE u.id IN")) {
            $limit = (int) end($params);
            $uids = array_map('intval', array_slice($params, 0, -1));
            $rows = [];
            foreach ($uids as $uid) {
                if (!isset($this->users[$uid])) continue;
                $u = $this->users[$uid];
                $st = $this->stats[$uid] ?? [];
                $rows[] = array_merge($u, [
                    'rating' => (int) ($st['rating'] ?? 1000),
                    'total_wins' => (int) ($st['total_wins'] ?? 0),
                    'total_games_played' => (int) ($st['total_games_played'] ?? 0),
                    'total_points_earned' => (int) ($st['total_points_earned'] ?? 0),
                ]);
            }
            usort($rows, static fn($a, $b) =>
                ($b['total_points_earned'] <=> $a['total_points_earned'])
                ?: ($b['total_wins'] <=> $a['total_wins'])
                ?: ($a['id'] <=> $b['id'])
            );
            return array_slice($rows, 0, $limit);
        }

        // Leaderboard: global all-time
        if (str_contains($sql, "FROM user_statistics s JOIN users u ON u.id = s.user_id WHERE u.is_hidden_in_leaderboard = 0")) {
            if (str_starts_with($sql, 'SELECT COUNT(*)')) {
                $myXp = (int) $params[0];
                $myWins = (int) $params[2];
                $myId = (int) $params[5];
                $cnt = 0;
                foreach ($this->stats as $uid => $st) {
                    $u = $this->users[$uid] ?? null;
                    if (!$u || !empty($u['is_hidden_in_leaderboard']) || !empty($u['is_bot'])) continue;
                    $xp = (int) ($st['total_points_earned'] ?? 0);
                    $wins = (int) ($st['total_wins'] ?? 0);
                    if ($xp > $myXp || ($xp === $myXp && $wins > $myWins) || ($xp === $myXp && $wins === $myWins && $uid < $myId)) {
                        $cnt++;
                    }
                }
                return [['c' => $cnt]];
            }
            $limit = (int) ($params[0] ?? 50);
            $rows = [];
            foreach ($this->stats as $uid => $st) {
                $u = $this->users[$uid] ?? null;
                if (!$u || !empty($u['is_hidden_in_leaderboard']) || !empty($u['is_bot'])) continue;
                $rows[] = array_merge($u, [
                    'rating' => (int) ($st['rating'] ?? 1000),
                    'total_wins' => (int) ($st['total_wins'] ?? 0),
                    'total_games_played' => (int) ($st['total_games_played'] ?? 0),
                    'total_points_earned' => (int) ($st['total_points_earned'] ?? 0),
                ]);
            }
            usort($rows, static fn($a, $b) =>
                ($b['total_points_earned'] <=> $a['total_points_earned'])
                ?: ($b['total_wins'] <=> $a['total_wins'])
                ?: ($a['id'] <=> $b['id'])
            );
            return array_slice($rows, 0, $limit);
        }

        // Current user single row lookup for global rank fallback
        if (str_contains($sql, "FROM users u LEFT JOIN user_statistics s ON s.user_id = u.id WHERE u.id = ? LIMIT 1")) {
            $uid = (int) $params[0];
            $u = $this->users[$uid] ?? null;
            if (!$u) return [];
            $st = $this->stats[$uid] ?? [];
            return [array_merge($u, [
                'rating' => (int) ($st['rating'] ?? 1000),
                'total_wins' => (int) ($st['total_wins'] ?? 0),
                'total_games_played' => (int) ($st['total_games_played'] ?? 0),
                'total_points_earned' => (int) ($st['total_points_earned'] ?? 0),
            ])];
        }

        // Company streak: user's recent games
        if (str_contains($sql, "SELECT gh.id, gh.created_at FROM game_history_players ghp JOIN game_history gh")) {
            $uid = (int) $params[0];
            $since = (string) $params[1];
            $out = [];
            foreach ($this->gameHistoryPlayers as $ghp) {
                if ((int) $ghp['user_id'] !== $uid) continue;
                $gh = $this->gameHistory[(int) $ghp['game_history_id']] ?? null;
                if (!$gh || strcmp($gh['created_at'], $since) < 0) continue;
                $out[] = ['id' => (int) $gh['id'], 'created_at' => $gh['created_at']];
            }
            return $out;
        }

        // Company streak: batch participants
        if (str_contains($sql, "SELECT ghp.game_history_id, ghp.user_id, u.first_name, u.custom_name")) {
            $gids = array_map('intval', $params);
            $out = [];
            foreach ($this->gameHistoryPlayers as $ghp) {
                $gid = (int) $ghp['game_history_id'];
                if (!in_array($gid, $gids, true)) continue;
                $uid = (int) $ghp['user_id'];
                $u = $this->users[$uid] ?? [];
                $out[] = [
                    'game_history_id' => $gid,
                    'user_id' => $uid,
                    'first_name' => $u['first_name'] ?? '',
                    'custom_name' => $u['custom_name'] ?? null,
                    'photo_url' => $u['photo_url'] ?? null,
                    'custom_avatar' => $u['custom_avatar'] ?? null,
                    'is_bot' => (int) ($u['is_bot'] ?? 0),
                ];
            }
            return $out;
        }

        return [];
    }
}

// === TEST 1: ensurePhase4Schema idempotency & 0-SQL stamp ===
$tmpDir = sys_get_temp_dir() . '/moodon_p4_test_' . bin2hex(random_bytes(4));
@mkdir($tmpDir, 0777, true);
$pdo1 = new Phase4MockPdo();
assertP4(!$pdo1->hasLastSeenCol, 'last_seen_at initially missing');
$ok1 = ensurePhase4Schema($pdo1, $tmpDir, 'test_db_p4');
assertP4($ok1 === true, 'ensurePhase4Schema returns true on first run');
assertP4($pdo1->hasLastSeenCol === true, 'ensurePhase4Schema added last_seen_at column');
assertP4($pdo1->hasLastSeenIdx === true, 'ensurePhase4Schema added last_seen_at index');

$qBefore = $pdo1->queryCount;
$eBefore = $pdo1->execCount;
$ok2 = ensurePhase4Schema($pdo1, $tmpDir, 'test_db_p4');
assertP4($ok2 === true, 'ensurePhase4Schema returns true on second run');
assertP4($pdo1->queryCount === $qBefore && $pdo1->execCount === $eBefore, 'ensurePhase4Schema executes 0 SQL queries after stamp');
@unlink(getPhase4SchemaStampPath($tmpDir, 'test_db_p4'));
@rmdir($tmpDir);

// === TEST 2: action_get_friends presence + password privacy ===
$pdo = new Phase4MockPdo();
$pdo->hasLastSeenCol = true;
$pdo->hasLastSeenIdx = true;

$now = time();
$pdo->users = [
    1 => ['id' => 1, 'first_name' => 'Анна', 'custom_name' => 'Анна', 'username' => 'anna', 'photo_url' => null, 'custom_avatar' => null, 'is_tester' => 0, 'hide_profile_badge' => 0, 'is_hidden_in_leaderboard' => 0, 'is_bot' => 0, 'last_seen_at' => date('Y-m-d H:i:s', $now)],
    2 => ['id' => 2, 'first_name' => 'Максим', 'custom_name' => 'Максим', 'username' => 'max', 'photo_url' => null, 'custom_avatar' => null, 'is_tester' => 0, 'hide_profile_badge' => 0, 'is_hidden_in_leaderboard' => 0, 'is_bot' => 0, 'last_seen_at' => date('Y-m-d H:i:s', $now - 60)],
    3 => ['id' => 3, 'first_name' => 'Илья', 'custom_name' => 'Илья', 'username' => 'ilya', 'photo_url' => null, 'custom_avatar' => null, 'is_tester' => 0, 'hide_profile_badge' => 0, 'is_hidden_in_leaderboard' => 0, 'is_bot' => 0, 'last_seen_at' => date('Y-m-d H:i:s', $now - 40)],
    4 => ['id' => 4, 'first_name' => 'Дарья', 'custom_name' => 'Дарья', 'username' => 'dasha', 'photo_url' => null, 'custom_avatar' => null, 'is_tester' => 0, 'hide_profile_badge' => 0, 'is_hidden_in_leaderboard' => 0, 'is_bot' => 0, 'last_seen_at' => date('Y-m-d H:i:s', $now - 30)],
    5 => ['id' => 5, 'first_name' => 'Олег', 'custom_name' => 'Олег', 'username' => 'oleg', 'photo_url' => null, 'custom_avatar' => null, 'is_tester' => 0, 'hide_profile_badge' => 0, 'is_hidden_in_leaderboard' => 0, 'is_bot' => 0, 'last_seen_at' => date('Y-m-d H:i:s', $now - 20)],
    6 => ['id' => 6, 'first_name' => 'Света', 'custom_name' => 'Света', 'username' => 'sveta', 'photo_url' => null, 'custom_avatar' => null, 'is_tester' => 0, 'hide_profile_badge' => 0, 'is_hidden_in_leaderboard' => 0, 'is_bot' => 0, 'last_seen_at' => date('Y-m-d H:i:s', $now - 120)],
    7 => ['id' => 7, 'first_name' => 'Тимур', 'custom_name' => 'Тимур', 'username' => 'timur', 'photo_url' => null, 'custom_avatar' => null, 'is_tester' => 0, 'hide_profile_badge' => 0, 'is_hidden_in_leaderboard' => 0, 'is_bot' => 0, 'last_seen_at' => date('Y-m-d H:i:s', $now - 7200)],
    8 => ['id' => 8, 'first_name' => 'Катя', 'custom_name' => 'Катя', 'username' => 'katya', 'photo_url' => null, 'custom_avatar' => null, 'is_tester' => 0, 'hide_profile_badge' => 0, 'is_hidden_in_leaderboard' => 0, 'is_bot' => 0, 'last_seen_at' => date('Y-m-d H:i:s', $now - 10)],
    99 => ['id' => 99, 'first_name' => 'Бот Вася', 'custom_name' => null, 'username' => 'bot1', 'photo_url' => null, 'custom_avatar' => null, 'is_tester' => 0, 'hide_profile_badge' => 0, 'is_hidden_in_leaderboard' => 1, 'is_bot' => 1, 'last_seen_at' => null],
];

$pdo->stats = [
    1 => ['total_points_earned' => 1420, 'total_wins' => 12, 'total_games_played' => 25, 'rating' => 1200],
    2 => ['total_points_earned' => 1680, 'total_wins' => 15, 'total_games_played' => 30, 'rating' => 1280],
    3 => ['total_points_earned' => 2100, 'total_wins' => 19, 'total_games_played' => 38, 'rating' => 1350],
    4 => ['total_points_earned' => 1100, 'total_wins' => 8,  'total_games_played' => 18, 'rating' => 1120],
    5 => ['total_points_earned' => 950,  'total_wins' => 6,  'total_games_played' => 14, 'rating' => 1080],
    6 => ['total_points_earned' => 700,  'total_wins' => 4,  'total_games_played' => 10, 'rating' => 1020],
    7 => ['total_points_earned' => 500,  'total_wins' => 2,  'total_games_played' => 6,  'rating' => 980],
];

$pdo->friendships = [
    ['user_id' => 1, 'friend_id' => 2, 'status' => 'accepted'],
    ['user_id' => 1, 'friend_id' => 3, 'status' => 'accepted'],
    ['user_id' => 4, 'friend_id' => 1, 'status' => 'accepted'],
    ['user_id' => 1, 'friend_id' => 5, 'status' => 'accepted'],
    ['user_id' => 6, 'friend_id' => 1, 'status' => 'accepted'],
    ['user_id' => 1, 'friend_id' => 7, 'status' => 'accepted'],
    ['user_id' => 8, 'friend_id' => 1, 'status' => 'pending'], // incoming request
];

$pdo->rooms = [
    // Open waiting room without password (Maxim)
    10 => ['id' => 10, 'room_code' => 'OPEN10', 'game_type' => 'bunker', 'status' => 'waiting', 'password' => '', 'created_at' => date('Y-m-d H:i:s', $now - 120)],
    // Passworded waiting room WITHOUT invite for user 1 (Ilya) -> MUST NOT leak invite_token!
    11 => ['id' => 11, 'room_code' => 'LOCK11', 'game_type' => 'spyfall', 'status' => 'waiting', 'password' => password_hash('secret123', PASSWORD_DEFAULT), 'created_at' => date('Y-m-d H:i:s', $now - 90)],
    // Passworded waiting room WITH explicit invite for user 1 (Dasha) -> safe to emit invite_token
    12 => ['id' => 12, 'room_code' => 'INV122', 'game_type' => 'partybattle', 'status' => 'waiting', 'password' => password_hash('secret456', PASSWORD_DEFAULT), 'created_at' => date('Y-m-d H:i:s', $now - 60)],
    // Playing room (Oleg)
    13 => ['id' => 13, 'room_code' => 'PLAY13', 'game_type' => 'durak', 'status' => 'playing', 'password' => '', 'created_at' => date('Y-m-d H:i:s', $now - 180)],
];

$pdo->roomPlayers = [
    ['room_id' => 10, 'user_id' => 2, 'last_active' => date('Y-m-d H:i:s', $now - 20)],
    ['room_id' => 10, 'user_id' => 99, 'last_active' => date('Y-m-d H:i:s', $now - 20)],
    ['room_id' => 11, 'user_id' => 3, 'last_active' => date('Y-m-d H:i:s', $now - 15)],
    ['room_id' => 12, 'user_id' => 4, 'last_active' => date('Y-m-d H:i:s', $now - 10)],
    ['room_id' => 13, 'user_id' => 5, 'last_active' => date('Y-m-d H:i:s', $now - 5)],
];

$pdo->notifications = [
    ['user_id' => 1, 'type' => 'room_invite', 'related_id' => 12, 'is_read' => 0],
];

ob_start();
action_get_friends($pdo, $pdo->users[1], []);
$friendsJson = json_decode((string) ob_get_clean(), true);

assertP4(($friendsJson['status'] ?? '') === 'ok', 'get_friends returned ok');
$byId = [];
foreach ($friendsJson['friends'] as $f) {
    $byId[(int) $f['id']] = $f;
}

assertP4($byId[2]['presence'] === 'in_room_waiting', 'Maxim is in_room_waiting');
assertP4($byId[2]['room_code'] === 'OPEN10' && $byId[2]['has_password'] === false && $byId[2]['players_count'] === 2, 'Maxim open room metadata correct');

assertP4($byId[3]['presence'] === 'in_room_waiting', 'Ilya is in_room_waiting');
assertP4($byId[3]['room_code'] === 'LOCK11' && $byId[3]['has_password'] === true, 'Ilya passworded room detected');
assertP4(!isset($byId[3]['invite_token']), 'SECURITY: passworded room without invite MUST NOT leak invite_token');
assertP4($byId[3]['has_active_invite'] === false, 'Ilya has_active_invite is false');

assertP4($byId[4]['presence'] === 'in_room_waiting' && $byId[4]['has_active_invite'] === true && !empty($byId[4]['invite_token']), 'Dasha explicitly invited room provides invite_token');

assertP4($byId[5]['presence'] === 'in_room_playing' && $byId[5]['game_type'] === 'durak', 'Oleg is in_room_playing (durak)');
assertP4(!isset($byId[5]['room_code']) && !isset($byId[5]['invite_token']), 'Playing room does not leak join code/token');

assertP4($byId[6]['presence'] === 'online', 'Sveta active 2m ago is online');
assertP4($byId[7]['presence'] === 'offline', 'Timur active 2h ago is offline');

$summary = $friendsJson['friends_activity_summary'] ?? [];
assertP4((int) $summary['pending_requests_count'] === 1, 'Summary pending_requests_count = 1');
assertP4((int) $summary['in_room_count'] === 4, 'Summary in_room_count = 4');
assertP4((int) $summary['online_count'] === 1, 'Summary online_count = 1');
assertP4((int) $summary['active_friends_count'] === 5, 'Summary active_friends_count = 5');

// === TEST 3: action_get_leaderboard (friends default, next_rival, weekly, global current_user_entry) ===
$pdo->gameHistory = [
    // Within last 7 days
    101 => ['id' => 101, 'created_at' => date('Y-m-d H:i:s', $now - 86400)],
    102 => ['id' => 102, 'created_at' => date('Y-m-d H:i:s', $now - 2 * 86400)],
    // Older than 7 days (ignored in weekly leaderboard)
    103 => ['id' => 103, 'created_at' => date('Y-m-d H:i:s', $now - 10 * 86400)],
];
$pdo->gameHistoryPlayers = [
    // Game 101 (recent): Anna #1 (140 XP), Maxim #2 (80 XP)
    ['game_history_id' => 101, 'user_id' => 1, 'final_position' => 1, 'final_score' => 200, 'xp_gained' => 140],
    ['game_history_id' => 101, 'user_id' => 2, 'final_position' => 2, 'final_score' => 100, 'xp_gained' => 80],
    // Game 102 (recent): Maxim #1 (200 XP), Anna #2 (70 XP)
    ['game_history_id' => 102, 'user_id' => 2, 'final_position' => 1, 'final_score' => 800, 'xp_gained' => 200],
    ['game_history_id' => 102, 'user_id' => 1, 'final_position' => 2, 'final_score' => 0, 'xp_gained' => 70],
    // Game 103 (10 days ago): Ilya #1 (500 XP) - MUST NOT count in weekly!
    ['game_history_id' => 103, 'user_id' => 3, 'final_position' => 1, 'final_score' => 1000, 'xp_gained' => 500],
];

// 3a. Friends all-time (default scope)
ob_start();
action_get_leaderboard($pdo, $pdo->users[1], []);
$lbFriends = json_decode((string) ob_get_clean(), true);
assertP4($lbFriends['status'] === 'ok' && $lbFriends['scope'] === 'friends' && $lbFriends['period'] === 'all', 'Default leaderboard scope=friends, period=all');
assertP4((int) $lbFriends['leaderboard'][0]['id'] === 3, '#1 friend all-time is Ilya (2100 XP)');
assertP4((int) $lbFriends['leaderboard'][1]['id'] === 2, '#2 friend all-time is Maxim (1680 XP)');
assertP4((int) $lbFriends['leaderboard'][2]['id'] === 1 && $lbFriends['leaderboard'][2]['is_current_user'] === true, '#3 friend all-time is Anna (1420 XP)');
assertP4($lbFriends['next_rival']['is_leader'] === false, 'Anna is chasing Maxim');
assertP4($lbFriends['next_rival']['name'] === 'Максим' && (int) $lbFriends['next_rival']['xp_delta'] === 260, 'next_rival delta to Maxim is 260 XP');

// 3b. Friends weekly slice
ob_start();
action_get_leaderboard($pdo, $pdo->users[1], ['scope' => 'friends', 'period' => 'week']);
$lbWeek = json_decode((string) ob_get_clean(), true);
assertP4($lbWeek['period'] === 'week', 'Weekly period returned');
assertP4((int) $lbWeek['leaderboard'][0]['id'] === 2 && (int) $lbWeek['leaderboard'][0]['xp'] === 280, 'Weekly #1 is Maxim (280 XP)');
assertP4((int) $lbWeek['leaderboard'][1]['id'] === 1 && (int) $lbWeek['leaderboard'][1]['xp'] === 210, 'Weekly #2 is Anna (210 XP)');
assertP4((int) $lbWeek['next_rival']['xp_delta'] === 70, 'Weekly next_rival xp_delta is 70 XP');
$ilyaWeek = array_values(array_filter($lbWeek['leaderboard'], fn($r) => (int) $r['id'] === 3))[0] ?? null;
assertP4($ilyaWeek !== null && (int) $ilyaWeek['xp'] === 0, 'Old game (>7 days) excluded from Ilya weekly XP');

// 3c. Friends leader state (when Ilya opens friends leaderboard, Ilya is #1 with lead_delta = 420)
$pdo->friendships[] = ['user_id' => 3, 'friend_id' => 2, 'status' => 'accepted'];
ob_start();
action_get_leaderboard($pdo, $pdo->users[3], ['scope' => 'friends', 'period' => 'all']);
$lbLeader = json_decode((string) ob_get_clean(), true);
assertP4($lbLeader['next_rival']['is_leader'] === true && (int) $lbLeader['next_rival']['lead_delta'] === 420, 'Leader state lead_delta = 420 XP');

// 3d. Global top with limit=2 -> Anna (rank 3) outside top-2 MUST still get current_user_entry
ob_start();
action_get_leaderboard($pdo, $pdo->users[1], ['scope' => 'global', 'period' => 'all', 'limit' => 2]);
$lbGlobal = json_decode((string) ob_get_clean(), true);
assertP4(count($lbGlobal['leaderboard']) === 2, 'Global limited to top 2');
assertP4(($lbGlobal['current_user_entry']['in_top_list'] ?? true) === false, 'Anna marked outside top list');
assertP4((int) ($lbGlobal['current_user_entry']['rank'] ?? 0) === 3, 'Anna global rank computed accurately as #3');

// === TEST 4: computeCompanyWeeklyStreak (ignores solo & bot-only games!) ===
$fixedNow = new DateTimeImmutable('2026-12-28 15:00:00'); // Monday of ISO week 2026-W53
$thisWeekMon = $fixedNow->modify('monday this week')->setTime(10, 0, 0);
$prevWeekWed = $thisWeekMon->modify('-5 days'); // Previous ISO week
$twoWeeksAgoThu = $thisWeekMon->modify('-11 days'); // Two weeks ago

$streakPdo = new Phase4MockPdo();
$streakPdo->users = $pdo->users;
$streakPdo->gameHistory = [
    // Current week: 2 real social games + 3 solo/bot-only games (bot games MUST be ignored!)
    201 => ['id' => 201, 'created_at' => $thisWeekMon->format('Y-m-d H:i:s')],
    202 => ['id' => 202, 'created_at' => $thisWeekMon->modify('+1 hour')->format('Y-m-d H:i:s')],
    203 => ['id' => 203, 'created_at' => $thisWeekMon->modify('+2 hours')->format('Y-m-d H:i:s')], // solo vs bot
    204 => ['id' => 204, 'created_at' => $thisWeekMon->modify('+3 hours')->format('Y-m-d H:i:s')], // pure solo
    // Previous week: 3 real social games -> week completed!
    205 => ['id' => 205, 'created_at' => $prevWeekWed->format('Y-m-d H:i:s')],
    206 => ['id' => 206, 'created_at' => $prevWeekWed->modify('+1 hour')->format('Y-m-d H:i:s')],
    207 => ['id' => 207, 'created_at' => $prevWeekWed->modify('+2 hours')->format('Y-m-d H:i:s')],
    // Two weeks ago: only 1 social game -> streak stops before this week
    208 => ['id' => 208, 'created_at' => $twoWeeksAgoThu->format('Y-m-d H:i:s')],
];
$streakPdo->gameHistoryPlayers = [
    // 201: Anna + Maxim (real)
    ['game_history_id' => 201, 'user_id' => 1],
    ['game_history_id' => 201, 'user_id' => 2],
    // 202: Anna + Dasha + Bot (counts because Dasha is real!)
    ['game_history_id' => 202, 'user_id' => 1],
    ['game_history_id' => 202, 'user_id' => 4],
    ['game_history_id' => 202, 'user_id' => 99],
    // 203: Anna + Bot ONLY -> MUST NOT COUNT!
    ['game_history_id' => 203, 'user_id' => 1],
    ['game_history_id' => 203, 'user_id' => 99],
    // 204: Anna alone -> MUST NOT COUNT!
    ['game_history_id' => 204, 'user_id' => 1],
    // 205, 206, 207: Previous week real social games
    ['game_history_id' => 205, 'user_id' => 1], ['game_history_id' => 205, 'user_id' => 2],
    ['game_history_id' => 206, 'user_id' => 1], ['game_history_id' => 206, 'user_id' => 3],
    ['game_history_id' => 207, 'user_id' => 1], ['game_history_id' => 207, 'user_id' => 4],
    // 208: Two weeks ago (only 1 game < goal 3)
    ['game_history_id' => 208, 'user_id' => 1], ['game_history_id' => 208, 'user_id' => 2],
];

$streak = computeCompanyWeeklyStreak($streakPdo, 1, 3, $fixedNow);
assertP4($streak['weekly_social_games'] === 2, 'Only 2 real social games counted this week (bot & solo ignored)');
assertP4($streak['company_week_streak'] === 1, 'Active streak = 1 consecutive completed week (previous week)');
assertP4($streak['current_week_completed'] === false, 'Current week not yet completed (2/3)');
assertP4(count($streak['week_companions']) === 2, '2 real human companions collected (bot excluded)');
$companionIds = array_map(static fn($c) => (int) $c['id'], $streak['week_companions']);
assertP4(!in_array(99, $companionIds, true) && !in_array(1, $companionIds, true), 'Companions exclude bots and self');

// Now add 3rd real social game this week -> streak becomes 2 and current_week_completed = true
$streakPdo->gameHistory[209] = ['id' => 209, 'created_at' => $thisWeekMon->modify('+4 hours')->format('Y-m-d H:i:s')];
$streakPdo->gameHistoryPlayers[] = ['game_history_id' => 209, 'user_id' => 1];
$streakPdo->gameHistoryPlayers[] = ['game_history_id' => 209, 'user_id' => 3];

$streak2 = computeCompanyWeeklyStreak($streakPdo, 1, 3, $fixedNow);
assertP4($streak2['weekly_social_games'] === 3 && $streak2['current_week_completed'] === true, '3rd social game completes current week');
assertP4($streak2['company_week_streak'] === 2, 'Streak advances to 2 consecutive weeks');

echo "PASS: Phase 4 social presence, leaderboard & company streak tests\n";
