<?php
require __DIR__ . '/../server/lib/beta.php';
require __DIR__ . '/../server/lib/opcache_sync.php';

function checkBeta($check, string $msg = 'beta gate failed') {
    if (!$check) throw new Exception($msg);
}

$key=random_bytes(32);
$session=['uid'=>42, 'token'=>'real-session-token', 'expires'=>time()+60];
$cookie=betaSeal($session,$key);
checkBeta(betaOpen($cookie,$key)===$session, 'betaOpen valid');
checkBeta(!betaOpen($cookie,random_bytes(32)), 'betaOpen wrong key');
checkBeta(!betaOpen(substr($cookie,2),$key), 'betaOpen malformed');
checkBeta(!betaOpen(betaSeal(['expires'=>time()-1],$key),$key), 'betaOpen expired');
foreach (['','user%5Bid%5D=42','user=x&user=y','auth_date='.time().'&hash='.str_repeat('a',64).'&signature='.str_repeat('A',86)] as $v) {
    checkBeta(betaIdentity($v,time())===null, 'betaIdentity reject');
}

// Legacy beta compatibility: quick_play joins an open room without password
$calls = [];
$qpJoin = betaHandleLegacyUnknownAction('quick_play', ['action' => 'quick_play', 'game_type' => 'bunker'], $session, function (array $p) use (&$calls) {
    $calls[] = $p['action'];
    if ($p['action'] === 'get_public_rooms') {
        return ['status' => 'ok', 'rooms' => [
            ['room_id' => 10, 'room_code' => 'LOCKED', 'game_type' => 'bunker', 'has_password' => 1],
            ['room_id' => 11, 'room_code' => 'OPEN99', 'game_type' => 'bunker', 'has_password' => 0],
        ]];
    }
    if ($p['action'] === 'join_room' && $p['room_code'] === 'OPEN99') {
        return ['status' => 'ok', 'room_code' => 'OPEN99'];
    }
    return ['status' => 'error'];
});
checkBeta(($qpJoin['status'] ?? '') === 'ok' && ($qpJoin['mode'] ?? '') === 'joined' && ($qpJoin['room_code'] ?? '') === 'OPEN99', 'quick_play legacy join');

// Legacy beta compatibility: quick_play creates public room when none available
$qpCreate = betaHandleLegacyUnknownAction('quick_play', ['action' => 'quick_play', 'game_type' => 'spyfall'], $session, function (array $p) {
    if ($p['action'] === 'get_public_rooms') return ['status' => 'ok', 'rooms' => []];
    if ($p['action'] === 'create_room') return ['status' => 'ok', 'room_code' => 'NEW123'];
    if ($p['action'] === 'make_room_public') return ['status' => 'ok'];
    return ['status' => 'error'];
});
checkBeta(($qpCreate['status'] ?? '') === 'ok' && ($qpCreate['mode'] ?? '') === 'created_public' && ($qpCreate['room_code'] ?? '') === 'NEW123', 'quick_play legacy create');

// Legacy beta compatibility: update_room_settings makes room public via make_room_public
$ursPub = betaHandleLegacyUnknownAction('update_room_settings', [
    'action' => 'update_room_settings',
    'title' => 'Вечерний Бункер',
    'is_public' => '1',
    'remove_password' => '1',
], $session, function (array $p) {
    if ($p['action'] === 'get_state') {
        return ['status' => 'in_room', 'is_host' => 1, 'room' => ['id' => 7, 'room_code' => 'ABC123', 'status' => 'waiting', 'has_password' => 0, 'is_public' => 0, 'game_type' => 'lobby']];
    }
    if ($p['action'] === 'make_room_public') {
        return ['status' => 'ok'];
    }
    return ['status' => 'error'];
});
checkBeta(($ursPub['status'] ?? '') === 'ok' && ($ursPub['is_public'] ?? false) === true && ($ursPub['custom_title'] ?? '') === 'Вечерний Бункер', 'update_room_settings legacy make public');

// Legacy beta compatibility: password change returns friendly Russian error instead of Unknown action
$ursPass = betaHandleLegacyUnknownAction('update_room_settings', [
    'action' => 'update_room_settings',
    'title' => '',
    'is_public' => '0',
    'password' => 'secret123',
], $session, function (array $p) {
    if ($p['action'] === 'get_state') {
        return ['status' => 'in_room', 'is_host' => 1, 'room' => ['id' => 7, 'room_code' => 'ABC123', 'status' => 'waiting', 'has_password' => 0, 'is_public' => 0, 'game_type' => 'lobby']];
    }
    return ['status' => 'error'];
});
checkBeta(($ursPass['status'] ?? '') === 'error' && strpos($ursPass['message'] ?? '', 'Unknown action') === false, 'update_room_settings legacy password message');

// Legacy beta compatibility: toggle_room_ready & send_room_invite_card_to_me do not leak Unknown action
foreach (['toggle_room_ready', 'send_room_invite_card_to_me'] as $act) {
    $res = betaHandleLegacyUnknownAction($act, ['action' => $act], $session, fn() => ['status' => 'error']);
    checkBeta(($res['status'] ?? '') === 'error' && strpos($res['message'] ?? '', 'Unknown action') === false, "$act friendly message");
}

// OPcache sync helper smoke check (isolated temp dir)
$tmpRoot = sys_get_temp_dir() . '/moodon_opcache_test_' . bin2hex(random_bytes(4));
mkdir($tmpRoot . '/layout', 0777, true);
file_put_contents($tmpRoot . '/layout/version.php', '<?php $v = "1"; ?>');
checkBeta(moodonSyncOpcache($tmpRoot) === true, 'opcache sync first call triggers');
checkBeta(moodonSyncOpcache($tmpRoot) === false, 'opcache sync unchanged skips');
file_put_contents($tmpRoot . '/layout/version.php', '<?php $v = "2"; ?>');
checkBeta(moodonSyncOpcache($tmpRoot) === true, 'opcache sync version bump triggers');
@unlink($tmpRoot . '/layout/version.php');
@rmdir($tmpRoot . '/layout');
@rmdir($tmpRoot);

echo "OK: forged, malformed, expired, wrong-key, valid session, beta legacy compat, and opcache sync checks\n";
