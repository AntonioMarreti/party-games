<?php
// server/games/wordclash.php
require_once __DIR__ . '/../lib/wordclash_dictionary.php';

// Cache for loaded words to avoid re-reading file on every check in the same request
$wordCache = [];
$targetCache = [];

// Load words by length
function loadWords($length = 5)
{
    global $wordCache;
    if (isset($wordCache[$length]))
        return $wordCache[$length];

    $file = __DIR__ . '/../../words/russian_' . $length . '.json';
    if (!file_exists($file)) {
        return ['пират', 'слово', 'игра']; // Fallback
    }
    $words = json_decode(file_get_contents($file), true);
    $result = is_array($words) ? $words : [];

    // Normalize words just in case
    $result = array_map(function ($w) {
        return mb_strtolower(trim($w), 'UTF-8');
    }, $result);

    $wordCache[$length] = $result;
    return $result;
}

// Load words used exclusively for picking the secret word
function loadTargetWords($length = 5)
{
    global $targetCache;
    if (isset($targetCache[$length]))
        return $targetCache[$length];

    global $pdo;
    $result = wc_dict_active_targets($pdo instanceof PDO ? $pdo : null, (int) $length);

    if (empty($result)) {
        return loadWords($length); // Last-resort fallback to keep game startup safe.
    }

    $targetCache[$length] = $result;
    return $result;
}

// Validate word exists in dictionary
function isValidWord($word, $length)
{
    $words = loadWords($length);
    return in_array(mb_strtolower(trim($word), 'UTF-8'), $words);
}

function getInitialState()
{
    return [
        'phase' => 'setup', // NEW: setup, playing, intermission, game_over
        'word_length' => 5, // Default
        'round_count' => null, // null = infinite
        'attempt_limit' => 6,
        'current_round' => 0,
        'secret_word' => '',
        'history' => [],
        'scores' => [],
        'winner_id' => null,
        'game_over' => false,
        'started_at' => null,
        'stats_recorded' => false
    ];
}

