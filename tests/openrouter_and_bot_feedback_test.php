<?php
declare(strict_types=1);

define('MOODON_BOT_LIBRARY_ONLY', true);
define('ADMIN_IDS', ['207737178']);
define('OPENROUTER_API_KEY', 'sk-or-test-dummy-key-123456');

require_once __DIR__ . '/../server/lib/AI/AIService.php';
require_once __DIR__ . '/../server/bot.php';

function assertTrue(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
}

function assertTelegramHtml(string $html, string $label): void
{
    assertTrue(mb_strlen($html, 'UTF-8') <= 4096, "$label: exceeds 4096 chars");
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

function extractFunctionFromSource(string $source, string $funcName): string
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

// === 1. OpenRouterProvider unit tests ===
$captured = null;
$mockTransport = static function (string $url, array $headers, array $payload, int $connectTimeout, int $timeout) use (&$captured): array {
    $captured = [
        'url' => $url,
        'headers' => $headers,
        'payload' => $payload,
        'connect_timeout' => $connectTimeout,
        'timeout' => $timeout,
    ];
    return [
        'http_code' => 200,
        'body' => json_encode([
            'model' => 'google/gemma-4-31b-it:free',
            'choices' => [
                ['message' => ['role' => 'assistant', 'content' => 'Привет из OpenRouter!']],
            ],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
        ], JSON_UNESCAPED_UNICODE),
        'curl_error' => '',
    ];
};

$orProvider = new OpenRouterProvider(null, null, $mockTransport);
assertTrue($orProvider instanceof AIProvider, 'OpenRouterProvider implements AIProvider');
assertTrue(
    $orProvider->getModels() === ['google/gemma-4-31b-it:free', 'z-ai/glm-5.3:free', 'openrouter/free'],
    'OpenRouterProvider uses default fallback models array'
);

$res = $orProvider->text(
    [['role' => 'user', 'content' => 'Скажи привет']],
    ['temperature' => 0.5, 'max_tokens' => 64]
);
assertTrue($res['content'] === 'Привет из OpenRouter!', 'OpenRouterProvider parses text content');
assertTrue(($res['usage']['total_tokens'] ?? 0) === 15, 'OpenRouterProvider returns usage');
assertTrue($captured !== null, 'OpenRouterProvider invoked transport');
assertTrue($captured['url'] === 'https://openrouter.ai/api/v1/chat/completions', 'OpenRouterProvider uses OpenRouter endpoint');
assertTrue($captured['connect_timeout'] === 2, 'OpenRouterProvider connect timeout is 2s');
assertTrue($captured['timeout'] === 4, 'OpenRouterProvider request timeout is 4s');
assertTrue(
    $captured['payload']['models'] === ['google/gemma-4-31b-it:free', 'z-ai/glm-5.3:free', 'openrouter/free'],
    'OpenRouterProvider sends models array in payload'
);
assertTrue(in_array('Authorization: Bearer sk-or-test-dummy-key-123456', $captured['headers'], true), 'OpenRouterProvider passes Bearer token');

// Override models via string and comma-separated list
assertTrue(
    OpenRouterProvider::resolveModels('custom/model-a:free') === ['custom/model-a:free'],
    'resolveModels supports single model override'
);
assertTrue(
    OpenRouterProvider::resolveModels('custom/a:free, custom/b:free, custom/a:free') === ['custom/a:free', 'custom/b:free'],
    'resolveModels supports comma-separated deduplicated override'
);

// Timeout error handling without leaking key
$timeoutProvider = new OpenRouterProvider('sk-or-secret-do-not-leak', null, static function (): array {
    return ['http_code' => 0, 'body' => '', 'curl_error' => 'Operation timed out after 4001 milliseconds'];
});
$caughtTimeout = false;
try {
    $timeoutProvider->text([['role' => 'user', 'content' => 'test']]);
} catch (Exception $e) {
    $caughtTimeout = true;
    assertTrue(!str_contains($e->getMessage(), 'sk-or-secret-do-not-leak'), 'OpenRouter timeout error does not leak API key');
}
assertTrue($caughtTimeout, 'OpenRouterProvider throws on cURL timeout');

// Missing API key throws
$caughtEmptyKey = false;
try {
    new OpenRouterProvider('');
} catch (Exception $e) {
    $caughtEmptyKey = true;
}
assertTrue($caughtEmptyKey, 'OpenRouterProvider throws when API key is empty');

// === 2. AIService provider selection ===
$autoText = AIService::getProvider('text', 'auto');
assertTrue($autoText instanceof OpenRouterProvider, 'AIService auto text selects OpenRouterProvider when OPENROUTER_API_KEY is set');

$explicitOr = AIService::getProvider('text', 'openrouter');
assertTrue($explicitOr instanceof OpenRouterProvider, 'AIService explicit openrouter selects OpenRouterProvider');

// Verify fallback to GigaChatProvider when OPENROUTER_API_KEY is NOT defined (isolated PHP subprocess)
$fallbackCmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
    "define('GIGACHAT_CLIENT_ID','id'); define('GIGACHAT_CLIENT_SECRET','sec'); "
    . "require " . var_export(__DIR__ . '/../server/lib/AI/AIService.php', true) . "; "
    . "echo get_class(AIService::getProvider('text', 'auto'));"
);
$fallbackClass = trim((string) shell_exec($fallbackCmd));
assertTrue($fallbackClass === 'GigaChatProvider', "AIService falls back to GigaChatProvider without OPENROUTER_API_KEY (got: $fallbackClass)");

