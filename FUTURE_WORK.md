# Future Work

Status updated at repository HEAD `3df54f8` (`main`) + локальная ветка `security-fairness-moodon-rebrand`.
Дата обновления: 2026-12-16. P1/P2 COMPLETE; текущий первый незавершённый продуктовый приоритет — P3.

Статус P1 основан на выполненном production rollout и подтверждении владельцем cron/реальной automatic Telegram delivery. P2 COMPLETE по подтверждённому product status. В этой ветке выполнен локальный security/fairness pass и начальный ребрендинг **Mood On**; deploy и production QA не выполнялись. Остальные результаты предыдущей сверки сохранены. Конкретные задачи: [BACKLOG.md](BACKLOG.md); ручные сценарии: [smoke checklist](docs/testing/smoke-checklist.md).

## P1 — Scheduled Games — COMPLETE

- Реализованы create/list/subscribe/unsubscribe/reschedule/cancel/open, scheduled deep links и вход в live-room. Targeted `scheduled_<id>` lookup не зависит от общего LIMIT 30 или пустого списка.
- Host открывает комнату начиная с T−5; disabled-copy соответствует времени. Недобор min_players даёт warning. Scheduled game остаётся доступной до T+1h, затем lazy cleanup переводит её в `expired`; orphaned live-room также истекает.
- Active subscribe — idempotent no-op; cancelled → subscribed проверяет capacity и сбрасывает reminder mark. Есть manual reminders с корректными zero/partial/full результатами и cooldown после фактической delivery, уведомления при переносе/отмене/открытии и automatic host/subscriber reminders с marks успешной отправки и MySQL lock.
- P1-A deployed в commit `6f18f79`: migration 018 applied, `scheduled_game_manual_reminders` ready, runtime deploy и SHA-256 verification PASS, asset version 3544. Runtime DDL manual reminders удалён; tests/checks PASS.
- Владелец подтвердил production cron: `/usr/bin/php /home/c68695/lapin.live/www/mpg/server/jobs/send_scheduled_game_reminders.php`, расписание `* * * * *` (каждую минуту), соответствует фиксированному reminder window 5 минут. Реальная automatic Telegram delivery ранее проверена владельцем: host reminder в 19:37 для старта 19:42 и в 23:15 для старта 23:20.

Deferred: maintenance cleanup `expired/cancelled` >90 дней не реализован, требует отдельного product/data retention decision и не блокирует завершение P1.

## P2 — Telegram-native integration — COMPLETE

- Room invite → Rich Messages.
- Scheduled reminders/state notifications → Rich Messages; scheduled custom emoji deployed.
- Friendship request/accepted notifications → Rich Messages.

Friendship native Telegram spot-check — deferred/non-blocking; завершение P2 подтверждено product status.

### Не сейчас

Массовая миграция всех bot messages, изменения gameplay, обязательное внедрение ephemeral messages. Ephemeral — отдельный инструмент для конкретного UX.

## P3 — Post-game sharing completion

Текущий активный приоритет.

### Уже есть

- Общий `GameSummaryProvider`: normal summary, participants/winner/outcome/awards, share text, invite/deep link, rematch hooks и общий UI.
- Registrations: `brainbattle`, `partybattle`, `wordclash`, `durak`, `tictactoe`, `tictactoe_ultimate`.
- Обычный share открывает `t.me/share/url` с текстом и invite URL через Telegram или browser; он не прикладывает PNG к chat message.
- Story вызывает `Telegram.WebApp.shareToStory` с public media URL: provider media либо API `generate_share_card`.
- `server/actions/share.php` генерирует PNG 1080×1920 через GD, хранит в `uploads/share-cards`, возвращает публичный URL; есть reuse по hash и очистка карточек с TTL 7 дней. Router и общий script подключены.
- Если Story API или media URL отсутствует, используется обычный share. P3.1 также покрывает ошибку генерации/API и throw/rejection `shareToStory`: fallback максимум один раз за attempt, успешный Story без fallback (локальный regression smoke; без production QA/deploy). `widget_link` поддержан только при явном `story.widgetLink` provider, автоматически из inviteLink не создаётся.

### Осталось

- Real-device Story/share QA (Telegram/iOS/Android), доступность публичной PNG, GD/шрифты/permissions в production, кириллица, длинные поля и отмена.
- Polish существующей share-card; единый полезный CTA/deep link после финала и закрытия комнаты.
- Выбрать следующую provider coverage по продуктовой пользе: Bunker, Blokus, Minesweeper BR, Spyfall, Backgammon и WordClash Party пока не зарегистрированы. Это не самостоятельные gameplay bugs.
- Для Bunker определить final/history payload перед общим summary: game-specific outro есть, но общего provider нет. Общая history infrastructure поддерживает расширенные поля по доступности схемы; старое утверждение о выполненной production migration 008 не подтверждено в этом reset.

### Не сейчас

Создание visual card generator с нуля, обязательная унификация финалов всех игр, массовый backfill старой истории или replay framework.

## P4 — Technical/security backlog

### Уже есть

