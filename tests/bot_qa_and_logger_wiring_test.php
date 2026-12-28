<?php
declare(strict_types=1);

define('MOODON_BOT_LIBRARY_ONLY', true);
define('ADMIN_IDS', ['207737178', 777000]);

require_once __DIR__ . '/../server/bot.php';
require_once __DIR__ . '/../server/actions/qa.php';

function botTestAssert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
}

function botTestAssertTelegramHtml(string $html, string $label): void
{
    botTestAssert(mb_strlen($html, 'UTF-8') <= 4096, "$label: exceeds 4096 UTF-8 chars");
    botTestAssert(mb_check_encoding($html, 'UTF-8'), "$label: invalid UTF-8");
    // Replace custom <tg-emoji ...> tags with valid XML-friendly spans for strict balance verification
    $normalized = preg_replace('/<tg-emoji\s+emoji-id="[^"]+">/', '<span>', $html);
    $normalized = str_replace('</tg-emoji>', '</span>', (string) $normalized);
    $prev = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $xml = simplexml_load_string('<root>' . $normalized . '</root>');
    $errors = libxml_get_errors();
    libxml_use_internal_errors($prev);
    if ($xml === false || !empty($errors)) {
        $msg = !empty($errors) ? trim($errors[0]->message) : 'parse failed';
        fwrite(STDERR, "FAIL: $label: invalid Telegram HTML ($msg)\n$html\n");
        exit(1);
    }
}

function extractPhpFunction(string $source, string $funcName): string
{
    $tokens = token_get_all($source);
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            $j++;
        }
        if ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && $tokens[$j][1] === $funcName) {
            $out = '';
            $depth = 0;
            $seenOpenBrace = false;
            for ($k = $i; $k < $count; $k++) {
                $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                $out .= $text;
                if ($text === '{') {
                    $depth++;
                    $seenOpenBrace = true;
                } elseif ($text === '}') {
                    $depth--;
                    if ($seenOpenBrace && $depth === 0) {
                        return $out;
                    }
                }
            }
        }
    }
    throw new RuntimeException("Function $funcName not found");
}

// 1. Verify server/bot.php wires opcache_sync and TelegramLogger
$botSrc = (string) file_get_contents(__DIR__ . '/../server/bot.php');
botTestAssert(str_contains($botSrc, "require_once __DIR__ . '/lib/opcache_sync.php';"), 'bot.php requires opcache_sync.php');
botTestAssert(str_contains($botSrc, 'moodonSyncOpcache();'), 'bot.php calls moodonSyncOpcache()');
botTestAssert(str_contains($botSrc, "require_once __DIR__ . '/lib/TelegramLogger.php';"), 'bot.php requires TelegramLogger.php');
botTestAssert(class_exists('TelegramLogger'), 'TelegramLogger class loaded via bot.php');

