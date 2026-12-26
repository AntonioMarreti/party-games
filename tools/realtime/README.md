# Mood On | WebSocket для dev

PHP выдаёт участнику комнаты подписанный билет на 45 секунд с каждым get_state.
Событие changed вызывает обновление через тот же API. При смене комнаты или
выходе клиент закрывает подписку. Отозванный билет до истечения срока может
получать только сигнал об активности. При сбое сервиса сигнал может потеряться. Повторная
сверка в лобби происходит примерно раз в 9 секунд, в игре каждые 3 секунды.
Окно реакций в БД составляет 3 секунды, поэтому доставка без потерь не гарантирована.

## Закрытый стенд

- Отдельный процесс Node с правами непривилегированного пользователя вне webroot.
  Использовать hub.js, package.json и package-lock.json. Запуск после npm ci --omit=dev --ignore-scripts
  командой node hub.js под systemd с автоматическим перезапуском.
- Одинаковая случайная строка MOODON_WS_KEY (32 случайных байта в hex)
  в окружении процесса и отдельном PHP-FPM pool. Не передавать в HTML.
  При отсутствии ключа PHP сохраняет прежний режим.
- Опциональные переменные окружения (по умолчанию сохраняют настройки dev):
  - PHP: `MOODON_WS_HOST` (по умолчанию `dev.moodon.top`), `MOODON_WS_SOCK` (по умолчанию `/run/moodon-dev-ws.sock`).
  - Hub: `MOODON_WS_PORT` (по умолчанию `9171`), `MOODON_WS_ORIGIN` (по умолчанию `https://dev.moodon.top`).
- Слушать только loopback. TCP 9171 принимает WebSocket, Сокет systemd moodon-dev-ws.socket передаёт процессу дескриптор 3.
  ListenStream=/run/moodon-dev-ws.sock, SocketGroup=partygames, SocketMode=0660.
  PHP на стенде ограничен AF_UNIX.
- В существующий HTTPS server dev.moodon.top добавить location с сохранением
  закрытого доступа стенда. Проверить, что CSP допускает wss для этого хоста.

```nginx
location = /realtime {
    if ($secure_link != "1") { return 403; }
    proxy_set_header Cookie "";
    proxy_pass http://127.0.0.1:9171;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $host;
    proxy_read_timeout 75s;
}
```

Выкладка приложения только через tools/deploy.sh --target=moodon-dev.
Для отключения убрать ключ из пула dev и остановить hub. Миграции не нужны.
Проверки из корня проекта выполняются через node tests/room_realtime_test.mjs
и node tools/realtime/frames.test.js. Они не проверяют сеть, nginx и MySQL.

## Telegram Beta 3594

Direct Link /beta в BotFather должен открывать https://dev.moodon.top/ с корнем
в качестве URL. Стартовая страница передаёт tgWebAppData из фрагмента через
POST /__telegram с того же origin. Подпись Ed25519 проверяется для @moodonapp.
Стабильный login_tma дополнительно проверяет HMAC при создании сессии.
Клиент получает отдельный идентификатор, связанный с зашифрованной HttpOnly
cookie. Для pg_token на dev используется только localStorage.

Nginx выбирает API по подписанному префиксу cookie. Обычная форма /__access
оставляет QA в party_games_test. Telegram-сессии используют основной API через
/run/moodon-beta/api.sock и работают с реальными профилями, комнатами и очками.
Путь /index.php открывается только после проверки доступа. Не выдавать dev
прямой доступ к БД и не переносить токен бота. При сбое основного API
не делать повторную запись или переключение на тестовую БД.

События беты используют смещение 10^12 для изоляции от QA. Стабильный
клиент не публикует события. В смешанных комнатах остаётся сверка раз в 3 с.
Изменения только серверной игровой логики на dev проверяются в режиме QA,
поскольку Telegram-бета использует стабильные правила.
