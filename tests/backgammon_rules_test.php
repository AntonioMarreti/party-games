<?php

require __DIR__ . '/../server/games/backgammon_game.php';

function bgTestAssert($condition, $message)
{
    if (!$condition) {
        throw new Exception($message);
    }
}

function bgTestState($player = 'white', $dice = [1])
{
    $state = getInitialState();
    $state['status'] = 'playing';
    $state['turn'] = $player;
    $state['board'] = array_fill(0, 24, null);
    $state['dice'] = $dice;
    $state['movesLeft'] = $dice;
    $state['whiteOff'] = 0;
    $state['blackOff'] = 0;
    $state['headMoved'] = 0;
    $state['isFirstTurn'] = ['white' => false, 'black' => false];
    $state['winner'] = null;
    $state['lastMove'] = null;
    $state['turnMoves'] = [];
    return $state;
}

// 1. Initial setup & opponent blocking
$initial = getInitialState();
bgTestAssert($initial['board'][23]['player'] === 'white' && $initial['board'][23]['count'] === 15, 'Initial white head must have 15 checkers at 23');
bgTestAssert($initial['board'][11]['player'] === 'black' && $initial['board'][11]['count'] === 15, 'Initial black head must have 15 checkers at 11');

$state = bgTestState('white', [3]);
$state['board'][23] = ['player' => 'white', 'count' => 15];
$state['board'][20] = ['player' => 'black', 'count' => 1];
bgTestAssert(empty(bgGetLegalMoves($state, 'white', 23)), 'Opponent point must block a move');

// 2. Head rule & first-turn doubles exceptions (6-6, 4-4, 3-3 vs 5-5, 2-2, 1-1)
foreach ([6, 4, 3] as $doubleDie) {
    $state = bgTestState('white', [$doubleDie, $doubleDie, $doubleDie, $doubleDie]);
    $state['isFirstTurn']['white'] = true;
    $state['board'][23] = ['player' => 'white', 'count' => 15];
    $state['headMoved'] = 1;
    bgTestAssert(!empty(bgGetLegalMoves($state, 'white', 23)), "First {$doubleDie}-{$doubleDie} should allow a second head checker");
    $state['headMoved'] = 2;
    bgTestAssert(empty(bgGetLegalMoves($state, 'white', 23)), "First {$doubleDie}-{$doubleDie} should not allow a third head checker");
}

foreach ([5, 2, 1] as $nonExceptionDie) {
    $state = bgTestState('white', [$nonExceptionDie, $nonExceptionDie, $nonExceptionDie, $nonExceptionDie]);
    $state['isFirstTurn']['white'] = true;
    $state['board'][23] = ['player' => 'white', 'count' => 15];
    $state['headMoved'] = 1;
    bgTestAssert(empty(bgGetLegalMoves($state, 'white', 23)), "First {$nonExceptionDie}-{$nonExceptionDie} must NOT allow a second head checker");
}

// Second turn 6-6 must only allow 1 head checker
$state = bgTestState('white', [6, 6, 6, 6]);
$state['isFirstTurn']['white'] = false;
$state['board'][23] = ['player' => 'white', 'count' => 15];
$state['headMoved'] = 1;
bgTestAssert(empty(bgGetLegalMoves($state, 'white', 23)), 'Subsequent 6-6 must not allow a second head checker');

// 3. Same checker taken from head can continue moving with second die
$state = bgTestState('white', [3, 5]);
$state['board'][23] = ['player' => 'white', 'count' => 15];
$movesFromHead = bgGetLegalMoves($state, 'white', 23);
bgTestAssert(isset($movesFromHead['20']) && isset($movesFromHead['18']) && isset($movesFromHead['15']), 'Head checker should be able to move 3, 5, or combined 3+5');
bgApplyMove($state, 'white', 23, 20);
bgTestAssert($state['headMoved'] === 1, 'Moving from head increments headMoved');
bgTestAssert(empty(bgGetLegalMoves($state, 'white', 23)), 'Cannot move a second checker from head in same turn');
bgTestAssert(isset(bgGetLegalMoves($state, 'white', 20)['15']), 'The checker already moved from head can use the second die');