function handleGameAction($pdo, $room, $user, $postData)
{
    $state = json_decode($room['game_state'], true);
    $type = $postData['type'];

    // --- CONFIGURE GAME (Setup Phase) ---
    if ($type === 'configure_game') {
        if (!$room['is_host'])
            return ['error' => 'Only host can configure game'];
        if ($state['phase'] !== 'setup')
            return ['error' => 'Game already started'];

        $wordLength = isset($postData['word_length']) ? (int) $postData['word_length'] : ($state['word_length'] ?? 5);

        $roundCount = $state['round_count'];
        if (isset($postData['round_count'])) {
            $roundCount = $postData['round_count'];
            if ($roundCount === 'null' || $roundCount === '')
                $roundCount = null;
            else
                $roundCount = (int) $roundCount;
        }

        $shouldStart = isset($postData['start']) && ($postData['start'] === true || $postData['start'] === 'true' || $postData['start'] === '1');

        // Validate
        if (!in_array($wordLength, [5, 6, 7])) {
            return ['error' => 'Invalid word length'];
        }

        // Update state with new settings
        $state['word_length'] = $wordLength;
        $state['round_count'] = $roundCount; // null or number

        // Only start game if 'start' flag is true
        if ($shouldStart) {
            // Load word list and select secret word
            $words = loadTargetWords($wordLength);
            if (empty($words)) {
                return ['error' => 'Word database not found'];
            }

            $state['current_round'] = 1;
            $state['secret_word'] = $words[array_rand($words)];
            $state['phase'] = 'playing';
            $state['history'] = [];
            $state['scores'] = [];
            $state['started_at'] = time();
            $state['stats_recorded'] = false;
        }

        updateGameState($room['id'], $state);
        return ['status' => 'ok'];
    }

    // --- NEXT ROUND (Intermission Phase) ---
    if ($type === 'next_round') {
        if (!$room['is_host'])
            return ['error' => 'Only host can start next round'];
        if ($state['phase'] !== 'intermission')
            return ['error' => 'Not in intermission'];

        $words = loadTargetWords($state['word_length']);
        $state['current_round']++;
        $state['secret_word'] = $words[array_rand($words)];
        $state['history'] = [];
        $state['winner_id'] = null;
        $state['game_over'] = false;
        $state['phase'] = 'playing';

        updateGameState($room['id'], $state);
        return ['status' => 'ok'];
    }

    // --- RESTART / NEXT ROUND ---
    if ($type === 'restart') {
        if (!$room['is_host'])
            return ['error' => 'Only host can restart'];

        $wordLength = $state['word_length'] ?? 5;
        $words = loadTargetWords($wordLength);

        $state['secret_word'] = $words[array_rand($words)];
        $state['current_round'] = ($state['current_round'] ?? 0) + 1;
        $state['history'] = [];
        $state['winner_id'] = null;
        $state['game_over'] = false;
        $state['phase'] = 'playing';

        updateGameState($room['id'], $state);
        return ['status' => 'ok'];
    }

    // --- SUBMIT GUESS ---
    if ($type === 'submit_guess') {
        if (!empty($state['game_over']))
            return ['status' => 'error', 'message' => 'Game is over'];
        if (($state['phase'] ?? '') !== 'playing')
            return ['status' => 'error', 'message' => 'Round is not active'];

        // Set internal encoding to be safe
        mb_internal_encoding("UTF-8");

        $guess = mb_strtolower(trim($postData['word']), 'UTF-8');
        $wordLength = (int) ($state['word_length'] ?? 5);

        // 1. Validate Length
        $actualLen = mb_strlen($guess, 'UTF-8');
        if ($actualLen !== $wordLength) {
            return ['status' => 'error', 'message' => "Слово '$guess' ($actualLen) должно быть из $wordLength букв"];
        }

        // 2. Validate Dictionary
        $words = loadWords($wordLength);
        if (!in_array($guess, $words)) {
            $count = count($words);
            return ['status' => 'error', 'message' => "Слова '$guess' нет в базе ($count слов)"];
        }

        // 2.1 Check for Duplicates (Round History)
        if (isset($state['history'])) {
            foreach ($state['history'] as $entry) {
                if ($entry['word'] === $guess) {
                    return ['status' => 'error', 'message' => "Это слово уже было использовано!"];
                }
            }
        }

        // 3. Calculate Pattern (2 = Green, 1 = Yellow, 0 = Grey)
        $secret = $state['secret_word'];
        $secretArr = mb_str_split($secret);
        $guessArr = mb_str_split($guess);
        $length = mb_strlen($secret);

        $pattern = array_fill(0, $length, 0);
        $secretUsed = array_fill(0, $length, false);
        $guessUsed = array_fill(0, $length, false);

        // Pass 1: Greens (Exact matches)
        for ($i = 0; $i < $length; $i++) {
            if ($guessArr[$i] === $secretArr[$i]) {
                $pattern[$i] = 2;
                $secretUsed[$i] = true;
                $guessUsed[$i] = true;
            }
        }

        // Pass 2: Yellows (Wrong position)
        for ($i = 0; $i < $length; $i++) {
            if ($guessUsed[$i])
                continue;
            for ($j = 0; $j < $length; $j++) {
                if (!$secretUsed[$j] && $guessArr[$i] === $secretArr[$j]) {
                    $pattern[$i] = 1;
                    $secretUsed[$j] = true;
                    break;
                }
            }
        }

        // 4. Calculate Score & Add to History
        $points = 0;
        foreach ($pattern as $p) {
            if ($p === 2)
                $points += 2;
            elseif ($p === 1)
                $points += 1;
        }

        // Init score if needed
        if (!isset($state['scores']))
            $state['scores'] = [];
        if (!isset($state['scores'][$user['id']]))
            $state['scores'][$user['id']] = 0;

        $state['scores'][$user['id']] += $points;

        $entry = [
            'user_id' => $user['id'],
            'word' => $guess,
            'pattern' => $pattern,
            'score_delta' => $points, // Store detailed delta for animations
            'timestamp' => time()
        ];

        $state['history'][] = $entry;

        // 5. Check Row Win (Word guessed correctly)
        if ($guess === $secret) {
            $state['winner_id'] = $user['id'];
            $state['scores'][$user['id']] += 10; // Bonus for winning the round
            wcFinishCurrentRound($pdo, $room, $state);
        } else {
            $roomPlayers = function_exists('botRuntimeFetchRoomPlayers')
                ? botRuntimeFetchRoomPlayers($pdo, (int) ($room['id'] ?? 0))
                : [];
            wcMaybeFinishOnExhaustedAttempts($pdo, $room, $state, $roomPlayers);
        }

        updateGameState($room['id'], $state);

        return ['status' => 'ok'];
    }

    if ($type === 'tick') {
        $roomPlayers = function_exists('botRuntimeFetchRoomPlayers')
            ? botRuntimeFetchRoomPlayers($pdo, (int) ($room['id'] ?? 0))
            : [];
        $stepResult = wcAdvanceBotStep($pdo, $room, $state, $roomPlayers);
        if (!empty($stepResult['changed'])) {
            updateGameState($room['id'], $state);
        }
        return ['status' => 'ok', 'changed' => !empty($stepResult['changed'])];
    }

    return ['status' => 'ok'];
}

