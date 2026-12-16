<?php

require_once __DIR__ . '/../server/games/blokus.php';

function blokusAssert($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

// Canonical shapes are accepted as-is.
blokusAssert(blokusPieceShapeMatches('I1', [[0, 0]]), 'I1 canonical');
blokusAssert(blokusPieceShapeMatches('I3', [[0, 0], [1, 0], [2, 0]]), 'I3 canonical');

// Rotations and reflections of the same polyomino are allowed.
blokusAssert(blokusPieceShapeMatches('I3', [[0, 0], [0, 1], [0, 2]]), 'I3 rotated');
blokusAssert(blokusPieceShapeMatches('L4', [[0, 0], [-1, 0], [-2, 0], [-2, 1]]), 'L4 mirrored');
blokusAssert(blokusPieceShapeMatches('T4', [[0, 0], [0, 1], [0, 2], [-1, 1]]), 'T4 rotated');

// A shape that does not belong to the requested piece is rejected.
blokusAssert(!blokusPieceShapeMatches('I5', [[0, 0]]), 'I5 cannot be one cell');
blokusAssert(!blokusPieceShapeMatches('I5', [[0, 0], [1, 0], [2, 0], [3, 0]]), 'I5 cannot be four cells');
blokusAssert(!blokusPieceShapeMatches('O4', [[0, 0], [1, 0], [2, 0], [3, 0]]), 'O4 cannot be I4');
blokusAssert(!blokusPieceShapeMatches('I1', [[0, 0], [1, 0]]), 'I1 cannot be two cells');
blokusAssert(!blokusPieceShapeMatches('I1', [[0, 0], [0, 0]]), 'duplicate cells are rejected');
blokusAssert(!blokusPieceShapeMatches('UNKNOWN', [[0, 0]]), 'unknown piece');

// Malformed payloads are rejected before they reach the board.
blokusAssert(blokusNormalizeShapeInput([[0, 0], [1, 0]]) === [[0, 0], [1, 0]], 'strict integer payload');
blokusAssert(blokusNormalizeShapeInput([['0', '1'], [1, 2]]) === [[0, 1], [1, 2]], 'numeric strings are coerced');
blokusAssert(blokusNormalizeShapeInput('[[0,0]]') === null, 'string payload must be decoded first');
blokusAssert(blokusNormalizeShapeInput([[0, 0, 0]]) === null, 'cell must have two coordinates');
blokusAssert(blokusNormalizeShapeInput([['x', 0]]) === null, 'non-numeric coordinate');
blokusAssert(blokusNormalizeShapeInput([]) === null, 'empty shape');
blokusAssert(blokusNormalizeShapeInput(array_fill(0, 6, [0, 0])) === null, 'shape with more than five cells');

// validateMove applies the integrity check before mutating the board.
$grid = array_fill(0, 20, array_fill(0, 20, null));
$grid[4][4] = 'BLUE';
$state = [
    'mode' => 'standard',
    'boardSize' => 20,
    'grid' => $grid,
    'players' => [
        'BLUE' => ['remainingPieces' => ['I1', 'I5'], 'hasPlayedFirstMove' => true],
    ],
];

validateMove($state, 'BLUE', 'I1', [[0, 0]], 5, 5);

$tamperedRejected = false;
try {
    validateMove($state, 'BLUE', 'I5', [[0, 0]], 5, 5);
} catch (Exception $e) {
    $tamperedRejected = true;
}
blokusAssert($tamperedRejected, 'validateMove rejects a truncated piece');

echo "blokus_shape_validation_test: OK\n";
