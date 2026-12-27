<?php

define('AVATAR_MAX_UPLOAD_BYTES', 2 * 1024 * 1024); // 2 MB raw input cap
define('AVATAR_MAX_DIMENSION', 256);
define('AVATAR_MAX_DATA_URL_BYTES', 120 * 1024); // ~120 KB encoded data URI cap
define('AVATAR_CONFIG_MAX_BYTES', 2048); // 2 KB JSON cap for non-image config

function avatar_reencode_image_bytes(string $binary, ?string $filePath = null): array
{
    $size = strlen($binary);
    if ($size <= 0 || $size > AVATAR_MAX_UPLOAD_BYTES) {
        return ['ok' => false, 'error' => 'Размер изображения не должен превышать 2 МБ'];
    }

    $info = $filePath !== null ? @getimagesize($filePath) : @getimagesizefromstring($binary);
    if (!is_array($info) || empty($info[0]) || empty($info[1]) || empty($info[2])) {
        return ['ok' => false, 'error' => 'Некорректный файл изображения'];
    }

    $srcW = (int) $info[0];
    $srcH = (int) $info[1];
    $imageType = (int) $info[2];
    $allowedTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP];
    if (!in_array($imageType, $allowedTypes, true) || $srcW < 1 || $srcH < 1 || $srcW > 8192 || $srcH > 8192) {
        return ['ok' => false, 'error' => 'Неподдерживаемый формат или размер изображения'];
    }

    if (!function_exists('imagecreatefromstring') || !function_exists('imagecreatetruecolor')) {
        return ['ok' => false, 'error' => 'Обработка изображений недоступна на сервере'];
    }

    $srcImg = @imagecreatefromstring($binary);
    if (!$srcImg) {
        return ['ok' => false, 'error' => 'Не удалось декодировать изображение'];
    }

    $scale = min(1.0, AVATAR_MAX_DIMENSION / max($srcW, $srcH));
    $dstW = max(1, (int) round($srcW * $scale));
    $dstH = max(1, (int) round($srcH * $scale));

    $dataUrl = null;

    if ($imageType === IMAGETYPE_PNG && function_exists('imagepng')) {
        $pngDst = imagecreatetruecolor($dstW, $dstH);
        imagealphablending($pngDst, false);
        imagesavealpha($pngDst, true);
        $transparent = imagecolorallocatealpha($pngDst, 0, 0, 0, 127);
        imagefilledrectangle($pngDst, 0, 0, $dstW, $dstH, $transparent);
        imagecopyresampled($pngDst, $srcImg, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

        ob_start();
        $ok = imagepng($pngDst, null, 8);
        $pngBytes = ob_get_clean();
        if ($ok && is_string($pngBytes) && $pngBytes !== '') {
            $candidate = 'data:image/png;base64,' . base64_encode($pngBytes);
            if (strlen($candidate) <= AVATAR_MAX_DATA_URL_BYTES) {
                $dataUrl = $candidate;
            }
        }
    }

    if ($dataUrl === null && function_exists('imagejpeg')) {
        $jpgDst = imagecreatetruecolor($dstW, $dstH);
        $bgWhite = imagecolorallocate($jpgDst, 255, 255, 255);
        imagefilledrectangle($jpgDst, 0, 0, $dstW, $dstH, $bgWhite);
        imagecopyresampled($jpgDst, $srcImg, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

        foreach ([85, 75, 65, 55] as $quality) {
            ob_start();
            $ok = imagejpeg($jpgDst, null, $quality);
            $jpgBytes = ob_get_clean();
            if ($ok && is_string($jpgBytes) && $jpgBytes !== '') {
                $candidate = 'data:image/jpeg;base64,' . base64_encode($jpgBytes);
                if (strlen($candidate) <= AVATAR_MAX_DATA_URL_BYTES) {
                    $dataUrl = $candidate;
                    break;
                }
            }
        }
    }

    if ($dataUrl === null) {
        return ['ok' => false, 'error' => 'Изображение превышает допустимый размер после сжатия'];
    }

    return ['ok' => true, 'data_url' => $dataUrl];
}

function avatar_is_safe_bg(string $bg): bool
{
    $bg = trim($bg);
    if ($bg === '' || strlen($bg) > 200) {
        return false;
    }
    if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $bg)) {
        return true;
    }
    if (preg_match('/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)$/', $bg)) {
        return true;
    }
    if (preg_match('/^linear-gradient\(\s*\d{1,3}deg(?:\s*,\s*#[0-9a-fA-F]{3,8}(?:\s+\d{1,3}%)?){2,5}\s*\)$/', $bg)) {
        return true;
    }
    return false;
}

