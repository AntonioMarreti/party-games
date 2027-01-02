<?php

const BLOKUS_BOARD_SIZE = 20;
const BLOKUS_COLORS = ['BLUE', 'YELLOW', 'RED', 'GREEN'];

function blokusResolveTurnOwnerIndex($mode, $currentColor, $state) {
    if ($mode === 'duo') {
        if ($currentColor === 'BLUE') return 0;
        if ($currentColor === 'YELLOW') return 1;
        return -1;
    }
    if ($mode === '2player') {
        if ($currentColor === 'BLUE' || $currentColor === 'RED') return 0;
        if ($currentColor === 'YELLOW' || $currentColor === 'GREEN') return 1;
        return -1;
    }
    if ($mode === '3player') {
        if ($currentColor === 'BLUE') return 0;
        if ($currentColor === 'YELLOW') return 1;
        if ($currentColor === 'RED') return 2;
        if ($currentColor === 'GREEN') return (int) ($state['greenOwnerIndex'] ?? 0);
        return -1;
    }
    $idx = array_search($currentColor, BLOKUS_COLORS, true);
    return $idx === false ? -1 : (int) $idx;
}

// Piece Definitions (Same as engine.js but in PHP)
function getPieceDefinitions() {
    return [
        'I1' => [[0, 0]],
        'I2' => [[0, 0], [1, 0]],
        'I3' => [[0, 0], [1, 0], [2, 0]],
        'V3' => [[0, 0], [1, 0], [0, 1]],
        'I4' => [[0, 0], [1, 0], [2, 0], [3, 0]],
        'L4' => [[0, 0], [1, 0], [2, 0], [2, 1]],
        'O4' => [[0, 0], [1, 0], [0, 1], [1, 1]],
        'Z4' => [[0, 0], [1, 0], [1, 1], [2, 1]],
        'T4' => [[0, 0], [1, 0], [2, 0], [1, 1]],
        'I5' => [[0, 0], [1, 0], [2, 0], [3, 0], [4, 0]],
        'L5' => [[0, 0], [1, 0], [2, 0], [3, 0], [3, 1]],
        'P5' => [[0, 0], [1, 0], [0, 1], [1, 1], [0, 2]],
        'F5' => [[1, 0], [2, 0], [0, 1], [1, 1], [1, 2]],
        'T5' => [[0, 0], [1, 0], [2, 0], [1, 1], [1, 2]],
        'U5' => [[0, 0], [2, 0], [0, 1], [1, 1], [2, 1]],
        'V5' => [[0, 0], [0, 1], [0, 2], [1, 0], [2, 0]],
        'W5' => [[0, 0], [0, 1], [1, 1], [1, 2], [2, 2]],
        'X5' => [[1, 0], [0, 1], [1, 1], [2, 1], [1, 2]],
        'Y5' => [[0, 0], [0, 1], [1, 1], [2, 1], [3, 1]],
        'Z5' => [[0, 0], [1, 0], [1, 1], [1, 2], [2, 2]],
        'N5' => [[0, 0], [1, 0], [2, 0], [2, 1], [3, 1]],
    ];
}

// Normalizes client-supplied shape into a list of integer [x, y] offsets.
// Returns null when the payload is not a valid list of 1..5 cells.
function blokusNormalizeShapeInput($shape) {
    if (!is_array($shape) || empty($shape) || count($shape) > 5) {
        return null;
    }

    $cells = [];
    foreach ($shape as $point) {
        if (!is_array($point) || !isset($point[0], $point[1]) || count($point) !== 2) {
            return null;
        }

        $cell = [];
        foreach ([$point[0], $point[1]] as $value) {
            if (is_int($value)) {
                $cell[] = $value;
            } elseif (is_string($value) && preg_match('/^-?\d{1,2}$/', $value)) {
                $cell[] = (int) $value;
            } else {
                return null;
            }
        }
        $cells[] = $cell;
    }

    return $cells;
}

// Collision-free key for a polyomino regardless of its position on the board.
function blokusShapeKey(array $cells) {
    if (empty($cells)) {
        return '';
    }

    $minX = min(array_column($cells, 0));
    $minY = min(array_column($cells, 1));

    $normalized = [];
    foreach ($cells as $cell) {
        $normalized[] = ($cell[0] - $minX) . ',' . ($cell[1] - $minY);
    }
    sort($normalized, SORT_STRING);

    return implode(';', $normalized);
}

// Allows all 8 symmetries (4 rotations x reflection) of the canonical piece,
// but rejects a shape that does not belong to the requested piece.
function blokusPieceShapeMatches($pieceId, $shape) {
    $definitions = getPieceDefinitions();
    if (!isset($definitions[$pieceId])) {
        return false;
    }

    $canonicalKey = blokusShapeKey($definitions[$pieceId]);
    if ($canonicalKey === '') {
        return false;
    }

    $transforms = [
        [1, 0, 0, 1], [1, 0, 0, -1], [-1, 0, 0, 1], [-1, 0, 0, -1],
        [0, 1, 1, 0], [0, 1, -1, 0], [0, -1, 1, 0], [0, -1, -1, 0],
    ];

    foreach ($transforms as $transform) {
        list($a, $b, $c, $d) = $transform;
        $transformed = [];
        foreach ($shape as $cell) {
            $transformed[] = [
                $a * $cell[0] + $b * $cell[1],
                $c * $cell[0] + $d * $cell[1],
            ];
        }

        if (blokusShapeKey($transformed) === $canonicalKey) {
            return true;
        }
    }

    return false;
}

