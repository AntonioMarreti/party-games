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