// 4. Black movement wrap-around (11 -> 0 -> 23 -> 12)
$state = bgTestState('black', [4, 3]);
$state['board'][2] = ['player' => 'black', 'count' => 1];
$state['board'][12] = ['player' => 'black', 'count' => 14];
$blackMoves = bgGetLegalMoves($state, 'black', 2);
bgTestAssert(isset($blackMoves['22']) && isset($blackMoves['23']) && isset($blackMoves['19']), 'Black checker must wrap from index 2 past 0 to 23/22/19');

// 5. Mandatory use of both dice (правило полного хода)
// White has checkers at 23 (head) and 19. Dice: [2, 5].
// Black blocks 18 (23-5), 14 (19-5), and 12 (17-5), while 21 (23-2) and 16 (21-5) are open.
// Moving 19 -> 17 (die 2) would leave NO legal move for die 5 (since 23->18 and 17->12 are blocked).
// Moving 23 -> 21 (die 2) allows 21 -> 16 (die 5), using both dice!
$state = bgTestState('white', [2, 5]);
$state['board'][23] = ['player' => 'white', 'count' => 14];
$state['board'][19] = ['player' => 'white', 'count' => 1];
$state['board'][18] = ['player' => 'black', 'count' => 1];
$state['board'][14] = ['player' => 'black', 'count' => 1];
$state['board'][12] = ['player' => 'black', 'count' => 1];
bgTestAssert(empty(bgGetLegalMoves($state, 'white', 19)), 'Move 19->17 that wastes the second die must be disallowed when 23->21->16 uses both dice');
bgTestAssert(isset(bgGetLegalMoves($state, 'white', 23)['21']) && isset(bgGetLegalMoves($state, 'white', 23)['16']), 'Move 23->21 (and combined 23->16) must be allowed');

// 6. Mandatory higher-die rule (правило большей кости)
// White has all 15 checkers on 23 (head). Dice: [3, 5].
// Black blocks 15 (23-3-5). Both 20 (23-3) and 18 (23-5) are open, but since only 1 checker can leave head,
// playing 3 (23->20) blocks 5 (20->15), and playing 5 (23->18) blocks 3 (18->15).
// Only 1 die can be played in total, so White MUST play the higher die (5: 23->18)!
$state = bgTestState('white', [3, 5]);
$state['board'][23] = ['player' => 'white', 'count' => 15];
$state['board'][15] = ['player' => 'black', 'count' => 1];
$higherDieMoves = bgGetLegalMoves($state, 'white', 23);
bgTestAssert(!isset($higherDieMoves['20']), 'Lower die (3) must be disallowed when only one die can be played and higher die (5) is playable');
bgTestAssert(isset($higherDieMoves['18']), 'Higher die (5) must be required when only one die can be played');

// 7. Bearing off rules & virtual board updates
$state = bgTestState('white', [6]);
$state['board'][2] = ['player' => 'white', 'count' => 14];
$state['board'][5] = ['player' => 'white', 'count' => 1];
bgTestAssert(!isset(bgGetLegalMoves($state, 'white', 2)['off']), 'Higher die bear-off must wait for checkers behind');

$state = bgTestState('white', [6]);
$state['board'][5] = ['player' => 'white', 'count' => 15];
bgTestAssert(isset(bgGetLegalMoves($state, 'white', 5)['off']), 'Exact bear-off should be legal');

// Combined move: single furthest-back checker in home moves forward with die 1 and bears off with higher die 2
$state = bgTestState('white', [2, 5]);
$state['board'][5] = ['player' => 'white', 'count' => 1];
$state['whiteOff'] = 14;
$combinedBearOffMoves = bgGetLegalMoves($state, 'white', 5);
bgTestAssert(isset($combinedBearOffMoves['off']), 'Single checker at 5 (progress 18) with [2, 5] must be able to move 5->3 and bear off in combined move');