// getInitialState now doesn't create grid. It just sets mode.
// We should create grid dynamically based on mode.
// Actually, PHP state usually stores the grid. 
// We will initialize grid when mode is selected in start_match, OR 
// we default to 20x20 in getInitialState but allow overwrite.

// To support dynamic size, we can't hardcode BLOKUS_BOARD_SIZE check.

function getInitialState() {
    // Default to Standard 20x20
    $size = 20; 
    $grid = array_fill(0, $size, array_fill(0, $size, null));
    $pieces = array_keys(getPieceDefinitions());
    
    $players = [];
    foreach (BLOKUS_COLORS as $color) {
        $players[$color] = [
            'color' => $color,
            'remainingPieces' => $pieces, // List of IDs
            'hasPlayedFirstMove' => false,
            'score' => 0,
            'is_bot' => false // Ready for bots
        ];
    }

    return [
        'status' => 'setup', // setup, playing, finished
        'mode' => 'standard', // standard, 2player, 3player, duo
        'boardSize' => $size,
        'grid' => $grid,
        'players' => $players,
        'turnOrder' => BLOKUS_COLORS,
        'currentTurnIndex' => 0,
        'greenOwnerIndex' => 0, // For 3player mode: index of player who controls Green this round
        'consecutivePasses' => 0,
        'lastMoveTime' => time(),
        'history' => [], // Log of moves
        'started_at' => 0,
        'stats_recorded' => false
    ];
}

function handleGameAction($pdo, $room, $user, $data) {
    // Decode State
    $state = json_decode($room['game_state'], true);
    if (!$state) $state = getInitialState();

    $action = $data['game_action'] ?? '';

    // --- SETUP PHASE ---
    if ($state['status'] === 'setup') {
        if ($action === 'start_match') {
            if (!$room['is_host']) throw new Exception("Only host can start");

            $countStmt = $pdo->prepare("SELECT COUNT(*) FROM room_players WHERE room_id = ?");
            $countStmt->execute([$room['id']]);
            $playerCount = (int) $countStmt->fetchColumn();
            if ($playerCount < 2) {
                return ['status' => 'error', 'message' => 'Нужно минимум 2 игрока'];
            }
            
            $mode = $data['mode'] ?? 'standard';
            if (!in_array($mode, ['standard', '2player', '3player', 'duo'], true)) {
                $mode = 'standard';
            }

            if ($playerCount === 2 && in_array($mode, ['standard', '3player'], true)) {
                $mode = '2player';
            } elseif ($playerCount === 3 && $mode === 'standard') {
                $mode = '3player';
            }

            $state['mode'] = $mode;
            
            // Re-initialize for Duo if needed
            if ($mode === 'duo') {
                $state['boardSize'] = 14;
                $state['grid'] = array_fill(0, 14, array_fill(0, 14, null));
                
                // Duo uses only 2 colors? Or P1/P2 use Blue/Yellow?
                // Rules say "Player 1 covers (4,4), Player 2 covers (9,9)".
                // Usually Duo uses Purple/Orange, but we can reuse Blue/Yellow (or Blue/Red).
                // Let's stick to turnOrder 0 and 1.
                // We need to limit turn order to just 2 colors.
                $state['turnOrder'] = ['BLUE', 'YELLOW']; // Simplification for Duo
                
                // Remove unused players from state?
                unset($state['players']['RED']);
                unset($state['players']['GREEN']);
            } else {
                $state['boardSize'] = 20;
                $state['grid'] = array_fill(0, 20, array_fill(0, 20, null));
                $state['turnOrder'] = BLOKUS_COLORS;
            }

            $state['status'] = 'playing';
            $state['started_at'] = time();
            $state['stats_recorded'] = false;
            
            // Check player count to auto-adjust? 
            // For now rely on Host selection.
            
            updateGameState($room['id'], $state);
            return ['status' => 'ok', 'state' => $state];
        }
        return ['status' => 'ok', 'state' => $state];
    }

    // --- PLAYING PHASE ---
    $currentColor = $state['turnOrder'][$state['currentTurnIndex']];
    
    // Validate turn ownership based on mode
    $stmt = $pdo->prepare("SELECT user_id, is_host, is_bot FROM room_players WHERE room_id = ? ORDER BY id ASC");
    $stmt->execute([$room['id']]);
    $roomPlayers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Find my index (0 to N)
    $myPlayerIndex = -1;
    foreach ($roomPlayers as $idx => $rp) {
        if ($rp['user_id'] == $user['id']) {
            $myPlayerIndex = $idx;
            break;
        }
    }
    
    if ($myPlayerIndex === -1) throw new Exception("You are not a player");

    $isMyTurn = false;
    $mode = $state['mode'] ?? 'standard';

    if ($mode === '2player') {
        // ... (Existing 2player logic)
        if ($myPlayerIndex === 0 && ($currentColor === 'BLUE' || $currentColor === 'RED')) {
            $isMyTurn = true;
        } elseif ($myPlayerIndex === 1 && ($currentColor === 'YELLOW' || $currentColor === 'GREEN')) {
            $isMyTurn = true;
        }
    } elseif ($mode === 'duo') {
        // Player 1 (0): BLUE (Start 4,4)
        // Player 2 (1): YELLOW (Start 9,9)
        if ($myPlayerIndex === 0 && $currentColor === 'BLUE') $isMyTurn = true;
        if ($myPlayerIndex === 1 && $currentColor === 'YELLOW') $isMyTurn = true;
        
    } elseif ($mode === '3player') {
        // Player 1 (0): BLUE
        // Player 2 (1): YELLOW
        // Player 3 (2): RED
        // GREEN is shared.
        
        $greenOwnerIndex = $state['greenOwnerIndex'] ?? 0;
        
        if ($currentColor === 'BLUE' && $myPlayerIndex === 0) $isMyTurn = true;
        if ($currentColor === 'YELLOW' && $myPlayerIndex === 1) $isMyTurn = true;
        if ($currentColor === 'RED' && $myPlayerIndex === 2) $isMyTurn = true;
        
        if ($currentColor === 'GREEN') {
             // Check who controls Green this time
             if ($myPlayerIndex === $greenOwnerIndex) {
                 $isMyTurn = true;
             }
        }
    } else {
        // Standard (4 players or mapped 1-to-1)
        if (isset(BLOKUS_COLORS[$myPlayerIndex]) && BLOKUS_COLORS[$myPlayerIndex] === $currentColor) {
            $isMyTurn = true;
        }
    }

    // Override for single player / debug
    if (count($roomPlayers) === 1) $isMyTurn = true;

    if (!$isMyTurn) {
         throw new Exception("Not your turn");
    }

    if ($action === 'pass_turn') {
        $state['consecutivePasses']++;
        
        $state['history'][] = [
            'color' => $currentColor,
            'action' => 'pass'
        ];

        // Check End Game (all colors in turnOrder passed consecutively)
        $passLimit = max(2, count($state['turnOrder'] ?? BLOKUS_COLORS));
        if ($state['consecutivePasses'] >= $passLimit) {
            $state['status'] = 'finished';
            finalizeGame($pdo, $room['id'], $state);
        } else {
            blokusAdvanceTurn($pdo, $room['id'], $state);
        }

        return ['status' => 'ok', 'state' => $state];
    }

    if ($action === 'place_piece') {
        $pieceId = $data['piece_id'];
        $shape = $data['shape'];
        
        // Fix for FormData serialization issues with nested arrays
        if (is_string($shape)) {
            $decoded = json_decode($shape, true);
            if (is_array($decoded)) {
                $shape = $decoded;
            }
        }

        $shape = blokusNormalizeShapeInput($shape);
        if ($shape === null) {
            throw new Exception("Invalid piece shape");
        }
        
        $startX = (int)$data['x'];
        $startY = (int)$data['y'];

        validateMove($state, $currentColor, $pieceId, $shape, $startX, $startY);

        blokusApplyValidatedMove($pdo, $room['id'], $state, $currentColor, $pieceId, $shape, $startX, $startY);

        return ['status' => 'ok', 'state' => $state];
    }

    throw new Exception("Unknown action");
}

