<?php
declare(strict_types=1);

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$authCode = file_get_contents($root . '/server/auth.php');
$migrationCode = file_get_contents($root . '/server/migrations/019_fix_users_auth_schema.php');
$migrateSh = file_get_contents($root . '/tools/migrate.sh');

assertTrue($authCode !== false, 'server/auth.php must be readable');
assertTrue($migrationCode !== false, 'migration 019 must be readable');
assertTrue($migrateSh !== false, 'tools/migrate.sh must be readable');

// 1. Extract registerOrLoginUser() body and ensure runtime DDL/backfill was removed.
$fnPos = strpos($authCode, 'function registerOrLoginUser(');
assertTrue($fnPos !== false, 'registerOrLoginUser() must exist');
$nextFnPos = strpos($authCode, "\nfunction ", $fnPos + 1);
$registerBody = $nextFnPos === false ? substr($authCode, $fnPos) : substr($authCode, $fnPos, $nextFnPos - $fnPos);

assertTrue(stripos($registerBody, 'CREATE TABLE') === false, 'registerOrLoginUser() must not execute CREATE TABLE');
assertTrue(stripos($registerBody, 'ALTER TABLE') === false, 'registerOrLoginUser() must not execute ALTER TABLE');
assertTrue(stripos($registerBody, 'INSERT IGNORE INTO user_sessions') === false, 'registerOrLoginUser() must not run legacy token backfill');
assertTrue(
    strpos($registerBody, 'INSERT INTO users (telegram_id, first_name, username, photo_url) VALUES (?, ?, ?, ?)') !== false,
    'registerOrLoginUser() must keep the user registration INSERT statement'
);

// 2. Verify migration 019 owns the schema + backfill + nullable auth_token fix.
foreach ([
    'CREATE TABLE IF NOT EXISTS user_sessions',
    'INDEX idx_token (auth_token)',
    'INDEX idx_user (user_id)',
    'INDEX idx_last (last_used)',
    "SHOW COLUMNS FROM users LIKE 'session_ttl_days'",
    'ALTER TABLE users ADD COLUMN session_ttl_days INT DEFAULT 30',
    'INSERT IGNORE INTO user_sessions (user_id, auth_token, platform, device)',
    'ALTER TABLE users MODIFY COLUMN auth_token VARCHAR(64) NULL DEFAULT NULL',
] as $needle) {
    assertTrue(strpos($migrationCode, $needle) !== false, "migration 019 must contain: {$needle}");
}

// 3. Verify tools/migrate.sh allowlists migration 019.
assertTrue(
    strpos($migrateSh, '"019") MIGRATION_FILE="server/migrations/019_fix_users_auth_schema.php" ;;') !== false,
    'tools/migrate.sh must allowlist migration 019'
);

// 4. Offline SQLite strict-insert check mirroring MariaDB strict mode behavior.
if (extension_loaded('pdo_sqlite')) {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Pre-migration schema: auth_token NOT NULL without default fails registration INSERT.
    $pdo->exec('
        CREATE TABLE users_before (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            telegram_id INTEGER NOT NULL UNIQUE,
            username TEXT DEFAULT NULL,
            first_name TEXT DEFAULT NULL,
            photo_url TEXT DEFAULT NULL,
            auth_token TEXT NOT NULL,
            session_ttl_days INTEGER DEFAULT 30,
            is_tester INTEGER NOT NULL DEFAULT 0,
            hide_profile_badge INTEGER NOT NULL DEFAULT 0
        )
    ');

    $failedAsExpected = false;
    try {
        $pdo->prepare('INSERT INTO users_before (telegram_id, first_name, username, photo_url) VALUES (?, ?, ?, ?)')
            ->execute([900001, 'Test', 'tester', '']);
    } catch (PDOException $e) {
        $failedAsExpected = true;
    }
    assertTrue($failedAsExpected, 'INSERT without auth_token must fail when auth_token is NOT NULL without DEFAULT');

    // Post-migration schema: auth_token NULL DEFAULT NULL allows registration INSERT.
    $pdo->exec('
        CREATE TABLE users_after (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            telegram_id INTEGER NOT NULL UNIQUE,
            username TEXT DEFAULT NULL,
            first_name TEXT DEFAULT NULL,
            photo_url TEXT DEFAULT NULL,
            auth_token TEXT NULL DEFAULT NULL,
            session_ttl_days INTEGER DEFAULT 30,
            is_tester INTEGER NOT NULL DEFAULT 0,
            hide_profile_badge INTEGER NOT NULL DEFAULT 0
        )
    ');

    $pdo->prepare('INSERT INTO users_after (telegram_id, first_name, username, photo_url) VALUES (?, ?, ?, ?)')
        ->execute([900001, 'Test', 'tester', '']);

    $row = $pdo->query('SELECT telegram_id, first_name, username, auth_token, session_ttl_days FROM users_after WHERE telegram_id = 900001')
        ->fetch(PDO::FETCH_ASSOC);
    assertTrue($row !== false, 'Inserted user must be readable');
    assertTrue($row['auth_token'] === null, 'New user auth_token must default to NULL');
    assertTrue((int) $row['session_ttl_days'] === 30, 'New user session_ttl_days must default to 30');
}

echo "OK: auth_register_schema_test passed.\n";