function wcCalculatePattern(string $secret, string $guess): array
{
    $secretArr = mb_str_split($secret);
    $guessArr = mb_str_split($guess);
    $length = count($secretArr);

    $pattern = array_fill(0, $length, 0);
    $secretUsed = array_fill(0, $length, false);
    $guessUsed = array_fill(0, $length, false);

    // Pass 1: Greens (Exact matches)
    for ($i = 0; $i < $length; $i++) {
        if (($guessArr[$i] ?? '') === ($secretArr[$i] ?? null)) {
            $pattern[$i] = 2;
            $secretUsed[$i] = true;
            $guessUsed[$i] = true;
        }
    }

    // Pass 2: Yellows (Wrong position)
    for ($i = 0; $i < $length; $i++) {
        if ($guessUsed[$i]) {
            continue;
        }
        for ($j = 0; $j < $length; $j++) {
            if (!$secretUsed[$j] && ($guessArr[$i] ?? '') === ($secretArr[$j] ?? null)) {
                $pattern[$i] = 1;
                $secretUsed[$j] = true;
                break;
            }
        }
    }

    return $pattern;
}

function wcFinishCurrentRound($pdo, array $room, array &$state): void
{
    $isFinal = ($state['round_count'] !== null && (int) ($state['current_round'] ?? 0) >= (int) $state['round_count']);
    if ($isFinal) {
        $state['phase'] = 'game_over';
        $state['game_over'] = true;
        wcRecordFinalStatsIfNeeded($pdo, $room, $state);
    } else {
        $state['phase'] = 'intermission';
        $state['game_over'] = false;
    }
}

function wcMaybeFinishOnExhaustedAttempts($pdo, array $room, array &$state, array $players): bool
{
    if (($state['phase'] ?? '') !== 'playing' || !empty($state['winner_id']) || !empty($state['game_over'])) {
        return false;
    }
    if (empty($players)) {
        return false;
    }

    $limit = max(1, (int) ($state['attempt_limit'] ?? 6));
    $counts = [];
    foreach (($state['history'] ?? []) as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $uid = (string) ($entry['user_id'] ?? '');
        if ($uid !== '') {
            $counts[$uid] = ($counts[$uid] ?? 0) + 1;
        }
    }

    $checked = 0;
    foreach ($players as $player) {
        $pid = (string) ($player['user_id'] ?? $player['id'] ?? '');
        if ($pid === '') {
            continue;
        }
        $checked++;
        if (($counts[$pid] ?? 0) < $limit) {
            return false;
        }
    }

    if ($checked === 0) {
        return false;
    }

    wcFinishCurrentRound($pdo, $room, $state);
    return true;
}

/**
 * Picks a valid Russian word for a WordClash bot honoring easy/medium/hard clue constraints.
 */