// Combined move: last checker outside home enters home on die 1 and bears off on die 2
$state = bgTestState('white', [2, 5]);
$state['board'][6] = ['player' => 'white', 'count' => 1]; // progress 17 (1 step outside home)
$state['whiteOff'] = 14;
$enterAndBearOff = bgGetLegalMoves($state, 'white', 6);
bgTestAssert(isset($enterAndBearOff['off']), 'Last checker outside home at 6 (progress 17) with [2, 5] must be able to enter 4 (progress 19) and bear off with 5');

// Optimal die selection on bear-off: 1-die bear-off must not be overwritten by 2-die combined bear-off
$state = bgTestState('white', [4, 2]);
$state['board'][3] = ['player' => 'white', 'count' => 1]; // progress 20 (exact for 4)
$state['board'][1] = ['player' => 'white', 'count' => 1]; // progress 22 (exact for 2)
$state['whiteOff'] = 13;
$movesAt3 = bgGetLegalMoves($state, 'white', 3);
bgTestAssert(isset($movesAt3['off']) && count($movesAt3['off']) === 1, 'Bearing off from 3 with [4, 2] must consume only 1 die (4), preserving die 2 for the checker at 1');
bgApplyMove($state, 'white', 3, 'off');
bgTestAssert($state['whiteOff'] === 14 && count($state['movesLeft']) === 1 && (int) $state['movesLeft'][0] === 2, 'Die 2 must remain after bearing off point 3 with die 4');

// Winning bear-off of the 15th checker
$state = bgTestState('white', [2]);
$state['board'][1] = ['player' => 'white', 'count' => 1];
$state['whiteOff'] = 14;
bgApplyMove($state, 'white', 1, 'off');
bgTestAssert($state['status'] === 'finished', 'Bearing off the last checker should finish the game');
bgTestAssert($state['winner'] === 'white', 'White should be the winner after bearing off 15 checkers');
bgTestAssert(($state['lastMove']['to'] ?? null) === 'off', 'Last move should record bear-off target');

// 8. 6-point block (шестипунктовый блок / забор) rules
// 8a. Forbidden: building 6 consecutive points ahead of all 15 opponent checkers
$state = bgTestState('white', [2]);
$state['board'][17] = ['player' => 'white', 'count' => 1]; // Black prog 18
$state['board'][16] = ['player' => 'white', 'count' => 1]; // Black prog 19
$state['board'][15] = ['player' => 'white', 'count' => 1]; // Black prog 20
$state['board'][14] = ['player' => 'white', 'count' => 2]; // Black prog 21 (source)
$state['board'][13] = ['player' => 'white', 'count' => 1]; // Black prog 22
$state['board'][11] = ['player' => 'black', 'count' => 15]; // Black prog 0
$state['board'][0] = ['player' => 'white', 'count' => 9];
bgTestAssert(!isset(bgGetLegalMoves($state, 'white', 14)['12']), 'Building a 6-point block (17..12) ahead of all 15 Black checkers must be forbidden');

// 8b. Forbidden intermediate step: cannot pass through 12 to complete a combined move if landing on 12 forms a forbidden 6-point block
$state = bgTestState('white', [6, 1]);
$state['board'][18] = ['player' => 'white', 'count' => 1]; // 18 - 6 = 12 (forms 17..12 block!), 18 - 1 = 17 (already occupied)
$state['board'][17] = ['player' => 'white', 'count' => 1];
$state['board'][16] = ['player' => 'white', 'count' => 1];
$state['board'][15] = ['player' => 'white', 'count' => 1];
$state['board'][14] = ['player' => 'white', 'count' => 1];
$state['board'][13] = ['player' => 'white', 'count' => 1];
$state['board'][11] = ['player' => 'black', 'count' => 15];
$state['board'][0] = ['player' => 'white', 'count' => 9];
$primeComboMoves = bgGetLegalMoves($state, 'white', 18);
bgTestAssert(!isset($primeComboMoves['12']) && !isset($primeComboMoves['11']), 'Intermediate step 18->12 forming a forbidden 6-point block must be disallowed');

