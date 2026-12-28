<?php
// Phase 4 schema migration (idempotent):
// Adds users.last_seen_at DATETIME NULL DEFAULT NULL + index for online presence tracking.
require_once __DIR__ . '/../config.php';

if (!isset($pdo) || !$pdo instanceof PDO) {
    echo "Migration 021 skipped: database connection is not available.\n";
    exit(1);
}

try {
    $lastSeenCol = $pdo->query("SHOW COLUMNS FROM users LIKE 'last_seen_at'")->fetch(PDO::FETCH_ASSOC);
    if (!$lastSeenCol) {
        $pdo->exec("ALTER TABLE users ADD COLUMN last_seen_at DATETIME NULL DEFAULT NULL");
    }

    $idx = $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'idx_users_last_seen_at'")->fetch(PDO::FETCH_ASSOC);
    if (!$idx) {
        $pdo->exec("ALTER TABLE users ADD INDEX idx_users_last_seen_at (last_seen_at)");
    }

    echo "Migration 021: users.last_seen_at is ready.\n";
} catch (PDOException $e) {
    echo "Migration 021 error: " . $e->getMessage() . "\n";
    exit(1);
}
