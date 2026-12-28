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
