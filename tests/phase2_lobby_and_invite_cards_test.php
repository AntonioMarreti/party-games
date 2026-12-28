<?php
declare(strict_types=1);

// Phase 2 unit test:
// 1. action_toggle_room_ready (guest toggle, host always ready, fallback without column, reset on game_type change)
// 2. room_invite_cards (render, fallback to sendMessage, hash skip, live edit on join/password rotation/game start)

define('BOT_TOKEN', 'phase2_unit_test_bot_token_123456789');
define('IP_SALT', 'phase2_unit_test_ip_salt');
define('PUBLIC_BOT_USERNAME', 'moodonapp');

if (!class_exists('TelegramLogger')) {
    class TelegramLogger
    {
        public static function logEvent($channel, $message, $payload = []): void {}
        public static function logError($channel, $error = [], $context = []): void {}
        public static function log($message, $context = []): void {}
        public static function sendAnalytics($event, $details = ''): void {}
    }
}

if (!function_exists('sendError')) {
    function sendError($message): void
    {
        throw new RuntimeException((string) $message);
    }
}

require_once __DIR__ . '/../server/lib/shared_helpers.php';
require_once __DIR__ . '/../server/lib/room_lifecycle.php';
require_once __DIR__ . '/../server/lib/room_invite_cards.php';
require_once __DIR__ . '/../server/actions/room.php';

function assertP2(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
}

class Phase2MockStmt
{
    private Phase2MockPdo $pdo;
    private string $sql;
    private array $rows = [];

    public function __construct(Phase2MockPdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = trim(preg_replace('/\s+/', ' ', $sql));
    }

    public function execute(array $params = []): bool
    {
        $this->rows = $this->pdo->run($this->sql, $params);
        return true;
    }

    public function fetch()
    {
        return $this->rows[0] ?? false;
    }

    public function fetchAll(): array
    {
        return $this->rows;
    }

    public function fetchColumn(int $col = 0)
    {
        $row = $this->rows[0] ?? null;
        if (!is_array($row)) {
            return $row;
        }
        $vals = array_values($row);
        return $vals[$col] ?? false;
    }
}

class Phase2MockPdo
{
    public bool $hasIsReadyCol = true;
    public bool $inTx = false;
    public array $users = [];
    public array $rooms = [];
    public array $roomPlayers = [];
    public array $publicRooms = [];
    public array $inviteMessages = [];
    private int $nextMsgRowId = 1;

    public function beginTransaction(): void { $this->inTx = true; }
    public function commit(): void { $this->inTx = false; }
    public function rollBack(): void { $this->inTx = false; }
    public function inTransaction(): bool { return $this->inTx; }

    public function prepare(string $sql): Phase2MockStmt
    {
        return new Phase2MockStmt($this, $sql);
    }

    public function query(string $sql): Phase2MockStmt
    {
        $stmt = new Phase2MockStmt($this, $sql);
        $stmt->execute([]);
        return $stmt;
    }