function wcPickBotGuess(string $difficulty, array $botHistory, array $usedWords, array $dictionary, array $targetWords = []): ?string
{
    $normDiff = strtolower(trim($difficulty));
    $usedLookup = array_fill_keys(array_map(static fn($w) => mb_strtolower(trim((string) $w), 'UTF-8'), $usedWords), true);

    $dictLookup = array_fill_keys($dictionary, true);
    $primaryPool = [];
    if (!empty($targetWords)) {
        foreach ($targetWords as $tw) {
            if (isset($dictLookup[$tw])) {
                $primaryPool[] = $tw;
            }
        }
    }
    if (empty($primaryPool)) {
        $primaryPool = $dictionary;
    }

    // Build letter constraints from this bot's own previous guesses
    $knownGreens = [];   // pos => char
    $knownYellows = [];  // char => [pos => true]
    $minCharCounts = []; // char => min occurrences
    $knownGreys = [];    // char => true (only chars never marked green/yellow in a guess)
    $presentChars = [];  // char => true

    foreach ($botHistory as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $word = mb_strtolower(trim((string) ($entry['word'] ?? '')), 'UTF-8');
        $pattern = is_array($entry['pattern'] ?? null) ? $entry['pattern'] : [];
        if ($word === '' || empty($pattern)) {
            continue;
        }

        $chars = mb_str_split($word);
        $guessPresentCounts = [];

        foreach ($chars as $i => $ch) {
            $p = (int) ($pattern[$i] ?? 0);
            if ($p === 2) {
                $knownGreens[$i] = $ch;
                $presentChars[$ch] = true;
                $guessPresentCounts[$ch] = ($guessPresentCounts[$ch] ?? 0) + 1;
            } elseif ($p === 1) {
                $knownYellows[$ch][$i] = true;
                $presentChars[$ch] = true;
                $guessPresentCounts[$ch] = ($guessPresentCounts[$ch] ?? 0) + 1;
            }
        }

        foreach ($guessPresentCounts as $ch => $cnt) {
            if (!isset($minCharCounts[$ch]) || $cnt > $minCharCounts[$ch]) {
                $minCharCounts[$ch] = $cnt;
            }
        }

        foreach ($chars as $i => $ch) {
            $p = (int) ($pattern[$i] ?? 0);
            if ($p === 0 && empty($guessPresentCounts[$ch])) {
                $knownGreys[$ch] = true;
            }
        }
    }

    // Never treat a known present letter as grey
    foreach ($presentChars as $ch => $_) {
        unset($knownGreys[$ch]);
    }

    $filterPool = static function (array $pool, string $mode) use ($usedLookup, $knownGreens, $knownGreys, $knownYellows, $minCharCounts): array {
        $candidates = [];
        foreach ($pool as $word) {
            if (isset($usedLookup[$word])) {
                continue;
            }
            if ($mode === 'easy') {
                $candidates[] = $word;
                continue;
            }

            $chars = mb_str_split($word);
            $valid = true;

            // Green letters must match exact positions
            foreach ($knownGreens as $pos => $ch) {
                if (($chars[$pos] ?? '') !== $ch) {
                    $valid = false;
                    break;
                }
            }
            if (!$valid) {
                continue;
            }

            // Grey letters must not appear in word (medium & hard)
            foreach ($knownGreys as $ch => $_) {
                if (mb_strpos($word, $ch, 0, 'UTF-8') !== false) {
                    $valid = false;
                    break;
                }
            }
            if (!$valid) {
                continue;
            }

            // Hard also enforces yellow presence, forbidden yellow positions, and min counts
            if ($mode === 'hard') {
                foreach ($knownYellows as $ch => $badPositions) {
                    if (mb_strpos($word, $ch, 0, 'UTF-8') === false) {
                        $valid = false;
                        break;
                    }
                    foreach ($badPositions as $badPos => $_) {
                        if (($chars[$badPos] ?? '') === $ch) {
                            $valid = false;
                            break 2;
                        }
                    }
                }
                if (!$valid) {
                    continue;
                }
                foreach ($minCharCounts as $ch => $minCnt) {
                    if ($minCnt > 1 && mb_substr_count($word, $ch, 'UTF-8') < $minCnt) {
                        $valid = false;
                        break;
                    }
                }
                if (!$valid) {
                    continue;
                }
            }

            $candidates[] = $word;
        }
        return $candidates;
    };

    $mode = in_array($normDiff, ['easy', 'medium', 'hard'], true) ? $normDiff : 'medium';

    // Try primary target pool first, then full dictionary; relax constraints gracefully if empty
    $modesToTry = $mode === 'hard'
        ? ['hard', 'medium', 'easy']
        : ($mode === 'medium' ? ['medium', 'easy'] : ['easy']);

    foreach ($modesToTry as $tryMode) {
        $cands = $filterPool($primaryPool, $tryMode);
        if (!empty($cands)) {
            return $cands[array_rand($cands)];
        }
        if ($primaryPool !== $dictionary) {
            $cands = $filterPool($dictionary, $tryMode);
            if (!empty($cands)) {
                return $cands[array_rand($cands)];
            }
        }
    }

    return null;
}

