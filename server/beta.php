<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/opcache_sync.php';
moodonSyncOpcache();
if (($_SERVER['HTTP_HOST'] ?? '') !== 'dev.moodon.top' || !getenv('MOODON_BETA_MODE')) {
    http_response_code(404);
    exit;
}
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
require_once __DIR__ . '/lib/beta.php';
require_once __DIR__ . '/lib/realtime.php';
$mode = getenv('MOODON_BETA_MODE');
if ($mode === 'launch' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $nonce = bin2hex(random_bytes(16));
    header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; connect-src 'self'; style-src 'unsafe-inline'; base-uri 'none'");
    ?>
<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Mood On Beta</title>
<style>body{background:#15171a;color:white;font:17px system-ui;text-align:center;padding:32vh 6vw 0}b{color:#bfff00}</style>
<b>Mood On Beta</b><p id="status">Входим через Telegram…</p>
<script nonce="<?=$nonce?>">
(async () => {
    const data = new URLSearchParams(location.hash.slice(1)).get('tgWebAppData');
    if (!data) return location.replace(<?=getenv('MOODON_SIGNED') === '1' ? "'/index.php'" : "'/__access'"?> + location.search + location.hash);
    try {
        const r = await fetch('/__telegram', {method:'POST',body:new URLSearchParams({initData:data})});
        const result = await r.json();
        if (!r.ok || result.status !== 'ok') throw Error();
        localStorage.setItem('pg_token', result.client);
        location.replace('/index.php' + location.search + location.hash);
    } catch {
        document.getElementById('status').textContent='Не удалось войти. Закрой бету и открой её заново через Telegram.';
    }
})();
</script></html>
    <?php
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' ||
    ($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://dev.moodon.top') {
    http_response_code(403);
    exit;
}
try {
    $gate = trim(file_get_contents('/etc/moodon-dev-access/signing-key'));
    if (strlen($gate) < 16) throw new RuntimeException();
    $key = hash_hkdf('sha256', $gate, 32, 'moodon-beta-session-v1');
    $session = betaOpen($_COOKIE['__Host-moodon_beta'] ?? '', $key);
    if (!isset($session['tg'], $session['token'], $session['client'], $session['uid'])) $session = null;
    if ($mode === 'launch') betaLaunch($key, $gate, $session);
    if ($mode === 'api') betaForward($session, $key);
    http_response_code(404);
} catch (Throwable $e) {
    error_log('Beta API: ' . get_class($e) . ' at line ' . $e->getLine());
    http_response_code(502);
    betaReply(['status'=>'error','message'=>'Сервис временно недоступен']);
}
