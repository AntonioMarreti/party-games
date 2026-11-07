<?php

require_once __DIR__ . '/../server/lib/TelegramLogger.php';
require_once __DIR__ . '/../server/lib/shared_helpers.php';
require_once __DIR__ . '/../server/lib/room_lifecycle.php';

class SpyfallTimerTestError extends Error {}

if (!function_exists('sendError')) {
    function sendError($message) {
        throw new SpyfallTimerTestError($message);
    }
}

if (!function_exists('getRoom')) {
    function getRoom($userId) {
        global $pdo;
        $stmt = $pdo->prepare("SELECT r.*, rp.is_host FROM room_players rp JOIN rooms r ON r.id = rp.room_id WHERE rp.user_id = ? ORDER BY rp.id DESC LIMIT 1");
        $stmt->execute([$userId]);
        return $stmt->fetch();
    }
}

if (!function_exists('updateGameState')) {
    function updateGameState($roomId, $state) {
        global $pdo;
        $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")
            ->execute([json_encode($state), $roomId]);
    }
}

require_once __DIR__ . '/../server/games/spyfall.php';
require_once __DIR__ . '/../server/actions/room.php';
require_once __DIR__ . '/../server/actions/game.php';

function spyAssert($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException("Assertion failed: " . $message);
    }
}

class SpyMockStmt {
    private SpyMockPdo $pdo;
    private string $sql;
    private array $result = [];

    public function __construct(SpyMockPdo $pdo, string $sql) {
        $this->pdo = $pdo;
        $this->sql = trim(preg_replace('/\s+/', ' ', $sql));
    }

    public function execute(array $params = []): bool {
        $this->result = $this->pdo->executeSql($this->sql, $params);
        return true;
    }

    public function fetch() {
        return $this->result[0] ?? false;
    }

    public function fetchAll($mode = null): array {
        if ($mode === PDO::FETCH_COLUMN) {
            return array_map(static function ($row) {
                return is_array($row) ? array_values($row)[0] : $row;
            }, $this->result);
        }
        return $this->result;
    }

    public function fetchColumn(int $column = 0) {
        $row = $this->result[0] ?? null;
        if (!is_array($row)) {
            return $row;
        }
        $values = array_values($row);
        return $values[$column] ?? false;
    }

    public function rowCount(): int {
        return count($this->result);
    }
}

class SpyMockPdo {
    public array $room = [];
    public array $roomPlayers = [];
    public array $users = [];
    public array $gameHistory = [];
    public array $gameHistoryPlayers = [];
    public array $userStats = [];
    private bool $inTransaction = false;

    public function beginTransaction(): bool {
        $this->inTransaction = true;
        return true;
    }

    public function commit(): bool {
        $this->inTransaction = false;
        return true;
    }

    public function rollBack(): bool {
        $this->inTransaction = false;
        return true;
    }

    public function inTransaction(): bool {
        return $this->inTransaction;
    }

    public function prepare(string $sql): SpyMockStmt {
        return new SpyMockStmt($this, $sql);
    }

    public function query(string $sql): SpyMockStmt {
        $stmt = $this->prepare($sql);
        $stmt->execute([]);
        return $stmt;
    }

    public function lastInsertId(): int {
        return count($this->gameHistory);
    }