function avatar_validate_config($rawConfig): array
{
    if ($rawConfig === null || trim((string) $rawConfig) === '') {
        return ['ok' => true, 'value' => null];
    }

    $rawStr = (string) $rawConfig;
    $decoded = json_decode($rawStr, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        return ['ok' => false, 'error' => 'Некорректный формат настроек аватара'];
    }

    $type = $decoded['type'] ?? '';
    if ($type === 'emoji') {
        if (strlen($rawStr) > AVATAR_CONFIG_MAX_BYTES) {
            return ['ok' => false, 'error' => 'Конфигурация аватара слишком большая'];
        }

        $allowedKeys = ['type', 'value', 'emoji', 'bg', 'color', 'background'];
        if (!empty(array_diff(array_keys($decoded), $allowedKeys))) {
            return ['ok' => false, 'error' => 'Недопустимые поля в конфигурации аватара'];
        }

        $emojiVal = $decoded['value'] ?? ($decoded['emoji'] ?? '');
        if (!is_string($emojiVal)) {
            return ['ok' => false, 'error' => 'Некорректный эмодзи'];
        }
        $emojiVal = trim($emojiVal);
        if (
            $emojiVal === ''
            || strlen($emojiVal) > 64
            || mb_strlen($emojiVal, 'UTF-8') > 16
            || preg_match('/(?:https?:\/\/|[<>"\'`]|url\s*\()/i', $emojiVal)
        ) {
            return ['ok' => false, 'error' => 'Некорректный эмодзи'];
        }

        $bgVal = $decoded['bg'] ?? ($decoded['background'] ?? ($decoded['color'] ?? null));
        $sanitized = [
            'type' => 'emoji',
            'value' => $emojiVal,
        ];
        if ($bgVal !== null && $bgVal !== '') {
            if (!is_string($bgVal) || !avatar_is_safe_bg($bgVal)) {
                return ['ok' => false, 'error' => 'Некорректный фон аватара'];
            }
            $sanitized['bg'] = trim($bgVal);
        }

        return ['ok' => true, 'value' => json_encode($sanitized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    if ($type === 'image') {
        if (!empty(array_diff(array_keys($decoded), ['type', 'src']))) {
            return ['ok' => false, 'error' => 'Недопустимые поля в конфигурации аватара'];
        }

        $src = $decoded['src'] ?? '';
        if (!is_string($src) || !preg_match('/^data:image\/(jpeg|jpg|png|gif|webp);base64,([A-Za-z0-9+\/=]+)$/', $src, $matches)) {
            return ['ok' => false, 'error' => 'Недопустимый источник изображения аватара'];
        }

        $bytes = base64_decode($matches[2], true);
        if (!is_string($bytes) || $bytes === '') {
            return ['ok' => false, 'error' => 'Некорректные данные изображения аватара'];
        }

        $reencoded = avatar_reencode_image_bytes($bytes);
        if (!$reencoded['ok']) {
            return $reencoded;
        }

        return [
            'ok' => true,
            'value' => json_encode(['type' => 'image', 'src' => $reencoded['data_url']], JSON_UNESCAPED_SLASHES)
        ];
    }

    return ['ok' => false, 'error' => 'Неподдерживаемый тип аватара'];
}

function action_update_profile($pdo, $user, $data)
{
    $name = sanitize_public_text($data['name'] ?? '', 64);
    $avatar_config = $data['avatar_config'] ?? null; // JSON string or null

    // Handle File Upload (Blob) - Note: Global $_FILES access
    if (isset($_FILES['avatar_image']) && ($_FILES['avatar_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if (($_FILES['avatar_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            sendError('Ошибка загрузки файла аватара');
        }
        $tmpName = (string) ($_FILES['avatar_image']['tmp_name'] ?? '');
        $reportedSize = (int) ($_FILES['avatar_image']['size'] ?? 0);
        if ($tmpName === '' || !is_file($tmpName) || $reportedSize <= 0 || $reportedSize > AVATAR_MAX_UPLOAD_BYTES) {
            sendError('Размер изображения не должен превышать 2 МБ');
        }
        $actualSize = @filesize($tmpName);
        if ($actualSize === false || $actualSize <= 0 || $actualSize > AVATAR_MAX_UPLOAD_BYTES) {
            sendError('Размер изображения не должен превышать 2 МБ');
        }
        $fileData = @file_get_contents($tmpName);
        if (!is_string($fileData) || $fileData === '') {
            sendError('Не удалось прочитать файл аватара');
        }
        $reencoded = avatar_reencode_image_bytes($fileData, $tmpName);
        if (!$reencoded['ok']) {
            sendError($reencoded['error']);
        }
        $avatar_config = json_encode(['type' => 'image', 'src' => $reencoded['data_url']], JSON_UNESCAPED_SLASHES);
    } else {
        $validated = avatar_validate_config($avatar_config);
        if (!$validated['ok']) {
            sendError($validated['error']);
        }
        $avatar_config = $validated['value'];
    }

    $pdo->prepare("UPDATE users SET custom_name = ?, custom_avatar = ? WHERE id = ?")
        ->execute([$name ?: null, $avatar_config ?: null, $user['id']]);

    echo json_encode(['status' => 'ok']);
}

function action_update_settings($pdo, $user, $data)
{
    // 1. Leaderboard Privacy
    if (isset($data['is_hidden_in_leaderboard'])) {
        $isHidden = $data['is_hidden_in_leaderboard'] ? 1 : 0;
        $pdo->prepare("UPDATE users SET is_hidden_in_leaderboard = ? WHERE id = ?")
            ->execute([$isHidden, $user['id']]);
    }

    if (array_key_exists('show_profile_badge', $data)) {
        if (empty($user['is_tester'])) {
            sendError('Setting is not available');
        }

        $showBadge = filter_var($data['show_profile_badge'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($showBadge === null) {
            sendError('Invalid badge setting');
        }

        $pdo->prepare("UPDATE users SET hide_profile_badge = ? WHERE id = ?")
            ->execute([$showBadge ? 0 : 1, $user['id']]);
    }

    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$user['id']]);
    $freshUser = $stmt->fetch();
    if ($freshUser) {
        $freshUser = array_merge($user, $freshUser);
    }

    echo json_encode([
        'status' => 'ok',
        'user' => normalize_current_user_fields($freshUser ?: $user)
    ]);
}

// Lazy migration safety net for user_favorites.
// The table is normally created by migration 004_add_user_favorites. We only
// run this DDL when a query reports the table is missing (SQLSTATE 42S02),
// instead of on every request: on MySQL CREATE TABLE takes a metadata lock
// even when the table already exists, which serializes concurrent requests
// (e.g. the burst Telegram Desktop fires on startup) and can blow past the
// client timeout.
function ensure_user_favorites_table($pdo)
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_favorites (
        user_id INT NOT NULL,
        game_id VARCHAR(32) NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, game_id),
        INDEX idx_user (user_id)
    )");
}

function get_pdo_sqlstate(PDOException $e)
{
    if (!empty($e->errorInfo[0])) {
        return $e->errorInfo[0];
    }

    $code = $e->getCode();
    return is_string($code) ? $code : null;
}

function is_missing_table_error(PDOException $e)
{
    return get_pdo_sqlstate($e) === '42S02'
        || (($e->errorInfo[1] ?? null) === 1146);
}

function is_duplicate_key_error(PDOException $e)
{
    return get_pdo_sqlstate($e) === '23000';
}

function action_toggle_like($pdo, $user, $data)
{
    $gameId = $data['game_id'] ?? '';
    if (!$gameId)
        sendError('No game_id');

    try {
        $stmt = $pdo->prepare("SELECT 1 FROM user_favorites WHERE user_id = ? AND game_id = ?");
        $stmt->execute([$user['id'], $gameId]);
    } catch (PDOException $e) {
        if (!is_missing_table_error($e)) throw $e;
        ensure_user_favorites_table($pdo);
        $stmt = $pdo->prepare("SELECT 1 FROM user_favorites WHERE user_id = ? AND game_id = ?");
        $stmt->execute([$user['id'], $gameId]);
    }
    $exists = $stmt->fetchColumn();

    if ($exists) {
        $pdo->prepare("DELETE FROM user_favorites WHERE user_id = ? AND game_id = ?")->execute([$user['id'], $gameId]);
        echo json_encode(['status' => 'ok', 'is_liked' => false]);
    } else {
        try {
            $pdo->prepare("INSERT INTO user_favorites (user_id, game_id) VALUES (?, ?)")->execute([$user['id'], $gameId]);
        } catch (PDOException $e) {
            if (!is_duplicate_key_error($e)) throw $e;
        }
        echo json_encode(['status' => 'ok', 'is_liked' => true]);
    }
}

function action_get_me($pdo, $user, $data)
{
    // Return fresh user data
    // calculated columns or specific fields can be added here
    echo json_encode(['status' => 'ok', 'user' => normalize_current_user_fields($user)]);
}

function action_get_favorites($pdo, $user, $data)
{
    try {
        $stmt = $pdo->prepare("SELECT game_id FROM user_favorites WHERE user_id = ?");
        $stmt->execute([$user['id']]);
    } catch (PDOException $e) {
        // Table missing (migration 004 not applied) -> create once, then retry.
        if (!is_missing_table_error($e)) throw $e;
        ensure_user_favorites_table($pdo);
        $stmt = $pdo->prepare("SELECT game_id FROM user_favorites WHERE user_id = ?");
        $stmt->execute([$user['id']]);
    }
    $favorites = $stmt->fetchAll(PDO::FETCH_COLUMN);

    echo json_encode(['status' => 'ok', 'favorites' => $favorites]);
}
