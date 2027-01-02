<?php

require_once __DIR__ . '/../lib/schema_ensure.php';

const MOODON_VOICE_MAX_BYTES = 393216; // 384 KB
const MOODON_VOICE_MAX_DURATION_MS = 8500; // 8.5 seconds
const MOODON_VOICE_RATE_LIMIT_SEC = 2.5;
const MOODON_VOICE_TTL_SEC = 60;
const MOODON_VOICE_LIVE_TOKEN_TTL_SEC = 7200; // 2 hours
const MOODON_VOICE_ALLOWED_MIMES = [
    'audio/wav',
    'audio/webm',
    'audio/ogg',
    'audio/mp4',
    'audio/aac',
];

function moodonVoiceGetStorageDir(?string $overrideDir = null): string
{
    if ($overrideDir !== null && $overrideDir !== '') {
        $dir = rtrim($overrideDir, '/\\');
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        return $dir;
    }

    $shmDir = '/dev/shm/moodon_ptt';
    if (@is_dir('/dev/shm') && @is_writable('/dev/shm')) {
        if (!@is_dir($shmDir)) {
            @mkdir($shmDir, 0770, true);
        }
        if (@is_dir($shmDir) && @is_writable($shmDir)) {
            return $shmDir;
        }
    }

    $fallbackDir = rtrim(sys_get_temp_dir(), '/\\') . '/moodon_ptt';
    if (!@is_dir($fallbackDir)) {
        @mkdir($fallbackDir, 0770, true);
    }
    return $fallbackDir;
}

function moodonVoiceNormalizeMime(string $rawMime): ?string
{
    $clean = strtolower(trim(explode(';', $rawMime, 2)[0]));
    if ($clean === '') {
        return null;
    }
    if ($clean === 'audio/x-wav' || $clean === 'audio/wave') {
        $clean = 'audio/wav';
    }
    return in_array($clean, MOODON_VOICE_ALLOWED_MIMES, true) ? $clean : null;
}

function moodonVoiceLogUploadRejection(int $roomId, int $userId, string $reason, string $mime = '', int $size = 0): void
{
    if (!class_exists('TelegramLogger')) {
        return;
    }
    TelegramLogger::log('Voice PTT Upload Rejected', [
        'room_id' => $roomId,
        'user_id' => $userId,
        'reason' => $reason,
        'mime' => substr(trim($mime), 0, 64),
        'size' => $size,
    ]);
}

function moodonVoiceValidatePayloadBytes(string $bytes, string $mime): bool
{
    $len = strlen($bytes);
    if ($len < 4 || $len > MOODON_VOICE_MAX_BYTES) {
        return false;
    }

    // Reject obvious text/markup payloads masquerading as audio
    $headLower = strtolower(ltrim(substr($bytes, 0, 32)));
    if (
        str_starts_with($headLower, '<!doctype')
        || str_starts_with($headLower, '<html')
        || str_starts_with($headLower, '<script')
        || str_starts_with($headLower, '<svg')
        || str_starts_with($headLower, '<?php')
    ) {
        return false;
    }

    if ($mime === 'audio/wav') {
        return $len >= 44 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WAVE';
    }
    if ($mime === 'audio/webm') {
        return substr($bytes, 0, 4) === "\x1A\x45\xDF\xA3";
    }
    if ($mime === 'audio/ogg') {
        return substr($bytes, 0, 4) === 'OggS';
    }
    if ($mime === 'audio/mp4') {
        return $len >= 8 && in_array(substr($bytes, 4, 4), ['ftyp', 'styp', 'moof', 'moov'], true);
    }
    if ($mime === 'audio/aac') {
        $b0 = ord($bytes[0]);
        $b1 = ord($bytes[1]);
        $isAdts = ($b0 === 0xFF && ($b1 & 0xF0) === 0xF0);
        $isAdif = substr($bytes, 0, 4) === 'ADIF';
        $isMp4Box = ($len >= 8 && in_array(substr($bytes, 4, 4), ['ftyp', 'styp', 'moof', 'moov'], true));
        return $isAdts || $isAdif || $isMp4Box;
    }

    return false;
}

