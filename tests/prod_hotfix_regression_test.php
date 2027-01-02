<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$failures = [];

function assertHotfix(bool $cond, string $message): void
{
    global $failures;
    if (!$cond) {
        $failures[] = $message;
        fwrite(STDERR, "FAIL: {$message}\n");
    } else {
        echo "OK: {$message}\n";
    }
}

// 1. WordClash classic does not list words.json in client script files
$gamesConfigSrc = (string) file_get_contents($root . '/js/config/games-config.js');
assertHotfix(
    strpos($gamesConfigSrc, "server/games/packs/wordclash/words.json") === false,
    'games-config.js excludes server/games/packs/wordclash/words.json from wordclash files'
);

$gameManagerSrc = (string) file_get_contents($root . '/js/modules/game-manager.js');
assertHotfix(
    strpos($gameManagerSrc, 'window.APP_ASSET_VERSION || \'1\'') !== false
        && strpos($gameManagerSrc, 'window.appVersion || Date.now()') === false,
    'game-manager.js uses window.APP_ASSET_VERSION instead of Date.now() for dynamic scripts/styles'
);

// 2. Blokus handlers define startLocalGame before global export & Backgammon win type contrast
$blokusHandlersSrc = (string) file_get_contents($root . '/js/games/blokus/handlers.js');
$declPos = strpos($blokusHandlersSrc, 'function startLocalGame(');
$exportPos = strpos($blokusHandlersSrc, 'window.startLocalGame = startLocalGame;');
assertHotfix(
    $declPos !== false && $exportPos !== false && $declPos < $exportPos,
    'blokus/handlers.js defines startLocalGame() before exporting window.startLocalGame'
);

$bgUiSrc = (string) file_get_contents($root . '/js/games/backgammon/ui.js');
assertHotfix(
    strpos($bgUiSrc, 'bg-finish-win-type fw-bold text-primary') === false
        && strpos($bgUiSrc, 'bg-finish-win-type fw-bold small mb-1') !== false,
    'backgammon/ui.js removes low-contrast text-primary from .bg-finish-win-type'
);

// 3. Token/secret sanitization in TelegramLogger & game_action rule exception mapping
require_once $root . '/server/lib/TelegramLogger.php';
require_once $root . '/server/actions/game.php';

$rawPayload = [
    'action' => 'game_action',
    'game_action' => 'place_piece',
    'token' => 'secret_session_token_12345',
    'initData' => 'user=1&hash=abcdef',
    'nested' => [
        'password' => 'hunter2',
        'init_data' => 'nested_init',
        'secret' => 's3cr3t',
        'authorization' => 'Bearer xyz',
        'safe_key' => 'keep_me',
    ],
];
$sanitized = sanitizeGameActionLogData($rawPayload);
assertHotfix(!array_key_exists('token', $sanitized), 'sanitizeGameActionLogData strips top-level token');
assertHotfix(!array_key_exists('initData', $sanitized), 'sanitizeGameActionLogData strips top-level initData');
assertHotfix(!array_key_exists('password', $sanitized['nested']), 'sanitizeGameActionLogData strips nested password');
assertHotfix(!array_key_exists('init_data', $sanitized['nested']), 'sanitizeGameActionLogData strips nested init_data');
assertHotfix(!array_key_exists('secret', $sanitized['nested']), 'sanitizeGameActionLogData strips nested secret');
assertHotfix(!array_key_exists('authorization', $sanitized['nested']), 'sanitizeGameActionLogData strips nested authorization');
assertHotfix(($sanitized['nested']['safe_key'] ?? null) === 'keep_me', 'sanitizeGameActionLogData preserves safe keys');

$formattedLog = TelegramLogger::formatEventMessage('unknown', 'Game Action Error', ['data' => $rawPayload]);
assertHotfix(
    strpos($formattedLog, 'secret_session_token_12345') === false
        && strpos($formattedLog, 'hunter2') === false
        && strpos($formattedLog, 'Bearer xyz') === false,
    'TelegramLogger::formatEventMessage never outputs raw tokens or secrets'
);

