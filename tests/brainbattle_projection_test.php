<?php

require_once __DIR__ . '/../server/games/brainbattle.php';

function bbAssert($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

function bbTestState(): array
{
    return [
        'phase' => 'playing',
        'current_round' => 2,
        'round_id' => 'round-2',
        'round_data' => [
            'type' => 'math_blitz',
            'question' => '2 + 2',
            'correct_val' => 4,
        ],
        'round_results' => [],
        'task_signature_history' => ['math_blitz' => ['private-fixture-signature']],
        'round_history' => [
            ['round_id' => 'round-1', 'correct_val' => 7],
            ['round_id' => 'round-2', 'correct_val' => 4],
        ],
        'scores' => ['5' => 100, '6' => 200],
    ];
}

$players = [
    ['id' => 5, 'is_bot' => 0],
    ['id' => 6, 'is_bot' => 0],
];

// Only the public question is sent; scoring uses the private server state.
$state = bbTestState();
$projection = bbBuildPlayerProjection($state, 5, $players);
bbAssert(!array_key_exists('correct_val', $projection['round_data']), 'active answer key is private');
bbAssert(!isset($projection['task_signature_history']), 'task signatures are server-only');
bbAssert($projection['round_data']['question'] === '2 + 2', 'task payload is preserved');
bbAssert(bbEvaluateSubmittedAnswer('math_blitz', $state['round_data'], 4, 500), 'server still evaluates the right answer');
bbAssert(!bbEvaluateSubmittedAnswer('math_blitz', $state['round_data'], 5, 500), 'server rejects wrong answer');
bbAssert(!array_key_exists('correct_val', $projection['round_history'][1]), 'unanswered viewer must not see active round history answer');
bbAssert(array_key_exists('correct_val', $projection['round_history'][0]), 'finished rounds keep their history answers');

// Viewer answered, but another human is still playing: history is still hidden.
$state = bbTestState();
$state['round_results']['5'] = ['correct' => true, 'score' => 500];
$projection = bbBuildPlayerProjection($state, 5, $players);
bbAssert(!array_key_exists('correct_val', $projection['round_history'][1]), 'active history entry stays masked while another human is waiting');
bbAssert(!isset($projection['round_data']['correct_val']), 'active answer remains hidden while other humans wait');

$foreignAnswered = bbTestState();
$foreignAnswered['round_results']['6'] = ['correct' => true, 'answer' => 4, 'score' => 500];
$foreignAnswered['round_history'][1]['round_results'] = $foreignAnswered['round_results'];
$projection = bbBuildPlayerProjection($foreignAnswered, 5, $players);
bbAssert(!isset($projection['round_results']['6']['answer']), 'foreign answer hidden in live results');
bbAssert(!isset($projection['round_history'][1]['round_results']['6']['answer']), 'foreign answer hidden in active history');
bbAssert($projection['round_results']['6']['score'] === 500, 'leaderboard progress is preserved');

// Everyone answered: the review entry can be revealed to the player.
$state['round_results']['6'] = ['correct' => false, 'score' => 0];
$projection = bbBuildPlayerProjection($state, 5, $players);
bbAssert(array_key_exists('correct_val', $projection['round_history'][1]), 'active round history revealed once all humans answered');
bbAssert($projection['round_data']['correct_val'] === 4, 'answer revealed after all humans finish');

// Bots never block history reveal.
$botState = bbTestState();
$botState['round_results']['5'] = ['correct' => true, 'score' => 500];
$botPlayers = [
    ['id' => 5, 'is_bot' => 0],
    ['id' => 99, 'is_bot' => 1],
];
$projection = bbBuildPlayerProjection($botState, 5, $botPlayers);
bbAssert(array_key_exists('correct_val', $projection['round_history'][1]), 'bots do not block history reveal');

// Outside an active round nothing is masked.
$finished = bbTestState();
$finished['phase'] = 'results';
$projection = bbBuildPlayerProjection($finished, 5, $players);
bbAssert(array_key_exists('correct_val', $projection['round_history'][1]), 'history is visible outside the playing phase');

// No roster passed (action response): stay conservative for history only.
$projection = bbBuildPlayerProjection(bbTestState(), 5);
bbAssert(!array_key_exists('correct_val', $projection['round_history'][1]), 'action response masks the active history entry');
bbAssert(!array_key_exists('correct_val', $projection['round_data']), 'action response also hides the answer key');

// Memory games must still show their actual stimuli; not an anti-automation guarantee.
foreach ([
    ['type' => 'simon_says', 'sequence' => ['red', 'blue'], 'correct_val' => 'red,blue'],
    ['type' => 'secret_code', 'pin' => '0123', 'keypad' => range(0, 9), 'correct_val' => '0123'],
    ['type' => 'thimbles', 'initial_ball' => 0, 'swaps' => [[0, 1]], 'correct_val' => 1],
] as $task) {
    $state = bbTestState();
    $state['round_data'] = $task;
    $projection = bbBuildPlayerProjection($state, 5, $players);
    unset($task['correct_val']);
    bbAssert($projection['round_data'] === $task, 'public stimulus is preserved for ' . $task['type']);
}

echo "brainbattle_projection_test: OK\n";