    public function executeSql(string $sql, array $params): array {
        if (str_contains($sql, 'SELECT * FROM achievements') || str_contains($sql, 'SELECT achievement_id FROM user_achievements') || str_contains($sql, 'SELECT * FROM user_notifications') || str_contains($sql, 'SELECT * FROM game_events') || str_contains($sql, 'SELECT favorite_user_id FROM user_favorites')) {
            return [];
        }

        if (str_contains($sql, 'SELECT COUNT(*) FROM room_players WHERE room_id = ?')) {
            $roomId = (int) $params[0];
            $count = count(array_filter($this->roomPlayers, fn($rp) => (int)$rp['room_id'] === $roomId));
            return [['count' => $count]];
        }

        if (str_contains($sql, 'SELECT user_id FROM room_players WHERE room_id = ?')) {
            $roomId = (int) $params[0];
            $matched = array_values(array_filter($this->roomPlayers, fn($rp) => (int)$rp['room_id'] === $roomId));
            return array_map(fn($rp) => ['user_id' => $rp['user_id']], $matched);
        }

        if (str_contains($sql, 'SELECT r.*, rp.is_host FROM room_players rp JOIN rooms r')) {
            $userId = (int) $params[0];
            foreach ($this->roomPlayers as $rp) {
                if ((int)$rp['user_id'] === $userId && (int)$rp['room_id'] === (int)$this->room['id']) {
                    $row = $this->room;
                    $row['is_host'] = (int)($rp['is_host'] ?? 0);
                    return [$row];
                }
            }
            return [];
        }

        if (str_contains($sql, 'SELECT rp.*, u.username, u.first_name')) {
            $roomId = (int) $params[0];
            $res = [];
            foreach ($this->roomPlayers as $rp) {
                if ((int)$rp['room_id'] === $roomId) {
                    $u = $this->users[$rp['user_id']] ?? ['username' => 'user' . $rp['user_id'], 'first_name' => 'User ' . $rp['user_id']];
                    $res[] = array_merge($rp, $u);
                }
            }
            return $res;
        }

        if (str_contains($sql, 'UPDATE rooms SET game_state = ? WHERE id = ?')) {
            $this->room['game_state'] = $params[0];
            return [];
        }

        if (str_contains($sql, 'INSERT INTO game_history_players')) {
            $this->gameHistoryPlayers[] = $params;
            return [];
        }

        if (str_contains($sql, 'INSERT INTO game_history')) {
            $this->gameHistory[] = $params;
            return [];
        }

        if (str_contains($sql, 'UPDATE users SET')) {
            return [];
        }

        if (str_contains($sql, 'SHOW COLUMNS FROM')) {
            return [['Field' => 'dummy']];
        }

        if (str_contains($sql, 'SELECT * FROM user_statistics WHERE user_id = ?')) {
            $uid = (int) $params[0];
            return isset($this->userStats[$uid]) ? [$this->userStats[$uid]] : [];
        }

        if (str_contains($sql, 'SELECT id, COALESCE')) {
            return array_map(fn($u) => [
                'id' => $u['id'],
                'display_name' => $u['first_name'] ?? ('User ' . $u['id'])
            ], $this->users);
        }

        return [];
    }
}

function createSpyfallTestEnvironment(): array {
    $pdo = new SpyMockPdo();
    $GLOBALS['pdo'] = $pdo;

    $pdo->room = [
        'id' => 10,
        'room_code' => 'SPY42',
        'host_id' => 1,
        'host_user_id' => 1,
        'is_host' => 1,
        'game_type' => 'spyfall',
        'game_state' => json_encode(getInitialState())
    ];

    $pdo->roomPlayers = [
        ['id' => 1, 'room_id' => 10, 'user_id' => 1, 'is_host' => 1],
        ['id' => 2, 'room_id' => 10, 'user_id' => 2, 'is_host' => 0],
        ['id' => 3, 'room_id' => 10, 'user_id' => 3, 'is_host' => 0],
    ];

    $pdo->users = [
        1 => ['id' => 1, 'username' => 'host_user', 'first_name' => 'Host'],
        2 => ['id' => 2, 'username' => 'player_two', 'first_name' => 'Player2'],
        3 => ['id' => 3, 'username' => 'player_three', 'first_name' => 'Player3'],
    ];

    $getRoom = function($userId = 1) use ($pdo) {
        $r = $pdo->room;
        $r['is_host'] = ($userId === 1) ? 1 : 0;
        return $r;
    };

    return [$pdo, $getRoom, ['id' => 1], ['id' => 2], ['id' => 3]];
}

echo "Starting Spyfall Timer Security and Regression Tests...\n\n";

// --- TEST 1: Начало раунда: сервер устанавливает корректный end_time ---
{
    [$pdo, $getRoom, $host, $p2, $p3] = createSpyfallTestEnvironment();
    $res = handleGameAction($pdo, $getRoom(1), $host, ['type' => 'start_game']);
    spyAssert(($res['status'] ?? '') === 'ok', "Test 1: start_game must succeed");
    
    $state = json_decode($pdo->room['game_state'], true);
    spyAssert($state['phase'] === 'playing', "Test 1: phase must be 'playing'");
    spyAssert(!empty($state['end_time']), "Test 1: end_time must be set");
    spyAssert($state['end_time'] === $state['start_time'] + ($state['time_limit'] * 60), "Test 1: end_time must equal start_time + time_limit * 60");
    spyAssert($state['winner'] === null, "Test 1: winner must be null at start");
    spyAssert($state['stats_recorded'] === false, "Test 1: stats_recorded must be false at start");
    echo "[PASS] Test 1: Round start sets authoritative end_time\n";
}

