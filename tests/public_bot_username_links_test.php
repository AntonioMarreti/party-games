<?php
// Regression test for public bot username link generation across server components

function test_assert($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

// 1. Test scheduled_games.php deep links
require_once __DIR__ . '/../server/actions/scheduled_games.php';

// Without PUBLIC_BOT_USERNAME defined, default should be moodonapp
test_assert(scheduled_deep_link_url(10) === 'https://t.me/moodonapp/app?startapp=scheduled_10',
    'scheduled_deep_link_url must default to moodonapp');

test_assert(scheduled_room_deep_link_url('ROOM42') === 'https://t.me/moodonapp/app?startapp=ROOM42',
    'scheduled_room_deep_link_url must default to moodonapp');

test_assert(scheduled_room_deep_link_url('CODE with spaces') === 'https://t.me/moodonapp/app?startapp=CODE%20with%20spaces',
    'scheduled_room_deep_link_url must rawurlencode roomCode');

// 2. Test server/actions/share.php normalization for both legacy and new links
require_once __DIR__ . '/../server/actions/share.php';

$legacyPayload = share_normalize_summary_payload(json_encode([
    'inviteLink' => 'https://t.me/mpartygamebot/app?startapp=OLD123'
]));
test_assert($legacyPayload['invite_link'] === 'https://t.me/mpartygamebot/app?startapp=OLD123',
    'Legacy mpartygamebot link must remain valid and normalized in share payload');

$newPayload = share_normalize_summary_payload(json_encode([
    'inviteLink' => 'https://t.me/moodonapp/app?startapp=NEW123'
]));
test_assert($newPayload['invite_link'] === 'https://t.me/moodonapp/app?startapp=NEW123',
    'New moodonapp link must remain valid and normalized in share payload');

// 3. Verify server/api.php botUrl uses BOT_USERNAME for auth sessions
// Ensure BOT_USERNAME is distinct from PUBLIC_BOT_USERNAME
$apiSource = file_get_contents(__DIR__ . '/../server/api.php');
test_assert(str_contains($apiSource, '$botUrl = "https://t.me/" . BOT_USERNAME . "?start=" . $tempCode;'),
    'Browser auth in server/api.php must strictly preserve BOT_USERNAME for authorization');

echo "PASS public_bot_username_links_test.php: All PHP link assertions passed.\n";
