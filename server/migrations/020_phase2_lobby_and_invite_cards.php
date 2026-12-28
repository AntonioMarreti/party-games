<?php
// Phase 2 schema migration (idempotent):
// 1. room_players.is_ready TINYINT(1) NOT NULL DEFAULT 0 (guest readiness in waiting rooms)
// 2. room_invite_messages table (live-updating Telegram bot invite cards)
require_once __DIR__ . '/../config.php';

if (!isset($pdo) || !$pdo instanceof PDO) {
    echo "Migration 020 skipped: database connection is not available.\n";
    exit(1);
}

try {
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

    echo "Migration 020: room_players.is_ready and room_invite_messages are ready.\n";
} catch (PDOException $e) {
    echo "Migration 020 error: " . $e->getMessage() . "\n";
    exit(1);
}
