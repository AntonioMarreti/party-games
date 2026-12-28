<?php
declare(strict_types=1);

// Only the closed dev host uses this bridge. The stable API remains authoritative.
function betaIdentity(string $raw, int $now): ?int
{
    if (strlen($raw) > 16384) return null;
    $fields = [];
    foreach (explode('&', $raw) as $item) {
        $pair = explode('=', $item, 2);
        if (count($pair) !== 2) return null;
        $name = urldecode($pair[0]);
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $name) || isset($fields[$name])) return null;
        $fields[$name] = urldecode($pair[1]);
    }
    $date = $fields['auth_date'] ?? '';
    if (!ctype_digit($date) || $date < $now - 600 || $date > $now + 30) return null;
    $sig = base64_decode(strtr($fields['signature'] ?? '', '-_', '+/'), true);
    if (!$sig || strlen($sig) !== 64 || !preg_match('/^[a-f0-9]{64}$/D', $fields['hash'] ?? '')) return null;
    unset($fields['hash'], $fields['signature']);
    ksort($fields, SORT_STRING);
    $message = '8219831991:WebAppData';
    foreach ($fields as $name => $value) $message .= "\n$name=$value";
    $publicKey = hex2bin('e7bf03a2fa4602af4580703d88dda5bb59f32ed8b02a56c187fe7d34caed242d');
    if (!sodium_crypto_sign_verify_detached($sig, $message, $publicKey)) return null;
    $id = json_decode($fields['user'] ?? '', true)['id'] ?? null;
    return is_int($id) && $id > 0 ? $id : null;
}

function betaApi(array $params): array
{
    // A fixed internal nginx endpoint exposes just the same public API as moodon.top.
    $curl = curl_init('http://localhost/server/api.php');
    $body = http_build_query($params);
    if (isset($_FILES['avatar_image']) && is_uploaded_file($_FILES['avatar_image']['tmp_name'])) {
        $body = $params;
        $body['avatar_image'] = new CURLFile($_FILES['avatar_image']['tmp_name'], 'application/octet-stream', 'avatar.png');
    }
    curl_setopt_array($curl, [
        CURLOPT_UNIX_SOCKET_PATH => '/run/moodon-beta/api.sock',
        CURLOPT_PROXY => '', CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 24,
        CURLOPT_HTTPHEADER => ['Host: moodon.top', 'Expect:'],
        CURLOPT_USERAGENT => substr($_SERVER['HTTP_USER_AGENT'] ?? 'Mood On Beta',0,240)
    ]);
    $raw = curl_exec($curl);
    if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200 || !is_string($raw)) {
        throw new RuntimeException('API unavailable');
    }
    return json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
}

function betaSeal(array $state, string $key): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return bin2hex($nonce . sodium_crypto_secretbox(json_encode($state), $nonce, $key));
}

function betaOpen(string $cookie, string $key): ?array
{
    if (!ctype_xdigit($cookie) || strlen($cookie) < 82 || strlen($cookie)%2 || strlen($cookie)>2048) return null;
    $bytes = hex2bin($cookie);
    $plain = sodium_crypto_secretbox_open(substr($bytes,24), substr($bytes,0,24), $key);
    if (!$plain) return null;
    $state = json_decode($plain, true);
    return ($state['expires'] ?? 0) > time() ? $state : null;
}

function betaCookie(string $name, string $value, int $expires): void
{
    setcookie('__Host-moodon_' . $name, $value, [
        'expires'=>$expires,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax'
    ]);
}

function betaReply(array $result): never
{
    header('Content-Type: application/json');
    echo json_encode($result);
    exit;
}