assertHotfix(
    mapExpectedGameRuleExceptionMessage(new Exception('Not your turn')) === 'Сейчас ход соперника',
    'mapExpectedGameRuleExceptionMessage maps Not your turn to friendly Russian error'
);
assertHotfix(
    mapExpectedGameRuleExceptionMessage(new Exception('Only host can start')) === 'Начать игру может только хост',
    'mapExpectedGameRuleExceptionMessage maps Only host can start to friendly Russian error'
);
assertHotfix(
    mapExpectedGameRuleExceptionMessage(new Exception('You are not a player')) === 'Вы не участвуете в этой партии',
    'mapExpectedGameRuleExceptionMessage maps You are not a player to friendly Russian error'
);
assertHotfix(
    mapExpectedGameRuleExceptionMessage(new RuntimeException('SQLSTATE[HY000]: unexpected failure')) === null,
    'mapExpectedGameRuleExceptionMessage leaves unexpected exceptions unmapped for Telegram logging'
);

// 4. OpenRouter timeout & BrainBattle max_tokens
require_once $root . '/server/lib/AI/Providers/OpenRouterProvider.php';
assertHotfix(OpenRouterProvider::CONNECT_TIMEOUT === 2, 'OpenRouterProvider::CONNECT_TIMEOUT remains 2');
assertHotfix(OpenRouterProvider::TIMEOUT === 6, 'OpenRouterProvider::TIMEOUT raised to 6');

$bbSrc = (string) file_get_contents($root . '/server/games/brainbattle.php');
assertHotfix(
    strpos($bbSrc, "'max_tokens' => 400") !== false,
    'brainbattle.php requests compact max_tokens (400) for AI quiz generation'
);

// 5. Client error log filter in server/api.php
$apiSrc = (string) file_get_contents($root . '/server/api.php');
$fnStart = strpos($apiSrc, 'function moodonShouldForwardClientErrorToTelegram');
$fnEnd = strpos($apiSrc, 'if ($action === \'log_client_error\')');
assertHotfix($fnStart !== false && $fnEnd !== false && $fnEnd > $fnStart, 'Located moodonShouldForwardClientErrorToTelegram in server/api.php');
if ($fnStart !== false && $fnEnd !== false && $fnEnd > $fnStart) {
    $fnCode = substr($apiSrc, $fnStart, $fnEnd - $fnStart);
    eval($fnCode);
    $rlFile = sys_get_temp_dir() . '/moodon_hotfix_rl_' . getmypid() . '_' . mt_rand(1000, 9999) . '.json';
    @unlink($rlFile);
    $now = 1770000000;

    assertHotfix(
        moodonShouldForwardClientErrorToTelegram('auth_bot_auth_started', $rlFile, 10, 60, $now) === false,
        'auth_bot_auth_started is suppressed from Telegram client error forwarding'
    );
    assertHotfix(
        moodonShouldForwardClientErrorToTelegram('auth_tma_session_recovery_attempt', $rlFile, 10, 60, $now) === false,
        'auth_tma_session_recovery_attempt is suppressed from Telegram client error forwarding'
    );
    assertHotfix(
        moodonShouldForwardClientErrorToTelegram('auth_tma_session_recovery_success', $rlFile, 10, 60, $now) === false,
        'auth_tma_session_recovery_success is suppressed from Telegram client error forwarding'
    );
    assertHotfix(
        moodonShouldForwardClientErrorToTelegram('auth_bot_auth_failed', $rlFile, 10, 60, $now) === true,
        'auth_bot_auth_failed is still forwarded to Telegram'
    );
    assertHotfix(
        moodonShouldForwardClientErrorToTelegram('auth_tma_session_recovery_failed', $rlFile, 10, 60, $now) === true,
        'auth_tma_session_recovery_failed is still forwarded to Telegram'
    );
    assertHotfix(
        moodonShouldForwardClientErrorToTelegram('auth_tma_session_recovery_error', $rlFile, 10, 60, $now) === true,
        'auth_tma_session_recovery_error is still forwarded to Telegram'
    );
    @unlink($rlFile);
}

// 6. TicTacToe refuses solo start & solo move (isolated PHP subprocess)
$tttScript = <<<'PHP'
$root = $argv[1];
require_once $root . '/server/games/tictactoe.php';
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE room_players (id INTEGER PRIMARY KEY AUTOINCREMENT, room_id INTEGER, user_id INTEGER, is_bot INTEGER DEFAULT 0)");
$pdo->exec("INSERT INTO room_players (room_id, user_id, is_bot) VALUES (1, 101, 0)");

$room = ['id' => 1, 'is_host' => 1, 'game_state' => json_encode(getInitialState())];
$user = ['id' => 101];
$startRes = handleGameAction($pdo, $room, $user, ['type' => 'start_game']);
$restartRes = handleGameAction($pdo, $room, $user, ['type' => 'restart_game']);