function moodonVoiceCleanupExpired(string $dir, int $ttlSec = MOODON_VOICE_TTL_SEC, ?int $now = null): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $nowTs = $now ?? time();
    $removed = 0;
    $entries = @scandir($dir);
    if (!is_array($entries)) {
        return 0;
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $entry;
        if (!is_file($path)) {
            continue;
        }
        $mtime = @filemtime($path);
        if ($mtime === false) {
            continue;
        }

        $maxAge = str_starts_with($entry, 'rl_') ? max(300, $ttlSec * 5) : $ttlSec;
        if (($nowTs - $mtime) > $maxAge) {
            if (@unlink($path)) {
                $removed++;
            }
        }
    }

    return $removed;
}

function moodonVoiceCheckRateLimit(string $dir, int $userId, float $windowSec = MOODON_VOICE_RATE_LIMIT_SEC, ?float $now = null): array
{
    $nowTs = $now ?? microtime(true);
    $envTag = substr(hash('sha256', (string) (realpath(__DIR__) ?: __DIR__)), 0, 8);
    $rlPath = $dir . DIRECTORY_SEPARATOR . 'rl_' . $envTag . '_u' . $userId . '.ts';
    $fp = @fopen($rlPath, 'c+');
    if ($fp === false) {
        return ['allowed' => true, 'retry_after_ms' => 0];
    }

    $allowed = true;
    $retryAfterMs = 0;

    if (@flock($fp, LOCK_EX)) {
        $raw = trim((string) stream_get_contents($fp));
        $lastTs = is_numeric($raw) ? (float) $raw : 0.0;
        $delta = $nowTs - $lastTs;
        if ($lastTs > 0.0 && $delta >= 0.0 && $delta < $windowSec) {
            $allowed = false;
            $retryAfterMs = (int) ceil(($windowSec - $delta) * 1000);
        } else {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, sprintf('%.6F', $nowTs));
            fflush($fp);
        }
        @flock($fp, LOCK_UN);
    }

    fclose($fp);
    return ['allowed' => $allowed, 'retry_after_ms' => $retryAfterMs];
}

function moodonVoiceCountRoomHumans($pdo, int $roomId): int
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM room_players rp
        LEFT JOIN users u ON u.id = rp.user_id
        WHERE rp.room_id = ?
          AND COALESCE(rp.is_bot, 0) = 0
          AND COALESCE(u.is_bot, 0) = 0
    ");
    $stmt->execute([$roomId]);
    return (int) $stmt->fetchColumn();
}

function moodonVoiceUserInRoom($pdo, int $roomId, int $userId): bool
{
    $stmt = $pdo->prepare("SELECT 1 FROM room_players WHERE room_id = ? AND user_id = ? LIMIT 1");
    $stmt->execute([$roomId, $userId]);
    return (bool) $stmt->fetchColumn();
}

function moodonVoiceIsValidClipId(string $clipId): bool
{
    return (bool) preg_match('/^ptt_[a-f0-9]{24}$/', $clipId);
}

function moodonVoiceLoadClipMeta(string $dir, string $clipId, int $ttlSec = MOODON_VOICE_TTL_SEC, ?int $now = null): ?array
{
    if (!moodonVoiceIsValidClipId($clipId)) {
        return null;
    }

    $metaPath = $dir . DIRECTORY_SEPARATOR . $clipId . '.json';
    $binPath = $dir . DIRECTORY_SEPARATOR . $clipId . '.bin';
    if (!is_file($metaPath) || !is_file($binPath)) {
        return null;
    }

    $raw = @file_get_contents($metaPath);
    $meta = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($meta)) {
        return null;
    }

    $nowTs = $now ?? time();
    $createdAt = (int) ($meta['created_at'] ?? 0);
    if ($createdAt <= 0 || ($nowTs - $createdAt) > $ttlSec) {
        @unlink($metaPath);
        @unlink($binPath);
        return null;
    }

    $mime = moodonVoiceNormalizeMime((string) ($meta['mime'] ?? ''));
    if ($mime === null) {
        return null;
    }

    $meta['mime'] = $mime;
    $meta['bin_path'] = $binPath;
    return $meta;
}

