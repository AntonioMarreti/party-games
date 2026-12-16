<?php
// server/config.example.php
// Rename this file to config.php and fill in your credentials.
// For production, prefer environment variables or a local untracked override.

// Database Settings
$db_host = 'localhost';
$db_name = 'your_database_name';
$db_user = 'your_database_user';
$db_pass = 'your_database_password';

// Telegram Bot Settings (Get from @BotFather)
define('BOT_TOKEN', '123456789:ABCDefGhIjKlMnOpQrStUvWxYz');
define('LOG_CHANNEL_ID', '-100xxxxxxxxxx'); // Optional: Channel for logs
define('BOT_USERNAME', 'your_bot_username');
// Optional: Public bot username for new invitations and links (default: moodonapp)
define('PUBLIC_BOT_USERNAME', 'moodonapp');
// Set explicitly per server during migration; keep the existing URL until cutover.
// define('PUBLIC_APP_URL', 'https://moodon.top/');
// Use Telegram directly on the new VPS after connectivity is verified.
// define('TELEGRAM_API_DIRECT', true);
define('TESTER_CHAT_IDS', [
    '-100xxxxxxxxxx', // Optional: tester group chat ids for welcome messages
]);
// Or use a comma-separated string:
// define('TESTER_CHAT_IDS', '-100xxxxxxxxxx,-100yyyyyyyyyy');

// Telegram Login (OIDC) — from BotFather > Web Login
define('TG_CLIENT_ID', 'your_bot_id');
define('TG_CLIENT_SECRET', 'your_client_secret');

// Admin IDs (Integer Telegram IDs)
define('ADMIN_IDS', [
    123456789,
]);

// Telegram Logger (Optional)
// require_once __DIR__ . '/lib/TelegramLogger.php';

// PDO Connection
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die(json_encode(['error' => 'Database connection failed']));
}
?>