function blokusApplyValidatedMove($pdo, int $roomId, array &$state, string $color, string $pieceId, array $shape, int $startX, int $startY): void {
    foreach ($shape as $p) {
        $x = $startX + $p[0];
        $y = $startY + $p[1];
        $state['grid'][$y][$x] = $color;
    }

    $playerState = &$state['players'][$color];
    $playerState['remainingPieces'] = array_values(array_diff($playerState['remainingPieces'], [$pieceId]));
    $playerState['hasPlayedFirstMove'] = true;

    $state['consecutivePasses'] = 0;
    $state['lastMoveTime'] = time();
    $state['history'][] = [
        'color' => $color,
        'action' => 'place',
        'piece' => $pieceId,
        'x' => $startX,
        'y' => $startY
    ];

    blokusAdvanceTurn($pdo, $roomId, $state);
}

function blokusAdvanceTurn($pdo, $roomId, &$state) {
    // If just finished GREEN turn in 3-player mode, rotate the green owner
    $mode = $state['mode'] ?? 'standard';
    $completedTurnColor = $state['turnOrder'][$state['currentTurnIndex']];

    if ($mode === '3player' && $completedTurnColor === 'GREEN') {
        $state['greenOwnerIndex'] = ($state['greenOwnerIndex'] + 1) % 3;
    }
    
    $numColors = count($state['turnOrder']);
    $originalIndex = $state['currentTurnIndex'];
    
    // Look ahead for a playable turn
    for ($i = 0; $i < $numColors; $i++) {
        $nextIndex = ($state['currentTurnIndex'] + 1) % $numColors;
        $nextColor = $state['turnOrder'][$nextIndex];
        $player = $state['players'][$nextColor];
        
        $state['currentTurnIndex'] = $nextIndex;
        
        // If player has pieces, it's their turn
        if (!empty($player['remainingPieces'])) {
            return;
        }
        
        // If player has NO pieces, we count it as a "virtual pass" and continue search
        // BUT: if we circle back to original, everyone is empty?
        // Actually, let's check consecutive passes logic if we want strict rules.
        // But simply: If you have no pieces, you shouldn't be asked to move.
        // Game ends when "all players unable to move". 0 pieces = unable.
        // If loop completes 4 times, everyone is empty?
    }
    
    // If we exited loop without returning, it means everyone has 0 pieces.
    // Game Over.
    $state['status'] = 'finished';
    finalizeGame($pdo, $roomId, $state);
}

