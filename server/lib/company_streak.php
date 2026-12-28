<?php

/**
 * Computes weekly social streak ("Серия компании") from completed multiplayer games.
 * Only counts completed games where at least 1 other human (non-bot) player participated.
 */

if (!function_exists('companyStreakFormatUserName')) {
    function companyStreakFormatUserName(array $row): string
    {
        if (function_exists('sanitize_display_name')) {
            return sanitize_display_name(
                $row['custom_name'] ?? '',
                '',
                $row['first_name'] ?? '',
                'Игрок'
            );
        }
        $name = trim((string) ($row['custom_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($row['first_name'] ?? ''));
        }
        return $name !== '' ? $name : 'Игрок';
    }
}

function computeCompanyWeeklyStreak($pdo, int $userId, int $weeklyGoal = 3, ?DateTimeImmutable $now = null): array
{
    $weeklyGoal = max(1, $weeklyGoal);
    $now = $now ?? new DateTimeImmutable('now');
    $currentMonday = $now->modify('monday this week')->setTime(0, 0, 0);
    if ($currentMonday > $now) {
        $currentMonday = $currentMonday->modify('-7 days');
    }
    $currentWeekKey = $currentMonday->format('o-W');
    $lookbackStart = $currentMonday->modify('-16 weeks')->format('Y-m-d H:i:s');

    $empty = [
        'weekly_social_games' => 0,
        'weekly_goal' => $weeklyGoal,
        'company_week_streak' => 0,
        'current_week_completed' => false,
        'week_companions' => [],
    ];

    if ($userId <= 0 || !is_object($pdo)) {
        return $empty;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT gh.id, gh.created_at
            FROM game_history_players ghp
            JOIN game_history gh ON gh.id = ghp.game_history_id
            WHERE ghp.user_id = ?
              AND gh.created_at IS NOT NULL
              AND gh.created_at >= ?
            ORDER BY gh.created_at DESC
            LIMIT 400
        ");
        $stmt->execute([$userId, $lookbackStart]);
        $games = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (empty($games)) {
            return $empty;
        }

        $gameDates = [];
        foreach ($games as $g) {
            $gid = (int) ($g['id'] ?? 0);
            if ($gid > 0 && !empty($g['created_at'])) {
                $gameDates[$gid] = (string) $g['created_at'];
            }
        }
        $gameIds = array_keys($gameDates);
        if (empty($gameIds)) {
            return $empty;
        }

        $placeholders = implode(',', array_fill(0, count($gameIds), '?'));
        $pStmt = $pdo->prepare("
            SELECT ghp.game_history_id, ghp.user_id,
                   u.first_name, u.custom_name, u.photo_url, u.custom_avatar, u.is_bot
            FROM game_history_players ghp
            LEFT JOIN users u ON u.id = ghp.user_id
            WHERE ghp.game_history_id IN ($placeholders)
        ");
        $pStmt->execute($gameIds);
        $participantRows = $pStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $humanCoPlayersByGame = [];
        foreach ($participantRows as $row) {
            $gid = (int) ($row['game_history_id'] ?? 0);
            $uid = (int) ($row['user_id'] ?? 0);
            if ($gid <= 0 || $uid <= 0 || $uid === $userId) {
                continue;
            }
            $isBot = !empty($row['is_bot']);
            if ($isBot) {
                continue;
            }
            $humanCoPlayersByGame[$gid][$uid] = $row;
        }

        $weekCounts = [];
        $currentWeekCompanions = [];

        foreach ($gameDates as $gid => $createdAt) {
            if (empty($humanCoPlayersByGame[$gid])) {
                // Solo game or game only against bots: never counts toward company streak.
                continue;
            }
            try {
                $dt = new DateTimeImmutable($createdAt);
            } catch (Throwable $e) {
                continue;
            }
            $weekKey = $dt->format('o-W');
            $weekCounts[$weekKey] = ($weekCounts[$weekKey] ?? 0) + 1;

            if ($weekKey === $currentWeekKey) {
                foreach ($humanCoPlayersByGame[$gid] as $cid => $cRow) {
                    if (!isset($currentWeekCompanions[$cid])) {
                        $currentWeekCompanions[$cid] = [
                            'id' => (int) $cid,
                            'first_name' => $cRow['first_name'] ?? '',
                            'custom_name' => $cRow['custom_name'] ?? null,
                            'display_name' => companyStreakFormatUserName($cRow),
                            'photo_url' => $cRow['photo_url'] ?? null,
                            'custom_avatar' => $cRow['custom_avatar'] ?? null,
                            'games_this_week' => 0,
                        ];
                    }
                    $currentWeekCompanions[$cid]['games_this_week']++;
                }
            }
        }

        $weeklySocialGames = (int) ($weekCounts[$currentWeekKey] ?? 0);
        $currentWeekCompleted = $weeklySocialGames >= $weeklyGoal;

        // Count consecutive completed ISO weeks going backwards from previous week
        $prevStreak = 0;
        for ($w = 1; $w <= 16; $w++) {
            $wk = $currentMonday->modify("-{$w} weeks")->format('o-W');
            if ((int) ($weekCounts[$wk] ?? 0) >= $weeklyGoal) {
                $prevStreak++;
            } else {
                break;
            }
        }

        $companyWeekStreak = $currentWeekCompleted ? ($prevStreak + 1) : $prevStreak;

        $companions = array_values($currentWeekCompanions);
        usort($companions, static function (array $a, array $b): int {
            if ($b['games_this_week'] !== $a['games_this_week']) {
                return $b['games_this_week'] <=> $a['games_this_week'];
            }
            return $a['id'] <=> $b['id'];
        });
        $companions = array_slice($companions, 0, 4);
        if (function_exists('normalize_user_public_list')) {
            $companions = normalize_user_public_list($companions);
        }

        return [
            'weekly_social_games' => $weeklySocialGames,
            'weekly_goal' => $weeklyGoal,
            'company_week_streak' => $companyWeekStreak,
            'current_week_completed' => $currentWeekCompleted,
            'week_companions' => $companions,
        ];
    } catch (Throwable $e) {
        return $empty;
    }
}