    public function run(string $sql, array $params): array
    {
        if (str_contains($sql, "SHOW COLUMNS FROM room_players LIKE 'is_ready'")) {
            return $this->hasIsReadyCol ? [['Field' => 'is_ready']] : [];
        }

        if (str_contains($sql, 'FROM room_players rp JOIN rooms r ON r.id = rp.room_id WHERE rp.user_id = ?')) {
            $uid = (int) $params[0];
            $matches = array_values(array_filter($this->roomPlayers, fn($rp) => (int) $rp['user_id'] === $uid));
            if (!$matches) return [];
            $rp = end($matches);
            $r = $this->rooms[(int) $rp['room_id']] ?? null;
            if (!$r) return [];
            return [array_merge($r, ['is_host' => $rp['is_host']])];
        }

        if (str_contains($sql, 'SELECT is_ready FROM room_players WHERE room_id = ? AND user_id = ?')) {
            $rid = (int) $params[0];
            $uid = (int) $params[1];
            foreach ($this->roomPlayers as $rp) {
                if ((int) $rp['room_id'] === $rid && (int) $rp['user_id'] === $uid) {
                    return [[(int) ($rp['is_ready'] ?? 0)]];
                }
            }
            return [[0]];
        }

        if (str_starts_with($sql, 'UPDATE room_players SET is_ready = ? WHERE room_id = ? AND user_id = ?')) {
            $val = (int) $params[0];
            $rid = (int) $params[1];
            $uid = (int) $params[2];
            foreach ($this->roomPlayers as &$rp) {
                if ((int) $rp['room_id'] === $rid && (int) $rp['user_id'] === $uid) {
                    $rp['is_ready'] = $val;
                }
            }
            unset($rp);
            return [];
        }

        if (str_starts_with($sql, 'UPDATE room_players SET is_ready = 0 WHERE room_id = ? AND is_host = 0 AND is_bot = 0')) {
            $rid = (int) $params[0];
            foreach ($this->roomPlayers as &$rp) {
                if ((int) $rp['room_id'] === $rid && (int) $rp['is_host'] === 0 && (int) ($rp['is_bot'] ?? 0) === 0) {
                    $rp['is_ready'] = 0;
                }
            }
            unset($rp);
            return [];
        }

        if (str_starts_with($sql, 'UPDATE rooms SET game_type = ? WHERE id = ?')) {
            $this->rooms[(int) $params[1]]['game_type'] = $params[0];
            return [];
        }

        if (str_starts_with($sql, 'UPDATE rooms SET password = ? WHERE id = ?')) {
            $this->rooms[(int) $params[1]]['password'] = $params[0];
            return [];
        }

        if (str_contains($sql, 'SELECT id, room_code, password, game_type, status, host_user_id FROM rooms WHERE id = ?')) {
            $r = $this->rooms[(int) $params[0]] ?? null;
            return $r ? [$r] : [];
        }

        if (str_contains($sql, 'SELECT title FROM public_rooms WHERE room_id = ?')) {
            $pr = $this->publicRooms[(int) $params[0]] ?? null;
            return $pr ? [[$pr['title']]] : [];
        }

        if (str_contains($sql, 'SELECT title, description, visibility FROM public_rooms WHERE room_id = ?')) {
            $pr = $this->publicRooms[(int) $params[0]] ?? null;
            return $pr ? [$pr] : [];
        }

        if (str_contains($sql, 'FROM room_players rp JOIN users u ON u.id = rp.user_id WHERE rp.room_id = ?')) {
            $rid = (int) $params[0];
            $out = [];
            foreach ($this->roomPlayers as $rp) {
                if ((int) $rp['room_id'] !== $rid) continue;
                $u = $this->users[(int) $rp['user_id']] ?? ['id' => $rp['user_id'], 'first_name' => 'Player', 'custom_name' => ''];
                $out[] = array_merge($u, $rp);
            }
            return $out;
        }

        if (str_contains($sql, 'SELECT COUNT(*) FROM room_invite_messages WHERE room_id = ?')) {
            $rid = (int) $params[0];
            $c = count(array_filter($this->inviteMessages, fn($m) => (int) $m['room_id'] === $rid));
            return [[$c]];
        }

        if (str_starts_with($sql, 'INSERT INTO room_invite_messages')) {
            [$rid, $chatId, $msgId, $isRich, $hash] = $params;
            foreach ($this->inviteMessages as &$m) {
                if ((int) $m['room_id'] === (int) $rid && (string) $m['chat_id'] === (string) $chatId && (int) $m['message_id'] === (int) $msgId) {
                    $m['is_rich'] = (int) $isRich;
                    $m['last_rendered_hash'] = (string) $hash;
                    return [];
                }
            }
            unset($m);
            $this->inviteMessages[] = [
                'id' => $this->nextMsgRowId++,
                'room_id' => (int) $rid,
                'chat_id' => (string) $chatId,
                'message_id' => (int) $msgId,
                'is_rich' => (int) $isRich,
                'last_rendered_hash' => (string) $hash,
            ];
            return [];
        }

        if (str_contains($sql, 'FROM room_invite_messages WHERE room_id = ?')) {
            $rid = (int) $params[0];
            return array_values(array_filter($this->inviteMessages, fn($m) => (int) $m['room_id'] === $rid));
        }

        if (str_starts_with($sql, 'UPDATE room_invite_messages SET last_rendered_hash = ? WHERE id = ?')) {
            [$hash, $id] = $params;
            foreach ($this->inviteMessages as &$m) {
                if ((int) $m['id'] === (int) $id) {
                    $m['last_rendered_hash'] = (string) $hash;
                }
            }
            unset($m);
            return [];
        }

        return [];
    }
}