// Verify OPENROUTER_TEXT_MODEL constant override in isolated PHP subprocess
$overrideCmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
    "define('OPENROUTER_API_KEY','k'); define('OPENROUTER_TEXT_MODEL','my/custom:free'); "
    . "require " . var_export(__DIR__ . '/../server/lib/AI/AIService.php', true) . "; "
    . "echo json_encode(AIService::getProvider('text', 'auto')->getModels());"
);
$overrideModels = trim((string) shell_exec($overrideCmd));
assertTrue($overrideModels === '["my\/custom:free"]' || $overrideModels === '["my/custom:free"]', "OPENROUTER_TEXT_MODEL overrides default models (got: $overrideModels)");

// === 3. Timeout guards in all legacy AI providers ===
$providerFiles = [
    __DIR__ . '/../server/lib/AI/Providers/GigaChatProvider.php' => 2,
    __DIR__ . '/../server/lib/GigaChat.php' => 2,
    __DIR__ . '/../server/lib/AI/Providers/YandexGPTProvider.php' => 1,
    __DIR__ . '/../server/lib/AI/Providers/HuggingFaceProvider.php' => 1,
];
foreach ($providerFiles as $path => $expectedCurlCalls) {
    $src = (string) file_get_contents($path);
    $connectCount = substr_count($src, 'CURLOPT_CONNECTTIMEOUT, 3');
    $timeoutCount = substr_count($src, 'CURLOPT_TIMEOUT, 5');
    assertTrue($connectCount >= $expectedCurlCalls, basename($path) . " sets CURLOPT_CONNECTTIMEOUT => 3 on all curl calls ($connectCount/$expectedCurlCalls)");
    assertTrue($timeoutCount >= $expectedCurlCalls, basename($path) . " sets CURLOPT_TIMEOUT => 5 on all curl calls ($timeoutCount/$expectedCurlCalls)");
}

// === 4. get_state lock-wait timeout guard & log_client_error filter ===
$roomSrc = (string) file_get_contents(__DIR__ . '/../server/actions/room.php');
assertTrue(str_contains($roomSrc, 'innodb_lock_wait_timeout = 1'), 'room.php bounds last_active update lock wait timeout to 1s');
assertTrue(str_contains($roomSrc, 'UPDATE room_players SET last_active = NOW()'), 'room.php keeps last_active update');

$apiSrc = (string) file_get_contents(__DIR__ . '/../server/api.php');
eval(extractFunctionFromSource($apiSrc, 'moodonShouldForwardClientErrorToTelegram'));
$apiRlFile = rtrim(sys_get_temp_dir(), '/\\') . '/pgb_test_auth_poll_rl_' . uniqid('', true) . '.json';
try {
    $t0 = 1700001000;
    assertTrue(moodonShouldForwardClientErrorToTelegram('auth_bot_auth_poll_resumed', $apiRlFile, 3, 60, $t0) === false, 'auth_bot_auth_poll_resumed suppressed from TelegramLogger');
    assertTrue(moodonShouldForwardClientErrorToTelegram('auth_bot_auth_poll_success', $apiRlFile, 3, 60, $t0) === false, 'auth_bot_auth_poll_success suppressed from TelegramLogger');
    assertTrue(moodonShouldForwardClientErrorToTelegram('  AUTH_BOT_AUTH_POLL_TIMEOUT ', $apiRlFile, 3, 60, $t0) === false, 'auth_bot_auth_poll_* suppressed case-insensitively');
    assertTrue(moodonShouldForwardClientErrorToTelegram('Real JS Error 1', $apiRlFile, 3, 60, $t0) === true, 'suppressed auth_bot_auth_poll_* events do not consume rate-limit quota');
} finally {
    @unlink($apiRlFile);
}

