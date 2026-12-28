<?php

require_once __DIR__ . '/room_lifecycle.php';
require_once __DIR__ . '/shared_helpers.php';
require_once __DIR__ . '/telegram_api_endpoint.php';

function getRoomInviteGameMeta(string $gameType): array
{
    static $map = [
        'bunker'             => ['name' => 'Бункер', 'min' => 4, 'max' => 16],
        'brainbattle'        => ['name' => 'Мозговая Битва', 'min' => 1, 'max' => 8],
        'partybattle'        => ['name' => 'Party Battle', 'min' => 3, 'max' => 16],
        'tictactoe_ultimate' => ['name' => 'Крестики-нолики Ultimate', 'min' => 2, 'max' => 2],
        'blokus'             => ['name' => 'Blokus', 'min' => 2, 'max' => 4],
        'wordclash'          => ['name' => 'Word Clash', 'min' => 1, 'max' => 8],
        'wordclash_party'    => ['name' => 'Word Clash Party', 'min' => 2, 'max' => 8],
        'tictactoe'          => ['name' => 'Крестики-нолики', 'min' => 2, 'max' => 2],
        'spyfall'            => ['name' => 'Шпион', 'min' => 3, 'max' => 12],
        'minesweeper_br'     => ['name' => 'Сапёр BR', 'min' => 1, 'max' => 8],
        'backgammon_game'    => ['name' => 'Нарды', 'min' => 2, 'max' => 2],
        'durak'              => ['name' => 'Дурак', 'min' => 2, 'max' => 5],
        'lobby'              => ['name' => 'Игровая комната', 'min' => 2, 'max' => 8],
    ];

    $key = strtolower(trim($gameType));
    return $map[$key] ?? ['name' => 'Игровая комната', 'min' => 2, 'max' => 8];
}

function roomInvitePlayerNoun(int $count): string
{
    $mod100 = $count % 100;
    if ($mod100 >= 11 && $mod100 <= 14) {
        return 'игроков';
    }
    $mod10 = $count % 10;
    if ($mod10 === 1) {
        return 'игрок';
    }
    if ($mod10 >= 2 && $mod10 <= 4) {
        return 'игрока';
    }
    return 'игроков';
}

