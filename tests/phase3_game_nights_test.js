const assert = require('assert');
const { groupHistoryIntoGameNights } = require('../js/modules/history-manager.js');

const pAnton = { id: 1, display_name: 'Антон', is_self: true, is_bot: 0, is_friend: false };
const pLena = { id: 2, display_name: 'Лена', is_self: false, is_bot: 0, is_friend: true };
const pMaks = { id: 3, display_name: 'Макс', is_self: false, is_bot: 0, is_friend: true };
const pOlya = { id: 4, display_name: 'Оля', is_self: false, is_bot: 0, is_friend: false };
const pBot = { id: -1, display_name: 'Бот', is_self: false, is_bot: 1, is_friend: false };

const history = [
    // Evening 1 (20:45, 20:10, 19:30) — same company (Anton + Lena + Maks), gaps <= 3h
    {
        id: 105,
        game_type: 'bunker',
        created_at: '2026-12-28 20:45:00',
        final_position: 1,
        final_score: 220,
        players_count: 3,
        participants: [pAnton, pLena, pMaks],
        human_player_ids: [1, 2, 3],
        friend_ids: [2, 3]
    },
    {
        id: 104,
        game_type: 'partybattle',
        created_at: '2026-12-28 20:10:00',
        final_position: 2,
        final_score: 140,
        players_count: 3,
        participants: [pAnton, pLena, pMaks],
        human_player_ids: [1, 2, 3],
        friend_ids: [2, 3]
    },
    {
        id: 103,
        game_type: 'spyfall',
        created_at: '2026-12-28 19:30:00',
        final_position: 1,
        final_score: 180,
        players_count: 4,
        participants: [pAnton, pLena, pOlya, pBot],
        human_player_ids: [1, 2, 4],
        friend_ids: [2]
    },
    // Same day, > 3 hours earlier (14:00) — must be a separate single game
    {
        id: 102,
        game_type: 'durak',
        created_at: '2026-12-28 14:00:00',
        final_position: 1,
        final_score: 90,
        players_count: 2,
        participants: [pAnton, pLena],
        human_player_ids: [1, 2],
        friend_ids: [2]
    },
    // Solo with bots 20 minutes earlier (13:40) — only 1 overlapping human (Anton), must stay single
    {
        id: 101,
        game_type: 'brainbattle',
        created_at: '2026-12-28 13:40:00',
        final_position: 1,
        final_score: 310,
        players_count: 2,
        participants: [pAnton, pBot],
        human_player_ids: [1],
        friend_ids: []
    }
];

const grouped = groupHistoryIntoGameNights(history);

assert.strictEqual(grouped.length, 3, 'Expected 1 Game Night + 2 standalone games');
assert.strictEqual(grouped[0].type, 'night', 'First group must be a Game Night');
assert.strictEqual(grouped[0].gamesCount, 3, 'Game Night must contain 3 games');
assert.strictEqual(grouped[0].winsCount, 2, 'Game Night must count 2 wins');
assert.strictEqual(grouped[0].lastGameType, 'bunker', 'lastGameType must be newest game in evening');
assert.deepStrictEqual(grouped[0].uniqueGameNames, ['Бункер', 'Party Battle', 'Шпион']);
assert.deepStrictEqual(grouped[0].crew.friendIds.sort((a, b) => a - b), [2, 3], 'Crew friendIds must merge friends');
assert.deepStrictEqual(grouped[0].crew.otherHumanIds.sort((a, b) => a - b), [2, 3, 4], 'Crew otherHumanIds must exclude self & bots');

assert.strictEqual(grouped[1].type, 'single', 'Game >3h away must remain single');
assert.strictEqual(grouped[1].entry.item.id, 102);

assert.strictEqual(grouped[2].type, 'single', 'Solo game with <2 common humans must remain single');
assert.strictEqual(grouped[2].entry.item.id, 101);
assert.strictEqual(grouped[2].crew.otherHumanIds.length, 0, 'Solo game must have 0 other humans');

console.log('PASS: phase3_game_nights_test');
