# PHPSocket PHP backend script for RIA (Rich Internet Application) / SPA (Single-page Application) frontend

**composer.json**
```json
{
    "repositories": [
    {
        "url": "git@github.com:bermud-ru/phpsocket.git",
        "type": "git"
    },
    {
        "url": "git@github.com:bermud-ru/phproll.git",
        "type": "git"
    },
    {
        "url": "git@github.com:bermud-ru/jsroll.git",
        "type": "git"
    }
    ],
    "require": {
      "bermud-ru/phpsocket":"*@dev",
      "bermud-ru/phproll":"*@dev",
      "bermud-ru/jsroll":"*@dev"
    },

    "scripts": {
        "post-install-cmd": [
            "./vendor/bermud-ru/jsroll/post-install",
            "./vendor/bermud-ru/phproll/post-install",
            "./vendor/bermud-ru/phpsocket/post-install"
        ],
        "post-update-cmd": [
            "./vendor/bermud-ru/jsroll/post-update",
            "./vendor/bermud-ru/phproll/post-update",
            "./vendor/bermud-ru/phpsocket/post-update"
        ]
    },
    "install": {
        "address": "127.0.0.1",
        "domain": "wsserver.server"
    }
}
```

**CLI lunch**
```
php server.php --port=8001 --host=10.0.1.231 --thread=4
```

## Passkey session example

`examples/PasskeySessionServer.php` demonstrates an authenticated WebSocket
session after PHPRest has verified a passkey. It validates the existing
`Xcode` cookie against `public.users` and requires an exact `Origin` match.
The WebSocket does not issue or verify WebAuthn challenges and ignores
client messages; use REST as the authentication authority.

Set `APP_URL`, `DB_NAME`, `DB_HOST`, `DB_PORT`, `DB_USER`, and `DB_PASS`, then
start the sample server:

```bash
php examples/PasskeySessionServer.php --host=127.0.0.1 --port=8000 --thread=1 start
```

Serve `examples/passkey-session.html` from the same origin as dashboard-web
after signing in. The browser sends the existing `/app`-scoped Xcode cookie
to the WebSocket handshake. For HTTPS deployments, set `WS_TLS_CERT` to a
certificate PEM file or terminate TLS at a trusted reverse proxy.

## Live chart stream example

`examples/ChartStreamServer.php` publishes the same synthetic snapshot schema
as dashboard-web's PHPRest endpoint. It sends one update per second to
WebSocket clients at `/charts`; the stream is restricted to the configured
`APP_URL` origin and does not read or store application data.

From the PHPSocket project directory, start it with:

```bash
APP_URL=http://localhost:8080 php examples/ChartStreamServer.php --host=127.0.0.1 --port=18002 --thread=1 start
```

The client is `jsroll-master/examples/charts/backend.html`. Select
**PHPSocket stream** after serving that page from dashboard-web's origin.
Set `DASHBOARD_APP_DIR` and `PHPRoll_DIR` if the sibling project folders are
not in their default locations. For HTTPS, provide a readable `WS_TLS_CERT`
PEM file or expose the configured port through a trusted TLS reverse proxy.

## Simple chat example

`examples/ChatServer.php` broadcasts JSON chat events to every connected
WebSocket client. The jsroll page is
`jsroll-master/examples/chat/websocket.html`; the Python CLI is
`examples/chat_cli.py`. The demo keeps messages in memory and is not an
authenticated or persistent chat service.

Build the PHP image from the dashboard-web project, then start the chat server
container (the dashboard web demo should serve the jsroll examples on port
8080):

```bash
docker build -t dashboard-web-chat-demo:local \
  -f dashboard-web/docker/php/Dockerfile dashboard-web

docker run -d --name phpsocket-chat-demo \
  -p 127.0.0.1:18003:18003 \
  -e APP_URL=http://localhost:8080 \
  -e DASHBOARD_APP_DIR=/srv/app \
  -e PHPRoll_DIR=/srv/app/vendor/bermud-ru/phproll \
  -v "$PWD/phpsocket-master/examples:/srv/app/examples:ro" \
  dashboard-web-chat-demo:local \
  php /srv/app/examples/ChatServer.php --host=0.0.0.0 --port=18003 --thread=1 start
```

Open `http://localhost:8080/examples/chat/websocket.html`. Install the CLI
dependency and connect a Python client with:

```bash
python3 -m pip install -r phpsocket-master/examples/requirements-chat.txt
python3 phpsocket-master/examples/chat_cli.py --name "Python CLI"
```

Use `/quit` to leave the interactive client. For a one-message smoke test,
pass `--message "Привет из Python"`; the CLI waits for its broadcast and exits.
Both browser and CLI send the exact `APP_URL` origin during the WebSocket
handshake. The chat port is published on localhost only. Stop the server with
`docker stop phpsocket-chat-demo`.

If you do not want to install Python dependencies on the host, run the CLI
inside a temporary Python container:

```bash
docker run --rm -it \
  -v "$PWD/phpsocket-master/examples:/workspace:ro" -w /workspace \
  python:3.12-slim sh -lc \
  'python -m pip install -r requirements-chat.txt && python chat_cli.py --url ws://host.docker.internal:18003/chat --origin http://localhost:8080'
```

## Safe console UI simulation

`examples/ConsoleDemoServer.php` and
`jsroll-master/examples/console/terminal.html` demonstrate a terminal-shaped
jsroll UI over PHPSocket. This is intentionally a mock: the displayed
Bash/sh/PowerShell profiles are fixed demo choices, not detected installed
shells. The server does not spawn a shell or execute input. It returns static
answers only for `help`, `whoami`, `pwd`, `date`, `uname`, and `clear`;
other input receives a safe rejection.
The jsroll page places the command prompt inside the terminal window, keeps a
bounded command history (Up/Down), and supports Ctrl+L to clear the display and
Ctrl+C to clear the current input line.

From the parent directory containing `dashboard-web`, `jsroll-master`, and
`phpsocket-master`, start both demo services. The PHPSocket service uses the
shared `dashboard-web-chat-demo:local` PHP image; build it first if it is not
already available locally:

```bash
docker build -t dashboard-web-chat-demo:local \
  -f dashboard-web/docker/php/Dockerfile dashboard-web
docker compose -f phpsocket-master/examples/docker-compose.console.yml up -d
```

Open `http://localhost:8081/examples/console/terminal.html`. Follow the backend
logs with `docker compose -f phpsocket-master/examples/docker-compose.console.yml logs -f websocket`;
stop both containers with `docker compose -f phpsocket-master/examples/docker-compose.console.yml down`.

The Python WebSocket client for this same simulation is
`examples/console_cli.py`. Install its dependency and connect interactively:

```bash
python3 -m pip install -r phpsocket-master/examples/requirements-console.txt
python3 phpsocket-master/examples/console_cli.py --profile bash
```

Use `/shell` to change the demo profile, `/quit` to disconnect, or run one
fixed demo response and exit:

```bash
python3 phpsocket-master/examples/console_cli.py --profile powershell --command whoami
```

If Python dependencies should stay outside the host, run the CLI in a temporary
container:

```bash
docker run --rm \
  -v "$PWD/phpsocket-master/examples:/workspace:ro" -w /workspace \
  python:3.12-slim sh -lc \
  'python -m pip install -r requirements-console.txt && python console_cli.py --url ws://host.docker.internal:18004/console --origin http://localhost:8081 --profile bash'
```