// 8c. Allowed: at least 1 opponent checker is ahead of the 6-point block
$state = bgTestState('white', [2]);
$state['board'][19] = ['player' => 'white', 'count' => 1]; // Black prog 16
$state['board'][18] = ['player' => 'white', 'count' => 1]; // Black prog 17
$state['board'][17] = ['player' => 'white', 'count' => 1]; // Black prog 18
$state['board'][16] = ['player' => 'white', 'count' => 2]; // Black prog 19 (source)
$state['board'][15] = ['player' => 'white', 'count' => 1]; // Black prog 20
$state['board'][11] = ['player' => 'black', 'count' => 14]; // Black prog 0
$state['board'][12] = ['player' => 'black', 'count' => 1];  // Black prog 23 (ahead of 19..14!)
$state['board'][0] = ['player' => 'white', 'count' => 9];
bgTestAssert(isset(bgGetLegalMoves($state, 'white', 16)['14']), '6-point block (19..14) is allowed when at least 1 Black checker is ahead at 12');

// 8d. Allowed: opponent already bore off at least 1 checker
$state = bgTestState('white', [2]);
$state['board'][17] = ['player' => 'white', 'count' => 1];
$state['board'][16] = ['player' => 'white', 'count' => 1];
$state['board'][15] = ['player' => 'white', 'count' => 1];
$state['board'][14] = ['player' => 'white', 'count' => 2];
$state['board'][13] = ['player' => 'white', 'count' => 1];
$state['board'][11] = ['player' => 'black', 'count' => 14];
$state['blackOff'] = 1;
$state['board'][0] = ['player' => 'white', 'count' => 9];
bgTestAssert(isset(bgGetLegalMoves($state, 'white', 14)['12']), '6-point block is allowed when Black already has >=1 checker borne off');

// 9. Full match simulation to victory
$sim = getInitialState();
$sim['status'] = 'playing';
$sim['turn'] = 'black';
$sim['board'] = array_fill(0, 24, null);
$sim['board'][13] = ['player' => 'black', 'count' => 1]; // Black home point (progress 22)
$sim['board'][12] = ['player' => 'black', 'count' => 1]; // Black home point (progress 23)
$sim['blackOff'] = 13;
$sim['whiteOff'] = 10;
$sim['board'][0] = ['player' => 'white', 'count' => 5];
$sim['dice'] = [2, 1];
$sim['movesLeft'] = [2, 1];
bgApplyMove($sim, 'black', 13, 'off');
bgTestAssert($sim['status'] === 'playing' && $sim['blackOff'] === 14, 'Black bears off 14th checker');
bgApplyMove($sim, 'black', 12, 'off');
bgTestAssert($sim['status'] === 'finished' && $sim['winner'] === 'black' && $sim['blackOff'] === 15, 'Black bears off 15th checker and wins');

// 10. Server-authoritative Bot tests
$humanVsHuman = [
    ['user_id' => 1, 'is_host' => 1, 'is_bot' => 0, 'bot_difficulty' => null],
    ['user_id' => 2, 'is_host' => 0, 'is_bot' => 0, 'bot_difficulty' => null],
];
$humanVsBot = [
    ['user_id' => 1, 'is_host' => 1, 'is_bot' => 0, 'bot_difficulty' => null],
    ['user_id' => 99, 'is_host' => 0, 'is_bot' => 1, 'bot_difficulty' => 'medium'],
];
$botVsBot = [
    ['user_id' => 98, 'is_host' => 1, 'is_bot' => 1, 'bot_difficulty' => 'hard'],
    ['user_id' => 99, 'is_host' => 0, 'is_bot' => 1, 'bot_difficulty' => 'easy'],
];
$dummyRoom = ['id' => 1, 'game_type' => 'backgammon_game'];