function validateMove($state, $color, $pieceId, $shape, $startX, $startY) {
    // 1. Check Piece Availability
    $player = $state['players'][$color];
    if (!in_array($pieceId, $player['remainingPieces'])) {
        throw new Exception("Piece already used");
    }

    // 1b. Check Piece Integrity
    // The client may rotate/flip a piece, but it must still be the same polyomino.
    if (!blokusPieceShapeMatches($pieceId, $shape)) {
        throw new Exception("Invalid piece shape");
    }

    // 2. Bounds & Overlap
    $boardSize = $state['boardSize'] ?? 20;
    
    $occupiedCoords = [];
    foreach ($shape as $p) {
        $x = $startX + $p[0];
        $y = $startY + $p[1];

        if ($x < 0 || $x >= $boardSize || $y < 0 || $y >= $boardSize) {
            throw new Exception("Out of bounds");
        }
        if ($state['grid'][$y][$x] !== null) {
            throw new Exception("Cell occupied");
        }
        $occupiedCoords[] = [$x, $y];
    }

    // 3. Adjacency Rules
    $connectsToCorner = false;
    
    // START POINTS
    $mode = $state['mode'] ?? 'standard';
    if ($mode === 'duo') {
        // Duo: Blue (P1) -> (4,4), Yellow (P2) -> (9,9)
        // Since we simplified turnOrder to [BLUE, YELLOW], index 0 is Blue, 1 is Yellow.
        if ($color === 'BLUE') $startPoints = ["4,4"];
        else $startPoints = ["9,9"];
    } else {
        // Standard (Corners)
        $max = $boardSize - 1;
        $startPoints = ["0,0", "0,{$max}", "{$max},0", "{$max},{$max}"]; 
    }

    foreach ($occupiedCoords as $c) {
        $cx = $c[0];
        $cy = $c[1];

        // Check Direct Neighbors (Sides) - MUST NOT BE SAME COLOR
        $neighbors = [[$cx+1, $cy], [$cx-1, $cy], [$cx, $cy+1], [$cx, $cy-1]];
        foreach ($neighbors as $n) {
            $nx = $n[0]; $ny = $n[1];
            if ($nx >= 0 && $nx < $boardSize && $ny >= 0 && $ny < $boardSize) {
                if ($state['grid'][$ny][$nx] === $color) {
                    throw new Exception("Cannot touch side of same color");
                }
            }
        }

        // Check Diagonal Neighbors (Corners) - MUST TOUCH AT LEAST ONE IF NOT FIRST MOVE
        $corners = [[$cx+1, $cy+1], [$cx-1, $cy-1], [$cx+1, $cy-1], [$cx-1, $cy+1]];
        foreach ($corners as $n) {
            $nx = $n[0]; $ny = $n[1];
            if ($nx >= 0 && $nx < $boardSize && $ny >= 0 && $ny < $boardSize) {
                if ($state['grid'][$ny][$nx] === $color) {
                    $connectsToCorner = true;
                }
            }
        }
    }

    if (!$player['hasPlayedFirstMove']) {
        // Must cover a board corner/start point
        $coversStartPoint = false;
        foreach ($occupiedCoords as $c) {
            if (in_array("{$c[0]},{$c[1]}", $startPoints)) {
                $coversStartPoint = true;
                break;
            }
        }
        if (!$coversStartPoint) throw new Exception("First move must cover your start point");
    } else {
        if (!$connectsToCorner) throw new Exception("Must connect to corner of same color");
    }
}

