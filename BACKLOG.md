# Backlog

Статус обновлён 2026-12-16 на HEAD `3df54f8` (`main`) + локальная ветка `security-fairness-moodon-rebrand`. P1 — Scheduled Games COMPLETE: P1-A deployed, production cron и реальная automatic Telegram delivery подтверждены владельцем. P2 COMPLETE; P3 — текущий активный продуктовый приоритет. Приоритеты и реализованные foundations: [FUTURE_WORK.md](FUTURE_WORK.md). Новый общий аудит не проводился; отражены только изменения этой ветки и ранее известные issues.

## Telegram integration (P2) — COMPLETE

- [x] Room invite → Rich Messages.
- [x] Scheduled reminders/state notifications → Rich Messages; scheduled custom emoji deployed.
- [x] Friendship request/accepted notifications → Rich Messages.

Friendship native Telegram spot-check — deferred/non-blocking (подтверждённый product status).

## Sharing (P3) — текущий активный приоритет

- [ ] Провести real-device QA обычного share и Story на Telegram Android/iOS: public PNG, кириллица, отмена, API availability и fallback при недоступном media.
- [ ] Довести visual/product polish существующей share-card: длинные имена/outcome, титулы, читаемость и CTA.
- [ ] Согласовать invite/deep-link и CTA после финала, в том числе когда исходная комната уже закрыта; определить политику Story widget_link (сейчас только опциональное поле provider).
- [x] P3.1: normal share fallback при ошибке генерации/API и throw/rejection `shareToStory`, максимум один раз за Story attempt; локальный regression smoke, без production QA/deploy.
- [ ] Выбрать подходящие следующие игры для shared provider (Bunker, Blokus, Minesweeper BR, Spyfall, Backgammon, WordClash Party пока без регистрации). Отсутствие provider само по себе не баг; для Bunker сначала определить итог/history payload.

## Technical / security (P4)

Открытые issues подтверждены через GitHub на 2026-10-03. Они не объявляются blocker’ами продуктовых задач без отдельного доказательства.

### Выполнено локально 2026-12-16 (без deploy/production QA)

- [x] HTTP-доступ к `logs/` и `server/logs/` закрыт правилами `.htaccess` (`mod_rewrite` + `mod_alias`); кэш токенов и audit-файлы больше не отдаются как статика.
- [x] Проверка TLS-сертификата включена во всех cURL-вызовах (`server/lib/*`); `VERIFYHOST=2`.
- [x] `action_get_state` не отдаёт `password` hash и `ip_hash` комнаты.
- [x] Blokus: сервер принимает только форму, соответствующую `getPieceDefinitions()` (8 симметрий), а не произвольный набор клеток.
- [x] Проекции состояния: BrainBattle (активный ответ и история, проверка ответа сервером), Bunker (`bunker_features`/`threats`, скрытые чужие карты), PartyBattle (чужие руки, будущие карты, скрытые ответы и авторство). Новые раунды PartyBattle используют непрозрачные ID анонимного голосования.
- [x] Regression tests: `tests/blokus_shape_validation_test.php`, `tests/brainbattle_projection_test.php`, `tests/bunker_projection_test.php`, `tests/partybattle_projection_test.php`, `tests/security_transport_config_test.php`, `tests/brainbattle_answer_privacy_smoke.js`.
- [x] Рекомендации по безопасности Telegram-прокси: скрывать токены в пути URL, заголовках и логах; ограничить срок хранения и доступ к логам, разрешённые методы API, мониторить ошибки и ротировать токен при подозрении на утечку. Расширенная локальная записка `docs/tgproxy-security.md` находится в игнорируемой папке.
- [x] Публичное имя **Mood On** в UI, метаданных, шаблонах, боте, share/payment и актуальной документации; технические идентификаторы (`PartyGamesApp`, `pgb`, bot username) сохранены.

### Открыто после аудита

- [ ] Whitelist типов и rate limit реакций в `action_send_reaction` (сейчас `type`/`payload` принимаются без ограничений).
- [ ] BrainBattle: отдельно проверить полные игровые сценарии мини-игр и защиту от автоматизации. Стимулы игр на память доступны клиенту по необходимости, а клиентские измерения времени не являются доказательством честности.
- [ ] Per-user AI quota для `action_generate_content`; проверить, что `GIGACHAT_TOKEN_LIMIT` задан в production, и покрыть Yandex/HF.
- [ ] Требовать `auth_date` в `checkTmaAuth` (сейчас проверяется только при наличии).
- [ ] Перевести polling событий на курсор `room_events.id` вместо окна 3 секунды.
- [ ] Перед rollout PartyBattle дождаться завершения ранее начатых матчей: старые раунды без nonce используют legacy ID для совместимости. Проверить полный игровой цикл и голосование нескольких клиентов.
- [ ] [#3 Safely move session DDL out of request path](https://github.com/AntonioMarreti/party-games/issues/3).
- [ ] [#4 Add Telegram bot webhook secret rollout](https://github.com/AntonioMarreti/party-games/issues/4): rollout и проверка webhook configuration отдельно от наличия кода.
- [ ] [#6 Review CSP frame-ancestors for Telegram Mini App](https://github.com/AntonioMarreti/party-games/issues/6).
- [ ] Передача `BOT_TOKEN` вне URL стороннего прокси — только после подтверждения поддержки владельцем прокси.

## QA / content later (P5)

- [ ] [#7 QA Bug Reporter v2](https://github.com/AntonioMarreti/party-games/issues/7).
- [ ] Новая ручная production QA Durak: 2–5 игроков, 36/52, throw-in/transfer, все сложности ботов, final/stats/rematch и non-host exit. Июльский MVP report этого не подтверждает.
- [ ] Party Battle: review и решение о подключении существующих Whoami `cinema/friendship/office/party/provocative` и Joke `office/relationships/party` (файлы есть, registry их не использует).
- [ ] Party Battle: curated advice batches, live-feedback для bluff и curated caption visual expansion; joke/meme развивать generation/curation-first. Детали в [content strategy](tools/parsers/partybattle_content_strategy.md).

WordClash target dictionaries и DB-backed active targets/suggestions/audit уже реализованы; старая задача создания targets снята. Это не подтверждение состояния production DB.

Устаревшая проверка Backgammon в `tests/post_game_provider_coverage_batch2_smoke.js` исправлена: заголовок проверяется в finish modal, а не в controls bar.

## Deferred maintenance / data policy

- [ ] Добавить maintenance cleanup `expired/cancelled` scheduled records старше 90 дней и связанных reminder/subscription данных после отдельного product/data retention decision. Cleanup не реализован и сознательно отложен; не блокирует Scheduled Games completion (P1).
