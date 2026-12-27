<?php

require_once __DIR__ . '/../server/lib/TelegramLogger.php';
require_once __DIR__ . '/../server/lib/room_lifecycle.php';
require_once __DIR__ . '/../server/games/blokus.php';

function b1Assert($cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException("B1 FAIL: $msg");
    }
}

// 1. Blokus bot owner index across all 4 modes
b1Assert(blokusResolveTurnOwnerIndex('duo', 'BLUE', []) === 0, 'duo BLUE -> 0');
b1Assert(blokusResolveTurnOwnerIndex('duo', 'YELLOW', []) === 1, 'duo YELLOW -> 1');
b1Assert(blokusResolveTurnOwnerIndex('2player', 'BLUE', []) === 0, '2player BLUE -> 0');
b1Assert(blokusResolveTurnOwnerIndex('2player', 'RED', []) === 0, '2player RED -> 0');
b1Assert(blokusResolveTurnOwnerIndex('2player', 'YELLOW', []) === 1, '2player YELLOW -> 1');
b1Assert(blokusResolveTurnOwnerIndex('2player', 'GREEN', []) === 1, '2player GREEN -> 1');
b1Assert(blokusResolveTurnOwnerIndex('3player', 'BLUE', ['greenOwnerIndex' => 2]) === 0, '3player BLUE -> 0');
b1Assert(blokusResolveTurnOwnerIndex('3player', 'YELLOW', ['greenOwnerIndex' => 2]) === 1, '3player YELLOW -> 1');
b1Assert(blokusResolveTurnOwnerIndex('3player', 'RED', ['greenOwnerIndex' => 2]) === 2, '3player RED -> 2');
b1Assert(blokusResolveTurnOwnerIndex('3player', 'GREEN', ['greenOwnerIndex' => 2]) === 2, '3player GREEN -> greenOwnerIndex');
b1Assert(blokusResolveTurnOwnerIndex('standard', 'GREEN', []) === 3, 'standard GREEN -> 3');

// 2. synchronizeGameStateOnPlayerLeave for fixed-roster, bunker, wordclash_party
class B1MiniStmt
{
    private B1MiniPdo $pdo;
    private string $sql;
    public function __construct(B1MiniPdo $pdo, string $sql) { $this->pdo = $pdo; $this->sql = $sql; }
    public function execute(array $params = []): bool { $this->pdo->queries[] = [$this->sql, $params]; return true; }
}
class B1MiniPdo
{
    public array $queries = [];
    public function prepare(string $sql): B1MiniStmt { return new B1MiniStmt($this, $sql); }
}

foreach (['tictactoe', 'tictactoe_ultimate', 'blokus', 'backgammon_game'] as $gt) {
    $pdo = new B1MiniPdo();
    $snap = [
        'game_type' => $gt,
        'status' => 'playing',
        'game_state' => json_encode(['status' => 'playing', 'turn' => 1]),
    ];
    synchronizeGameStateOnPlayerLeave($pdo, 10, 2, $snap, 1);
    b1Assert($snap['status'] === 'waiting' && $snap['game_type'] === 'lobby' && $snap['game_state'] === null, "$gt must abort to lobby/waiting");
}

// Bunker active player leaves -> advances turn_queue and cleans votes
$pdo = new B1MiniPdo();
$snap = [
    'game_type' => 'bunker',
    'status' => 'playing',
    'game_state' => json_encode([
        'phase' => 'round',
        'turn_phase' => 'reveal',
        'current_player_id' => '2',
        'active_player_index' => 1,
        'turn_queue' => ['1', '2', '3'],
        'players_cards' => ['1' => [], '2' => [], '3' => []],
        'kicked_players' => [],
        'votes' => ['1' => '2', '2' => '3'],
        'vote_query_result' => ['2' => 'yes'],
        'tie_candidates' => ['2', '3'],
        'tie_revealed_players' => ['2'],
    ]),
];
synchronizeGameStateOnPlayerLeave($pdo, 11, 2, $snap, 2);
b1Assert($snap['status'] === 'playing', 'Bunker with 2 remaining players stays playing');
$st = json_decode($snap['game_state'], true);
b1Assert($st['current_player_id'] === '3', 'Bunker advances current_player_id to next player');
b1Assert($st['turn_queue'] === ['1', '3'], 'Bunker removes leaving player from turn_queue');
b1Assert(empty($st['votes']) && empty($st['vote_query_result']), 'Bunker removes votes from/for leaving player');

// Bunker drops below 2 players -> aborts to lobby
$pdo = new B1MiniPdo();
$snap['game_state'] = json_encode([
    'phase' => 'round',
    'current_player_id' => '3',
    'turn_queue' => ['1', '3'],
    'players_cards' => ['1' => [], '3' => []],
    'kicked_players' => [],
]);
synchronizeGameStateOnPlayerLeave($pdo, 11, 3, $snap, 1);
b1Assert($snap['status'] === 'waiting' && $snap['game_type'] === 'lobby', 'Bunker with 1 player aborts to lobby');

// Wordclash Party leader leaves -> reassigns leader and resets to leader_choose
$pdo = new B1MiniPdo();
$snap = [
    'game_type' => 'wordclash_party',
    'status' => 'playing',
    'game_state' => json_encode([
        'phase' => 'playing',
        'leader_id' => '2',
        'players' => ['1', '2', '3'],
        'secret_word' => 'тест1',
        'guesses' => ['1' => ['тест2']],
        'guessed' => [],
    ]),
];
synchronizeGameStateOnPlayerLeave($pdo, 12, 2, $snap, 2);
b1Assert($snap['status'] === 'playing', 'Wordclash Party with 2 remaining stays playing');
$wSt = json_decode($snap['game_state'], true);
b1Assert($wSt['leader_id'] === '1' && $wSt['phase'] === 'leader_choose' && $wSt['secret_word'] === '', 'Wordclash Party reassigns leader on leave');

// 3. Verify action_create_room lock, playing-status roster guard, and get_local_rooms route
$roomPhp = file_get_contents(__DIR__ . '/../server/actions/room.php');
b1Assert(str_contains($roomPhp, 'SELECT id FROM users WHERE id = ? FOR UPDATE'), 'action_create_room locks user row');
b1Assert(substr_count($roomPhp, 'if (isRoomRosterFrozen($room))') === 3, 'kick/add_bot/remove_bot all guard status===playing');

$apiPhp = file_get_contents(__DIR__ . '/../server/api.php');
b1Assert(str_contains($apiPhp, "'get_local_rooms' => 'actions/room.php'"), 'api.php wires get_local_rooms route');

echo "PASS wave B1 PHP checks\n";
