<?php

declare(strict_types=1);

/**
 * Unified server-side Bot Registry, 48-Bot Pool Definitions, Lobby Bot Trimming,
 * and Host-Independent Server BotRuntime Engine (Wave B1).
 */

/**
 * Single source of truth for bot support across all 12 games.
 *
 * @return array{supported: bool, maxTotalPlayers: int, supportsDifficulty: bool}
 */
function moodonGetBotGameConfig(string $gameType): array
{
    static $registry = [
        'bunker'             => ['supported' => true,  'maxTotalPlayers' => 12, 'supportsDifficulty' => false],
        'partybattle'        => ['supported' => true,  'maxTotalPlayers' => 16, 'supportsDifficulty' => false],
        'brainbattle'        => ['supported' => true,  'maxTotalPlayers' => 16, 'supportsDifficulty' => true],
        'wordclash'          => ['supported' => true,  'maxTotalPlayers' => 8,  'supportsDifficulty' => true],
        'wordclash_party'    => ['supported' => true,  'maxTotalPlayers' => 8,  'supportsDifficulty' => true],
        'durak'              => ['supported' => true,  'maxTotalPlayers' => 5,  'supportsDifficulty' => true],
        'blokus'             => ['supported' => true,  'maxTotalPlayers' => 4,  'supportsDifficulty' => true],
        'minesweeper_br'     => ['supported' => true,  'maxTotalPlayers' => 8,  'supportsDifficulty' => true],
        'backgammon_game'    => ['supported' => true,  'maxTotalPlayers' => 2,  'supportsDifficulty' => true],
        'tictactoe'          => ['supported' => true,  'maxTotalPlayers' => 2,  'supportsDifficulty' => true],
        'tictactoe_ultimate' => ['supported' => true,  'maxTotalPlayers' => 2,  'supportsDifficulty' => true],
        'spyfall'            => ['supported' => false, 'maxTotalPlayers' => 10, 'supportsDifficulty' => false],
        'lobby'              => ['supported' => true,  'maxTotalPlayers' => 16, 'supportsDifficulty' => true],
    ];

    $key = strtolower(trim($gameType));
    if ($key === '') {
        $key = 'lobby';
    }

    return $registry[$key] ?? ['supported' => false, 'maxTotalPlayers' => 12, 'supportsDifficulty' => false];
}

/**
 * Returns [minTelegramId, maxTelegramId] for a bot difficulty tier.
 * Includes legacy -100/-200/-300 alongside the 48-bot pool (-101..-116, -201..-216, -301..-316).
 *
 * @return array{0: int, 1: int}
 */
function moodonGetBotDifficultyRange(string $difficulty): array
{
    $normalized = strtolower(trim($difficulty));
    if ($normalized === 'easy') {
        return [-116, -100];
    }
    if ($normalized === 'hard') {
        return [-316, -300];
    }
    return [-216, -200];
}

/**
 * Canonical 48-bot pool definitions (16 per difficulty).
 *
 * @return array<int, array{telegram_id: int, difficulty: string, first_name: string, custom_name: string, custom_avatar: string}>
 */