$state = getInitialState();
$state['phase'] = 'playing';
$state['current_turn'] = '101';
$moveRes = tttApplyMove(null, $room, $state, ['101'], ['101' => 'X'], '101', 0);

echo json_encode([
    'start' => $startRes,
    'restart' => $restartRes,
    'move' => $moveRes,
    'board_0' => $state['board'][0],
], JSON_UNESCAPED_UNICODE);
PHP;
$tttCmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($tttScript) . ' ' . escapeshellarg($root);
$tttJson = json_decode((string) shell_exec($tttCmd), true);
assertHotfix(
    ($tttJson['start']['status'] ?? '') === 'error' && ($tttJson['restart']['status'] ?? '') === 'error',
    'tictactoe rejects start_game and restart_game with only 1 player'
);
assertHotfix(
    ($tttJson['move']['status'] ?? '') === 'error'
        && is_array($tttJson)
        && array_key_exists('board_0', $tttJson)
        && $tttJson['board_0'] === null,
    'tictactoe tttApplyMove rejects solo move without mutating board or passing turn to self'
);

// 7. Blokus enforces player count & auto-adjusts mode on start_match (isolated PHP subprocess)
$blokusScript = <<<'PHP'
$root = $argv[1];
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE rooms (id INTEGER PRIMARY KEY, game_state TEXT)");
$pdo->exec("CREATE TABLE room_players (id INTEGER PRIMARY KEY AUTOINCREMENT, room_id INTEGER, user_id INTEGER, is_host INTEGER DEFAULT 0, is_bot INTEGER DEFAULT 0)");
function updateGameState($roomId, $state) {
    global $pdo;
    $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")->execute([json_encode($state), $roomId]);
}
require_once $root . '/server/games/blokus.php';

$init = json_encode(getInitialState());
$pdo->prepare("INSERT INTO rooms (id, game_state) VALUES (1, ?)")->execute([$init]);
$pdo->exec("INSERT INTO room_players (room_id, user_id, is_host) VALUES (1, 10, 1)");
$room = ['id' => 1, 'is_host' => 1, 'game_state' => $init];
$onePlayer = handleGameAction($pdo, $room, ['id' => 10], ['game_action' => 'start_match', 'mode' => 'standard']);

$pdo->exec("INSERT INTO room_players (room_id, user_id, is_host) VALUES (1, 20, 0)");
$twoStd = handleGameAction($pdo, $room, ['id' => 10], ['game_action' => 'start_match', 'mode' => 'standard']);
$twoThree = handleGameAction($pdo, $room, ['id' => 10], ['game_action' => 'start_match', 'mode' => '3player']);
$twoDuo = handleGameAction($pdo, $room, ['id' => 10], ['game_action' => 'start_match', 'mode' => 'duo']);

$pdo->exec("INSERT INTO room_players (room_id, user_id, is_host) VALUES (1, 30, 0)");
$threeStd = handleGameAction($pdo, $room, ['id' => 10], ['game_action' => 'start_match', 'mode' => 'standard']);

echo json_encode([
    'one_status' => $onePlayer['status'] ?? null,
    'two_std_mode' => $twoStd['state']['mode'] ?? null,
    'two_three_mode' => $twoThree['state']['mode'] ?? null,
    'two_duo_mode' => $twoDuo['state']['mode'] ?? null,
    'three_std_mode' => $threeStd['state']['mode'] ?? null,
], JSON_UNESCAPED_UNICODE);
PHP;
$blokusCmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($blokusScript) . ' ' . escapeshellarg($root);
$blokusJson = json_decode((string) shell_exec($blokusCmd), true);
assertHotfix(($blokusJson['one_status'] ?? '') === 'error', 'blokus start_match rejects room with < 2 players');
assertHotfix(($blokusJson['two_std_mode'] ?? '') === '2player', 'blokus forces 2player when 2 players start with standard');
assertHotfix(($blokusJson['two_three_mode'] ?? '') === '2player', 'blokus forces 2player when 2 players start with 3player');
assertHotfix(($blokusJson['two_duo_mode'] ?? '') === 'duo', 'blokus preserves duo mode for 2 players');
assertHotfix(($blokusJson['three_std_mode'] ?? '') === '3player', 'blokus forces 3player when 3 players start with standard');

if (!empty($failures)) {
    fwrite(STDERR, "\nTotal failures: " . count($failures) . "\n");
    exit(1);
}

echo "\nAll prod hotfix regression assertions passed!\n";