// --- TEST 2: Досрочный end_time: запрос отклоняется, раунд продолжается ---
{
    [$pdo, $getRoom, $host, $p2, $p3] = createSpyfallTestEnvironment();
    handleGameAction($pdo, $getRoom(1), $host, ['type' => 'start_game']);
    
    // Simulate non-host or host sending premature end_time (time_limit is 8 minutes into future)
    $res = handleGameAction($pdo, $getRoom(2), $p2, ['type' => 'end_time']);
    spyAssert(($res['status'] ?? '') === 'error', "Test 2: premature end_time must return error");
    spyAssert(str_contains($res['message'], 'не истекло'), "Test 2: error message must indicate time has not elapsed");

    $state = json_decode($pdo->room['game_state'], true);
    spyAssert($state['phase'] === 'playing', "Test 2: phase must remain 'playing'");
    spyAssert($state['winner'] === null, "Test 2: winner must remain null");
    spyAssert(count($pdo->gameHistory) === 0, "Test 2: no stats should be recorded");
    echo "[PASS] Test 2: Premature end_time rejected, round continues\n";
}

// --- TEST 3: Запрос за 1 секунду до окончания таймера: не завершает раунд ---
{
    [$pdo, $getRoom, $host, $p2, $p3] = createSpyfallTestEnvironment();
    handleGameAction($pdo, $getRoom(1), $host, ['type' => 'start_game']);
    
    // Manually set end_time to exactly 1 second in future
    $state = json_decode($pdo->room['game_state'], true);
    $state['end_time'] = time() + 1;
    $pdo->room['game_state'] = json_encode($state);

    $res = handleGameAction($pdo, $getRoom(1), $host, ['type' => 'end_time']);
    spyAssert(($res['status'] ?? '') === 'error', "Test 3: end_time at T = end_time - 1 must return error");
    
    $state = json_decode($pdo->room['game_state'], true);
    spyAssert($state['phase'] === 'playing', "Test 3: phase must still be 'playing'");
    spyAssert($state['winner'] === null, "Test 3: winner must still be null");
    spyAssert(count($pdo->gameHistory) === 0, "Test 3: no stats recorded");
    echo "[PASS] Test 3: Request 1 second before end_time is rejected\n";
}

// --- TEST 4: Запрос ровно в момент истечения таймера: корректно завершает раунд ---
{
    [$pdo, $getRoom, $host, $p2, $p3] = createSpyfallTestEnvironment();
    handleGameAction($pdo, $getRoom(1), $host, ['type' => 'start_game']);
    
    // Set end_time to exactly now
    $state = json_decode($pdo->room['game_state'], true);
    $state['end_time'] = time();
    $pdo->room['game_state'] = json_encode($state);

    $res = handleGameAction($pdo, $getRoom(1), $host, ['type' => 'end_time']);
    spyAssert(($res['status'] ?? '') === 'ok', "Test 4: end_time at T = end_time must succeed");
    
    $state = json_decode($pdo->room['game_state'], true);
    spyAssert($state['phase'] === 'results', "Test 4: phase must transition to 'results'");
    spyAssert($state['winner'] === 'spy', "Test 4: winner must be 'spy'");
    spyAssert($state['stats_recorded'] === true, "Test 4: stats_recorded must be true");
    spyAssert(count($pdo->gameHistory) === 1, "Test 4: exactly 1 game history entry recorded");
    echo "[PASS] Test 4: Request exactly at expiration cleanly finishes round with spy victory\n";
}

// --- TEST 5: Запрос после окончания таймера: победа шпиона фиксируется ---
{
    [$pdo, $getRoom, $host, $p2, $p3] = createSpyfallTestEnvironment();
    handleGameAction($pdo, $getRoom(1), $host, ['type' => 'start_game']);
    
    // Set end_time to past (e.g. 30 seconds ago)
    $state = json_decode($pdo->room['game_state'], true);
    $state['end_time'] = time() - 30;
    $pdo->room['game_state'] = json_encode($state);

    $res = handleGameAction($pdo, $getRoom(3), $p3, ['type' => 'end_time']);
    spyAssert(($res['status'] ?? '') === 'ok', "Test 5: end_time at T > end_time must succeed");
    
    $state = json_decode($pdo->room['game_state'], true);
    spyAssert($state['phase'] === 'results', "Test 5: phase must be 'results'");
    spyAssert($state['winner'] === 'spy', "Test 5: winner must be 'spy'");
    echo "[PASS] Test 5: Request after expiration records spy win\n";
}

