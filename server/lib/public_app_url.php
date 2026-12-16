<?php
// A canonical URL is configured per installation, not derived from user input.
function configured_public_app_url(): ?string
{
    if (!defined('PUBLIC_APP_URL') || !is_string(PUBLIC_APP_URL)) {
        return null;
    }
    $url = trim(PUBLIC_APP_URL);
    $parts = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts) ||
        strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) ||
        isset($parts['user']) || isset($parts['pass']) ||
        isset($parts['query']) || isset($parts['fragment'])) {
        return null;
    }
    return rtrim($url, '/') . '/';
}
