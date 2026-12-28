<?php
require_once __DIR__ . '/server/lib/opcache_sync.php';
moodonSyncOpcache();
// Retired legacy installation: keep old browser and Telegram entry links valid.
// Match only the retired legacy hostname; the new production/dev domains are unaffected.
if (in_array(strtolower($_SERVER['HTTP_HOST'] ?? ''), ['lapin.live', 'www.lapin.live'], true)) {
    $query = $_SERVER['QUERY_STRING'] ?? '';
    if (preg_match('/[\x00-\x1f\x7f]/', $query)) {
        $query = '';
    }
    header('Cache-Control: no-store');
    header('Location: https://moodon.top/' . ($query !== '' ? '?' . $query : ''), true, 302);
    exit;
}
require_once 'layout/version.php';
?>
<?php include 'layout/head.php'; ?>

<body class="safe-top">
    <div class="device-wrapper">
        <div class="device-content">
            <div class="container">
                <?php include 'layout/screens/splash.php'; ?>
                <?php include 'layout/screens/login.php'; ?>

                <div id="screen-lobby" class="screen">
                    <?php include 'layout/screens/home.php'; ?>
                    <?php include 'layout/screens/games.php'; ?>
                    <?php include 'layout/screens/profile.php'; ?>
                </div>

                <?php include 'layout/screens/leaderboard.php'; ?>
                <?php include 'layout/screens/room.php'; ?>
                <?php include 'layout/screens/game.php'; ?>
                <?php include 'layout/screens/profile-edit.php'; ?>
                <?php include 'layout/screens/history.php'; ?>
                <?php include 'layout/screens/friends.php'; ?>
                <?php include 'layout/screens/settings.php'; ?>
                <?php include 'layout/screens/game-tools.php'; ?>
                <?php include 'layout/screens/palettes.php'; ?>
                <?php include 'layout/screens/sessions.php'; ?>
                <?php include 'layout/screens/game-detail.php'; ?>
                <?php include 'layout/screens/game-catalog.php'; ?>
                <?php include 'layout/screens/donate.php'; ?>
            </div>

            <?php include 'layout/nav.php'; ?>
        </div>
    </div>

    <?php include 'layout/modals.php'; ?>
    <?php include 'layout/scripts.php'; ?>
</body>

</html>
