<?php

require_once __DIR__ . '/../server/games/bunker.php';

function bunkerAssert($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

$state = [
    'phase' => 'playing',
    'bunker_features' => [
        ['type' => 'good', 'text' => 'Секретный генератор'],
        ['type' => 'incident', 'text' => 'Секретная авария'],
    ],
    'threats' => [
        ['title' => 'Секретная угроза'],
    ],
    'revealed_features' => [
        ['type' => 'good', 'text' => 'Открытая комната'],
    ],
    'players_cards' => [
        '5' => [
            ['category' => 'profession', 'text' => 'Моя профессия', 'revealed' => false, 'used' => false],
        ],
        '6' => [
            ['category' => 'health', 'text' => 'Чужая болезнь', 'revealed' => false, 'used' => true],
            ['category' => 'hobby', 'text' => 'Чужее хобби', 'revealed' => true, 'used' => false],
        ],
    ],
    'threat_results' => [],
];

$projection = bunkerBuildPlayerProjection($state, 5);

bunkerAssert(!array_key_exists('bunker_features', $projection), 'hidden feature deck is removed');
bunkerAssert(!array_key_exists('threats', $projection), 'hidden threat deck is removed');
bunkerAssert($projection['revealed_features'][0]['text'] === 'Открытая комната', 'revealed features are preserved');

bunkerAssert(
    $projection['players_cards']['5'][0]['text'] === 'Моя профессия',
    'own cards stay readable'
);
bunkerAssert(
    !array_key_exists('text', $projection['players_cards']['6'][0]),
    'foreign unrevealed card is masked'
);
bunkerAssert(
    $projection['players_cards']['6'][0]['used'] === true,
    'foreign card usage flag is preserved'
);
bunkerAssert(
    $projection['players_cards']['6'][1]['text'] === 'Чужее хобби',
    'revealed foreign card stays readable'
);

// The outro needs the full cards for stories and the AI epilogue.
$outro = $state;
$outro['phase'] = 'outro';
$projection = bunkerBuildPlayerProjection($outro, 5);
bunkerAssert(!array_key_exists('bunker_features', $projection), 'hidden feature deck is still removed at outro');
bunkerAssert(!array_key_exists('threats', $projection), 'hidden threat deck is still removed at outro');
bunkerAssert(
    $projection['players_cards']['6'][0]['text'] === 'Чужая болезнь',
    'cards are not masked at outro'
);

// Non-array input is returned untouched.
bunkerAssert(bunkerBuildPlayerProjection(null, 5) === null, 'null state is passed through');

echo "bunker_projection_test: OK\n";