// === Setup ===
$pdo = new Phase2MockPdo();
$pdo->users = [
    1 => ['id' => 1, 'first_name' => 'Антон', 'custom_name' => 'Антон'],
    2 => ['id' => 2, 'first_name' => 'Мария', 'custom_name' => 'Маша'],
    3 => ['id' => 3, 'first_name' => 'Иван', 'custom_name' => ''],
];
$pdo->rooms = [
    10 => [
        'id' => 10,
        'room_code' => 'ABC123',
        'password' => null,
        'game_type' => 'bunker',
        'status' => 'waiting',
        'host_user_id' => 1,
    ],
];
$pdo->roomPlayers = [
    ['id' => 1, 'room_id' => 10, 'user_id' => 1, 'is_host' => 1, 'is_bot' => 0, 'is_ready' => 1],
    ['id' => 2, 'room_id' => 10, 'user_id' => 2, 'is_host' => 0, 'is_bot' => 0, 'is_ready' => 0],
];
$pdo->publicRooms = [
    10 => ['title' => 'Вечерний стол', 'description' => '', 'visibility' => 'private'],
];

// 1. Guest toggles ready 0 -> 1 -> 0
ob_start();
action_toggle_room_ready($pdo, ['id' => 2], []);
$res1 = json_decode((string) ob_get_clean(), true);
assertP2(($res1['status'] ?? '') === 'ok' && ($res1['is_ready'] ?? 0) === 1, 'Guest should toggle to ready=1');
assertP2($pdo->roomPlayers[1]['is_ready'] === 1, 'DB row should reflect ready=1');

ob_start();
action_toggle_room_ready($pdo, ['id' => 2], []);
$res2 = json_decode((string) ob_get_clean(), true);
assertP2(($res2['is_ready'] ?? -1) === 0, 'Guest second toggle should revert to ready=0');

// Explicit set to 1, then host changes game_type -> guest ready resets to 0
ob_start();
action_toggle_room_ready($pdo, ['id' => 2], ['is_ready' => '1']);
ob_end_clean();
assertP2($pdo->roomPlayers[1]['is_ready'] === 1, 'Guest explicitly ready=1');

ob_start();
action_update_room_settings($pdo, ['id' => 1], ['game_type' => 'durak']);
$updRes = json_decode((string) ob_get_clean(), true);
assertP2(($updRes['game_type'] ?? '') === 'durak', 'Game type updated to durak');
assertP2($pdo->roomPlayers[1]['is_ready'] === 0, 'Guest ready must reset to 0 on game_type change');

// Host is always ready
ob_start();
action_toggle_room_ready($pdo, ['id' => 1], ['is_ready' => '0']);
$hostRes = json_decode((string) ob_get_clean(), true);
assertP2(($hostRes['is_ready'] ?? 0) === 1, 'Host must always remain ready=1');

// Graceful fallback without is_ready column
$pdoNoCol = new Phase2MockPdo();
$pdoNoCol->hasIsReadyCol = false;
$pdoNoCol->users = $pdo->users;
$pdoNoCol->rooms = $pdo->rooms;
$pdoNoCol->roomPlayers = $pdo->roomPlayers;
ob_start();
action_toggle_room_ready($pdoNoCol, ['id' => 2], ['is_ready' => '1']);
$fbRes = json_decode((string) ob_get_clean(), true);
assertP2(($fbRes['status'] ?? '') === 'ok' && !empty($fbRes['fallback']), 'Fallback without is_ready column must succeed');

