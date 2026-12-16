# Global WebSocket broadcast example

`fork_exchange_server.php` runs multiple workers with
`CLI::FORK_EXCHANGE | CLI::FORK_INFINITY`. A WebSocket message is sent to
clients handled by the same worker and encoded as a newline-delimited JSON
record on that worker's exchange channel. The PHPRoll parent relays complete
records to the other workers, which then deliver them to their local clients.

The Unix `service` socket accepts the same records as an external publisher.
The `payload` field is base64 so text messages containing newlines remain
intact across the newline-delimited transport. Each record must end with `\n`:

```json
{"payload":"aGVsbG8="}
```

Run from the PHPSocket project directory. PHP must have `pcntl` and `posix`;
PHPRoll must be installed through Composer or available in the sibling
`phproll-master` directory (override with `PHPRoll_DIR`). Pick an unused
service-socket path:

```sh
PHPSOCKET_SERVICE_SOCKET=/tmp/phpsocket-broadcast.sock \
PHPRoll_DIR=../phproll-master php examples/fork_exchange_server.php \
  --host=127.0.0.1 --port=18001 --thread=4 start
```

Publish a message to it with Python:

```python
import base64
import json
import os
import socket

service_path = os.environ["PHPSOCKET_SERVICE_SOCKET"]
record = json.dumps({"payload": base64.b64encode(b"hello").decode()}) + "\n"

with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as service:
    service.connect(service_path)
    service.sendall(record.encode())
```

Run the publisher with the same `PHPSOCKET_SERVICE_SOCKET` value. The service
socket is created with mode `0660`; restrict access through its filesystem
owner and group. The example refuses to replace an existing socket path. Stop
the foreground server with Ctrl-C.

Run `python3 tests/run.py` to check local-only broadcasts in the regular server
and cross-worker plus Unix-service broadcasts in this example.


## Проверка

`python3 tests/examples_handshake_test.py` — устойчивость рукопожатия всех серверов; `bench/examples.load.py` — производительность (см. `bench/README.md`).


## Общая электронная таблица

`SpreadsheetServer.php` + `spreadsheet.html` — несколько человек одновременно правят одну таблицу (формулы на сервере, версии ячеек и
конфликты, вставка/удаление строк и столбцов, курсоры участников, сохранение в файл). Подробно: [spreadsheet/README.md](spreadsheet/README.md).
Порт по умолчанию 18005, путь `/sheet`.
