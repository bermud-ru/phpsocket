"""
Тесты протокола общей таблицы (examples/SpreadsheetServer.php) на уровне WebSocket: то, что не покрывает UI-тест.
Требуется пакет websockets (pip install -r tests/requirements.txt).   Запуск:  python3 tests/spreadsheet_ws_test.py
"""
import asyncio
import json
import os
import signal
import socket
import subprocess
import tempfile
import time
import unittest
import warnings
from pathlib import Path

import websockets

ROOT = Path(__file__).resolve().parents[1]
SERVER = ROOT / "examples" / "SpreadsheetServer.php"
ORIGIN = "http://localhost:8080"


def free_port():
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


class Srv:
    def __init__(self, **env):
        self.port = free_port()
        self.env = {**os.environ, "APP_URL": ORIGIN, "PHPSOCKET_PORT": str(self.port), **{k: str(v) for k, v in env.items()}}
        self.log = Path(tempfile.gettempdir()) / f"sheet-test-{self.port}.log"

    def __enter__(self):
        self.logf = open(self.log, "w")
        self.p = subprocess.Popen(["php", str(SERVER), "--host=127.0.0.1", f"--port={self.port}", "--thread=1", "start"], env=self.env,
                                  stdout=self.logf, stderr=subprocess.STDOUT, preexec_fn=os.setsid, cwd=str(ROOT))
        for _ in range(100):
            if self.p.poll() is not None:
                raise RuntimeError("сервер не стартовал: " + self.log.read_text()[-300:])
            try:
                socket.create_connection(("127.0.0.1", self.port), timeout=0.3).close()
                time.sleep(0.15)
                return self
            except OSError:
                time.sleep(0.1)
        raise RuntimeError("порт не открылся")

    def __exit__(self, *a):
        self.stop()
        self.logf.close()

    def stop(self):
        if self.p.poll() is None:
            os.killpg(self.p.pid, signal.SIGTERM)
            try:
                self.p.wait(timeout=5)
            except subprocess.TimeoutExpired:
                os.killpg(self.p.pid, signal.SIGKILL)
        time.sleep(0.2)

    @property
    def url(self):
        return f"ws://127.0.0.1:{self.port}/sheet"

    def output(self):
        return self.log.read_text()


class Peer:
    """Клиент протокола: хранит все входящие сообщения и умеет ждать нужное."""

    def __init__(self, ws):
        self.ws, self.inbox = ws, []

    @classmethod
    async def join(cls, srv, name="тест", origin=ORIGIN, hello=True):
        ws = await websockets.connect(srv.url, origin=origin, ping_interval=None, compression=None, close_timeout=1)
        OPEN.append(ws)
        p = cls(ws)
        await p.wait("ready")
        if hello:
            await p.send(type="hello", name=name)
            p.snap = await p.wait("snapshot")
        return p

    async def send(self, **m):
        await self.ws.send(json.dumps(m))

    async def wait(self, typ, timeout=4, pred=None):
        end = time.time() + timeout
        for i, m in enumerate(self.inbox):
            if m["type"] == typ and (pred is None or pred(m)):
                return self.inbox.pop(i)
        while True:
            left = end - time.time()
            if left <= 0:
                raise TimeoutError(f"не дождались {typ}; в очереди: {[x['type'] for x in self.inbox]}")
            m = json.loads(await asyncio.wait_for(self.ws.recv(), left))
            if m["type"] == typ and (pred is None or pred(m)):
                return m
            self.inbox.append(m)

    async def none(self, typ, timeout=0.5):
        try:
            await self.wait(typ, timeout)
        except TimeoutError:
            return True
        return False


OPEN = []


def run(coro):
    async def main():
        try:
            return await coro
        finally:                                    # закрываем всех клиентов теста, чтобы не оставлять сокеты
            for ws in OPEN:
                try:
                    await ws.close()
                except Exception:
                    pass
            OPEN.clear()
    return asyncio.run(main())