Общие lifecycle helpers, guards/idempotency, logging; authoritative Durak и защита roster/stats. Существуют room lifecycle и Durak code regression tests. Это не гарантия всех конкурентных/production сценариев.

Локально (2026-12-16, без deploy):

- Закрыт HTTP-доступ к `logs/` и `server/logs/`; TLS-проверка включена во всех cURL-вызовах.
- `get_state` не отдаёт hash пароля комнаты и `ip_hash`.
- Blokus проверяет форму фигуры на сервере.
- Добавлены проекции BrainBattle (активный ответ и история, клиент получает результат проверки от сервера), Bunker (скрытые деки и чужие нераскрытые карты) и PartyBattle (включая скрытые будущие карты и непрозрачные ID вариантов анонимного голосования в новых раундах) + regression tests.
- Рекомендации по стороннему Telegram-прокси зафиксированы в BACKLOG.md.

### Осталось

Открыты и подтверждены на GitHub:

- [#3 Safely move session DDL out of request path](https://github.com/AntonioMarreti/party-games/issues/3).
- [#4 Add Telegram bot webhook secret rollout](https://github.com/AntonioMarreti/party-games/issues/4).
- [#6 Review CSP frame-ancestors for Telegram Mini App](https://github.com/AntonioMarreti/party-games/issues/6).

Дополнительно открыто по результатам аудита:

- Rate limit/whitelist реакций (`action_send_reaction`).
- BrainBattle: полная игровая QA мини-игр и защита от автоматизации; показанные стимулы можно анализировать программно, а время измеряется клиентом.
- Per-user AI quota; проверить `GIGACHAT_TOKEN_LIMIT` в production и покрыть Yandex/HF.
- Обязательный `auth_date` в `checkTmaAuth`.
- Курсор `room_events.id` вместо 3-секундного окна polling.
- PartyBattle: rollout после завершения ранее начатых матчей (старые раунды без nonce сохраняют legacy ID); нужна проверка полного игрового цикла с несколькими клиентами.
- Передача `BOT_TOKEN` вне URL прокси — только после решения владельца инфраструктуры.

Production schema, webhook secret/configuration и Telegram embedding требуют отдельной проверки. Эти задачи не считаются blanket blocker’ами P1–P3.

### Не сейчас

Большой рефакторинг `app.js`, WebSockets, смена architecture без конкретного regression case.

## Rebranding — Mood On

Публичное имя заменено на **Mood On**; технические идентификаторы (`PartyGamesApp`, `pgb`, `moodonapp`, имена функций/классов) сохранены. Визуальный стиль и графика в этом проходе не менялись.

Ресурсы для будущего редизайна:

- `favicon.png` и `<title>`/favicon в `layout/head.php`.
- Логин-экран `layout/screens/login.php` (иконка `bi-controller`, градиенты в `css/variables.css`).
- Промо-изображения игр: `assets/promo/*` (blockus, backgammon, partybattle, whoami, durak, brainbattle, bunker, minesweeper_br, spyfall, wordclash, tictactoe, ultimate_ttt).
- Арт катастроф Bunker: `img/games/bunker/*.png`.
- Общие токены и стили: `css/variables.css`, `styles.css`, `css/modules/*`, `css/games/*`.
- Генерируемая share-card: `server/actions/share.php` (бренд-лейбл и футер).
- Звуковая айдентика: `sounds/*`.
- Внешние ресурсы: аватар/описание бота в BotFather, обложки Mini App и store-материалы.

## P5 — QA tooling/content/game expansion

### Уже есть

- QA tools, bug-report copy и Scroll QA; [testing docs](docs/testing/tester-guide.md).
- Durak: 2–5 игроков, 36/52, throw-in/transfer, Easy/Medium/Hard bots, server projection, stats/final/rematch и non-host exit. Тесты: `durak_rules_test.php`, `durak_actions_test.php`, `durak_ui_smoke.js`.
- WordClash: JSON targets 850/851/803 для 5/6/7 букв, broad guesses, DB active targets/suggestions/audit и migration 015/016 для seed/blacklist. JSON fallback предусмотрен; создание targets больше не future task. Production seed/blacklist state не проверены.
- Party Battle importer/audit и canonical packs; registry покрывает meme themes, advice themes, bluff themes, остальные режимы — согласно [packs README](server/games/packs/README.md). Файл на диске не равен подключённому pack.

### Осталось

- [#7 QA Bug Reporter v2](https://github.com/AntonioMarreti/party-games/issues/7).
- Новый ручной Durak production pass после июля; historical MVP report сохраняется без переноса старого PASS на новые функции.
- Review/решение о подключении имеющихся Whoami и Joke theme files; advice curation, bluff live-feedback, caption visuals. Staging может отсутствовать локально и в git; durable truth — canonical packs + registry.
- Для joke/meme следовать generation/curation-first, не blind bulk-import. [Content strategy](tools/parsers/partybattle_content_strategy.md).

### Не сейчас

Новые игры без отдельного brief, PWA/TV mode, trust/reputation, широкое AI expansion и рост контента ради количества. Mobile safe-area/Android scroll и thermal-safe QA остаются регулярной проверкой затронутых экранов.