function finalizeGame($pdo, $roomId, &$state) {
    if (!empty($state['stats_recorded'])) {
        return;
    }

    // 1. Calculate Raw Scores for each Color
    $rawScores = [];
    $definitions = getPieceDefinitions();
    
    foreach ($state['players'] as $color => $p) {
        $points = 0;
        $unplacedSquares = 0;
        foreach ($p['remainingPieces'] as $pid) {
            $def = $definitions[$pid];
            $unplacedSquares += count($def);
        }
        
        $points -= $unplacedSquares;
        
        if (empty($p['remainingPieces'])) {
            $points += 15;
            // Check last piece
            $lastMove = null;
            for ($i = count($state['history']) - 1; $i >= 0; $i--) {
                if ($state['history'][$i]['color'] === $color && $state['history'][$i]['action'] === 'place') {
                    $lastMove = $state['history'][$i];
                    break;
                }
            }
            if ($lastMove && $lastMove['piece'] === 'I1') { // Monomino
                $points += 5;
            }
        }
        $rawScores[$color] = $points;
    }

    // 2. Aggregate Scores based on Mode
    $finalPlayerScores = []; // playerId -> score
    $mode = $state['mode'] ?? 'standard';

    // Get User IDs
    $stmt = $pdo->prepare("SELECT user_id FROM room_players WHERE room_id = ? ORDER BY id ASC");
    $stmt->execute([$roomId]);
    $uids = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (empty($uids)) return;

    if ($mode === '2player' && count($uids) >= 2) {
        // P1 (uids[0]) = Blue + Red
        $finalPlayerScores[$uids[0]] = $rawScores['BLUE'] + $rawScores['RED'];
        
        // P2 (uids[1]) = Yellow + Green
        $finalPlayerScores[$uids[1]] = $rawScores['YELLOW'] + $rawScores['GREEN'];

    } elseif ($mode === '3player' && count($uids) >= 3) {
        // P1 = Blue
        $finalPlayerScores[$uids[0]] = $rawScores['BLUE'];
        // P2 = Yellow
        $finalPlayerScores[$uids[1]] = $rawScores['YELLOW'];
        // P3 = Red
        $finalPlayerScores[$uids[2]] = $rawScores['RED'];
        // Green ignored
    } else {
        // Standard & Duo: Map 1-to-1 based on active colors
        foreach (BLOKUS_COLORS as $idx => $c) {
            if (isset($uids[$idx]) && array_key_exists($c, $rawScores)) {
                $finalPlayerScores[$uids[$idx]] = $rawScores[$c];
            }
        }
    }

    // Save logic: We need to adapt the playersData structure
    // original code was sorting by color scores. Now we sort by Player Scores.
    
    arsort($finalPlayerScores);
    
    $playersData = [];
    $rank = 1;
    $prevScore = null;
    $realRank = 1;

    foreach ($finalPlayerScores as $uid => $score) {
        if ($prevScore !== null && $score < $prevScore) {
            $rank = $realRank;
        }
        $playersData[] = [
            'user_id' => $uid,
            'score' => $score,
            'rank' => $rank
        ];
        $prevScore = $score;
        $realRank++;
    }

    // Store display scores in state (for client to see color breakdown, we keep finalScores as map color->score?)
    // Actually, client might want to see P1 vs P2.
    // Let's store 'finalScores' as the RAW color scores, and 'gameResult' as the aggregated info.
    $state['finalScores'] = $rawScores; 
    $state['gameResults'] = $playersData; // For client to show "Winner: Player 1"

    // 3. Save Stats to DB
    global $routes; 
    $statsFile = __DIR__ . '/../actions/stats.php';
    if (file_exists($statsFile)) {
        require_once $statsFile;
        if (function_exists('recordGameStats')) {
             $roomStmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
             $roomStmt->execute([$roomId]);
             $roomInfo = $roomStmt->fetch(PDO::FETCH_ASSOC);
             if ($roomInfo) {
                 $startedAt = (int) ($state['started_at'] ?? 0);
                 $duration = $startedAt > 0 ? max(0, time() - $startedAt) : 0;
                 recordGameStats($pdo, $roomInfo, $playersData, $duration);
                 $state['stats_recorded'] = true;
             }
        }
    }
}

// === SERVER-SIDE BLOKUS BOT ENGINE (Wave B1) ===

function blokusGetPieceDifficulty(string $pieceId): int
{
    static $difficulty = [
        'X5' => 10, 'F5' => 8, 'W5' => 8, 'Z5' => 8, 'N5' => 7,
        'Y5' => 6, 'T5' => 6, 'P5' => 6, 'U5' => 5, 'V5' => 5,
        'L5' => 4, 'I5' => 3,
        'Z4' => 4, 'T4' => 4, 'L4' => 3, 'I4' => 2, 'O4' => 2,
        'I3' => 1, 'V3' => 1, 'I2' => 1, 'I1' => 0,
    ];
    return $difficulty[$pieceId] ?? 0;
}

function blokusGetUniqueOrientations(string $pieceId): array
{
    static $cache = [];
    if (isset($cache[$pieceId])) {
        return $cache[$pieceId];
    }

    $defs = getPieceDefinitions();
    if (!isset($defs[$pieceId])) {
        return [];
    }

    $base = $defs[$pieceId];
    $results = [];
    $seen = [];

    foreach ([false, true] as $flipped) {
        for ($rot = 0; $rot < 4; $rot++) {
            $coords = $base;
            if ($flipped) {
                $coords = array_map(static fn(array $p): array => [-$p[0], $p[1]], $coords);
            }
            for ($r = 0; $r < $rot; $r++) {
                $coords = array_map(static fn(array $p): array => [-$p[1], $p[0]], $coords);
            }

            $minX = min(array_column($coords, 0));
            $minY = min(array_column($coords, 1));
            $norm = array_map(static fn(array $p): array => [$p[0] - $minX, $p[1] - $minY], $coords);

            $key = blokusShapeKey($norm);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $results[] = $norm;
            }
        }
    }

    $cache[$pieceId] = $results;
    return $results;
}

function blokusGetStartPointsForColor(string $color, string $mode, int $boardSize): array
{
    if ($mode === 'duo') {
        return $color === 'BLUE' ? [[4, 4]] : [[9, 9]];
    }
    $max = $boardSize - 1;
    // Order preferred corner by color, while allowing any free corner per validateMove rules
    $all = [
        'BLUE' => [0, 0],
        'YELLOW' => [$max, 0],
        'RED' => [$max, $max],
        'GREEN' => [0, $max],
    ];
    $ordered = [];
    if (isset($all[$color])) {
        $ordered[] = $all[$color];
    }
    foreach ($all as $c => $pt) {
        if ($c !== $color) {
            $ordered[] = $pt;
        }
    }
    return $ordered;
}

