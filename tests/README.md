# PHPSocket integration tests

The tests start one- and two-worker WebSocket servers and exercise the same
handshake, open, close, read, and broadcast flow used by `dashboard-web`'s
`srv.php` and `srv-v1.php`. Each fixture keeps a separate WebSocket wrapper per
client so per-connection parser state and sender identity remain independent.

Requirements:

- PHP CLI with `pcntl` and `posix`
- Python 3.9+ and the `websockets` package
- PHPRoll sources beside this repository, or `PHPRoll_DIR` pointing to them

Run from the PHPSocket repository:

```sh
python3 -m pip install -r tests/requirements.txt
python3 tests/run.py
```

The runner selects a free local port and starts/stops its own servers. It checks
the HTTP upgrade, open greeting, peer broadcast, ping/pong, fragmented messages,
70 KB frames, worker-local delivery, and global delivery through the
`FORK_EXCHANGE` example and its Unix service socket. Set `PHPSOCKET_TEST_HOST`,
`PHPSOCKET_TEST_PORT`, `PHP_BINARY`, or `PHPRoll_DIR` to override the defaults.

`tests/examples_handshake_test.py` (запускается из `run.py`, только stdlib) проверяет рукопожатие серверных примеров из `examples/`:
запрос позже `accept()` и по частям, всплеск 150 подключений, молчащий сосед, мусорный ввод; `PasskeySessionServer` — при заданном `DB_PASS`
(мусорные cookie `Xcode` не должны останавливать воркер).

Общая таблица (`examples/SpreadsheetServer.php`): `php tests/spreadsheet_model_test.php` (модель, без зависимостей), `python3 tests/spreadsheet_ws_test.py`
(протокол) и `node --test tests/spreadsheet_ui_test.js` (интерфейс в jsdom против настоящего сервера; нужен `npm i jsdom`, либо `NODE_PATH=…/node_modules`).
`run.py` запускает все три; UI-тест пропускается, если нет node или jsdom.
