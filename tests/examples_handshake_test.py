"""
Регрессионные тесты рукопожатия серверных примеров (examples/): Chat, ChartStream, ConsoleDemo, ForkExchange (+ PasskeySession при DB_PASS).

Что проверяется (раньше падало):
  * запрос, пришедший позже accept() или по частям, обслуживается (раньше — отказ: пустой буфер считался «уже апгрейженным»);
  * всплеск одновременных подключений не теряется (раньше при 100 клиентах не проходило до 100 %);
  * молчащее TCP-соединение не блокирует остальных (раньше у ForkExchange воркер замирал на default_socket_timeout = 60 с);
  * мусор в cookie Xcode не останавливает воркер PasskeySessionServer (раньше — SQLSTATE 22021 и «thread stopped!»).

Только стандартная библиотека Python. Запуск:  python3 tests/examples_handshake_test.py
"""
import base64
import os
import signal
import socket
import subprocess
import sys
import threading
import time
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
EX = ROOT / "examples"


def free_port():
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


def request(path, origin=None, cookie=None):
    lines = [f"GET {path} HTTP/1.1", "Host: 127.0.0.1", "Upgrade: websocket", "Connection: Upgrade",
             f"Sec-WebSocket-Key: {base64.b64encode(os.urandom(16)).decode()}", "Sec-WebSocket-Version: 13"]
    if origin:
        lines.append(f"Origin: {origin}")
    if cookie:
        lines.append(f"Cookie: {cookie}")
    return ("\r\n".join(lines) + "\r\n\r\n").encode()


def handshake(port, req, mode="fast", timeout=5.0):
    s = socket.create_connection(("127.0.0.1", port), timeout=timeout)
    try:
        if mode == "delayed":
            time.sleep(0.3)
            s.sendall(req)
        elif mode == "split":
            s.sendall(req[:25])
            time.sleep(0.2)
            s.sendall(req[25:])
        else:
            s.sendall(req)
        data = s.recv(100)
        return data.split(b"\r\n")[0].decode(errors="replace") if data else "closed"
    except (OSError, socket.timeout):
        return "closed/timeout"
    finally:
        s.close()


class Server:
    def __init__(self, script, env=None, workers=1):
        self.port = free_port()
        self.env = {**os.environ, **(env or {}), "PHPSOCKET_PORT": str(self.port)}
        self.script, self.workers = script, workers
        self.log = Path(os.environ.get("TMPDIR", "/tmp")) / f"phpsocket-hs-{self.port}.log"

    def __enter__(self):
        self.logf = open(self.log, "w")
        self.p = subprocess.Popen(["php", str(EX / self.script), "--host=127.0.0.1", f"--port={self.port}", f"--thread={self.workers}", "start"],
                                  env=self.env, stdout=self.logf, stderr=subprocess.STDOUT, preexec_fn=os.setsid, cwd=str(ROOT))
        for _ in range(100):
            if self.p.poll() is not None:
                raise RuntimeError(f"{self.script} не стартовал: {self.log.read_text()[-300:]}")
            try:
                socket.create_connection(("127.0.0.1", self.port), timeout=0.3).close()
                time.sleep(0.2)
                return self
            except OSError:
                time.sleep(0.1)
        raise RuntimeError(f"{self.script}: порт не открылся")

    def __exit__(self, *exc):
        try:
            os.killpg(self.p.pid, signal.SIGTERM)
            self.p.wait(timeout=5)
        except Exception:  # noqa: BLE001
            os.killpg(self.p.pid, signal.SIGKILL)
        finally:
            self.logf.close()

    def workers_alive(self):
        return self.p.poll() is None


