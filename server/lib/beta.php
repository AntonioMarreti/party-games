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

function betaApiRaw(array $params): array
{
    // A fixed internal nginx endpoint exposes just the same public API as moodon.top.
    $curl = curl_init('http://localhost/server/api.php');
    $body = http_build_query($params);
    $hasMultipart = false;
    $multipart = $params;
    if (isset($_FILES['avatar_image']) && is_uploaded_file($_FILES['avatar_image']['tmp_name'])) {
        $multipart['avatar_image'] = new CURLFile($_FILES['avatar_image']['tmp_name'], 'application/octet-stream', 'avatar.png');
        $hasMultipart = true;
    }
    foreach (['clip', 'audio'] as $audioField) {
        if (isset($_FILES[$audioField]) && is_uploaded_file($_FILES[$audioField]['tmp_name'])) {
            $mime = (string) ($_FILES[$audioField]['type'] ?: 'application/octet-stream');
            $name = basename((string) ($_FILES[$audioField]['name'] ?: ($audioField . '.webm')));
            $multipart[$audioField] = new CURLFile($_FILES[$audioField]['tmp_name'], $mime, $name);
            $hasMultipart = true;
        }
    }
    if ($hasMultipart) {
        $body = $multipart;
    }
    curl_setopt_array($curl, [
        CURLOPT_UNIX_SOCKET_PATH => '/run/moodon-beta/api.sock',
        CURLOPT_PROXY => '', CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 24,
        CURLOPT_HTTPHEADER => ['Host: moodon.top', 'Expect:'],
        CURLOPT_USERAGENT => substr($_SERVER['HTTP_USER_AGENT'] ?? 'Mood On Beta', 0, 240)
    ]);
    $raw = curl_exec($curl);
    $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $contentType = (string) (curl_getinfo($curl, CURLINFO_CONTENT_TYPE) ?: '');
    if (!is_string($raw)) {
        throw new RuntimeException('API unavailable');
    }
    return [
        'code' => $code,
        'content_type' => $contentType,
        'body' => $raw,
    ];
}

