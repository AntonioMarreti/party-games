<?php
// server/games/partybattle.php

function getInitialState()
{
    return [
        'phase' => 'lobby',
        'mode' => 'meme',
        'current_round' => 0,
        'total_rounds' => 5,
        'selected_modes' => pb_getDefaultModes(),
        'theme' => 'base',
        'ai_mode' => false,
        'situations_deck' => [],
        'current_situation' => null,
        'scores' => [],
        'history' => [],
        'recent_cards' => [],
        'hands' => [],
        'gif_search_cache' => [],
        'submissions' => [],
        'votes' => [],
        'last_round_data' => null,
        'started_at' => null,
        'stats_recorded' => false,
        'round' => null,
    ];
}

// The nonce lives only in the authoritative round. Legacy in-progress rounds
// without one continue to accept their existing ids until the next round.
function pbPublicBallotId(array $round, $internalId): string
{
    if (($round['family'] ?? '') === 'direct_vote' || empty($round['ballot_nonce'])) {
        return (string) $internalId;
    }
    return 'b_' . hash_hmac('sha256', (string) $internalId, $round['ballot_nonce']);
}

function pbResolveVoteTarget(array $round, string $publicId): ?string
{
    foreach (array_keys($round['voting']['options'] ?? []) as $internalId) {
        if (hash_equals(pbPublicBallotId($round, $internalId), $publicId)) {
            return (string) $internalId;
        }
    }
    return null;
}

// Only the viewer's hand; anonymous ballots and no future prompts before results.
function pbBuildPlayerProjection($state, $userId)
{
    if (!is_array($state)) {
        return $state;
    }

    $viewerId = (string) $userId;
    unset($state['situations_deck'], $state['recent_cards'], $state['gif_search_cache']);

    if (isset($state['hands']) && is_array($state['hands'])) {
        $state['hands'] = [
            $viewerId => $state['hands'][$viewerId] ?? [],
        ];
    }

    $round = $state['round'] ?? null;
    if (!is_array($round)) {
        return $state;
    }

    $step = (string) ($round['step'] ?? '');
    $isDirectVote = ($round['family'] ?? '') === 'direct_vote';

    $active = in_array($step, ['intro', 'submit', 'vote'], true);
    if ($active) {
        unset($round['prompt']['truth'], $round['card_id']);
        if (is_array($state['current_situation'] ?? null)) {
            unset($state['current_situation']['truth']);
        }
    }

    $entries = $round['submissions']['entries'] ?? null;
    if (is_array($entries)) {
        if (in_array($step, ['intro', 'submit'], true)) {
            // Answers must stay private until the voting step starts, but the
            // submission slots stay in the payload: the client counts them for
            // the "Сдали: X / N" progress pill.
            $maskedEntries = [];
            foreach ($entries as $entryId => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                if ((string) $entryId === 'truth') {
                    continue;
                }
                $isOwn = (string) ($entry['author_id'] ?? '') === $viewerId;
                $slot = $isOwn ? 'own' : 'submitted-' . count($maskedEntries);
                $maskedEntries[$slot] = [
                    'id' => $slot,
                    'author_id' => $isOwn ? $viewerId : null,
                    'kind' => 'submission',
                    'value' => $isOwn ? ($entry['value'] ?? '') : '',
                ];
            }
            $round['submissions']['entries'] = $maskedEntries;
        } elseif ($step === 'vote') {
            // The voting options are the single public representation of answers.
            $round['submissions']['entries'] = [];
        }
    }

    $options = $round['voting']['options'] ?? null;
    if ($active && is_array($options) && !$isDirectVote) {
        $publicOptions = [];
        if ($step === 'vote') {
            foreach ($options as $entryId => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $publicId = pbPublicBallotId($round, $entryId);
                $publicOptions[$publicId] = [
                    'id' => $publicId,
                    'type' => 'submission',
                    'author_id' => (string) ($entry['author_id'] ?? '') === $viewerId ? $viewerId : null,
                    'value' => $entry['value'] ?? '',
                ];
            }
            // A stable opaque order must not reveal that the truth was appended last.
            ksort($publicOptions, SORT_STRING);
        }
        $round['voting']['options'] = $publicOptions;
    }

    if ($step === 'vote' && isset($round['voting']['votes']) && is_array($round['voting']['votes'])) {
        $votes = $round['voting']['votes'];
        $ownVote = $votes[$viewerId] ?? null;
        $round['voting']['voted_count'] = count($votes);
        $round['voting']['votes'] = ($ownVote !== null) ? [$viewerId => pbPublicBallotId($round, $ownVote)] : [];
        $state['votes'] = $round['voting']['votes'];
    }

    if (in_array($step, ['intro', 'submit', 'vote'], true)) {
        // Legacy mirrors duplicate the round payload; never ship foreign answers.
        $state['submissions'] = [];
        if ($step !== 'vote') {
            $state['votes'] = [];
        }
    }

    unset($round['ballot_nonce']);
    $state['round'] = $round;

    return $state;
}

function pb_extractPersistedRecentCards($rawState)
{
    if (is_string($rawState)) {
        $decoded = json_decode($rawState, true);
        $rawState = is_array($decoded) ? $decoded : [];
    }

    if (!is_array($rawState)) {
        return [];
    }

    $meta = $rawState['partybattle_meta'] ?? null;
    if (is_array($meta) && isset($meta['recent_cards'])) {
        return pb_normalizeRecentCards($meta['recent_cards']);
    }

    if (isset($rawState['recent_cards'])) {
        return pb_normalizeRecentCards($rawState['recent_cards']);
    }

    return [];
}

function pb_buildPersistentLobbyState($state)
{
    return [
        'partybattle_meta' => [
            'recent_cards' => pb_normalizeRecentCards($state['recent_cards'] ?? []),
            'saved_at' => time(),
        ],
    ];
}

function pb_logDebug($tag, $payload = [])
{
    if (!class_exists('TelegramLogger')) {
        return;
    }

    if (!is_array($payload)) {
        $payload = ['value' => $payload];
    }

    array_walk_recursive($payload, function (&$value) {
        if (is_string($value) && mb_strlen($value) > 280) {
            $value = mb_substr($value, 0, 280) . '...';
        }
    });

    TelegramLogger::info($tag, $payload);
}