// 10a. 2-human room must never trigger bot ticks
$hvhState = getInitialState();
bgTestAssert(!bgNeedBotTick($hvhState, $humanVsHuman), 'Human-vs-human room must not trigger bot tick');
$hvhStep = bgAdvanceBotStep(null, $dummyRoom, $hvhState, ['players' => $humanVsHuman, 'immediate' => true]);
bgTestAssert($hvhStep['changed'] === false && $hvhStep['acted'] === false, 'Human-vs-human room must remain untouched by bot engine');

// 10b. Pacing & starting roll + tie handling for Human vs Bot
$hvbState = getInitialState();
$t0 = 1700000000000;
$step1 = bgAdvanceBotStep(null, $dummyRoom, $hvbState, ['players' => $humanVsBot, 'nowMs' => $t0]);
bgTestAssert($step1['changed'] === true && $step1['acted'] === false && $step1['state']['botNextActionAt'] > $t0, 'First tick schedules botNextActionAt without acting prematurely');
$stepEarly = bgAdvanceBotStep(null, $dummyRoom, $step1['state'], ['players' => $humanVsBot, 'nowMs' => $t0 + 100]);
bgTestAssert($stepEarly['changed'] === false && $stepEarly['acted'] === false, 'Poll before botNextActionAt must not double-act');
$stepRoll = bgAdvanceBotStep(null, $dummyRoom, $step1['state'], ['players' => $humanVsBot, 'nowMs' => $step1['state']['botNextActionAt'] + 10]);
bgTestAssert($stepRoll['acted'] === true && !empty($stepRoll['state']['startingRolls']['black']) && $stepRoll['state']['startRollId'] === 1, 'Bot executes starting roll once delay elapses');

// Tie scenario: human rolls same value as bot -> bot waits for human re-roll
$tieState = $stepRoll['state'];
$botVal = (int) $tieState['startingRolls']['black'];
bgExecuteRollForStart($tieState, 'white', $botVal);
bgTestAssert((int) $tieState['startingRolls']['white'] === $botVal && (int) $tieState['startingRolls']['black'] === $botVal, 'Starting roll tie recorded');
bgTestAssert(bgHasPendingBotAction($tieState, $humanVsBot) === null, 'Bot waits for human to initiate re-roll on tie');

// Bot wins starting roll -> transitions to playing and rolls dice
$botWinStart = getInitialState();
bgExecuteRollForStart($botWinStart, 'white', 2);
bgExecuteRollForStart($botWinStart, 'black', 5);
$botOpenStep = bgAdvanceBotStep(null, $dummyRoom, $botWinStart, ['players' => $humanVsBot, 'immediate' => true]);
bgTestAssert($botOpenStep['acted'] === true && $botOpenStep['state']['status'] === 'playing' && $botOpenStep['state']['turn'] === 'black' && count($botOpenStep['state']['movesLeft']) >= 2 && $botOpenStep['state']['rollId'] === 1, 'Bot winning starting roll transitions to playing and rolls opening dice');

// 10c. Bot blocked pass_turn
$blockedBot = bgTestState('black', [1, 2]);
$blockedBot['board'][11] = ['player' => 'black', 'count' => 15];
$blockedBot['board'][10] = ['player' => 'white', 'count' => 2];
$blockedBot['board'][9] = ['player' => 'white', 'count' => 2];
$blockedBot['board'][23] = ['player' => 'white', 'count' => 11];
$passStep = bgAdvanceBotStep(null, $dummyRoom, $blockedBot, ['players' => $humanVsBot, 'immediate' => true]);
bgTestAssert($passStep['acted'] === true && $passStep['state']['turn'] === 'white' && ($passStep['state']['lastMove']['to'] ?? '') === 'pass', 'Blocked bot cleanly executes pass_turn and hands turn to human');