// 2. Verify webhook secret check helper
botTestAssert(isBotWebhookSecretAuthorized([], '') === true, 'empty webhook secret permits requests');
botTestAssert(isBotWebhookSecretAuthorized(['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 's3cr3t'], 's3cr3t') === true, 'matching webhook secret accepted');
botTestAssert(isBotWebhookSecretAuthorized(['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 'wrong'], 's3cr3t') === false, 'wrong webhook secret rejected');
botTestAssert(isBotWebhookSecretAuthorized([], 's3cr3t') === false, 'missing webhook secret rejected');

// 3. Verify admin check supports string ADMIN_IDS, DB users.is_admin = 1, and DB without is_admin column
$pdoWithAdminCol = new PDO('sqlite::memory:');
$pdoWithAdminCol->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdoWithAdminCol->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdoWithAdminCol->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, telegram_id INTEGER, is_admin INTEGER DEFAULT 0)");
$pdoWithAdminCol->exec("INSERT INTO users (telegram_id, is_admin) VALUES (999111, 1), (999222, 0)");

botTestAssert(isBotAdminTelegramId($pdoWithAdminCol, 207737178) === true, 'string ADMIN_IDS matched by int telegram_id');
botTestAssert(isBotAdminTelegramId($pdoWithAdminCol, '777000') === true, 'int ADMIN_IDS matched by string telegram_id');
botTestAssert(isBotAdminTelegramId($pdoWithAdminCol, 999111) === true, 'users.is_admin = 1 grants admin access');
botTestAssert(isBotAdminTelegramId($pdoWithAdminCol, 999222) === false, 'users.is_admin = 0 denied admin access');
botTestAssert(isBotAdminTelegramId($pdoWithAdminCol, 0) === false, 'zero telegram_id denied');

$pdoNoAdminCol = new PDO('sqlite::memory:');
$pdoNoAdminCol->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdoNoAdminCol->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdoNoAdminCol->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, telegram_id INTEGER, is_tester INTEGER DEFAULT 0)");
$pdoNoAdminCol->exec("INSERT INTO users (telegram_id, is_tester) VALUES (999111, 1)");
botTestAssert(isBotAdminTelegramId($pdoNoAdminCol, 999111) === false, 'DB without is_admin column falls back cleanly');
botTestAssert(isBotAdminTelegramId($pdoNoAdminCol, 207737178) === true, 'ADMIN_IDS still works when DB lacks is_admin column');

// 4. Verify /qa without arguments shows last 5 reports + hint, and /qa <id> shows report details
$qaPdo = new PDO('sqlite::memory:');
$qaPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$qaPdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$qaPdo->exec("
    CREATE TABLE qa_bug_reports (
        id INTEGER PRIMARY KEY,
        user_id INTEGER,
        telegram_id INTEGER,
        username TEXT,
        first_name TEXT,
        is_tester INTEGER,
        is_admin INTEGER,
        type TEXT,
        severity TEXT,
        screen TEXT,
        status TEXT,
        admin_note TEXT,
        report_text TEXT,
        created_at TEXT,
        updated_at TEXT
    )
");
for ($i = 1; $i <= 7; $i++) {
    $stmt = $qaPdo->prepare("
        INSERT INTO qa_bug_reports (
            id, user_id, telegram_id, username, first_name, is_tester, is_admin,
            type, severity, screen, status, admin_note, report_text, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, 1, 0, 'bug', 'high', ?, 'new', NULL, ?, ?, ?)
    ");
    $stmt->execute([
        $i,
        100 + $i,
        200000 + $i,
        "tester$i",
        "Tester $i",
        "screen_$i",
        "Что не так:\nОшибка номер $i на экране\n\nКак должно быть:\nВсё должно работать",
        "2026-12-28 12:00:0$i",
        "2026-12-28 12:00:0$i",
    ]);
}

$qaNoArgReply = buildQaCommandReply($qaPdo, ['/qa']);
botTestAssertTelegramHtml($qaNoArgReply, '/qa without args');
botTestAssert(str_contains($qaNoArgReply, 'Последние QA reports: 5'), '/qa without args shows last 5 header');
botTestAssert(str_contains($qaNoArgReply, '#<b>7</b>'), '/qa without args includes newest report #7');
botTestAssert(str_contains($qaNoArgReply, '#<b>3</b>'), '/qa without args includes 5th newest report #3');
botTestAssert(!str_contains($qaNoArgReply, '#<b>2</b>'), '/qa without args omits older report #2');
botTestAssert(str_contains($qaNoArgReply, '/qa &lt;id&gt;'), '/qa without args includes /qa <id> hint');
botTestAssert(str_contains($qaNoArgReply, '/qa_status &lt;id&gt; &lt;status&gt;'), '/qa without args includes /qa_status hint');

$qaByIdReply = buildQaCommandReply($qaPdo, ['/qa', '4']);
botTestAssertTelegramHtml($qaByIdReply, '/qa 4');
botTestAssert(str_contains($qaByIdReply, 'QA report #4'), '/qa 4 shows report #4 details');
botTestAssert(str_contains($qaByIdReply, 'Ошибка номер 4 на экране'), '/qa 4 includes report body');

$qaMissingReply = buildQaCommandReply($qaPdo, ['/qa', '999']);
botTestAssert(str_contains($qaMissingReply, 'не найден'), '/qa 999 reports not found');

// 5. Verify /log_test handler wiring, /help_admin mention, and safe formatting
botTestAssert(str_contains($botSrc, "if (\$commandName === '/log_test')"), 'bot.php handles /log_test');
botTestAssert(str_contains(getAdminHelpMessage(), '/log_test'), '/help_admin mentions /log_test');

$logTestOk = formatLogTestReply([
    'has_log_chat_id' => true,
    'chat_id_masked' => '-100***454',
    'telegram_ok' => true,
    'telegram_error_code' => null,
    'telegram_description' => null,
]);
botTestAssertTelegramHtml($logTestOk, '/log_test ok reply');
botTestAssert(str_contains($logTestOk, 'has_log_chat_id: <b>true</b>'), '/log_test includes has_log_chat_id');
botTestAssert(str_contains($logTestOk, 'chat_id_masked: <b>-100***454</b>'), '/log_test includes chat_id_masked');
botTestAssert(str_contains($logTestOk, 'telegram_ok: <b>true</b>'), '/log_test includes telegram_ok');
botTestAssert(str_contains($logTestOk, 'telegram_error_code:'), '/log_test includes telegram_error_code');
botTestAssert(str_contains($logTestOk, 'telegram_description:'), '/log_test includes telegram_description');

$logTestFail = formatLogTestReply([
    'has_log_chat_id' => true,
    'chat_id_masked' => '-100***454',
    'telegram_ok' => false,
    'telegram_error_code' => 403,
    'telegram_description' => 'Forbidden: bot is not a member of the <channel> & chat',
]);
botTestAssertTelegramHtml($logTestFail, '/log_test error reply');
botTestAssert(str_contains($logTestFail, '403'), '/log_test includes error code');
botTestAssert(str_contains($logTestFail, '&lt;channel&gt; &amp; chat'), '/log_test escapes description HTML');

// 6. Verify QA logger truncation caps 12,000-char UTF-8 and HTML-heavy payloads to <= 4096
$longCyrillic = str_repeat('Длинный QA-репорт с кириллицей и деталями! ', 300); // > 12000 chars
$qaMsgCyr = qa_format_logger_message($longCyrillic);
botTestAssertTelegramHtml($qaMsgCyr, 'qa_format_logger_message long Cyrillic');
botTestAssert(preg_match('/<pre>([\s\S]*)<\/pre>/', $qaMsgCyr, $m) === 1, 'qa_format_logger_message wraps in <pre>');
botTestAssert(mb_strlen($m[1], 'UTF-8') <= 3800, 'qa_format_logger_message <pre> body <= 3800 UTF-8 chars');

$hostileHtml = str_repeat('<script>alert("x&y")</script>', 450); // > 13000 chars, expands heavily on escaping
$qaMsgHostile = qa_format_logger_message($hostileHtml);
botTestAssertTelegramHtml($qaMsgHostile, 'qa_format_logger_message hostile HTML');
botTestAssert(strpos($qaMsgHostile, '<script>') === false, 'qa_format_logger_message escapes raw HTML');

// 7. Verify log_client_error wiring in server/api.php and Telegram rate-limit/dedup behavior
$apiSrc = (string) file_get_contents(__DIR__ . '/../server/api.php');
botTestAssert(str_contains($apiSrc, "TelegramLogger::logError('validation'"), 'api.php forwards log_client_error via TelegramLogger::logError');
botTestAssert(!preg_match('/log_client_error.*?TelegramLogger::logEvent/s', $apiSrc), 'api.php log_client_error does not call TelegramLogger::logEvent');

eval(extractPhpFunction($apiSrc, 'moodonShouldForwardClientErrorToTelegram'));
$rlFile = rtrim(sys_get_temp_dir(), '/\\') . '/pgb_test_client_err_tg_rl_' . uniqid('', true) . '.json';
try {
    $t0 = 1700000000;
    botTestAssert(moodonShouldForwardClientErrorToTelegram('TypeError: cannot read x', $rlFile, 3, 60, $t0) === true, '1st unique client error allowed');
    botTestAssert(moodonShouldForwardClientErrorToTelegram('  typeerror: cannot read x ', $rlFile, 3, 60, $t0 + 5) === false, 'duplicate client error deduped within window');
    botTestAssert(moodonShouldForwardClientErrorToTelegram('ReferenceError: foo', $rlFile, 3, 60, $t0 + 10) === true, '2nd unique client error allowed');
    botTestAssert(moodonShouldForwardClientErrorToTelegram('RangeError: bar', $rlFile, 3, 60, $t0 + 20) === true, '3rd unique client error allowed');
    botTestAssert(moodonShouldForwardClientErrorToTelegram('SyntaxError: baz', $rlFile, 3, 60, $t0 + 30) === false, '4th unique client error blocked by 3/min cap');
    botTestAssert(moodonShouldForwardClientErrorToTelegram('TypeError: cannot read x', $rlFile, 3, 60, $t0 + 61) === true, 'client error allowed again in next window');
} finally {
    @unlink($rlFile);
}

echo "OK: bot_qa_and_logger_wiring_test passed\n";