function moodonGetBotPoolDefinitions(): array
{
    static $defs = null;
    if ($defs !== null) {
        return $defs;
    }

    $specs = [
        'easy' => [
            'base' => -101,
            'bg' => ['#10b981', '#14b8a6', '#22c55e', '#34d399', '#06b6d4', '#38bdf8', '#84cc16', '#2dd4bf'],
            'entries' => [
                ['Лёха', '🦊'],
                ['Маша', '🐼'],
                ['Тима', '🐻'],
                ['Соня', '🐰'],
                ['Гоша', '🐸'],
                ['Катя', '🐨'],
                ['Ваня', '🐶'],
                ['Даша', '🐱'],
                ['Петя', '🐹'],
                ['Лиза', '🐥'],
                ['Коля', '🦝'],
                ['Оля', '🦄'],
                ['Сеня', '🐧'],
                ['Рита', '🐝'],
                ['Боря', '🐢'],
                ['Аня', '🦋'],
            ],
        ],
        'medium' => [
            'base' => -201,
            'bg' => ['#3b82f6', '#6366f1', '#8b5cf6', '#f59e0b', '#ec4899', '#0ea5e9', '#a855f7', '#eab308'],
            'entries' => [
                ['Макс', '🤖'],
                ['Алиса', '🎯'],
                ['Артём', '⚡'],
                ['Вика', '🎲'],
                ['Дима', '🚀'],
                ['Полина', '🌟'],
                ['Егор', '🧩'],
                ['Настя', '🎮'],
                ['Илья', '🧭'],
                ['Кира', '🔮'],
                ['Рома', '🛡️'],
                ['Лера', '🎭'],
                ['Влад', '🛰️'],
                ['Юля', '🪐'],
                ['Денис', '⚙️'],
                ['Таня', '💎'],
            ],
        ],
        'hard' => [
            'base' => -301,
            'bg' => ['#ef4444', '#dc2626', '#f97316', '#7c3aed', '#be123c', '#b91c1c', '#4f46e5', '#9333ea'],
            'entries' => [
                ['Магнус', '👑'],
                ['Афина', '🦉'],
                ['Эйнштейн', '🧠'],
                ['Шерлок', '🕵️'],
                ['Валькирия', '⚔️'],
                ['Сократ', '🏛️'],
                ['Оракул', '👁️'],
                ['Нейрон', '🔥'],
                ['Каспаров', '♟️'],
                ['Ника', '🏆'],
                ['Архимед', '📐'],
                ['Морфеус', '🕶️'],
                ['Вектор', '🐉'],
                ['Квантум', '⚛️'],
                ['Зенит', '🦅'],
                ['Титан', '🗿'],
            ],
        ],
    ];

    $defs = [];
    foreach ($specs as $difficulty => $group) {
        $base = (int) $group['base'];
        $bgs = $group['bg'];
        foreach ($group['entries'] as $offset => $entry) {
            $tgId = $base - $offset;
            $name = $entry[0];
            $emoji = $entry[1];
            $bg = $bgs[$offset % count($bgs)];
            $avatarJson = json_encode([
                'type' => 'emoji',
                'value' => $emoji,
                'bg' => $bg,
            ], JSON_UNESCAPED_UNICODE);

            $defs[] = [
                'telegram_id' => $tgId,
                'difficulty' => $difficulty,
                'first_name' => $name,
                'custom_name' => $name,
                'custom_avatar' => $avatarJson ?: '',
            ];
        }
    }

    return $defs;
}

/**
 * Trims bots from a waiting room when switching to a game that either
 * forbids bots (e.g. spyfall) or has a lower maxTotalPlayers cap.
 * Never removes human players. Must be called inside a room transaction.
 */