function blokusIsPlacementValidFast(
    array $grid,
    int $boardSize,
    string $color,
    bool $hasPlayedFirstMove,
    string $mode,
    array $shape,
    int $startX,
    int $startY
): bool {
    $connectsToCorner = false;
    $coversStartPoint = false;
    $startPointKeys = null;
    if (!$hasPlayedFirstMove) {
        $startPointKeys = [];
        if ($mode === 'duo') {
            $startPointKeys[$color === 'BLUE' ? '4,4' : '9,9'] = true;
        } else {
            $max = $boardSize - 1;
            $startPointKeys["0,0"] = true;
            $startPointKeys["0,{$max}"] = true;
            $startPointKeys["{$max},0"] = true;
            $startPointKeys["{$max},{$max}"] = true;
        }
    }

    foreach ($shape as $p) {
        $x = $startX + $p[0];
        $y = $startY + $p[1];

        if ($x < 0 || $x >= $boardSize || $y < 0 || $y >= $boardSize) {
            return false;
        }
        if ($grid[$y][$x] !== null) {
            return false;
        }

        // Cannot touch orthogonally with same color
        if ($x + 1 < $boardSize && $grid[$y][$x + 1] === $color) return false;
        if ($x - 1 >= 0 && $grid[$y][$x - 1] === $color) return false;
        if ($y + 1 < $boardSize && $grid[$y + 1][$x] === $color) return false;
        if ($y - 1 >= 0 && $grid[$y - 1][$x] === $color) return false;

        if (!$hasPlayedFirstMove) {
            if (isset($startPointKeys["{$x},{$y}"])) {
                $coversStartPoint = true;
            }
        } elseif (!$connectsToCorner) {
            if (
                ($x + 1 < $boardSize && $y + 1 < $boardSize && $grid[$y + 1][$x + 1] === $color)
                || ($x - 1 >= 0 && $y - 1 >= 0 && $grid[$y - 1][$x - 1] === $color)
                || ($x + 1 < $boardSize && $y - 1 >= 0 && $grid[$y - 1][$x + 1] === $color)
                || ($x - 1 >= 0 && $y + 1 < $boardSize && $grid[$y + 1][$x - 1] === $color)
            ) {
                $connectsToCorner = true;
            }
        }
    }

    return $hasPlayedFirstMove ? $connectsToCorner : $coversStartPoint;
}

function blokusFindExpansionCorners(array $grid, int $boardSize, string $color): array
{
    $targets = [];
    for ($y = 0; $y < $boardSize; $y++) {
        for ($x = 0; $x < $boardSize; $x++) {
            if ($grid[$y][$x] !== null) {
                continue;
            }
            $isDiag = (
                ($x + 1 < $boardSize && $y + 1 < $boardSize && $grid[$y + 1][$x + 1] === $color)
                || ($x - 1 >= 0 && $y - 1 >= 0 && $grid[$y - 1][$x - 1] === $color)
                || ($x + 1 < $boardSize && $y - 1 >= 0 && $grid[$y - 1][$x + 1] === $color)
                || ($x - 1 >= 0 && $y + 1 < $boardSize && $grid[$y + 1][$x - 1] === $color)
            );
            if (!$isDiag) {
                continue;
            }
            $isOrtho = (
                ($x + 1 < $boardSize && $grid[$y][$x + 1] === $color)
                || ($x - 1 >= 0 && $grid[$y][$x - 1] === $color)
                || ($y + 1 < $boardSize && $grid[$y + 1][$x] === $color)
                || ($y - 1 >= 0 && $grid[$y - 1][$x] === $color)
            );
            if (!$isOrtho) {
                $targets[] = [$x, $y];
            }
        }
    }
    shuffle($targets);
    return $targets;
}

