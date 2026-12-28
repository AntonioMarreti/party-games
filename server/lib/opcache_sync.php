<?php
// server/lib/opcache_sync.php
// Safely invalidates PHP OPcache once per deployment when layout/version.php
// or core PHP entrypoints change on disk, without needing root/systemctl reload.

if (!function_exists('moodonSyncOpcache')) {
    function moodonSyncOpcache(?string $projectRoot = null): bool
    {
        static $checked = false;
        if ($checked && $projectRoot === null) {
            return false;
        }
        if ($projectRoot === null) {
            $checked = true;
            $projectRoot = dirname(__DIR__, 2);
        }

        $root = rtrim($projectRoot, '/\\');
        $versionFile = $root . '/layout/version.php';
        $watchFiles = [
            $root . '/server/api.php',
            $root . '/server/beta.php',
            $root . '/server/lib/beta.php',
            $root . '/server/actions/room.php',
            $root . '/server/lib/TelegramLogger.php',
        ];

        // Read layout/version.php from disk directly so OPcache cannot serve a stale $v.
        $versionRaw = is_file($versionFile) ? (string) @file_get_contents($versionFile) : '';
        $parts = [trim($versionRaw)];
        foreach ($watchFiles as $file) {
            @clearstatcache(true, $file);
            $mtime = @filemtime($file);
            $parts[] = $mtime !== false ? (string) $mtime : '0';
        }

        $stamp = hash('sha256', implode('|', $parts));
        $stampKey = substr(hash('sha256', $root), 0, 16);
        $stampFile = rtrim(sys_get_temp_dir(), '/\\') . '/moodon_opcache_stamp_' . $stampKey . '.txt';

        $savedStamp = is_file($stampFile) ? trim((string) @file_get_contents($stampFile)) : '';
        if ($savedStamp === $stamp) {
            return false;
        }

        @file_put_contents($stampFile, $stamp, LOCK_EX);
        clearstatcache(true);

        if (function_exists('opcache_invalidate')) {
            if (is_file($versionFile)) {
                @opcache_invalidate($versionFile, true);
            }
            foreach ($watchFiles as $file) {
                if (is_file($file)) {
                    @opcache_invalidate($file, true);
                }
            }
        }

        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        return true;
    }
}