function moodonTrimBotsForGame($pdo, int $roomId, string $gameType): int
{
    if ($roomId <= 0 || !is_object($pdo)) {
        return 0;
    }

    $cfg = moodonGetBotGameConfig($gameType);
    $stmt = $pdo->prepare("SELECT id, user_id, is_bot FROM room_players WHERE room_id = ? ORDER BY id ASC");
    $stmt->execute([$roomId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    if (empty($rows)) {
        return 0;
    }

    $botRows = array_values(array_filter($rows, static fn(array $r): bool => (int) ($r['is_bot'] ?? 0) === 1));
    if (empty($botRows)) {
        return 0;
    }

    $toDelete = [];
    if (!$cfg['supported']) {
        $toDelete = $botRows;
    } else {
        $maxTotal = (int) $cfg['maxTotalPlayers'];
        $excess = count($rows) - $maxTotal;
        if ($excess > 0) {
            // Remove most recently added bots first
            $reversedBots = array_reverse($botRows);
            $toDelete = array_slice($reversedBots, 0, $excess);
        }
    }

    if (empty($toDelete)) {
        return 0;
    }

    $delStmt = $pdo->prepare("DELETE FROM room_players WHERE room_id = ? AND user_id = ?");
    $deleted = 0;
    foreach ($toDelete as $botRow) {
        $botUid = (int) ($botRow['user_id'] ?? 0);
        if ($botUid !== 0) {
            $delStmt->execute([$roomId, $botUid]);
            $deleted++;
        }
    }

    return $deleted;
}

/**
 * Games handled by server-side BotRuntime (Wave B1 + Wave B2: all 11 bot-enabled games).
 */
function botRuntimeSupportsGame(string $gameType): bool
{
    static $supported = [
        'tictactoe' => true,
        'tictactoe_ultimate' => true,
        'blokus' => true,
        'minesweeper_br' => true,
        'durak' => true,
        'backgammon_game' => true,
        'bunker' => true,
        'partybattle' => true,
        'brainbattle' => true,
        'wordclash' => true,
        'wordclash_party' => true,
    ];
    return isset($supported[strtolower(trim($gameType))]);
}

function botRuntimeRequireGameModule(string $gameType): bool
{
    $clean = strtolower(preg_replace('/[^a-z0-9_]/i', '', $gameType));
    if ($clean === '' || !botRuntimeSupportsGame($clean)) {
        return false;
    }
    $path = __DIR__ . '/../games/' . $clean . '.php';
    if (!is_file($path)) {
        return false;
    }
    require_once $path;
    return true;
}

/**
 * Helper to fetch room players roster in join order.
 */
function botRuntimeFetchRoomPlayers($pdo, int $roomId): array
{
    if (!is_object($pdo) || $roomId <= 0) {
        return [];
    }
    $stmt = $pdo->prepare("
        SELECT rp.user_id AS id, rp.user_id, rp.is_host, rp.is_bot, rp.bot_difficulty
        FROM room_players rp
        WHERE rp.room_id = ?
        ORDER BY rp.id ASC
    ");
    $stmt->execute([$roomId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Natural think-time delay in ms (900..1500 ms) so bot moves feel alive and visible.
 */
function botRuntimeDefaultDelayMs(string $gameType, ?int $overrideMs = null): int
{
    if ($overrideMs !== null && $overrideMs > 0) {
        return $overrideMs;
    }
    try {
        switch ($gameType) {
            case 'backgammon_game':
                return random_int(800, 1150);
            case 'durak':
                return random_int(950, 1350);
            case 'blokus':
                return random_int(950, 1450);
            case 'minesweeper_br':
                return random_int(900, 1400);
            case 'bunker':
                return random_int(1400, 2100);
            case 'partybattle':
                return random_int(1000, 1500);
            case 'brainbattle':
                return random_int(1200, 2400);
            case 'wordclash':
                return random_int(2500, 4000);
            case 'wordclash_party':
                return random_int(1400, 2600);
            case 'tictactoe':
            case 'tictactoe_ultimate':
            default:
                return random_int(900, 1300);
        }
    } catch (Throwable $e) {
        return 1050;
    }
}

/**
 * Detects whether the given game state currently has a bot action pending.
 * Returns null if it is a human's turn, game is not active, or no bot is due.
 *
 * @return array{bot_user_id: string, difficulty: string, delay_ms: int}|null
 */
function botRuntimeFindPendingAction(string $gameType, array $state, array $players, ?int $nowMs = null): ?array
{
    $clean = strtolower(trim($gameType));
    if (!botRuntimeRequireGameModule($clean)) {
        return null;
    }

    switch ($clean) {
        case 'tictactoe':
            return function_exists('tttFindPendingBotAction')
                ? tttFindPendingBotAction($state, $players)
                : null;
        case 'tictactoe_ultimate':
            return function_exists('tttuFindPendingBotAction')
                ? tttuFindPendingBotAction($state, $players)
                : null;
        case 'blokus':
            return function_exists('blokusFindPendingBotAction')
                ? blokusFindPendingBotAction($state, $players)
                : null;
        case 'minesweeper_br':
            return function_exists('minesweeperFindPendingBotAction')
                ? minesweeperFindPendingBotAction($state, $players)
                : null;
        case 'durak':
            return function_exists('durakFindPendingBotAction')
                ? durakFindPendingBotAction($state, $players)
                : null;
        case 'backgammon_game':
            if (!function_exists('bgHasPendingBotAction')) {
                return null;
            }
            $pending = bgHasPendingBotAction($state, $players);
            if (!$pending) {
                return null;
            }
            return [
                'bot_user_id' => (string) ($pending['color'] ?? 'bot'),
                'difficulty' => (string) ($pending['difficulty'] ?? 'medium'),
                'delay_ms' => (int) ($pending['delayMs'] ?? 800),
            ];
        case 'bunker':
            return function_exists('bunkerFindPendingBotAction')
                ? bunkerFindPendingBotAction($state, $players)
                : null;
        case 'partybattle':
            return function_exists('pbFindPendingBotAction')
                ? pbFindPendingBotAction($state, $players)
                : null;
        case 'brainbattle':
            return function_exists('bbFindPendingBotAction')
                ? bbFindPendingBotAction($state, $players, $nowMs)
                : null;
        case 'wordclash':
            return function_exists('wcFindPendingBotAction')
                ? wcFindPendingBotAction($state, $players)
                : null;
        case 'wordclash_party':
            return function_exists('wcpFindPendingBotAction')
                ? wcpFindPendingBotAction($state, $players)
                : null;
        default:
            return null;
    }
}

/**
 * Reads ready-at timestamp (in ms) from game state.
 */
function botRuntimeReadReadyAtMs(string $gameType, array $state): int
{
    if ($gameType === 'backgammon_game') {
        $bgTs = isset($state['botNextActionAt']) ? (int) $state['botNextActionAt'] : 0;
        if ($bgTs > 0) {
            return $bgTs;
        }
    }
    if (isset($state['bot_ready_at']) && is_numeric($state['bot_ready_at'])) {
        $val = (float) $state['bot_ready_at'];
        if ($val > 0) {
            return $val > 100000000000 ? (int) round($val) : (int) round($val * 1000);
        }
    }
    return 0;
}

/**
 * Writes or clears ready-at timestamp in game state.
 */
function botRuntimeWriteReadyAtMs(string $gameType, array &$state, ?int $readyAtMs): void
{
    if ($readyAtMs === null || $readyAtMs <= 0) {
        unset($state['bot_ready_at']);
        if ($gameType === 'backgammon_game' && array_key_exists('botNextActionAt', $state)) {
            $state['botNextActionAt'] = null;
        }
        return;
    }

    $state['bot_ready_at'] = round($readyAtMs / 1000, 3);
    if ($gameType === 'backgammon_game') {
        $state['botNextActionAt'] = $readyAtMs;
    }
}

/**
 * Fast in-memory check (0 SQL queries, 0 locks) to determine whether a bot is pending/due.
 *
 * @return array{
 *     has_pending: bool,
 *     due_now: bool,
 *     needs_schedule: bool,
 *     needs_clear: bool,
 *     next_due_ms: int,
 *     delay_ms: int,
 *     pending: ?array
 * }
 */
function botRuntimeCheckDue(string $gameType, array $state, array $players, ?int $nowMs = null, bool $immediate = false): array
{
    $now = $nowMs ?? (int) round(microtime(true) * 1000);
    $pending = botRuntimeFindPendingAction($gameType, $state, $players, $now);
    $readyAtMs = botRuntimeReadReadyAtMs($gameType, $state);

    if ($pending === null) {
        return [
            'has_pending' => false,
            'due_now' => false,
            'needs_schedule' => false,
            'needs_clear' => $readyAtMs > 0,
            'next_due_ms' => 0,
            'delay_ms' => 0,
            'pending' => null,
        ];
    }

    $delayMs = botRuntimeDefaultDelayMs($gameType, isset($pending['delay_ms']) ? (int) $pending['delay_ms'] : null);

    if ($immediate || !empty($pending['due_now'])) {
        return [
            'has_pending' => true,
            'due_now' => true,
            'needs_schedule' => false,
            'needs_clear' => false,
            'next_due_ms' => 0,
            'delay_ms' => $delayMs,
            'pending' => $pending,
        ];
    }

    if ($readyAtMs <= 0) {
        return [
            'has_pending' => true,
            'due_now' => false,
            'needs_schedule' => true,
            'needs_clear' => false,
            'next_due_ms' => $delayMs,
            'delay_ms' => $delayMs,
            'pending' => $pending,
        ];
    }

    if ($now >= $readyAtMs) {
        return [
            'has_pending' => true,
            'due_now' => true,
            'needs_schedule' => false,
            'needs_clear' => false,
            'next_due_ms' => 0,
            'delay_ms' => $delayMs,
            'pending' => $pending,
        ];
    }

    return [
        'has_pending' => true,
        'due_now' => false,
        'needs_schedule' => false,
        'needs_clear' => false,
        'next_due_ms' => max(80, $readyAtMs - $now),
        'delay_ms' => $delayMs,
        'pending' => $pending,
    ];
}

/**
 * Schedules (or clears) bot_ready_at directly on a state array inside an already-open
 * action_start_game / action_game_action transaction. Returns next_due_ms (0 if no bot pending).
 */
function botRuntimeScheduleOnState(string $gameType, array &$state, array $players, ?int $nowMs = null): int
{
    $clean = strtolower(trim($gameType));
    if (!botRuntimeSupportsGame($clean)) {
        return 0;
    }

    $now = $nowMs ?? (int) round(microtime(true) * 1000);
    $pending = botRuntimeFindPendingAction($clean, $state, $players, $now);
    if ($pending === null) {
        botRuntimeWriteReadyAtMs($clean, $state, null);
        return 0;
    }

    $delayMs = botRuntimeDefaultDelayMs($clean, isset($pending['delay_ms']) ? (int) $pending['delay_ms'] : null);
    botRuntimeWriteReadyAtMs($clean, $state, $now + $delayMs);
    return $delayMs;
}

/**
 * Executes exactly ONE atomic bot step for the given game.
 *
 * @return array{changed: bool, acted: bool, state: array}
 */
function botRuntimeExecuteSingleStep($pdo, string $gameType, array $room, array $state, array $players, int $nowMs): array
{
    $clean = strtolower(trim($gameType));
    if (!botRuntimeRequireGameModule($clean)) {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    switch ($clean) {
        case 'tictactoe':
            return function_exists('tttAdvanceBotStep')
                ? tttAdvanceBotStep($pdo, $room, $state, $players)
                : ['changed' => false, 'acted' => false, 'state' => $state];

        case 'tictactoe_ultimate':
            return function_exists('tttuAdvanceBotStep')
                ? tttuAdvanceBotStep($pdo, $room, $state, $players)
                : ['changed' => false, 'acted' => false, 'state' => $state];

        case 'blokus':
            return function_exists('blokusAdvanceBotStep')
                ? blokusAdvanceBotStep($pdo, $room, $state, $players)
                : ['changed' => false, 'acted' => false, 'state' => $state];

        case 'minesweeper_br':
            return function_exists('minesweeperAdvanceBotStep')
                ? minesweeperAdvanceBotStep($pdo, $room, $state, $players)
                : ['changed' => false, 'acted' => false, 'state' => $state];

        case 'durak':
            return function_exists('durakAdvanceSingleBotStep')
                ? durakAdvanceSingleBotStep($pdo, $room, $state, ['players' => $players])
                : ['changed' => false, 'acted' => false, 'state' => $state];

        case 'backgammon_game':
            return function_exists('bgAdvanceBotStep')
                ? bgAdvanceBotStep($pdo, $room, $state, ['players' => $players, 'nowMs' => $nowMs, 'immediate' => true])
                : ['changed' => false, 'acted' => false, 'state' => $state];

        case 'bunker':
            return function_exists('bunkerAdvanceBotStep')
                ? bunkerAdvanceBotStep($pdo, $room, $state, $players)
                : ['changed' => false, 'acted' => false, 'state' => $state];

        case 'partybattle':
            return function_exists('pbAdvanceBotStep')
                ? pbAdvanceBotStep($pdo, $room, $state, $players)
                : ['changed' => false, 'acted' => false, 'state' => $state];

        case 'brainbattle':
            return function_exists('bbAdvanceBotStep')
                ? bbAdvanceBotStep($pdo, $room, $state, $players, $nowMs)
                : ['changed' => false, 'acted' => false, 'state' => $state];

        case 'wordclash':
            return function_exists('wcAdvanceBotStep')
                ? wcAdvanceBotStep($pdo, $room, $state, $players)
                : ['changed' => false, 'acted' => false, 'state' => $state];

        case 'wordclash_party':
            return function_exists('wcpAdvanceBotStep')
                ? wcpAdvanceBotStep($pdo, $room, $state, $players)
                : ['changed' => false, 'acted' => false, 'state' => $state];

        default:
            return ['changed' => false, 'acted' => false, 'state' => $state];
    }
}

/**
 * Host-independent server bot progression entry point.
 * Safe to invoke from action_get_state for ANY room participant (Host OR Guest),
 * as well as from action_start_game and action_game_action.
 *
 * @param PDO|object $pdo
 * @param array $room Room row (updated in-place with new game_state if changed)
 * @param array $players Ordered room players list (with id/user_id, is_bot, bot_difficulty)
 * @param array $options Optional keys: now_ms (int), immediate (bool), schedule_only (bool), actor_user_id (int)
 * @return array{changed: bool, acted: bool, next_due_ms: int}
 */
function botRuntimeAdvanceRoom($pdo, array &$room, array $players, array $options = []): array
{
    $gameType = strtolower(trim((string) ($room['game_type'] ?? '')));
    if (($room['status'] ?? '') !== 'playing' || !botRuntimeSupportsGame($gameType)) {
        return ['changed' => false, 'acted' => false, 'next_due_ms' => 0];
    }

    $rawState = $room['game_state'] ?? null;
    if (!is_string($rawState) || $rawState === '') {
        return ['changed' => false, 'acted' => false, 'next_due_ms' => 0];
    }

    $decoded = json_decode($rawState, true);
    if (!is_array($decoded)) {
        return ['changed' => false, 'acted' => false, 'next_due_ms' => 0];
    }

    $nowMs = isset($options['now_ms']) ? (int) $options['now_ms'] : (int) round(microtime(true) * 1000);
    $immediate = !empty($options['immediate']);
    $scheduleOnly = !empty($options['schedule_only']);
    $actorUid = (int) ($options['actor_user_id'] ?? 0);

    // 1. Fast in-memory check: 0 DB locks when human turn or bot_ready_at not elapsed yet
    $fast = botRuntimeCheckDue($gameType, $decoded, $players, $nowMs, $immediate);
    if (!$fast['has_pending'] && !$fast['needs_clear']) {
        return ['changed' => false, 'acted' => false, 'next_due_ms' => 0];
    }
    if ($fast['has_pending'] && !$fast['due_now'] && !$fast['needs_schedule']) {
        return ['changed' => false, 'acted' => false, 'next_due_ms' => (int) $fast['next_due_ms']];
    }

    // 2. Short transaction with FOR UPDATE row lock (prevents double-moves from concurrent get_state calls)
    $roomId = (int) ($room['id'] ?? 0);
    if ($roomId <= 0 || !is_object($pdo)) {
        return ['changed' => false, 'acted' => false, 'next_due_ms' => 0];
    }

    $startedTx = false;
    try {
        if (method_exists($pdo, 'inTransaction') && !$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }

        $lockStmt = $pdo->prepare("SELECT id, room_code, host_user_id, game_type, status, game_state FROM rooms WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$roomId]);
        $lockedRow = $lockStmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$lockedRow
            || ($lockedRow['status'] ?? '') !== 'playing'
            || strtolower(trim((string) ($lockedRow['game_type'] ?? ''))) !== $gameType
            || empty($lockedRow['game_state'])
        ) {
            if ($startedTx) {
                $pdo->commit();
            }
            return ['changed' => false, 'acted' => false, 'next_due_ms' => 0];
        }

        $lockedState = json_decode((string) $lockedRow['game_state'], true);
        if (!is_array($lockedState)) {
            if ($startedTx) {
                $pdo->commit();
            }
            return ['changed' => false, 'acted' => false, 'next_due_ms' => 0];
        }

        $lockedCheck = botRuntimeCheckDue($gameType, $lockedState, $players, $nowMs, $immediate);

        // Stale timer cleanup when no longer a bot's turn
        if (!$lockedCheck['has_pending']) {
            if ($lockedCheck['needs_clear']) {
                botRuntimeWriteReadyAtMs($gameType, $lockedState, null);
                $encoded = json_encode($lockedState, JSON_UNESCAPED_UNICODE);
                $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")->execute([$encoded, $roomId]);
                $room['game_state'] = $encoded;
                if ($startedTx) {
                    $pdo->commit();
                }
                return ['changed' => true, 'acted' => false, 'next_due_ms' => 0];
            }
            if ($startedTx) {
                $pdo->commit();
            }
            return ['changed' => false, 'acted' => false, 'next_due_ms' => 0];
        }

        // Schedule only or first time seeing this bot turn -> stamp bot_ready_at and wait
        if ($scheduleOnly || (!$immediate && $lockedCheck['needs_schedule'])) {
            $delayMs = (int) $lockedCheck['delay_ms'];
            botRuntimeWriteReadyAtMs($gameType, $lockedState, $nowMs + $delayMs);
            $encoded = json_encode($lockedState, JSON_UNESCAPED_UNICODE);
            $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")->execute([$encoded, $roomId]);
            $room['game_state'] = $encoded;
            if ($startedTx) {
                $pdo->commit();
            }
            return ['changed' => true, 'acted' => false, 'next_due_ms' => $delayMs];
        }

        // Another request already advanced or scheduled into the future
        if (!$immediate && !$lockedCheck['due_now']) {
            $room['game_state'] = (string) $lockedRow['game_state'];
            if ($startedTx) {
                $pdo->commit();
            }
            return ['changed' => false, 'acted' => false, 'next_due_ms' => (int) $lockedCheck['next_due_ms']];
        }

        // 3. Execute exactly ONE atomic bot step
        $stepRoom = array_merge($room, $lockedRow);
        $stepResult = botRuntimeExecuteSingleStep($pdo, $gameType, $stepRoom, $lockedState, $players, $nowMs);
        $nextState = is_array($stepResult['state'] ?? null) ? $stepResult['state'] : $lockedState;
        $acted = !empty($stepResult['acted']);
        $changed = !empty($stepResult['changed']) || $acted;

        $nextDueMs = 0;
        if ($changed) {
            $afterPending = botRuntimeFindPendingAction($gameType, $nextState, $players, $nowMs);
            if ($afterPending !== null) {
                $nextDelay = botRuntimeDefaultDelayMs($gameType, isset($afterPending['delay_ms']) ? (int) $afterPending['delay_ms'] : null);
                // Preserve backgammon's explicit roll->move delay if bgAdvanceBotStep set a longer one
                if ($gameType === 'backgammon_game' && !empty($nextState['botNextActionAt'])) {
                    $bgDiff = (int) $nextState['botNextActionAt'] - $nowMs;
                    if ($bgDiff > 0) {
                        $nextDelay = $bgDiff;
                    }
                }
                botRuntimeWriteReadyAtMs($gameType, $nextState, $nowMs + $nextDelay);
                $nextDueMs = $nextDelay;
            } else {
                botRuntimeWriteReadyAtMs($gameType, $nextState, null);
            }

            $encoded = json_encode($nextState, JSON_UNESCAPED_UNICODE);
            $pdo->prepare("UPDATE rooms SET game_state = ? WHERE id = ?")->execute([$encoded, $roomId]);
            $room['game_state'] = $encoded;
        }

        if ($startedTx) {
            $pdo->commit();
        }

        if ($acted && function_exists('moodNotifyRoom')) {
            moodNotifyRoom($roomId, $actorUid);
        }

        return [
            'changed' => $changed,
            'acted' => $acted,
            'next_due_ms' => $nextDueMs,
        ];
    } catch (Throwable $e) {
        if ($startedTx && method_exists($pdo, 'inTransaction') && $pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (Throwable $ignored) {
            }
        }
        error_log('BotRuntime error [' . $gameType . ']: ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
        return ['changed' => false, 'acted' => false, 'next_due_ms' => 0];
    }
}
