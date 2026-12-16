<?php
// Select only the known legacy proxy or the official API. Do not automatically
// retry non-idempotent sends through another endpoint after an ambiguous failure.
function telegram_api_endpoint(string $token, string $method): string
{
    $origin = defined('TELEGRAM_API_DIRECT') && TELEGRAM_API_DIRECT === true
        ? 'https://api.telegram.org'
        : 'https://tgproxy.regucka1998.workers.dev';
    return $origin . '/bot' . $token . '/' . $method;
}
