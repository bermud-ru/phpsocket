import base64
import os
from pathlib import Path
import shutil
import socket
import subprocess
import sys
import tempfile
import time


ROOT = Path(__file__).resolve().parents[1]
SERVER_SCRIPT = ROOT / "tests" / "ws_server.php"
CLIENT_TESTS = ROOT / "tests" / "ws_client_test.py"
HOST = os.environ.get("PHPSOCKET_TEST_HOST", "127.0.0.1")


def choose_port():
    with socket.socket() as probe:
        probe.bind((HOST, 0))
        return probe.getsockname()[1]


def wait_for_server(process, host, port, log):
    request = (
        "GET / HTTP/1.1\r\n"
        f"Host: {host}:{port}\r\n"
        "Upgrade: websocket\r\n"
        "Connection: Upgrade\r\n"
        f"Sec-WebSocket-Key: {base64.b64encode(os.urandom(16)).decode()}\r\n"
        "Sec-WebSocket-Version: 13\r\n\r\n"
    ).encode()
    deadline = time.monotonic() + 15

    while time.monotonic() < deadline:
        if process.poll() is not None:
            log.seek(0)
            raise RuntimeError(f"WebSocket server exited early:\n{log.read()}")

        try:
            with socket.create_connection((host, port), timeout=0.5) as probe:
                probe.settimeout(1)
                probe.sendall(request)
                response = bytearray()
                while b"\r\n\r\n" not in response:
                    chunk = probe.recv(1024)
                    if not chunk:
                        break
                    response.extend(chunk)
                if b" 101 " in response:
                    return
        except OSError:
            time.sleep(0.1)

    log.seek(0)
    raise RuntimeError(f"WebSocket server did not become ready:\n{log.read()}")


def run_case(php, workers, server_script=SERVER_SCRIPT, test_names=(), exchange=False):
    host = HOST
    configured_port = os.environ.get("PHPSOCKET_TEST_PORT")
    port = int(configured_port) if configured_port else choose_port()
    env = os.environ.copy()
    env["PHPSOCKET_TEST_HOST"] = host
    env["PHPSOCKET_TEST_PORT"] = str(port)
    env["PHPSOCKET_TEST_WORKERS"] = str(workers)
    env["PHPSOCKET_TEST_EXCHANGE"] = "1" if exchange else "0"
    env.setdefault("PHPRoll_DIR", str(ROOT.parent / "phproll-master"))

    with tempfile.TemporaryDirectory() as temp_dir:
        if workers > 1:
            env["PHPSOCKET_TEST_HOLD_MARKER"] = str(Path(temp_dir) / "worker-holding")
        env["PHPSOCKET_SERVICE_SOCKET"] = str(Path(temp_dir) / "service.sock")

        with tempfile.TemporaryFile(mode="w+t") as log:
            server = subprocess.Popen(
                [
                    php,
                    str(server_script),
                    f"--host={host}",
                    f"--port={port}",
                    f"--thread={workers}",
                    "start",
                ],
                cwd=ROOT,
                env=env,
                stdout=log,
                stderr=subprocess.STDOUT,
            )
            try:
                wait_for_server(server, host, port, log)
                command = [sys.executable, str(CLIENT_TESTS)]
                command.extend(test_names)
                result = subprocess.run(
                    command,
                    cwd=ROOT,
                    env=env,
                    timeout=60,
                    check=False,
                )
                if result.returncode:
                    log.seek(0)
                    sys.stderr.write(log.read())
                return result.returncode
            finally:
                if server.poll() is None:
                    server.terminate()
                    try:
                        server.wait(timeout=10)
                    except subprocess.TimeoutExpired:
                        server.kill()
                        server.wait()


def main():
    php = shutil.which(os.environ.get("PHP_BINARY", "php"))
    if php is None:
        raise RuntimeError("PHP CLI was not found; set PHP_BINARY to its executable.")

    result = run_case(php, workers=1)
    if result:
        return result
    result = run_case(
        php,
        workers=2,
        test_names=("WebSocketClientTests.test_broadcast_is_worker_local",),
    )
    if result:
        return result
    result = run_case(
        php,
        workers=2,
        server_script=ROOT / "tests" / "ws_exchange_server.php",
        test_names=(
            "WebSocketClientTests.test_broadcast_crosses_workers_with_exchange",
            "WebSocketClientTests.test_unix_service_broadcast_crosses_workers",
        ),
        exchange=True,
    )
    if result:
        return result
    # рукопожатие серверных примеров (examples/): позднее/частичное/молчащее соединение, всплеск, мусор
    result = subprocess.call([sys.executable, str(ROOT / "tests" / "examples_handshake_test.py")])
    if result:
        return result
    # общая таблица: модель (формулы, пересчёт, конфликты, структура), протокол WebSocket и — при наличии node и jsdom — интерфейс
    result = subprocess.call([php, str(ROOT / "tests" / "spreadsheet_model_test.php")])
    if result:
        return result
    result = subprocess.call([sys.executable, str(ROOT / "tests" / "spreadsheet_ws_test.py")])
    if result:
        return result
    node = shutil.which("node")
    if node and subprocess.call([node, "-e", "require('jsdom')"], stderr=subprocess.DEVNULL) == 0:
        return subprocess.call([node, "--test", str(ROOT / "tests" / "spreadsheet_ui_test.js")])
    print("spreadsheet_ui_test.js пропущен: нужны node и пакет jsdom (npm i jsdom; либо NODE_PATH=...)")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except (OSError, RuntimeError, subprocess.TimeoutExpired) as error:
        raise SystemExit(str(error))