function moodonVoiceResolveUploadedClip(array $data, array $options = []): array
{
    // Direct byte override for isolated unit tests
    if (isset($options['raw_bytes']) && is_string($options['raw_bytes'])) {
        return [
            'ok' => true,
            'bytes' => $options['raw_bytes'],
            'mime' => (string) ($options['mime'] ?? ($data['mime'] ?? '')),
        ];
    }

    $file = $_FILES['clip'] ?? ($_FILES['audio'] ?? null);
    if (!is_array($file) || !isset($file['tmp_name'])) {
        return ['ok' => false, 'reason' => 'missing_file', 'message' => 'Не передан аудиофайл'];
    }

    $rawMime = trim((string) ($data['mime'] ?? ($file['type'] ?? '')));
    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            return ['ok' => false, 'reason' => 'upload_ini_size', 'mime' => $rawMime, 'size' => (int) ($file['size'] ?? 0), 'message' => 'Аудиоклип превышает 384 КБ'];
        }
        return ['ok' => false, 'reason' => 'upload_error_' . $err, 'mime' => $rawMime, 'size' => (int) ($file['size'] ?? 0), 'message' => 'Ошибка загрузки аудиоклипа'];
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0) {
        return ['ok' => false, 'reason' => 'empty_file', 'mime' => $rawMime, 'size' => 0, 'message' => 'Пустой аудиоклип'];
    }
    if ($size > MOODON_VOICE_MAX_BYTES) {
        return ['ok' => false, 'reason' => 'size_exceeded', 'mime' => $rawMime, 'size' => $size, 'message' => 'Аудиоклип превышает 384 КБ'];
    }

    $tmpName = (string) $file['tmp_name'];
    if ($tmpName === '' || !is_file($tmpName)) {
        return ['ok' => false, 'reason' => 'tmp_file_missing', 'mime' => $rawMime, 'size' => $size, 'message' => 'Временный аудиофайл не найден'];
    }
    if (empty($options['allow_non_uploaded_file']) && !is_uploaded_file($tmpName)) {
        return ['ok' => false, 'reason' => 'not_uploaded_file', 'mime' => $rawMime, 'size' => $size, 'message' => 'Некорректная загрузка аудиофайла'];
    }

    $bytes = @file_get_contents($tmpName);
    if (!is_string($bytes) || $bytes === '') {
        return ['ok' => false, 'reason' => 'read_failed', 'mime' => $rawMime, 'size' => $size, 'message' => 'Не удалось прочитать аудиоклип'];
    }

    $mimeCandidate = trim((string) ($data['mime'] ?? ''));
    if ($mimeCandidate === '') {
        $mimeCandidate = trim((string) ($file['type'] ?? ''));
    }

    return [
        'ok' => true,
        'bytes' => $bytes,
        'mime' => $mimeCandidate,
    ];
}