// --- TEST 6: Повторный запрос: статистика не начисляется повторно ---
{
    [$pdo, $getRoom, $host, $p2, $p3] = createSpyfallTestEnvironment();
    handleGameAction($pdo, $getRoom(1), $host, ['type' => 'start_game']);
    
    $state = json_decode($pdo->room['game_state'], true);
    $state['end_time'] = time() - 5;
    $pdo->room['game_state'] = json_encode($state);

    // First completion
    $res1 = handleGameAction($pdo, $getRoom(1), $host, ['type' => 'end_time']);
    spyAssert(($res1['status'] ?? '') === 'ok', "Test 6: first call succeeds");
    spyAssert(count($pdo->gameHistory) === 1, "Test 6: 1 history record");

    // Second completion attempt
    $res2 = handleGameAction($pdo, $getRoom(1), $host, ['type' => 'end_time']);
    spyAssert(($res2['status'] ?? '') === 'error', "Test 6: repeated end_time must be rejected");
    spyAssert(count($pdo->gameHistory) === 1, "Test 6: stats must NOT be recorded twice");

    // Third attempt from another player
    $res3 = handleGameAction($pdo, $getRoom(2), $p2, ['type' => 'end_time']);
    spyAssert(($res3['status'] ?? '') === 'error', "Test 6: repeated end_time from another player must be rejected");
    spyAssert(count($pdo->gameHistory) === 1, "Test 6: stats count still 1");
    echo "[PASS] Test 6: Duplicate end_time requests rejected and never duplicate stats\n";
}

// --- TEST 7: Уже завершённый раунд: победитель не изменяется ---
{
    [$pdo, $getRoom, $host, $p2, $p3] = createSpyfallTestEnvironment();
    handleGameAction($pdo, $getRoom(1), $host, ['type' => 'start_game']);
    
    $state = json_decode($pdo->room['game_state'], true);
    $spyId = (int) $state['spy_id'];
    
    // Simulate locals successfully voting out the spy
    $voters = array_values(array_filter([1, 2, 3], fn($id) => $id !== $spyId));
    handleGameAction($pdo, $getRoom($voters[0]), ['id' => $voters[0]], ['type' => 'vote_spy', 'target_id' => $spyId]);
    handleGameAction($pdo, $getRoom($voters[1]), ['id' => $voters[1]], ['type' => 'vote_spy', 'target_id' => $spyId]);

    $stateAfterVote = json_decode($pdo->room['game_state'], true);
    spyAssert($stateAfterVote['phase'] === 'results', "Test 7: phase must be results after voting");
    spyAssert($stateAfterVote['winner'] === 'locals', "Test 7: locals must be winners");
    $historyCount = count($pdo->gameHistory);
    spyAssert($historyCount === 1, "Test 7: stats recorded for locals win");

    // Now attempt to send end_time
    $res = handleGameAction($pdo, $getRoom(1), $host, ['type' => 'end_time']);
    spyAssert(($res['status'] ?? '') === 'error', "Test 7: end_time after round finish must return error");
    
    $stateFinal = json_decode($pdo->room['game_state'], true);
    spyAssert($stateFinal['winner'] === 'locals', "Test 7: winner must REMAIN 'locals' and not be overwritten to 'spy'");
    spyAssert(count($pdo->gameHistory) === $historyCount, "Test 7: stats count must not increase");
    echo "[PASS] Test 7: Finished round winner remains intact; cannot be hijacked by end_time\n";
}