function blokusEvaluateMoveStrategic(array $state, string $color, string $pieceId, array $shape, int $startX, int $startY): float
{
    $grid = $state['grid'];
    $boardSize = (int) ($state['boardSize'] ?? 20);
    $pieceSize = count($shape);
    $score = ($pieceSize * 1000.0) + (blokusGetPieceDifficulty($pieceId) * 150.0);

    $cornersOpened = 0;
    $blockingOpponents = 0;
    $center = ($boardSize - 1) / 2.0;
    $avgDistToCenter = 0.0;

    $placedSet = [];
    foreach ($shape as $p) {
        $placedSet[($startX + $p[0]) . ',' . ($startY + $p[1])] = true;
    }

    foreach ($shape as $p) {
        $x = $startX + $p[0];
        $y = $startY + $p[1];
        $avgDistToCenter += abs($x - $center) + abs($y - $center);

        $diags = [[$x + 1, $y + 1], [$x - 1, $y - 1], [$x + 1, $y - 1], [$x - 1, $y + 1]];
        foreach ($diags as [$dx, $dy]) {
            if ($dx >= 0 && $dx < $boardSize && $dy >= 0 && $dy < $boardSize && $grid[$dy][$dx] === null && !isset($placedSet["{$dx},{$dy}"])) {
                $blocked = false;
                foreach ([[$dx + 1, $dy], [$dx - 1, $dy], [$dx, $dy + 1], [$dx, $dy - 1]] as [$ox, $oy]) {
                    if ($ox >= 0 && $ox < $boardSize && $oy >= 0 && $oy < $boardSize) {
                        if ($grid[$oy][$ox] === $color || isset($placedSet["{$ox},{$oy}"])) {
                            $blocked = true;
                            break;
                        }
                    }
                }
                if (!$blocked) {
                    $cornersOpened++;
                }
            }
        }

        foreach ([[$x + 1, $y], [$x - 1, $y], [$x, $y + 1], [$x, $y - 1]] as [$ox, $oy]) {
            if ($ox >= 0 && $ox < $boardSize && $oy >= 0 && $oy < $boardSize) {
                $other = $grid[$oy][$ox];
                if ($other !== null && $other !== $color) {
                    $blockingOpponents++;
                }
            }
        }
    }

    $score += ($cornersOpened * 60.0) + ($blockingOpponents * 100.0);
    $remCount = count($state['players'][$color]['remainingPieces'] ?? []);
    if ($remCount > 8) {
        $score -= ($avgDistToCenter / max(1, $pieceSize)) * 20.0;
    }

    return $score;
}

function blokusEvaluateFutureMobility(array $state, string $color, string $pieceId, array $shape, int $startX, int $startY): float
{
    $boardSize = (int) ($state['boardSize'] ?? 20);
    $virtualGrid = $state['grid'];
    foreach ($shape as $p) {
        $virtualGrid[$startY + $p[1]][$startX + $p[0]] = $color;
    }

    $nextCorners = blokusFindExpansionCorners($virtualGrid, $boardSize, $color);
    if (empty($nextCorners)) {
        return -5000.0;
    }

    $mobilityScore = count($nextCorners) * 100.0;
    $defs = getPieceDefinitions();
    $remaining = array_values(array_filter(
        $state['players'][$color]['remainingPieces'] ?? [],
        static fn(string $id): bool => $id !== $pieceId
    ));
    usort($remaining, static fn(string $a, string $b): int => count($defs[$b] ?? []) <=> count($defs[$a] ?? []));

    $sampleCorners = array_slice($nextCorners, 0, 5);
    $mode = (string) ($state['mode'] ?? 'standard');
    $reachable = 0;

    foreach (array_slice($remaining, 0, 3) as $futureId) {
        $orients = array_slice(blokusGetUniqueOrientations($futureId), 0, 2);
        $canPlace = false;
        foreach ($orients as $fShape) {
            foreach ($sampleCorners as [$cx, $cy]) {
                foreach ($fShape as [$px, $py]) {
                    if (blokusIsPlacementValidFast($virtualGrid, $boardSize, $color, true, $mode, $fShape, $cx - $px, $cy - $py)) {
                        $canPlace = true;
                        break 3;
                    }
                }
            }
        }
        if ($canPlace) {
            $reachable++;
        }
    }

    return $mobilityScore + ($reachable * 500.0);
}

