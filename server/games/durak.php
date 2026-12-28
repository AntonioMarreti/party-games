<?php

const DURAK_SCHEMA_VERSION = 2;
const DURAK_DECK_PROFILE_ID = 'durak_36';
const DURAK_DECK_PROFILE_52_ID = 'durak_52';
const DURAK_HAND_SIZE = 6;
const DURAK_MIN_PLAYERS = 2;
const DURAK_MAX_PLAYERS = 5;

if (isset($pdo) && $pdo instanceof PDO && isset($room) && is_array($room) && isset($room['id'])) {
    $GLOBALS['durak_start_context'] = [
        'pdo' => $pdo,
        'room_id' => (int) $room['id'],
    ];
}

function durakNormalizeDeckProfileId($profileId, bool $fallbackToDefault = false): string
{
    if (is_string($profileId) && in_array($profileId, [DURAK_DECK_PROFILE_ID, DURAK_DECK_PROFILE_52_ID], true)) {
        return $profileId;
    }

    if ($fallbackToDefault) {
        return DURAK_DECK_PROFILE_ID;
    }

    throw new InvalidArgumentException('Неподдерживаемый размер колоды');
}

function durakDeckProfileFromInput(array $data): string
{
    if (!array_key_exists('deck_profile_id', $data)) {
        return DURAK_DECK_PROFILE_ID;
    }

    return durakNormalizeDeckProfileId($data['deck_profile_id']);
}

function durakGetDeckProfile(string $profileId = DURAK_DECK_PROFILE_ID): array
{
    $profileId = durakNormalizeDeckProfileId($profileId);

    return [
        'id' => $profileId,
        'suits' => ['S', 'H', 'D', 'C'],
        'ranks' => $profileId === DURAK_DECK_PROFILE_52_ID
            ? ['2', '3', '4', '5', '6', '7', '8', '9', '10', 'J', 'Q', 'K', 'A']
            : ['6', '7', '8', '9', '10', 'J', 'Q', 'K', 'A'],
    ];
}

function durakBuildDeck(string $profileId = DURAK_DECK_PROFILE_ID): array
{
    $profile = durakGetDeckProfile($profileId);
    $deck = [];

    foreach ($profile['suits'] as $suit) {
        foreach ($profile['ranks'] as $rank) {
            $deck[] = $rank . $suit;
        }
    }

    return $deck;
}