// 10d. Bot respects 6-point prime prohibition
$primeBotState = bgTestState('white', [2]);
$primeBotState['board'][19] = ['player' => 'white', 'count' => 1];
$primeBotState['board'][18] = ['player' => 'white', 'count' => 1];
$primeBotState['board'][17] = ['player' => 'white', 'count' => 1];
$primeBotState['board'][16] = ['player' => 'white', 'count' => 2];
$primeBotState['board'][15] = ['player' => 'white', 'count' => 1];
$primeBotState['board'][11] = ['player' => 'black', 'count' => 15];
$primeBotState['board'][5] = ['player' => 'white', 'count' => 9];
$botChoice = bgChooseBotMove($primeBotState, 'white', 'hard');
bgTestAssert($botChoice !== null && !($botChoice['from'] === 16 && $botChoice['to'] === 14), 'Bot never chooses a move that creates a forbidden 6-point block');

// 10e. Full Bot vs Bot match from initial state to finished victory (conservation + no loops)
$match = getInitialState();
$maxSteps = 2000;
$steps = 0;
while (($match['status'] ?? '') !== 'finished' && $steps < $maxSteps) {
    $resStep = bgAdvanceBotStep(null, $dummyRoom, $match, ['players' => $botVsBot, 'immediate' => true]);
    bgTestAssert($resStep['acted'] === true, "Bot-vs-bot step {$steps} must make progress");
    $match = $resStep['state'];
    $steps++;

    // Verify checker conservation on every step
    $wCount = (int) ($match['whiteOff'] ?? 0);
    $bCount = (int) ($match['blackOff'] ?? 0);
    for ($p = 0; $p < 24; $p++) {
        $c = $match['board'][$p] ?? null;
        if ($c) {
            if ($c['player'] === 'white') $wCount += (int) $c['count'];
            if ($c['player'] === 'black') $bCount += (int) $c['count'];
        }
    }
    bgTestAssert($wCount === 15 && $bCount === 15, "Checker conservation failed at step {$steps}: W={$wCount}, B={$bCount}");
}
bgTestAssert(($match['status'] ?? '') === 'finished' && in_array($match['winner'] ?? null, ['white', 'black'], true), "Full bot-vs-bot match must finish cleanly within {$maxSteps} steps (finished in {$steps} steps)");
$winnerOff = $match['winner'] === 'white' ? (int) $match['whiteOff'] : (int) $match['blackOff'];
bgTestAssert($winnerOff === 15, 'Winner in bot match must have borne off all 15 checkers');

// 11. Atomic commit_turn validation (multi-step, double-submit rejection, incomplete rejection, doubles)
$commitState = bgTestState('white', [2, 3]);
$commitState['rollId'] = 7;
$commitState['board'][23] = ['player' => 'white', 'count' => 14];
$commitState['board'][15] = ['player' => 'white', 'count' => 1];
$commitState['board'][11] = ['player' => 'black', 'count' => 15];

// 11a. Incomplete turn must be rejected and leave state untouched
$incompleteThrown = false;
try {
    $copy = $commitState;
    bgExecuteCommitTurn($copy, 'white', [['from' => 23, 'to' => 21]], 7);
} catch (Exception $e) {
    $incompleteThrown = true;
}
bgTestAssert($incompleteThrown === true, 'commit_turn rejects incomplete sequence when legal moves remain');

// 11b. Stale expectedRollId must be rejected
$staleThrown = false;
try {
    $copy = $commitState;
    bgExecuteCommitTurn($copy, 'white', [['from' => 23, 'to' => 21], ['from' => 15, 'to' => 12]], 6);
} catch (Exception $e) {
    $staleThrown = true;
}
bgTestAssert($staleThrown === true, 'commit_turn rejects mismatched expectedRollId');