function action_send_voice_clip($pdo, $user, $data, array $options = [])
{
    ensureVoiceWave1Schema($pdo);

    $userId = (int) ($user['id'] ?? 0);
    if ($userId <= 0) {
        sendError('Необходима авторизация');
        return;
    }

    $room = function_exists('getRoom') ? getRoom($userId) : null;
    if (!$room) {
        $stmt = $pdo->prepare("
            SELECT r.*, rp.is_host
            FROM room_players rp
            JOIN rooms r ON r.id = rp.room_id
            WHERE rp.user_id = ?
            ORDER BY rp.id DESC
            LIMIT 1
        ");
        $stmt->execute([$userId]);
        $room = $stmt->fetch();
    }

    if (!$room) {
        sendError('Вы не находитесь в комнате');
        return;
    }

    $roomId = (int) $room['id'];
    $voiceMode = strtolower(trim((string) ($room['voice_mode'] ?? 'ptt')));
    if ($voiceMode === '') {
        $voiceMode = 'ptt';
    }
    if ($voiceMode !== 'ptt') {
        sendError('Рация отключена в этой комнате');
        return;
    }

    $humansCount = moodonVoiceCountRoomHumans($pdo, $roomId);
    if ($humansCount < 2) {
        sendError('Рация доступна, когда за столом минимум 2 игрока');
        return;
    }

    $durationMs = isset($data['duration_ms']) ? (int) $data['duration_ms'] : 0;
    if ($durationMs <= 0) {
        sendError('Некорректная длительность реплики');
        return;
    }
    if ($durationMs > MOODON_VOICE_MAX_DURATION_MS) {
        sendError('Реплика слишком длинная (максимум 8.5 сек)');
        return;
    }

    $upload = moodonVoiceResolveUploadedClip($data, $options);
    if (!$upload['ok']) {
        moodonVoiceLogUploadRejection(
            $roomId,
            $userId,
            (string) ($upload['reason'] ?? 'upload_failed'),
            (string) ($upload['mime'] ?? ($data['mime'] ?? '')),
            (int) ($upload['size'] ?? 0)
        );
        sendError($upload['message']);
        return;
    }

    $bytes = (string) $upload['bytes'];
    $size = strlen($bytes);
    if ($size <= 0 || $size > MOODON_VOICE_MAX_BYTES) {
        moodonVoiceLogUploadRejection(
            $roomId,
            $userId,
            $size <= 0 ? 'empty_payload' : 'size_exceeded',
            (string) ($upload['mime'] ?? ''),
            $size
        );
        sendError('Аудиоклип превышает 384 КБ');
        return;
    }

    $mime = moodonVoiceNormalizeMime((string) $upload['mime']);
    if ($mime === null) {
        moodonVoiceLogUploadRejection(
            $roomId,
            $userId,
            'unsupported_mime',
            (string) ($upload['mime'] ?? ''),
            $size
        );
        sendError('Неподдерживаемый формат аудио');
        return;
    }

    if (!moodonVoiceValidatePayloadBytes($bytes, $mime)) {
        moodonVoiceLogUploadRejection(
            $roomId,
            $userId,
            'invalid_payload_bytes',
            $mime,
            $size
        );
        sendError('Повреждённый или некорректный аудиоклип');
        return;
    }

    $storageDir = moodonVoiceGetStorageDir($options['storage_dir'] ?? null);
    if (!is_dir($storageDir) || !is_writable($storageDir)) {
        moodonVoiceLogUploadRejection(
            $roomId,
            $userId,
            'storage_unavailable',
            $mime,
            $size
        );
        sendError('Временное хранилище рации недоступно');
        return;
    }

    $nowFloat = isset($options['now']) ? (float) $options['now'] : microtime(true);
    $nowInt = (int) floor($nowFloat);

    // Opportunistic GC of expired PTT clips (> 60s)
    moodonVoiceCleanupExpired($storageDir, MOODON_VOICE_TTL_SEC, $nowInt);

    // Per-user rate-limit: max 1 clip per 2.5 seconds
    $rateCheck = moodonVoiceCheckRateLimit($storageDir, $userId, MOODON_VOICE_RATE_LIMIT_SEC, $nowFloat);
    if (!$rateCheck['allowed']) {
        sendError('Слишком часто: подождите пару секунд перед следующей репликой');
        return;
    }

    $clipId = 'ptt_' . bin2hex(random_bytes(12));
    $binPath = $storageDir . DIRECTORY_SEPARATOR . $clipId . '.bin';
    $metaPath = $storageDir . DIRECTORY_SEPARATOR . $clipId . '.json';

    $meta = [
        'clip_id' => $clipId,
        'room_id' => $roomId,
        'user_id' => $userId,
        'mime' => $mime,
        'duration_ms' => $durationMs,
        'size' => $size,
        'created_at' => $nowInt,
    ];

    $writtenBin = @file_put_contents($binPath, $bytes, LOCK_EX);
    $writtenMeta = @file_put_contents($metaPath, json_encode($meta, JSON_UNESCAPED_SLASHES), LOCK_EX);
    if ($writtenBin === false || $writtenMeta === false) {
        @unlink($binPath);
        @unlink($metaPath);
        moodonVoiceLogUploadRejection($roomId, $userId, 'storage_write_failed', $mime, $size);
        sendError('Не удалось сохранить аудиоклип');
        return;
    }

    try {
        $eventPayload = json_encode([
            'clip_id' => $clipId,
            'mime' => $mime,
            'duration_ms' => $durationMs,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $pdo->prepare("INSERT INTO room_events (room_id, user_id, type, payload) VALUES (?, ?, 'voice_ptt', ?)")
            ->execute([$roomId, $userId, $eventPayload]);
        $eventId = (int) $pdo->lastInsertId();
    } catch (Throwable $e) {
        @unlink($binPath);
        @unlink($metaPath);
        if (class_exists('TelegramLogger')) {
            TelegramLogger::log('Voice PTT Event Insert Error', ['error' => $e->getMessage(), 'room_id' => $roomId]);
        }
        sendError('Не удалось отправить реплику');
        return;
    }

    echo json_encode([
        'status' => 'ok',
        'clip_id' => $clipId,
        'mime' => $mime,
        'duration_ms' => $durationMs,
        'event_id' => $eventId,
    ]);
}

function action_get_voice_clip($pdo, $user, $data, array $options = [])
{
    $userId = (int) ($user['id'] ?? 0);
    if ($userId <= 0) {
        if (!headers_sent()) {
            http_response_code(401);
        }
        sendError('Необходима авторизация');
        return;
    }

    $clipId = trim((string) ($data['clip_id'] ?? ''));
    if (!moodonVoiceIsValidClipId($clipId)) {
        if (!headers_sent()) {
            http_response_code(400);
        }
        sendError('Некорректный идентификатор клипа');
        return;
    }

    $storageDir = moodonVoiceGetStorageDir($options['storage_dir'] ?? null);
    $nowInt = isset($options['now']) ? (int) floor((float) $options['now']) : time();
    $meta = moodonVoiceLoadClipMeta($storageDir, $clipId, MOODON_VOICE_TTL_SEC, $nowInt);
    if ($meta === null) {
        error_log(sprintf('VOICE_PTT_GET_MISS: status=404 reason=meta_missing_or_expired clip_id=%s user_id=%d', $clipId, $userId));
        if (!headers_sent()) {
            http_response_code(404);
        }
        sendError('Аудиоклип не найден или истёк');
        return;
    }

    $roomId = (int) ($meta['room_id'] ?? 0);
    if ($roomId <= 0 || !moodonVoiceUserInRoom($pdo, $roomId, $userId)) {
        error_log(sprintf('VOICE_PTT_GET_MISS: status=403 reason=not_in_room clip_id=%s room_id=%d user_id=%d', $clipId, $roomId, $userId));
        if (!headers_sent()) {
            http_response_code(403);
        }
        sendError('Нет доступа к этому аудиоклипу');
        return;
    }

    $binPath = (string) $meta['bin_path'];
    $bytes = @file_get_contents($binPath);
    if (!is_string($bytes) || $bytes === '') {
        error_log(sprintf('VOICE_PTT_GET_MISS: status=404 reason=bin_missing clip_id=%s room_id=%d user_id=%d', $clipId, $roomId, $userId));
        if (!headers_sent()) {
            http_response_code(404);
        }
        sendError('Аудиоклип недоступен');
        return;
    }

    if (!headers_sent() && empty($options['suppress_headers'])) {
        header('Content-Type: ' . $meta['mime']);
        header('Content-Length: ' . strlen($bytes));
        header('Cache-Control: private, max-age=60, no-transform');
        header('X-Content-Type-Options: nosniff');
    }

    if (isset($options['on_headers']) && is_callable($options['on_headers'])) {
        ($options['on_headers'])([
            'Content-Type' => $meta['mime'],
            'Content-Length' => strlen($bytes),
        ]);
    }

    echo $bytes;
}

function moodonVoiceBase64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function moodonVoiceGetLiveKitConfig(array $options = []): ?array
{
    if (isset($options['livekit_config']) && is_array($options['livekit_config'])) {
        $apiKey = trim((string) ($options['livekit_config']['api_key'] ?? ''));
        $apiSecret = trim((string) ($options['livekit_config']['api_secret'] ?? ''));
        $wsUrl = trim((string) ($options['livekit_config']['ws_url'] ?? ''));
        $roomPrefix = trim((string) ($options['livekit_config']['room_prefix'] ?? ''));
    } else {
        $apiKey = defined('LIVEKIT_API_KEY') ? trim((string) LIVEKIT_API_KEY) : '';
        $apiSecret = defined('LIVEKIT_API_SECRET') ? trim((string) LIVEKIT_API_SECRET) : '';
        $wsUrl = defined('LIVEKIT_WS_URL') ? trim((string) LIVEKIT_WS_URL) : '';
        $roomPrefix = defined('LIVEKIT_ROOM_PREFIX') ? trim((string) LIVEKIT_ROOM_PREFIX) : '';
    }

    $roomPrefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $roomPrefix);
    if ($apiKey === '' || $apiSecret === '' || $wsUrl === '' || $roomPrefix === '') {
        return null;
    }
    if (!preg_match('/^wss?:\/\/[^\s]+$/i', $wsUrl)) {
        return null;
    }

    return [
        'api_key' => $apiKey,
        'api_secret' => $apiSecret,
        'ws_url' => rtrim($wsUrl, '/'),
        'room_prefix' => $roomPrefix,
    ];
}

function moodonGenerateLiveKitJwt(
    string $apiKey,
    string $apiSecret,
    string $identity,
    string $displayName,
    string $roomName,
    ?int $now = null,
    int $ttlSec = MOODON_VOICE_LIVE_TOKEN_TTL_SEC
): string {
    $nowTs = $now ?? time();
    $ttl = max(60, $ttlSec);

    $header = [
        'alg' => 'HS256',
        'typ' => 'JWT',
    ];

    $payload = [
        'iss' => $apiKey,
        'sub' => $identity,
        'jti' => $identity,
        'nbf' => $nowTs,
        'iat' => $nowTs,
        'exp' => $nowTs + $ttl,
        'name' => $displayName,
        'video' => [
            'roomJoin' => true,
            'room' => $roomName,
            'canPublish' => true,
            'canSubscribe' => true,
            'canPublishData' => false,
            'canPublishSources' => ['microphone'],
        ],
    ];

    $headerJson = json_encode($header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $signingInput = moodonVoiceBase64UrlEncode((string) $headerJson) . '.' . moodonVoiceBase64UrlEncode((string) $payloadJson);
    $signature = hash_hmac('sha256', $signingInput, $apiSecret, true);

    return $signingInput . '.' . moodonVoiceBase64UrlEncode($signature);
}

function action_get_live_voice_token($pdo, $user, $data, array $options = [])
{
    ensureVoiceWave1Schema($pdo);

    $userId = (int) ($user['id'] ?? 0);
    if ($userId <= 0) {
        sendError('Необходима авторизация');
        return;
    }

    $cfg = moodonVoiceGetLiveKitConfig($options);
    if ($cfg === null) {
        TelegramLogger::log('Voice Live Config Missing', ['user_id' => $userId]);
        sendError('Живой эфир временно недоступен на сервере');
        return;
    }

    $requestedRoomId = isset($data['room_id']) && is_numeric($data['room_id']) ? (int) $data['room_id'] : 0;
    if ($requestedRoomId > 0) {
        $stmt = $pdo->prepare("
            SELECT r.*, rp.is_host
            FROM room_players rp
            JOIN rooms r ON r.id = rp.room_id
            WHERE rp.room_id = ? AND rp.user_id = ?
            LIMIT 1
        ");
        $stmt->execute([$requestedRoomId, $userId]);
        $room = $stmt->fetch();
    } else {
        $room = function_exists('getRoom') ? getRoom($userId) : null;
        if (!$room) {
            $stmt = $pdo->prepare("
                SELECT r.*, rp.is_host
                FROM room_players rp
                JOIN rooms r ON r.id = rp.room_id
                WHERE rp.user_id = ?
                ORDER BY rp.id DESC
                LIMIT 1
            ");
            $stmt->execute([$userId]);
            $room = $stmt->fetch();
        }
    }

    if (!$room) {
        sendError('Вы не находитесь в комнате');
        return;
    }

    $roomId = (int) ($room['id'] ?? 0);
    if ($roomId <= 0 || !moodonVoiceUserInRoom($pdo, $roomId, $userId)) {
        sendError('Вы не состоите в этой комнате');
        return;
    }

    $voiceMode = strtolower(trim((string) ($room['voice_mode'] ?? 'ptt')));
    if ($voiceMode === '') {
        $voiceMode = 'ptt';
    }
    if ($voiceMode !== 'live') {
        sendError('Живой эфир не включён в этой комнате');
        return;
    }

    $humansCount = moodonVoiceCountRoomHumans($pdo, $roomId);
    if ($humansCount < 2) {
        sendError('Эфир доступен, когда за столом минимум 2 игрока');
        return;
    }

    $displayName = function_exists('sanitize_display_name')
        ? sanitize_display_name(
            $user['custom_name'] ?? '',
            $user['username'] ?? '',
            $user['first_name'] ?? '',
            'Игрок'
        )
        : (trim((string) ($user['custom_name'] ?? '')) ?: (trim((string) ($user['first_name'] ?? '')) ?: 'Игрок'));

    $participantIdentity = 'u_' . $userId;
    $roomName = $cfg['room_prefix'] . '_room_' . $roomId;
    $nowTs = isset($options['now']) ? (int) $options['now'] : time();

    $token = moodonGenerateLiveKitJwt(
        $cfg['api_key'],
        $cfg['api_secret'],
        $participantIdentity,
        $displayName,
        $roomName,
        $nowTs,
        MOODON_VOICE_LIVE_TOKEN_TTL_SEC
    );

    echo json_encode([
        'status' => 'ok',
        'ws_url' => $cfg['ws_url'],
        'token' => $token,
        'room_name' => $roomName,
        'participant_identity' => $participantIdentity,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