/**
 * Detects whether WordClash has a bot ready to make its next scheduled guess.
 */
function wcFindPendingBotAction(array $state, array $players): ?array
{
    if (
        ($state['phase'] ?? '') !== 'playing'
        || !empty($state['winner_id'])
        || !empty($state['game_over'])
        || empty($state['secret_word'])
    ) {
        return null;
    }

    $limit = max(1, (int) ($state['attempt_limit'] ?? 6));
    $history = is_array($state['history'] ?? null) ? $state['history'] : [];

    $attemptCounts = [];
    $lastMoveTs = [];
    foreach ($history as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $uid = (string) ($entry['user_id'] ?? '');
        if ($uid === '') {
            continue;
        }
        $attemptCounts[$uid] = ($attemptCounts[$uid] ?? 0) + 1;
        $lastMoveTs[$uid] = max($lastMoveTs[$uid] ?? 0, (int) ($entry['timestamp'] ?? 0));
    }

    // Pick eligible bot with fewest attempts so far (fair round-robin across multiple bots)
    $selectedBot = null;
    $selectedAttempts = PHP_INT_MAX;
    $selectedLastTs = PHP_INT_MAX;

    foreach ($players as $player) {
        if (!is_array($player) || (int) ($player['is_bot'] ?? 0) !== 1) {
            continue;
        }
        $pid = (string) ($player['user_id'] ?? $player['id'] ?? '');
        if ($pid === '') {
            continue;
        }
        $attempts = $attemptCounts[$pid] ?? 0;
        if ($attempts >= $limit) {
            continue;
        }
        $ts = $lastMoveTs[$pid] ?? 0;
        if (
            $selectedBot === null
            || $attempts < $selectedAttempts
            || ($attempts === $selectedAttempts && $ts < $selectedLastTs)
        ) {
            $selectedBot = $player;
            $selectedBot['_pid'] = $pid;
            $selectedAttempts = $attempts;
            $selectedLastTs = $ts;
        }
    }

    if ($selectedBot === null) {
        return null;
    }

    $diff = strtolower(trim((string) ($selectedBot['bot_difficulty'] ?? 'medium')));
    if ($diff === 'easy') {
        $delayMs = random_int(3500, 5000);
    } elseif ($diff === 'hard') {
        $delayMs = random_int(1800, 3000);
    } else {
        $delayMs = random_int(2500, 4000);
    }

    return [
        'bot_user_id' => (string) $selectedBot['_pid'],
        'difficulty' => $diff,
        'delay_ms' => $delayMs,
    ];
}

/**
 * Executes one atomic server-side WordClash bot guess step.
 *
 * @return array{changed: bool, acted: bool, state: array}
 */
