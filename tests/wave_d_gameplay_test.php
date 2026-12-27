<?php
// tests/wave_d_gameplay_test.php

declare(strict_types=1);

$failures = [];

function assertTrue(bool $cond, string $message): void
{
    global $failures;
    if (!$cond) {
        $failures[] = $message;
    }
}

function assertSame($expected, $actual, string $message): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures[] = sprintf(
            '%s (expected: %s, actual: %s)',
            $message,
            var_export($expected, true),
            var_export($actual, true)
        );
    }
}

// --- Shared mock for updateGameState used by spyfall.php ---
$GLOBALS['__waveD_lastState'] = null;
if (!function_exists('updateGameState')) {
    function updateGameState($roomId, $state)
    {
        $GLOBALS['__waveD_lastState'] = $state;
    }
}

// =========================================================================
// 1. Spyfall: string spy_id + vote_spy self-vote ban & strict majority
// =========================================================================
require_once __DIR__ . '/../server/games/spyfall.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE room_players (id INTEGER PRIMARY KEY AUTOINCREMENT, room_id INTEGER, user_id INTEGER)');
foreach ([101, 102, 103, 104] as $uid) {
    $pdo->exec("INSERT INTO room_players (room_id, user_id) VALUES (1, {$uid})");
}

$initState = getInitialState();
$room = [
    'id' => 1,
    'is_host' => true,
    'game_state' => json_encode($initState)
];
$startRes = handleGameAction($pdo, $room, ['id' => 101], ['type' => 'start_game']);
assertSame('ok', $startRes['status'] ?? null, 'Spyfall start_game should succeed');
$startedState = $GLOBALS['__waveD_lastState'];
assertTrue(is_array($startedState), 'Spyfall started state should be saved');
assertTrue(is_string($startedState['spy_id'] ?? null), 'Spyfall spy_id must be stored as string');
assertSame('Шпион', $startedState['roles'][$startedState['spy_id']] ?? null, 'Spyfall spy_id role must be Шпион');

// Test self-vote rejection
$startedState['spy_id'] = '104';
$startedState['votes'] = [];
$startedState['stats_recorded'] = true; // Skip DB stats recording in unit test
$room['game_state'] = json_encode($startedState);
$selfVoteRes = handleGameAction($pdo, $room, ['id' => 101], ['type' => 'vote_spy', 'target_id' => 101]);
assertSame('error', $selfVoteRes['status'] ?? null, 'Spyfall vote_spy must reject self-vote');

// Test strict majority with 4 players: 2 votes (50%) must NOT finish the round; 3 votes (>50%) must finish
$v1 = handleGameAction($pdo, $room, ['id' => 101], ['type' => 'vote_spy', 'target_id' => 104]);
assertSame('ok', $v1['status'] ?? null, 'First vote should succeed');
$room['game_state'] = json_encode($GLOBALS['__waveD_lastState']);

$v2 = handleGameAction($pdo, $room, ['id' => 102], ['type' => 'vote_spy', 'target_id' => 104]);
assertSame('ok', $v2['status'] ?? null, 'Second vote should succeed');
assertSame('playing', $GLOBALS['__waveD_lastState']['phase'] ?? null, '2/4 votes (50%) must not end round (strict majority required)');

$room['game_state'] = json_encode($GLOBALS['__waveD_lastState']);
$v3 = handleGameAction($pdo, $room, ['id' => 103], ['type' => 'vote_spy', 'target_id' => 104]);
assertSame('ok', $v3['status'] ?? null, 'Third vote should succeed');
assertSame('results', $GLOBALS['__waveD_lastState']['phase'] ?? null, '3/4 votes (>50%) must end round');
assertSame('locals', $GLOBALS['__waveD_lastState']['winner'] ?? null, 'Catching spy must award win to locals');