class Protocol(unittest.TestCase):
    def test_origin_and_path_are_enforced(self):
        async def go(srv):
            for kw in ({"origin": "http://evil.example"}, {"origin": None}):
                with self.assertRaises(Exception):
                    await websockets.connect(srv.url, ping_interval=None, **kw)
            with self.assertRaises(Exception):
                await websockets.connect(f"ws://127.0.0.1:{srv.port}/chat", origin=ORIGIN)
            p = await Peer.join(srv)
            self.assertEqual(p.snap["rows"], 20)
        with Srv() as s:
            run(go(s))

    def test_hello_is_required_and_input_is_validated(self):
        async def go(srv):
            p = await Peer.join(srv, hello=False)
            await p.send(type="edit", id=1, cell="A1", value="x")
            self.assertEqual((await p.wait("error"))["code"], "hello")
            await p.ws.send("не json")
            self.assertEqual((await p.wait("error"))["code"], "json")
            await p.ws.send("[1,2,3]")
            self.assertEqual((await p.wait("error"))["code"], "format")
            await p.send(type="выполнить")
            self.assertEqual((await p.wait("error"))["code"], "type")
            await p.send(type="hello", name="  <b>Тест</b>\x00\x07 " + "я" * 100)
            snap = await p.wait("snapshot")
            self.assertEqual(snap["you"]["name"], ("<b>Тест</b> " + "я" * 100)[:24].replace("\x00", ""), snap["you"])
            self.assertLessEqual(len(snap["you"]["name"]), 24)
            for bad in ({"cell": 5, "value": "x"}, {"cell": "A1", "value": ["x"]}, {"cell": "ZZ99", "value": "x"}, {"cell": "A1", "value": "я" * 1001}):
                await p.send(type="edit", id=7, **bad)
                e = await p.wait("error")
                self.assertEqual(e["id"], 7)
            await p.send(type="struct", id=8, op="drop", at=1)
            self.assertEqual((await p.wait("error"))["code"], "op")
            await p.send(type="struct", id=9, op="insertRow", at="1")
            self.assertEqual((await p.wait("error"))["code"], "format")
            await p.send(type="ping", t=123)
            self.assertEqual((await p.wait("pong"))["t"], 123)
        with Srv() as s:
            run(go(s))

    def test_two_clients_racing_for_one_cell_exactly_one_wins(self):
        async def go(srv):
            a, b = await Peer.join(srv, "A"), await Peer.join(srv, "B")
            ver = a.snap["cells"]["B2"][2]
            await asyncio.gather(a.send(type="edit", id=1, cell="B2", value="111", base=ver), b.send(type="edit", id=2, cell="B2", value="222", base=ver))
            got = {}
            for p, name in ((a, "a"), (b, "b")):
                got[name] = await p.wait("cells")
            self.assertEqual(got["a"]["rev"], got["b"]["rev"])
            winner = got["a"]["changes"][0][1]
            loser = a if winner == "222" else b
            conflict = await loser.wait("conflict")
            self.assertEqual(conflict["code"], "changed")
            self.assertEqual(conflict["cell"][1], winner)
            # итоговое значение у всех одно
            c = await Peer.join(srv, "C")
            self.assertEqual(c.snap["cells"]["B2"][0], winner)
        with Srv() as s:
            run(go(s))

    def test_presence_is_validated_and_not_echoed_to_sender(self):
        async def go(srv):
            a, b = await Peer.join(srv, "A"), await Peer.join(srv, "B")
            await a.send(type="select", cell="c3", editing=True)
            m = await b.wait("presence")
            self.assertEqual((m["cell"], m["editing"]), ("C3", True))
            self.assertTrue(await a.none("presence"), "отправителю собственный курсор не возвращается")
            await a.send(type="select", cell="ZZ999", editing=True)
            m = await b.wait("presence")
            self.assertEqual((m["cell"], m["editing"]), (None, False), "некорректный адрес сбрасывает курсор")
            await a.send(type="select", cell="A1", editing="да")
            self.assertFalse((await b.wait("presence"))["editing"], "editing принимается только как true")
            ws_id = a.snap["you"]["id"]
            await a.ws.close()
            self.assertEqual((await b.wait("leave"))["id"], ws_id)
        with Srv() as s:
            run(go(s))

    def test_late_joiner_gets_full_state_and_user_list(self):
        async def go(srv):
            a = await Peer.join(srv, "A")
            for i in range(30):
                await a.send(type="edit", id=i, cell=f"A{(i % 15) + 1}", value=str(i))
            await a.send(type="edit", id=99, cell="D5", value="=SUM(A1:A15)")
            for _ in range(31):
                await a.wait("cells")
            b = await Peer.join(srv, "B")
            self.assertEqual(b.snap["rev"], a.snap["rev"] + 31)
            self.assertEqual(len(b.snap["users"]), 2)
            self.assertEqual(b.snap["cells"]["D5"][0], "=SUM(A1:A15)")
            self.assertEqual(b.snap["cells"]["D5"][1], str(sum(range(15, 30))), "A1..A15 = 15..29")
            await a.send(type="resync")
            again = await a.wait("snapshot")
            self.assertEqual(again["rev"], b.snap["rev"])
            self.assertEqual(again["cells"], b.snap["cells"])
        with Srv() as s:
            run(go(s))

    def test_rate_limit_protects_the_server_but_not_other_clients(self):
        async def go(srv):
            noisy, calm = await Peer.join(srv, "шумный"), await Peer.join(srv, "тихий")
            for i in range(120):
                await noisy.send(type="edit", id=i, cell="A1", value=str(i))
            err = await noisy.wait("error", pred=lambda m: m["code"] == "rate_limited")
            self.assertIn("часто", err["text"])
            # КАЖДАЯ правка получила ответ: принята (cells) или отклонена (rate_limited) — «потерянных» нет
            answered = {m["id"] for m in noisy.inbox if m["type"] in ("cells", "error") and m.get("id") is not None} | {err["id"]}
            seen = set(answered)
            deadline = time.time() + 2
            while len(seen) < 120 and time.time() < deadline:
                try:
                    m = json.loads(await asyncio.wait_for(noisy.ws.recv(), 0.3))
                except asyncio.TimeoutError:
                    continue
                if m["type"] in ("cells", "error") and m.get("id") is not None:
                    seen.add(m["id"])
            self.assertEqual(set(range(120)), seen, f"без ответа остались: {sorted(set(range(120)) - seen)[:10]}")
            await calm.send(type="edit", id=777, cell="B1", value="ok")
            changes = await calm.wait("cells", pred=lambda m: m["id"] == 777)
            self.assertEqual(changes["changes"][0][1], "ok", "соседа ограничитель не задел")
        with Srv(SHEET_RATE=5, SHEET_BURST=20) as s:
            run(go(s))

    def test_client_limit(self):
        async def go(srv):
            a = await Peer.join(srv, "1")
            b = await Peer.join(srv, "2")
            ws = await websockets.connect(srv.url, origin=ORIGIN, ping_interval=None)
            first = json.loads(await asyncio.wait_for(ws.recv(), 3))
            self.assertEqual((first["type"], first.get("code")), ("error", "full"))
        with Srv(SHEET_MAX_CLIENTS=2) as s:
            run(go(s))

    def test_state_survives_restart_via_sheet_file(self):
        with tempfile.TemporaryDirectory() as d:
            f = str(Path(d) / "sheet.json")

            async def first(srv):
                a = await Peer.join(srv, "A")
                await a.send(type="edit", id=1, cell="F7", value="сохранить меня")
                await a.send(type="edit", id=2, cell="F8", value="=1+2")
                await a.wait("cells")
                await a.wait("cells")
                await a.send(type="struct", id=3, op="insertRow", at=1)
                return (await a.wait("struct"))["rev"]

            with Srv(SHEET_FILE=f, SHEET_SAVE_SEC=0.2) as s1:
                rev = run(first(s1))
                s1.stop()                                           # SIGTERM → воркер сохраняет состояние и выходит
            self.assertTrue(Path(f).exists(), "файл состояния создан")
            data = json.loads(Path(f).read_text())
            self.assertEqual(data["rev"], rev)

            async def second(srv):
                b = await Peer.join(srv, "B")
                self.assertEqual(b.snap["rev"], rev)
                self.assertEqual(b.snap["rows"], 21)
                self.assertEqual(b.snap["cells"]["F8"][1], "сохранить меня", "текст пережил перезапуск и сдвинулся в F8")
                self.assertEqual(b.snap["cells"]["F9"][0], "=1+2", "после вставки строки формула переехала в F9")
                self.assertEqual(b.snap["cells"]["F9"][1], "3", "и посчитана заново при загрузке")

            with Srv(SHEET_FILE=f) as s2:
                run(second(s2))
                self.assertIn("restored", s2.output())

    def test_corrupt_state_file_is_not_fatal(self):
        with tempfile.TemporaryDirectory() as d:
            f = Path(d) / "sheet.json"
            f.write_text("{это не json")
            with Srv(SHEET_FILE=str(f)) as s:
                async def go(srv):
                    p = await Peer.join(srv)
                    self.assertEqual(p.snap["rows"], 20)
                run(go(s))

    def test_thread_option_is_ignored_with_notice(self):
        port = free_port()
        env = {**os.environ, "APP_URL": ORIGIN, "PHPSOCKET_PORT": str(port)}
        p = subprocess.Popen(["php", str(SERVER), "--host=127.0.0.1", f"--port={port}", "--thread=4", "start"], env=env, stdout=subprocess.PIPE,
                             stderr=subprocess.STDOUT, preexec_fn=os.setsid, cwd=str(ROOT), text=True)
        try:
            time.sleep(1.5)
            # воркер один: master + 1 дочерний процесс
            kids = subprocess.run(["pgrep", "-P", str(p.pid)], capture_output=True, text=True).stdout.split()
            self.assertEqual(len(kids), 1, "несколько процессов дали бы несколько расходящихся копий таблицы")
        finally:
            os.killpg(p.pid, signal.SIGTERM)
            out = p.communicate(timeout=5)[0]
        self.assertIn("ignored", out)

    def test_server_survives_hostile_traffic(self):
        async def go(srv):
            a = await Peer.join(srv, "A")
            for payload in ('{"type":"edit"}', '{"type":"edit","cell":null,"value":null}', '{"type":"struct"}', '{"type":"hello","name":{"x":1}}',
                            '[' * 50 + ']' * 50, '{"type":"edit","id":{"a":1},"cell":"A1","value":"x"}', '\x00\x01\x02', '"строка"', '12345', 'null'):
                await a.ws.send(payload)
            await a.send(type="edit", id=1, cell="A1", value="живой")
            m = await a.wait("cells", pred=lambda m: m.get("id") == 1)
            self.assertEqual(m["changes"][0][1], "живой")
            big = await websockets.connect(srv.url, origin=ORIGIN, ping_interval=None, max_size=None)
            await big.recv()
            try:
                await big.send("x" * 3_000_000)
                await asyncio.sleep(0.3)
            except Exception:
                pass
            b = await Peer.join(srv, "после атаки")
            self.assertEqual(b.snap["cells"]["A1"][0], "живой")
        with Srv() as s:
            run(go(s))
            self.assertNotIn("Fatal", s.output())


if __name__ == "__main__":
    warnings.simplefilter("ignore", ResourceWarning)
    unittest.main(verbosity=2)
