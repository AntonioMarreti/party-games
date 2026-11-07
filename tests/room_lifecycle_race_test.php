<?php

require_once __DIR__ . '/../server/lib/TelegramLogger.php';
require_once __DIR__ . '/../server/lib/room_lifecycle.php';

class LifecycleRaceTestError extends RuntimeException
{
}

if (!function_exists('sendError')) {
    function sendError($message)
    {
        throw new LifecycleRaceTestError($message);
    }
}

if (!function_exists('getRoom')) {
    function getRoom($userId)
    {
        global $pdo;
        $stmt = $pdo->prepare("SELECT r.*, rp.is_host FROM room_players rp JOIN rooms r ON r.id = rp.room_id WHERE rp.user_id = ? ORDER BY rp.id DESC LIMIT 1");
        $stmt->execute([$userId]);
        return $stmt->fetch();
    }
}

require_once __DIR__ . '/../server/actions/room.php';
require_once __DIR__ . '/../server/actions/game.php';

function raceAssert($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException("Assertion failed: $message");
    }
}

class LifecycleRaceStmt
{
    private LifecycleRacePdo $pdo;
    private string $sql;
    private array $result = [];

    public function __construct(LifecycleRacePdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = trim(preg_replace('/\s+/', ' ', $sql));
    }

    public function execute(array $params = []): bool
    {
        $this->result = $this->pdo->executeSql($this->sql, $params);
        return true;
    }

    public function fetch()
    {
        return $this->result[0] ?? false;
    }

    public function fetchAll($mode = null): array
    {
        if ($mode === PDO::FETCH_COLUMN) {
            return array_map(static fn($row) => is_array($row) ? array_values($row)[0] : $row, $this->result);
        }
        return $this->result;
    }

    public function fetchColumn(int $column = 0)
    {
        $row = $this->result[0] ?? null;
        if (!is_array($row)) {
            return $row;
        }
        $values = array_values($row);
        return $values[$column] ?? false;
    }
}

class LifecycleRacePdo
{
    public array $rooms;
    public array $roomPlayers;
    public array $users;
    public array $publicRooms;
    public int $nextRoomPlayerId = 1000;
    private bool $inTransaction = false;

    public function __construct(array $rooms, array $roomPlayers, array $users, array $publicRooms = [])
    {
        $this->rooms = $rooms;
        $this->roomPlayers = $roomPlayers;
        $this->users = $users;
        $this->publicRooms = $publicRooms;
    }

    public function prepare(string $sql): LifecycleRaceStmt
    {
        return new LifecycleRaceStmt($this, $sql);
    }

    public function query(string $sql): LifecycleRaceStmt
    {
        $stmt = new LifecycleRaceStmt($this, $sql);
        $stmt->execute([]);
        return $stmt;
    }

    public function beginTransaction(): void
    {
        $this->inTransaction = true;
    }

    public function commit(): void
    {
        $this->inTransaction = false;
    }