// === 5. Bot /dm command and /help_admin ===
$botSrc = (string) file_get_contents(__DIR__ . '/../server/bot.php');
assertTrue(str_contains($botSrc, "if (\$commandName === '/dm')"), 'bot.php handles /dm command');
assertTrue(str_contains(getAdminHelpMessage(), '/dm'), '/help_admin documents /dm');
assertTelegramHtml(getAdminHelpMessage(), '/help_admin HTML validity');

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, telegram_id TEXT, username TEXT, first_name TEXT)");
$pdo->exec("INSERT INTO users (id, telegram_id, username, first_name) VALUES (42, '555111222', 'alice', 'Alice'), (43, '', 'notg', 'NoTG')");

$sentDms = [];
$okSender = static function ($chatId, $text) use (&$sentDms): string {
    $sentDms[] = ['chat_id' => $chatId, 'text' => $text];
    return json_encode(['ok' => true, 'result' => ['message_id' => 987]]);
};

// /dm by user_id
$dmByUserId = handleBotDmCommand($pdo, "/dm 42 Привет, починили баг!\nПопробуй ещё раз", $okSender);
assertTrue($dmByUserId['ok'] === true, '/dm by user_id succeeds');
assertTrue($dmByUserId['target_telegram_id'] === '555111222', '/dm resolves user_id 42 to telegram_id 555111222');
assertTrue(count($sentDms) === 1 && $sentDms[0]['chat_id'] === '555111222', '/dm sends to resolved telegram_id');
assertTrue($sentDms[0]['text'] === "Привет, починили баг!\nПопробуй ещё раз", '/dm preserves multiline text');
assertTelegramHtml($dmByUserId['reply'], '/dm success reply HTML');
assertTrue(str_contains($dmByUserId['reply'], 'доставлено'), '/dm reply reports delivery');

// /dm by telegram_id
$dmByTgId = handleBotDmCommand($pdo, '/dm 555111222 Спасибо за репорт', $okSender);
assertTrue($dmByTgId['ok'] === true && $dmByTgId['target_telegram_id'] === '555111222', '/dm by telegram_id succeeds');

// /dm direct telegram_id (user not yet in users table)
$dmDirectTg = handleBotDmCommand($pdo, '/dm 987654321 Ответ без регистрации', $okSender);
assertTrue($dmDirectTg['ok'] === true && $dmDirectTg['target_telegram_id'] === '987654321', '/dm direct telegram_id succeeds');

// /dm user without telegram_id
$dmNoTg = handleBotDmCommand($pdo, '/dm 43 Привет', $okSender);
assertTrue($dmNoTg['ok'] === false, '/dm fails cleanly when user has no telegram_id');
assertTelegramHtml($dmNoTg['reply'], '/dm no telegram_id reply HTML');

// /dm missing small user_id
$dmMissing = handleBotDmCommand($pdo, '/dm 999 Привет', $okSender);
assertTrue($dmMissing['ok'] === false && str_contains($dmMissing['reply'], 'не найден'), '/dm reports not found for unknown user_id');
assertTelegramHtml($dmMissing['reply'], '/dm missing user reply HTML');