// =========================================================================
// 2. BrainBattle: unique options (math_blitz, count_objects) & blind_timer
// =========================================================================
$bbFile = realpath(__DIR__ . '/../server/games/brainbattle.php');
$bbScript = 'require_once ' . var_export($bbFile, true) . ";\n" . <<<'PHP'
$failures = [];
$check = function ($expected, $actual, $msg) use (&$failures) {
    if ($expected !== $actual) {
        $failures[] = "$msg (expected=" . var_export($expected, true) . ", actual=" . var_export($actual, true) . ")";
    }
};
$checkTrue = function (bool $cond, string $msg) use (&$failures) {
    if (!$cond) {
        $failures[] = $msg;
    }
};

for ($i = 0; $i < 200; $i++) {
    $mathTask = generateTaskData('math_blitz');
    $opts = $mathTask['options'] ?? [];
    $check(4, count($opts), 'math_blitz must have 4 options');
    $check(4, count(array_unique($opts, SORT_REGULAR)), 'math_blitz options must be unique');
    $checkTrue(in_array($mathTask['correct_val'], $opts, true), 'math_blitz options must contain correct_val');

    $countTask = generateTaskData('count_objects');
    $cOpts = $countTask['options'] ?? [];
    $check(4, count($cOpts), 'count_objects must have 4 options');
    $check(4, count(array_unique($cOpts, SORT_REGULAR)), 'count_objects options must be unique');
    $checkTrue(in_array($countTask['correct_val'], $cOpts, true), 'count_objects options must contain correct_val');
}

// blind_timer must be excluded from fastest_answer / fastest_correct_ms
$mockState = [
    'scores' => ['10' => 1800, '20' => 1600],
    'round_history' => [
        [
            'round_number' => 1,
            'game_type' => 'blind_timer',
            'title' => 'Чувство времени',
            'round_results' => [
                '10' => ['score' => 980, 'correct' => true, 'time' => 15, 'answer' => '5.015 с'],
                '20' => ['score' => 900, 'correct' => true, 'time' => 80, 'answer' => '4.920 с'],
            ],
        ],
        [
            'round_number' => 2,
            'game_type' => 'math_blitz',
            'title' => 'Математика',
            'round_results' => [
                '10' => ['score' => 820, 'correct' => true, 'time' => 1440, 'answer' => '42'],
                '20' => ['score' => 700, 'correct' => true, 'time' => 2400, 'answer' => '42'],
            ],
        ],
    ],
];
$mockPlayers = [
    ['id' => 10, 'user_id' => 10, 'first_name' => 'Alice'],
    ['id' => 20, 'user_id' => 20, 'first_name' => 'Bob'],
];
$summaryStats = bbBuildMatchSummaryPayload($mockState, $mockPlayers);
$fastestHighlights = array_values(array_filter(
    $summaryStats['highlights'] ?? [],
    fn($h) => ($h['type'] ?? '') === 'fastest_answer'
));
$check(1, count($fastestHighlights), 'fastest_answer highlight should exist for math_blitz');
$checkTrue(
    str_contains($fastestHighlights[0]['text'] ?? '', '1440 мс'),
    'fastest_answer highlight must use math_blitz 1440 мс and ignore blind_timer 15 мс'
);

$blindOnlyState = [
    'scores' => ['10' => 980],
    'round_history' => [$mockState['round_history'][0]],
];
$blindOnlyStats = bbBuildMatchSummaryPayload($blindOnlyState, [$mockPlayers[0]]);
$blindOnlyFastest = array_values(array_filter(
    $blindOnlyStats['highlights'] ?? [],
    fn($h) => ($h['type'] ?? '') === 'fastest_answer'
));
$check(0, count($blindOnlyFastest), 'fastest_answer highlight must be absent if only blind_timer rounds were played');

if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "BB_OK\n";
PHP;

$bbCmd = sprintf('php -r %s', escapeshellarg($bbScript));
$bbOut = [];
$bbCode = 0;
exec($bbCmd . ' 2>&1', $bbOut, $bbCode);
assertSame(0, $bbCode, 'BrainBattle assertions failed: ' . implode(' | ', $bbOut));