// 11c. Valid 2-step sequence commits atomically and advances turn
bgExecuteCommitTurn($commitState, 'white', [['from' => 23, 'to' => 21], ['from' => 15, 'to' => 12]], 7);
bgTestAssert($commitState['turn'] === 'black' && empty($commitState['movesLeft']), 'Valid commit_turn advances turn to black');
bgTestAssert(($commitState['board'][21]['count'] ?? 0) === 1 && ($commitState['board'][12]['count'] ?? 0) === 1, 'Valid commit_turn applies all steps');

// 11d. Double-commit after turn advance must fail
$doubleCommitThrown = false;
try {
    bgExecuteCommitTurn($commitState, 'white', [['from' => 23, 'to' => 21], ['from' => 15, 'to' => 12]], 7);
} catch (Exception $e) {
    $doubleCommitThrown = true;
}
bgTestAssert($doubleCommitThrown === true, 'Double commit_turn after turn confirmation is rejected');

// 11e. Doubles 4-step bear-off commit
$dblCommitState = bgTestState('white', [5, 5, 5, 5]);
$dblCommitState['rollId'] = 12;
$dblCommitState['whiteOff'] = 11;
$dblCommitState['board'][4] = ['player' => 'white', 'count' => 4];
$dblCommitState['board'][11] = ['player' => 'black', 'count' => 15];
bgExecuteCommitTurn($dblCommitState, 'white', [
    ['from' => 4, 'to' => 'off'],
    ['from' => 4, 'to' => 'off'],
    ['from' => 4, 'to' => 'off'],
    ['from' => 4, 'to' => 'off']
], 12);
bgTestAssert($dblCommitState['status'] === 'finished' && $dblCommitState['winner'] === 'white' && $dblCommitState['whiteOff'] === 15, 'Doubles 4-step bear-off commit finishes game cleanly');

// 12. Live draft synchronization (sync_draft does not mutate confirmed board, rejects stale rev & opponent)
$draftState = bgTestState('white', [2, 3]);
$draftState['rollId'] = 15;
$draftState['board'][23] = ['player' => 'white', 'count' => 14];
$draftState['board'][15] = ['player' => 'white', 'count' => 1];
$draftState['board'][11] = ['player' => 'black', 'count' => 15];
$origBoardJson = json_encode($draftState['board']);
$origVersion = $draftState['version'];

$ok1 = bgExecuteSyncDraft($draftState, 'white', [['from' => 23, 'to' => 21]], 15, 2);
bgTestAssert($ok1 === true && count($draftState['draft']['steps'] ?? []) === 1, 'sync_draft stores valid intermediate step');
bgTestAssert(json_encode($draftState['board']) === $origBoardJson && $draftState['version'] === $origVersion, 'sync_draft leaves confirmed board and version untouched');

$staleRev = bgExecuteSyncDraft($draftState, 'white', [], 15, 1);
bgTestAssert($staleRev === false && count($draftState['draft']['steps'] ?? []) === 1, 'sync_draft ignores stale rev');

$oppDenied = bgExecuteSyncDraft($draftState, 'black', [['from' => 11, 'to' => 9]], 15, 3);
bgTestAssert($oppDenied === false && $draftState['draft']['player'] === 'white', 'Opponent cannot overwrite active player draft');

$okUndo = bgExecuteSyncDraft($draftState, 'white', [], 15, 3);
bgTestAssert($okUndo === true && empty($draftState['draft']['steps']), 'sync_draft accepts empty steps on undo/reset');

bgExecuteCommitTurn($draftState, 'white', [['from' => 23, 'to' => 21], ['from' => 15, 'to' => 12]], 15);
bgTestAssert($draftState['draft'] === null && $draftState['turn'] === 'black', 'commit_turn clears draft and advances turn');

echo "Backgammon rules & bot tests passed (full match finished in {$steps} steps, winner={$match['winner']})\n";
