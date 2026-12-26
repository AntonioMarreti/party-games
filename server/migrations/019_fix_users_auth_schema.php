<?php
// Owns the user_sessions / users auth schema previously altered in the request path
// and makes legacy users.auth_token nullable for strict MariaDB registration inserts.
require_once __DIR__ . '/../config.php';

if (!isset($pdo) || !$pdo instanceof PDO) {
    echo "Migration 019 skipped: database connection is not available.\n";
    exit(1);
}

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_sessions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            auth_token VARCHAR(64) UNIQUE NOT NULL,
            platform ENUM('tma','web','dev') DEFAULT 'web',
            device VARCHAR(150) DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_used DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_token (auth_token),
            INDEX idx_user (user_id),
            INDEX idx_last (last_used)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $ttlCol = $pdo->query("SHOW COLUMNS FROM users LIKE 'session_ttl_days'")->fetch(PDO::FETCH_ASSOC);
    if (!$ttlCol) {
        $pdo->exec("ALTER TABLE users ADD COLUMN session_ttl_days INT DEFAULT 30");
    }

    $authTokenCol = $pdo->query("SHOW COLUMNS FROM users LIKE 'auth_token'")->fetch(PDO::FETCH_ASSOC);
    if ($authTokenCol) {
        $pdo->exec("
            INSERT IGNORE INTO user_sessions (user_id, auth_token, platform, device)
            SELECT id, auth_token, 'web', 'Перенесено из старой системы'
            FROM users
            WHERE auth_token IS NOT NULL AND auth_token != ''
        ");

        if (($authTokenCol['Null'] ?? '') !== 'YES' || $authTokenCol['Default'] !== null) {
            $pdo->exec("ALTER TABLE users MODIFY COLUMN auth_token VARCHAR(64) NULL DEFAULT NULL");
        }
    }

    echo "Migration 019: users auth schema and user_sessions are ready.\n";
} catch (PDOException $e) {
    echo "Migration 019 error: " . $e->getMessage() . "\n";
    exit(1);
}
