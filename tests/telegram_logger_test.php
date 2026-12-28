<?php
declare(strict_types=1);

require_once __DIR__ . '/../server/lib/TelegramLogger.php';

function assertTrue(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
}

function assertValidTelegramHtml(string $html, string $label): void
{
    assertTrue(mb_strlen($html, 'UTF-8') <= 4096, "$label: exceeds 4096 Telegram char limit");
    // Wrap in root tag and parse strictly with XML parser to ensure all tags are balanced
    // and no unescaped <, >, or & exist outside valid HTML tags.
    $wrapped = '<root>' . $html . '</root>';
    $prev = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $xml = simplexml_load_string($wrapped);
    $errors = libxml_get_errors();
    libxml_use_internal_errors($prev);
    if ($xml === false || !empty($errors)) {
        $errMsg = !empty($errors) ? trim($errors[0]->message) : 'parse failed';
        fwrite(STDERR, "FAIL: $label: invalid Telegram HTML ($errMsg)\nHTML:\n$html\n");
        exit(1);
    }
}

// 1. Error message with XSS tags, ampersands in query string, quotes, Cyrillic, and long stack trace
$longStack = str_repeat("#0 /var/www/server/api.php(42): boom('Кириллица <script>&\"\\'test')\n", 40);
$errHtml = TelegramLogger::formatErrorMessage(
    'api<script>',
    [
        'message' => 'Boom <script>alert("x&y")</script> & \'quotes\'',
        'code' => 'ERR_<BAD>&1',
        'stack' => $longStack,
    ],
    [
        'user_id' => '42&admin=1',
        'endpoint' => '/server/api.php?foo=1&bar=<baz>',
        'method' => 'POST',
        'action' => 'update_room_settings&x=<1>',
        'environment' => 'dev.moodon.top',
    ]
);
assertValidTelegramHtml($errHtml, 'formatErrorMessage with XSS & long stack');
assertTrue(strpos($errHtml, '<script>') === false, 'raw <script> must be escaped');
assertTrue(strpos($errHtml, '&lt;script&gt;') !== false, 'escaped &lt;script&gt; present');
assertTrue(strpos($errHtml, '?foo=1&amp;bar=&lt;baz&gt;') !== false, 'endpoint query string escaped');
assertTrue(strpos($errHtml, 'dev.moodon.top') !== false, 'environment preserved');

// 2. Error message with alternative keys ('error' / 'e') instead of 'message'
$altErrHtml = TelegramLogger::formatErrorMessage('bunker_ai', ['error' => 'Timeout <5s> & retry']);
assertValidTelegramHtml($altErrHtml, 'formatErrorMessage with error key');
assertTrue(strpos($altErrHtml, 'Timeout &lt;5s&gt; &amp; retry') !== false, 'fallback error key used and escaped');

// 3. Event message with massive nested data and hostile HTML chars
$hugeData = [
    'files' => array_fill(0, 80, '/srv/app/server/actions/room.php?x=1&y=<tag>"quote"'),
    'cyrillic' => str_repeat('Привет мир! ', 100),
];
$evtHtml = TelegramLogger::formatEventMessage('room', 'Event <a href="x">bad</a> & ok', $hugeData);
assertValidTelegramHtml($evtHtml, 'formatEventMessage with huge data');
assertTrue(strpos($evtHtml, '<a href=') === false, 'raw anchor tag must be escaped');

// 4. UTF-8 truncation must never leave broken multibyte bytes
$cyr = str_repeat('Ж', 500);
$trunc = TelegramLogger::truncateUtf8($cyr, 50);
assertTrue(mb_check_encoding($trunc, 'UTF-8'), 'truncateUtf8 preserves valid UTF-8');
assertTrue(mb_strlen($trunc, 'UTF-8') === 50, 'truncateUtf8 respects char limit');

// 5. Token redaction in sanitizeSecretText
$sanitized = TelegramLogger::sanitizeSecretText('Curl Error: could not resolve https://api.telegram.org/bot123456789:AAH_SecretTokenExample_1234/sendMessage');
assertTrue(strpos($sanitized, 'AAH_SecretTokenExample_1234') === false, 'bot token must be redacted');
assertTrue(strpos($sanitized, 'bot[REDACTED]') !== false, 'redaction placeholder present');

// 6. Safe diagnose() output never exposes secrets when unconfigured
$diag = TelegramLogger::diagnose(false);
assertTrue($diag['has_bot_token'] === false, 'unconfigured token reported false');
assertTrue($diag['has_log_chat_id'] === false, 'unconfigured chat_id reported false');
assertTrue($diag['chat_id_kind'] === 'missing', 'missing chat_id_kind');
assertTrue($diag['send_attempted'] === false, 'send_attempted false when sendTest=false');

echo "OK: TelegramLogger HTML escaping, length limits, UTF-8 safety, redaction, and diagnostics passed\n";