// /dm delivery failure (blocked by user)
$failSender = static function (): string {
    return json_encode(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user']);
};
$dmBlocked = handleBotDmCommand($pdo, '/dm 42 Тест', $failSender);
assertTrue($dmBlocked['ok'] === false, '/dm detects Telegram send failure');
assertTrue(str_contains($dmBlocked['reply'], '403') && str_contains($dmBlocked['reply'], 'bot was blocked'), '/dm reports error code and description');
assertTelegramHtml($dmBlocked['reply'], '/dm blocked reply HTML');

// === 6. Bot incoming private feedback forwarding + 3/min rate limit ===
$loggedFeedback = [];
$feedbackReplies = [];
$fbLogger = static function (string $type, string $msg, array $data) use (&$loggedFeedback): bool {
    $loggedFeedback[] = ['type' => $type, 'msg' => $msg, 'data' => $data];
    return true;
};
$fbReplier = static function ($chatId, string $text) use (&$feedbackReplies): void {
    $feedbackReplies[] = ['chat_id' => $chatId, 'text' => $text];
};

$fbRlFile = rtrim(sys_get_temp_dir(), '/\\') . '/pgb_test_fb_rl_' . uniqid('', true) . '.json';
try {
    $baseTime = 1700002000;

    // Group message ignored
    $resGroup = handlePrivateFeedbackMessage($pdo, [
        'chat' => ['id' => -100123, 'type' => 'supergroup'],
        'from' => ['id' => 555111222, 'first_name' => 'Alice', 'username' => 'alice'],
        'text' => 'Привет в группе',
    ], $fbLogger, $fbReplier, $fbRlFile, $baseTime);
    assertTrue($resGroup['handled'] === false && $resGroup['reason'] === 'not_private', 'group chat text ignored by feedback handler');

    // Empty message ignored
    $resEmpty = handlePrivateFeedbackMessage($pdo, [
        'chat' => ['id' => 555111222, 'type' => 'private'],
        'from' => ['id' => 555111222, 'first_name' => 'Alice'],
        'text' => '   ',
    ], $fbLogger, $fbReplier, $fbRlFile, $baseTime);
    assertTrue($resEmpty['handled'] === false && $resEmpty['reason'] === 'empty_text', 'empty text ignored by feedback handler');

    // Known command ignored
    $resKnownCmd = handlePrivateFeedbackMessage($pdo, [
        'chat' => ['id' => 555111222, 'type' => 'private'],
        'from' => ['id' => 555111222, 'first_name' => 'Alice'],
        'text' => '/help',
    ], $fbLogger, $fbReplier, $fbRlFile, $baseTime);
    assertTrue($resKnownCmd['handled'] === false && $resKnownCmd['reason'] === 'known_command', 'known command ignored by feedback handler');

    // 1st private feedback forwarded
    $resFb1 = handlePrivateFeedbackMessage($pdo, [
        'chat' => ['id' => 555111222, 'type' => 'private'],
        'from' => ['id' => 555111222, 'first_name' => 'Alice', 'last_name' => 'Smith', 'username' => 'alice'],
        'text' => 'Классная игра, но кнопка зависла',
    ], $fbLogger, $fbReplier, $fbRlFile, $baseTime);
    assertTrue($resFb1['forwarded'] === true, '1st feedback forwarded');
    assertTrue(count($loggedFeedback) === 1, '1st feedback logged');
    assertTrue($loggedFeedback[0]['type'] === 'feedback', 'feedback logged under feedback category');
    assertTrue($loggedFeedback[0]['data']['user_id'] === 42, 'feedback includes resolved DB user_id');
    assertTrue($loggedFeedback[0]['data']['telegram_id'] === '555111222', 'feedback includes telegram_id');
    assertTrue($loggedFeedback[0]['data']['name'] === 'Alice Smith', 'feedback includes player name');
    assertTrue($loggedFeedback[0]['data']['username'] === '@alice', 'feedback includes @username');
    assertTrue($loggedFeedback[0]['data']['text'] === 'Классная игра, но кнопка зависла', 'feedback includes message text');
    assertTrue($feedbackReplies[0]['text'] === 'Спасибо! Передал сообщение разработчикам 🙌', 'feedback sends exact thank-you reply');

    // 2nd and 3rd within 60s allowed
    $resFb2 = handlePrivateFeedbackMessage($pdo, [
        'chat' => ['id' => 555111222, 'type' => 'private'],
        'from' => ['id' => 555111222, 'first_name' => 'Alice'],
        'text' => 'Сообщение 2',
    ], $fbLogger, $fbReplier, $fbRlFile, $baseTime + 10);
    $resFb3 = handlePrivateFeedbackMessage($pdo, [
        'chat' => ['id' => 555111222, 'type' => 'private'],
        'from' => ['id' => 555111222, 'first_name' => 'Alice'],
        'text' => 'Сообщение 3',
    ], $fbLogger, $fbReplier, $fbRlFile, $baseTime + 20);
    assertTrue($resFb2['forwarded'] === true && $resFb3['forwarded'] === true, '2nd and 3rd feedback messages allowed');

    // 4th within 60s rate-limited
    $resFb4 = handlePrivateFeedbackMessage($pdo, [
        'chat' => ['id' => 555111222, 'type' => 'private'],
        'from' => ['id' => 555111222, 'first_name' => 'Alice'],
        'text' => 'Спам 4',
    ], $fbLogger, $fbReplier, $fbRlFile, $baseTime + 30);
    assertTrue($resFb4['rate_limited'] === true && $resFb4['forwarded'] === false, '4th feedback within 60s rate-limited');
    assertTrue(count($loggedFeedback) === 3, 'rate-limited feedback not sent to TelegramLogger');

    // 5th after 61s allowed again
    $resFb5 = handlePrivateFeedbackMessage($pdo, [
        'chat' => ['id' => 555111222, 'type' => 'private'],
        'from' => ['id' => 555111222, 'first_name' => 'Alice'],
        'text' => 'Сообщение после паузы',
    ], $fbLogger, $fbReplier, $fbRlFile, $baseTime + 61);
    assertTrue($resFb5['forwarded'] === true && count($loggedFeedback) === 4, 'feedback allowed again after 60s window');
} finally {
    @unlink($fbRlFile);
}

echo "OK: openrouter_and_bot_feedback_test passed\n";
