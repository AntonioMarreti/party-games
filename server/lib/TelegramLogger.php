<?php
// server/lib/TelegramLogger.php

require_once __DIR__ . '/telegram_api_endpoint.php';

class TelegramLogger
{
    private const MAX_TELEGRAM_TEXT_LEN = 3900;

    private static $emoji = [
        'database' => '🗄️',
        'api' => '🔗',
        'validation' => '⚠️',
        'auth' => '🔐',
        'blockchain' => '⛓️',
        'payment' => '💳',
        'game' => '🎮',
        'room' => '🚪',
        'achievement' => '🏆',
        'user' => '👤',
        'social' => '🤝',
        'feedback' => '💬',
        'unknown' => '❌'
    ];

    public static $lastError = null;
    public static $lastResponse = null;

    public static function escapeHtml($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function truncateUtf8(string $value, int $maxChars): string
    {
        if ($maxChars <= 0) {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($value, 'UTF-8') <= $maxChars) {
                return $value;
            }
            return mb_substr($value, 0, max(1, $maxChars - 1), 'UTF-8') . '…';
        }
        if (strlen($value) <= $maxChars) {
            return $value;
        }
        return substr($value, 0, max(1, $maxChars - 1)) . '…';
    }

    public static function sanitizeSecretText(string $text): string
    {
        return (string) preg_replace('/bot[0-9]{5,}:[A-Za-z0-9_-]{10,}/', 'bot[REDACTED]', $text);
    }

    public static function sanitizeSensitiveData($data)
    {
        if (!is_array($data)) {
            return is_string($data) ? self::sanitizeSecretText($data) : $data;
        }

        $sensitiveKeys = [
            'token',
            'password',
            'passwd',
            'initdata',
            'init_data',
            'secret',
            'authorization',
            'auth_token',
            'session_token',
            'access_token',
            'refresh_token',
            'api_key',
            'apikey',
            'bot_token',
        ];

        $sanitized = [];
        foreach ($data as $key => $value) {
            $normalizedKey = strtolower((string) $key);
            if (in_array($normalizedKey, $sensitiveKeys, true)) {
                continue;
            }
            $sanitized[$key] = self::sanitizeSensitiveData($value);
        }

        return $sanitized;
    }