function buildRoomInviteCardData($pdo, int $roomId, ?string $inviterName = null, ?array $roomOverride = null): ?array
{
    $room = $roomOverride;
    if (!$room) {
        $roomStmt = $pdo->prepare("SELECT id, room_code, password, game_type, status, host_user_id FROM rooms WHERE id = ? LIMIT 1");
        $roomStmt->execute([$roomId]);
        $room = $roomStmt->fetch();
    }
    if (!$room) {
        return null;
    }

    $customTitle = '';
    try {
        $prStmt = $pdo->prepare("SELECT title FROM public_rooms WHERE room_id = ? LIMIT 1");
        $prStmt->execute([$roomId]);
        $rawTitle = trim((string) ($prStmt->fetchColumn() ?: ''));
        if ($rawTitle !== '' && $rawTitle !== 'Открытая комната' && $rawTitle !== 'Party Game') {
            $customTitle = $rawTitle;
        }
    } catch (Throwable $e) {
        $customTitle = '';
    }

    $players = [];
    try {
        $playersStmt = $pdo->prepare("
            SELECT u.id, u.first_name, u.custom_name, rp.is_host, rp.is_bot
            FROM room_players rp
            JOIN users u ON u.id = rp.user_id
            WHERE rp.room_id = ?
            ORDER BY rp.id ASC
        ");
        $playersStmt->execute([$roomId]);
        $players = $playersStmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        $players = [];
    }

    $names = [];
    foreach ($players as $p) {
        $name = sanitize_display_name(
            $p['custom_name'] ?? '',
            '',
            $p['first_name'] ?? '',
            !empty($p['is_bot']) ? 'Бот' : 'Игрок'
        );
        $names[] = $name;
    }

    $gameType = (string) ($room['game_type'] ?? 'lobby');
    $meta = getRoomInviteGameMeta($gameType);
    $count = count($names);
    $minP = (int) $meta['min'];
    $maxP = (int) $meta['max'];
    $needed = max(0, $minP - $count);
    $isPlaying = (($room['status'] ?? 'waiting') === 'playing');

    $inviteToken = buildRoomInviteToken($room);
    $startAppParam = $inviteToken !== '' ? $inviteToken : (string) $room['room_code'];
    $publicBotUsername = (defined('PUBLIC_BOT_USERNAME') && PUBLIC_BOT_USERNAME !== '')
        ? PUBLIC_BOT_USERNAME
        : 'moodonapp';
    $roomUrl = 'https://t.me/' . $publicBotUsername . '/app?startapp=' . $startAppParam;

    $titleBase = $meta['name'];
    if ($customTitle !== '') {
        $titleBase .= ' · ' . $customTitle;
    }
    $titleHtml = htmlspecialchars($titleBase, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $urlHtml = htmlspecialchars($roomUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $shownNames = array_slice($names, 0, 6);
    $extraCount = max(0, $count - count($shownNames));
    $namesLine = !empty($shownNames)
        ? implode(', ', $shownNames) . ($extraCount > 0 ? " и ещё {$extraCount}" : '')
        : 'Пока никого';
    $namesHtml = htmlspecialchars($namesLine, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $inviterLine = '';
    if ($inviterName !== null && trim($inviterName) !== '') {
        $inviterLine = trim($inviterName);
    }

    if ($isPlaying) {
        $statusLine = "Игра уже началась · за столом {$count} " . roomInvitePlayerNoun($count);
        $statusHtml = htmlspecialchars($statusLine, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $richHtml = "<h3>🎮 {$titleHtml}</h3>"
            . "<p>{$statusHtml}</p>"
            . "<p>Игроки: {$namesHtml}</p>";

        $fallbackHtml = "<tg-emoji emoji-id=\"6023852878597200124\">🎮</tg-emoji> <b>{$titleHtml}</b>\n\n"
            . "{$statusHtml}\n"
            . "Игроки: {$namesHtml}";

        $replyMarkup = ['inline_keyboard' => []];
    } else {
        $seatsSummary = "{$count}/{$maxP} за столом";
        if ($needed > 0) {
            $seatsSummary .= $needed === 1 ? ' · ждём ещё 1' : " · ждём ещё {$needed}";
        } else {
            $seatsSummary .= ' · можно начинать';
        }
        $seatsHtml = htmlspecialchars($seatsSummary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $inviterHtml = $inviterLine !== ''
            ? htmlspecialchars($inviterLine, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            : '';

        $richHtml = "<h3>🎮 {$titleHtml}</h3>"
            . ($inviterHtml !== '' ? "<p>{$inviterHtml} зовёт за стол</p>" : '')
            . "<p>{$seatsHtml}</p>"
            . "<p>За столом: {$namesHtml}</p>"
            . '<tg-button-row align="center">'
            . '<tg-button type="url" style="primary" url="' . $urlHtml . '">Войти в комнату</tg-button>'
            . '</tg-button-row>';

        $fallbackHtml = "<tg-emoji emoji-id=\"6023852878597200124\">🎮</tg-emoji> <b>{$titleHtml}</b>\n\n"
            . ($inviterHtml !== '' ? "{$inviterHtml} зовёт за стол\n" : '')
            . "{$seatsHtml}\n"
            . "За столом: {$namesHtml}";

        $replyMarkup = ['inline_keyboard' => [[[
            'text' => 'Войти в комнату',
            'url' => $roomUrl,
        ]]]];
    }

    $renderHash = sha1($richHtml . '|' . $fallbackHtml . '|' . $roomUrl . '|' . ($isPlaying ? 'playing' : 'waiting'));

    return [
        'room_id' => $roomId,
        'room_code' => (string) $room['room_code'],
        'invite_token' => $inviteToken,
        'room_url' => $roomUrl,
        'status' => $isPlaying ? 'playing' : 'waiting',
        'players_count' => $count,
        'rich_html' => $richHtml,
        'fallback_html' => $fallbackHtml,
        'reply_markup' => $replyMarkup,
        'render_hash' => $renderHash,
    ];
}

function sendTelegramInviteRequestFast(string $method, array $params, int $timeoutMs = 1500)
{
    if (!defined('BOT_TOKEN') || empty(BOT_TOKEN) || !function_exists('curl_init')) {
        return false;
    }

    $url = telegramBotApiMethodUrl(BOT_TOKEN, $method);
    $payload = $params;
    foreach (['reply_markup', 'rich_message'] as $jsonField) {
        if (isset($payload[$jsonField]) && is_array($payload[$jsonField])) {
            $payload[$jsonField] = json_encode($payload[$jsonField], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, min(1000, $timeoutMs));
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, $timeoutMs);

    $result = @curl_exec($ch);
    curl_close($ch);

    return $result;
}

function recordRoomInviteMessage($pdo, int $roomId, $chatId, $messageId, bool $isRich, string $renderHash): void
{
    $chatIdStr = trim((string) $chatId);
    $msgIdInt = (int) $messageId;
    if ($roomId <= 0 || $chatIdStr === '' || $msgIdInt <= 0) {
        return;
    }

    try {
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM room_invite_messages WHERE room_id = ?");
        $countStmt->execute([$roomId]);
        $existingCount = (int) $countStmt->fetchColumn();
        if ($existingCount >= 20) {
            return;
        }

        $stmt = $pdo->prepare("
            INSERT INTO room_invite_messages (room_id, chat_id, message_id, is_rich, last_rendered_hash)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                is_rich = VALUES(is_rich),
                last_rendered_hash = VALUES(last_rendered_hash)
        ");
        $stmt->execute([$roomId, $chatIdStr, $msgIdInt, $isRich ? 1 : 0, $renderHash]);
    } catch (Throwable $e) {
        // Graceful fallback if migration 020 has not run yet
    }
}

function sendLiveRoomInviteCard($pdo, int $roomId, $chatId, ?string $inviterName = null, ?callable $transport = null, ?array $roomOverride = null): array
{
    if (!function_exists('ensurePhase2Schema')) {
        require_once __DIR__ . '/schema_ensure.php';
    }
    ensurePhase2Schema($pdo);

    $card = buildRoomInviteCardData($pdo, $roomId, $inviterName, $roomOverride);
    if (!$card) {
        return ['ok' => false, 'error' => 'room_not_found'];
    }

    $sender = $transport ?? static function (string $method, array $params) {
        if (class_exists('TelegramLogger') && method_exists('TelegramLogger', 'sendRequest')) {
            return TelegramLogger::sendRequest($method, $params);
        }
        return sendTelegramInviteRequestFast($method, $params, 4000);
    };

    $method = 'sendRichMessage';
    $isRich = true;
    $raw = $sender($method, [
        'chat_id' => $chatId,
        'rich_message' => ['html' => $card['rich_html']],
    ]);
    $response = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

    // Fallback to sendMessage only on explicit rejection
    if (is_array($response) && ($response['ok'] ?? null) === false) {
        $method = 'sendMessage';
        $isRich = false;
        $fallbackParams = [
            'chat_id' => $chatId,
            'text' => $card['fallback_html'],
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];
        if (!empty($card['reply_markup']['inline_keyboard'])) {
            $fallbackParams['reply_markup'] = $card['reply_markup'];
        }
        $raw = $sender($method, $fallbackParams);
        $response = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
    }

    if (!is_array($response) || ($response['ok'] ?? null) !== true) {
        return [
            'ok' => false,
            'method' => $method,
            'rejected' => (is_array($response) && ($response['ok'] ?? null) === false),
            'card' => $card,
        ];
    }

    $messageId = (int) ($response['result']['message_id'] ?? 0);
    if ($messageId > 0) {
        recordRoomInviteMessage($pdo, $roomId, $chatId, $messageId, $isRich, $card['render_hash']);
    }

    return [
        'ok' => true,
        'method' => $method,
        'is_rich' => $isRich,
        'message_id' => $messageId > 0 ? $messageId : null,
        'card' => $card,
    ];
}

function syncRoomInviteCards($pdo, int $roomId, ?callable $transport = null): array
{
    $stats = ['updated' => 0, 'skipped' => 0, 'errors' => 0];
    if ($roomId <= 0) {
        return $stats;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT id, chat_id, message_id, is_rich, last_rendered_hash
            FROM room_invite_messages
            WHERE room_id = ?
            ORDER BY id DESC
            LIMIT 20
        ");
        $stmt->execute([$roomId]);
        $rows = $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        return $stats;
    }

    if (empty($rows)) {
        return $stats;
    }

    $card = buildRoomInviteCardData($pdo, $roomId, null);
    if (!$card) {
        return $stats;
    }

    $sender = $transport ?? static function (string $method, array $params) {
        return sendTelegramInviteRequestFast($method, $params, 1400);
    };

    $updateHashStmt = $pdo->prepare("UPDATE room_invite_messages SET last_rendered_hash = ? WHERE id = ?");

    foreach ($rows as $row) {
        if (($row['last_rendered_hash'] ?? '') === $card['render_hash']) {
            $stats['skipped']++;
            continue;
        }

        $isRich = ((int) ($row['is_rich'] ?? 0) === 1);
        try {
            if ($isRich) {
                $raw = $sender('editRichMessage', [
                    'chat_id' => $row['chat_id'],
                    'message_id' => (int) $row['message_id'],
                    'rich_message' => ['html' => $card['rich_html']],
                ]);
            } else {
                $editParams = [
                    'chat_id' => $row['chat_id'],
                    'message_id' => (int) $row['message_id'],
                    'text' => $card['fallback_html'],
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                    'reply_markup' => $card['reply_markup'],
                ];
                $raw = $sender('editMessageText', $editParams);
            }

            $resp = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
            $notModified = is_array($resp)
                && ($resp['ok'] ?? null) === false
                && stripos((string) ($resp['description'] ?? ''), 'message is not modified') !== false;

            if ((is_array($resp) && ($resp['ok'] ?? null) === true) || $notModified) {
                $updateHashStmt->execute([$card['render_hash'], (int) $row['id']]);
                $stats['updated']++;
            } else {
                $stats['errors']++;
            }
        } catch (Throwable $e) {
            $stats['errors']++;
        }
    }

    return $stats;
}

function syncRoomInviteCardsDeferred($pdo, int $roomId): void
{
    if ($roomId <= 0) {
        return;
    }

    static $scheduledRooms = [];
    if (isset($scheduledRooms[$roomId])) {
        return;
    }
    $scheduledRooms[$roomId] = true;

    register_shutdown_function(static function () use ($pdo, $roomId) {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        try {
            syncRoomInviteCards($pdo, $roomId);
        } catch (Throwable $e) {
            // Never surface background invite sync errors
        }
    });
}
