<?php

require_once __DIR__ . '/../server/games/partybattle.php';

function pbAssert($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

$hands = [
    '5' => [['url' => 'https://example.test/mine.gif']],
    '6' => [['url' => 'https://example.test/theirs.gif']],
];

// Submission step: foreign hands and foreign answers stay private.
$submitState = [
    'phase' => 'round_submission',
    'hands' => $hands,
    'submissions' => ['5' => 'мой ответ', '6' => 'чужой ответ'],
    'votes' => ['5' => '6'],
    'round' => [
        'id' => 'pb-round-1',
        'number' => 1,
        'mode' => 'joke',
        'family' => 'creative_vote',
        'ballot_nonce' => 'fixture-round-nonce',
        'step' => 'submit',
        'submissions' => [
            'status' => 'open',
            'entries' => [
                '5' => ['id' => '5', 'author_id' => '5', 'kind' => 'joke', 'value' => 'мой ответ'],
                '6' => ['id' => '6', 'author_id' => '6', 'kind' => 'joke', 'value' => 'чужой ответ'],
            ],
        ],
        'voting' => ['status' => 'closed', 'options' => [], 'votes' => []],
    ],
];

$projection = pbBuildPlayerProjection($submitState, 5);
pbAssert(array_map('strval', array_keys($projection['hands'])) === ['5'], 'only the own hand is shipped');
pbAssert($projection['hands']['5'][0]['url'] === 'https://example.test/mine.gif', 'own hand payload is intact');
$submitEntries = $projection['round']['submissions']['entries'];
pbAssert(count($submitEntries) === 2, 'submission slots stay countable before voting');
pbAssert($submitEntries['own']['value'] === 'мой ответ', 'own answer stays readable');
pbAssert($submitEntries['submitted-1']['value'] === '', 'foreign answer text is hidden before voting');
pbAssert($submitEntries['submitted-1']['author_id'] === null, 'foreign authorship is masked before voting');
pbAssert(!isset($submitEntries['6']), 'foreign player id does not identify the slot');
pbAssert($projection['submissions'] === [], 'legacy submission mirror is cleared');
pbAssert($projection['votes'] === [], 'legacy vote mirror is cleared');

$otherProjection = pbBuildPlayerProjection($submitState, 6);
$otherEntries = $otherProjection['round']['submissions']['entries'];
pbAssert(count($otherEntries) === 2, 'every viewer still sees the submission count');
pbAssert($otherEntries['own']['value'] === 'чужой ответ', 'each player sees their own answer text');
pbAssert($otherEntries['submitted-0']['value'] === '', 'the other player answer stays hidden');

// Voting step: ballots are public, authorship and open votes are not.
$voteState = [
    'phase' => 'round_voting',
    'hands' => $hands,
    'submissions' => ['5' => 'мой ответ', '6' => 'чужой ответ'],
    'votes' => ['5' => '6', '6' => '5', '7' => '6'],
    'round' => [
        'id' => 'pb-round-1',
        'number' => 1,
        'mode' => 'joke',
        'family' => 'creative_vote',
        'ballot_nonce' => 'fixture-round-nonce',
        'step' => 'vote',
        'submissions' => [
            'status' => 'closed',
            'entries' => [
                '5' => ['id' => '5', 'author_id' => '5', 'kind' => 'joke', 'value' => 'мой ответ'],
                '6' => ['id' => '6', 'author_id' => '6', 'kind' => 'joke', 'value' => 'чужой ответ'],
            ],
        ],
        'voting' => [
            'status' => 'open',
            'options' => [
                '5' => ['id' => '5', 'author_id' => '5', 'type' => 'joke', 'value' => 'мой ответ'],
                '6' => ['id' => '6', 'author_id' => '6', 'type' => 'joke', 'value' => 'чужой ответ'],
            ],
            'votes' => ['5' => '6', '6' => '5', '7' => '6'],
        ],
    ],
];

$projection = pbBuildPlayerProjection($voteState, 5);
$ownId = pbPublicBallotId($voteState['round'], '5');
$foreignId = pbPublicBallotId($voteState['round'], '6');
pbAssert($ownId !== '5' && $foreignId !== '6', 'ballot ids are opaque');
pbAssert($projection['round']['voting']['options'][$ownId]['author_id'] === '5', 'own authorship stays visible');
pbAssert($projection['round']['voting']['options'][$foreignId]['author_id'] === null, 'foreign authorship is masked');
pbAssert($projection['round']['voting']['options'][$foreignId]['value'] === 'чужой ответ', 'ballot content is preserved');
pbAssert($projection['round']['voting']['votes'] === ['5' => $foreignId], 'only the own vote is shipped');
pbAssert($projection['round']['voting']['voted_count'] === 3, 'vote progress counter is exposed');
pbAssert($projection['votes'] === ['5' => $foreignId], 'legacy vote mirror contains only the own vote');
pbAssert($projection['round']['submissions']['entries'] === [], 'no duplicate identifying entries while voting');
pbAssert(!isset($projection['round']['ballot_nonce']), 'private nonce is never shipped');
pbAssert(pbResolveVoteTarget($voteState['round'], $foreignId) === '6', 'server resolves anonymous target to its canonical id');
pbAssert(pbResolveVoteTarget($voteState['round'], '6') === null, 'raw foreign id cannot be submitted in a new ballot');
pbAssert(pbResolveVoteTarget($voteState['round'], 'invalid') === null, 'unknown public id is rejected');
pbAssert(array_keys(pbBuildPlayerProjection($voteState, 6)['round']['voting']['options']) === array_keys($projection['round']['voting']['options']), 'ballot identifiers are stable across players');
$nextRound = $voteState['round'];
$nextRound['ballot_nonce'] = 'different-fixture-nonce';
pbAssert(pbResolveVoteTarget($nextRound, $foreignId) === null, 'opaque ballot from a previous round is rejected');

// Bluff must not label the right answer or disclose present/future answers elsewhere.
$bluff = $voteState;
$bluff['situations_deck'] = [['truth' => 'future-fixture']];
$bluff['recent_cards'] = ['bluff' => ['fixture-card-id']];
$bluff['current_situation'] = ['text' => 'Question', 'truth' => 'right-fixture'];
$bluff['round']['mode'] = 'bluff';
$bluff['round']['family'] = 'bluff';
$bluff['round']['card_id'] = 'fixture-card-id';
$bluff['round']['prompt'] = ['body' => 'Question', 'truth' => 'right-fixture'];
$bluff['round']['submissions']['entries']['truth'] = ['id' => 'truth', 'kind' => 'truth', 'author_id' => null, 'value' => 'right-fixture'];
$bluff['round']['voting']['options']['truth'] = ['id' => 'truth', 'type' => 'truth', 'author_id' => null, 'value' => 'right-fixture'];
$truthId = pbPublicBallotId($bluff['round'], 'truth');
$projection = pbBuildPlayerProjection($bluff, 5);
pbAssert(!isset($projection['situations_deck']) && !isset($projection['recent_cards']), 'server decks and card history are private');
pbAssert(!isset($projection['round']['prompt']['truth']) && !isset($projection['current_situation']['truth']) && !isset($projection['round']['card_id']), 'no side-channel answer or card id');
pbAssert(!isset($projection['round']['voting']['options']['truth']), 'truth has no recognizable id');
pbAssert($projection['round']['voting']['options'][$truthId] === ['id' => $truthId, 'type' => 'submission', 'author_id' => null, 'value' => 'right-fixture'], 'truth looks like every other anonymous submission');
pbAssert(pbResolveVoteTarget($bluff['round'], $truthId) === 'truth', 'server scoring still identifies truth');
pbAssert(!isset($projection['round']['ballot_nonce']), 'nonce is private in bluff');
$bluff['round']['step'] = 'results';
$projection = pbBuildPlayerProjection($bluff, 5);
pbAssert($projection['round']['prompt']['truth'] === 'right-fixture', 'truth is available for the results screen');

// Direct-vote ballots are player ids by design and must stay intact.
$directVote = $voteState;
$directVote['round']['family'] = 'direct_vote';
$directVote['round']['voting']['options'] = [
    '5' => ['id' => '5', 'author_id' => '5', 'type' => 'player', 'value' => '5'],
    '6' => ['id' => '6', 'author_id' => '6', 'type' => 'player', 'value' => '6'],
];
$projection = pbBuildPlayerProjection($directVote, 5);
pbAssert($projection['round']['voting']['options']['6']['author_id'] === '6', 'direct-vote player ids are preserved');
pbAssert(pbResolveVoteTarget($directVote['round'], '6') === '6', 'direct vote still uses player ids');

// An existing round from before rollout keeps working until the next round.
$legacy = $voteState;
unset($legacy['round']['ballot_nonce']);
pbAssert(pbResolveVoteTarget($legacy['round'], '6') === '6', 'pre-upgrade in-progress ballot remains playable');

// Results step: the full vote map is public again.
$resultsState = $voteState;
$resultsState['phase'] = 'round_results';
$resultsState['round']['step'] = 'results';
$resultsState['round']['voting']['status'] = 'closed';
$projection = pbBuildPlayerProjection($resultsState, 5);
pbAssert($projection['round']['voting']['votes'] === ['5' => '6', '6' => '5', '7' => '6'], 'results expose the full vote map');

// Lobby state without a round is passed through, except hands.
$lobby = ['phase' => 'lobby', 'hands' => $hands, 'round' => null];
$projection = pbBuildPlayerProjection($lobby, 5);
pbAssert(array_map('strval', array_keys($projection['hands'])) === ['5'], 'lobby still filters hands');

echo "partybattle_projection_test: OK\n";