// =========================================================================
// 3. Long Backgammon: winType oin / mars / koks
// =========================================================================
// Load backgammon_game.php in a separate check via helper functions (avoid getInitialState/handleGameAction redeclare)
$bgFile = realpath(__DIR__ . '/../server/games/backgammon_game.php');
$bgScript = 'require_once ' . var_export($bgFile, true) . ";\n" . <<<'PHP'

$failures = [];
$check = function ($expected, $actual, $msg) use (&$failures) {
    if ($expected !== $actual) {
        $failures[] = "$msg (expected=" . var_export($expected, true) . ", actual=" . var_export($actual, true) . ")";
    }
};

// Oin: loser bore off >= 1
$stateOin = getInitialState();
$stateOin['board'] = array_fill(0, 24, null);
$stateOin['whiteOff'] = 15;
$stateOin['blackOff'] = 1;
$stateOin['board'][12] = ['player' => 'black', 'count' => 14];
$check('oin', bgDetermineWinType($stateOin, 'white'), 'Oin when loser has 1 checker off');

// Mars: loser bore off 0, all loser checkers in loser home (indices 12..17 for black)
$stateMars = getInitialState();
$stateMars['board'] = array_fill(0, 24, null);
$stateMars['whiteOff'] = 15;
$stateMars['blackOff'] = 0;
$stateMars['board'][12] = ['player' => 'black', 'count' => 15];
$check('mars', bgDetermineWinType($stateMars, 'white'), 'Mars when loser has 0 off and no checkers in winner home/start');

// Koks: loser bore off 0 and has checker in winner home (0..5 for white)
$stateKoksHome = getInitialState();
$stateKoksHome['board'] = array_fill(0, 24, null);
$stateKoksHome['whiteOff'] = 15;
$stateKoksHome['blackOff'] = 0;
$stateKoksHome['board'][12] = ['player' => 'black', 'count' => 14];
$stateKoksHome['board'][3] = ['player' => 'black', 'count' => 1];
$check('koks', bgDetermineWinType($stateKoksHome, 'white'), 'Koks when loser has 0 off and checker in winner home');

// Koks: loser bore off 0 and has checker in loser starting quadrant (head 11 for black)
$stateKoksHead = getInitialState();
$stateKoksHead['board'] = array_fill(0, 24, null);
$stateKoksHead['whiteOff'] = 15;
$stateKoksHead['blackOff'] = 0;
$stateKoksHead['board'][12] = ['player' => 'black', 'count' => 14];
$stateKoksHead['board'][11] = ['player' => 'black', 'count' => 1];
$check('koks', bgDetermineWinType($stateKoksHead, 'white'), 'Koks when loser has 0 off and checker on own head');

// Verify bgApplyMove sets winType on 15th checker bear-off
$stateMove = getInitialState();
$stateMove['status'] = 'playing';
$stateMove['turn'] = 'white';
$stateMove['board'] = array_fill(0, 24, null);
$stateMove['board'][0] = ['player' => 'white', 'count' => 1];
$stateMove['board'][12] = ['player' => 'black', 'count' => 15];
$stateMove['whiteOff'] = 14;
$stateMove['blackOff'] = 0;
$stateMove['dice'] = [1, 2];
$stateMove['movesLeft'] = [1, 2];
bgApplyMove($stateMove, 'white', 0, 'off', false);
$check('finished', $stateMove['status'], 'bgApplyMove should finish game on 15th bear-off');
$check('white', $stateMove['winner'], 'bgApplyMove should set winner');
$check('mars', $stateMove['winType'], 'bgApplyMove should compute winType');

if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "BG_OK\n";
PHP;

$bgCmd = sprintf('php -r %s', escapeshellarg($bgScript));
$bgOut = [];
$bgCode = 0;
exec($bgCmd . ' 2>&1', $bgOut, $bgCode);
assertSame(0, $bgCode, 'Backgammon winType assertions failed: ' . implode(' | ', $bgOut));

if (!empty($failures)) {
    fwrite(STDERR, "Wave D gameplay test FAILED:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Wave D gameplay test PASSED\n";
