<?php
// server/lib/AI/Providers/OpenRouterProvider.php

require_once __DIR__ . '/../AIProvider.php';

class OpenRouterProvider implements AIProvider
{
    public const ENDPOINT = 'https://openrouter.ai/api/v1/chat/completions';
    public const DEFAULT_TEXT_MODELS = [
        'google/gemma-4-31b-it:free',
        'z-ai/glm-5.3:free',
        'openrouter/free',
    ];
    public const CONNECT_TIMEOUT = 2;
    public const TIMEOUT = 4;

    private $apiKey;
    private $models;
    private $httpTransport;

    /**
     * @param string|null $apiKey Optional override (defaults to OPENROUTER_API_KEY)
     * @param array|string|null $models Optional override (defaults to OPENROUTER_TEXT_MODEL or DEFAULT_TEXT_MODELS)
     * @param callable|null $httpTransport Optional test transport: fn(string $url, array $headers, array $payload, int $connectTimeout, int $timeout): array
     */
    public function __construct(?string $apiKey = null, $models = null, ?callable $httpTransport = null)
    {
        $resolvedKey = $apiKey !== null
            ? trim($apiKey)
            : (defined('OPENROUTER_API_KEY') ? trim((string) OPENROUTER_API_KEY) : '');

        if ($resolvedKey === '') {
            throw new Exception('OpenRouter API Key missing');
        }

        $this->apiKey = $resolvedKey;
        $this->models = self::resolveModels($models);
        $this->httpTransport = $httpTransport;
    }

    /**
     * Resolve ordered model list for OpenRouter server-side fallback.
     *
     * @param array|string|null $override
     * @return string[]
     */
    public static function resolveModels($override = null): array
    {
        $raw = $override;
        if ($raw === null && defined('OPENROUTER_TEXT_MODEL')) {
            $raw = OPENROUTER_TEXT_MODEL;
        }

        $parsed = [];
        if (is_array($raw)) {
            foreach ($raw as $item) {
                $m = trim((string) $item);
                if ($m !== '') {
                    $parsed[] = $m;
                }
            }
        } elseif (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed !== '') {
                foreach (explode(',', $trimmed) as $part) {
                    $m = trim($part);
                    if ($m !== '') {
                        $parsed[] = $m;
                    }
                }
            }
        }

        if (!empty($parsed)) {
            return array_values(array_unique($parsed));
        }

        return self::DEFAULT_TEXT_MODELS;
    }

    /**
     * @return string[]
     */
    public function getModels(): array
    {
        return $this->models;
    }

    public function buildPayload(array $messages, array $options = []): array
    {
        $models = isset($options['models'])
            ? self::resolveModels($options['models'])
            : $this->models;

        return [
            'models' => $models,
            'messages' => $messages,
            'temperature' => isset($options['temperature']) ? (float) $options['temperature'] : 0.7,
            'max_tokens' => isset($options['max_tokens']) ? (int) $options['max_tokens'] : 1024,
            'stream' => false,
        ];
    }

    /**
     * Generate text completion via OpenRouter with server-side model fallback.
     *
     * @param array $messages Chat history [['role' => 'user', 'content' => '...']]
     * @param array $options ['temperature' => 0.7, 'max_tokens' => 1024]
     * @return array Standardized response ['content' => '...', 'usage' => ..., 'model' => ...]
     */
    public function text(array $messages, array $options = [])
    {
        $payload = $this->buildPayload($messages, $options);
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $this->apiKey,
            'HTTP-Referer: https://moodon.top',
            'X-Title: Mood On',
        ];

        $result = $this->executeHttpRequest(
            self::ENDPOINT,
            $headers,
            $payload,
            self::CONNECT_TIMEOUT,
            self::TIMEOUT
        );

        $curlError = (string) ($result['curl_error'] ?? '');
        $httpCode = (int) ($result['http_code'] ?? 0);
        $body = (string) ($result['body'] ?? '');

        if ($curlError !== '') {
            throw new Exception('OpenRouter Request Error: ' . $curlError);
        }

        $json = json_decode($body, true);

        if ($httpCode < 200 || $httpCode >= 300 || !is_array($json)) {
            $errMsg = is_array($json)
                ? ($json['error']['message'] ?? $json['message'] ?? 'Unknown Error')
                : 'Invalid JSON response';
            throw new Exception("OpenRouter API Error ($httpCode): $errMsg");
        }

        $rawContent = $json['choices'][0]['message']['content'] ?? null;
        $content = self::extractTextContent($rawContent);

        if ($content === '') {
            $errMsg = $json['error']['message'] ?? 'Empty response content';
            throw new Exception("OpenRouter API Error ($httpCode): $errMsg");
        }

        return [
            'content' => $content,
            'usage' => is_array($json['usage'] ?? null) ? $json['usage'] : [],
            'model' => isset($json['model']) ? (string) $json['model'] : null,
        ];
    }

    public function image(string $prompt, array $options = [])
    {
        throw new Exception('Image generation not supported for OpenRouterProvider.');
    }

    private static function extractTextContent($rawContent): string
    {
        if (is_string($rawContent)) {
            return trim($rawContent);
        }
        if (is_array($rawContent)) {
            $parts = [];
            foreach ($rawContent as $item) {
                if (is_string($item)) {
                    $parts[] = $item;
                } elseif (is_array($item) && isset($item['text']) && is_string($item['text'])) {
                    $parts[] = $item['text'];
                }
            }
            return trim(implode("\n", $parts));
        }
        return '';
    }

    private function executeHttpRequest(string $url, array $headers, array $payload, int $connectTimeout, int $timeout): array
    {
        if ($this->httpTransport !== null) {
            return ($this->httpTransport)($url, $headers, $payload, $connectTimeout, $timeout);
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $connectTimeout);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);

        $body = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_errno($ch) ? (string) curl_error($ch) : '';
        curl_close($ch);

        return [
            'http_code' => $httpCode,
            'body' => is_string($body) ? $body : '',
            'curl_error' => $curlError,
        ];
    }
}