function handleGameAction($pdo, $room, $user, $postData)
{
    $state = json_decode($room['game_state'], true);
    if (!is_array($state)) {
        $state = getInitialState();
    }
    $type = $postData['type'] ?? '';
    $userId = (string) $user['id'];

    if ($type === 'start_game') {
        if (!$room['is_host']) {
            return ['status' => 'error', 'message' => 'Only host'];
        }

        $rounds = max(1, min(20, (int) ($postData['rounds'] ?? 5)));
        $modes = pb_normalizeModes($postData['mode'] ?? ['meme']);
        $theme = $postData['theme'] ?? 'base';
        $aiMode = filter_var($postData['ai_mode'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $customTopic = $postData['custom_topic'] ?? '';
        $recentCards = pb_normalizeRecentCards($state['recent_cards'] ?? []);

        $state = getInitialState();
        $state['total_rounds'] = $rounds;
        $state['selected_modes'] = $modes;
        $state['theme'] = $theme;
        $state['ai_mode'] = $aiMode;
        $state['custom_topic'] = $customTopic;
        $state['scores'] = [];
        $state['recent_cards'] = $recentCards;
        $state['started_at'] = time();
        $state['stats_recorded'] = false;

        $allIds = pb_getRoomPlayerIds($pdo, $room['id']);
        foreach ($allIds as $id) {
            $state['scores'][(string) $id] = 0;
        }

        $mixedDeck = [];
        foreach ($modes as $mode) {
            $deck = pb_generateDeck(
                $pdo,
                $mode,
                $theme,
                $aiMode,
                $customTopic,
                $rounds,
                $state['recent_cards'][$mode] ?? []
            );
            if (empty($deck)) {
                error_log("PartyBattle: WARNING: Deck for mode $mode is empty");
                continue;
            }

            shuffle($deck);
            $limit = max(3, $rounds);
            foreach (array_slice($deck, 0, $limit) as $card) {
                $mixedDeck[] = pb_buildDeckCard($mode, $card);
            }
        }
        $mixedDeck = pb_dedupeDeckCards($mixedDeck);
        $state['situations_deck'] = pb_mixDeckWithConstraints($mixedDeck, $rounds);

        $availableRounds = count($state['situations_deck']);
        if ($availableRounds > 0 && $availableRounds < $rounds) {
            $state['total_rounds'] = $availableRounds;
            pb_logDebug('partybattle_rounds_truncated', [
                'requested_rounds' => $rounds,
                'available_rounds' => $availableRounds,
                'modes' => $modes,
                'theme' => $theme,
            ]);
        }

        if (empty($state['situations_deck'])) {
            return ['status' => 'error', 'message' => 'Не удалось сгенерировать колоду. Попробуйте другой набор или отключите AI.'];
        }

        pb_startNextRound($pdo, $room, $state);
        updateGameState($room['id'], $state);
        return ['status' => 'ok'];
    }

    if ($type === 'rematch') {
        if (!$room['is_host']) {
            return ['status' => 'error', 'message' => 'Only host'];
        }
        if (($state['phase'] ?? null) !== 'results') {
            return ['status' => 'error', 'message' => 'Not in results phase'];
        }
        if (empty($state['stats_recorded'])) {
            pb_recordFinalStatsIfNeeded($pdo, $room, $state);
        }

        $rounds = $state['total_rounds'] ?? 5;
        $modes = $state['selected_modes'] ?? pb_getDefaultModes();
        $theme = $state['theme'] ?? 'base';
        $aiMode = $state['ai_mode'] ?? false;
        $customTopic = $state['custom_topic'] ?? '';
        $recentCards = pb_normalizeRecentCards($state['recent_cards'] ?? []);

        $state = getInitialState();
        $state['total_rounds'] = $rounds;
        $state['selected_modes'] = $modes;
        $state['theme'] = $theme;
        $state['ai_mode'] = $aiMode;
        $state['custom_topic'] = $customTopic;
        $state['scores'] = [];
        $state['recent_cards'] = $recentCards;
        $state['started_at'] = time();
        $state['stats_recorded'] = false;

        $allIds = pb_getRoomPlayerIds($pdo, $room['id']);
        foreach ($allIds as $id) {
            $state['scores'][(string) $id] = 0;
        }

        $mixedDeck = [];
        foreach ($modes as $mode) {
            $deck = pb_generateDeck(
                $pdo,
                $mode,
                $theme,
                $aiMode,
                $customTopic,
                $rounds,
                $state['recent_cards'][$mode] ?? []
            );
            if (empty($deck)) {
                error_log("PartyBattle: WARNING: Deck for mode $mode is empty during rematch");
                continue;
            }

            shuffle($deck);
            $limit = max(3, $rounds);
            foreach (array_slice($deck, 0, $limit) as $card) {
                $mixedDeck[] = pb_buildDeckCard($mode, $card);
            }
        }
        $mixedDeck = pb_dedupeDeckCards($mixedDeck);
        $state['situations_deck'] = pb_mixDeckWithConstraints($mixedDeck, $rounds);

        $availableRounds = count($state['situations_deck']);
        if ($availableRounds > 0 && $availableRounds < $rounds) {
            $state['total_rounds'] = $availableRounds;
        }

        if (empty($state['situations_deck'])) {
            return ['status' => 'error', 'message' => 'Не удалось сгенерировать колоду для реванша.'];
        }

        pb_startNextRound($pdo, $room, $state);
        updateGameState($room['id'], $state);
        return ['status' => 'ok'];
    }

    if ($type === 'refresh_hand') {
        if (($state['round']['mode'] ?? null) !== 'meme') {
            return ['status' => 'error'];
        }
        if (($state['round']['step'] ?? null) !== 'submit') {
            return ['status' => 'error'];
        }

        // Clear cached gif_pool so it is rebuilt using the current provider.
        // This prevents stale Giphy URLs (which may be geo-restricted) from
        // persisting across retries when Klipy is now available.
        unset($state['round']['gif_pool']);

        pb_generatePlayerHand($state, $userId);
        updateGameState($room['id'], $state);
        return ['status' => 'ok', 'hand' => $state['hands'][$userId] ?? []];
    }

    if ($type === 'search_gifs') {
        if (($state['round']['mode'] ?? null) !== 'meme') {
            return ['status' => 'error', 'message' => 'Not in meme mode'];
        }

        $query = trim((string) ($postData['query'] ?? ''));
        if ($query === '') {
            $query = pb_getPromptDisplayText($state['round']['prompt'] ?? []);
        }

        $cacheKey = pb_normalizeGifCacheKey($query);
        if (!empty($state['gif_search_cache'][$cacheKey])) {
            pb_logDebug('partybattle_gif_search_cache', [
                'room_id' => $room['id'] ?? null,
                'user_id' => $userId,
                'query' => $query,
                'cache_key' => $cacheKey,
                'results' => count($state['gif_search_cache'][$cacheKey] ?? []),
            ]);
            return ['status' => 'ok', 'results' => $state['gif_search_cache'][$cacheKey]];
        }

        try {
            $results = pb_searchGifResults($query, 12);
            $state['gif_search_cache'][$cacheKey] = $results;
            updateGameState($room['id'], $state);
            pb_logDebug('partybattle_gif_search_success', [
                'room_id' => $room['id'] ?? null,
                'user_id' => $userId,
                'query' => $query,
                'cache_key' => $cacheKey,
                'results' => count($results),
            ]);
            return ['status' => 'ok', 'results' => $results];
        } catch (Exception $e) {
            pb_logDebug('partybattle_gif_search_fail', [
                'room_id' => $room['id'] ?? null,
                'user_id' => $userId,
                'query' => $query,
                'message' => $e->getMessage(),
            ]);
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    if ($type === 'submit_answer') {
        $round = $state['round'] ?? null;
        if (!is_array($round) || ($round['step'] ?? null) !== 'submit') {
            return ['status' => 'error', 'message' => 'Wrong phase'];
        }

        $config = pb_getModeConfig($round['mode']);
        if (empty($config['has_submission'])) {
            return ['status' => 'error', 'message' => 'This mode does not accept submissions'];
        }
        if (isset($round['submissions']['entries'][$userId])) {
            return ['status' => 'error', 'message' => 'Already submitted'];
        }

        $answer = trim((string) ($postData['answer'] ?? ''));
        if ($answer === '') {
            return ['status' => 'error', 'message' => 'Empty answer'];
        }

        $round['submissions']['entries'][$userId] = [
            'id' => $userId,
            'author_id' => $userId,
            'kind' => $config['submission_kind'],
            'value' => $answer,
        ];
        $state['round'] = $round;

        $round = $state['round'] ?? $round;
        if (is_array($round) && ($round['step'] ?? null) === 'submit') {
            $allIds = pb_getRoomPlayerIds($pdo, $room['id']);
            if (count(pb_getHumanSubmissionEntries($round)) >= count($allIds)) {
                pb_closeSubmissionStep($state);
            } else {
                pb_syncLegacyState($state);
            }
        }

        updateGameState($room['id'], $state);
        return ['status' => 'ok'];
    }

    if ($type === 'vote') {
        $round = $state['round'] ?? null;
        if (!is_array($round) || ($round['step'] ?? null) !== 'vote') {
            return ['status' => 'error', 'message' => 'Wrong phase'];
        }
        if (isset($round['voting']['votes'][$userId])) {
            return ['status' => 'error', 'message' => 'Already voted'];
        }

        $requestedTarget = (string) ($postData['target_id'] ?? '');
        if ($requestedTarget === '') {
            return ['status' => 'error', 'message' => 'Missing target'];
        }

        $config = pb_getModeConfig($round['mode']);
        $targetId = pbResolveVoteTarget($round, $requestedTarget);
        if ($targetId === null || empty($round['voting']['options'][$targetId])) {
            return ['status' => 'error', 'message' => 'Invalid target'];
        }
        if (empty($config['allow_self_vote']) && $targetId === $userId) {
            return ['status' => 'error', 'message' => 'Cannot vote for self'];
        }

        $round['voting']['votes'][$userId] = $targetId;
        $state['round'] = $round;

        $round = $state['round'] ?? $round;
        if (is_array($round) && ($round['step'] ?? null) === 'vote') {
            $playerCount = count(pb_getRoomPlayerIds($pdo, $room['id']));
            if (count($round['voting']['votes']) >= $playerCount) {
                pb_closeVotingStep($state);
            } else {
                pb_syncLegacyState($state);
            }
        }

        updateGameState($room['id'], $state);
        return ['status' => 'ok'];
    }

    if ($type === 'tick') {
        $players = pb_getRoomPlayers($pdo, $room['id']);
        $stepResult = pbAdvanceBotStep($pdo, $room, $state, $players);
        if (!empty($stepResult['changed'])) {
            updateGameState($room['id'], $state);
        }
        return ['status' => 'ok', 'changed' => !empty($stepResult['changed'])];
    }

    if ($type === 'next_round') {
        if (!$room['is_host']) {
            return ['status' => 'error'];
        }

        $round = $state['round'] ?? null;
        if (is_array($round) && ($round['step'] ?? null) === 'intro') {
            pb_advanceRoundFromIntro($pdo, $room, $state);
        } elseif (($state['phase'] ?? null) === 'round_results') {
            pb_startNextRound($pdo, $room, $state);
        }

        updateGameState($room['id'], $state);
        return ['status' => 'ok'];
    }

    if ($type === 'back_to_lobby') {
        if ($room['is_host']) {
            if (($state['phase'] ?? null) === 'results') {
                pb_recordFinalStatsIfNeeded($pdo, $room, $state);
            }
            $persistedState = pb_buildPersistentLobbyState($state);
            $pdo->prepare("UPDATE rooms SET game_type = 'lobby', status = 'waiting', game_state = ? WHERE id = ?")
                ->execute([json_encode($persistedState), $room['id']]);
            return ['status' => 'ok', 'redirect' => 'lobby'];
        }
        return ['status' => 'ok', 'action' => 'leave_room'];
    }

    return ['status' => 'ok'];
}

function processGameBots($pdo, $room, &$state)
{
    $players = pb_getRoomPlayers($pdo, $room['id']);
    $bots = array_filter($players, function ($player) {
        return !empty($player['is_bot']);
    });

    if (empty($bots)) {
        return false;
    }

    $round = $state['round'] ?? null;
    if (!is_array($round)) {
        return false;
    }

    $changed = false;
    $config = pb_getModeConfig($round['mode']);

    if (($round['step'] ?? null) === 'submit' && !empty($config['has_submission'])) {
        $missingBotIds = [];
        foreach ($bots as $bot) {
            $botId = (string) $bot['user_id'];
            if (!isset($round['submissions']['entries'][$botId])) {
                $missingBotIds[] = $botId;
            }
        }

        $batchAnswers = pb_generateBotSubmissionBatch($state, $missingBotIds);
        foreach ($bots as $bot) {
            $botId = (string) $bot['user_id'];
            if (isset($round['submissions']['entries'][$botId])) {
                continue;
            }

            $answer = pb_resolveBotSubmissionCandidate($state, $round, $botId, $batchAnswers[$botId] ?? null);
            if ($answer === null) {
                continue;
            }

            $round['submissions']['entries'][$botId] = [
                'id' => $botId,
                'author_id' => $botId,
                'kind' => $config['submission_kind'],
                'value' => $answer,
            ];
            $changed = true;
        }

        $state['round'] = $round;
        if (count(pb_getHumanSubmissionEntries($round)) >= count($players)) {
            pb_closeSubmissionStep($state);
        } else {
            pb_syncLegacyState($state);
        }
    }

    $round = $state['round'] ?? null;
    if (is_array($round) && ($round['step'] ?? null) === 'vote') {
        foreach ($bots as $bot) {
            $botId = (string) $bot['user_id'];
            if (isset($round['voting']['votes'][$botId])) {
                continue;
            }

            $candidateIds = array_keys($round['voting']['options'] ?? []);
            if (empty($config['allow_self_vote'])) {
                $candidateIds = array_values(array_filter($candidateIds, function ($candidateId) use ($botId) {
                    return $candidateId !== $botId;
                }));
            }
            if (empty($candidateIds)) {
                continue;
            }

            $round['voting']['votes'][$botId] = $candidateIds[array_rand($candidateIds)];
            $changed = true;
        }

        $state['round'] = $round;
        if (count($round['voting']['votes']) >= count($players)) {
            pb_closeVotingStep($state);
        } else {
            pb_syncLegacyState($state);
        }
    }

    return $changed;
}

function pb_normalizeModes($modes)
{
    if (!is_array($modes)) {
        $modes = [$modes];
    }

    $normalized = [];
    foreach ($modes as $mode) {
        $mode = (string) $mode;
        if (pb_getModeConfig($mode) !== null) {
            $normalized[] = $mode;
        }
    }

    return empty($normalized) ? pb_getDefaultModes() : array_values(array_unique($normalized));
}

function pb_getDefaultModes()
{
    return ['meme', 'joke', 'advice', 'acronym', 'caption', 'bluff'];
}

function pb_getModeConfig($mode)
{
    static $configs = [
        'meme' => [
            'family' => 'creative_vote',
            'prompt_kind' => 'text',
            'submission_kind' => 'gif',
            'ballot_kind' => 'submission',
            'scoring_strategy' => 'popular_vote',
            'has_intro' => true,
            'has_submission' => true,
            'allow_self_vote' => false,
        ],
        'joke' => [
            'family' => 'creative_vote',
            'prompt_kind' => 'text',
            'submission_kind' => 'text',
            'ballot_kind' => 'submission',
            'scoring_strategy' => 'popular_vote',
            'has_intro' => false,
            'has_submission' => true,
            'allow_self_vote' => false,
        ],
        'advice' => [
            'family' => 'creative_vote',
            'prompt_kind' => 'text',
            'submission_kind' => 'text',
            'ballot_kind' => 'submission',
            'scoring_strategy' => 'popular_vote',
            'has_intro' => false,
            'has_submission' => true,
            'allow_self_vote' => false,
        ],
        'acronym' => [
            'family' => 'creative_vote',
            'prompt_kind' => 'text',
            'submission_kind' => 'text',
            'ballot_kind' => 'submission',
            'scoring_strategy' => 'popular_vote',
            'has_intro' => false,
            'has_submission' => true,
            'allow_self_vote' => false,
        ],
        'caption' => [
            'family' => 'creative_vote',
            'prompt_kind' => 'image',
            'submission_kind' => 'text',
            'ballot_kind' => 'submission',
            'scoring_strategy' => 'popular_vote',
            'has_intro' => false,
            'has_submission' => true,
            'allow_self_vote' => false,
        ],
        'whoami' => [
            'family' => 'direct_vote',
            'prompt_kind' => 'player_question',
            'submission_kind' => null,
            'ballot_kind' => 'player',
            'scoring_strategy' => 'popular_vote',
            'has_intro' => true,
            'has_submission' => false,
            'allow_self_vote' => true,
        ],
        'bluff' => [
            'family' => 'bluff',
            'prompt_kind' => 'fact',
            'submission_kind' => 'text',
            'ballot_kind' => 'truth_guess',
            'scoring_strategy' => 'truth_guess',
            'has_intro' => false,
            'has_submission' => true,
            'allow_self_vote' => false,
        ],
    ];

    return $configs[$mode] ?? null;
}

function pb_buildDeckCard($mode, $rawCard)
{
    $config = pb_getModeConfig($mode);
    $prompt = [
        'kind' => $config['prompt_kind'],
        'title' => null,
        'body' => null,
        'media_url' => null,
        'truth' => null,
    ];

    if ($mode === 'caption') {
        $prompt['media_url'] = is_array($rawCard)
            ? (string) ($rawCard['media_url'] ?? '')
            : (string) $rawCard;
    } elseif ($mode === 'bluff' && is_array($rawCard)) {
        $prompt['body'] = $rawCard['text'] ?? '';
        $prompt['truth'] = $rawCard['truth'] ?? null;
    } else {
        $prompt['body'] = is_array($rawCard)
            ? ($rawCard['text'] ?? $rawCard['question'] ?? json_encode($rawCard))
            : (string) $rawCard;
    }

    return [
        'mode' => $mode,
        'card_id' => pb_getRawCardId($mode, $rawCard),
        'family' => $config['family'],
        'prompt' => $prompt,
        'raw' => $rawCard,
    ];
}

function pb_startNextRound($pdo, $room, &$state)
{
    if (empty($state['situations_deck'])) {
        $state['round'] = null;
        $state['phase'] = 'results';
        $state['current_situation'] = null;
        $state['submissions'] = [];
        $state['votes'] = [];
        pb_recordFinalStatsIfNeeded($pdo, $room, $state);
        return;
    }

    $state['current_round'] = (int) ($state['current_round'] ?? 0) + 1;
    $card = pb_popNextUnusedDeckCard($state);
    if ($card === null) {
        $state['current_round'] = max(0, (int) $state['current_round'] - 1);
        $state['round'] = null;
        $state['phase'] = 'results';
        $state['current_situation'] = null;
        $state['submissions'] = [];
        $state['votes'] = [];
        pb_recordFinalStatsIfNeeded($pdo, $room, $state);
        return;
    }
    $config = pb_getModeConfig($card['mode']);
    $step = !empty($config['has_intro']) ? 'intro' : (!empty($config['has_submission']) ? 'submit' : 'vote');

    $state['round'] = [
        'id' => 'pb-round-' . $state['current_round'] . '-' . substr(sha1(uniqid('', true)), 0, 8),
        'ballot_nonce' => bin2hex(random_bytes(32)),
        'number' => $state['current_round'],
        'mode' => $card['mode'],
        'card_id' => $card['card_id'] ?? null,
        'family' => $card['family'],
        'step' => $step,
        'prompt' => $card['prompt'],
        'submissions' => [
            'status' => !empty($config['has_submission']) ? 'open' : 'skipped',
            'entries' => [],
        ],
        'voting' => [
            'status' => $step === 'vote' ? 'open' : ($config['ballot_kind'] === 'player' ? 'pending' : 'closed'),
            'ballot_kind' => $config['ballot_kind'],
            'options' => [],
            'votes' => [],
        ],
        'scoring' => [
            'strategy' => $config['scoring_strategy'],
            'awards' => [],
        ],
        'result' => null,
        'started_at' => time(),
    ];

    pb_markRecentCardUsed($state, $card['mode'], $card['card_id'] ?? null);

    $state['hands'] = [];
    $state['last_round_data'] = null;

    if ($step === 'submit' && $card['mode'] === 'meme') {
        pb_generateHands($pdo, $room, $state);
    } elseif ($step === 'vote') {
        pb_prepareVotingOptions($pdo, $room, $state);
    }

    pb_syncLegacyState($state);
}

function pb_recordFinalStatsIfNeeded($pdo, $room, &$state)
{
    if (!empty($state['stats_recorded'])) {
        return;
    }

    $scores = $state['scores'] ?? [];
    if (!is_array($scores) || empty($scores)) {
        return;
    }

    arsort($scores);
    $playersData = [];
    $rank = 1;
    foreach ($scores as $playerId => $score) {
        $playersData[] = [
            'user_id' => (int) $playerId,
            'rank' => $rank,
            'score' => (int) $score,
        ];
        $rank++;
    }

    if (empty($playersData)) {
        return;
    }

    require_once __DIR__ . '/../actions/stats.php';

    $startedAt = (int) ($state['started_at'] ?? 0);
    $duration = $startedAt > 0 ? max(0, time() - $startedAt) : 0;
    recordGameStats($pdo, $room, $playersData, $duration);
    $state['stats_recorded'] = true;
}

function pb_advanceRoundFromIntro($pdo, $room, &$state)
{
    $round = $state['round'] ?? null;
    if (!is_array($round) || ($round['step'] ?? null) !== 'intro') {
        return;
    }

    $config = pb_getModeConfig($round['mode']);
    if (!empty($config['has_submission'])) {
        $round['step'] = 'submit';
        $round['submissions']['status'] = 'open';
        $round['voting']['status'] = 'closed';
        $round['voting']['votes'] = [];
        $state['round'] = $round;

        if ($round['mode'] === 'meme') {
            pb_generateHands($pdo, $room, $state);
        }
    } else {
        $round['step'] = 'vote';
        $round['submissions']['status'] = 'skipped';
        $state['round'] = $round;
        pb_prepareVotingOptions($pdo, $room, $state);
    }

    pb_syncLegacyState($state);
}

function pb_prepareVotingOptions($pdo, $room, &$state)
{
    $round = $state['round'] ?? null;
    if (!is_array($round)) {
        return;
    }

    $options = [];
    if (($round['family'] ?? null) === 'direct_vote') {
        foreach (pb_getRoomPlayerIds($pdo, $room['id']) as $playerId) {
            $options[(string) $playerId] = [
                'id' => (string) $playerId,
                'type' => 'player',
                'author_id' => (string) $playerId,
                'value' => (string) $playerId,
            ];
        }
    } else {
        foreach ($round['submissions']['entries'] ?? [] as $entryId => $entry) {
            $options[(string) $entryId] = [
                'id' => (string) $entryId,
                'type' => $entry['kind'] ?? 'submission',
                'author_id' => $entry['author_id'] ?? null,
                'value' => $entry['value'] ?? null,
            ];
        }
    }

    $round['step'] = 'vote';
    $round['voting']['status'] = 'open';
    $round['voting']['options'] = $options;
    $round['voting']['votes'] = [];
    $state['round'] = $round;
}

function pb_closeSubmissionStep(&$state)
{
    $round = $state['round'] ?? null;
    if (!is_array($round)) {
        return;
    }

    $config = pb_getModeConfig($round['mode']);
    if (($round['mode'] ?? null) === 'bluff' && !isset($round['submissions']['entries']['truth'])) {
        $round['submissions']['entries']['truth'] = [
            'id' => 'truth',
            'author_id' => null,
            'kind' => 'truth',
            'value' => $round['prompt']['truth'] ?? 'Верный ответ недоступен',
        ];
    }

    $round['submissions']['status'] = 'closed';
    $round['voting']['status'] = 'pending';
    $round['voting']['votes'] = [];
    $state['round'] = $round;

    if (($config['family'] ?? null) === 'direct_vote') {
        pb_syncLegacyState($state);
        return;
    }

    $options = [];
    foreach ($round['submissions']['entries'] as $entryId => $entry) {
        $options[(string) $entryId] = [
            'id' => (string) $entryId,
            'type' => $entry['kind'] ?? 'submission',
            'author_id' => $entry['author_id'] ?? null,
            'value' => $entry['value'] ?? null,
        ];
    }

    $round['step'] = 'vote';
    $round['voting']['status'] = 'open';
    $round['voting']['options'] = $options;
    $round['voting']['votes'] = [];
    $state['round'] = $round;
    pb_syncLegacyState($state);
}

function pb_closeVotingStep(&$state)
{
    $round = $state['round'] ?? null;
    if (!is_array($round)) {
        return;
    }

    $strategy = $round['scoring']['strategy'] ?? 'popular_vote';
    $voteCounts = [];
    $roundScores = [];
    $awards = [];

    foreach ($round['voting']['votes'] ?? [] as $voterId => $targetId) {
        $voteCounts[$targetId] = ($voteCounts[$targetId] ?? 0) + 1;

        if ($strategy === 'truth_guess') {
            if ($targetId === 'truth') {
                $state['scores'][$voterId] = ($state['scores'][$voterId] ?? 0) + 100;
                $roundScores[$voterId] = ($roundScores[$voterId] ?? 0) + 1;
                $awards[] = [
                    'player_id' => $voterId,
                    'points' => 100,
                    'reason' => 'guessed_truth',
                    'source_vote' => $voterId,
                ];
            } else {
                $state['scores'][$targetId] = ($state['scores'][$targetId] ?? 0) + 100;
                $roundScores[$targetId] = ($roundScores[$targetId] ?? 0) + 1;
                $awards[] = [
                    'player_id' => $targetId,
                    'points' => 100,
                    'reason' => 'fooled_player',
                    'source_vote' => $voterId,
                ];
            }
        } else {
            $state['scores'][$targetId] = ($state['scores'][$targetId] ?? 0) + 100;
            $roundScores[$targetId] = ($roundScores[$targetId] ?? 0) + 1;
            $awards[] = [
                'player_id' => $targetId,
                'points' => 100,
                'reason' => 'received_vote',
                'source_vote' => $voterId,
            ];
        }
    }

    $winnerId = null;
    $winnerVotes = 0;
    if (!empty($voteCounts)) {
        arsort($voteCounts);
        $winnerId = (string) array_key_first($voteCounts);
        $winnerVotes = (int) reset($voteCounts);
    }

    $winnerPlayerId = $winnerId === 'truth' ? null : $winnerId;
    $winnerContent = null;
    if ($winnerId !== null) {
        if (($round['family'] ?? null) === 'direct_vote') {
            $winnerContent = $winnerId;
        } else {
            $winnerContent = $round['submissions']['entries'][$winnerId]['value'] ?? null;
        }
    }

    $round['step'] = 'results';
    $round['voting']['status'] = 'closed';
    $round['scoring']['awards'] = $awards;
    $round['result'] = [
        'vote_counts' => $voteCounts,
        'round_scores' => $roundScores,
        'winner_id' => $winnerId,
        'winner_player_id' => $winnerPlayerId,
        'winner_content' => $winnerContent,
        'winner_votes' => $winnerVotes,
        'winner_type' => $winnerId === 'truth' ? 'truth' : (($round['family'] ?? null) === 'direct_vote' ? 'player' : 'submission'),
    ];

    $state['round'] = $round;
    $state['phase'] = 'round_results';
    $state['last_round_data'] = [
        'votes' => $round['voting']['votes'],
        'scores' => $roundScores,
        'vote_counts' => $voteCounts,
        'winner_id' => $winnerId,
        'winner_player_id' => $winnerPlayerId,
        'winner_content' => $winnerContent,
        'winner_votes' => $winnerVotes,
        'winner_type' => $round['result']['winner_type'],
        'awards' => $awards,
    ];
    $state['history'][] = [
        'round_id' => $round['id'],
        'number' => $round['number'],
        'mode' => $round['mode'],
        'card_id' => $round['card_id'] ?? null,
        'family' => $round['family'],
        'result' => $round['result'],
    ];

    pb_syncLegacyState($state);
}

function pb_syncLegacyState(&$state)
{
    $round = $state['round'] ?? null;
    if (!is_array($round)) {
        return;
    }

    $state['mode'] = $round['mode'];
    $state['current_round'] = $round['number'];
    $state['current_situation'] = pb_legacySituationFromPrompt($round['mode'], $round['prompt']);

    $step = $round['step'] ?? 'intro';
    if ($step === 'intro') {
        $state['phase'] = 'round_situation';
    } elseif ($step === 'submit') {
        $state['phase'] = 'round_submission';
    } elseif ($step === 'vote') {
        $state['phase'] = 'round_voting';
    } elseif ($step === 'results') {
        $state['phase'] = 'round_results';
    }

    $legacySubmissions = [];
    foreach ($round['submissions']['entries'] ?? [] as $entryId => $entry) {
        if ($entryId === 'truth') {
            $legacySubmissions['truth'] = $entry['value'] ?? '';
        } elseif (isset($entry['author_id'])) {
            $legacySubmissions[(string) $entry['author_id']] = $entry['value'] ?? '';
        }
    }

    $state['submissions'] = !empty($legacySubmissions)
        ? $legacySubmissions
        : (($round['family'] ?? null) === 'direct_vote' ? (object) [] : []);
    $state['votes'] = $round['voting']['votes'] ?? [];
}

function pb_legacySituationFromPrompt($mode, $prompt)
{
    $kind = $prompt['kind'] ?? 'text';
    if ($kind === 'image') {
        return (string) ($prompt['media_url'] ?? '');
    }
    if ($mode === 'bluff') {
        return [
            'text' => $prompt['body'] ?? '',
            'truth' => $prompt['truth'] ?? null,
        ];
    }
    return (string) ($prompt['body'] ?? '');
}

function pb_getRoomPlayers($pdo, $roomId)
{
    $stmt = $pdo->prepare("SELECT user_id, is_bot FROM room_players WHERE room_id = ?");
    $stmt->execute([$roomId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function pb_getRoomPlayerIds($pdo, $roomId)
{
    $players = pb_getRoomPlayers($pdo, $roomId);
    return array_map(function ($player) {
        return (string) $player['user_id'];
    }, $players);
}

function pb_getHumanSubmissionEntries($round)
{
    $entries = [];
    foreach ($round['submissions']['entries'] ?? [] as $entryId => $entry) {
        if ($entryId === 'truth') {
            continue;
        }
        $entries[$entryId] = $entry;
    }
    return $entries;
}

function pb_generateBotSubmission($state, $botId)
{
    $mode = $state['round']['mode'] ?? null;
    if ($mode === 'meme') {
        $hand = $state['hands'][$botId] ?? [];
        if (empty($hand)) {
            return null;
        }
        $card = $hand[array_rand($hand)];
        return $card['media_formats']['tinygif']['url'] ?? $card['media_formats']['gif']['url'] ?? $card['url'] ?? null;
    }

    $fallbacks = pb_getBotFallbackLibrary($mode);
    return $fallbacks[array_rand($fallbacks)];
}

function pb_resolveBotSubmissionCandidate($state, $round, $botId, $candidate = null)
{
    $mode = $round['mode'] ?? null;
    if (!$mode) {
        return null;
    }

    if ($mode === 'meme') {
        return pb_generateBotSubmission($state, $botId);
    }

    $prompt = $round['prompt'] ?? [];
    $existingLookup = [];
    foreach (($round['submissions']['entries'] ?? []) as $entry) {
        $value = trim((string) ($entry['value'] ?? ''));
        if ($value !== '') {
            $existingLookup[mb_strtolower($value)] = true;
        }
    }

    $tryAnswer = function ($value) use ($mode, $prompt, $existingLookup) {
        $sanitized = pb_sanitizeBotAnswer($value, $mode, $prompt);
        if ($sanitized === null) {
            return null;
        }

        return isset($existingLookup[mb_strtolower($sanitized)]) ? null : $sanitized;
    };

    $resolved = $tryAnswer($candidate);
    if ($resolved !== null) {
        return $resolved;
    }

    $fallbacks = pb_getBotFallbackLibrary($mode);
    shuffle($fallbacks);
    foreach ($fallbacks as $fallback) {
        $resolved = $tryAnswer($fallback);
        if ($resolved !== null) {
            return $resolved;
        }
    }

    return $tryAnswer(pb_generateBotSubmission($state, $botId));
}

function pb_generateBotSubmissionBatch($state, $botIds)
{
    $botIds = array_values(array_filter(array_map('strval', $botIds)));
    if (empty($botIds)) {
        return [];
    }

    $mode = $state['round']['mode'] ?? null;
    if ($mode === 'meme' || $mode === 'whoami' || !$mode) {
        return [];
    }

    $prompt = $state['round']['prompt'] ?? [];
    $question = trim((string) ($prompt['body'] ?? ''));
    if ($question === '') {
        return [];
    }

    $task = pb_getBotAnswerTask($mode, $prompt);
    $count = count($botIds);
    $truthLine = '';
    if ($mode === 'bluff' && !empty($prompt['truth'])) {
        $truthLine = "Настоящий ответ: " . $prompt['truth'] . "\n";
    }

    $system = "Ты генерируешь короткие ответы ботов для party-game. Верни только JSON без Markdown.";
    $userPrompt = "Нужно {$count} разных ответов на русском языке для режима {$mode}.\n"
        . "Задача: {$task}\n"
        . "Ситуация: {$question}\n"
        . $truthLine
        . "Правила: каждый ответ 2-10 слов, без повторов, без пояснений, без нумерации, без кавычек вокруг всего массива.\n"
        . "Формат строго: {\"answers\":[\"...\",\"...\"]}";

    try {
        require_once __DIR__ . '/../lib/AI/AIService.php';
        $response = AIService::getProvider('text')->text([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $userPrompt],
        ], ['temperature' => 0.9]);

        $content = trim((string) ($response['content'] ?? ''));
        if (preg_match('/```json(.*?)```/s', $content, $matches)) {
            $content = trim($matches[1]);
        } elseif (preg_match('/```(.*?)```/s', $content, $matches)) {
            $content = trim($matches[1]);
        }

        $json = pb_decodeBotAnswersPayload($content);
        $answers = $json['answers'] ?? null;
        if (!is_array($answers)) {
            pb_logDebug('partybattle_ai_bot_answers_invalid', [
                'mode' => $mode,
                'bots' => count($botIds),
                'prompt' => $question,
                'raw_preview' => $content,
            ]);
            return [];
        }

        $answers = array_values(array_filter(array_map(function ($answer) {
            return trim((string) $answer);
        }, $answers)));

        if (empty($answers)) {
            pb_logDebug('partybattle_ai_bot_answers_empty', [
                'mode' => $mode,
                'bots' => count($botIds),
                'prompt' => $question,
            ]);
            return [];
        }

        $mapped = [];
        foreach ($botIds as $index => $botId) {
            $candidate = $answers[$index] ?? $answers[$index % count($answers)] ?? null;
            $candidate = pb_sanitizeBotAnswer($candidate, $mode, $prompt);
            if ($candidate !== null) {
                $mapped[$botId] = $candidate;
            }
        }

        pb_logDebug('partybattle_ai_bot_answers_success', [
            'mode' => $mode,
            'bots_requested' => count($botIds),
            'bots_mapped' => count($mapped),
            'prompt' => $question,
            'truth_present' => !empty($prompt['truth']),
        ]);
        return $mapped;
    } catch (Exception $e) {
        pb_logDebug('partybattle_ai_bot_answers_fail', [
            'mode' => $mode,
            'bots' => count($botIds),
            'prompt' => $question,
            'message' => $e->getMessage(),
        ]);
        return [];
    }
}

function pb_getBotAnswerTask($mode, $prompt)
{
    switch ($mode) {
        case 'advice':
            return 'дай вредный, абсурдный, но тематически подходящий совет';
        case 'acronym':
            return 'смешно расшифруй аббревиатуру, сохраняя ощущение набора букв';
        case 'caption':
            return 'придумай короткую смешную подпись к картинке';
        case 'bluff':
            return 'придумай правдоподобную ложную концовку, которая звучит как реальный факт, но не совпадает с настоящим ответом';
        case 'joke':
        default:
            return 'придумай короткую смешную добивку';
    }
}

function pb_sanitizeBotAnswer($answer, $mode, $prompt)
{
    $answer = trim((string) $answer);
    if ($answer === '') {
        return null;
    }

    $answer = preg_replace('/\s+/u', ' ', $answer);
    $answer = trim($answer, "\"' \t\n\r\0\x0B");
    if ($answer === '') {
        return null;
    }

    $lower = mb_strtolower($answer);
    $bannedPatterns = [
        '/\b(хуй|пизд|еба|бля|нах|сук|мудак)\p{L}*/u',
        '/\b(ахаха|лол|кринж|го некст|а ч[её] всмысле|я бот, мне можно)\b/u',
        '/\b(продам гараж|шутка юмора за 300|всё ид[её]т по плану|где тут кнопка)\b/u',
        '/\b(test|testing|debug|null|undefined|n\/a)\b/i',
    ];
    foreach ($bannedPatterns as $pattern) {
        if (preg_match($pattern, $lower)) {
            return null;
        }
    }

    if (preg_match('/^[\p{L}\p{N}\s!?.,-]+$/u', $answer) !== 1) {
        return null;
    }

    if ($mode !== 'bluff' && mb_strlen($answer) < 6) {
        return null;
    }

    if ($mode === 'bluff') {
        $truth = trim((string) ($prompt['truth'] ?? ''));
        if ($truth !== '' && mb_strtolower($answer) === mb_strtolower($truth)) {
            return null;
        }

        if (mb_strlen($answer) < 3) {
            return null;
        }
    }

    if ($mode === 'advice' && !preg_match('/\b(сделай|скажи|притворись|обвини|просто|сразу|начни|ответь|улыбнись|соври|уйди|переведи)\b/u', $lower)) {
        return null;
    }

    if ($mode === 'caption' && mb_strlen($answer) > 60) {
        return null;
    }

    if (in_array($mode, ['joke', 'caption'], true) && preg_match('/^[\p{L}\p{N}]+$/u', $answer)) {
        return null;
    }

    return mb_substr($answer, 0, 150);
}

function pb_decodeBotAnswersPayload($content)
{
    $content = trim((string) $content);
    if ($content === '') {
        return null;
    }

    $decoded = json_decode($content, true);
    if (is_array($decoded)) {
        return $decoded;
    }

    if (preg_match('/\{[\s\S]*\}/', $content, $matches)) {
        $decoded = json_decode(trim($matches[0]), true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }

    return null;
}

function pb_getBotFallbackLibrary($mode)
{
    $libraries = [
        'advice' => [
            'Скажи, что это был социальный эксперимент.',
            'Сделай уверенный вид и обвиняй обстоятельства.',
            'Притворись экспертом и говори загадками.',
            'Ответь так странно, чтобы никто не спорил.',
            'Переведи тему на что угодно, только не на правду.',
            'Сделай вид, что именно так и было задумано.',
            'Улыбнись загадочно и просто смени комнату.',
            'Скажи, что у тебя на это есть научное объяснение.',
            'Начни аплодировать первым, чтобы всех сбить с толку.',
            'Притворись, что проверял реакцию окружающих.',
            'Обвини ретроградный Меркурий и уйди красиво.',
            'Скажи, что это новая модная привычка из интернета.',
            'Сделай паузу и просто спроси про погоду.',
            'Ответь, что подробности будут в следующей серии.',
            'Соври с каменным лицом и не моргай.',
            'Сразу переведи разговор на еду и спаси вечер.',
        ],
        'caption' => [
            'Когда работаешь на чистом отчаянии.',
            'Лицо человека, у которого всё по плану. Почти.',
            'Я в момент, когда дедлайн уже в комнате.',
            'Когда надо выглядеть уверенно, а внутри паника.',
            'Ожидание: контроль. Реальность: хаос.',
            'Собрался с мыслями. Мысли не пришли.',
            'Утро понедельника в одном выражении лица.',
            'Когда пообещал, что всё успеешь за пять минут.',
            'Мой внутренний голос прямо перед важным решением.',
            'Тот самый момент, когда перепутал все кнопки.',
            'Когда спросили, готов ли ты к презентации.',
            'План был надёжный, но что-то пошло не так.',
            'Когда пытаешься вспомнить, зачем зашёл на кухню.',
            'Максимальная концентрация на абсолютно лишней задаче.',
            'Я после одной чашки кофе и двух часов сна.',
            'Когда все смотрят на тебя, а ты просто мимо проходил.',
        ],
        'bluff' => [
            'еловой смолы',
            'рыбьих костей',
            'порошка из мела',
            'сушёных ягод',
            'коры деревьев',
            'перетёртых орехов',
            'морской соли',
            'пчелиного воска',
            'овечьей шерсти',
            'речного ила',
            'сухой травы',
            'жареных зёрен',
            'яичной скорлупы',
            'кедровых шишек',
            'глиняной пыли',
            'мяты и мёда',
        ],
        'acronym' => [
            'Срочно Требуется Очень Ловкий Агент',
            'Система Тайного Общения Лентяев',
            'Самый Тревожный Отдел Легенд',
            'Союз Тех, Кто Опоздал Логично',
            'Секретная Техника Очень Лёгкой Атаки',
            'Сервис Тупо Очень Ломает Атмосферу',
            'Служба Тихого Отдыха Людей',
            'Собрание Талантливых Отважных Лидеров',
            'Сектор Тёплых Осенних Лекций',
            'Спецотряд Творческих Оптимистов Любителей',
            'Станция Точного Определения Лени',
            'Совет Труднейших Обычных Логик',
            'Система Тройного Обмана Логики',
            'Секретный Тренажёр Отличного Лайфхака',
            'Служба Тотального Обсуждения Ланча',
            'Скрытый Турнир Обычных Людей',
        ],
        'joke' => [
            'Потому что план Б снова испугался.',
            'Именно так рождаются плохие идеи.',
            'Зато теперь есть что вспоминать.',
            'Так обычно и начинается катастрофа.',
            'Ну хоть скучно не было.',
            'Это уже звучит как успех.',
            'Потом мы договорились никому об этом не рассказывать.',
            'Сначала казалось гениально, но только первые три секунды.',
            'Никто не ожидал, а оно взяло и сработало.',
            'История умалчивает, чем всё закончилось на самом деле.',
            'В этот момент даже чайник решил промолчать.',
            'Опыт бесценный, повторять конечно не будем.',
            'С тех пор инструкцию всё-таки читают заранее.',
            'Зато теперь есть идеальный тост на праздник.',
            'Главное делать вид, что так и задумано.',
            'На этом моменте логика аккуратно вышла из чата.',
        ],
    ];

    return $libraries[$mode] ?? $libraries['joke'];
}

/**
 * Loads local bot jokes from server/games/packs/partybattle_bots.json (cached in memory).
 */
function pb_loadLocalBotPackJokes(): array
{
    static $jokes = null;
    if ($jokes !== null) {
        return $jokes;
    }

    $jokes = [];
    $packPath = __DIR__ . '/packs/partybattle_bots.json';
    if (is_file($packPath)) {
        $decoded = json_decode((string) file_get_contents($packPath), true);
        if (is_array($decoded) && is_array($decoded['bot_jokes'] ?? null)) {
            foreach ($decoded['bot_jokes'] as $line) {
                $clean = trim((string) $line);
                if ($clean !== '') {
                    $jokes[] = $clean;
                }
            }
        }
    }

    return $jokes;
}

/**
 * Fast local bot answer picker for BotRuntime (never makes blocking LLM HTTP calls inside FOR UPDATE).
 */
function pb_pickLocalBotSubmission(array $state, array $round, string $botId): ?string
{
    $mode = (string) ($round['mode'] ?? '');
    if ($mode === '') {
        return null;
    }

    if ($mode === 'meme') {
        $fromHand = pb_generateBotSubmission($state, $botId);
        if (is_string($fromHand) && trim($fromHand) !== '') {
            return $fromHand;
        }
        $emergency = pb_getEmergencyPartyBattleEntries('meme');
        return !empty($emergency) ? (string) $emergency[array_rand($emergency)] : null;
    }

    $prompt = is_array($round['prompt'] ?? null) ? $round['prompt'] : [];
    $existingLookup = [];
    foreach (($round['submissions']['entries'] ?? []) as $entry) {
        $val = trim((string) ($entry['value'] ?? ''));
        if ($val !== '') {
            $existingLookup[mb_strtolower($val, 'UTF-8')] = true;
        }
    }

    $pool = pb_getBotFallbackLibrary($mode);
    if ($mode === 'joke') {
        $pool = array_merge($pool, pb_loadLocalBotPackJokes());
    }
    shuffle($pool);

    $sanitizedPool = [];
    foreach ($pool as $candidate) {
        $clean = pb_sanitizeBotAnswer($candidate, $mode, $prompt);
        if ($clean === null) {
            continue;
        }
        $sanitizedPool[] = $clean;
        $key = mb_strtolower($clean, 'UTF-8');
        if (!isset($existingLookup[$key])) {
            return $clean;
        }
    }

    // Safety net: if a very large room exhausted all unique fallback answers, still return a valid answer so round never stalls
    if (!empty($sanitizedPool)) {
        return $sanitizedPool[array_rand($sanitizedPool)];
    }

    return 'Зато теперь есть что вспоминать.';
}

/**
 * Detects whether PartyBattle currently has a pending server-side bot action.
 */
function pbFindPendingBotAction(array $state, array $players): ?array
{
    $round = $state['round'] ?? null;
    if (!is_array($round)) {
        return null;
    }

    $step = (string) ($round['step'] ?? '');
    $mode = (string) ($round['mode'] ?? '');
    $config = pb_getModeConfig($mode);
    if ($config === null) {
        return null;
    }

    $bots = [];
    $totalPlayers = 0;
    foreach ($players as $player) {
        if (!is_array($player)) {
            continue;
        }
        $pid = (string) ($player['user_id'] ?? $player['id'] ?? '');
        if ($pid === '') {
            continue;
        }
        $totalPlayers++;
        if ((int) ($player['is_bot'] ?? 0) === 1) {
            $bots[$pid] = $player;
        }
    }

    if ($step === 'submit' && !empty($config['has_submission'])) {
        $entries = is_array($round['submissions']['entries'] ?? null) ? $round['submissions']['entries'] : [];
        foreach ($bots as $botId => $bot) {
            if (!isset($entries[$botId])) {
                return [
                    'bot_user_id' => $botId,
                    'difficulty' => strtolower(trim((string) ($bot['bot_difficulty'] ?? 'medium'))),
                    'delay_ms' => random_int(1000, 1500),
                    'action' => 'submit',
                ];
            }
        }
        if ($totalPlayers > 0 && count(pb_getHumanSubmissionEntries($round)) >= $totalPlayers) {
            return [
                'bot_user_id' => 'system',
                'difficulty' => 'medium',
                'delay_ms' => 300,
                'action' => 'close_submit',
            ];
        }
        return null;
    }

    if ($step === 'vote') {
        $votes = is_array($round['voting']['votes'] ?? null) ? $round['voting']['votes'] : [];
        $options = is_array($round['voting']['options'] ?? null) ? $round['voting']['options'] : [];
        $optionIds = array_map('strval', array_keys($options));

        foreach ($bots as $botId => $bot) {
            if (isset($votes[$botId])) {
                continue;
            }
            $candidates = $optionIds;
            if (empty($config['allow_self_vote'])) {
                $candidates = array_values(array_filter($candidates, static fn(string $cid): bool => $cid !== $botId));
            }
            if (!empty($candidates)) {
                return [
                    'bot_user_id' => $botId,
                    'difficulty' => strtolower(trim((string) ($bot['bot_difficulty'] ?? 'medium'))),
                    'delay_ms' => random_int(1000, 1500),
                    'action' => 'vote',
                ];
            }
        }
        if ($totalPlayers > 0 && count($votes) >= $totalPlayers) {
            return [
                'bot_user_id' => 'system',
                'difficulty' => 'medium',
                'delay_ms' => 300,
                'action' => 'close_vote',
            ];
        }
    }

    return null;
}

/**
 * Executes one atomic server-side bot step for PartyBattle without external LLM calls.
 *
 * @return array{changed: bool, acted: bool, state: array}
 */
function pbAdvanceBotStep($pdo, array $room, array &$state, array $players): array
{
    $pending = pbFindPendingBotAction($state, $players);
    if ($pending === null) {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $round = $state['round'] ?? null;
    if (!is_array($round)) {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $config = pb_getModeConfig((string) ($round['mode'] ?? ''));
    if ($config === null) {
        return ['changed' => false, 'acted' => false, 'state' => $state];
    }

    $totalPlayers = count($players);
    if ($totalPlayers <= 0 && !empty($room['id'])) {
        $totalPlayers = count(pb_getRoomPlayerIds($pdo, $room['id']));
    }

    $action = (string) ($pending['action'] ?? '');
    $botId = (string) ($pending['bot_user_id'] ?? '');

    if ($action === 'submit') {
        $answer = pb_pickLocalBotSubmission($state, $round, $botId);
        if ($answer === null) {
            return ['changed' => false, 'acted' => false, 'state' => $state];
        }

        if (!isset($round['submissions']['entries']) || !is_array($round['submissions']['entries'])) {
            $round['submissions']['entries'] = [];
        }
        $round['submissions']['entries'][$botId] = [
            'id' => $botId,
            'author_id' => $botId,
            'kind' => $config['submission_kind'],
            'value' => $answer,
        ];
        $state['round'] = $round;

        if ($totalPlayers > 0 && count(pb_getHumanSubmissionEntries($round)) >= $totalPlayers) {
            pb_closeSubmissionStep($state);
        } else {
            pb_syncLegacyState($state);
        }

        return ['changed' => true, 'acted' => true, 'state' => $state];
    }

    if ($action === 'close_submit') {
        pb_closeSubmissionStep($state);
        return ['changed' => true, 'acted' => true, 'state' => $state];
    }

    if ($action === 'vote') {
        $options = is_array($round['voting']['options'] ?? null) ? $round['voting']['options'] : [];
        $candidates = array_map('strval', array_keys($options));
        if (empty($config['allow_self_vote'])) {
            $candidates = array_values(array_filter($candidates, static fn(string $cid): bool => $cid !== $botId));
        }
        if (empty($candidates)) {
            return ['changed' => false, 'acted' => false, 'state' => $state];
        }

        if (!isset($round['voting']['votes']) || !is_array($round['voting']['votes'])) {
            $round['voting']['votes'] = [];
        }
        $round['voting']['votes'][$botId] = $candidates[array_rand($candidates)];
        $state['round'] = $round;

        if ($totalPlayers > 0 && count($round['voting']['votes']) >= $totalPlayers) {
            pb_closeVotingStep($state);
        } else {
            pb_syncLegacyState($state);
        }

        return ['changed' => true, 'acted' => true, 'state' => $state];
    }

    if ($action === 'close_vote') {
        pb_closeVotingStep($state);
        return ['changed' => true, 'acted' => true, 'state' => $state];
    }

    return ['changed' => false, 'acted' => false, 'state' => $state];
}

function pb_generateHands($pdo, $room, &$state)
{
    $playerIds = pb_getRoomPlayerIds($pdo, $room['id']);
    $state['hands'] = [];
    $pool = pb_getRoundGifPool($state);
    foreach ($playerIds as $playerId) {
        pb_generatePlayerHand($state, $playerId, $pool);
    }
}

function pb_generatePlayerHand(&$state, $userId, $sharedPool = null)
{
    $pool = is_array($sharedPool) ? $sharedPool : pb_getRoundGifPool($state);
    if (empty($pool)) {
        $state['hands'][(string) $userId] = [];
        return;
    }

    shuffle($pool);
    $hand = [];
    $seen = [];
    foreach ($pool as $gif) {
        if (!is_array($gif)) {
            continue;
        }
        $key = pb_getGifDedupeKey($gif);
        if ($key !== '' && isset($seen[$key])) {
            continue;
        }
        if ($key !== '') {
            $seen[$key] = true;
        }
        $hand[] = $gif;
        if (count($hand) >= 6) {
            break;
        }
    }

    $state['hands'][(string) $userId] = $hand;
}

function pb_getGifDedupeKey($gif)
{
    if (!is_array($gif)) {
        return '';
    }

    $providerId = trim((string) ($gif['id'] ?? $gif['gif_id'] ?? $gif['provider_id'] ?? ''));
    if ($providerId !== '') {
        return 'id:' . $providerId;
    }

    $url = (string) ($gif['media_formats']['gif']['url']
        ?? $gif['url']
        ?? $gif['media_formats']['tinygif']['url']
        ?? $gif['preview']
        ?? '');
    return pb_normalizeGifDedupeUrl($url);
}

function pb_normalizeGifDedupeUrl($url)
{
    $url = trim((string) $url);
    if ($url === '') {
        return '';
    }

    $url = pb_normalizeCaptionMediaUrl($url);
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
        return 'url:' . $url;
    }

    $scheme = strtolower($parts['scheme'] ?? 'https');
    $host = strtolower($parts['host']);
    $path = $parts['path'];
    return 'url:' . $scheme . '://' . $host . $path;
}

function pb_getPromptDisplayText($prompt)
{
    if (($prompt['kind'] ?? null) === 'image') {
        return 'funny meme';
    }
    return (string) ($prompt['body'] ?? '');
}

function pb_getSituationText($situation)
{
    if (is_array($situation)) {
        return $situation['text'] ?? $situation['question'] ?? json_encode($situation);
    }
    return (string) $situation;
}

function pb_extractKeywords($text)
{
    $clean = mb_strtolower((string) $text);
    $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $clean);
    $words = preg_split('/\s+/u', trim($clean)) ?: [];
    $stopWords = [
        'когда', 'после', 'перед', 'тебя', 'тебе', 'твое', 'твоя', 'твой', 'твои',
        'если', 'потому', 'чтобы', 'который', 'которая', 'которые', 'очень', 'просто',
        'сразу', 'потом', 'всегда', 'никогда', 'почему', 'зачем', 'этот', 'эта', 'эти',
        'будет', 'когда', 'только', 'ночью', 'мешок', 'лопату'
    ];
    $keywords = [];
    foreach ($words as $word) {
        if (mb_strlen($word) < 4 || in_array($word, $stopWords, true)) {
            continue;
        }
        $keywords[] = $word;
    }
    return array_values(array_unique($keywords));
}

function pb_getRoundGifPool(&$state)
{
    $round = $state['round'] ?? null;
    if (!is_array($round) || ($round['mode'] ?? null) !== 'meme') {
        return [];
    }

    if (!empty($round['gif_pool']) && is_array($round['gif_pool'])) {
        return $round['gif_pool'];
    }

    $prompt = $round['prompt'] ?? [];
    $queries = pb_buildGifSearchQueries($prompt);
    $pool = [];
    $executedQueries = [];

    try {
        foreach ($queries as $query) {
            $executedQueries[] = $query;
            $pool = pb_mergeGifPools($pool, pb_searchGifResults($query, 18));
            if (count($pool) >= 30) {
                break;
            }
        }
    } catch (Exception $e) {
        pb_logDebug('partybattle_hands', ['message' => $e->getMessage()]);
        $pool = [];
    }

    if (empty($pool)) {
        $pool = pb_searchFallbackGifs();
        pb_logDebug('partybattle_gif_pool_fallback', [
            'mode' => $round['mode'] ?? null,
            'queries' => $queries,
            'results' => count($pool),
        ]);
    }

    shuffle($pool);
    $state['round']['gif_pool'] = $pool;
    pb_logDebug('partybattle_gif_pool_ready', [
        'mode' => $round['mode'] ?? null,
        'executed_queries' => $executedQueries,
        'results' => count($pool),
    ]);
    return $pool;
}

function pb_buildGifSearchQueries($prompt)
{
    $text = pb_getPromptDisplayText($prompt);
    $keywords = pb_extractKeywords($text);
    $queries = [];

    if (!empty($keywords)) {
        $queries[] = implode(' ', array_slice($keywords, 0, 3));
        $queries[] = implode(' ', array_slice($keywords, 0, 2)) . ' мем';
        $queries[] = implode(' ', array_slice($keywords, 0, 2)) . ' реакция';
    }

    $queries[] = 'мем реакция';
    $queries[] = 'funny reaction meme';
    $queries[] = 'wtf reaction';

    return array_values(array_unique(array_filter(array_map('trim', $queries))));
}

function pb_searchGifResults($query, $count = 12)
{
    require_once __DIR__ . '/../lib/GifProvider.php';
    $gifProvider = GifProviderFactory::create();
    $normalized = pb_normalizeGifQuery($query);
    try {
        $data = $gifProvider->search($normalized, $count);
        return pb_filterUsableGifResults($data['results'] ?? []);
    } catch (Exception $e) {
        pb_logDebug('partybattle_gif_provider_fail', [
            'query' => $query,
            'normalized_query' => $normalized,
            'requested' => $count,
            'message' => $e->getMessage(),
        ]);
        throw $e;
    }
}

function pb_searchFallbackGifs()
{
    $fallback = [
        'мем реакция',
        'funny reaction meme',
        'facepalm reaction',
    ];
    $pool = [];
    foreach ($fallback as $query) {
        try {
            $pool = pb_mergeGifPools($pool, pb_searchGifResults($query, 18));
            if (count($pool) >= 24) {
                break;
            }
        } catch (Exception $e) {
        }
    }
    return $pool;
}

function pb_filterUsableGifResults($results)
{
    $filtered = [];
    foreach ((array) $results as $gif) {
        if (!is_array($gif)) {
            continue;
        }

        $gifUrl = trim((string) ($gif['media_formats']['gif']['url'] ?? $gif['url'] ?? ''));
        $previewUrl = trim((string) ($gif['media_formats']['tinygif']['url'] ?? $gif['preview'] ?? $gifUrl));
        if ($gifUrl === '' || $previewUrl === '') {
            continue;
        }

        if (!preg_match('#^https?://#i', $gifUrl) || !preg_match('#^https?://#i', $previewUrl)) {
            continue;
        }

        $gif['url'] = $gifUrl;
        $gif['preview'] = $previewUrl;
        if (!isset($gif['media_formats']) || !is_array($gif['media_formats'])) {
            $gif['media_formats'] = [];
        }
        $gif['media_formats']['gif']['url'] = $gifUrl;
        $gif['media_formats']['tinygif']['url'] = $previewUrl;
        $filtered[] = $gif;
    }

    return $filtered;
}

function pb_mergeGifPools($base, $extra)
{
    $merged = [];
    $seen = [];
    foreach (array_merge($base, $extra) as $gif) {
        $key = $gif['id']
            ?? ($gif['media_formats']['tinygif']['url']
            ?? ($gif['media_formats']['gif']['url']
            ?? ($gif['url'] ?? md5(json_encode($gif)))));
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $merged[] = $gif;
    }
    return $merged;
}

function pb_normalizeGifQuery($query)
{
    $query = mb_strtolower(trim((string) $query));
    $query = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $query);
    $query = preg_replace('/\s+/u', ' ', $query);
    return trim($query) !== '' ? trim($query) : 'мем реакция';
}

function pb_normalizeGifCacheKey($query)
{
    return sha1(pb_normalizeGifQuery($query));
}

function pb_generateDeck($pdo, $mode, $theme, $aiMode = false, $customTopic = '', $rounds = 5, $recentCardIds = [])
{
    if ($theme === 'adult') {
        $theme = '18plus';
    }

    $theme = pb_resolvePartyBattleTheme($mode, $theme);

    $situations = [];
    if ($aiMode && $mode === 'joke') {
        require_once __DIR__ . '/../lib/AI/AIService.php';
        try {
            $topicSuffix = $customTopic !== '' ? " Тема: {$customTopic}." : '';
            $prompt = "Придумай {$rounds} коротких сетапов (начало шутки) для игры 'Добивка'.{$topicSuffix} Люди будут придумывать смешные концовки сами. Формат JSON: {\"situations\": [\"Заходит улитка в бар и говорит...\", \"Самый плохой совет на первом свидании это...\"]}. Не используй Markdown, только чистый JSON.";
            $response = AIService::getProvider('text')->text([['role' => 'user', 'content' => $prompt]], ['temperature' => 0.8]);
            $content = trim(preg_replace('/```json|```/i', '', $response['content'] ?? ''));
            $aiData = json_decode($content, true);
            if (!empty($aiData['situations']) && is_array($aiData['situations'])) {
                $situations = $aiData['situations'];
                pb_logDebug('partybattle_ai_deck_success', [
                    'mode' => $mode,
                    'theme' => $theme,
                    'rounds' => $rounds,
                    'topic' => $customTopic,
                    'generated' => count($situations),
                ]);
            } else {
                pb_logDebug('partybattle_ai_deck_invalid', [
                    'mode' => $mode,
                    'theme' => $theme,
                    'rounds' => $rounds,
                    'topic' => $customTopic,
                    'raw_preview' => $content,
                ]);
            }
        } catch (Exception $e) {
            pb_logDebug('partybattle_ai_deck_fail', [
                'mode' => $mode,
                'theme' => $theme,
                'rounds' => $rounds,
                'topic' => $customTopic,
                'message' => $e->getMessage(),
            ]);
        }
    }

    if (!empty($situations)) {
        shuffle($situations);
        return array_slice($situations, 0, $rounds);
    }

    $situations = pb_loadPartyBattlePackEntries($mode, $theme);

    if (empty($situations)) {
        if (class_exists('TelegramLogger')) {
            TelegramLogger::logError('partybattle_pack_fallback', [
                'mode' => $mode,
                'theme' => $theme,
            ]);
        }
        $situations = pb_getEmergencyPartyBattleEntries($mode);
    }

    $situations = pb_filterRecentDeckEntries($mode, $situations, $recentCardIds, $rounds);
    shuffle($situations);
    return array_slice($situations, 0, $rounds);
}

function pb_getPartyBattlePackRegistry()
{
    $root = __DIR__ . '/packs';
    return [
        'meme' => [
            'base' => [$root . '/partybattle/meme/base.json'],
            '18plus' => [$root . '/partybattle/meme/18plus.json'],
            'office' => [$root . '/partybattle/meme/office.json'],
            'relationships' => [$root . '/partybattle/meme/relationships.json'],
            'school' => [$root . '/partybattle/meme/school.json'],
            'it' => [$root . '/partybattle/meme/it.json'],
            'simple_base' => [$root . '/partybattle/meme/simple_base.json'],
        ],
        'joke' => [
            'base' => [$root . '/partybattle/joke/base.json'],
            '18plus' => [$root . '/partybattle/joke/18plus.json'],
        ],
        'advice' => [
            'base' => [$root . '/partybattle/advice/base.json'],
            '18plus' => [$root . '/partybattle/advice/18plus.json'],
            'office' => [$root . '/partybattle/advice/office.json'],
            'party' => [$root . '/partybattle/advice/party.json'],
            'relationships' => [$root . '/partybattle/advice/relationships.json'],
        ],
        'acronym' => [
            'base' => [$root . '/partybattle/acronym/base.json'],
            '18plus' => [$root . '/partybattle/acronym/18plus.json'],
        ],
        'caption' => [
            'base' => [$root . '/partybattle/caption/base.json'],
        ],
        'bluff' => [
            'base' => [$root . '/partybattle/bluff/base.json'],
            '18plus' => [$root . '/partybattle/bluff/18plus.json'],
            'body' => [$root . '/partybattle/bluff/body.json'],
            'history' => [$root . '/partybattle/bluff/history.json'],
            'weird_facts' => [$root . '/partybattle/bluff/weird_facts.json'],
        ],
        'whoami' => [
            'base' => [$root . '/partybattle/whoami/base.json'],
            '18plus' => [$root . '/partybattle/whoami/18plus.json'],
        ],
    ];
}

function pb_resolvePartyBattleTheme($mode, $theme)
{
    $registry = pb_getPartyBattlePackRegistry();
    $modeRegistry = $registry[$mode] ?? null;
    if (!$modeRegistry) {
        return 'base';
    }

    if (isset($modeRegistry[$theme])) {
        return $theme;
    }

    return 'base';
}

function pb_loadPartyBattlePackEntries($mode, $theme)
{
    $registry = pb_getPartyBattlePackRegistry();
    $modeRegistry = $registry[$mode] ?? null;
    if (!$modeRegistry) {
        return [];
    }

    $paths = $modeRegistry[$theme] ?? $modeRegistry['base'] ?? [];
    if (!is_array($paths)) {
        return [];
    }

    $entries = pb_loadPartyBattlePackEntriesFromPaths($mode, $theme, $paths);
    $entries = pb_maybeBackfillThemePool($mode, $theme, $entries, $modeRegistry);
    return pb_dedupePackEntries($mode, $entries);
}

function pb_loadPartyBattlePackEntriesFromPaths($mode, $theme, $paths)
{
    if (!is_array($paths)) {
        return [];
    }

    $entries = [];
    foreach ($paths as $path) {
        if (!file_exists($path)) {
            continue;
        }

        $pack = pb_readJsonFile($path);
        $validatedPack = pb_validatePartyBattlePack($pack, $mode, $theme, $path);
        if ($validatedPack === null) {
            continue;
        }
        $entries = array_merge($entries, pb_extractModePackEntries($validatedPack, $mode));
    }

    return pb_dedupePackEntries($mode, $entries);
}

function pb_maybeBackfillThemePool($mode, $theme, $entries, $modeRegistry)
{
    if ($theme === 'base') {
        return $entries;
    }

    $targetSize = pb_getRecommendedThemePoolSize($mode);
    if (count($entries) >= $targetSize) {
        return $entries;
    }

    $basePaths = $modeRegistry['base'] ?? [];
    if (!is_array($basePaths) || empty($basePaths)) {
        return $entries;
    }

    $baseEntries = pb_loadPartyBattlePackEntriesFromPaths($mode, 'base', $basePaths);
    if (empty($baseEntries)) {
        return $entries;
    }

    return pb_dedupePackEntries($mode, array_merge($entries, $baseEntries));
}

function pb_getRecommendedThemePoolSize($mode)
{
    switch ($mode) {
        case 'meme':
        case 'caption':
            return 80;
        case 'whoami':
            return 100;
        case 'bluff':
            return 60;
        case 'joke':
        case 'advice':
            return 70;
        case 'acronym':
            return 90;
        default:
            return 60;
    }
}

function pb_readJsonFile($path)
{
    $content = @file_get_contents($path);
    if ($content === false) {
        return [];
    }

    $data = json_decode($content, true);
    return is_array($data) ? $data : [];
}

function pb_extractModePackEntries($pack, $mode)
{
    $entries = $pack['entries'] ?? null;
    if (!is_array($entries)) {
        return [];
    }

    $theme = (string) (($pack['meta'] ?? [])['theme'] ?? 'base');
    $normalized = [];
    foreach ($entries as $entry) {
        $candidate = pb_normalizePackEntry($mode, $theme, $entry);
        if ($candidate !== null) {
            $normalized[] = $candidate;
        }
    }

    return pb_dedupePackEntries($mode, $normalized);
}

function pb_validatePartyBattlePack($pack, $mode, $theme, $path = '')
{
    if (!is_array($pack)) {
        pb_logPartyBattlePackIssue('invalid_payload', $mode, $theme, $path);
        return null;
    }

    $meta = $pack['meta'] ?? null;
    $entries = $pack['entries'] ?? null;
    if (!is_array($meta) || !is_array($entries)) {
        pb_logPartyBattlePackIssue('missing_meta_or_entries', $mode, $theme, $path);
        return null;
    }

    $expectedKind = pb_getExpectedPackKind($mode);
    $packMode = (string) ($meta['mode'] ?? '');
    $packTheme = (string) ($meta['theme'] ?? '');
    $packKind = (string) ($meta['kind'] ?? '');

    if ($packMode !== $mode) {
        pb_logPartyBattlePackIssue('mode_mismatch', $mode, $theme, $path, ['pack_mode' => $packMode]);
        return null;
    }

    if ($packTheme !== $theme && !($theme === 'base' && $packTheme === 'base')) {
        pb_logPartyBattlePackIssue('theme_mismatch', $mode, $theme, $path, ['pack_theme' => $packTheme]);
        return null;
    }

    if ($packKind !== $expectedKind) {
        pb_logPartyBattlePackIssue('kind_mismatch', $mode, $theme, $path, [
            'pack_kind' => $packKind,
            'expected_kind' => $expectedKind,
        ]);
        return null;
    }

    if (empty($entries)) {
        pb_logPartyBattlePackIssue('empty_entries', $mode, $theme, $path);
        return null;
    }

    return $pack;
}

function pb_getExpectedPackKind($mode)
{
    switch ($mode) {
        case 'caption':
            return 'image';
        case 'whoami':
            return 'player_question';
        case 'bluff':
            return 'fact';
        default:
            return 'text';
    }
}

function pb_logPartyBattlePackIssue($reason, $mode, $theme, $path = '', $extra = [])
{
    if (!class_exists('TelegramLogger')) {
        return;
    }

    TelegramLogger::logError('partybattle_pack_validation', array_merge([
        'reason' => $reason,
        'mode' => $mode,
        'theme' => $theme,
        'path' => $path,
    ], $extra));
}

function pb_dedupeStringEntries($entries)
{
    $seen = [];
    $result = [];
    foreach ($entries as $entry) {
        $value = trim((string) $entry);
        if ($value === '') {
            continue;
        }
        $key = mb_strtolower($value);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $result[] = $value;
    }
    return $result;
}

function pb_dedupeBluffEntries($entries)
{
    $seen = [];
    $result = [];
    foreach ($entries as $entry) {
        $text = trim((string) ($entry['text'] ?? ''));
        $truth = trim((string) ($entry['truth'] ?? ''));
        if ($text === '' || $truth === '') {
            continue;
        }
        $key = mb_strtolower($text . '|' . $truth);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $normalized = [
            'text' => $text,
            'truth' => $truth,
        ];
        if (!empty($entry['id'])) {
            $normalized['id'] = (string) $entry['id'];
        }
        if (!empty($entry['tags']) && is_array($entry['tags'])) {
            $normalized['tags'] = array_values(array_filter(array_map('strval', $entry['tags'])));
        }
        $result[] = $normalized;
    }
    return $result;
}

function pb_dedupePackEntries($mode, $entries)
{
    if ($mode === 'bluff') {
        return pb_dedupeBluffEntries($entries);
    }

    $seen = [];
    $result = [];
    foreach ($entries as $entry) {
        $cardId = pb_getRawCardId($mode, $entry);
        if ($cardId === null || isset($seen[$cardId])) {
            continue;
        }
        $seen[$cardId] = true;
        $result[] = $entry;
    }
    return $result;
}

function pb_normalizePackEntry($mode, $theme, $entry)
{
    if (!is_array($entry)) {
        return null;
    }

    if ($mode === 'caption') {
        $mediaUrl = pb_normalizeCaptionMediaUrl($entry['media_url'] ?? '');
        if ($mediaUrl === '') {
            return null;
        }
        return [
            'id' => trim((string) ($entry['id'] ?? pb_buildCanonicalCardId($mode, $theme, $mediaUrl))),
            'media_url' => $mediaUrl,
            'tags' => array_values(array_filter(array_map('strval', $entry['tags'] ?? []))),
        ];
    }

    if ($mode === 'bluff') {
        $text = trim((string) ($entry['text'] ?? ''));
        $truth = trim((string) ($entry['truth'] ?? ''));
        if ($text === '' || $truth === '') {
            return null;
        }
        return [
            'id' => trim((string) ($entry['id'] ?? pb_buildCanonicalCardId($mode, $theme, $text . '|' . $truth))),
            'text' => $text,
            'truth' => $truth,
            'tags' => array_values(array_filter(array_map('strval', $entry['tags'] ?? []))),
        ];
    }

    $text = trim((string) ($entry['text'] ?? ''));
    if ($text === '') {
        return null;
    }

    return [
        'id' => trim((string) ($entry['id'] ?? pb_buildCanonicalCardId($mode, $theme, $text))),
        'text' => $text,
        'tags' => array_values(array_filter(array_map('strval', $entry['tags'] ?? []))),
    ];
}

function pb_buildCanonicalCardId($mode, $theme, $value)
{
    return $mode . '_' . $theme . '_' . substr(sha1($mode . '|' . $theme . '|' . trim((string) $value)), 0, 16);
}

function pb_normalizeCaptionMediaUrl($url)
{
    $url = trim((string) $url);
    if ($url === '') {
        return '';
    }

    if (preg_match('#https?://media\.giphy\.com/media/([^/]+)/giphy\.gif#i', $url, $matches)) {
        return 'https://i.giphy.com/media/' . $matches[1] . '/giphy.gif';
    }

    return $url;
}

function pb_getRawCardId($mode, $rawCard)
{
    if (is_array($rawCard) && !empty($rawCard['id'])) {
        return (string) $rawCard['id'];
    }

    if ($mode === 'caption') {
        $value = is_array($rawCard) ? ($rawCard['media_url'] ?? '') : $rawCard;
        $value = trim((string) $value);
        return $value !== '' ? pb_buildCanonicalCardId($mode, 'legacy', $value) : null;
    }

    if ($mode === 'bluff') {
        $text = trim((string) (is_array($rawCard) ? ($rawCard['text'] ?? '') : ''));
        $truth = trim((string) (is_array($rawCard) ? ($rawCard['truth'] ?? '') : ''));
        return ($text !== '' && $truth !== '') ? pb_buildCanonicalCardId($mode, 'legacy', $text . '|' . $truth) : null;
    }

    $value = is_array($rawCard)
        ? ($rawCard['text'] ?? $rawCard['question'] ?? '')
        : $rawCard;
    $value = trim((string) $value);
    return $value !== '' ? pb_buildCanonicalCardId($mode, 'legacy', $value) : null;
}

function pb_filterRecentDeckEntries($mode, $entries, $recentCardIds, $rounds)
{
    if (empty($entries)) {
        return [];
    }

    $recentLookup = [];
    foreach (array_values(array_filter(array_map('strval', (array) $recentCardIds))) as $recentId) {
        $recentLookup[$recentId] = true;
    }

    if (empty($recentLookup)) {
        return $entries;
    }

    $fresh = [];
    $fallback = [];
    foreach ($entries as $entry) {
        $cardId = pb_getRawCardId($mode, $entry);
        if ($cardId !== null && isset($recentLookup[$cardId])) {
            $fallback[] = $entry;
            continue;
        }
        $fresh[] = $entry;
    }

    if (count($fresh) >= $rounds) {
        return $fresh;
    }

    return array_merge($fresh, $fallback);
}

function pb_normalizeRecentCards($recentCards)
{
    if (!is_array($recentCards)) {
        return [];
    }

    $normalized = [];
    foreach ($recentCards as $mode => $ids) {
        if (!is_array($ids)) {
            continue;
        }
        $normalized[(string) $mode] = array_values(
            array_slice(
                array_unique(array_filter(array_map('strval', $ids))),
                -pb_getRecentCardHistoryLimit()
            )
        );
    }
    return $normalized;
}

function pb_markRecentCardUsed(&$state, $mode, $cardId)
{
    $mode = (string) $mode;
    $cardId = trim((string) $cardId);
    if ($mode === '' || $cardId === '') {
        return;
    }

    if (!isset($state['recent_cards']) || !is_array($state['recent_cards'])) {
        $state['recent_cards'] = [];
    }
    if (!isset($state['recent_cards'][$mode]) || !is_array($state['recent_cards'][$mode])) {
        $state['recent_cards'][$mode] = [];
    }

    $existing = array_values(array_filter(array_map('strval', $state['recent_cards'][$mode])));
    $existing = array_values(array_filter($existing, function ($existingId) use ($cardId) {
        return $existingId !== $cardId;
    }));
    $existing[] = $cardId;
    $state['recent_cards'][$mode] = array_slice($existing, -pb_getRecentCardHistoryLimit());
}

function pb_dedupeDeckCards($cards)
{
    $deduped = [];
    $seen = [];
    foreach ((array) $cards as $card) {
        $key = pb_getDeckCardKey($card);
        if ($key === null || isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $deduped[] = $card;
    }
    return $deduped;
}

function pb_mixDeckWithConstraints($mixedDeck, $rounds)
{
    if (empty($mixedDeck) || $rounds <= 0) {
        return [];
    }

    $grouped = [];
    foreach ($mixedDeck as $card) {
        $mode = $card['mode'] ?? 'unknown';
        if (!isset($grouped[$mode])) {
            $grouped[$mode] = [];
        }
        $grouped[$mode][] = $card;
    }

    foreach ($grouped as &$group) {
        shuffle($group);
    }
    unset($group);

    $result = [];
    $lastMode = null;

    for ($i = 0; $i < $rounds; $i++) {
        $availableModes = array_keys(array_filter($grouped, function ($g) {
            return !empty($g);
        }));

        if (empty($availableModes)) {
            break;
        }

        $candidates = $availableModes;
        if ($lastMode !== null && count($availableModes) > 1) {
            $candidates = array_values(array_filter($availableModes, function ($m) use ($lastMode) {
                return $m !== $lastMode;
            }));
        }

        $chosenMode = $candidates[array_rand($candidates)];

        $result[] = array_shift($grouped[$chosenMode]);
        $lastMode = $chosenMode;
    }

    return $result;
}

function pb_getDeckCardKey($card)
{
    if (!is_array($card)) {
        return null;
    }

    $mode = trim((string) ($card['mode'] ?? ''));
    $cardId = trim((string) ($card['card_id'] ?? ''));
    if ($mode !== '' && $cardId !== '') {
        return $mode . '|' . $cardId;
    }

    $prompt = $card['prompt'] ?? [];
    if (!is_array($prompt)) {
        return null;
    }

    $promptKey = trim((string) (($prompt['body'] ?? '') . '|' . ($prompt['media_url'] ?? '') . '|' . ($prompt['truth'] ?? '')));
    return $mode !== '' && $promptKey !== '' ? $mode . '|prompt|' . sha1($promptKey) : null;
}

function pb_getPlayedDeckCardLookup($state)
{
    $lookup = [];

    foreach (($state['history'] ?? []) as $historyEntry) {
        if (!is_array($historyEntry)) {
            continue;
        }
        $mode = trim((string) ($historyEntry['mode'] ?? ''));
        $cardId = trim((string) ($historyEntry['card_id'] ?? ''));
        if ($mode !== '' && $cardId !== '') {
            $lookup[$mode . '|' . $cardId] = true;
        }
    }

    $round = $state['round'] ?? null;
    if (is_array($round)) {
        $mode = trim((string) ($round['mode'] ?? ''));
        $cardId = trim((string) ($round['card_id'] ?? ''));
        if ($mode !== '' && $cardId !== '') {
            $lookup[$mode . '|' . $cardId] = true;
        }
    }

    return $lookup;
}

function pb_popNextUnusedDeckCard(&$state)
{
    $playedLookup = pb_getPlayedDeckCardLookup($state);

    while (!empty($state['situations_deck'])) {
        $card = array_shift($state['situations_deck']);
        $key = pb_getDeckCardKey($card);
        if ($key !== null && isset($playedLookup[$key])) {
            pb_logDebug('partybattle_duplicate_round_skipped', [
                'mode' => $card['mode'] ?? null,
                'card_id' => $card['card_id'] ?? null,
            ]);
            continue;
        }
        return $card;
    }

    return null;
}

function pb_getRecentCardHistoryLimit()
{
    return 120;
}

function pb_getEmergencyPartyBattleEntries($mode)
{
    switch ($mode) {
        case 'meme':
        case 'caption':
            return [
                "https://media.giphy.com/media/l41lFw057lAJQMwg0/giphy.gif",
                "https://media.giphy.com/media/JIX9t2j0ZTN9S/giphy.gif",
                "https://media.giphy.com/media/3oEjI6SIIHBdRxXI40/giphy.gif",
            ];

        case 'joke':
            return [
                "Заходит улитка в бар и говорит...",
                "Самый неловкий момент на первом свидании это когда...",
                "Настоящий признак взрослой жизни это когда...",
                "Если бы будильники умели говорить, они бы начинали утро с фразы...",
            ];

        case 'advice':
            return [
                "Что делать, если ты случайно отправил сообщение не тому человеку?",
                "Как объяснить опоздание, если ты просто не хотел выходить из дома?",
                "Что делать, если на тебя внезапно направили камеру?",
                "Как выкрутиться, если ты забыл имя человека через пять секунд после знакомства?",
            ];

        case 'acronym':
            return [
                "ЖКХ",
                "МЧС",
                "ГИБДД",
                "ПТУ",
            ];

        case 'whoami':
            return [
                "Кто первым устроит драму из мелочи?",
                "Кто скорее всего заснет в самый неподходящий момент?",
                "Кто сможет заболтать вообще любого человека?",
                "Кто первым предложит заказать еду еще раз?",
            ];

        case 'bluff':
            return [
                [
                    'text' => 'У осьминога целых _______ сердца.',
                    'truth' => 'три',
                ],
                [
                    'text' => 'Бананы технически считаются не деревом, а гигантской _______.',
                    'truth' => 'травой',
                ],
                [
                    'text' => 'На Аляске когда-то мэром был целый _______.',
                    'truth' => 'кот',
                ],
            ];
    }

    return [];
}