class HandshakeContract:
    """Общие проверки; наследник задаёт SCRIPT, PATH, ORIGIN, ENV."""
    SCRIPT = PATH = ORIGIN = None
    ENV = {}
    WORKERS = 1
    COOKIE = None

    @classmethod
    def setUpClass(cls):
        cls.srv = Server(cls.SCRIPT, cls.ENV, cls.WORKERS).__enter__()

    @classmethod
    def tearDownClass(cls):
        cls.srv.__exit__()

    def req(self):
        return request(self.PATH, self.ORIGIN, self.COOKIE)

    def test_fast_clients_are_all_accepted(self):
        results = [handshake(self.srv.port, self.req()) for _ in range(150)]
        self.assertEqual(150, sum("101" in r for r in results), set(results))

    def test_request_arriving_late_or_in_pieces_is_served(self):
        self.assertIn("101", handshake(self.srv.port, self.req(), "delayed"))
        self.assertIn("101", handshake(self.srv.port, self.req(), "split"))

    def test_burst_of_simultaneous_connections(self):
        out, lock = [], threading.Lock()

        def one():
            r = handshake(self.srv.port, self.req(), timeout=5)
            with lock:
                out.append(r)

        ts = [threading.Thread(target=one) for _ in range(150)]
        t0 = time.perf_counter()
        [t.start() for t in ts]
        [t.join() for t in ts]
        self.assertEqual(150, sum("101" in r for r in out), set(out))
        self.assertLess(time.perf_counter() - t0, 3.0, "потерянный SYN ждёт ретрансмита ≈ 1 с (мал backlog listen)")

    def test_silent_connection_does_not_block_others(self):
        silent = socket.create_connection(("127.0.0.1", self.srv.port))
        try:
            time.sleep(0.05)
            t = time.perf_counter()
            r = handshake(self.srv.port, self.req(), timeout=5)
            self.assertIn("101", r)
            self.assertLess(time.perf_counter() - t, 1.0)
        finally:
            silent.close()

    def test_garbage_and_half_open_clients_do_not_kill_the_server(self):
        for junk in (b"\x00\x01\x02garbage\r\n\r\n", b"POST / HTTP/1.1\r\n\r\n", b"GET " + b"A" * 70000):
            s = socket.create_connection(("127.0.0.1", self.srv.port))
            try:
                s.sendall(junk)
                s.settimeout(2)
                try:
                    s.recv(10)
                except OSError:
                    pass
            finally:
                s.close()
        self.assertTrue(self.srv.workers_alive())
        self.assertIn("101", handshake(self.srv.port, self.req()))


class ChatHandshake(HandshakeContract, unittest.TestCase):
    SCRIPT, PATH, ORIGIN, ENV = "ChatServer.php", "/chat", "http://localhost:8080", {"APP_URL": "http://localhost:8080"}


class ChartHandshake(HandshakeContract, unittest.TestCase):
    SCRIPT, PATH, ORIGIN, ENV = "ChartStreamServer.php", "/charts", "http://localhost:8080", {"APP_URL": "http://localhost:8080"}


class ConsoleHandshake(HandshakeContract, unittest.TestCase):
    SCRIPT, PATH, ORIGIN, ENV = "ConsoleDemoServer.php", "/console", "http://localhost:8081", {"APP_URL": "http://localhost:8081"}


class ForkExchangeHandshake(HandshakeContract, unittest.TestCase):
    SCRIPT, PATH, ORIGIN, WORKERS = "fork_exchange_server.php", "/", None, 2
    ENV = {"PHPSOCKET_SERVICE_SOCKET": f"/tmp/phpsocket-hs-{os.getpid()}.sock"}


@unittest.skipUnless(os.environ.get("DB_PASS"), "PasskeySessionServer: задайте DB_PASS (и DB_NAME/DB_USER/DB_HOST/DB_PORT)")
class PasskeyHandshake(HandshakeContract, unittest.TestCase):
    SCRIPT, PATH, ORIGIN, ENV = "PasskeySessionServer.php", "/app", "http://localhost:8080", {"APP_URL": "http://localhost:8080"}
    COOKIE = "Xcode=" + base64.b64encode(b"00000000-0000-4000-8000-000000000001").decode()

    def test_invalid_session_token_formats_do_not_stop_the_worker(self):
        # не UTF-8 после base64, пустой токен, слишком длинный, не UUID — всё отклоняется без обращения к БД и без падения
        for raw in (os.urandom(18), b"\xff\xfe\xfd", b"", b"x" * 5000, b"not-a-uuid"):
            r = handshake(self.srv.port, request(self.PATH, self.ORIGIN, "Xcode=" + base64.b64encode(raw).decode()))
            self.assertNotIn("101", r)
        self.assertTrue(self.srv.workers_alive())
        self.assertIn("101", handshake(self.srv.port, self.req()), "после мусорных cookie сервер обслуживает правильные")


if __name__ == "__main__":
    unittest.main(verbosity=2)