function blokusChooseBotMove(array $state, string $color, string $difficulty = 'medium'): ?array
{
    $playerState = $state['players'][$color] ?? null;
    if (!$playerState || empty($playerState['remainingPieces'])) {
        return null;
    }

    $grid = $state['grid'];
    $boardSize = (int) ($state['boardSize'] ?? 20);
    $mode = (string) ($state['mode'] ?? 'standard');
    $hasPlayedFirst = !empty($playerState['hasPlayedFirstMove']);
    $diff = strtolower($difficulty);

    $corners = $hasPlayedFirst
        ? blokusFindExpansionCorners($grid, $boardSize, $color)
        : array_values(array_filter(
            blokusGetStartPointsForColor($color, $mode, $boardSize),
            static fn(array $pt): bool => isset($grid[$pt[1]]) && array_key_exists($pt[0], $grid[$pt[1]]) && $grid[$pt[1]][$pt[0]] === null
        ));

    if (empty($corners)) {
        return null;
    }

    $defs = getPieceDefinitions();
    $remaining = array_values($playerState['remainingPieces']);
    shuffle($remaining);

    if ($diff !== 'easy') {
        usort($remaining, static function (string $a, string $b) use ($defs): int {
            $lenDiff = count($defs[$b] ?? []) <=> count($defs[$a] ?? []);
            if ($lenDiff !== 0) {
                return $lenDiff;
            }
            return blokusGetPieceDifficulty($b) <=> blokusGetPieceDifficulty($a);
        });
    }

    $maxChecks = $diff === 'hard' ? 2800 : ($diff === 'medium' ? 1400 : 500);
    $candidates = [];
    $seenMoves = [];
    $checks = 0;

    foreach ($remaining as $pieceId) {
        $orientations = blokusGetUniqueOrientations($pieceId);
        foreach ($orientations as $shape) {
            foreach ($corners as [$cx, $cy]) {
                foreach ($shape as [$px, $py]) {
                    $startX = $cx - $px;
                    $startY = $cy - $py;
                    if ($startX < -5 || $startX >= $boardSize || $startY < -5 || $startY >= $boardSize) {
                        continue;
                    }
                    $checks++;
                    if (blokusIsPlacementValidFast($grid, $boardSize, $color, $hasPlayedFirst, $mode, $shape, $startX, $startY)) {
                        $moveKey = $pieceId . ':' . $startX . ':' . $startY . ':' . blokusShapeKey($shape);
                        if (!isset($seenMoves[$moveKey])) {
                            $seenMoves[$moveKey] = true;
                            $move = [
                                'piece_id' => $pieceId,
                                'shape' => $shape,
                                'x' => $startX,
                                'y' => $startY,
                                'score' => $diff === 'easy' ? 0.0 : blokusEvaluateMoveStrategic($state, $color, $pieceId, $shape, $startX, $startY),
                            ];
                            $candidates[] = $move;
                            if ($diff === 'easy' && count($candidates) >= 6) {
                                break 4;
                            }
                        }
                    }
                    if ($checks >= $maxChecks && !empty($candidates)) {
                        break 4;
                    }
                }
            }
        }
    }

    // Guaranteed fallback scan (smallest pieces first) if budget ran out with 0 candidates
    if (empty($candidates)) {
        $smallFirst = $remaining;
        usort($smallFirst, static fn(string $a, string $b): int => count($defs[$a] ?? []) <=> count($defs[$b] ?? []));
        foreach ($smallFirst as $pieceId) {
            foreach (blokusGetUniqueOrientations($pieceId) as $shape) {
                foreach ($corners as [$cx, $cy]) {
                    foreach ($shape as [$px, $py]) {
                        $startX = $cx - $px;
                        $startY = $cy - $py;
                        if (blokusIsPlacementValidFast($grid, $boardSize, $color, $hasPlayedFirst, $mode, $shape, $startX, $startY)) {
                            return [
                                'piece_id' => $pieceId,
                                'shape' => $shape,
                                'x' => $startX,
                                'y' => $startY,
                            ];
                        }
                    }
                }
            }
        }
        return null;
    }

    if ($diff === 'easy') {
        return $candidates[array_rand($candidates)];
    }

    usort($candidates, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

    if ($diff === 'medium') {
        $topK = min(count($candidates), 3);
        return $candidates[mt_rand(0, $topK - 1)];
    }

    // Hard: lookahead mobility on top 6 moves
    $topN = array_slice($candidates, 0, 6);
    foreach ($topN as &$cand) {
        $cand['score'] += blokusEvaluateFutureMobility($state, $color, $cand['piece_id'], $cand['shape'], $cand['x'], $cand['y']);
    }
    unset($cand);
    usort($topN, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

    return $topN[0];
}

function blokusFindPendingBotAction(array $state, array $players): ?array
{
    if (($state['status'] ?? '') !== 'playing') {
        return null;
    }
    $turnOrder = $state['turnOrder'] ?? BLOKUS_COLORS;
    $turnIndex = (int) ($state['currentTurnIndex'] ?? 0);
    $currentColor = $turnOrder[$turnIndex] ?? null;
    if ($currentColor === null) {
        return null;
    }

    $mode = (string) ($state['mode'] ?? 'standard');
    $ownerIdx = blokusResolveTurnOwnerIndex($mode, $currentColor, $state);
    if ($ownerIdx < 0 || !isset($players[$ownerIdx])) {
        return null;
    }

    $owner = $players[$ownerIdx];
    if (empty($owner['is_bot'])) {
        return null;
    }

    $diff = strtolower((string) ($owner['bot_difficulty'] ?? 'medium'));
    if (!in_array($diff, ['easy', 'medium', 'hard'], true)) {
        $diff = 'medium';
    }

    return [
        'bot_user_id' => (string) ($owner['id'] ?? $owner['user_id'] ?? ''),
        'color' => $currentColor,
        'difficulty' => $diff,
        'delay_ms' => 1150,
    ];
}

function blokusAdvanceBotStep($pdo, array $room, array $state, array $players): array
{
    $pending = blokusFindPendingBotAction($state, $players);
    if ($pending === null) {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $color = (string) $pending['color'];
    $roomId = (int) ($room['id'] ?? 0);
    $move = blokusChooseBotMove($state, $color, $pending['difficulty']);

    if ($move !== null) {
        validateMove($state, $color, $move['piece_id'], $move['shape'], (int) $move['x'], (int) $move['y']);
        blokusApplyValidatedMove($pdo, $roomId, $state, $color, $move['piece_id'], $move['shape'], (int) $move['x'], (int) $move['y']);
    } else {
        $state['consecutivePasses'] = (int) ($state['consecutivePasses'] ?? 0) + 1;
        $state['lastMoveTime'] = time();
        $state['history'][] = [
            'color' => $color,
            'action' => 'pass',
        ];
        $passLimit = max(2, count($state['turnOrder'] ?? BLOKUS_COLORS));
        if ($state['consecutivePasses'] >= $passLimit) {
            $state['status'] = 'finished';
            if ($pdo && $roomId > 0) {
                finalizeGame($pdo, $roomId, $state);
            }
        } else {
            blokusAdvanceTurn($pdo, $roomId, $state);
        }
    }

    return ['changed' => true, 'acted' => true, 'state' => $state];
}