// --- TEST 8: Голосование и угадывание локации продолжают работать по существующим правилам ---
{
    // Test 8a: Spy guesses location correctly -> Spy wins
    [$pdo, $getRoom, $host, $p2, $p3] = createSpyfallTestEnvironment();
    handleGameAction($pdo, $getRoom(1), $host, ['type' => 'start_game']);
    $state = json_decode($pdo->room['game_state'], true);
    $spyId = (int)$state['spy_id'];
    $loc = $state['location'];

    $res = handleGameAction($pdo, $getRoom($spyId), ['id' => $spyId], ['type' => 'guess_location', 'guess' => $loc]);
    spyAssert(($res['status'] ?? '') === 'ok', "Test 8a: spy guessing correct location succeeds");
    $state = json_decode($pdo->room['game_state'], true);
    spyAssert($state['winner'] === 'spy', "Test 8a: spy must win");

    // Test 8b: Spy guesses wrong -> Locals win
    [$pdo, $getRoom, $host, $p2, $p3] = createSpyfallTestEnvironment();
    handleGameAction($pdo, $getRoom(1), $host, ['type' => 'start_game']);
    $state = json_decode($pdo->room['game_state'], true);
    $spyId = (int)$state['spy_id'];

    $res = handleGameAction($pdo, $getRoom($spyId), ['id' => $spyId], ['type' => 'guess_location', 'guess' => 'WrongLocationXYZ']);
    spyAssert(($res['status'] ?? '') === 'ok', "Test 8b: spy guessing wrong location succeeds");
    $state = json_decode($pdo->room['game_state'], true);
    spyAssert($state['winner'] === 'locals', "Test 8b: locals must win when spy guesses wrong");
    echo "[PASS] Test 8: Voting and location guessing continue to operate normally\n";
}

// --- TEST 9: Мультиплеер: состояние корректно отражается у остальных игроков ---
{
    [$pdo, $getRoom, $host, $p2, $p3] = createSpyfallTestEnvironment();
    handleGameAction($pdo, $getRoom(1), $host, ['type' => 'start_game']);
    $state = json_decode($pdo->room['game_state'], true);
    $spyId = (int)$state['spy_id'];
    $localId = ($spyId === 1) ? 2 : 1;

    // Check action_get_state sanitization during 'playing' phase:
    // Spy view
    ob_start();
    action_get_state($pdo, ['id' => $spyId], ['room_id' => 10]);
    $spyJson = ob_get_clean();
    $spyData = json_decode($spyJson, true);
    $spyState = json_decode($spyData['room']['game_state'], true);
    spyAssert($spyState['location'] === '???', "Test 9: spy must not see location");

    // Local view
    ob_start();
    action_get_state($pdo, ['id' => $localId], ['room_id' => 10]);
    $localJson = ob_get_clean();
    $localData = json_decode($localJson, true);
    $localState = json_decode($localData['room']['game_state'], true);
    spyAssert(!isset($localState['spy_id']), "Test 9: locals must not see spy_id");
    spyAssert($localState['location'] !== '???', "Test 9: locals must see true location");

    // Now timer expires and finish happens
    $state['end_time'] = time() - 1;
    $pdo->room['game_state'] = json_encode($state);
    handleGameAction($pdo, $getRoom(1), $host, ['type' => 'end_time']);

    // Check action_get_state after 'results' phase:
    ob_start();
    action_get_state($pdo, ['id' => $localId], ['room_id' => 10]);
    $resJson = ob_get_clean();
    $resData = json_decode($resJson, true);
    $finalState = json_decode($resData['room']['game_state'], true);
    spyAssert($finalState['phase'] === 'results', "Test 9: both players see phase=results");
    spyAssert($finalState['winner'] === 'spy', "Test 9: both players see winner=spy");
    spyAssert(isset($finalState['spy_id']), "Test 9: spy_id is revealed on results");
    echo "[PASS] Test 9: Multiplayer state projection and transition reflect accurately\n";
}

// --- TEST 10: Регрессии: проверка Сапёра и статистики ---
{
    // Execute isolated subprocess tests for Minesweeper and Durak
    exec('php ' . escapeshellarg(__DIR__ . '/minesweeper_security_test.php') . ' 2>&1', $outMs, $codeMs);
    spyAssert($codeMs === 0, "Test 10: minesweeper_security_test must pass (output: " . implode("\n", $outMs) . ")");

    exec('php ' . escapeshellarg(__DIR__ . '/stats_game_finished_test.php') . ' 2>&1', $outStats, $codeStats);
    spyAssert($codeStats === 0, "Test 10: stats_game_finished_test must pass (output: " . implode("\n", $outStats) . ")");

    exec('node ' . escapeshellarg(__DIR__ . '/post_game_provider_coverage_batch3_spyfall_smoke.js') . ' 2>&1', $outJs, $codeJs);
    spyAssert($codeJs === 0, "Test 10: post_game_provider_coverage_batch3_spyfall_smoke must pass (output: " . implode("\n", $outJs) . ")");

    echo "[PASS] Test 10: Regressions verified; Minesweeper, Durak, stats, and Spyfall UI smoke remain fully intact\n";
}

echo "\nAll 10 Spyfall timer security and regression tests PASSED successfully!\n";
