<?php

declare(strict_types=1);

require_once __DIR__ . '/bunker_test_support.php';

$savedStates = [];
function updateGameState($roomId, $state): void
{
    global $savedStates;
    $savedStates[(string) $roomId] = $state;
}

function saveGameContent($pdo, $game, $type, $content, $tags = []): void
{
}

require_once __DIR__ . '/../server/games/bunker.php';

// 1. Bunker init_bunker: ai_mode="false" must NOT trigger AI mode, and bunker_places <= max(1, players - 1)
$pdo = new FakePdo(
    [
        ['room_id' => 101, 'user_id' => 1, 'is_bot' => 0],
        ['room_id' => 101, 'user_id' => 2, 'is_bot' => 0],
    ],
    [
        '1' => ['first_name' => 'Host'],
        '2' => ['first_name' => 'Guest'],
    ]
);

$room = [
    'id' => 101,
    'is_host' => true,
    'game_state' => json_encode(getInitialState()),
];

$res = handleGameAction($pdo, $room, ['id' => 1], [
    'type' => 'init_bunker',
    'mode' => 'normal',
    'ai_mode' => 'false',
]);

assertTrue(($res['status'] ?? null) === 'ok', 'init_bunker should succeed with string ai_mode="false"');
$initState = $savedStates['101'] ?? null;
assertTrue(is_array($initState), 'init_bunker should save state');
assertTrue(empty($initState['ai_generated']), 'ai_mode="false" must not enable AI generation');
assertTrue(
    ($initState['bunker_places'] ?? 0) <= 1 && ($initState['bunker_places'] ?? 0) >= 1,
    'bunker_places for 2 players must be capped at 1, got ' . var_export($initState['bunker_places'] ?? null, true)
);

// Also verify 3 players never gets 3 places even across multiple initializations
$pdo3 = new FakePdo(
    [
        ['room_id' => 102, 'user_id' => 1, 'is_bot' => 0],
        ['room_id' => 102, 'user_id' => 2, 'is_bot' => 0],
        ['room_id' => 102, 'user_id' => 3, 'is_bot' => 0],
    ],
    [
        '1' => ['first_name' => 'A'],
        '2' => ['first_name' => 'B'],
        '3' => ['first_name' => 'C'],
    ]
);
for ($i = 0; $i < 10; $i++) {
    $room3 = ['id' => 102, 'is_host' => true, 'game_state' => json_encode(getInitialState())];
    handleGameAction($pdo3, $room3, ['id' => 1], ['type' => 'init_bunker', 'mode' => 'normal', 'ai_mode' => 'false']);
    $places = (int) ($savedStates['102']['bunker_places'] ?? 0);
    assertTrue($places >= 1 && $places <= 2, "bunker_places for 3 players must be in [1, 2], got {$places}");
}

// 2. Bunker heal card: must cure all 5 previously unhealable diseases + all other illnesses, but not healthy
$pack = json_decode((string) file_get_contents(BUNKER_PACK), true);
$healthCards = $pack['cards']['health'] ?? [];
assertTrue(count($healthCards) > 5, 'base.json must contain health cards');

$fiveDiseases = ['Бесплодие', 'Алкоголизм', 'Шизофрения', 'Плохое зрение', 'Глухота'];
$testedFive = [];

foreach ($healthCards as $card) {
    $isHealthy = in_array('health_perfect', $card['tags'] ?? [], true);
    $state = getInitialState();
    $state['phase'] = 'round';
    $state['turn_phase'] = 'discussion';
    $state['current_player_id'] = '1';
    $state['players_cards'] = [
        '1' => [
            'luggage' => [
                'text' => 'Аптечка',
                'revealed' => true,
                'used' => false,
                'action' => 'heal',
                'tags' => ['meds'],
            ],
        ],
        '2' => [
            'health' => [
                'text' => $card['text'],
                'tags' => $card['tags'],
                'revealed' => true,
            ],
        ],
    ];

    $healRoom = ['id' => 101, 'is_host' => true, 'game_state' => json_encode($state)];
    $healRes = handleGameAction($pdo, $healRoom, ['id' => 1], [
        'type' => 'use_card',
        'card_type' => 'luggage',
        'target_id' => '2',
    ]);
    assertTrue(($healRes['status'] ?? null) === 'ok', 'heal use_card should succeed for ' . $card['text']);
    $after = $savedStates['101']['players_cards']['2']['health'];

    if ($isHealthy) {
        assertTrue(!str_contains($after['text'], '(Вылечен)'), 'Healthy card must not be marked healed');
        assertTrue($after['tags'] === $card['tags'], 'Healthy card tags must remain intact');
    } else {
        assertTrue(str_contains($after['text'], '(Вылечен)'), 'Disease must be healed: ' . $card['text']);
        assertTrue($after['tags'] === [], 'All bad tags should be cleared for: ' . $card['text']);
        if (in_array($card['text'], $fiveDiseases, true)) {
            $testedFive[] = $card['text'];
        }
    }
}

assertTrue(count($testedFive) === 5, 'All 5 target diseases must be present and healed in base.json');

// 3. Party Battle: ai_mode="false" parsed as boolean false, and non-host back_to_lobby returns leave_room without error
$pbScript = <<<'PHP'
require_once __DIR__ . '/server/games/partybattle.php';
$pbSource = file_get_contents(__DIR__ . '/server/games/partybattle.php');
if (!str_contains($pbSource, "filter_var(\$postData['ai_mode'] ?? false, FILTER_VALIDATE_BOOLEAN)")) {
    fwrite(STDERR, "partybattle.php missing filter_var for ai_mode\n");
    exit(1);
}
$fakeRoom = ['id' => 77, 'is_host' => false, 'game_state' => json_encode(getInitialState())];
$res = handleGameAction(null, $fakeRoom, ['id' => 2], ['type' => 'back_to_lobby']);
if (($res['status'] ?? null) !== 'ok' || ($res['action'] ?? null) !== 'leave_room') {
    fwrite(STDERR, "Unexpected non-host back_to_lobby response: " . json_encode($res) . "\n");
    exit(1);
}
PHP;

$cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($pbScript);
$out = [];
$code = 0;
exec($cmd, $out, $code);
assertTrue($code === 0, 'Party Battle checks failed: ' . implode("\n", $out));

echo "Wave C gameplay tests passed (ai_mode, bunker_places cap, heal all 5+ diseases, PB non-host leave).\n";