    public static function encodeData($data, int $maxRawChars = 2200): string
    {
        $data = self::sanitizeSensitiveData($data);
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
        }
        $encoded = json_encode($data, $flags);
        if (!is_string($encoded)) {
            $encoded = print_r($data, true);
        }
        return self::escapeHtml(self::truncateUtf8($encoded, $maxRawChars));
    }

    public static function formatEventMessage(string $eventType, string $message, $data = []): string
    {
        $data = self::sanitizeSensitiveData($data);
        $emoji = self::$emoji[$eventType] ?? 'ℹ️';
        $safeType = self::escapeHtml(strtoupper($eventType));
        $safeMsg = self::escapeHtml(self::truncateUtf8($message, 900));
        $time = date('Y-m-d H:i:s');

        $header = "$emoji <b>$safeType</b>\n\n";
        $header .= "<b>Message:</b> $safeMsg\n";
        $footer = "\n<b>Time:</b> $time";

        $dataBlock = '';
        if (!empty($data)) {
            $budget = max(200, self::MAX_TELEGRAM_TEXT_LEN - strlen($header) - strlen($footer) - 40);
            // Escaping can expand < > & up to ~5x in worst-case payloads; keep raw budget conservative.
            $rawBudget = min(2200, max(160, (int) floor($budget / 2)));
            $escapedData = self::encodeData($data, $rawBudget);
            if (strlen($escapedData) > $budget) {
                $escapedData = self::escapeHtml(self::truncateUtf8(is_string($data) ? $data : (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), max(120, (int) floor($budget / 6))));
            }
            $dataBlock = "<b>Data:</b>\n<pre>$escapedData</pre>";
        }

        return $header . $dataBlock . $footer;
    }

    public static function formatErrorMessage(string $errorType, $errorData, array $context = []): string
    {
        if (!is_array($errorData)) {
            $errorData = ['message' => (string) $errorData];
        }
        $errorData = self::sanitizeSensitiveData($errorData);
        $context = self::sanitizeSensitiveData($context);

        $emoji = self::$emoji[$errorType] ?? self::$emoji['unknown'];
        $safeType = self::escapeHtml(strtoupper($errorType));

        $rawMessage = $errorData['message']
            ?? $errorData['error']
            ?? $errorData['e']
            ?? null;
        if ($rawMessage === null || $rawMessage === '') {
            $rawMessage = !empty($errorData)
                ? (string) json_encode($errorData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : 'N/A';
        }

        $message = $emoji . ' <b>' . $safeType . " ERROR</b>\n\n";
        $message .= "📝 <b>Message:</b> " . self::escapeHtml(self::truncateUtf8((string) $rawMessage, 800)) . "\n";

        if (!empty($errorData['code'])) {
            $message .= "🔢 <b>Code:</b> " . self::escapeHtml(self::truncateUtf8((string) $errorData['code'], 120)) . "\n";
        }

        $userId = $context['user_id'] ?? $errorData['user_id'] ?? 'N/A';
        $endpoint = $context['endpoint'] ?? $_SERVER['REQUEST_URI'] ?? 'N/A';
        $method = $context['method'] ?? $_SERVER['REQUEST_METHOD'] ?? 'N/A';
        $env = $context['environment'] ?? ($_SERVER['HTTP_HOST'] ?? 'cli');

        $message .= "\n<b>CONTEXT:</b>\n";
        $message .= "👤 User: " . self::escapeHtml((string) $userId) . "\n";
        $message .= "🔗 Endpoint: " . self::escapeHtml(self::truncateUtf8((string) $endpoint, 300)) . "\n";
        $message .= "📍 Method: " . self::escapeHtml((string) $method) . "\n";

        if (!empty($context['action'])) {
            $message .= "⚙️ Action: " . self::escapeHtml(self::truncateUtf8((string) $context['action'], 120)) . "\n";
        }

        $message .= "🌍 Env: " . self::escapeHtml(self::truncateUtf8((string) $env, 120)) . "\n";
        $message .= "⏰ Time: " . date('Y-m-d H:i:s') . "\n";

        if (!empty($errorData['stack'])) {
            $budget = max(200, self::MAX_TELEGRAM_TEXT_LEN - strlen($message) - 40);
            $rawStackLimit = min(800, max(120, (int) floor($budget / 2)));
            $stack = self::escapeHtml(self::truncateUtf8((string) $errorData['stack'], $rawStackLimit));
            if (strlen($stack) > $budget) {
                $stack = self::escapeHtml(self::truncateUtf8((string) $errorData['stack'], max(80, (int) floor($budget / 6))));
            }
            $message .= "\n📋 <b>Stack:</b>\n<pre>" . $stack . "</pre>";
        }

        return $message;
    }

    public static function log($message, $data = [])
    {
        self::logEvent('unknown', (string) $message, $data);
    }

    public static function logEvent($eventType, $message, $data = [])
    {
        if (!self::hasLogChannelConfig()) {
            return false;
        }

        $text = self::formatEventMessage((string) $eventType, (string) $message, $data);

        return self::sendRequest('sendMessage', [
            'chat_id' => LOG_CHANNEL_ID,
            'text' => $text,
            'parse_mode' => 'HTML'
        ]);
    }

    public static function logError($errorType, $errorData, $context = [])
    {
        if (!self::hasLogChannelConfig()) {
            $fallbackMsg = is_array($errorData)
                ? ($errorData['message'] ?? $errorData['error'] ?? 'Unknown error')
                : (string) $errorData;
            error_log("TG LOG FAILED (No Config): " . self::sanitizeSecretText((string) $fallbackMsg));
            return false;
        }

        $message = self::formatErrorMessage((string) $errorType, $errorData, is_array($context) ? $context : []);

        return self::sendRequest('sendMessage', [
            'chat_id' => LOG_CHANNEL_ID,
            'text' => $message,
            'parse_mode' => 'HTML'
        ]);
    }

    public static function sendAnalytics($title, $text, $chatId = null)
    {
        if (!defined('BOT_TOKEN') || trim((string) BOT_TOKEN) === '') {
            return false;
        }

        $targetChat = $chatId ?? (defined('LOG_CHANNEL_ID') ? LOG_CHANNEL_ID : '');
        if (empty($targetChat)) {
            return false;
        }

        $message = "<b>" . self::escapeHtml((string) $title) . "</b>\n\n" . (string) $text;

        return self::sendRequest('sendMessage', [
            'chat_id' => $targetChat,
            'text' => $message,
            'parse_mode' => 'HTML'
        ]);
    }

    public static function info($message, $data = [])
    {
        if (!self::hasLogChannelConfig()) {
            return false;
        }

        $text = "ℹ️ <b>Info</b>\n\n";
        $text .= self::escapeHtml(self::truncateUtf8((string) $message, 900)) . "\n";

        if (!empty($data)) {
            $text .= "\n<pre>" . self::encodeData($data, 1800) . "</pre>";
        }

        $text .= "\n⏰ " . date('Y-m-d H:i:s');

        return self::sendRequest('sendMessage', [
            'chat_id' => LOG_CHANNEL_ID,
            'text' => $text,
            'parse_mode' => 'HTML'
        ]);
    }

    public static function sendToUser($chatId, $message)
    {
        if (!defined('BOT_TOKEN') || trim((string) BOT_TOKEN) === '') {
            return false;
        }

        return self::sendRequest('sendMessage', [
            'chat_id' => $chatId,
            'text' => (string) $message,
            'parse_mode' => 'HTML'
        ]);
    }

    public static function hasLogChannelConfig(): bool
    {
        return defined('BOT_TOKEN')
            && trim((string) BOT_TOKEN) !== ''
            && defined('LOG_CHANNEL_ID')
            && trim((string) LOG_CHANNEL_ID) !== '';
    }

    public static function diagnose(bool $sendTest = false): array
    {
        $hasToken = defined('BOT_TOKEN') && trim((string) BOT_TOKEN) !== '';
        $rawChatId = defined('LOG_CHANNEL_ID') ? trim((string) LOG_CHANNEL_ID) : '';
        $hasChatId = $rawChatId !== '';

        $chatKind = 'missing';
        $maskedChatId = null;
        if ($hasChatId) {
            if (strpos($rawChatId, '-100') === 0) {
                $chatKind = 'channel_supergroup';
                $maskedChatId = '-100***' . substr($rawChatId, -3);
            } elseif (strpos($rawChatId, '-') === 0) {
                $chatKind = 'group';
                $maskedChatId = '-***' . substr($rawChatId, -3);
            } elseif (strpos($rawChatId, '@') === 0) {
                $chatKind = 'username';
                $maskedChatId = '@' . substr($rawChatId, 1, 2) . '***';
            } elseif (ctype_digit($rawChatId)) {
                $chatKind = 'user';
                $maskedChatId = '***' . substr($rawChatId, -3);
            } else {
                $chatKind = 'other';
                $maskedChatId = '***';
            }
        }

        $diag = [
            'has_bot_token' => $hasToken,
            'has_log_chat_id' => $hasChatId,
            'chat_id_kind' => $chatKind,
            'chat_id_masked' => $maskedChatId,
            'endpoint_mode' => (defined('TELEGRAM_API_DIRECT') && TELEGRAM_API_DIRECT === true) ? 'direct' : 'proxy',
            'host' => (string) ($_SERVER['HTTP_HOST'] ?? 'cli'),
            'send_attempted' => false,
            'telegram_ok' => null,
            'telegram_http_code' => null,
            'telegram_error_code' => null,
            'telegram_description' => null,
            'curl_error' => null,
        ];

        if ($sendTest && $hasToken && $hasChatId) {
            $diag['send_attempted'] = true;
            $host = self::escapeHtml($diag['host']);
            self::sendRequest('sendMessage', [
                'chat_id' => $rawChatId,
                'text' => "✅ <b>TelegramLogger check</b>\n🌍 Host: {$host}\n⏰ " . date('Y-m-d H:i:s'),
                'parse_mode' => 'HTML',
                'disable_notification' => true,
            ]);
            if (is_array(self::$lastResponse)) {
                $diag['telegram_ok'] = self::$lastResponse['ok'] ?? false;
                $diag['telegram_http_code'] = self::$lastResponse['http_code'] ?? null;
                $diag['telegram_error_code'] = self::$lastResponse['error_code'] ?? null;
                $diag['telegram_description'] = self::$lastResponse['description'] ?? null;
                $diag['curl_error'] = self::$lastResponse['curl_error'] ?? null;
            }
        }

        return $diag;
    }

    public static function sendRequest($method, $params = [])
    {
        self::$lastError = null;
        self::$lastResponse = null;

        if (!defined('BOT_TOKEN') || trim((string) BOT_TOKEN) === '') {
            self::$lastError = "BOT_TOKEN not defined";
            self::$lastResponse = [
                'ok' => false,
                'http_code' => null,
                'error_code' => null,
                'description' => self::$lastError,
                'curl_error' => null,
            ];
            return false;
        }

        $hasFile = false;
        foreach ($params as $key => $value) {
            if ($value instanceof CURLFile) {
                $hasFile = true;
            } elseif (is_bool($value)) {
                $params[$key] = $value ? 'true' : 'false';
            } elseif (is_array($value) || is_object($value)) {
                $params[$key] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        $url = telegram_api_endpoint(trim((string) BOT_TOKEN), (string) $method);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, 1);
        if ($hasFile) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded; charset=utf-8']);
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
        curl_setopt($ch, CURLOPT_TIMEOUT, 8);

        $result = curl_exec($ch);

        if (curl_errno($ch)) {
            $curlErr = self::sanitizeSecretText((string) curl_error($ch));
            self::$lastError = 'Curl Error: ' . $curlErr;
            self::$lastResponse = [
                'ok' => false,
                'http_code' => null,
                'error_code' => null,
                'description' => null,
                'curl_error' => $curlErr,
            ];
            error_log("TG CURL ERROR: " . self::$lastError);
        } else {
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $decoded = is_string($result) ? json_decode($result, true) : null;
            $tgOk = is_array($decoded) && array_key_exists('ok', $decoded) ? (bool) $decoded['ok'] : ($httpCode >= 200 && $httpCode < 300);
            $tgErrCode = is_array($decoded) && isset($decoded['error_code']) ? (int) $decoded['error_code'] : null;
            $tgDesc = is_array($decoded) && isset($decoded['description'])
                ? self::sanitizeSecretText((string) $decoded['description'])
                : null;

            self::$lastResponse = [
                'ok' => $tgOk,
                'http_code' => $httpCode,
                'error_code' => $tgErrCode,
                'description' => $tgDesc,
                'curl_error' => null,
            ];

            if ($httpCode >= 400 || !$tgOk) {
                $safeRaw = self::sanitizeSecretText(is_string($result) ? self::truncateUtf8($result, 300) : '');
                self::$lastError = "HTTP $httpCode: " . ($tgDesc ?: $safeRaw);
                error_log("TG API ERROR: " . self::$lastError);
            }
        }

        curl_close($ch);

        return $result;
    }
}