    public function rollBack(): void
    {
        $this->inTransaction = false;
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    public function executeSql(string $sql, array $params): array
    {
        if (str_contains($sql, 'SHOW TABLES LIKE') || str_contains($sql, 'SHOW COLUMNS FROM')) {
            return [];
        }

        if (str_contains($sql, 'SELECT r.*, rp.is_host') && str_contains($sql, 'FROM room_players rp')) {
            $userId = (int) $params[0];
            $memberships = array_values(array_filter($this->roomPlayers, static fn($rp) => (int) $rp['user_id'] === $userId));
            if (empty($memberships)) {
                return [];
            }
            usort($memberships, static fn($a, $b) => ($a['id'] ?? 0) <=> ($b['id'] ?? 0));
            $last = end($memberships);
            $roomId = (int) $last['room_id'];
            if (!isset($this->rooms[$roomId])) {
                return [];
            }
            $room = $this->rooms[$roomId];
            $room['is_host'] = (int) ($last['is_host'] ?? 0);
            return [$room];
        }

        if (str_contains($sql, 'SELECT rp.room_id, rp.is_host FROM room_players rp WHERE rp.user_id = ?')) {
            $userId = (int) $params[0];
            $roomIdFilter = isset($params[1]) ? (int) $params[1] : null;
            $rows = array_values(array_filter($this->roomPlayers, static function ($rp) use ($userId, $roomIdFilter) {
                if ((int) $rp['user_id'] !== $userId) {
                    return false;
                }
                if ($roomIdFilter !== null && (int) $rp['room_id'] !== $roomIdFilter) {
                    return false;
                }
                return true;
            }));
            usort($rows, static fn($a, $b) => ($a['id'] ?? 0) <=> ($b['id'] ?? 0));
            return array_map(static fn($rp) => ['room_id' => $rp['room_id'], 'is_host' => $rp['is_host']], $rows);
        }

        if (str_contains($sql, 'FROM rooms WHERE id = ? FOR UPDATE')) {
            $roomId = (int) $params[0];
            return isset($this->rooms[$roomId]) ? [$this->rooms[$roomId]] : [];
        }

        if (str_contains($sql, 'COUNT(*) AS total_players')) {
            $roomId = (int) $params[0];
            $players = array_values(array_filter($this->roomPlayers, static fn($rp) => (int) $rp['room_id'] === $roomId));
            $total = count($players);
            $humans = count(array_filter($players, static fn($rp) => (int) ($rp['is_bot'] ?? 0) === 0));
            $activeHumans = count(array_filter($players, function ($rp) {
                if ((int) ($rp['is_bot'] ?? 0) !== 0) {
                    return false;
                }
                $lastActive = strtotime($rp['last_active'] ?? 'now');
                return $lastActive !== false && $lastActive >= time() - 600;
            }));

            return [[
                'total_players' => $total,
                'human_players' => $humans,
                'active_humans' => $activeHumans,
            ]];
        }

        if (str_contains($sql, 'SELECT COUNT(*) FROM room_players WHERE room_id = ? AND is_bot = 1')) {
            $roomId = (int) $params[0];
            $count = count(array_filter($this->roomPlayers, static fn($rp) => (int) $rp['room_id'] === $roomId && (int) ($rp['is_bot'] ?? 0) === 1));
            return [[0 => $count]];
        }

        if (str_contains($sql, 'SELECT COUNT(*) FROM room_players WHERE room_id = ?')) {
            $roomId = (int) $params[0];
            $count = count(array_filter($this->roomPlayers, static fn($rp) => (int) $rp['room_id'] === $roomId));
            return [[0 => $count]];
        }

        if (str_contains($sql, 'DELETE FROM room_players WHERE room_id = ? AND user_id = ?')) {
            $roomId = (int) $params[0];
            $userId = (int) $params[1];
            $this->roomPlayers = array_values(array_filter(
                $this->roomPlayers,
                static fn($rp) => !((int) $rp['room_id'] === $roomId && (int) $rp['user_id'] === $userId)
            ));
            return [];
        }

        if (str_contains($sql, 'DELETE FROM room_players WHERE room_id = ?')) {
            $roomId = (int) $params[0];
            $this->roomPlayers = array_values(array_filter($this->roomPlayers, static fn($rp) => (int) $rp['room_id'] !== $roomId));
            return [];
        }

        if (str_contains($sql, 'DELETE FROM rooms WHERE id = ?')) {
            $roomId = (int) $params[0];
            unset($this->rooms[$roomId]);
            return [];
        }

        if (str_contains($sql, 'DELETE FROM public_rooms WHERE room_id = ?')) {
            $roomId = (int) $params[0];
            $this->publicRooms = array_values(array_filter($this->publicRooms, static fn($pr) => (int) $pr['room_id'] !== $roomId));
            return [];
        }

        if (str_contains($sql, 'SELECT rp.user_id') && str_contains($sql, 'FROM room_players rp') && str_contains($sql, 'JOIN users u')) {
            $roomId = (int) $params[0];
            $candidates = array_values(array_filter($this->roomPlayers, static function ($rp) use ($roomId) {
                return (int) $rp['room_id'] === $roomId && (int) ($rp['is_bot'] ?? 0) === 0;
            }));
            usort($candidates, static fn($a, $b) => ($a['id'] ?? 0) <=> ($b['id'] ?? 0));
            return !empty($candidates) ? [['user_id' => $candidates[0]['user_id']]] : [];
        }

        if (str_contains($sql, 'UPDATE room_players SET is_host = 0 WHERE room_id = ?')) {
            $roomId = (int) $params[0];
            foreach ($this->roomPlayers as &$rp) {
                if ((int) $rp['room_id'] === $roomId) {
                    $rp['is_host'] = 0;
                }
            }
            return [];
        }

        if (str_contains($sql, 'UPDATE room_players SET is_host = 1 WHERE room_id = ? AND user_id = ?')) {
            $roomId = (int) $params[0];
            $userId = (int) $params[1];
            foreach ($this->roomPlayers as &$rp) {
                if ((int) $rp['room_id'] === $roomId && (int) $rp['user_id'] === $userId) {
                    $rp['is_host'] = 1;
                }
            }
            return [];
        }

        if (str_contains($sql, 'UPDATE rooms SET host_user_id = ? WHERE id = ?')) {
            $hostId = (int) $params[0];
            $roomId = (int) $params[1];
            if (isset($this->rooms[$roomId])) {
                $this->rooms[$roomId]['host_user_id'] = $hostId;
            }
            return [];
        }

        if (str_contains($sql, 'UPDATE rooms SET game_type = \'lobby\', status = \'waiting\', game_state = NULL WHERE id = ?')) {
            $roomId = (int) $params[0];
            if (isset($this->rooms[$roomId])) {
                $this->rooms[$roomId]['game_type'] = 'lobby';
                $this->rooms[$roomId]['status'] = 'waiting';
                $this->rooms[$roomId]['game_state'] = null;
            }
            return [];
        }

        if (str_contains($sql, 'UPDATE rooms SET game_type = \'lobby\', status = \'waiting\', game_state = ? WHERE id = ?')) {
            $state = $params[0];
            $roomId = (int) $params[1];
            if (isset($this->rooms[$roomId])) {
                $this->rooms[$roomId]['game_type'] = 'lobby';
                $this->rooms[$roomId]['status'] = 'waiting';
                $this->rooms[$roomId]['game_state'] = $state;
            }
            return [];
        }

        if (str_contains($sql, 'UPDATE rooms SET game_state = ? WHERE id = ?')) {
            $state = $params[0];
            $roomId = (int) $params[1];
            if (isset($this->rooms[$roomId])) {
                $this->rooms[$roomId]['game_state'] = $state;
            }
            return [];
        }

        if (str_contains($sql, 'SELECT id FROM room_players WHERE room_id = ? AND user_id = ?')) {
            $roomId = (int) $params[0];
            $userId = (int) $params[1];
            foreach ($this->roomPlayers as $rp) {
                if ((int) $rp['room_id'] === $roomId && (int) $rp['user_id'] === $userId) {
                    return [['id' => $rp['id']]];
                }
            }
            return [];
        }

        return [];
    }
}

echo ">>> ROOM LIFECYCLE & CONCURRENCY TESTS <<<\n";

// -------------------------------------------------------------
// Test 1: Minesweeper BR - Active player leaves room
// -------------------------------------------------------------
echo "[*] Test 1: Minesweeper BR active player leaves\n";
$initMinesweeperState = [
    'status' => 'playing',
    'turnOrder' => [101, 102, 103],
    'currentTurnIndex' => 0, // 101's turn
    'stunned' => [],
    'grid' => array_fill(0, 100, 0),
];
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'MINE1',
        'host_user_id' => 101,
        'status' => 'playing',
        'game_type' => 'minesweeper_br',
        'game_state' => json_encode($initMinesweeperState),
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 2, 'room_id' => 1, 'user_id' => 102, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 3, 'room_id' => 1, 'user_id' => 103, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$users = [
    101 => ['id' => 101, 'is_bot' => 0],
    102 => ['id' => 102, 'is_bot' => 0],
    103 => ['id' => 103, 'is_bot' => 0],
];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

clearUserRooms($pdo, 101);

$roomAfter = $pdo->rooms[1];
$stateAfter = json_decode($roomAfter['game_state'], true);
raceAssert($roomAfter['status'] === 'playing', 'Room should remain playing');
raceAssert($stateAfter['turnOrder'] === [102, 103], 'Turn order should be [102, 103]');
raceAssert($stateAfter['currentTurnIndex'] === 0, 'Index 0 should point to next player');
raceAssert($stateAfter['turnOrder'][$stateAfter['currentTurnIndex']] === 102, 'Active player must be 102');
raceAssert((int) $roomAfter['host_user_id'] === 102, 'Host must be transferred to 102');
echo "    -> PASS: Turn cleanly passed to 102, host transferred\n";

// -------------------------------------------------------------
// Test 2: Minesweeper BR - Active player leaves while next player is stunned
// -------------------------------------------------------------
echo "[*] Test 2: Minesweeper BR active player leaves with next player stunned\n";
$initMinesweeperState = [
    'status' => 'playing',
    'turnOrder' => [101, 102, 103],
    'currentTurnIndex' => 0, // 101's turn
    'stunned' => [102 => 1],
    'grid' => array_fill(0, 100, 0),
];
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'MINE2',
        'host_user_id' => 101,
        'status' => 'playing',
        'game_type' => 'minesweeper_br',
        'game_state' => json_encode($initMinesweeperState),
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 2, 'room_id' => 1, 'user_id' => 102, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 3, 'room_id' => 1, 'user_id' => 103, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

clearUserRooms($pdo, 101);

$stateAfter = json_decode($pdo->rooms[1]['game_state'], true);
raceAssert($stateAfter['turnOrder'] === [102, 103], 'Turn order should be [102, 103]');
raceAssert(($stateAfter['stunned'][102] ?? 0) === 0, 'Stun for 102 should be decremented');
raceAssert($stateAfter['turnOrder'][$stateAfter['currentTurnIndex']] === 103, 'Turn should advance past stunned 102 to 103');
echo "    -> PASS: Stun decremented and turn advanced to 103\n";

// -------------------------------------------------------------
// Test 3: Minesweeper BR - Non-active player leaves room
// -------------------------------------------------------------
echo "[*] Test 3: Minesweeper BR non-active player leaves\n";
$initMinesweeperState = [
    'status' => 'playing',
    'turnOrder' => [101, 102, 103],
    'currentTurnIndex' => 1, // 102's turn
    'stunned' => [],
    'grid' => array_fill(0, 100, 0),
];
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'MINE3',
        'host_user_id' => 101,
        'status' => 'playing',
        'game_type' => 'minesweeper_br',
        'game_state' => json_encode($initMinesweeperState),
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 2, 'room_id' => 1, 'user_id' => 102, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 3, 'room_id' => 1, 'user_id' => 103, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

clearUserRooms($pdo, 103);

$stateAfter = json_decode($pdo->rooms[1]['game_state'], true);
raceAssert($stateAfter['turnOrder'] === [101, 102], 'Turn order should be [101, 102]');
raceAssert($stateAfter['turnOrder'][$stateAfter['currentTurnIndex']] === 102, 'Current player should still be 102');
echo "    -> PASS: 102 turn preserved when 103 leaves\n";

// -------------------------------------------------------------
// Test 4: Minesweeper BR - Host kicks player with current turn
// -------------------------------------------------------------
echo "[*] Test 4: Minesweeper BR kick active player via action_kick_player\n";
$initMinesweeperState = [
    'status' => 'playing',
    'turnOrder' => [101, 102, 103],
    'currentTurnIndex' => 1, // 102's turn
    'stunned' => [],
    'grid' => array_fill(0, 100, 0),
];
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'MINE4',
        'host_user_id' => 101,
        'status' => 'playing',
        'game_type' => 'minesweeper_br',
        'game_state' => json_encode($initMinesweeperState),
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 2, 'room_id' => 1, 'user_id' => 102, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 3, 'room_id' => 1, 'user_id' => 103, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

ob_start();
action_kick_player($pdo, ['id' => 101], ['target_id' => 102]);
$out = ob_get_clean();

$stateAfter = json_decode($pdo->rooms[1]['game_state'], true);
raceAssert($stateAfter['turnOrder'] === [101, 103], 'Turn order should be [101, 103]');
raceAssert($stateAfter['turnOrder'][$stateAfter['currentTurnIndex']] === 103, 'Turn should advance to 103');

// Verify kicked player cannot act
$kickedRoom = getRoom(102);
raceAssert(!$kickedRoom, 'Kicked player has no room');
echo "    -> PASS: Host kicked 102, state updated to 103, kicked player has no room\n";

// -------------------------------------------------------------
// Test 5: Spyfall - Spy leaves active game
// -------------------------------------------------------------
echo "[*] Test 5: Spyfall spy leaves -> room aborted to lobby\n";
$spyfallState = [
    'phase' => 'playing',
    'spy_id' => 102,
    'location' => 'Кафе',
    'roles' => ['101' => 'Официант', '102' => 'Шпион', '103' => 'Посетитель'],
    'round_queue' => [101, 102, 103],
    'active_pair' => ['asker' => '101', 'answerer' => '102'],
    'votes' => [],
];
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'SPY1',
        'host_user_id' => 101,
        'status' => 'playing',
        'game_type' => 'spyfall',
        'game_state' => json_encode($spyfallState),
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 2, 'room_id' => 1, 'user_id' => 102, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 3, 'room_id' => 1, 'user_id' => 103, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

clearUserRooms($pdo, 102);

$roomAfter = $pdo->rooms[1];
raceAssert($roomAfter['status'] === 'waiting', 'Room status should be waiting');
raceAssert($roomAfter['game_type'] === 'lobby', 'Game type should be lobby');
raceAssert($roomAfter['game_state'] === null, 'Game state should be null');
echo "    -> PASS: Spy leaving aborted game to lobby cleanly\n";

// -------------------------------------------------------------
// Test 6: Spyfall - Player leaves and remaining < 3 -> room aborted to lobby
// -------------------------------------------------------------
echo "[*] Test 6: Spyfall participant leaves and < 3 remain -> room aborted to lobby\n";
$spyfallState = [
    'phase' => 'playing',
    'spy_id' => 101,
    'location' => 'Театр',
    'roles' => ['101' => 'Шпион', '102' => 'Актёр', '103' => 'Зритель'],
    'round_queue' => [101, 102, 103],
    'active_pair' => ['asker' => '101', 'answerer' => '102'],
    'votes' => [],
];
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'SPY2',
        'host_user_id' => 101,
        'status' => 'playing',
        'game_type' => 'spyfall',
        'game_state' => json_encode($spyfallState),
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 2, 'room_id' => 1, 'user_id' => 102, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 3, 'room_id' => 1, 'user_id' => 103, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

clearUserRooms($pdo, 103); // Non-spy leaves, 2 remain

$roomAfter = $pdo->rooms[1];
raceAssert($roomAfter['status'] === 'waiting', 'Room status should be waiting');
raceAssert($roomAfter['game_type'] === 'lobby', 'Game type should be lobby');
raceAssert($roomAfter['game_state'] === null, 'Game state should be null');
echo "    -> PASS: Insufficient players aborted game to lobby cleanly\n";

// -------------------------------------------------------------
// Test 7: Spyfall - Non-spy player leaves with >= 3 remaining (active answerer leaves)
// -------------------------------------------------------------
echo "[*] Test 7: Spyfall non-spy answerer leaves with 3 players remaining\n";
$spyfallState = [
    'phase' => 'playing',
    'spy_id' => 101,
    'location' => 'Отель',
    'roles' => ['101' => 'Шпион', '102' => 'Администратор', '103' => 'Горничная', '104' => 'Гость'],
    'round_queue' => [101, 102, 103, 104],
    'active_pair' => ['asker' => '102', 'answerer' => '103'],
    'votes' => ['103' => '101', '104' => '103'],
];
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'SPY3',
        'host_user_id' => 101,
        'status' => 'playing',
        'game_type' => 'spyfall',
        'game_state' => json_encode($spyfallState),
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 2, 'room_id' => 1, 'user_id' => 102, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 3, 'room_id' => 1, 'user_id' => 103, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 4, 'room_id' => 1, 'user_id' => 104, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$users[104] = ['id' => 104, 'is_bot' => 0];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

clearUserRooms($pdo, 103); // Answerer leaves

$roomAfter = $pdo->rooms[1];
$stateAfter = json_decode($roomAfter['game_state'], true);
raceAssert($roomAfter['status'] === 'playing', 'Room status should remain playing');
raceAssert(!isset($stateAfter['roles']['103']), '103 role removed');
raceAssert(!isset($stateAfter['votes']['103']), '103 vote removed');
raceAssert(!in_array('103', array_values($stateAfter['votes']), true), 'Votes targeting 103 removed');
raceAssert(!in_array(103, $stateAfter['round_queue'], true), '103 removed from queue');
raceAssert((string) $stateAfter['active_pair']['answerer'] !== '103', 'Answerer must not be departed 103');
raceAssert((string) $stateAfter['active_pair']['answerer'] !== (string) $stateAfter['active_pair']['asker'], 'Answerer and asker must differ');
echo "    -> PASS: 103 cleanly removed, active_pair rotated to {$stateAfter['active_pair']['answerer']}, match continues\n";

// -------------------------------------------------------------
// Test 8: Host transfer when host leaves active room
// -------------------------------------------------------------
echo "[*] Test 8: Host leaves active room -> host transferred to next active human\n";
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'HOST1',
        'host_user_id' => 101,
        'status' => 'playing',
        'game_type' => 'bunker',
        'game_state' => json_encode(['phase' => 'discussion']),
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 2, 'room_id' => 1, 'user_id' => 102, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

clearUserRooms($pdo, 101);

$roomAfter = $pdo->rooms[1];
raceAssert((int) $roomAfter['host_user_id'] === 102, 'Host user id should be 102');
$p102 = array_values(array_filter($pdo->roomPlayers, fn($rp) => (int) $rp['user_id'] === 102))[0];
raceAssert((int) $p102['is_host'] === 1, '102 should be marked as host');
echo "    -> PASS: Host transferred to 102\n";

// -------------------------------------------------------------
// Test 9: action_game_action rejected when room is not playing
// -------------------------------------------------------------
echo "[*] Test 9: action_game_action guard when room is waiting/lobby\n";
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'GUARD1',
        'host_user_id' => 101,
        'status' => 'waiting',
        'game_type' => 'lobby',
        'game_state' => null,
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

ob_start();
action_game_action($pdo, ['id' => 101], ['type' => 'move']);
$out = ob_get_clean();
$res = json_decode($out, true);

raceAssert(($res['status'] ?? '') === 'error', 'Must return error');
raceAssert(($res['message'] ?? '') === 'Игра не запущена', 'Message must be Игра не запущена');
raceAssert($pdo->rooms[1]['game_state'] === null, 'game_state must remain null');
echo "    -> PASS: game_action safely rejected when room not playing\n";

// -------------------------------------------------------------
// Test 10: action_start_game idempotency (concurrent start)
// -------------------------------------------------------------
echo "[*] Test 10: action_start_game idempotency when already playing\n";
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'IDEMP1',
        'host_user_id' => 101,
        'status' => 'playing',
        'game_type' => 'minesweeper_br',
        'game_state' => json_encode(['status' => 'playing', 'turnOrder' => [101]]),
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

ob_start();
action_start_game($pdo, ['id' => 101], ['game_name' => 'minesweeper_br']);
$out = ob_get_clean();
$res = json_decode($out, true);

raceAssert(($res['status'] ?? '') === 'ok', 'Must return status: ok');
$stateAfter = json_decode($pdo->rooms[1]['game_state'], true);
raceAssert($stateAfter['turnOrder'] === [101], 'State must be preserved, not overwritten');
echo "    -> PASS: start_game is idempotent noop\n";

// -------------------------------------------------------------
// Test 11: action_stop_game idempotency when already waiting
// -------------------------------------------------------------
echo "[*] Test 11: action_stop_game idempotency when already waiting\n";
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'IDEMP2',
        'host_user_id' => 101,
        'status' => 'waiting',
        'game_type' => 'lobby',
        'game_state' => null,
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

ob_start();
action_stop_game($pdo, ['id' => 101], []);
$out = ob_get_clean();
$res = json_decode($out, true);

raceAssert(($res['status'] ?? '') === 'ok', 'Must return status: ok');
echo "    -> PASS: stop_game is idempotent noop\n";

// -------------------------------------------------------------
// Test 12: Durak active match abort when participant leaves (regression test)
// -------------------------------------------------------------
echo "[*] Test 12: Durak participant leaves active match -> match aborted to lobby\n";
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'DURAK1',
        'host_user_id' => 101,
        'status' => 'playing',
        'game_type' => 'durak',
        'game_state' => json_encode(['phase' => 'attack']),
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 2, 'room_id' => 1, 'user_id' => 102, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

clearUserRooms($pdo, 102);

$roomAfter = $pdo->rooms[1];
raceAssert($roomAfter['status'] === 'waiting', 'Durak room must become waiting');
raceAssert($roomAfter['game_type'] === 'lobby', 'Durak room game_type must become lobby');
raceAssert($roomAfter['game_state'] === null, 'Durak room game_state must be null');
echo "    -> PASS: Durak active match aborted to lobby\n";

// -------------------------------------------------------------
// Test 13: Host of room A attempts to kick user who belongs ONLY to room B
// -------------------------------------------------------------
echo "[*] Test 13: Host of room A attempts to kick user belonging only to room B\n";
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'ROOMA',
        'host_user_id' => 101,
        'status' => 'waiting',
        'game_type' => 'lobby',
        'game_state' => null,
    ],
    2 => [
        'id' => 2,
        'room_code' => 'ROOMB',
        'host_user_id' => 201,
        'status' => 'playing',
        'game_type' => 'minesweeper_br',
        'game_state' => json_encode(['status' => 'playing', 'turnOrder' => [201, 202], 'currentTurnIndex' => 1]),
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 2, 'room_id' => 2, 'user_id' => 201, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 3, 'room_id' => 2, 'user_id' => 202, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$users[201] = ['id' => 201, 'is_bot' => 0];
$users[202] = ['id' => 202, 'is_bot' => 0];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

ob_start();
action_kick_player($pdo, ['id' => 101], ['target_id' => 202]);
$out = ob_get_clean();

// Room B must be completely untouched
$roomBAfter = $pdo->rooms[2];
$stateBAfter = json_decode($roomBAfter['game_state'], true);
raceAssert($roomBAfter['status'] === 'playing', 'Room B must remain playing');
raceAssert($stateBAfter['turnOrder'] === [201, 202], 'Room B turnOrder must not be altered');
$p202InB = array_values(array_filter($pdo->roomPlayers, fn($rp) => (int) $rp['room_id'] === 2 && (int) $rp['user_id'] === 202));
raceAssert(count($p202InB) === 1, 'User 202 must still be in room B');
echo "    -> PASS: Host of room A cannot kick user from room B; room B completely untouched\n";

// -------------------------------------------------------------
// Test 14: User belongs simultaneously to Room A and Room B -> kick from A does NOT affect B
// -------------------------------------------------------------
echo "[*] Test 14: User in both Room A and B -> kick from A leaves B completely intact\n";
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'ROOMA',
        'host_user_id' => 101,
        'status' => 'playing',
        'game_type' => 'minesweeper_br',
        'game_state' => json_encode(['status' => 'playing', 'turnOrder' => [101, 102], 'currentTurnIndex' => 1]),
    ],
    2 => [
        'id' => 2,
        'room_code' => 'ROOMB',
        'host_user_id' => 201,
        'status' => 'playing',
        'game_type' => 'spyfall',
        'game_state' => json_encode([
            'phase' => 'playing',
            'spy_id' => 201,
            'roles' => ['201' => 'Шпион', '102' => 'Актёр', '203' => 'Зритель'],
            'round_queue' => [201, 102, 203],
            'active_pair' => ['asker' => '201', 'answerer' => '102'],
        ]),
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 2, 'room_id' => 1, 'user_id' => 102, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 3, 'room_id' => 2, 'user_id' => 201, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 4, 'room_id' => 2, 'user_id' => 102, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 5, 'room_id' => 2, 'user_id' => 203, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$users[203] = ['id' => 203, 'is_bot' => 0];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

ob_start();
action_kick_player($pdo, ['id' => 101], ['target_id' => 102]);
$out = ob_get_clean();

// User 102 must be removed from Room A
$p102InA = array_values(array_filter($pdo->roomPlayers, fn($rp) => (int) $rp['room_id'] === 1 && (int) $rp['user_id'] === 102));
raceAssert(count($p102InA) === 0, 'User 102 must be removed from room A');
$stateAAfter = json_decode($pdo->rooms[1]['game_state'], true);
raceAssert($stateAAfter['turnOrder'] === [101], 'Room A turnOrder must be [101]');
raceAssert($stateAAfter['currentTurnIndex'] === 0, 'Room A turnIndex must point to 101');

// User 102 must STILL be in Room B, and Room B must be completely unaffected
$p102InB = array_values(array_filter($pdo->roomPlayers, fn($rp) => (int) $rp['room_id'] === 2 && (int) $rp['user_id'] === 102));
raceAssert(count($p102InB) === 1, 'User 102 must still be in room B');
$roomBAfter = $pdo->rooms[2];
$stateBAfter = json_decode($roomBAfter['game_state'], true);
raceAssert($roomBAfter['status'] === 'playing', 'Room B must remain playing');
raceAssert(isset($stateBAfter['roles']['102']), 'User 102 role in Room B must remain');
raceAssert(in_array(102, $stateBAfter['round_queue'], true), 'User 102 must still be in Room B round_queue');
echo "    -> PASS: User in both rooms kicked from A only; Room B completely unaffected\n";

// -------------------------------------------------------------
// Test 15: Voluntary leave clears all memberships across rooms
// -------------------------------------------------------------
echo "[*] Test 15: Voluntary leave (no onlyRoomId) cleans up all user memberships\n";
$rooms = [
    1 => [
        'id' => 1,
        'room_code' => 'LEAVE1',
        'host_user_id' => 101,
        'status' => 'waiting',
        'game_type' => 'lobby',
        'game_state' => null,
    ],
    2 => [
        'id' => 2,
        'room_code' => 'LEAVE2',
        'host_user_id' => 201,
        'status' => 'waiting',
        'game_type' => 'lobby',
        'game_state' => null,
    ],
];
$roomPlayers = [
    ['id' => 1, 'room_id' => 1, 'user_id' => 300, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 2, 'room_id' => 1, 'user_id' => 101, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 3, 'room_id' => 2, 'user_id' => 300, 'is_host' => 0, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
    ['id' => 4, 'room_id' => 2, 'user_id' => 201, 'is_host' => 1, 'is_bot' => 0, 'last_active' => date('Y-m-d H:i:s')],
];
$users[300] = ['id' => 300, 'is_bot' => 0];
$pdo = new LifecycleRacePdo($rooms, $roomPlayers, $users);

clearUserRooms($pdo, 300); // Voluntary leave without room filter

$remainingFor300 = array_values(array_filter($pdo->roomPlayers, fn($rp) => (int) $rp['user_id'] === 300));
raceAssert(empty($remainingFor300), 'Voluntary leave must clear all memberships of user 300');
echo "    -> PASS: Voluntary leave cleanly clears all user memberships\n";

// -------------------------------------------------------------
// Test 16: action_kick_player with invalid target_id (0 or negative) is safe noop
// -------------------------------------------------------------
echo "[*] Test 16: action_kick_player with invalid target_id\n";
ob_start();
action_kick_player($pdo, ['id' => 101], ['target_id' => 0]);
$out = ob_get_clean();
$res = json_decode($out, true);
raceAssert(($res['status'] ?? '') === 'ok', 'Invalid target kick must return status: ok');

ob_start();
action_kick_player($pdo, ['id' => 101], ['target_id' => 101]); // kick self
$out = ob_get_clean();
$res = json_decode($out, true);
raceAssert(($res['status'] ?? '') === 'ok', 'Self kick must be noop');
echo "    -> PASS: Invalid target and self-kick safely handled\n";

echo "\n>>> ALL 16 LIFECYCLE & CONCURRENCY TESTS PASSED <<<\n";

