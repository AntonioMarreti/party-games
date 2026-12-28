<?php
declare(strict_types=1);

// Verifies that every frontend apiRequest({ action: '...' }) call across js/
// is registered in server/api.php (with a real handler function) and audited
// against server/lib/beta.php restrictions.

$root = dirname(__DIR__);
$apiPath = $root . '/server/api.php';
$betaLibPath = $root . '/server/lib/beta.php';

$apiSrc = file_get_contents($apiPath);
$betaSrc = file_get_contents($betaLibPath);
if ($apiSrc === false || $betaSrc === false) {
    fwrite(STDERR, "FAIL: unable to read server/api.php or server/lib/beta.php\n");
    exit(1);
}

// 1. Collect routes + inline actions from server/api.php
$apiRoutes = [];
if (preg_match_all('/[\'"]([a-z0-9_]+)[\'"]\s*=>\s*[\'"](actions\/[a-z0-9_]+\.php)[\'"]/i', $apiSrc, $m, PREG_SET_ORDER)) {
    foreach ($m as $row) {
        $apiRoutes[$row[1]] = $row[2];
    }
}
$inlineActions = [];
if (preg_match_all('/\$action\s*===\s*[\'"]([a-z0-9_]+)[\'"]/i', $apiSrc, $m)) {
    foreach ($m[1] as $act) {
        $inlineActions[$act] = true;
    }
}
$allServerActions = array_merge(array_keys($apiRoutes), array_keys($inlineActions));
$allServerActionsMap = array_fill_keys($allServerActions, true);

// 2. Verify every route in server/api.php points to an existing file & action_<name>() function
$missingHandlers = [];
$actionFileCache = [];
foreach ($apiRoutes as $action => $relFile) {
    $full = $root . '/server/' . $relFile;
    if (!is_file($full)) {
        $missingHandlers[] = "$action -> missing file $relFile";
        continue;
    }
    if (!isset($actionFileCache[$full])) {
        $actionFileCache[$full] = (string) file_get_contents($full);
    }
    $fnPattern = '/function\s+action_' . preg_quote($action, '/') . '\s*\(/';
    if (!preg_match($fnPattern, $actionFileCache[$full])) {
        $missingHandlers[] = "$action -> missing function action_$action() in $relFile";
    }
}

// 3. Collect all apiRequest(...) action names from js/**/*.js
$jsActions = [];
$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/js'));
foreach ($rii as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'js') {
        continue;
    }
    $path = $file->getPathname();
    $rel = substr($path, strlen($root) + 1);
    $src = (string) file_get_contents($path);

    // Match direct apiRequest({ ... action: 'foo' ... })
    if (preg_match_all('/apiRequest\s*\(\s*\{([^;]{0,500}?)\}/s', $src, $calls)) {
        foreach ($calls[1] as $obj) {
            if (preg_match('/\baction\s*:\s*[\'"]([a-z0-9_]+)[\'"]/i', $obj, $am)) {
                $jsActions[$am[1]][$rel] = true;
            }
        }
    }
    // Match payload = { action: 'foo' } passed to apiRequest(payload) or FormData.append('action', 'foo')
    if (preg_match_all('/(?:payload|data|params)\s*=\s*\{[^;]{0,300}?\baction\s*:\s*[\'"]([a-z0-9_]+)[\'"]/is', $src, $pm)) {
        foreach ($pm[1] as $act) {
            $jsActions[$act][$rel] = true;
        }
    }
    if (preg_match_all('/\.append\s*\(\s*[\'"]action[\'"]\s*,\s*[\'"]([a-z0-9_]+)[\'"]\s*\)/i', $src, $fm)) {
        foreach ($fm[1] as $act) {
            $jsActions[$act][$rel] = true;
        }
    }
}

// Sanity check that key Phase 1-4 actions were discovered from JS
$mustHaveJsActions = [
    'update_room_settings',
    'toggle_room_ready',
    'send_room_invite_card_to_me',
    'quick_play',
];
foreach ($mustHaveJsActions as $required) {
    if (!isset($jsActions[$required])) {
        fwrite(STDERR, "FAIL: expected JS to call action '$required' but parser did not find it\n");
        exit(1);
    }
}

$missingInApi = [];
foreach ($jsActions as $action => $files) {
    if (!isset($allServerActionsMap[$action])) {
        $missingInApi[] = $action . ' (' . implode(', ', array_keys($files)) . ')';
    }
}

// 4. Verify betaForward action filter in server/lib/beta.php does not accidentally block regular gameplay actions
if (!preg_match("/preg_match\('(\/\^[^']+\/)',\s*\\\$action\)/", $betaSrc, $betaMatch)) {
    fwrite(STDERR, "FAIL: could not locate betaForward blocklist regex in server/lib/beta.php\n");
    exit(1);
}
$betaBlockRegex = $betaMatch[1];

// Actions intentionally handled separately or disallowed in Telegram beta proxy
$intentionallyBetaRestricted = [
    'login_tma' => true, // handled explicitly before blocklist in betaForward
    'dev_login' => true,
    'log_client_error' => true,
    'create_auth_session' => true,
    'poll_auth_session' => true,
    'create_qr_login_intent' => true,
    'poll_qr_login_intent' => true,
    'scan_qr_login_intent' => true,
    'approve_qr_login_intent' => true,
    'deny_qr_login_intent' => true,
    'redeem_qr_login_intent' => true,
];

$blockedUnexpectedly = [];
foreach ($jsActions as $action => $files) {
    if (isset($intentionallyBetaRestricted[$action])) {
        continue;
    }
    if (!preg_match('/^[a-z_0-9]+$/D', $action) || preg_match($betaBlockRegex, $action)) {
        $blockedUnexpectedly[] = $action . ' (' . implode(', ', array_keys($files)) . ')';
    }
}

// 5. Verify WS mutation list in beta.php and realtime.php includes Phase 1-3 room mutations
$realtimeSrc = (string) file_get_contents($root . '/server/lib/realtime.php');
foreach (['update_room_settings', 'toggle_room_ready', 'quick_play'] as $wsAction) {
    if (strpos($betaSrc, "'$wsAction'") === false) {
        fwrite(STDERR, "FAIL: server/lib/beta.php missing '$wsAction'\n");
        exit(1);
    }
    if (strpos($realtimeSrc, "'$wsAction'") === false) {
        fwrite(STDERR, "FAIL: server/lib/realtime.php missing '$wsAction'\n");
        exit(1);
    }
}

if (!empty($missingHandlers) || !empty($missingInApi) || !empty($blockedUnexpectedly)) {
    if (!empty($missingHandlers)) {
        fwrite(STDERR, "FAIL: Missing PHP handlers:\n - " . implode("\n - ", $missingHandlers) . "\n");
    }
    if (!empty($missingInApi)) {
        fwrite(STDERR, "FAIL: JS actions missing in server/api.php:\n - " . implode("\n - ", $missingInApi) . "\n");
    }
    if (!empty($blockedUnexpectedly)) {
        fwrite(STDERR, "FAIL: JS actions unexpectedly blocked by server/lib/beta.php:\n - " . implode("\n - ", $blockedUnexpectedly) . "\n");
    }
    exit(1);
}

echo sprintf(
    "OK: %d JS actions verified against %d server/api.php routes + %d inline actions and server/lib/beta.php\n",
    count($jsActions),
    count($apiRoutes),
    count($inlineActions)
);