function wcAdvanceBotStep($pdo, array $room, array &$state, array $players): array
{
    $pending = wcFindPendingBotAction($state, $players);
    if ($pending === null) {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $botId = (string) $pending['bot_user_id'];
    $difficulty = (string) ($pending['difficulty'] ?? 'medium');
    $secretWord = mb_strtolower(trim((string) ($state['secret_word'] ?? '')), 'UTF-8');
    if ($secretWord === '') {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $wordLength = (int) ($state['word_length'] ?? mb_strlen($secretWord, 'UTF-8'));
    $dictionary = loadWords($wordLength);
    $targetWords = loadTargetWords($wordLength);

    $history = is_array($state['history'] ?? null) ? $state['history'] : [];
    $botHistory = [];
    $allUsedWords = [];
    foreach ($history as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $w = mb_strtolower(trim((string) ($entry['word'] ?? '')), 'UTF-8');
        if ($w !== '') {
            $allUsedWords[] = $w;
        }
        if ((string) ($entry['user_id'] ?? '') === $botId) {
            $botHistory[] = $entry;
        }
    }

    $guess = wcPickBotGuess($difficulty, $botHistory, $allUsedWords, $dictionary, $targetWords);
    if ($guess === null || $guess === '') {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $pattern = wcCalculatePattern($secretWord, $guess);
    $points = 0;
    foreach ($pattern as $p) {
        if ($p === 2) {
            $points += 2;
        } elseif ($p === 1) {
            $points += 1;
        }
    }

    if (!isset($state['scores']) || !is_array($state['scores'])) {
        $state['scores'] = [];
    }
    if (!isset($state['scores'][$botId])) {
        $state['scores'][$botId] = 0;
    }
    $state['scores'][$botId] += $points;

    $state['history'][] = [
        'user_id' => is_numeric($botId) ? (int) $botId : $botId,
        'word' => $guess,
        'pattern' => $pattern,
        'score_delta' => $points,
        'timestamp' => time(),
    ];

    if ($guess === $secretWord) {
        $state['winner_id'] = is_numeric($botId) ? (int) $botId : $botId;
        $state['scores'][$botId] += 10;
        wcFinishCurrentRound($pdo, $room, $state);
    } else {
        wcMaybeFinishOnExhaustedAttempts($pdo, $room, $state, $players);
    }

    return ['changed' => true, 'acted' => true, 'state' => $state];
}

function processBots($pdo, $roomId, &$state)
{
    // Only process in 'playing' phase
    if (($state['phase'] ?? '') !== 'playing')
        return;

    require_once __DIR__ . '/../lib/AI/Bot/BotManager.php';

    // 1. Get Bots
    $stmt = $pdo->prepare("SELECT u.* FROM room_players rp JOIN users u ON rp.user_id = u.id WHERE rp.room_id = ? AND u.is_bot = 1");
    $stmt->execute([$roomId]);
    $bots = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($bots))
        return;

    $secretWord = $state['secret_word'];
    $wordLength = $state['word_length'] ?? 5;
    $dictionary = loadWords($wordLength);
    $updated = false;

    foreach ($bots as $bot) {
        $botId = $bot['id'];

        // Check if bot already won this round
        if (($state['winner_id'] ?? null) == $botId)
            continue;

        // Check last move time
        $lastMoveTime = 0;
        if (isset($state['history'])) {
            // Iterate backwards to find last move by this bot
            // (Optimize this if history gets huge, but for Wordle it's usually < 30 items)
            foreach (array_reverse($state['history']) as $entry) {
                if ($entry['user_id'] == $botId) {
                    $lastMoveTime = $entry['timestamp'];
                    break;
                }
            }
        }

        // Determine Speed (Difficulty based)
        // Easy: 5-8s, Hard: 3-5s
        $brain = BotManager::getBot($botId, $bot['custom_name'] ?? $bot['first_name']);
        $diff = $brain->getPersona()->difficulty;
        $delay = rand(3, 8) - ($diff * 0.3);
        if ($delay < 2)
            $delay = 2;

        if (time() - $lastMoveTime < $delay)
            continue;

        // --- MAKE MOVE ---

        // Filter history for THIS bot to pass to Solver
        $botHistory = [];
        foreach ($state['history'] as $entry) {
            if ($entry['user_id'] == $botId) {
                $botHistory[] = $entry;
            }
        }

        $guess = $brain->playWordClash($secretWord, $botHistory, $dictionary);

        // Apply Guess (Duplicate logic from handleGameAction, formatted for function reuse if we refactored, but inline for now)
        // 1. Pattern
        $secretArr = mb_str_split($secretWord);
        $guessArr = mb_str_split($guess);
        $length = count($secretArr);

        $pattern = array_fill(0, $length, 0);
        $secretUsed = array_fill(0, $length, false);
        $guessUsed = array_fill(0, $length, false);

        // Pass 1: Greens
        for ($i = 0; $i < $length; $i++) {
            if ($guessArr[$i] === $secretArr[$i]) {
                $pattern[$i] = 2;
                $secretUsed[$i] = true;
                $guessUsed[$i] = true;
            }
        }
        // Pass 2: Yellows
        for ($i = 0; $i < $length; $i++) {
            if ($guessUsed[$i])
                continue;
            for ($j = 0; $j < $length; $j++) {
                if (!$secretUsed[$j] && $guessArr[$i] === $secretArr[$j]) {
                    $pattern[$i] = 1;
                    $secretUsed[$j] = true;
                    break;
                }
            }
        }

        // 2. Score
        $points = 0;
        foreach ($pattern as $p) {
            if ($p === 2)
                $points += 2;
            elseif ($p === 1)
                $points += 1;
        }

        if (!isset($state['scores'][$botId]))
            $state['scores'][$botId] = 0;
        $state['scores'][$botId] += $points;

        $entry = [
            'user_id' => $botId,
            'word' => $guess,
            'pattern' => $pattern,
            'score_delta' => $points,
            'timestamp' => time()
        ];
        $state['history'][] = $entry;
        $updated = true;

        // 3. Check Win
        if ($guess === $secretWord) {
            $state['winner_id'] = $botId;
            $state['scores'][$botId] += 10;

            // End Round logic
            $isFinal = ($state['round_count'] !== null && $state['current_round'] >= $state['round_count']);
            if ($isFinal) {
                $state['phase'] = 'game_over';
                $state['game_over'] = true;
                $roomStmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
                $roomStmt->execute([$roomId]);
                $roomInfo = $roomStmt->fetch(PDO::FETCH_ASSOC);
                if ($roomInfo) {
                    wcRecordFinalStatsIfNeeded($pdo, $roomInfo, $state);
                }
            } else {
                $state['phase'] = 'intermission';
                $state['game_over'] = false;
            }
            break; // Stop processing other bots if someone won
        }
    }

    if ($updated) {
        updateGameState($roomId, $state);

        // Chat Chance
        $chatData = BotManager::maybeChat($pdo, $roomId, []);
        if ($chatData) {
            $payload = json_encode(['text' => $chatData['message']]);
            $pdo->prepare("INSERT INTO room_events (room_id, user_id, type, payload) VALUES (?, ?, 'chat', ?)")
                ->execute([$roomId, $chatData['bot_id'], $payload]);
        }
    }
}

function wcRecordFinalStatsIfNeeded($pdo, $room, &$state)
{
    if (!empty($state['stats_recorded'])) {
        return;
    }

    $scores = is_array($state['scores'] ?? null) ? $state['scores'] : [];
    if (empty($scores)) {
        return;
    }

    arsort($scores);
    $playersData = [];
    $rank = 1;
    foreach ($scores as $playerId => $score) {
        $playersData[] = [
            'user_id' => (int) $playerId,
            'rank' => $rank,
            'score' => (int) $score,
        ];
        $rank++;
    }

    if (empty($playersData)) {
        return;
    }

    require_once __DIR__ . '/../actions/stats.php';

    $startedAt = (int) ($state['started_at'] ?? 0);
    $duration = $startedAt > 0 ? max(0, time() - $startedAt) : 0;
    recordGameStats($pdo, $room, $playersData, $duration);
    $state['stats_recorded'] = true;
}

// Helper for splitting multibyte string
if (!function_exists('mb_str_split')) {
    function mb_str_split($string)
    {
        return preg_split('/(?<!^)(?!$)/u', $string);
    }
}