function durakGetRoomPlayerOrder(PDO $pdo, int $roomId): array
{
    $stmt = $pdo->prepare("
        SELECT user_id
        FROM room_players
        WHERE room_id = ?
        ORDER BY id ASC
    ");
    $stmt->execute([$roomId]);

    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function durakGetRoomPlayerRoster(PDO $pdo, int $roomId): array
{
    $stmt = $pdo->prepare("
        SELECT user_id, COALESCE(is_bot, 0) AS is_bot, COALESCE(bot_difficulty, 'medium') AS bot_difficulty
        FROM room_players
        WHERE room_id = ?
        ORDER BY id ASC
    ");
    $stmt->execute([$roomId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function durakValidateLivePlayerRoster(array $roster): array
{
    $playerOrder = [];
    $humanCount = 0;

    foreach ($roster as $player) {
        $playerId = trim((string) ($player['user_id'] ?? ''));
        if ($playerId === '' || in_array($playerId, $playerOrder, true)) {
            continue;
        }
        $playerOrder[] = $playerId;
        if (empty($player['is_bot'])) {
            $humanCount++;
        }
    }

    $playerCount = count($playerOrder);
    if ($playerCount < DURAK_MIN_PLAYERS || $playerCount > DURAK_MAX_PLAYERS || $humanCount < 1) {
        throw new RuntimeException('Для Дурака нужно 2–5 участников и хотя бы один живой игрок');
    }

    return $playerOrder;
}

function durakBotDifficulty(string $difficulty): string
{
    return in_array($difficulty, ['easy', 'medium', 'hard'], true) ? $difficulty : 'medium';
}

function durakGetBotDifficultiesFromRoster(array $roster): array
{
    $difficulties = [];
    foreach ($roster as $player) {
        if (empty($player['is_bot'])) {
            continue;
        }

        $playerId = trim((string) ($player['user_id'] ?? ''));
        if ($playerId !== '') {
            $difficulties[$playerId] = durakBotDifficulty((string) ($player['bot_difficulty'] ?? 'medium'));
        }
    }

    return $difficulties;
}

function durakNormalizeBotDifficulties(array $playerOrder, array $botDifficulties): array
{
    $normalizedDifficulties = [];
    foreach ($botDifficulties as $playerId => $difficulty) {
        $playerId = trim((string) $playerId);
        if ($playerId !== '' && in_array($playerId, $playerOrder, true)) {
            $normalizedDifficulties[$playerId] = durakBotDifficulty((string) $difficulty);
        }
    }

    return $normalizedDifficulties;
}

function durakBuildSetupState(array $playerOrder, array $botDifficulties = []): array
{
    $playerOrder = array_values(array_map('strval', $playerOrder));
    $normalizedDifficulties = durakNormalizeBotDifficulties($playerOrder, $botDifficulties);

    return [
        'schema_version' => DURAK_SCHEMA_VERSION,
        'rules' => durakNormalizeRules(null),
        'phase' => 'setup',
        'deck_profile_id' => DURAK_DECK_PROFILE_ID,
        'player_order' => $playerOrder,
        'in_game_players' => $playerOrder,
        'bot_difficulties' => $normalizedDifficulties,
        'finish_order' => [],
        'rematch_requests' => [],
        'stats_recorded' => false,
        'started_at' => null,
        'last_bot_actions' => [],
        'hands' => [],
        'draw_pile' => [],
        'trump' => [
            'suit' => null,
            'card' => null,
        ],
        'table' => [],
        'discard' => [],
        'roles' => [
            'attacker_id' => null,
            'defender_id' => null,
        ],
        'trick_attacker_id' => null,
        'actor_id' => null,
        'passed_throwers' => [],
        'defender_mode' => 'defending',
        'attack_limit' => DURAK_HAND_SIZE,
        'result' => [
            'loser_id' => null,
            'reason' => null,
        ],
    ];
}

function durakBuildInitialState(
    array $playerOrder,
    string $profileId = DURAK_DECK_PROFILE_ID,
    array $rules = ['allow_throw_in' => true, 'allow_transfer' => false],
    array $botDifficulties = []
): array
{
    $playerOrder = array_values(array_map('strval', $playerOrder));
    $botDifficulties = durakNormalizeBotDifficulties($playerOrder, $botDifficulties);
    $profileId = durakNormalizeDeckProfileId($profileId);
    $playerCount = count($playerOrder);

    if ($playerCount < DURAK_MIN_PLAYERS || $playerCount > DURAK_MAX_PLAYERS) {
        throw new RuntimeException('Для Дурака нужно от 2 до 5 игроков');
    }

    $deck = durakBuildDeck($profileId);
    shuffle($deck);

    $hands = [];
    foreach ($playerOrder as $playerId) {
        $hands[$playerId] = array_splice($deck, 0, DURAK_HAND_SIZE);
    }

    $trumpCard = array_pop($deck);
    $trumpSuit = durakCardSuit($trumpCard);
    $deck[] = $trumpCard;

    $attackerId = durakFindFirstAttacker($hands, $playerOrder, $trumpSuit);
    $defenderId = durakNextInGamePlayer($playerOrder, $playerOrder, $attackerId);

    return [
        'schema_version' => DURAK_SCHEMA_VERSION,
        'rules' => durakNormalizeRules($rules),
        'phase' => 'attack',
        'deck_profile_id' => $profileId,
        'player_order' => $playerOrder,
        'in_game_players' => $playerOrder,
        'bot_difficulties' => $botDifficulties,
        'finish_order' => [],
        'rematch_requests' => [],
        'stats_recorded' => false,
        'started_at' => time(),
        'last_bot_actions' => [],
        'hands' => $hands,
        'draw_pile' => $deck,
        'trump' => [
            'suit' => $trumpSuit,
            'card' => $trumpCard,
        ],
        'table' => [],
        'discard' => [],
        'roles' => [
            'attacker_id' => $attackerId,
            'defender_id' => $defenderId,
        ],
        'trick_attacker_id' => $attackerId,
        'actor_id' => $attackerId,
        'passed_throwers' => [],
        'defender_mode' => 'defending',
        'attack_limit' => min(DURAK_HAND_SIZE, count($hands[$defenderId] ?? [])),
        'result' => [
            'loser_id' => null,
            'reason' => null,
        ],
    ];
}

function getInitialState()
{
    $context = $GLOBALS['durak_start_context'] ?? null;
    if (!is_array($context) || !isset($context['pdo'], $context['room_id']) || !($context['pdo'] instanceof PDO)) {
        throw new RuntimeException('Не удалось определить контекст запуска партии');
    }

    $roster = durakGetRoomPlayerRoster($context['pdo'], (int) $context['room_id']);
    $playerOrder = durakValidateLivePlayerRoster($roster);

    return durakBuildSetupState($playerOrder, durakGetBotDifficultiesFromRoster($roster));
}

function durakCreateInitialState(PDO $pdo, array $room, array $data = []): array
{
    $roomId = (int) ($room['id'] ?? 0);
    if ($roomId <= 0) {
        throw new RuntimeException('Комната не найдена');
    }

    $roster = durakGetRoomPlayerRoster($pdo, $roomId);
    return durakBuildSetupState(
        durakValidateLivePlayerRoster($roster),
        durakGetBotDifficultiesFromRoster($roster)
    );
}

function durakNormalizeBooleanValue($value, string $fieldName): bool
{
    if (is_bool($value)) {
        return $value;
    }

    if (is_int($value) && ($value === 0 || $value === 1)) {
        return $value === 1;
    }

    if (is_string($value)) {
        $normalized = strtolower(trim($value));
        if ($normalized === '1' || $normalized === 'true') {
            return true;
        }
        if ($normalized === '0' || $normalized === 'false') {
            return false;
        }
    }

    throw new InvalidArgumentException("Некорректное значение параметра {$fieldName}");
}

function durakRulesFromInput(array $data): array
{
    return [
        'allow_throw_in' => array_key_exists('allow_throw_in', $data)
            ? durakNormalizeBooleanValue($data['allow_throw_in'], 'allow_throw_in')
            : true,
        'allow_transfer' => array_key_exists('allow_transfer', $data)
            ? durakNormalizeBooleanValue($data['allow_transfer'], 'allow_transfer')
            : false,
    ];
}

function durakRulesFromRequiredInput(array $data): array
{
    foreach (['allow_throw_in', 'allow_transfer'] as $fieldName) {
        if (!array_key_exists($fieldName, $data)) {
            throw new InvalidArgumentException("Не указан параметр правил {$fieldName}");
        }
    }

    return [
        'allow_throw_in' => durakNormalizeBooleanValue($data['allow_throw_in'], 'allow_throw_in'),
        'allow_transfer' => durakNormalizeBooleanValue($data['allow_transfer'], 'allow_transfer'),
    ];
}

function durakNormalizeRules($rules): array
{
    $defaults = [
        'allow_throw_in' => true,
        'allow_transfer' => false,
    ];
    if (!is_array($rules)) {
        return $defaults;
    }

    foreach ($defaults as $fieldName => $defaultValue) {
        if (!array_key_exists($fieldName, $rules)) {
            continue;
        }
        try {
            $defaults[$fieldName] = durakNormalizeBooleanValue($rules[$fieldName], $fieldName);
        } catch (InvalidArgumentException $error) {
            $defaults[$fieldName] = $defaultValue;
        }
    }

    return $defaults;
}

function handleGameAction($pdo, $room, $user, $postData)
{
    $state = json_decode($room['game_state'] ?? '', true);
    if (!is_array($state)) {
        $state = getInitialState();
    }

    durakNormalizeState($state);

    $action = $postData['game_action'] ?? $postData['type'] ?? '';
    $userId = (string) ($user['id'] ?? '');

    $rematchActions = ['request_rematch', 'start_rematch', 'decline_rematch'];
    if (($state['phase'] ?? '') === 'finished') {
        if ($action === 'request_rematch') {
            return durakHandleRequestRematch($room, $state, $userId);
        }
        if ($action === 'start_rematch') {
            return durakHandleStartRematch($pdo, $room, $state);
        }
        if ($action === 'decline_rematch') {
            return durakHandleDeclineRematch($room, $state);
        }
        return durakError('Партия уже завершена');
    }

    if (in_array($action, $rematchActions, true)) {
        return durakError('Реванш доступен только после завершения партии');
    }

    if ($action === 'start_match') {
        return durakHandleStartMatch($pdo, $room, $state, $postData);
    }

    if (in_array($action, ['attack_card', 'defend_card', 'pass_throw_in', 'take_cards', 'transfer_card'], true)) {
        $state['last_bot_actions'] = [];
    }

    if ($action === 'attack_card') {
        return durakHandleAttackCard($state, $userId, (string) ($postData['card_id'] ?? ''));
    }

    if ($action === 'defend_card') {
        return durakHandleDefendCard(
            $state,
            $userId,
            (string) ($postData['attack_card_id'] ?? ''),
            (string) ($postData['card_id'] ?? '')
        );
    }

    if ($action === 'pass_throw_in') {
        return durakHandlePassThrowIn($state, $userId);
    }

    if ($action === 'take_cards') {
        return durakHandleTakeCards($state, $userId);
    }

    if ($action === 'transfer_card') {
        return durakHandleTransferCard($state, $userId, (string) ($postData['card_id'] ?? ''));
    }

    return durakError('Неизвестное действие');
}

function durakGetBotDifficulties(PDO $pdo, int $roomId): array
{
    $stmt = $pdo->prepare("
        SELECT user_id, COALESCE(bot_difficulty, 'medium') AS bot_difficulty
        FROM room_players
        WHERE room_id = ? AND COALESCE(is_bot, 0) = 1
        ORDER BY id ASC
    ");
    $stmt->execute([$roomId]);

    $difficulties = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $bot) {
        $botId = trim((string) ($bot['user_id'] ?? ''));
        if ($botId !== '') {
            $difficulties[$botId] = durakBotDifficulty((string) ($bot['bot_difficulty'] ?? 'medium'));
        }
    }

    return $difficulties;
}

function durakListLegalBotActions(array $state, string $botId): array
{
    durakNormalizeState($state);
    $botId = (string) $botId;
    if (($state['phase'] ?? '') === 'finished' || (string) ($state['actor_id'] ?? '') !== $botId) {
        return [];
    }

    $actions = [];
    $hand = array_values($state['hands'][$botId] ?? []);
    if (($state['phase'] ?? '') === 'attack') {
        foreach ($hand as $cardId) {
            $candidate = ['type' => 'attack_card', 'card_id' => (string) $cardId];
            $result = durakHandleAttackCard($state, $botId, $candidate['card_id']);
            if (($result['status'] ?? '') === 'ok') {
                $actions[] = $candidate;
            }
        }

        if (!empty($state['table'])) {
            $result = durakHandlePassThrowIn($state, $botId);
            if (($result['status'] ?? '') === 'ok') {
                $actions[] = ['type' => 'pass_throw_in'];
            }
        }
    } elseif (($state['phase'] ?? '') === 'defense') {
        foreach ($state['table'] as $pair) {
            $attackCardId = (string) ($pair['attack'] ?? '');
            if ($attackCardId === '' || !empty($pair['defend'])) {
                continue;
            }
            foreach ($hand as $cardId) {
                $candidate = [
                    'type' => 'defend_card',
                    'attack_card_id' => $attackCardId,
                    'card_id' => (string) $cardId,
                ];
                $result = durakHandleDefendCard(
                    $state,
                    $botId,
                    $candidate['attack_card_id'],
                    $candidate['card_id']
                );
                if (($result['status'] ?? '') === 'ok') {
                    $actions[] = $candidate;
                }
            }
        }

        $result = durakHandleTakeCards($state, $botId);
        if (($result['status'] ?? '') === 'ok') {
            $actions[] = ['type' => 'take_cards'];
        }

        foreach ($hand as $cardId) {
            $candidate = ['type' => 'transfer_card', 'card_id' => (string) $cardId];
            $result = durakHandleTransferCard($state, $botId, $candidate['card_id']);
            if (($result['status'] ?? '') === 'ok') {
                $actions[] = $candidate;
            }
        }
    }

    return $actions;
}

function durakBotCardCost(string $cardId, string $trumpSuit, ?string $attackCardId = null, int $drawCount = 24): int
{
    $rank = durakCardRankValue($cardId);
    $cost = $rank;
    $suit = durakCardSuit($cardId);
    if ($suit === $trumpSuit) {
        if ($drawCount === 0) {
            $cost += 14;
        } elseif ($drawCount <= 12) {
            $cost += 20;
        } else {
            $cost += 26;
        }
    }
    if ($attackCardId !== null && $suit === durakCardSuit($attackCardId)) {
        $cost -= 5;
    }

    return $cost;
}

function durakBotActionScore(array $state, array $action, string $difficulty): int
{
    $type = (string) ($action['type'] ?? '');
    $trumpSuit = (string) ($state['trump']['suit'] ?? '');
    $cardId = (string) ($action['card_id'] ?? '');
    $drawCount = count($state['draw_pile'] ?? []);
    $table = is_array($state['table'] ?? null) ? $state['table'] : [];
    $tableCardsCount = count(durakTableCards($state));
    $uncoveredCount = 0;
    foreach ($table as $pair) {
        if (!empty($pair['attack']) && empty($pair['defend'])) {
            $uncoveredCount++;
        }
    }
    $actorId = (string) ($state['actor_id'] ?? '');
    $actorHand = is_array($state['hands'][$actorId] ?? null) ? $state['hands'][$actorId] : [];
    $score = 1000;

    if ($type === 'attack_card') {
        $rank = durakCardRankValue($cardId);
        $isTrump = durakCardSuit($cardId) === $trumpSuit;
        $isThrowIn = !empty($table);
        $score = $rank;

        if ($isThrowIn) {
            if ($isTrump) {
                if ($drawCount > 0) {
                    $score += $difficulty === 'hard' ? 50 : 38;
                } else {
                    $score += count($actorHand) <= 3 ? 10 : 18;
                }
            } elseif ($drawCount > 0 && $rank >= 11) {
                // Don't throw away high face cards (J/Q/K/A) in early/mid game.
                $score += $difficulty === 'hard' ? 12 : 10;
            }
        } else {
            if ($isTrump) {
                if ($drawCount === 0) {
                    $score += 14;
                } else {
                    $score += $difficulty === 'hard' ? 48 : 30;
                }
            }
            $rankCount = 0;
            foreach ($actorHand as $handCardId) {
                if (durakCardRank($handCardId) === durakCardRank($cardId)) {
                    $rankCount++;
                }
            }
            if ($difficulty === 'hard') {
                $score -= $rankCount * 3;
                if ($drawCount <= 8) {
                    $score -= intdiv($rank, 2);
                }
            }
        }
    } elseif ($type === 'defend_card') {
        $attackCardId = (string) ($action['attack_card_id'] ?? '');
        $rank = durakCardRankValue($cardId);
        $isTrump = durakCardSuit($cardId) === $trumpSuit;
        $score = durakBotCardCost($cardId, $trumpSuit, $attackCardId, $drawCount);

        if ($isTrump && $drawCount > 12) {
            $attackRank = $attackCardId !== '' ? durakCardRankValue($attackCardId) : 0;
            if ($rank >= 13 && $attackRank <= 9 && $tableCardsCount <= 2) {
                // Early game: avoid burning King/Ace trump on a single low non-trump card.
                $score += 16;
            } elseif ($rank >= 12 && $uncoveredCount >= 2) {
                // Early game: avoid burning multiple high trumps on a multi-card attack.
                $score += 14;
            } elseif ($difficulty === 'hard' && $rank >= 11 && $uncoveredCount >= 2) {
                $score += 10;
            }
        }
    } elseif ($type === 'transfer_card') {
        $score = $difficulty === 'hard' ? 1 : 6;
        $score += $difficulty === 'hard' ? 0 : intdiv(durakCardRankValue($cardId), 2);
    } elseif ($type === 'pass_throw_in') {
        if ($drawCount === 0) {
            $score = $difficulty === 'hard' ? 28 : 26;
        } else {
            $score = $difficulty === 'hard' ? 13 : 14;
        }
    } elseif ($type === 'take_cards') {
        $base = $difficulty === 'hard' ? 48 : 44;
        $phaseBonus = $drawCount === 0 ? 18 : ($drawCount <= 12 ? 8 : 0);
        $score = $base + $phaseBonus + ($tableCardsCount * 4);
    }

    return $score;
}

function durakChooseBotAction(array $state, string $botId, string $difficulty = 'medium'): ?array
{
    $actions = durakListLegalBotActions($state, $botId);
    if (empty($actions)) {
        return null;
    }

    $difficulty = durakBotDifficulty($difficulty);
    if ($difficulty === 'easy') {
        $trumpSuit = (string) ($state['trump']['suit'] ?? '');
        $hasSimpleNonTrumpDefense = false;
        foreach ($actions as $candidate) {
            if (($candidate['type'] ?? '') === 'defend_card' && durakCardSuit((string) ($candidate['card_id'] ?? '')) !== $trumpSuit) {
                $hasSimpleNonTrumpDefense = true;
                break;
            }
        }
        if ($hasSimpleNonTrumpDefense) {
            $pool = array_values(array_filter(
                $actions,
                static fn(array $candidate): bool => ($candidate['type'] ?? '') !== 'take_cards'
            ));
            if (!empty($pool)) {
                return $pool[array_rand($pool)];
            }
        }
        return $actions[array_rand($actions)];
    }

    $scored = [];
    foreach ($actions as $index => $action) {
        $scored[] = [
            'score' => durakBotActionScore($state, $action, $difficulty),
            'index' => $index,
        ];
    }
    usort($scored, static function (array $left, array $right): int {
        return $left['score'] <=> $right['score'] ?: $left['index'] <=> $right['index'];
    });

    return $actions[$scored[0]['index']];
}

function durakApplyBotAction(array $state, string $botId, array $action): array
{
    switch ($action['type'] ?? '') {
        case 'attack_card':
            return durakHandleAttackCard($state, $botId, (string) ($action['card_id'] ?? ''));
        case 'defend_card':
            return durakHandleDefendCard(
                $state,
                $botId,
                (string) ($action['attack_card_id'] ?? ''),
                (string) ($action['card_id'] ?? '')
            );
        case 'pass_throw_in':
            return durakHandlePassThrowIn($state, $botId);
        case 'take_cards':
            return durakHandleTakeCards($state, $botId);
        case 'transfer_card':
            return durakHandleTransferCard($state, $botId, (string) ($action['card_id'] ?? ''));
        default:
            return durakError('Неизвестное действие бота');
    }
}

function durakBotStateSignature(array $state): string
{
    $normalizedHands = [];
    foreach ($state['hands'] ?? [] as $pid => $cards) {
        $copy = is_array($cards) ? array_values($cards) : [];
        sort($copy);
        $normalizedHands[(string) $pid] = $copy;
    }

    return serialize([
        $state['phase'] ?? null,
        $normalizedHands,
        $state['draw_pile'] ?? [],
        count($state['discard'] ?? []),
        $state['table'] ?? [],
        $state['roles'] ?? [],
        $state['trick_attacker_id'] ?? null,
        $state['actor_id'] ?? null,
        $state['passed_throwers'] ?? [],
        $state['defender_mode'] ?? null,
    ]);
}

function durakFindPendingBotAction(array $state, array $players): ?array
{
    $phase = (string) ($state['phase'] ?? '');
    if ($phase === '' || $phase === 'setup' || $phase === 'finished') {
        return null;
    }

    $actorId = (string) ($state['actor_id'] ?? '');
    if ($actorId === '') {
        return null;
    }

    $botDiff = null;
    foreach ($players as $p) {
        $pid = (string) ($p['id'] ?? $p['user_id'] ?? '');
        if ($pid === $actorId && !empty($p['is_bot'])) {
            $rawDiff = strtolower(trim((string) ($p['bot_difficulty'] ?? 'medium')));
            $botDiff = in_array($rawDiff, ['easy', 'medium', 'hard'], true) ? $rawDiff : 'medium';
            break;
        }
    }

    if ($botDiff === null) {
        $stateBotDiffs = is_array($state['bot_difficulties'] ?? null) ? $state['bot_difficulties'] : [];
        if (array_key_exists($actorId, $stateBotDiffs)) {
            $rawDiff = strtolower(trim((string) $stateBotDiffs[$actorId]));
            $botDiff = in_array($rawDiff, ['easy', 'medium', 'hard'], true) ? $rawDiff : 'medium';
        }
    }

    if ($botDiff === null) {
        return null;
    }

    return [
        'bot_user_id' => $actorId,
        'difficulty' => $botDiff,
        'delay_ms' => 1100,
    ];
}

function durakAdvanceSingleBotStep($pdo, array $room, array $state, array $options = []): array
{
    durakNormalizeState($state);
    $phase = (string) ($state['phase'] ?? '');
    if ($phase === '' || $phase === 'setup' || $phase === 'finished') {
        return ['status' => 'ok', 'changed' => false, 'acted' => false, 'state' => $state];
    }

    $players = is_array($options['players'] ?? null) ? $options['players'] : [];
    $pending = durakFindPendingBotAction($state, $players);
    if ($pending === null) {
        $roomId = (int) ($room['id'] ?? 0);
        if ($pdo instanceof PDO && $roomId > 0) {
            $dbDiffs = durakGetBotDifficulties($pdo, $roomId);
            $actorId = (string) ($state['actor_id'] ?? '');
            if ($actorId !== '' && array_key_exists($actorId, $dbDiffs)) {
                $pending = [
                    'bot_user_id' => $actorId,
                    'difficulty' => $dbDiffs[$actorId],
                    'delay_ms' => 1100,
                ];
            }
        }
    }

    if ($pending === null) {
        return ['status' => 'ok', 'changed' => false, 'acted' => false, 'state' => $state];
    }

    $actorId = (string) $pending['bot_user_id'];
    $difficulty = (string) $pending['difficulty'];
    $beforeSig = durakBotStateSignature($state);
    $beforeDrawCount = count($state['draw_pile'] ?? []);
    $beforeDiscardCount = count($state['discard'] ?? []);
    $beforeActiveCount = count($state['in_game_players'] ?? []);
    $wasOpeningAttack = empty($state['table']);
    $stepsWithoutProgress = (int) ($state['bot_no_progress_steps'] ?? 0);

    $action = durakChooseBotAction($state, $actorId, $difficulty);
    if ($action === null) {
        return ['status' => 'error', 'changed' => false, 'acted' => false, 'state' => $state, 'message' => 'У бота нет допустимого хода'];
    }

    if ($stepsWithoutProgress >= 48 && ($action['type'] ?? '') === 'take_cards') {
        $defendCandidates = array_values(array_filter(
            durakListLegalBotActions($state, $actorId),
            static fn(array $candidate): bool => ($candidate['type'] ?? '') === 'defend_card'
        ));
        if (!empty($defendCandidates)) {
            $action = $defendCandidates[0];
        }
    }

    $result = durakApplyBotAction($state, $actorId, $action);
    if (($result['status'] ?? '') !== 'ok' || !isset($result['state'])) {
        return ['status' => 'error', 'changed' => false, 'acted' => false, 'state' => $state, 'message' => 'Ход бота отклонён правилами игры'];
    }

    $state = $result['state'];
    durakNormalizeState($state);
    if (durakBotStateSignature($state) === $beforeSig) {
        return ['status' => 'error', 'changed' => false, 'acted' => false, 'state' => $state, 'message' => 'Ход бота не изменил состояние партии'];
    }

    $executedType = (string) ($action['type'] ?? '');
    $trickCompleted = !$wasOpeningAttack && empty($state['table']);
    if ($trickCompleted) {
        $state['last_bot_actions'] = [];
    } else {
        $event = [
            'player_id' => $actorId,
            'type' => ($executedType === 'attack_card' && $wasOpeningAttack) ? 'open_attack' : $executedType,
            'card_id' => isset($action['card_id']) ? (string) $action['card_id'] : null,
            'attack_card_id' => isset($action['attack_card_id']) ? (string) $action['attack_card_id'] : null,
        ];
        $recentEvents = is_array($state['last_bot_actions'] ?? null) ? $state['last_bot_actions'] : [];
        $recentEvents[] = $event;
        $state['last_bot_actions'] = array_slice($recentEvents, -4);
    }

    if (
        count($state['draw_pile'] ?? []) < $beforeDrawCount
        || count($state['discard'] ?? []) > $beforeDiscardCount
        || count($state['in_game_players'] ?? []) < $beforeActiveCount
    ) {
        $state['bot_no_progress_steps'] = 0;
    } else {
        $state['bot_no_progress_steps'] = $stepsWithoutProgress + 1;
    }

    if (($state['phase'] ?? '') === 'finished' && empty($state['stats_recorded']) && is_object($pdo) && !empty($room['id'])) {
        require_once __DIR__ . '/../actions/stats.php';
        if (function_exists('recordGameStats')) {
            $playersData = durakBuildResultPlayersData($state);
            $startedAt = (int) ($state['started_at'] ?? 0);
            $duration = $startedAt > 0 ? max(0, time() - $startedAt) : 0;
            recordGameStats($pdo, $room, $playersData, $duration);
            $state['stats_recorded'] = true;
        }
    }

    return ['status' => 'ok', 'changed' => true, 'acted' => true, 'state' => $state];
}

function durakAdvanceBots(?PDO $pdo, array $room, array $state): array
{
    durakNormalizeState($state);
    $botDifficulties = is_array($state['bot_difficulties'] ?? null) ? $state['bot_difficulties'] : [];
    $roomId = (int) ($room['id'] ?? 0);
    if ($pdo instanceof PDO && $roomId > 0) {
        $botDifficulties = durakGetBotDifficulties($pdo, $roomId);
    }

    $visitedStates = [];
    $stepsWithoutProgress = 0;
    $botEvents = [];
    $maxSteps = max(1024, count($state['player_order'] ?? []) * 256);
    for ($step = 0; $step < $maxSteps; $step++) {
        if (($state['phase'] ?? '') === 'finished') {
            if (!empty($botEvents)) {
                $state['last_bot_actions'] = array_slice($botEvents, -6);
            }
            return ['status' => 'ok', 'state' => $state];
        }

        $actorId = (string) ($state['actor_id'] ?? '');
        if ($actorId === '' || !array_key_exists($actorId, $botDifficulties)) {
            if (!empty($botEvents)) {
                $state['last_bot_actions'] = array_slice($botEvents, -6);
            }
            return ['status' => 'ok', 'state' => $state];
        }

        $beforeSig = durakBotStateSignature($state);
        $beforeDrawCount = count($state['draw_pile'] ?? []);
        $beforeDiscardCount = count($state['discard'] ?? []);
        $beforeActiveCount = count($state['in_game_players'] ?? []);
        $wasOpeningAttack = empty($state['table']);
        $visitedStates[$beforeSig] = true;

        $difficulty = $botDifficulties[$actorId];
        $action = durakChooseBotAction($state, $actorId, $difficulty);
        if ($action === null) {
            return durakError('У бота нет допустимого хода');
        }

        if ($stepsWithoutProgress >= 48 && ($action['type'] ?? '') === 'take_cards') {
            $defendCandidates = array_values(array_filter(
                durakListLegalBotActions($state, $actorId),
                static fn(array $candidate): bool => ($candidate['type'] ?? '') === 'defend_card'
            ));
            if (!empty($defendCandidates)) {
                $action = $defendCandidates[0];
            }
        }

        $executedAction = $action;
        $result = durakApplyBotAction($state, $actorId, $action);
        if (($result['status'] ?? '') === 'ok' && isset($result['state'])) {
            $candidateState = $result['state'];
            durakNormalizeState($candidateState);
            if (isset($visitedStates[durakBotStateSignature($candidateState)])) {
                foreach (durakListLegalBotActions($state, $actorId) as $altAction) {
                    $altResult = durakApplyBotAction($state, $actorId, $altAction);
                    if (($altResult['status'] ?? '') !== 'ok' || !isset($altResult['state'])) {
                        continue;
                    }
                    $altState = $altResult['state'];
                    durakNormalizeState($altState);
                    if (!isset($visitedStates[durakBotStateSignature($altState)])) {
                        $result = ['status' => 'ok', 'state' => $altState];
                        $executedAction = $altAction;
                        break;
                    }
                }
            }
        }
        if (($result['status'] ?? '') !== 'ok' || !isset($result['state'])) {
            return durakError('Ход бота отклонён правилами игры');
        }
        $state = $result['state'];
        durakNormalizeState($state);
        if (durakBotStateSignature($state) === $beforeSig) {
            return durakError('Ход бота не изменил состояние партии');
        }

        $executedType = (string) ($executedAction['type'] ?? '');
        $trickCompleted = !$wasOpeningAttack && empty($state['table']);
        if ($trickCompleted) {
            $botEvents = [];
            $state['last_bot_actions'] = [];
        } else {
            $botEvents[] = [
                'player_id' => $actorId,
                'type' => ($executedType === 'attack_card' && $wasOpeningAttack) ? 'open_attack' : $executedType,
                'card_id' => isset($executedAction['card_id']) ? (string) $executedAction['card_id'] : null,
                'attack_card_id' => isset($executedAction['attack_card_id']) ? (string) $executedAction['attack_card_id'] : null,
            ];
        }

        if (
            count($state['draw_pile'] ?? []) < $beforeDrawCount
            || count($state['discard'] ?? []) > $beforeDiscardCount
            || count($state['in_game_players'] ?? []) < $beforeActiveCount
        ) {
            $stepsWithoutProgress = 0;
        } else {
            $stepsWithoutProgress++;
        }
    }

    return durakError('Превышен лимит ходов бота');
}

function durakHandleStartMatch(PDO $pdo, array $room, array $state, array $postData): array
{
    if (($state['phase'] ?? '') !== 'setup') {
        return durakError('Партия уже запущена');
    }
    if (empty($room['is_host'])) {
        return durakError('Начать партию может только хост');
    }

    $roomId = (int) ($room['id'] ?? 0);
    if ($roomId <= 0) {
        return durakError('Комната не найдена');
    }

    try {
        $profileId = durakDeckProfileFromInput($postData);
        $rules = durakRulesFromRequiredInput($postData);
        $roster = durakGetRoomPlayerRoster($pdo, $roomId);
        $playerOrder = durakValidateLivePlayerRoster($roster);
        $matchState = durakBuildInitialState(
            $playerOrder,
            $profileId,
            $rules,
            durakGetBotDifficultiesFromRoster($roster)
        );
    } catch (InvalidArgumentException | RuntimeException $error) {
        return durakError($error->getMessage());
    }

    return ['status' => 'ok', 'state' => $matchState];
}

function durakHandleRequestRematch(array $room, array $state, string $userId): array
{
    if (($state['phase'] ?? '') !== 'finished') {
        return durakError('Реванш доступен только после завершения партии');
    }
    if (empty($userId) || !in_array($userId, $state['player_order'] ?? [], true)) {
        return durakError('Предложить реванш могут только участники партии');
    }
    if (!empty($room['is_host'])) {
        return durakError('Хост может сразу запустить реванш');
    }

    if (!in_array($userId, $state['rematch_requests'] ?? [], true)) {
        $state['rematch_requests'][] = $userId;
    }

    return ['status' => 'ok', 'state' => $state];
}

function durakHandleStartRematch(PDO $pdo, array $room, array $state): array
{
    if (($state['phase'] ?? '') !== 'finished') {
        return durakError('Реванш доступен только после завершения партии');
    }
    if (empty($room['is_host'])) {
        return durakError('Запустить реванш может только хост');
    }

    $roomId = (int) ($room['id'] ?? 0);
    if ($roomId <= 0) {
        return durakError('Комната не найдена');
    }

    try {
        $profileId = durakNormalizeDeckProfileId($state['deck_profile_id'] ?? null);
        $rules = durakNormalizeRules($state['rules'] ?? null);
        $roster = durakGetRoomPlayerRoster($pdo, $roomId);
        $playerOrder = durakValidateLivePlayerRoster($roster);
        $matchState = durakBuildInitialState(
            $playerOrder,
            $profileId,
            $rules,
            durakGetBotDifficultiesFromRoster($roster)
        );
    } catch (InvalidArgumentException | RuntimeException $error) {
        return durakError($error->getMessage());
    }

    return ['status' => 'ok', 'state' => $matchState];
}

function durakHandleDeclineRematch(array $room, array $state): array
{
    if (($state['phase'] ?? '') !== 'finished') {
        return durakError('Реванш доступен только после завершения партии');
    }
    if (empty($room['is_host'])) {
        return durakError('Отклонить реванш может только хост');
    }

    $state['rematch_requests'] = [];

    return ['status' => 'ok', 'state' => $state];
}

function durakBuildPlayerProjection(array $state, $viewerId): array
{
    $viewerId = (string) $viewerId;
    $hands = is_array($state['hands'] ?? null) ? $state['hands'] : [];
    $opponentHands = [];

    foreach ($hands as $playerId => $cards) {
        $playerId = (string) $playerId;
        if ($playerId === $viewerId) {
            continue;
        }

        $opponentHands[] = [
            'player_id' => $playerId,
            'count' => is_array($cards) ? count($cards) : 0,
        ];
    }

    return [
        'schema_version' => DURAK_SCHEMA_VERSION,
        'rules' => durakNormalizeRules($state['rules'] ?? null),
        'phase' => $state['phase'] ?? 'attack',
        'deck_profile_id' => durakNormalizeDeckProfileId($state['deck_profile_id'] ?? null, true),
        'player_order' => $state['player_order'] ?? [],
        'in_game_players' => $state['in_game_players'] ?? [],
        'finish_order' => $state['finish_order'] ?? [],
        'rematch_requests' => $state['rematch_requests'] ?? [],
        'my_hand' => array_values($hands[$viewerId] ?? []),
        'opponent_hands' => $opponentHands,
        'draw_count' => count($state['draw_pile'] ?? []),
        'trump' => $state['trump'] ?? ['suit' => null, 'card' => null],
        'table' => $state['table'] ?? [],
        'discard_count' => count($state['discard'] ?? []),
        'roles' => $state['roles'] ?? ['attacker_id' => null, 'defender_id' => null],
        'trick_attacker_id' => $state['trick_attacker_id'] ?? ($state['roles']['attacker_id'] ?? null),
        'actor_id' => $state['actor_id'] ?? null,
        'passed_throwers' => $state['passed_throwers'] ?? [],
        'defender_mode' => $state['defender_mode'] ?? 'defending',
        'attack_limit' => (int) ($state['attack_limit'] ?? DURAK_HAND_SIZE),
        'last_bot_actions' => array_values(is_array($state['last_bot_actions'] ?? null) ? $state['last_bot_actions'] : []),
        'result' => $state['result'] ?? ['loser_id' => null, 'reason' => null],
    ];
}

function durakBuildResultPlayersData(array $state): array
{
    $playerOrder = [];
    foreach (is_array($state['player_order'] ?? null) ? $state['player_order'] : [] as $playerId) {
        $playerId = trim((string) $playerId);
        if ($playerId !== '' && !in_array($playerId, $playerOrder, true)) {
            $playerOrder[] = $playerId;
        }
    }

    $loserId = trim((string) ($state['result']['loser_id'] ?? ''));

    $rankedPlayerIds = [];
    foreach (is_array($state['finish_order'] ?? null) ? $state['finish_order'] : [] as $playerId) {
        $playerId = trim((string) $playerId);
        if ($playerId === '' || $playerId === $loserId) {
            continue;
        }
        if (in_array($playerId, $playerOrder, true) && !in_array($playerId, $rankedPlayerIds, true)) {
            $rankedPlayerIds[] = $playerId;
        }
    }

    foreach ($playerOrder as $playerId) {
        if ($playerId === $loserId) {
            continue;
        }
        if (!in_array($playerId, $rankedPlayerIds, true)) {
            $rankedPlayerIds[] = $playerId;
        }
    }

    if ($loserId !== '' && in_array($loserId, $playerOrder, true) && !in_array($loserId, $rankedPlayerIds, true)) {
        $rankedPlayerIds[] = $loserId;
    }

    $loserRank = max(2, count($rankedPlayerIds));
    $playersData = [];
    foreach ($rankedPlayerIds as $playerId) {
        $isLoser = ($loserId !== '' && $playerId === $loserId);
        $playersData[] = [
            'user_id' => (int) $playerId,
            'rank' => $isLoser ? $loserRank : 1,
            'score' => 0,
        ];
    }

    return $playersData;
}

function durakHandleAttackCard(array $state, string $userId, string $cardId): array
{
    durakNormalizeState($state);

    if (($state['phase'] ?? '') !== 'attack') {
        return durakError('Сейчас нельзя ходить в атаку');
    }
    if ((string) ($state['actor_id'] ?? '') !== $userId) {
        return durakError('Сейчас ход другого игрока');
    }
    if (!durakHandHasCard($state, $userId, $cardId)) {
        return durakError('Этой карты нет у тебя в руке');
    }

    $defenderId = (string) ($state['roles']['defender_id'] ?? '');
    $attackerId = (string) ($state['roles']['attacker_id'] ?? '');
    $isOpeningAttack = count($state['table'] ?? []) === 0;

    if ($userId === $defenderId) {
        return durakError('Защищающийся не может подкидывать карты');
    }
    if ($isOpeningAttack && $userId !== $attackerId) {
        return durakError('Открывать взятку может только атакующий');
    }
    if (!$isOpeningAttack && in_array($userId, $state['passed_throwers'] ?? [], true)) {
        return durakError('Ты уже спасовал в этом круге подкидывания');
    }
    if (!$isOpeningAttack && ($state['rules']['allow_throw_in'] ?? true) !== true) {
        return durakError('Подкидывание отключено правилами партии');
    }
    if (!$isOpeningAttack && !durakCardRankIsOnTable($state, $cardId)) {
        return durakError('Подкидывать можно только карты достоинства, которое уже есть на столе');
    }
    if (durakAttackCount($state) >= (int) ($state['attack_limit'] ?? DURAK_HAND_SIZE)) {
        return durakError('Достигнут лимит карт для атаки');
    }

    if ($isOpeningAttack) {
        $state['trick_attacker_id'] = $userId;
    }

    durakRemoveCardFromHand($state, $userId, $cardId);
    durakRecordPlayerFinishedIfDeckEmpty($state, $userId);
    $state['table'][] = [
        'attack' => $cardId,
        'defend' => null,
    ];

    if (($state['defender_mode'] ?? 'defending') === 'taking') {
        if (durakIsEligibleThrower($state, $userId)) {
            $state['phase'] = 'attack';
            $state['actor_id'] = $userId;
        } else {
            durakSetNextThrowerOrComplete($state, $userId, true);
        }
    } else {
        $state['phase'] = 'defense';
        $state['actor_id'] = $defenderId;
    }

    return ['status' => 'ok', 'state' => $state];
}

function durakHandleDefendCard(array $state, string $userId, string $attackCardId, string $defenseCardId): array
{
    durakNormalizeState($state);

    if (($state['phase'] ?? '') !== 'defense') {
        return durakError('Сейчас не фаза защиты');
    }
    if ((string) ($state['actor_id'] ?? '') !== $userId) {
        return durakError('Сейчас ход другого игрока');
    }
    if ((string) ($state['roles']['defender_id'] ?? '') !== $userId) {
        return durakError('Отбиваться может только защищающийся');
    }
    if (($state['defender_mode'] ?? 'defending') !== 'defending') {
        return durakError('Защищающийся уже берёт карты');
    }
    if (!durakHandHasCard($state, $userId, $defenseCardId)) {
        return durakError('Этой карты нет у тебя в руке');
    }

    $tableIndex = durakFindUncoveredAttackIndex($state, $attackCardId);
    if ($tableIndex === null) {
        return durakError('Эта карта атаки уже побита или её нет на столе');
    }

    $trumpSuit = (string) ($state['trump']['suit'] ?? '');
    if (!durakCanBeat($defenseCardId, $attackCardId, $trumpSuit)) {
        return durakError('Выбранная карта не может побить эту карту атаки');
    }

    $defenseRankWasOnTable = durakCardRankIsOnTable($state, $defenseCardId);
    durakRemoveCardFromHand($state, $userId, $defenseCardId);
    durakRecordPlayerFinishedIfDeckEmpty($state, $userId);
    $state['table'][$tableIndex]['defend'] = $defenseCardId;
    if (!$defenseRankWasOnTable) {
        $state['passed_throwers'] = [];
    }

    if (durakAllAttacksCovered($state)) {
        if (($state['rules']['allow_throw_in'] ?? true) === true) {
            durakSetNextThrowerOrComplete($state, null, false);
        } else {
            durakCompleteTrick($state, false);
        }
    } else {
        $state['phase'] = 'defense';
        $state['actor_id'] = $userId;
    }

    return ['status' => 'ok', 'state' => $state];
}

function durakHandlePassThrowIn(array $state, string $userId): array
{
    durakNormalizeState($state);

    if (($state['rules']['allow_throw_in'] ?? true) !== true) {
        return durakError('Подкидывание отключено правилами партии');
    }
    if (($state['phase'] ?? '') !== 'attack') {
        return durakError('Сейчас нельзя спасовать');
    }
    if ((string) ($state['actor_id'] ?? '') !== $userId) {
        return durakError('Сейчас ход другого игрока');
    }
    if (count($state['table'] ?? []) === 0) {
        return durakError('Открывающий атаку не может пропустить ход');
    }
    if ((string) ($state['roles']['defender_id'] ?? '') === $userId) {
        return durakError('Защищающийся не может пасовать вместо подкидывающих');
    }
    if (!durakAllAttacksCovered($state) && ($state['defender_mode'] ?? 'defending') !== 'taking') {
        return durakError('Сначала защищающийся должен ответить на открытые карты');
    }

    if (!in_array($userId, $state['passed_throwers'] ?? [], true)) {
        $state['passed_throwers'][] = $userId;
    }

    durakSetNextThrowerOrComplete($state, $userId, ($state['defender_mode'] ?? 'defending') === 'taking');

    return ['status' => 'ok', 'state' => $state];
}

function durakHandleTakeCards(array $state, string $userId): array
{
    durakNormalizeState($state);

    if (($state['phase'] ?? '') !== 'defense') {
        return durakError('Сейчас нельзя взять карты');
    }
    if ((string) ($state['actor_id'] ?? '') !== $userId) {
        return durakError('Сейчас ход другого игрока');
    }
    if ((string) ($state['roles']['defender_id'] ?? '') !== $userId) {
        return durakError('Взять карты может только защищающийся');
    }
    if (($state['defender_mode'] ?? 'defending') !== 'defending') {
        return durakError('Защищающийся уже берёт карты');
    }

    $state['defender_mode'] = 'taking';
    $state['passed_throwers'] = [];
    if (($state['rules']['allow_throw_in'] ?? true) === true) {
        durakSetNextThrowerOrComplete($state, null, true);
    } else {
        durakCompleteTrick($state, true);
    }

    return ['status' => 'ok', 'state' => $state];
}

function durakHandleTransferCard(array $state, string $userId, string $cardId): array
{
    durakNormalizeState($state);

    if (($state['rules']['allow_transfer'] ?? false) !== true) {
        return durakError('Перевод отключён правилами партии');
    }
    if (($state['phase'] ?? '') !== 'defense') {
        return durakError('Сейчас нельзя перевести атаку');
    }
    if ((string) ($state['actor_id'] ?? '') !== $userId) {
        return durakError('Сейчас ход другого игрока');
    }
    if ((string) ($state['roles']['defender_id'] ?? '') !== $userId) {
        return durakError('Перевести атаку может только защищающийся');
    }
    if (($state['defender_mode'] ?? 'defending') !== 'defending') {
        return durakError('Защищающийся уже берёт карты');
    }

    $table = $state['table'] ?? [];
    if (empty($table)) {
        return durakError('На столе нет карт для перевода');
    }
    foreach ($table as $pair) {
        if (!empty($pair['defend'])) {
            return durakError('Нельзя переводить после того, как начата защита');
        }
    }

    if (!durakHandHasCard($state, $userId, $cardId)) {
        return durakError('Этой карты нет у тебя в руке');
    }

    $transferRank = durakCardRank($cardId);
    foreach ($table as $pair) {
        $attackCardId = (string) ($pair['attack'] ?? '');
        if ($attackCardId === '' || durakCardRank($attackCardId) !== $transferRank) {
            return durakError('Для перевода ранг карты должен совпадать со всеми картами атаки');
        }
    }

    $transferCandidates = durakActiveTrickPlayers($state, $userId);
    if (count($transferCandidates) < 2) {
        return durakError('Нет активного игрока, которому можно перевести атаку');
    }
    $nextDefenderId = durakNextInGamePlayer(
        $state['player_order'] ?? [],
        $transferCandidates,
        $userId
    );
    if ($nextDefenderId === $userId || !in_array($nextDefenderId, $transferCandidates, true)) {
        return durakError('Нет активного игрока, которому можно перевести атаку');
    }

    $attackCount = durakAttackCount($state) + 1;
    $newDefenderHandCount = count($state['hands'][$nextDefenderId] ?? []);
    if ($attackCount > DURAK_HAND_SIZE) {
        return durakError('Достигнут лимит карт для атаки');
    }
    if ($attackCount > $newDefenderHandCount) {
        return durakError('У следующего игрока недостаточно карт для перевода');
    }

    if (empty($state['trick_attacker_id'])) {
        $state['trick_attacker_id'] = (string) ($state['roles']['attacker_id'] ?? $userId);
    }

    durakRemoveCardFromHand($state, $userId, $cardId);
    durakRecordPlayerFinishedIfDeckEmpty($state, $userId);
    $state['table'][] = [
        'attack' => $cardId,
        'defend' => null,
    ];
    $state['roles'] = [
        'attacker_id' => $userId,
        'defender_id' => $nextDefenderId,
    ];
    $state['actor_id'] = $nextDefenderId;
    $state['phase'] = 'defense';
    $state['defender_mode'] = 'defending';
    $state['attack_limit'] = min(DURAK_HAND_SIZE, $newDefenderHandCount);
    $state['passed_throwers'] = [];

    return ['status' => 'ok', 'state' => $state];
}

function durakSetNextThrowerOrComplete(array &$state, ?string $afterPlayerId, bool $defenderTakes): void
{
    if (durakAttackCount($state) >= (int) ($state['attack_limit'] ?? DURAK_HAND_SIZE)) {
        durakCompleteTrick($state, $defenderTakes);
        return;
    }

    $nextThrower = durakFindNextThrower($state, $afterPlayerId);
    if ($nextThrower === null) {
        durakCompleteTrick($state, $defenderTakes);
        return;
    }

    $state['phase'] = 'attack';
    $state['actor_id'] = $nextThrower;
}

function durakCompleteTrick(array &$state, bool $defenderTakes): void
{
    durakNormalizeState($state);

    $oldAttackerId = (string) ($state['roles']['attacker_id'] ?? '');
    $trickAttackerId = (string) ($state['trick_attacker_id'] ?? '');
    if ($trickAttackerId === '') {
        $trickAttackerId = $oldAttackerId;
    }
    $oldDefenderId = (string) ($state['roles']['defender_id'] ?? '');
    $tableCards = durakTableCards($state);

    if ($defenderTakes) {
        foreach ($tableCards as $cardId) {
            $state['hands'][$oldDefenderId][] = $cardId;
        }
        if (!empty($state['hands'][$oldDefenderId])) {
            $state['finish_order'] = array_values(array_filter(
                $state['finish_order'],
                static fn($pid) => (string) $pid !== $oldDefenderId
            ));
        }
        $nextAttackerSeed = durakNextInGamePlayer($state['player_order'], $state['in_game_players'], $oldDefenderId);
    } else {
        $state['discard'] = array_values(array_merge($state['discard'] ?? [], $tableCards));
        $nextAttackerSeed = $oldDefenderId;
    }

    $state['table'] = [];
    $state['passed_throwers'] = [];
    $state['defender_mode'] = 'defending';
    $state['last_bot_actions'] = [];

    $drawOrder = durakRefillHands($state, $trickAttackerId, $oldDefenderId);
    durakUpdateFinishedPlayers($state, $drawOrder);

    if (durakMaybeFinishGame($state)) {
        $state['trick_attacker_id'] = null;
        return;
    }

    $attackerId = durakFirstInGameAtOrAfter($state['player_order'], $state['in_game_players'], $nextAttackerSeed);
    $defenderId = durakNextInGamePlayer($state['player_order'], $state['in_game_players'], $attackerId);

    $state['phase'] = 'attack';
    $state['roles'] = [
        'attacker_id' => $attackerId,
        'defender_id' => $defenderId,
    ];
    $state['trick_attacker_id'] = $attackerId;
    $state['actor_id'] = $attackerId;
    $state['attack_limit'] = min(DURAK_HAND_SIZE, count($state['hands'][$defenderId] ?? []));
}

function durakRefillHands(array &$state, string $startPlayerId, string $defenderId = ''): array
{
    $clockwiseOrder = durakPlayerOrderFrom($state['player_order'], $state['in_game_players'], $startPlayerId);
    $defenderId = (string) $defenderId;

    $drawOrder = [];
    $includeDefenderLast = false;
    foreach ($clockwiseOrder as $playerId) {
        if ($defenderId !== '' && (string) $playerId === $defenderId) {
            $includeDefenderLast = true;
            continue;
        }
        $drawOrder[] = (string) $playerId;
    }
    if ($includeDefenderLast) {
        $drawOrder[] = $defenderId;
    }

    foreach ($drawOrder as $playerId) {
        while (count($state['hands'][$playerId] ?? []) < DURAK_HAND_SIZE && !empty($state['draw_pile'])) {
            $state['hands'][$playerId][] = array_shift($state['draw_pile']);
        }
    }

    return $drawOrder;
}

function durakRecordPlayerFinishedIfDeckEmpty(array &$state, string $playerId): void
{
    if (!empty($state['draw_pile'])) {
        return;
    }
    $playerId = (string) $playerId;
    if ($playerId === '' || !empty($state['hands'][$playerId])) {
        return;
    }
    if (!in_array($playerId, $state['finish_order'] ?? [], true)) {
        $state['finish_order'][] = $playerId;
    }
}

function durakActiveTrickPlayers(array $state, string $includePlayerId = ''): array
{
    $inGamePlayers = array_values(array_map('strval', $state['in_game_players'] ?? []));
    if (!empty($state['draw_pile'])) {
        return $inGamePlayers;
    }

    $includePlayerId = (string) $includePlayerId;
    return array_values(array_filter($inGamePlayers, static function (string $playerId) use ($state, $includePlayerId): bool {
        if ($includePlayerId !== '' && $playerId === $includePlayerId) {
            return true;
        }
        return !empty($state['hands'][$playerId]);
    }));
}

function durakUpdateFinishedPlayers(array &$state, array $preferredOrder = []): void
{
    $state['finish_order'] = array_values(array_filter(
        $state['finish_order'] ?? [],
        static fn($playerId) => empty($state['hands'][(string) $playerId])
    ));

    if (!empty($state['draw_pile'])) {
        return;
    }

    $candidates = [];
    foreach (array_merge($preferredOrder, $state['in_game_players'] ?? []) as $playerId) {
        $playerId = (string) $playerId;
        if ($playerId !== '' && !in_array($playerId, $candidates, true)) {
            $candidates[] = $playerId;
        }
    }

    $inGameLookup = array_fill_keys(array_map('strval', $state['in_game_players'] ?? []), true);
    foreach ($candidates as $playerId) {
        if (!isset($inGameLookup[$playerId])) {
            continue;
        }
        if (!empty($state['hands'][$playerId])) {
            continue;
        }
        if (!in_array($playerId, $state['finish_order'], true)) {
            $state['finish_order'][] = $playerId;
        }
    }

    $state['in_game_players'] = array_values(array_filter($state['in_game_players'], function ($playerId) use ($state) {
        return !empty($state['hands'][(string) $playerId]);
    }));
}

function durakMaybeFinishGame(array &$state): bool
{
    $playersWithCards = [];
    foreach ($state['in_game_players'] as $playerId) {
        $playerId = (string) $playerId;
        if (!empty($state['hands'][$playerId])) {
            $playersWithCards[] = $playerId;
        }
    }

    if (count($playersWithCards) === 0) {
        $state['phase'] = 'finished';
        $state['actor_id'] = null;
        $state['result'] = [
            'loser_id' => null,
            'reason' => 'all_finished',
        ];
        return true;
    }

    if (count($playersWithCards) === 1 && empty($state['draw_pile'])) {
        $state['phase'] = 'finished';
        $state['actor_id'] = null;
        $state['result'] = [
            'loser_id' => $playersWithCards[0],
            'reason' => 'last_player_with_cards',
        ];
        return true;
    }

    return false;
}

function durakFindNextThrower(array $state, ?string $afterPlayerId): ?string
{
    if (empty($state['table'])) {
        return null;
    }

    $order = array_values(array_map('strval', $state['player_order'] ?? []));
    if (empty($order)) {
        return null;
    }

    $startFrom = $afterPlayerId !== null
        ? (string) $afterPlayerId
        : (string) ($state['roles']['attacker_id'] ?? $order[0]);
    $startIndex = array_search($startFrom, $order, true);
    if ($startIndex === false) {
        $startIndex = 0;
    } elseif ($afterPlayerId !== null) {
        $startIndex++;
    }

    $count = count($order);
    for ($offset = 0; $offset < $count; $offset++) {
        $candidate = $order[($startIndex + $offset) % $count];
        if (durakIsEligibleThrower($state, $candidate)) {
            return $candidate;
        }
    }

    return null;
}

function durakIsEligibleThrower(array $state, string $playerId): bool
{
    $playerId = (string) $playerId;
    if (!in_array($playerId, array_map('strval', $state['in_game_players'] ?? []), true)) {
        return false;
    }
    if ($playerId === (string) ($state['roles']['defender_id'] ?? '')) {
        return false;
    }
    if (in_array($playerId, $state['passed_throwers'] ?? [], true)) {
        return false;
    }
    if (empty($state['hands'][$playerId])) {
        return false;
    }
    if (durakAttackCount($state) >= (int) ($state['attack_limit'] ?? DURAK_HAND_SIZE)) {
        return false;
    }

    return true;
}

function durakPlayerOrderFrom(array $playerOrder, array $inGamePlayers, string $startPlayerId): array
{
    $playerOrder = array_values(array_map('strval', $playerOrder));
    $inGameLookup = array_fill_keys(array_map('strval', $inGamePlayers), true);
    $startIndex = array_search((string) $startPlayerId, $playerOrder, true);
    if ($startIndex === false) {
        $startIndex = 0;
    }

    $ordered = [];
    $count = count($playerOrder);
    for ($offset = 0; $offset < $count; $offset++) {
        $candidate = $playerOrder[($startIndex + $offset) % $count];
        if (isset($inGameLookup[$candidate])) {
            $ordered[] = $candidate;
        }
    }

    return $ordered;
}

function durakFirstInGameAtOrAfter(array $playerOrder, array $inGamePlayers, string $preferredPlayerId): string
{
    $ordered = durakPlayerOrderFrom($playerOrder, $inGamePlayers, $preferredPlayerId);
    return $ordered[0] ?? (string) $preferredPlayerId;
}

function durakNormalizeState(array &$state): void
{
    $state['schema_version'] = DURAK_SCHEMA_VERSION;
    $state['rules'] = durakNormalizeRules($state['rules'] ?? null);
    $state['phase'] = $state['phase'] ?? 'attack';
    $state['deck_profile_id'] = durakNormalizeDeckProfileId($state['deck_profile_id'] ?? null, true);
    $state['player_order'] = array_values(array_map('strval', $state['player_order'] ?? []));
    $state['in_game_players'] = array_values(array_map('strval', $state['in_game_players'] ?? $state['player_order']));
    $state['bot_difficulties'] = durakNormalizeBotDifficulties(
        $state['player_order'],
        is_array($state['bot_difficulties'] ?? null) ? $state['bot_difficulties'] : []
    );
    $state['finish_order'] = array_values(array_map('strval', $state['finish_order'] ?? []));
    $rematchRequests = [];
    foreach (is_array($state['rematch_requests'] ?? null) ? $state['rematch_requests'] : [] as $playerId) {
        if (!is_string($playerId) && !is_int($playerId)) {
            continue;
        }
        $playerId = trim((string) $playerId);
        if ($playerId !== '' && !in_array($playerId, $rematchRequests, true)) {
            $rematchRequests[] = $playerId;
        }
    }
    $state['rematch_requests'] = $rematchRequests;
    try {
        $state['stats_recorded'] = durakNormalizeBooleanValue($state['stats_recorded'] ?? false, 'stats_recorded');
    } catch (InvalidArgumentException $error) {
        $state['stats_recorded'] = false;
    }
    $state['started_at'] = isset($state['started_at']) && is_numeric($state['started_at'])
        ? max(0, (int) $state['started_at'])
        : null;
    $state['hands'] = is_array($state['hands'] ?? null) ? $state['hands'] : [];
    $state['draw_pile'] = is_array($state['draw_pile'] ?? null) ? $state['draw_pile'] : [];
    $state['table'] = is_array($state['table'] ?? null) ? $state['table'] : [];
    $state['discard'] = is_array($state['discard'] ?? null) ? $state['discard'] : [];
    $state['roles'] = is_array($state['roles'] ?? null) ? $state['roles'] : ['attacker_id' => null, 'defender_id' => null];
    $defaultTrickAttacker = isset($state['roles']['attacker_id']) && (string) $state['roles']['attacker_id'] !== ''
        ? (string) $state['roles']['attacker_id']
        : null;
    $state['trick_attacker_id'] = isset($state['trick_attacker_id']) && (string) $state['trick_attacker_id'] !== ''
        ? (string) $state['trick_attacker_id']
        : $defaultTrickAttacker;
    $state['actor_id'] = isset($state['actor_id']) ? (string) $state['actor_id'] : null;
    $state['passed_throwers'] = array_values(array_map('strval', $state['passed_throwers'] ?? []));
    $state['defender_mode'] = in_array(($state['defender_mode'] ?? 'defending'), ['defending', 'taking'], true)
        ? $state['defender_mode']
        : 'defending';
    $state['attack_limit'] = (int) ($state['attack_limit'] ?? DURAK_HAND_SIZE);
    $state['last_bot_actions'] = is_array($state['last_bot_actions'] ?? null)
        ? array_values($state['last_bot_actions'])
        : [];
    $state['result'] = is_array($state['result'] ?? null)
        ? $state['result']
        : ['loser_id' => null, 'reason' => null];
}

function durakError(string $message): array
{
    return ['status' => 'error', 'message' => $message];
}

function durakHandHasCard(array $state, string $playerId, string $cardId): bool
{
    return in_array($cardId, $state['hands'][$playerId] ?? [], true);
}

function durakRemoveCardFromHand(array &$state, string $playerId, string $cardId): void
{
    $cards = $state['hands'][$playerId] ?? [];
    $index = array_search($cardId, $cards, true);
    if ($index !== false) {
        array_splice($cards, $index, 1);
    }
    $state['hands'][$playerId] = array_values($cards);
}

function durakAttackCount(array $state): int
{
    return count($state['table'] ?? []);
}

function durakTableCards(array $state): array
{
    $cards = [];
    foreach ($state['table'] ?? [] as $pair) {
        if (!empty($pair['attack'])) {
            $cards[] = $pair['attack'];
        }
        if (!empty($pair['defend'])) {
            $cards[] = $pair['defend'];
        }
    }

    return $cards;
}

function durakCardRankIsOnTable(array $state, string $cardId): bool
{
    $rank = durakCardRank($cardId);
    foreach (durakTableCards($state) as $tableCardId) {
        if (durakCardRank($tableCardId) === $rank) {
            return true;
        }
    }

    return false;
}

function durakFindUncoveredAttackIndex(array $state, string $attackCardId): ?int
{
    foreach ($state['table'] ?? [] as $index => $pair) {
        if (($pair['attack'] ?? null) === $attackCardId && empty($pair['defend'])) {
            return $index;
        }
    }

    return null;
}

function durakAllAttacksCovered(array $state): bool
{
    if (empty($state['table'])) {
        return false;
    }

    foreach ($state['table'] as $pair) {
        if (empty($pair['defend'])) {
            return false;
        }
    }

    return true;
}

function durakCanBeat(string $defenseCardId, string $attackCardId, string $trumpSuit): bool
{
    $attackSuit = durakCardSuit($attackCardId);
    $defenseSuit = durakCardSuit($defenseCardId);

    if ($defenseSuit === $attackSuit) {
        return durakCardRankValue($defenseCardId) > durakCardRankValue($attackCardId);
    }

    return $defenseSuit === $trumpSuit && $attackSuit !== $trumpSuit;
}

function durakFindFirstAttacker(array $hands, array $playerOrder, string $trumpSuit): string
{
    $bestPlayerId = null;
    $bestRankValue = null;

    foreach ($playerOrder as $playerId) {
        $playerId = (string) $playerId;
        foreach ($hands[$playerId] ?? [] as $cardId) {
            if (durakCardSuit($cardId) !== $trumpSuit) {
                continue;
            }

            $rankValue = durakCardRankValue($cardId);
            if ($bestRankValue === null || $rankValue < $bestRankValue) {
                $bestRankValue = $rankValue;
                $bestPlayerId = $playerId;
            }
        }
    }

    return $bestPlayerId ?? (string) $playerOrder[0];
}

function durakNextInGamePlayer(array $playerOrder, array $inGamePlayers, string $fromPlayerId): string
{
    $playerOrder = array_values(array_map('strval', $playerOrder));
    $inGameLookup = array_fill_keys(array_map('strval', $inGamePlayers), true);
    $startIndex = array_search((string) $fromPlayerId, $playerOrder, true);

    if ($startIndex === false) {
        $startIndex = 0;
    }

    $count = count($playerOrder);
    for ($offset = 1; $offset <= $count; $offset++) {
        $candidate = $playerOrder[($startIndex + $offset) % $count];
        if (isset($inGameLookup[$candidate])) {
            return $candidate;
        }
    }

    return (string) $fromPlayerId;
}

function durakCardSuit(string $cardId): string
{
    return substr($cardId, -1);
}

function durakCardRank(string $cardId): string
{
    return substr($cardId, 0, -1);
}

function durakCardRankValue(string $cardId): int
{
    $values = [
        '2' => 2,
        '3' => 3,
        '4' => 4,
        '5' => 5,
        '6' => 6,
        '7' => 7,
        '8' => 8,
        '9' => 9,
        '10' => 10,
        'J' => 11,
        'Q' => 12,
        'K' => 13,
        'A' => 14,
    ];

    return $values[durakCardRank($cardId)] ?? 0;
}