function betaApi(array $params): array
{
    $resp = betaApiRaw($params);
    if ($resp['code'] !== 200) {
        throw new RuntimeException('API unavailable');
    }
    return json_decode($resp['body'], true, 64, JSON_THROW_ON_ERROR);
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

function betaHandleLegacyUnknownAction(string $action, array $params, array $session, callable $apiCall): ?array
{
    $token = (string) ($session['token'] ?? '');
    if ($token === '') {
        return null;
    }

    static $gameNames = [
        'bunker' => 'Бункер',
        'brainbattle' => 'Мозговая Битва',
        'partybattle' => 'Party Battle',
        'tictactoe_ultimate' => 'Крестики-нолики Ultimate',
        'blokus' => 'Blokus',
        'wordclash' => 'Битва Слов',
        'wordclash_party' => 'Загадай слово',
        'durak' => 'Дурак',
        'tictactoe' => 'Крестики-Нолики',
        'spyfall' => 'Шпион',
        'minesweeper_br' => 'Сапёр Battle Royale',
        'backgammon_game' => 'Длинные Нарды',
    ];

    if ($action === 'quick_play') {
        $rawGame = strtolower(preg_replace('/[^a-z0-9_]/i', '', trim((string) ($params['game_type'] ?? ''))));
        $filterGame = ($rawGame !== '' && $rawGame !== 'all' && $rawGame !== 'lobby' && isset($gameNames[$rawGame]))
            ? $rawGame
            : null;

        $pub = $apiCall(['action' => 'get_public_rooms', 'token' => $token]);
        $rooms = (is_array($pub) && ($pub['status'] ?? '') === 'ok' && is_array($pub['rooms'] ?? null))
            ? $pub['rooms']
            : [];

        foreach ($rooms as $room) {
            if (!is_array($room) || !empty($room['has_password'])) {
                continue;
            }
            $roomCode = trim((string) ($room['room_code'] ?? ''));
            if ($roomCode === '') {
                continue;
            }
            $roomGame = (string) ($room['game_type'] ?? 'lobby');
            if ($filterGame !== null && $roomGame !== $filterGame) {
                continue;
            }
            $joined = $apiCall([
                'action' => 'join_room',
                'token' => $token,
                'room_code' => $roomCode,
            ]);
            if (is_array($joined) && ($joined['status'] ?? '') === 'ok') {
                return [
                    'status' => 'ok',
                    'mode' => 'joined',
                    'room_code' => (string) ($joined['room_code'] ?? $roomCode),
                    'room_id' => (int) ($room['room_id'] ?? 0),
                    'game_type' => $roomGame,
                    'invite_token' => '',
                ];
            }
        }

        $createGame = $filterGame ?? 'bunker';
        $created = $apiCall(['action' => 'create_room', 'token' => $token]);
        if (!is_array($created) || ($created['status'] ?? '') !== 'ok' || empty($created['room_code'])) {
            return is_array($created) ? $created : ['status' => 'error', 'message' => 'Не удалось подобрать стол'];
        }
        $publicTitle = 'Открытый стол · ' . ($gameNames[$createGame] ?? 'Игра');
        $apiCall([
            'action' => 'make_room_public',
            'token' => $token,
            'title' => $publicTitle,
            'description' => '',
            'visibility' => 'public',
        ]);
        return [
            'status' => 'ok',
            'mode' => 'created_public',
            'room_code' => (string) $created['room_code'],
            'room_id' => (int) ($created['room_id'] ?? 0),
            'game_type' => $createGame,
            'invite_token' => '',
        ];
    }

    if ($action === 'update_room_settings') {
        $state = $apiCall(['action' => 'get_state', 'token' => $token]);
        if (!is_array($state) || ($state['status'] ?? '') !== 'in_room' || !is_array($state['room'] ?? null)) {
            return ['status' => 'error', 'message' => 'Вы не находитесь в комнате'];
        }
        $room = $state['room'];
        if (empty($state['is_host']) && empty($room['is_host'])) {
            return ['status' => 'error', 'message' => 'Только хост может менять настройки комнаты'];
        }
        if (($room['status'] ?? 'waiting') !== 'waiting') {
            return ['status' => 'error', 'message' => 'Настройки комнаты доступны только до старта игры'];
        }

        $currentHasPass = !empty($room['has_password']) || !empty($room['password']);
        $currentIsPublic = !empty($room['is_public']);
        $currentTitle = trim((string) ($room['custom_title'] ?? ''));
        $currentGameType = (string) ($room['game_type'] ?? 'lobby');

        $hasTitle = array_key_exists('title', $params);
        $title = $hasTitle ? trim((string) $params['title']) : $currentTitle;
        if (mb_strlen($title, 'UTF-8') > 60) {
            $title = mb_substr($title, 0, 60, 'UTF-8');
        }

        $hasPublic = array_key_exists('is_public', $params);
        $wantPublic = $hasPublic
            ? in_array(strtolower(trim((string) $params['is_public'])), ['1', 'true', 'yes', 'on'], true)
            : $currentIsPublic;

        $wantNewPass = array_key_exists('password', $params) && trim((string) $params['password']) !== '';
        $wantRemovePass = array_key_exists('remove_password', $params)
            && in_array(strtolower(trim((string) $params['remove_password'])), ['1', 'true', 'yes', 'on'], true)
            && $currentHasPass;

        $reqGame = array_key_exists('game_type', $params)
            ? strtolower(preg_replace('/[^a-z0-9_]/i', '', trim((string) $params['game_type'])))
            : '';
        $onlyGameSwitch = $reqGame !== '' && !$hasTitle && !$hasPublic && !$wantNewPass && !$wantRemovePass;
        if ($onlyGameSwitch) {
            return [
                'status' => 'ok',
                'room_id' => (int) ($room['id'] ?? 0),
                'room_code' => (string) ($room['room_code'] ?? ''),
                'has_password' => $currentHasPass,
                'is_public' => $currentIsPublic,
                'custom_title' => $currentTitle,
                'game_type' => isset($gameNames[$reqGame]) ? $reqGame : $currentGameType,
                'invite_token' => '',
                'beta_compat' => true,
            ];
        }

        if ($wantNewPass || $wantRemovePass) {
            return [
                'status' => 'error',
                'message' => 'Смена пароля внутри комнаты заработает после обновления основного сервера (moodon.top). Сейчас Telegram-бета использует API основного сервера; полная проверка доступна в QA-режиме (/__access).',
            ];
        }

        if ($wantPublic) {
            $pubRes = $apiCall([
                'action' => 'make_room_public',
                'token' => $token,
                'title' => $title !== '' ? $title : 'Открытая комната',
                'description' => '',
                'visibility' => 'public',
            ]);
            if (!is_array($pubRes) || ($pubRes['status'] ?? '') !== 'ok') {
                return is_array($pubRes) ? $pubRes : ['status' => 'error', 'message' => 'Не удалось сделать комнату публичной'];
            }
            return [
                'status' => 'ok',
                'room_id' => (int) ($room['id'] ?? 0),
                'room_code' => (string) ($room['room_code'] ?? ''),
                'has_password' => $currentHasPass,
                'is_public' => true,
                'custom_title' => $title,
                'game_type' => $currentGameType,
                'invite_token' => '',
            ];
        }

        if ($currentIsPublic && !$wantPublic) {
            return [
                'status' => 'error',
                'message' => 'Скрытие уже открытой комнаты заработает после обновления основного сервера (moodon.top).',
            ];
        }

        if ($title !== '' && $title !== $currentTitle) {
            $pubRes = $apiCall([
                'action' => 'make_room_public',
                'token' => $token,
                'title' => $title,
                'description' => '',
                'visibility' => 'friends_only',
            ]);
            if (!is_array($pubRes) || ($pubRes['status'] ?? '') !== 'ok') {
                return is_array($pubRes) ? $pubRes : ['status' => 'error', 'message' => 'Не удалось сохранить название комнаты'];
            }
        }

        return [
            'status' => 'ok',
            'room_id' => (int) ($room['id'] ?? 0),
            'room_code' => (string) ($room['room_code'] ?? ''),
            'has_password' => $currentHasPass,
            'is_public' => false,
            'custom_title' => $title,
            'game_type' => $currentGameType,
            'invite_token' => '',
        ];
    }

    if ($action === 'toggle_room_ready') {
        return [
            'status' => 'error',
            'message' => 'Статус готовности заработает после обновления основного сервера (moodon.top).',
        ];
    }

    if ($action === 'send_room_invite_card_to_me') {
        return [
            'status' => 'error',
            'message' => 'Живая карточка приглашения заработает после обновления основного сервера (moodon.top).',
        ];
    }

    if (in_array($action, ['set_room_voice_mode', 'send_voice_clip', 'get_voice_clip', 'get_live_voice_token'], true)) {
        return [
            'status' => 'error',
            'message' => 'Голосовой режим заработает после обновления основного сервера (moodon.top).',
        ];
    }

    return null;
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
    if ($action === 'get_voice_clip') {
        $rawResp = betaApiRaw($params);
        $ct = strtolower(trim(explode(';', $rawResp['content_type'], 2)[0]));
        if ($rawResp['code'] === 200 && in_array($ct, ['audio/wav', 'audio/webm', 'audio/ogg', 'audio/mp4', 'audio/aac'], true)) {
            header('Content-Type: ' . $ct);
            header('Content-Length: ' . strlen($rawResp['body']));
            header('Cache-Control: private, max-age=60, no-transform');
            header('X-Content-Type-Options: nosniff');
            echo $rawResp['body'];
            exit;
        }
        $decoded = json_decode($rawResp['body'], true);
        if (is_array($decoded)) {
            if ($rawResp['code'] >= 400 && $rawResp['code'] < 600) {
                http_response_code($rawResp['code']);
            }
            betaReply($decoded);
        }
        http_response_code($rawResp['code'] >= 400 ? $rawResp['code'] : 502);
        betaReply(['status' => 'error', 'message' => 'Аудиоклип недоступен']);
    }
    $result = betaApi($params);
    if (($result['status'] ?? '') === 'error' && ($result['message'] ?? '') === 'Unknown action') {
        $compat = betaHandleLegacyUnknownAction($action, $params, $session, 'betaApi');
        if ($compat !== null) {
            $result = $compat;
        }
    }
    if ($action !== 'get_live_voice_token') {
        unset($result['token']);
    }
    unset($result['user']['auth_token']);
    $ws = moodRealtimeKey();
    $user = $session['uid'];
    if ($ws && $action === 'get_state' && ($result['status'] ?? '') === 'in_room') {
        // Disjoint from the small integer IDs in the isolated QA database.
        $room = 1000000000000 + (int)$result['room']['id'];
        $result['ws_ticket'] = moodSign('sub', $room, $user, $ws);
        $result['mixed_clients'] = true;
        if (!empty($result['bot_acted'])) {
            try {
                moodNotifyRooms([$room], $user, $ws);
            } catch (Throwable $ignored) {
                error_log('Beta bot notification unavailable');
            }
            unset($result['bot_acted']);
        }
        $seen = betaOpen($_COOKIE['__Host-moodon_room'] ?? '', $key);
        if (($seen['room'] ?? 0) !== $room || ($seen['uid'] ?? 0) !== $user) {
            betaCookie('room', betaSeal(['room'=>$room,'uid'=>$user,'expires'=>$session['expires']], $key), $session['expires']);
        }
    } elseif ($ws && in_array($action, ['create_room','join_room','quick_play','leave_room','kick_player','add_bot',
        'remove_bot','toggle_room_ready','start_game','stop_game','finish_game_session','game_action','send_reaction',
        'make_room_public','update_room_settings','open_scheduled_game',
        'set_room_voice_mode','send_voice_clip'], true) && ($result['status'] ?? 'ok') === 'ok') {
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