function betaLaunch(string $key, string $gateKey, ?array $session): never
{
    $raw = $_POST['initData'] ?? '';
    $id = is_string($raw) ? betaIdentity($raw, time()) : null;
    if (!$id) betaReply(['status'=>'auth_error']);
    if (!$session || $session['tg'] !== $id ||
        (betaApi(['action'=>'get_me','token'=>$session['token']])['status'] ?? '') !== 'ok') {
        $login = betaApi(['action'=>'login_tma','initData'=>$raw,'platform'=>'tma']);
        if (($login['status'] ?? '') !== 'ok' || (int)($login['user']['telegram_id'] ?? 0) !== $id ||
            empty($login['token'])) betaReply(['status'=>'auth_error']);
        $session = ['tg'=>$id,'uid'=>(int)$login['user']['id'],'token'=>$login['token'],
            'client'=>bin2hex(random_bytes(32))];
    }
    $expires = $session['expires'] = time()+28800;
    $sig = rtrim(strtr(base64_encode(md5("$expires beta:$gateKey", true)), '+/', '-_'), '=');
    betaCookie('dev', "b.$sig.$expires", $expires);
    betaCookie('beta', betaSeal($session, $key), $expires);
    betaReply(['status'=>'ok','client'=>$session['client']]);
}

function betaForward(?array $session, string $key): never
{
    $action = $_POST['action'] ?? '';
    if (!$session || !is_string($action)) betaReply(['status'=>'auth_error']);
    $token = $_POST['token'] ?? '';
    if ($action === 'login_tma') {
        if (!is_string($_POST['initData'] ?? null) ||
            betaIdentity($_POST['initData'], time()) !== $session['tg']) betaReply(['status'=>'auth_error']);
        $me = betaApi(['action'=>'get_me','token'=>$session['token']]);
        if (($me['status'] ?? '') !== 'ok') betaReply(['status'=>'auth_error']);
        unset($me['user']['auth_token']);
        betaReply(['status'=>'ok','token'=>$session['client'],'user'=>$me['user']]);
    }
    if (!is_string($token) || !hash_equals($session['client'], $token)) betaReply(['status'=>'auth_error']);
    if (!preg_match('/^[a-z_0-9]+$/D', $action) ||
        preg_match('/^(dev_|admin_|login_|setup_|db_|reset_|seed_|.*auth_session|.*qr_login|log_client_error)/', $action)) {
        betaReply(['status'=>'error','message'=>'Недоступно в бете']);
    }
    $params = $_POST;
    foreach ($params as $name => $_) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', (string)$name)) betaReply(['status'=>'error']);
    }
    $params['token'] = $session['token'];
    $result = betaApi($params);
    unset($result['token'], $result['user']['auth_token']);
    $ws = moodRealtimeKey();
    $user = $session['uid'];
    if ($ws && $action === 'get_state' && ($result['status'] ?? '') === 'in_room') {
        // Disjoint from the small integer IDs in the isolated QA database.
        $room = 1000000000000 + (int)$result['room']['id'];
        $result['ws_ticket'] = moodSign('sub', $room, $user, $ws);
        $result['mixed_clients'] = true;
        $seen = betaOpen($_COOKIE['__Host-moodon_room'] ?? '', $key);
        if (($seen['room'] ?? 0) !== $room || ($seen['uid'] ?? 0) !== $user) {
            betaCookie('room', betaSeal(['room'=>$room,'uid'=>$user,'expires'=>$session['expires']], $key), $session['expires']);
        }
    } elseif ($ws && in_array($action, ['create_room','join_room','quick_play','leave_room','kick_player','add_bot',
        'remove_bot','toggle_room_ready','start_game','stop_game','finish_game_session','game_action','send_reaction',
        'make_room_public','update_room_settings','open_scheduled_game'], true) && ($result['status'] ?? 'ok') === 'ok') {
        $seen = betaOpen($_COOKIE['__Host-moodon_room'] ?? '', $key);
        $rooms = ($seen['uid'] ?? 0) === $user && isset($seen['room']) ? [$seen['room']] : [];
        try {
            if (in_array($action, ['join_room','create_room','quick_play','open_scheduled_game'],true)) {
                $state = betaApi(['action'=>'get_state','token'=>$session['token']]);
                if (isset($state['room']['id'])) $rooms[] = 1000000000000 + (int)$state['room']['id'];
            }
            moodNotifyRooms($rooms, $user, $ws);
        } catch (Throwable $ignored) {
            error_log('Beta notification unavailable');
        }
    }
    betaReply($result);
}
