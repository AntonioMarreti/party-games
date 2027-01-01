<?php

/**
 * Idempotent additive schema ensure for Phase 2 (migration 020).
 * Runs under PHP-FPM (www-data) on first request and caches success via a stamp file
 * in sys_get_temp_dir(), resulting in 0 SQL queries on subsequent requests.
 */

function getPhase2SchemaStampPath(?string $stampDir = null, ?string $dbKey = null): string
{
    $dir = $stampDir !== null && $stampDir !== ''
        ? rtrim($stampDir, '/\\')
        : rtrim(sys_get_temp_dir(), '/\\');

    if ($dbKey === null || $dbKey === '') {
        $parts = [
            defined('DB_HOST') ? (string) DB_HOST : '',
            defined('DB_NAME') ? (string) DB_NAME : '',
            realpath(__DIR__ . '/..') ?: __DIR__,
        ];
        $dbKey = implode('|', $parts);
    }

    $hash = substr(hash('sha256', '020_v1|' . $dbKey), 0, 16);
    return $dir . DIRECTORY_SEPARATOR . 'moodon_schema_020_v1_' . $hash . '.stamp';
}

function applyPhase2SchemaDdl($pdo): void
{
    $isReadyCol = $pdo->query("SHOW COLUMNS FROM room_players LIKE 'is_ready'")->fetch(PDO::FETCH_ASSOC);
    if (!$isReadyCol) {
        $pdo->exec("ALTER TABLE room_players ADD COLUMN is_ready TINYINT(1) NOT NULL DEFAULT 0");
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS room_invite_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            room_id INT NOT NULL,
            chat_id BIGINT NOT NULL,
            message_id BIGINT NOT NULL,
            is_rich TINYINT(1) NOT NULL DEFAULT 0,
            last_rendered_hash VARCHAR(40) DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_room_invite_messages_room (room_id),
            UNIQUE KEY uniq_room_chat_msg (room_id, chat_id, message_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function ensurePhase2Schema($pdo, ?string $stampDir = null, ?string $dbKey = null): bool
{
    static $checkedKeys = [];

    if (!is_object($pdo)) {
        return false;
    }

    try {
        $stampPath = getPhase2SchemaStampPath($stampDir, $dbKey);
        if (isset($checkedKeys[$stampPath]) && is_file($stampPath)) {
            return true;
        }
        if (is_file($stampPath)) {
            $checkedKeys[$stampPath] = true;
            return true;
        }

        applyPhase2SchemaDdl($pdo);

        @file_put_contents($stampPath, '020_v1|' . gmdate('c') . "\n", LOCK_EX);
        $checkedKeys[$stampPath] = true;
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Idempotent additive schema ensure for Phase 4 (migration 021: users.last_seen_at).
 * Runs under PHP-FPM (www-data) on first request and caches success via a stamp file
 * in sys_get_temp_dir(), resulting in 0 SQL queries on subsequent requests.
 */
function getPhase4SchemaStampPath(?string $stampDir = null, ?string $dbKey = null): string
{
    $dir = $stampDir !== null && $stampDir !== ''
        ? rtrim($stampDir, '/\\')
        : rtrim(sys_get_temp_dir(), '/\\');

    if ($dbKey === null || $dbKey === '') {
        $parts = [
            defined('DB_HOST') ? (string) DB_HOST : '',
            defined('DB_NAME') ? (string) DB_NAME : '',
            realpath(__DIR__ . '/..') ?: __DIR__,
        ];
        $dbKey = implode('|', $parts);
    }

    $hash = substr(hash('sha256', '021_v1|' . $dbKey), 0, 16);
    return $dir . DIRECTORY_SEPARATOR . 'moodon_schema_021_v1_' . $hash . '.stamp';
}

function applyPhase4SchemaDdl($pdo): void
{
    $lastSeenCol = $pdo->query("SHOW COLUMNS FROM users LIKE 'last_seen_at'")->fetch(PDO::FETCH_ASSOC);
    if (!$lastSeenCol) {
        $pdo->exec("ALTER TABLE users ADD COLUMN last_seen_at DATETIME NULL DEFAULT NULL");
    }

    try {
        $idx = $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'idx_users_last_seen_at'")->fetch(PDO::FETCH_ASSOC);
        if (!$idx) {
            $pdo->exec("ALTER TABLE users ADD INDEX idx_users_last_seen_at (last_seen_at)");
        }
    } catch (Throwable $e) {
        // Index creation is an optional performance hint; never fail schema ensure
    }
}

function ensurePhase4Schema($pdo, ?string $stampDir = null, ?string $dbKey = null): bool
{
    static $checkedKeys = [];

    if (!is_object($pdo)) {
        return false;
    }

    try {
        $stampPath = getPhase4SchemaStampPath($stampDir, $dbKey);
        if (isset($checkedKeys[$stampPath]) && is_file($stampPath)) {
            return true;
        }
        if (is_file($stampPath)) {
            $checkedKeys[$stampPath] = true;
            return true;
        }

        applyPhase4SchemaDdl($pdo);

        @file_put_contents($stampPath, '021_v1|' . gmdate('c') . "\n", LOCK_EX);
        $checkedKeys[$stampPath] = true;
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function usersHasLastSeenColumn($pdo): bool
{
    static $cache = [];
    if (!is_object($pdo)) {
        return false;
    }
    $key = spl_object_id($pdo);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'last_seen_at'");
        $cache[$key] = (bool) ($stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false);
    } catch (Throwable $e) {
        $cache[$key] = false;
    }

    return $cache[$key];
}

function touchUserLastSeen($pdo, int $userId): void
{
    if ($userId <= 0 || !is_object($pdo)) {
        return;
    }

    try {
        ensurePhase4Schema($pdo);
        $pdo->prepare("
            UPDATE users
            SET last_seen_at = NOW()
            WHERE id = ?
              AND (last_seen_at IS NULL OR last_seen_at < (NOW() - INTERVAL 60 SECOND))
        ")->execute([$userId]);
    } catch (Throwable $e) {
        // Best-effort presence touch; never interrupt request flow
    }
}

/**
 * Stamp-guarded self-healing 48-bot users pool (16 easy, 16 medium, 16 hard).
 * Safe to run on first request and as a fallback inside action_add_bot.
 */
function getBotPoolStampPath(?string $stampDir = null, ?string $dbKey = null): string
{
    $dir = $stampDir !== null && $stampDir !== ''
        ? rtrim($stampDir, '/\\')
        : rtrim(sys_get_temp_dir(), '/\\');

    if ($dbKey === null || $dbKey === '') {
        $parts = [
            defined('DB_HOST') ? (string) DB_HOST : '',
            defined('DB_NAME') ? (string) DB_NAME : '',
            realpath(__DIR__ . '/..') ?: __DIR__,
        ];
        $dbKey = implode('|', $parts);
    }

    $hash = substr(hash('sha256', 'bot_pool_48_v2|' . $dbKey), 0, 16);
    return $dir . DIRECTORY_SEPARATOR . 'moodon_bot_pool_48_v2_' . $hash . '.stamp';
}

function applyBotUsersPoolSeed($pdo): int
{
    if (!is_object($pdo)) {
        return 0;
    }

    require_once __DIR__ . '/bot_runtime.php';
    $defs = moodonGetBotPoolDefinitions();
    if (empty($defs)) {
        return 0;
    }

    $driver = '';
    if (method_exists($pdo, 'getAttribute')) {
        try {
            $driver = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $e) {
            $driver = '';
        }
    }

    // Detect optional columns on users table safely (outside DDL changes)
    $columns = [];
    if ($driver === 'sqlite') {
        try {
            $colStmt = $pdo->query("PRAGMA table_info(users)");
            foreach (($colStmt ? $colStmt->fetchAll(PDO::FETCH_ASSOC) : []) as $row) {
                if (!empty($row['name'])) {
                    $columns[(string) $row['name']] = true;
                }
            }
        } catch (Throwable $e) {
            $columns = [];
        }
    } else {
        try {
            $colStmt = $pdo->query("SHOW COLUMNS FROM users");
            foreach (($colStmt ? $colStmt->fetchAll(PDO::FETCH_ASSOC) : []) as $row) {
                if (!empty($row['Field'])) {
                    $columns[(string) $row['Field']] = true;
                }
            }
        } catch (Throwable $e) {
            $columns = [];
        }
    }

    $hasCustomName = empty($columns) || isset($columns['custom_name']);
    $hasCustomAvatar = empty($columns) || isset($columns['custom_avatar']);
    $hasHiddenLb = empty($columns) || isset($columns['is_hidden_in_leaderboard']);

    $insertCols = ['telegram_id', 'first_name', 'is_bot'];
    if ($hasCustomName) {
        $insertCols[] = 'custom_name';
    }
    if ($hasCustomAvatar) {
        $insertCols[] = 'custom_avatar';
    }
    if ($hasHiddenLb) {
        $insertCols[] = 'is_hidden_in_leaderboard';
    }

    $placeholders = implode(', ', array_fill(0, count($insertCols), '?'));
    $colSql = implode(', ', $insertCols);
    $insertPrefix = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO users' : 'INSERT IGNORE INTO users';
    $sql = "{$insertPrefix} ({$colSql}) VALUES ({$placeholders})";
    $stmt = $pdo->prepare($sql);

    $seeded = 0;
    foreach ($defs as $bot) {
        $params = [
            (int) $bot['telegram_id'],
            (string) $bot['first_name'],
            1,
        ];
        if ($hasCustomName) {
            $params[] = (string) $bot['custom_name'];
        }
        if ($hasCustomAvatar) {
            $avatarVal = trim((string) ($bot['custom_avatar'] ?? ''));
            $params[] = $avatarVal !== '' ? $avatarVal : null;
        }
        if ($hasHiddenLb) {
            $params[] = 1;
        }
        $stmt->execute($params);
        $seeded++;
    }

    if ($hasCustomAvatar) {
        $pdo->exec("UPDATE users SET custom_avatar = NULL WHERE is_bot = 1 AND custom_avatar LIKE '%\"type\":\"emoji\"%'");
    }

    return $seeded;
}

function ensureBotUsersPool($pdo, ?string $stampDir = null, ?string $dbKey = null, bool $force = false): bool
{
    static $checkedKeys = [];

    if (!is_object($pdo)) {
        return false;
    }

    try {
        $stampPath = getBotPoolStampPath($stampDir, $dbKey);
        if (!$force && isset($checkedKeys[$stampPath]) && is_file($stampPath)) {
            return true;
        }
        if (!$force && is_file($stampPath)) {
            $checkedKeys[$stampPath] = true;
            return true;
        }

        applyBotUsersPoolSeed($pdo);

        @file_put_contents($stampPath, 'bot_pool_48_v2|' . gmdate('c') . "\n", LOCK_EX);
        $checkedKeys[$stampPath] = true;
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Idempotent additive schema ensure for Voice Wave 1 (rooms.voice_mode, rooms.voice_call_url).
 * Runs under PHP-FPM on first request and caches success via a stamp file in sys_get_temp_dir(),
 * resulting in 0 SQL queries on subsequent requests.
 */
function getVoiceWave1SchemaStampPath(?string $stampDir = null, ?string $dbKey = null): string
{
    $dir = $stampDir !== null && $stampDir !== ''
        ? rtrim($stampDir, '/\\')
        : rtrim(sys_get_temp_dir(), '/\\');

    if ($dbKey === null || $dbKey === '') {
        $parts = [
            defined('DB_HOST') ? (string) DB_HOST : '',
            defined('DB_NAME') ? (string) DB_NAME : '',
            realpath(__DIR__ . '/..') ?: __DIR__,
        ];
        $dbKey = implode('|', $parts);
    }

    $hash = substr(hash('sha256', 'voice_wave1_v1|' . $dbKey), 0, 16);
    return $dir . DIRECTORY_SEPARATOR . 'moodon_schema_voice_w1_v1_' . $hash . '.stamp';
}

function applyVoiceWave1SchemaDdl($pdo): void
{
    $driver = '';
    if (method_exists($pdo, 'getAttribute')) {
        try {
            $driver = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $e) {
            $driver = '';
        }
    }

    if ($driver === 'sqlite') {
        $cols = [];
        $stmt = $pdo->query("PRAGMA table_info(rooms)");
        foreach (($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) as $row) {
            if (!empty($row['name'])) {
                $cols[(string) $row['name']] = true;
            }
        }
        if (!isset($cols['voice_mode'])) {
            $pdo->exec("ALTER TABLE rooms ADD COLUMN voice_mode VARCHAR(16) NOT NULL DEFAULT 'ptt'");
        }
        if (!isset($cols['voice_call_url'])) {
            $pdo->exec("ALTER TABLE rooms ADD COLUMN voice_call_url VARCHAR(255) DEFAULT NULL");
        }
        return;
    }

    $voiceModeCol = $pdo->query("SHOW COLUMNS FROM rooms LIKE 'voice_mode'")->fetch(PDO::FETCH_ASSOC);
    if (!$voiceModeCol) {
        $pdo->exec("ALTER TABLE rooms ADD COLUMN voice_mode VARCHAR(16) NOT NULL DEFAULT 'ptt'");
    }

    $voiceUrlCol = $pdo->query("SHOW COLUMNS FROM rooms LIKE 'voice_call_url'")->fetch(PDO::FETCH_ASSOC);
    if (!$voiceUrlCol) {
        $pdo->exec("ALTER TABLE rooms ADD COLUMN voice_call_url VARCHAR(255) DEFAULT NULL");
    }
}

function ensureVoiceWave1Schema($pdo, ?string $stampDir = null, ?string $dbKey = null, bool $force = false): bool
{
    static $checkedKeys = [];

    if (!is_object($pdo)) {
        return false;
    }

    try {
        $stampPath = getVoiceWave1SchemaStampPath($stampDir, $dbKey);
        if (!$force && isset($checkedKeys[$stampPath]) && is_file($stampPath)) {
            return true;
        }
        if (!$force && is_file($stampPath)) {
            $checkedKeys[$stampPath] = true;
            return true;
        }

        applyVoiceWave1SchemaDdl($pdo);

        @file_put_contents($stampPath, 'voice_wave1_v1|' . gmdate('c') . "\n", LOCK_EX);
        $checkedKeys[$stampPath] = true;
        return true;
    } catch (Throwable $e) {
        return false;
    }
}
