<?php

require_once __DIR__ . '/../server/lib/TelegramLogger.php';
require_once __DIR__ . '/../server/lib/shared_helpers.php';
require_once __DIR__ . '/../server/lib/room_lifecycle.php';

class MinesweeperSecurityTestError extends Error
{
}

if (!function_exists('sendError')) {
    function sendError($message)
    {
        throw new MinesweeperSecurityTestError($message);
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

if (!function_exists('updateGameState')) {
    function updateGameState($roomId, $state)
    {
        global $pdo;
        $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")
            ->execute([json_encode($state), $roomId]);
    }
}

require_once __DIR__ . '/../server/games/minesweeper_br.php';
require_once __DIR__ . '/../server/actions/room.php';
require_once __DIR__ . '/../server/actions/game.php';

function msAssert($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException("Assertion failed: " . $message);
    }
}

class MsMockStmt
{
    private MsMockPdo $pdo;
    private string $sql;
    private array $result = [];

    public function __construct(MsMockPdo $pdo, string $sql)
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
            return array_map(static function ($row) {
                return is_array($row) ? array_values($row)[0] : $row;
            }, $this->result);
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

    public function rowCount(): int
    {
        return count($this->result);
    }
}

class MsMockPdo
{
    public array $room;
    public array $roomPlayers;
    public array $users;
    public array $gameHistory = [];
    public array $gameHistoryPlayers = [];
    public int $mutationCount = 0;
    public int $rollbackCount = 0;
    public int $commitCount = 0;
    private bool $inTransaction = false;

    public function __construct(array $room, array $roomPlayers, array $users = [])
    {
        $this->room = $room;
        $this->roomPlayers = array_map(static function ($rp) use ($room) {
            $rp['room_id'] = $room['id'];
            return $rp;
        }, $roomPlayers);
        $this->users = $users;
    }

    public function prepare(string $sql): MsMockStmt
    {
        return new MsMockStmt($this, $sql);
    }

    public function query(string $sql): MsMockStmt
    {
        $stmt = $this->prepare($sql);
        $stmt->execute();
        return $stmt;
    }

    public function beginTransaction(): void
    {
        $this->inTransaction = true;
    }

    public function commit(): void
    {
        $this->inTransaction = false;
        $this->commitCount++;
    }

    public function rollBack(): void
    {
        $this->inTransaction = false;
        $this->rollbackCount++;
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    public function lastInsertId(): int
    {
        return count($this->gameHistory);
    }

    public function executeSql(string $sql, array $params): array
    {
        if (str_contains($sql, 'SELECT r.*, rp.is_host FROM room_players rp JOIN rooms r ON r.id = rp.room_id WHERE rp.user_id = ?')) {
            $userId = (int) $params[0];
            $match = null;
            foreach ($this->roomPlayers as $rp) {
                if ((int) $rp['user_id'] === $userId && (int) $rp['room_id'] === (int) $this->room['id']) {
                    $match = $rp;
                    break;
                }
            }
            if (!$match) {
                return [];
            }
            $row = $this->room;
            $row['is_host'] = (int) ($match['is_host'] ?? 0);
            return [$row];
        }

        if (str_contains($sql, 'SELECT user_id FROM room_players WHERE room_id = ?')) {
            $roomId = (int) $params[0];
            return array_map(
                static fn($player) => ['user_id' => $player['user_id']],
                array_values(array_filter($this->roomPlayers, static fn($player) => (int) $player['room_id'] === $roomId))
            );
        }

        if (str_contains($sql, 'SELECT u.id, u.first_name, u.photo_url')) {
            return array_map(static function ($rp) {
                return [
                    'id' => $rp['user_id'],
                    'first_name' => 'User ' . $rp['user_id'],
                    'photo_url' => '',
                    'custom_name' => null,
                    'custom_avatar' => null,
                    'is_tester' => 0,
                    'hide_profile_badge' => 0,
                    'is_host' => $rp['is_host'] ?? 0,
                    'score' => 0,
                    'is_bot' => 0,
                    'bot_difficulty' => null,
                ];
            }, $this->roomPlayers);
        }

        if (str_contains($sql, 'SELECT * FROM rooms WHERE id = ?')) {
            return [$this->room];
        }

        if (str_contains($sql, 'UPDATE rooms SET game_state = ? WHERE id = ?')) {
            $this->mutationCount++;
            $this->room['game_state'] = $params[0];
            return [];
        }

        if (str_contains($sql, 'UPDATE room_players SET last_active = NOW()')) {
            return [];
        }

        if (str_contains($sql, 'SELECT game_id FROM user_favorites')) {
            return [];
        }

        if (str_contains($sql, 'SELECT type FROM notifications')) {
            return [];
        }

        if (str_contains($sql, 'SELECT type, payload, user_id, created_at FROM room_events')) {
            return [];
        }

        if (str_contains($sql, 'SELECT a.* FROM user_achievements')) {
            return [];
        }

        if (str_contains($sql, 'SELECT * FROM achievements')) {
            return [];
        }

        if (str_contains($sql, 'SELECT achievement_id FROM user_achievements')) {
            return [];
        }

        if (str_contains($sql, 'INSERT INTO game_history')) {
            $this->mutationCount++;
            $this->gameHistory[] = $params;
            return [];
        }

        if (str_contains($sql, 'SHOW COLUMNS FROM')) {
            return [['Field' => 'dummy']];
        }

        if (str_contains($sql, 'INSERT INTO game_history_players')) {
            $this->mutationCount++;
            $this->gameHistoryPlayers[] = $params;
            return [];
        }

        if (str_contains($sql, 'INSERT IGNORE INTO user_statistics') || str_contains($sql, 'UPDATE user_statistics') || str_contains($sql, 'INSERT INTO gamification_events')) {
            $this->mutationCount++;
            return [];
        }

        return [];
    }
}

function runGetState(MsMockPdo $pdo, array $user): array
{
    global $pdoInstance;
    $GLOBALS['pdo'] = $pdo;
    ob_start();
    action_get_state($pdo, $user, []);
    $output = ob_get_clean();
    $data = json_decode($output, true);
    msAssert(is_array($data), "get_state did not return valid JSON: $output");
    return $data;
}

function runGameAction(MsMockPdo $pdo, array $user, array $data): array
{
    $GLOBALS['pdo'] = $pdo;
    ob_start();
    action_game_action($pdo, $user, $data);
    $output = ob_get_clean();
    $res = json_decode($output, true);
    msAssert(is_array($res), "game_action did not return valid JSON: $output");
    return $res;
}

echo "Starting Minesweeper BR Security and Regression Tests...\n\n";

// ==========================================
// Test 1: Исходный $state не мутируется при вызове projection
// ==========================================
$sampleGrid = [0, 1, -1, 1, 0, 0, 0, 0, 0];
$rawState = [
    'status' => 'playing',
    'boardSize' => [3, 3],
    'mineCount' => 1,
    'grid' => $sampleGrid,
    'revealed' => [0 => 1],
    'flags' => [2 => 1],
];
$rawStateBackup = $rawState;
$projected = minesweeperBuildPlayerProjection($rawState, 1);

msAssert($rawState === $rawStateBackup, 'Test 1: minesweeperBuildPlayerProjection must NOT mutate original state');
msAssert($rawState['grid'][2] === -1, 'Test 1: original state retains unrevealed mine');
msAssert($projected['grid'][0] === 0, 'Test 1: revealed cell retains its value in projection');
msAssert($projected['grid'][1] === null, 'Test 1: unrevealed safe cell masked to null');
msAssert($projected['grid'][2] === null, 'Test 1: unrevealed mine masked to null');
echo "[PASS] Test 1: Immutability of original state confirmed\n";

// ==========================================
// Test 2: Начало игры (setup): поле ещё не сгенерировано (null), утечек нет
// ==========================================
$setupRoom = [
    'id' => 101,
    'room_code' => 'SETUP01',
    'host_user_id' => 1,
    'game_type' => 'minesweeper_br',
    'status' => 'playing',
    'game_state' => json_encode([
        'status' => 'setup',
        'grid' => null,
        'boardSize' => [9, 9],
        'mineCount' => 14,
        'revealed' => [],
        'flags' => [],
        'scores' => [1 => 0],
        'difficulty' => 'medium'
    ]),
];
$pdoSetup = new MsMockPdo($setupRoom, [['user_id' => 1, 'is_host' => 1]]);

// Check via get_state
$resGetStateSetup = runGetState($pdoSetup, ['id' => 1]);
$stateSetup = json_decode($resGetStateSetup['room']['game_state'], true);
msAssert($stateSetup['grid'] === null, 'Test 2: get_state in setup must return null grid');

// Host starts the match via game_action('start_game')
$resStart = runGameAction($pdoSetup, ['id' => 1], ['type' => 'start_game']);
msAssert(($resStart['status'] ?? null) === 'ok', 'Test 2: start_game must succeed');
msAssert(array_key_exists('grid', $resStart['state']) && $resStart['state']['grid'] === null, 'Test 2: start_game response must have grid=null before first move');
msAssert($resStart['state']['status'] === 'playing', 'Test 2: round enters playing status');
echo "[PASS] Test 2: Setup and ungenerated board leak-free\n";

// ==========================================
// Test 3: Первый ход (First Move) и get_state: после открытия клетки закрытые мины не появляются в ответе
// ==========================================
$pdoPlaying = $pdoSetup; // retains state where grid is null, status=playing, turnOrder=[1]
$resFirstMove = runGameAction($pdoPlaying, ['id' => 1], [
    'type' => 'reveal_cell',
    'index' => 12
]);
msAssert(($resFirstMove['status'] ?? null) === 'ok', 'Test 3: First reveal_cell move must succeed');
$firstMoveState = $resFirstMove['state'];
msAssert(is_array($firstMoveState['grid']), 'Test 3: First move must generate grid');
msAssert(isset($firstMoveState['revealed'][12]), 'Test 3: Cell 12 must be in revealed');

// In game_action response: verify that no unrevealed cells contain numbers or mines
foreach ($firstMoveState['grid'] as $idx => $val) {
    if (!isset($firstMoveState['revealed'][$idx])) {
        msAssert($val === null, "Test 3: game_action response leaked unrevealed cell $idx with value " . json_encode($val));
    } else {
        msAssert($val !== null, "Test 3: revealed cell $idx must retain its numeric value");
    }
}

// In DB: verify authoritative grid is stored with complete numbers and mines!
$dbState = json_decode($pdoPlaying->room['game_state'], true);
msAssert(is_array($dbState['grid']), 'Test 3: DB must store full grid');
$minesCountInDb = count(array_filter($dbState['grid'], fn($v) => $v === -1));
msAssert($minesCountInDb === 14, "Test 3: DB must store full mines (expected 14, found $minesCountInDb)");

// In get_state: verify get_state projection also masks unrevealed cells
$resGetStatePlaying = runGetState($pdoPlaying, ['id' => 1]);
$stateFromGetState = json_decode($resGetStatePlaying['room']['game_state'], true);
foreach ($stateFromGetState['grid'] as $idx => $val) {
    if (!isset($stateFromGetState['revealed'][$idx])) {
        msAssert($val === null, "Test 3: get_state response leaked unrevealed cell $idx with value " . json_encode($val));
    } else {
        msAssert($val !== null, "Test 3: get_state revealed cell $idx must retain numeric value");
    }
}
echo "[PASS] Test 3: First move and get_state properly mask closed cells\n";

// ==========================================
// Test 4: Флаги: установка и снятие флага работают по правилам и не раскрывают содержимое клетки
// ==========================================
// Find an unrevealed cell to flag
$unrevealedIdx = null;
foreach ($dbState['grid'] as $idx => $val) {
    if (!isset($dbState['revealed'][$idx])) {
        $unrevealedIdx = $idx;
        break;
    }
}
msAssert($unrevealedIdx !== null, 'Test 4: Must find unrevealed cell');

// Place flag
$resFlag = runGameAction($pdoPlaying, ['id' => 1], [
    'type' => 'toggle_flag',
    'index' => $unrevealedIdx
]);
msAssert(($resFlag['status'] ?? null) === 'ok', 'Test 4: toggle_flag must succeed');
msAssert(isset($resFlag['state']['flags'][$unrevealedIdx]), 'Test 4: Cell must be flagged in response');
msAssert($resFlag['state']['grid'][$unrevealedIdx] === null, 'Test 4: Flagged cell must remain null in projection');

// Verify DB also holds flag but full grid
$dbStateAfterFlag = json_decode($pdoPlaying->room['game_state'], true);
msAssert(isset($dbStateAfterFlag['flags'][$unrevealedIdx]), 'Test 4: Flag must be persisted in DB');
msAssert($dbStateAfterFlag['grid'][$unrevealedIdx] !== null, 'Test 4: DB must keep real grid value under flag');

// Remove flag
$resUnflag = runGameAction($pdoPlaying, ['id' => 1], [
    'type' => 'toggle_flag',
    'index' => $unrevealedIdx
]);
msAssert(($resUnflag['status'] ?? null) === 'ok', 'Test 4: Remove flag must succeed');
msAssert(!isset($resUnflag['state']['flags'][$unrevealedIdx]), 'Test 4: Flag must be removed in response');
msAssert($resUnflag['state']['grid'][$unrevealedIdx] === null, 'Test 4: Unflagged cell must remain null in projection');
echo "[PASS] Test 4: Flags toggle correctly without leaking cell values\n";

// ==========================================
// Test 5: Аккорд (chord): безопасное раскрытие и отсутствие утечек
// ==========================================
// Create a predictable controlled board:
// Row 0: 0, 1, -1 (mine at 2)
// Row 1: 0, 1,  1
// Row 2: 0, 0,  0
$smallControlledGrid = [
    0, 1, -1,
    0, 1,  1,
    0, 0,  0
];
$chordControlledRoom = [
    'id' => 105,
    'room_code' => 'CHORD05',
    'host_user_id' => 1,
    'game_type' => 'minesweeper_br',
    'status' => 'playing',
    'game_state' => json_encode([
        'status' => 'playing',
        'grid' => $smallControlledGrid,
        'boardSize' => [3, 3],
        'mineCount' => 1,
        'safeCellsRemaining' => 6, // 8 safe cells - 2 opened = 6
        'revealed' => [0 => 1, 4 => 1], // Cell 4 is value 1
        'flags' => [2 => 1], // Flag placed on the mine (cell 2)
        'turnOrder' => [1],
        'currentTurnIndex' => 0,
        'scores' => [1 => 20],
        'stunned' => [1 => 0],
        'history' => []
    ]),
];
$pdoChord = new MsMockPdo($chordControlledRoom, [['user_id' => 1, 'is_host' => 1]]);

// Cell 4 has value 1 and 1 flag adjacent (cell 2). Performing chord on cell 4 should open safe neighbors!
$resChord = runGameAction($pdoChord, ['id' => 1], [
    'type' => 'chord',
    'index' => 4
]);
msAssert(($resChord['status'] ?? null) === 'ok', 'Test 5: Chord action must succeed');
$chordState = $resChord['state'];

// Verify chord opened the remaining safe neighbors (e.g. 1, 3, 5, 6, 7, 8)
msAssert(isset($chordState['revealed'][1]), 'Test 5: Chord opened cell 1');
msAssert(isset($chordState['revealed'][5]), 'Test 5: Chord opened cell 5');

// In DB: full state
$dbChordState = json_decode($pdoChord->room['game_state'], true);
msAssert($dbChordState['grid'][2] === -1, 'Test 5: Mine retained in DB');
echo "[PASS] Test 5: Chord operation preserves safe projection\n";

// ==========================================
// Test 6: Одиночный режим (Solo Mode): попадание на мину приводит к finished и показывает все мины
// ==========================================
$soloMineRoom = [
    'id' => 106,
    'room_code' => 'SOLO06',
    'host_user_id' => 1,
    'game_type' => 'minesweeper_br',
    'status' => 'playing',
    'game_state' => json_encode([
        'status' => 'playing',
        'grid' => $smallControlledGrid, // mine at cell 2
        'boardSize' => [3, 3],
        'mineCount' => 1,
        'safeCellsRemaining' => 7,
        'revealed' => [0 => 1],
        'flags' => [],
        'turnOrder' => [1], // Solo: only player 1
        'currentTurnIndex' => 0,
        'scores' => [1 => 50],
        'stunned' => [1 => 0],
        'history' => []
    ]),
];
$pdoSolo = new MsMockPdo($soloMineRoom, [['user_id' => 1, 'is_host' => 1]]);

// Player 1 clicks cell 2 (mine)
$resHitMineSolo = runGameAction($pdoSolo, ['id' => 1], [
    'type' => 'reveal_cell',
    'index' => 2
]);
msAssert(($resHitMineSolo['status'] ?? null) === 'ok', 'Test 6: Mine hit processed');
$soloEndState = $resHitMineSolo['state'];
msAssert($soloEndState['status'] === 'finished', 'Test 6: Solo mode mine hit must immediately transition to finished');
msAssert(isset($soloEndState['gameResults']), 'Test 6: gameResults must be generated');

// When status=finished, full grid must be present in response so frontend can render dimmed mines!
msAssert($soloEndState['grid'][2] === -1, 'Test 6: Hit mine present in finished response');
msAssert(count($soloEndState['grid']) === 9, 'Test 6: Full grid present for finished game overlay');

// Verify get_state on finished room also returns full grid for results screen
$resGetStateFinished = runGetState($pdoSolo, ['id' => 1]);
$stateFinishedGet = json_decode($resGetStateFinished['room']['game_state'], true);
msAssert($stateFinishedGet['status'] === 'finished', 'Test 6: get_state reports finished');
msAssert($stateFinishedGet['grid'][2] === -1, 'Test 6: get_state includes mine positions on finish');
echo "[PASS] Test 6: Solo mode game-over correctly reveals finished board\n";

// ==========================================
// Test 7: Многопользовательский режим (Multiplayer): попадание на мину раскрывает ТОЛЬКО эту мину, остальные закрыты!
// ==========================================
$multiMineGrid = [
    -1,  1,  0,
     2,  2,  0,
    -1,  1,  0
]; // Mines at cell 0 and cell 6!
$multiRoom = [
    'id' => 107,
    'room_code' => 'MULTI07',
    'host_user_id' => 1,
    'game_type' => 'minesweeper_br',
    'status' => 'playing',
    'game_state' => json_encode([
        'status' => 'playing',
        'grid' => $multiMineGrid,
        'boardSize' => [3, 3],
        'mineCount' => 2,
        'safeCellsRemaining' => 7,
        'revealed' => [2 => 1], // cell 2 is opened
        'flags' => [],
        'turnOrder' => [1, 2], // Multiplayer: player 1 and player 2
        'currentTurnIndex' => 0, // Player 1's turn
        'scores' => [1 => 10, 2 => 0],
        'stunned' => [1 => 0, 2 => 0],
        'history' => []
    ]),
];
$pdoMulti = new MsMockPdo($multiRoom, [
    ['user_id' => 1, 'is_host' => 1],
    ['user_id' => 2, 'is_host' => 0]
]);

// Player 1 hits mine at cell 0!
$resMultiHit = runGameAction($pdoMulti, ['id' => 1], [
    'type' => 'reveal_cell',
    'index' => 0
]);
msAssert(($resMultiHit['status'] ?? null) === 'ok', 'Test 7: Multiplayer mine hit processed');
$multiState = $resMultiHit['state'];

// Game is NOT finished: multiplayer continues, player 1 is stunned, turn advances to player 2
msAssert($multiState['status'] === 'playing', 'Test 7: Multiplayer game must remain playing');
msAssert($multiState['currentTurnIndex'] === 1, 'Test 7: Turn must advance to player 2');
msAssert($multiState['stunned'][1] === 1, 'Test 7: Player 1 must be stunned');

// Security check: cell 0 is hit, so cell 0 is revealed as -1. BUT cell 6 (the other mine) MUST BE NULL!
msAssert($multiState['grid'][0] === -1, 'Test 7: Hit mine 0 must be revealed');
msAssert($multiState['grid'][6] === null, 'Test 7: UNHIT MINE 6 MUST REMAIN HIDDEN (NULL)!');
msAssert($multiState['grid'][1] === null, 'Test 7: Unrevealed safe cell 1 must remain null');

// Both Player 1 and Player 2 polling get_state receive identical protected state
$resP1Get = runGetState($pdoMulti, ['id' => 1]);
$stateP1 = json_decode($resP1Get['room']['game_state'], true);
msAssert($stateP1['grid'][0] === -1, 'Test 7: Player 1 sees opened mine');
msAssert($stateP1['grid'][6] === null, 'Test 7: Player 1 does not see secret mine 6');

$resP2Get = runGetState($pdoMulti, ['id' => 2]);
$stateP2 = json_decode($resP2Get['room']['game_state'], true);
msAssert($stateP2['grid'][0] === -1, 'Test 7: Player 2 sees opened mine');
msAssert($stateP2['grid'][6] === null, 'Test 7: Player 2 does not see secret mine 6');
echo "[PASS] Test 7: Multiplayer mine hit reveals only hit mine; secret mines remain hidden\n";

// ==========================================
// Test 8: Завершение игры победой (Victory): открыты все безопасные клетки
// ==========================================
$victoryRoom = [
    'id' => 108,
    'room_code' => 'VICT08',
    'host_user_id' => 1,
    'game_type' => 'minesweeper_br',
    'status' => 'playing',
    'game_state' => json_encode([
        'status' => 'playing',
        'grid' => [0, 1, -1, 0, 1, 1, 0, 0, 0], // mine at 2
        'boardSize' => [3, 3],
        'mineCount' => 1,
        'safeCellsRemaining' => 1, // Only 1 safe cell left (cell 5)
        'revealed' => [0 => 1, 1 => 1, 3 => 1, 4 => 1, 6 => 1, 7 => 1, 8 => 1],
        'flags' => [2 => 1],
        'turnOrder' => [1],
        'currentTurnIndex' => 0,
        'scores' => [1 => 70],
        'stunned' => [1 => 0],
        'history' => []
    ]),
];
$pdoVictory = new MsMockPdo($victoryRoom, [['user_id' => 1, 'is_host' => 1]]);

// Reveal the last safe cell (cell 5)
$resVictory = runGameAction($pdoVictory, ['id' => 1], [
    'type' => 'reveal_cell',
    'index' => 5
]);
msAssert(($resVictory['status'] ?? null) === 'ok', 'Test 8: Final cell reveal must succeed');
$victoryState = $resVictory['state'];
msAssert($victoryState['status'] === 'finished', 'Test 8: Status must transition to finished on victory');
msAssert($victoryState['safeCellsRemaining'] === 0, 'Test 8: 0 safe cells remaining');
msAssert(isset($victoryState['gameResults']), 'Test 8: gameResults present');
msAssert($victoryState['grid'][2] === -1, 'Test 8: Unrevealed mine revealed for final results overlay');
echo "[PASS] Test 8: Victory state correctly finalizes and provides end results\n";

// ==========================================
// Test 9: Изоляция: другие игры (Durak) не затронуты
// ==========================================
exec('php ' . escapeshellarg(__DIR__ . '/durak_actions_test.php'), $durakOut, $durakExit);
msAssert($durakExit === 0, 'Test 9: durak_actions_test.php must pass cleanly: ' . implode("\n", $durakOut));
echo "[PASS] Test 9: Durak and other games completely unaffected\n";

// ==========================================
// Test 10: Регрессия: серверный цикл Сапёра продолжает корректно оперировать полным состоянием
// ==========================================
// Check that after multiple turns, DB always has the complete unmasked grid
$fullGridFromDb = json_decode($pdoPlaying->room['game_state'], true)['grid'];
$nonNullCells = count(array_filter($fullGridFromDb, fn($v) => $v !== null));
msAssert($nonNullCells === count($fullGridFromDb), 'Test 10: Authoritative DB grid must never contain masked nulls');
echo "[PASS] Test 10: Authoritative full grid permanently maintained on server\n";

echo "\nAll 10 Minesweeper BR security and regression tests PASSED successfully!\n";
