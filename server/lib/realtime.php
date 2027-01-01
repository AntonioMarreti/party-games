<?php
// Short-lived room capability. Never forward a login token or game state.
function moodRealtimeKey(): string
{
    $key = (string)getenv('MOODON_WS_KEY');
    return ($_SERVER['HTTP_HOST'] ?? '') === (getenv('MOODON_WS_HOST') ?: 'dev.moodon.top') && strlen($key) >= 32 ? $key : '';
}

function moodSign(string $kind, int $room, int $user, string $key): string
{
    $body = "$kind:$room:$user:" . (time() + ($kind === 'sub' ? 45 : 5));
    return $body . ':' . hash_hmac('sha256', $body, $key);
}

function moodWatchMutation($pdo, $action, $user): void
{
    $key = moodRealtimeKey();
    if (!$key || !$user || !in_array($action, [
        'create_room','join_room','quick_play','leave_room','kick_player','add_bot','remove_bot',
        'toggle_room_ready','start_game','stop_game','finish_game_session','game_action','send_reaction',
        'make_room_public','update_room_settings','open_scheduled_game',
        'set_room_voice_mode','send_voice_clip'
    ], true)) return;

    try {
        $uid = (int)$user['id'];
        $before = getRoom($uid)['id'] ?? 0;
        // Some handlers exit immediately after writing JSON.
        ob_start();
        register_shutdown_function(static function () use ($pdo, $uid, $before, $key) {
            try {
                $result = json_decode((string)ob_get_contents(), true);
                if (!is_array($result) || ($result['status'] ?? 'ok') !== 'ok'
                    || isset($result['error']) || $pdo->inTransaction()) return;
                $after = getRoom($uid)['id'] ?? 0;
                moodNotifyRooms([$before, $after], $uid, $key);
            } catch (Throwable $ignored) {
                error_log('MoodOn WS dispatch ' . get_class($ignored) . ' line ' . $ignored->getLine());
            }
        });
    } catch (Throwable $ignored) {
        error_log('MoodOn WS setup ' . get_class($ignored));
    }
}

function moodNotifyRoom(int $roomId, int $uid = 0): void
{
    if ($roomId <= 0) {
        return;
    }
    $key = moodRealtimeKey();
    if ($key === '') {
        return;
    }
    try {
        moodNotifyRooms([$roomId], $uid, $key);
    } catch (Throwable $ignored) {
        error_log('MoodOn WS room notification failed');
    }
}

function moodNotifyRooms(array $rooms, int $uid, string $key): void
{
    $sockPath = getenv('MOODON_WS_SOCK') ?: '/run/moodon-dev-ws.sock';
    $socket = @stream_socket_client('unix://' . $sockPath, $errno, $errstr, 0.05);
    if (!$socket) {
        error_log('MoodOn WS socket unavailable');
        return;
    }
    stream_set_timeout($socket, 0, 50000);
    foreach (array_unique($rooms) as $room) {
        if ($room && !@fwrite($socket, moodSign('wake', (int)$room, $uid, $key) . "\n")) {
            error_log('MoodOn WS notification failed');
        }
    }
    fclose($socket);
}
