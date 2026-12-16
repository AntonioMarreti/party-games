<?php

$root = dirname(__DIR__);
require_once $root . '/server/lib/telegram_api_endpoint.php';

function configAssert($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

configAssert(telegram_api_endpoint('test-token', 'getMe') ===
    'https://tgproxy.regucka1998.workers.dev/bottest-token/getMe', 'Legacy server keeps existing transport');
define('TELEGRAM_API_DIRECT', true);
configAssert(telegram_api_endpoint('test-token', 'getMe') ===
    'https://api.telegram.org/bottest-token/getMe', 'New server uses direct Telegram API');

$rootHtaccess = (string) file_get_contents($root . '/.htaccess');
configAssert(
    (bool) preg_match('/RewriteRule\s+\^\(\?:logs\|server\/logs\)/', $rootHtaccess),
    'root .htaccess must deny /logs and /server/logs via mod_rewrite'
);
configAssert(
    str_contains($rootHtaccess, 'RedirectMatch 404 (?:^|/)(?:logs|server/logs)(?:/|$)'),
    'root .htaccess must deny log directories via mod_alias'
);
configAssert(
    str_contains($rootHtaccess, 'gigachat_(token|audit|usage)'),
    'root .htaccess must deny cached GigaChat files without mod_rewrite'
);

$serverHtaccess = (string) file_get_contents($root . '/server/.htaccess');
configAssert(
    (bool) preg_match('/RewriteRule\s+\^logs/', $serverHtaccess),
    'server/.htaccess must deny server/logs'
);

$phpFiles = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/server/lib'));
foreach ($iterator as $file) {
    if ($file->isFile() && $file->getExtension() === 'php') {
        $phpFiles[] = $file->getPathname();
    }
}
configAssert($phpFiles !== [], 'server/lib must contain PHP files');

foreach ($phpFiles as $file) {
    $contents = (string) file_get_contents($file);
    configAssert(
        !preg_match('/CURLOPT_SSL_VERIFYPEER\s*,\s*(false|0)\s*\)/i', $contents),
        'TLS peer verification must stay enabled in ' . $file
    );
}

$roomActions = (string) file_get_contents($root . '/server/actions/room.php');
configAssert(
    str_contains($roomActions, "unset(\$room['password'], \$room['ip_hash']);"),
    'get_state must strip room password hash and ip_hash'
);

echo "security_transport_config_test: OK\n";