// 2. Live Telegram Invite Cards
$pdo->rooms[10]['game_type'] = 'bunker';
$calls = [];
$mockTransport = static function (string $method, array $params) use (&$calls) {
    $calls[] = ['method' => $method, 'params' => $params];
    if ($method === 'sendRichMessage' && (string) $params['chat_id'] === '2002') {
        return json_encode(['ok' => false, 'description' => 'Rich unsupported']);
    }
    return json_encode(['ok' => true, 'result' => ['message_id' => 700 + count($calls)]]);
};

// Rich send to chat 1001
$send1 = sendLiveRoomInviteCard($pdo, 10, '1001', 'Антон', $mockTransport);
assertP2($send1['ok'] === true && $send1['is_rich'] === true, 'Rich invite card sent');
assertP2(str_contains($send1['card']['rich_html'], 'Бункер · Вечерний стол'), 'Title contains game + custom title');
assertP2(str_contains($send1['card']['rich_html'], '2/16 за столом · ждём ещё 2'), 'Seats counter matches Bunker min=4 max=16');
assertP2(str_contains($send1['card']['room_url'], 'startapp=inv_ABC123_'), 'URL uses inv_ token');

// Fallback sendMessage to chat 2002
$send2 = sendLiveRoomInviteCard($pdo, 10, '2002', 'Антон', $mockTransport);
assertP2($send2['ok'] === true && $send2['is_rich'] === false && $send2['method'] === 'sendMessage', 'Fallback to sendMessage works');
assertP2(count($pdo->inviteMessages) === 2, 'Both invite messages recorded');

// Sync with unchanged state -> both skipped (after syncing initial hash without inviterLine)
$calls = [];
$syncInitial = syncRoomInviteCards($pdo, 10, $mockTransport);
$calls = [];
$syncNoop = syncRoomInviteCards($pdo, 10, $mockTransport);
assertP2($syncNoop['updated'] === 0 && $syncNoop['skipped'] === 2 && count($calls) === 0, 'Unchanged hash must skip edits');

// Player 3 joins -> both cards updated via editRichMessage / editMessageText
$pdo->roomPlayers[] = ['id' => 3, 'room_id' => 10, 'user_id' => 3, 'is_host' => 0, 'is_bot' => 0, 'is_ready' => 0];
$calls = [];
$syncJoin = syncRoomInviteCards($pdo, 10, $mockTransport);
assertP2($syncJoin['updated'] === 2 && count($calls) === 2, 'Both cards updated when player joins');
assertP2($calls[0]['method'] === 'editRichMessage' && str_contains($calls[0]['params']['rich_message']['html'], '3/16 за столом · ждём ещё 1'), 'Rich card edited with 3/16');
assertP2($calls[1]['method'] === 'editMessageText' && str_contains($calls[1]['params']['text'], 'Иван'), 'Fallback card edited with new player name');

// Password changes -> inv_ token rotates -> cards updated with new token
$oldToken = buildRoomInviteToken($pdo->rooms[10]);
$pdo->rooms[10]['password'] = password_hash('secret42', PASSWORD_DEFAULT);
$newToken = buildRoomInviteToken($pdo->rooms[10]);
assertP2($oldToken !== $newToken, 'Password change rotates invite token');
$calls = [];
$syncPass = syncRoomInviteCards($pdo, 10, $mockTransport);
assertP2($syncPass['updated'] === 2, 'Cards updated on password rotation');
assertP2(str_contains($calls[0]['params']['rich_message']['html'], $newToken), 'Rich card contains rotated invite token');

// Game starts -> status='playing' -> card changes to "Игра уже началась · за столом 3 игрока"
$pdo->rooms[10]['status'] = 'playing';
$calls = [];
$syncStart = syncRoomInviteCards($pdo, 10, $mockTransport);
assertP2($syncStart['updated'] === 2, 'Cards updated on game start');
assertP2(str_contains($calls[0]['params']['rich_message']['html'], 'Игра уже началась · за столом 3 игрока'), 'Playing card shows started text');
assertP2(empty($calls[1]['params']['reply_markup']['inline_keyboard']), 'Playing fallback card removes join button');

echo "PASS phase2_lobby_and_invite_cards_test: all assertions succeeded\n";
