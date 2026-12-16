#!/usr/bin/env python3
"""
examples.load.py — проверка производительности ВСЕХ серверных примеров phpsocket (examples/).

Сам поднимает каждый сервер (php examples/<Server>.php --host --port --thread start), нагружает его так, как пример
используется на практике, снимает CPU и память всего дерева процессов сервера (/proc) и гасит его.

    ./examples.load.py                         # все примеры
    ./examples.load.py --only chat,chart       # выбранные: exchange, chat, chart, console, passkey, cli
    ./examples.load.py --scale 0.5             # меньше клиентов/сообщений (медленная машина)
    DB_PASS=... DB_NAME=... DB_USER=... ./examples.load.py --only passkey   # passkey: нужна БД dashboard-web (bench/seed.php up)

Что измеряется для каждого примера:
  * задержка доставки / RTT, потери и дубликаты, пропускная способность (по сценарию примера);
  * CPU и память дерева процессов сервера (в простое с N открытыми соединениями и под нагрузкой);
  * устойчивость рукопожатия: «быстрый» клиент (запрос сразу после connect, как у браузера) и клиент, присылающий запрос
    с задержкой или частями — сервер читает запрос один раз в неблокирующем режиме сразу после accept.

Код возврата 1, если есть потери/дубликаты, провал сценария или простой > 5 % CPU. Клиент и сервер делят CPU одной машины:
сравнивайте относительные значения (до/после правки), а не абсолют.
"""
import argparse
import asyncio
import base64
import json
import os
import random
import signal
import socket
import statistics
import subprocess
import sys
import time
from pathlib import Path

import websockets

ROOT = Path(__file__).resolve().parent.parent            # phpsocket-master
EX = ROOT / "examples"
OUT = Path(os.environ.get("OUT_DIR", ROOT / "bench" / "results"))
OUT.mkdir(parents=True, exist_ok=True)
CLK = os.sysconf("SC_CLK_TCK")
RESULTS: list = []

# --------------------------------------------------------------------------- утилиты


def pct(values, p):
    if not values:
        return float("nan")
    values = sorted(values)
    return values[min(len(values) - 1, int(round(p / 100 * (len(values) - 1))))]


def free_port():
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


def ms(ns):
    return ns / 1e6


class Srv:
    """Серверный процесс примера + учёт CPU/RSS всего дерева (мастер и воркеры)."""

    def __init__(self, name, script, *, env=None, workers=1, port=None):
        self.name, self.script, self.workers = name, script, workers
        self.port = port or free_port()
        self.env = {**os.environ, **(env or {})}
        self.log = OUT / f"{name}.server.log"
        self.p = None

    def start(self):
        self.env["PHPSOCKET_PORT"] = str(self.port)
        cmd = ["php", "-d", "opcache.enable_cli=1", str(EX / self.script), "--host=127.0.0.1", f"--port={self.port}",
               f"--thread={self.workers}", "start"]
        self.p = subprocess.Popen(cmd, env=self.env, stdout=open(self.log, "w"), stderr=subprocess.STDOUT,
                                  preexec_fn=os.setsid, cwd=str(ROOT))
        for _ in range(100):
            if self.p.poll() is not None:
                raise RuntimeError(f"{self.name}: сервер завершился: {open(self.log).read()[-400:]}")
            try:
                socket.create_connection(("127.0.0.1", self.port), timeout=0.3).close()
                time.sleep(0.2)
                return self
            except OSError:
                time.sleep(0.1)
        raise RuntimeError(f"{self.name}: порт {self.port} не открылся")

    def pids(self):
        kids, seen = {}, [self.p.pid]
        for d in os.listdir("/proc"):
            if d.isdigit():
                try:
                    s = open(f"/proc/{d}/stat").read()
                    kids.setdefault(int(s[s.rfind(")") + 2:].split()[1]), []).append(int(d))
                except (OSError, ValueError, IndexError):
                    pass
        for pid in seen:
            seen += kids.get(pid, [])
        return seen

    def stats(self):
        cpu = rss = 0.0
        pids = self.pids()
        for pid in pids:
            try:
                s = open(f"/proc/{pid}/stat").read()
                f = s[s.rfind(")") + 2:].split()
                cpu += (int(f[11]) + int(f[12])) / CLK
                for line in open(f"/proc/{pid}/status"):
                    if line.startswith("VmRSS:"):
                        rss += int(line.split()[1]) / 1024
            except OSError:
                pass
        return cpu, rss, len(pids)

    def stop(self):
        if self.p and self.p.poll() is None:
            try:
                os.killpg(self.p.pid, signal.SIGTERM)
                self.p.wait(timeout=5)
            except Exception:
                os.killpg(self.p.pid, signal.SIGKILL)
        for f in ("service_socket",):
            path = self.env.get("PHPSOCKET_SERVICE_SOCKET")
            if path and os.path.exists(path):
                os.unlink(path)


class Meter:
    """CPU% и память сервера за интервал."""

    def __init__(self, srv):
        self.srv, self.c0, self.t0 = srv, srv.stats()[0], time.perf_counter()

    def done(self):
        cpu, rss, n = self.srv.stats()
        wall = time.perf_counter() - self.t0
        return {"cpu_pct": round(100 * (cpu - self.c0) / wall, 1), "rss_mb": round(rss, 1), "procs": n}


async def ws_open(uri, origin=None, headers=None, timeout=10):
    kw = dict(origin=origin, open_timeout=timeout, max_size=None, ping_interval=None, compression=None, close_timeout=1)
    if headers:
        try:
            return await websockets.connect(uri, additional_headers=headers, **kw)
        except TypeError:
            return await websockets.connect(uri, extra_headers=headers, **kw)
    return await websockets.connect(uri, **kw)


async def open_many(n, uri, origin, headers=None, batch=25, timeout=10):
    """Подключает n клиентов пачками. Возвращает (сокеты, список мс на подключение, ошибки)."""
    socks, times, errs = [], [], []

    async def one(i):
        t = time.perf_counter()
        try:
            ws = await ws_open(uri, origin, headers, timeout)
            times.append((time.perf_counter() - t) * 1000)
            return ws
        except Exception as e:  # noqa: BLE001
            errs.append(f"{type(e).__name__}: {e}")
            return None

    for s in range(0, n, batch):
        socks += await asyncio.gather(*(one(i) for i in range(s, min(n, s + batch))))
    return [w for w in socks if w], times, errs


async def wait_tasks(tasks, timeout=2):
    if tasks:
        await asyncio.wait(tasks, timeout=timeout)


async def close_all(socks):
    await asyncio.gather(*(w.close() for w in socks), return_exceptions=True)


def report(example, scenario, ok, **m):
    row = {"example": example, "scenario": scenario, "ok": ok, **m}
    RESULTS.append(row)
    flag = "ok  " if ok else "FAIL"
    body = "  ".join(f"{k}={v}" for k, v in m.items())
    print(f"[{flag}] {example:<9} {scenario:<30} {body}", flush=True)


# --------------------------------------------------------------------------- общие сценарии


async def fanout(srv, uri, origin, *, n, senders, msgs, size, wrap, unwrap, include_sender, headers=None,
                 prep=None, interval=0, settle=6):
    """n клиентов, senders из них шлют по msgs сообщений; считаем доставки, задержку, потери, дубликаты."""
    socks, ctimes, errs = await open_many(n, uri, origin, headers)
    if prep:
        await prep(socks)
    lat, seen, st = [], {}, {"dups": 0, "first": None, "last": None, "got": 0}

    async def reader(ws, idx):
        try:
            async for raw in ws:
                now = time.perf_counter_ns()
                text = unwrap(raw if isinstance(raw, str) else raw.decode("utf8", "replace"))
                if text is None:
                    continue
                p = text.split(":", 3)
                if len(p) < 4 or not p[2].isdigit():
                    continue
                key = (idx, p[0], p[1])
                if key in seen:
                    st["dups"] += 1
                    continue
                seen[key] = 1
                lat.append(ms(now - int(p[2])))
                st["got"] += 1
                st["last"] = time.perf_counter()
        except websockets.ConnectionClosed:
            pass

    readers = [asyncio.create_task(reader(w, i)) for i, w in enumerate(socks)]
    meter = Meter(srv)
    pad = "x" * size

    async def sender(sid, ws):
        for seq in range(msgs):
            if st["first"] is None:
                st["first"] = time.perf_counter()
            await ws.send(wrap(f"{sid}:{seq}:{time.perf_counter_ns()}:{pad}"))
            if interval:
                await asyncio.sleep(interval / 1000)

    await asyncio.gather(*(sender(i, w) for i, w in enumerate(socks[:senders])))
    expected = len(socks[:senders]) * msgs * (len(socks) if include_sender else len(socks) - 1)
    t_end = time.perf_counter() + settle
    while st["got"] < expected and time.perf_counter() < t_end:
        await asyncio.sleep(0.05)
    m = meter.done()
    await close_all(socks)
    await wait_tasks(readers)
    span = (st["last"] or time.perf_counter()) - (st["first"] or time.perf_counter())
    loss = 100 * (1 - st["got"] / expected) if expected else 0.0
    return dict(clients=f"{len(socks)}/{n}", deliveries=f"{st['got']}/{expected}", loss_pct=round(loss, 2), dups=st["dups"],
                per_s=round(st["got"] / span) if span > 0 else 0,
                p50_ms=round(pct(lat, 50), 1), p99_ms=round(pct(lat, 99), 1), max_ms=round(max(lat or [0]), 1),
                connect_p95_ms=round(pct(ctimes, 95), 1), errors=len(errs), **m), loss, st["dups"], len(errs)


async def idle_cpu(srv, uri, origin, n, headers=None, seconds=4):
    socks, _, errs = await open_many(n, uri, origin, headers)
    await asyncio.sleep(0.5)
    m = Meter(srv)
    await asyncio.sleep(seconds)
    r = m.done()
    await close_all(socks)
    return r, len(socks), len(errs)


async def burst_connect(example, uri, origin, headers=None, n=200):
    """n подключений одновременно: показывает переполнение очереди listen() (потерянный SYN ждёт ретрансмита ≈ 1 с)."""
    socks, ct, errs = await open_many(n, uri, origin, headers, batch=n)
    stragglers = sum(t > 900 for t in ct)
    report(example, f"всплеск {n} подключений разом", len(socks) == n and stragglers == 0, connected=f"{len(socks)}/{n}",
           p50_ms=round(pct(ct, 50), 1), p99_ms=round(pct(ct, 99), 1), max_ms=round(max(ct or [0]), 1), slower_than_900ms=stragglers, errors=len(errs))
    await close_all(socks)


def upgrade_request(path, origin, host, cookie=None, key=None):
    key = key or base64.b64encode(os.urandom(16)).decode()
    lines = [f"GET {path} HTTP/1.1", f"Host: {host}", "Upgrade: websocket", "Connection: Upgrade",
             f"Sec-WebSocket-Key: {key}", "Sec-WebSocket-Version: 13"]
    if origin:
        lines.append(f"Origin: {origin}")
    if cookie:
        lines.append(f"Cookie: {cookie}")
    return ("\r\n".join(lines) + "\r\n\r\n").encode()


def raw_handshake(port, req, mode, timeout=3.0):
    """Один сырой клиент. mode: fast (запрос сразу), delayed (через 0.3 с), split (по частям). Возвращает статус или 'closed'."""
    s = socket.create_connection(("127.0.0.1", port), timeout=timeout)
    try:
        if mode == "fast":
            s.sendall(req)
        elif mode == "delayed":
            time.sleep(0.3)
            s.sendall(req)
        else:
            s.sendall(req[:25])
            time.sleep(0.2)
            s.sendall(req[25:])
        data = s.recv(200)
        return data.split(b"\r\n")[0].decode(errors="replace") if data else "closed"
    except (socket.timeout, OSError):
        return "closed/timeout"
    finally:
        s.close()


def handshake_robustness(example, srv, path, origin, cookie=None, fast_attempts=300):
    req = lambda: upgrade_request(path, origin, f"127.0.0.1:{srv.port}", cookie)  # noqa: E731
    res = {}
    for mode in ("delayed", "split"):
        res[mode] = "101" if "101" in raw_handshake(srv.port, req(), mode) else "ОТКЛОНЁН"
    ok_fast = sum("101" in raw_handshake(srv.port, req(), "fast") for _ in range(fast_attempts))
    rate = round(100 * ok_fast / fast_attempts, 1)
    report(example, "handshake: быстрый клиент", rate >= 99.0, success_pct=rate, attempts=fast_attempts)
    report(example, "handshake: медл./по частям", res["delayed"] == "101" and res["split"] == "101", delayed=res["delayed"], split=res["split"])
    # slowloris: одно молчащее TCP-соединение не должно мешать остальным (сервер однопоточный на воркер)
    silent = socket.create_connection(("127.0.0.1", srv.port))
    time.sleep(0.05)
    t = time.perf_counter()
    st = raw_handshake(srv.port, req(), "fast", timeout=5)
    waited = time.perf_counter() - t
    silent.close()
    report(example, "handshake: молчащий клиент рядом", "101" in st and waited < 1.0, normal_client=st[:24], waited_s=round(waited, 2))


# --------------------------------------------------------------------------- примеры


async def ex_exchange(a):
    for workers in (1, 4):
        sock_path = f"/tmp/phpsocket-bench-{os.getpid()}-{workers}.sock"
        srv = Srv(f"exchange-w{workers}", "fork_exchange_server.php", workers=workers,
                  env={"PHPSOCKET_SERVICE_SOCKET": sock_path}).start()
        try:
            uri = f"ws://127.0.0.1:{srv.port}/"
            n, k, mm = int(100 * a.scale), 10, int(100 * a.scale)
            tag = f"w{workers}"
            ident = lambda t: t  # noqa: E731
            res, loss, dups, errs = await fanout(srv, uri, None, n=n, senders=k, msgs=mm, size=64, wrap=ident, unwrap=ident,
                                                 include_sender=False)
            report("exchange", f"{tag} ws→ws burst", loss == 0 and dups == 0 and errs == 0, **res)
            res, loss, dups, errs = await fanout(srv, uri, None, n=n, senders=k, msgs=mm, size=64, wrap=ident, unwrap=ident,
                                                 include_sender=False, interval=10)
            report("exchange", f"{tag} ws→ws paced 10ms", loss == 0 and dups == 0 and errs == 0, **res)

            # распределение клиентов по воркерам (в приветствии: worker=PID)
            socks, _, _ = await open_many(n, uri, None)
            greets = []
            for w in socks:
                try:
                    greets.append(await asyncio.wait_for(w.recv(), 3))
                except Exception:  # noqa: BLE001
                    pass
            per = {}
            for g in greets:
                per[g.split("worker=")[-1]] = per.get(g.split("worker=")[-1], 0) + 1
            await close_all(socks)
            if workers > 1:
                spread = max(per.values()) / (len(greets) / workers) if per else 0
                report("exchange", f"{tag} баланс воркеров", spread < 2.5, workers=len(per), clients=dict(sorted(per.items(), key=lambda x: -x[1])),
                       max_vs_ideal=round(spread, 2))

            # публикация через Unix service socket: {"payload": base64(text)}\n → всем WS-клиентам на всех воркерах
            socks, _, errs = await open_many(n, uri, None)
            got, lat, seen, dups_box = [0], [], {}, [0]

            async def rd(ws, idx):
                try:
                    async for raw in ws:
                        now = time.perf_counter_ns()
                        p = (raw if isinstance(raw, str) else raw.decode()).split(":", 2)
                        if len(p) < 3 or not p[1].isdigit():
                            continue
                        if (idx, p[0]) in seen:
                            dups_box[0] += 1
                            continue
                        seen[(idx, p[0])] = 1
                        lat.append(ms(now - int(p[1])))
                        got[0] += 1
                except websockets.ConnectionClosed:
                    pass

            tasks = [asyncio.create_task(rd(w, i)) for i, w in enumerate(socks)]
            recs = int(300 * a.scale)
            meter = Meter(srv)
            t0 = time.perf_counter()
            with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as us:
                us.connect(sock_path)
                for seq in range(recs):
                    payload = f"{seq}:{time.perf_counter_ns()}:" + "x" * 64
                    us.sendall((json.dumps({"payload": base64.b64encode(payload.encode()).decode()}) + "\n").encode())
                    if seq % 50 == 49:
                        await asyncio.sleep(0)
                t_pub = time.perf_counter() - t0
                exp = recs * len(socks)
                end = time.perf_counter() + 8
                while got[0] < exp and time.perf_counter() < end:
                    await asyncio.sleep(0.05)
            m = meter.done()
            await close_all(socks)
            await wait_tasks(tasks)
            loss = 100 * (1 - got[0] / exp) if exp else 0
            report("exchange", f"{tag} unix service→ws", loss == 0 and dups_box[0] == 0,
                   records=recs, listeners=len(socks), deliveries=f"{got[0]}/{exp}", loss_pct=round(loss, 2), dups=dups_box[0],
                   publish_rec_s=round(recs / t_pub), p50_ms=round(pct(lat, 50), 1), p99_ms=round(pct(lat, 99), 1), **m)

            r, cn, ce = await idle_cpu(srv, uri, None, n)
            report("exchange", f"{tag} простой, {cn} соединений", r["cpu_pct"] < 5, errors=ce, **r)
            await burst_connect("exchange", uri, None)
            if workers == 1:
                handshake_robustness("exchange", srv, "/", None)
        finally:
            srv.stop()


async def ex_chat(a):
    origin = "http://localhost:8080"
    srv = Srv("chat", "ChatServer.php", env={"APP_URL": origin}).start()
    try:
        uri = f"ws://127.0.0.1:{srv.port}/chat"
        n = int(150 * a.scale)

        # шторм join: все подключены, затем одновременно присоединяются — каждое присоединение рассылается всем (N² доставок)
        socks, ct, errs = await open_many(n, uri, origin)
        got = [0] * len(socks)

        async def rd(i, ws):
            try:
                async for raw in ws:
                    try:
                        j = json.loads(raw)
                    except ValueError:
                        continue
                    if j.get("type") == "system" and "присоединился" in j.get("text", ""):
                        got[i] += 1
            except websockets.ConnectionClosed:
                pass

        tasks = [asyncio.create_task(rd(i, w)) for i, w in enumerate(socks)]
        meter = Meter(srv)
        t0 = time.perf_counter()
        await asyncio.gather(*(w.send(json.dumps({"type": "join", "name": f"user{i}"})) for i, w in enumerate(socks)))
        end = time.perf_counter() + 20
        while min(got or [0]) < len(socks) and time.perf_counter() < end:
            await asyncio.sleep(0.05)
        dt = time.perf_counter() - t0
        m = meter.done()
        total = sum(got)
        report("chat", f"join-шторм, {len(socks)} клиентов", total == len(socks) ** 2 and not errs,
               deliveries=f"{total}/{len(socks) ** 2}", time_s=round(dt, 2), per_s=round(total / dt), errors=len(errs), **m)
        await close_all(socks)
        await wait_tasks(tasks)

        async def prep(ws_list):
            await asyncio.gather(*(w.send(json.dumps({"type": "join", "name": f"u{i}"})) for i, w in enumerate(ws_list)))
            await asyncio.sleep(1.0 + 0.01 * len(ws_list))      # дождаться системных сообщений о присоединении

        def unwrap(raw):
            try:
                j = json.loads(raw)
            except ValueError:
                return None
            return j.get("text") if j.get("type") == "message" else None

        wrap = lambda t: json.dumps({"type": "message", "text": t})  # noqa: E731
        k, mm = 10, int(50 * a.scale)
        for label, interval in (("burst", 0), ("paced 10ms", 10)):
            res, loss, dups, errs = await fanout(srv, uri, origin, n=n, senders=k, msgs=mm, size=100, wrap=wrap, unwrap=unwrap,
                                                 include_sender=True, prep=prep, interval=interval)
            report("chat", f"сообщения {label}", loss == 0 and dups == 0 and errs == 0, **res)
        r, cn, ce = await idle_cpu(srv, uri, origin, n)
        report("chat", f"простой, {cn} соединений", r["cpu_pct"] < 5, errors=ce, **r)
        await burst_connect("chat", uri, origin)
        handshake_robustness("chat", srv, "/chat", origin)
    finally:
        srv.stop()


async def ex_chart(a):
    origin = "http://localhost:8080"
    srv = Srv("chart", "ChartStreamServer.php", env={"APP_URL": origin}).start()
    try:
        uri = f"ws://127.0.0.1:{srv.port}/charts"
        for n in (int(50 * a.scale), int(300 * a.scale), int(1000 * a.scale)):
            tc = time.perf_counter()
            socks, ct, errs = await open_many(n, uri, origin, batch=50)
            connect_s = time.perf_counter() - tc
            arr = [[] for _ in socks]
            sizes = []

            async def rd(i, ws):
                try:
                    async for raw in ws:
                        arr[i].append(time.perf_counter())
                        sizes.append(len(raw))
                except websockets.ConnectionClosed:
                    pass

            tasks = [asyncio.create_task(rd(i, w)) for i, w in enumerate(socks)]
            meter = Meter(srv)
            T = 12.0
            await asyncio.sleep(T)
            m = meter.done()
            await close_all(socks)
            await wait_tasks(tasks)
            counts = [len(x) for x in arr]
            # тики определяем по времени, а не по номеру сообщения: клиенты подключаются в разные моменты секунды.
            # Первое сообщение клиента — снимок при подключении, его не учитываем. Кластер прибытий с разрывом < 0.5 с = один тик.
            allt = sorted(t for x in arr for t in x[1:])
            clusters, cur = [], []
            for t in allt:
                if cur and t - cur[-1] > 0.5:
                    clusters.append(cur)
                    cur = []
                cur.append(t)
            if cur:
                clusters.append(cur)
            clusters = [c for c in clusters if len(c) >= 0.9 * len(socks)]            # неполные края окна отбрасываем
            spreads = [(c[-1] - c[0]) * 1000 for c in clusters]
            starts = [c[0] for c in clusters]
            intervals = [b - a_ for a_, b in zip(starts, starts[1:])]
            # пропущенный тик = разрыв между сообщениями клиента заметно больше секунды
            gaps = [max((b - a_ for a_, b in zip(x, x[1:])), default=0) for x in arr]
            missed = sum(g > 1.5 for g in gaps)
            ok = bool(socks) and len(socks) == n and missed == 0 and not errs
            report("chart", f"{len(socks)} подписчиков, {int(T)} с", ok,
                   connected=f"{len(socks)}/{n}", connect_s=round(connect_s, 1), missed_ticks_clients=missed, interval_mean_s=round(statistics.fmean(intervals), 3) if intervals else None,
                   interval_max_s=round(max(intervals), 3) if intervals else None, ticks=len(clusters),
                   fanout_spread_p50_ms=round(pct(spreads, 50), 1), fanout_spread_max_ms=round(max(spreads or [0]), 1),
                   msg_bytes=round(statistics.fmean(sizes)) if sizes else 0, errors=len(errs), **m)
        r, cn, ce = await idle_cpu(srv, uri, origin, 0)
        report("chart", "простой, 0 подписчиков", r["cpu_pct"] < 5, **r)
        await burst_connect("chart", uri, origin)
        handshake_robustness("chart", srv, "/charts", origin)
    finally:
        srv.stop()


async def ex_console(a):
    origin = "http://localhost:8081"
    srv = Srv("console", "ConsoleDemoServer.php", env={"APP_URL": origin}).start()
    try:
        uri = f"ws://127.0.0.1:{srv.port}/console"
        cmds = ["whoami", "pwd", "date", "help", "uname", "clear", "ls -la"]       # последняя — не из allowlist
        for n in (int(10 * a.scale) or 1, int(100 * a.scale)):
            socks, ct, errs = await open_many(n, uri, origin)
            rtts, bad = [], [0]

            async def client(ws, i):
                await asyncio.wait_for(ws.recv(), 5)                                        # ready
                await ws.send(json.dumps({"type": "select_profile", "profile": "bash"}))
                await asyncio.wait_for(ws.recv(), 5)                                        # profile_selected
                for k in range(int(100 * a.scale)):
                    t = time.perf_counter_ns()
                    await ws.send(json.dumps({"type": "command", "command": cmds[(i + k) % len(cmds)]}))
                    r = json.loads(await asyncio.wait_for(ws.recv(), 10))
                    rtts.append(ms(time.perf_counter_ns() - t))
                    if r.get("type") not in ("result", "clear"):
                        bad[0] += 1

            meter = Meter(srv)
            t0 = time.perf_counter()
            res = await asyncio.gather(*(client(w, i) for i, w in enumerate(socks)), return_exceptions=True)
            dt = time.perf_counter() - t0
            m = meter.done()
            fails = sum(isinstance(x, Exception) for x in res)
            await close_all(socks)
            report("console", f"{len(socks)} клиентов, запрос/ответ", fails == 0 and bad[0] == 0 and not errs,
                   commands=len(rtts), cmd_s=round(len(rtts) / dt), p50_ms=round(pct(rtts, 50), 2), p95_ms=round(pct(rtts, 95), 2),
                   p99_ms=round(pct(rtts, 99), 2), max_ms=round(max(rtts or [0]), 1), failed=fails, unexpected=bad[0], **m)
        r, cn, ce = await idle_cpu(srv, uri, origin, int(100 * a.scale))
        report("console", f"простой, {cn} соединений", r["cpu_pct"] < 5, errors=ce, **r)
        await burst_connect("console", uri, origin)
        handshake_robustness("console", srv, "/console", origin)
    finally:
        srv.stop()


def psql(sql):
    env = {**os.environ, "PGPASSWORD": os.environ.get("DB_PASS", "")}
    r = subprocess.run(["psql", "-h", os.environ.get("DB_HOST", "127.0.0.1"), "-p", os.environ.get("DB_PORT", "5432"),
                        "-U", os.environ.get("DB_USER", "dashboard2024_user"), "-d", os.environ.get("DB_NAME", "dashboard2024"),
                        "-Atc", sql], env=env, capture_output=True, text=True)
    return r.stdout.strip()


async def ex_passkey(a):
    if not os.environ.get("DB_PASS"):
        print("[skip] passkey: задайте DB_PASS (и DB_NAME/DB_USER/DB_HOST/DB_PORT); данные: dashboard-web/bench/seed.php up")
        return
    origin = "http://localhost:8080"
    srv = Srv("passkey", "PasskeySessionServer.php", env={"APP_URL": origin}).start()
    cookie = lambda i: "Xcode=" + base64.b64encode(f"00000000-0000-4000-8000-{(i % 20) + 1:012d}".encode()).decode()  # noqa: E731
    try:
        uri = f"ws://127.0.0.1:{srv.port}/app"
        if not psql("select count(*) from public.users where email like 'bench%@bench.local'").strip("0") :
            print("[skip] passkey: нет тестовых пользователей (php dashboard-web/bench/seed.php up)")
            return

        async def storm(total, conc, hdr, expect_ok):
            sem, lat, okc, errs, socks = asyncio.Semaphore(conc), [], [0], [0], []

            async def one(i):
                async with sem:
                    t = time.perf_counter()
                    try:
                        ws = await ws_open(uri, origin, {"Cookie": hdr(i)}, timeout=10)
                        await asyncio.wait_for(ws.recv(), 5)
                        lat.append((time.perf_counter() - t) * 1000)
                        okc[0] += 1
                        socks.append(ws)
                    except Exception:  # noqa: BLE001
                        errs[0] += 1
                        lat.append((time.perf_counter() - t) * 1000)

            t0 = time.perf_counter()
            await asyncio.gather(*(one(i) for i in range(total)))
            return time.perf_counter() - t0, lat, okc[0], errs[0], socks

        total = int(200 * a.scale)
        for conc in (1, 10, 50):
            meter = Meter(srv)
            dt, lat, okc, errc, socks = await storm(total, conc, cookie, True)
            m = meter.done()
            await close_all(socks)
            report("passkey", f"подключения, concurrency {conc}", errc == 0, connected=f"{okc}/{total}", conn_s=round(total / dt),
                   p50_ms=round(pct(lat, 50), 1), p95_ms=round(pct(lat, 95), 1), max_ms=round(max(lat), 1), **m)

        # --- устойчивость к враждебным cookie. Число запросов к БД — точно: pg_stat_database отстаёт до ~10 с (сброс статистики
        # простаивающими соединениями), поэтому перед каждым замером ждём.
        async def settled_xacts():
            await asyncio.sleep(11.5)
            return int(psql("select xact_commit from pg_stat_database where datname = current_database()") or 0)

        async def flood(label, hdr, expect_db, expect_restarts=0):
            before = set(srv.pids())
            q0 = await settled_xacts()
            meter = Meter(srv)
            dt, lat, okc, errc, socks = await storm(total, 20, hdr, False)
            m = meter.done()
            q1 = await settled_xacts()
            restarted = len(set(srv.pids()) - before)
            per = round((q1 - q0 - 2) / total, 2)          # −2: собственные psql-запросы замера
            report("passkey", label, okc == 0 and restarted == expect_restarts and (per <= 0.05 if not expect_db else True),
                   rejected=f"{errc}/{total}", rej_s=round(total / dt), db_queries_per_attempt=per, workers_restarted=restarted, **m)

        garbage = lambda i: "Xcode=" + base64.b64encode(os.urandom(18)).decode()                     # noqa: E731  не UTF-8
        unknown = lambda i: "Xcode=" + base64.b64encode(f"{random.getrandbits(128):032x}"[:8].encode() + b"-0000-4000-8000-" + f"{random.getrandbits(48):012x}".encode()).decode()  # noqa: E731  верный формат, нет в БД
        await flood("флуд: мусорные байты в Xcode", garbage, False)
        await flood("флуд: UUID-токены, которых нет", unknown, True)

        q0 = await settled_xacts()
        for _ in range(100):
            raw_handshake(srv.port, upgrade_request("/app", origin, "x"), "fast")
            raw_handshake(srv.port, upgrade_request("/app", "http://evil.example", "x", cookie(1)), "fast")
        q1 = await settled_xacts()
        report("passkey", "без cookie / чужой Origin (200 шт.)", q1 - q0 - 2 <= 3, db_queries=q1 - q0 - 2)
        await burst_connect("passkey", uri, origin, {"Cookie": cookie(4)})

        r, cn, ce = await idle_cpu(srv, uri, origin, int(100 * a.scale), {"Cookie": cookie(3)})
        report("passkey", f"простой, {cn} соединений", r["cpu_pct"] < 5, errors=ce, **r)
        handshake_robustness("passkey", srv, "/app", origin, cookie(2))
    finally:
        srv.stop()


async def ex_cli(a):
    """Python-клиенты примеров (chat_cli.py, console_cli.py): однократный прогон с замером времени."""
    for name, script, path, origin, extra, env in (
            ("chat_cli.py", "ChatServer.php", "/chat", "http://localhost:8080", ["--message", "hello from cli"], {"APP_URL": "http://localhost:8080"}),
            ("console_cli.py", "ConsoleDemoServer.php", "/console", "http://localhost:8081", ["--profile", "bash", "--command", "whoami"],
             {"APP_URL": "http://localhost:8081"})):
        srv = Srv("cli-" + name, script, env=env).start()
        try:
            times, rc = [], 0
            for _ in range(5):
                t = time.perf_counter()
                r = subprocess.run([sys.executable, str(EX / name), "--url", f"ws://127.0.0.1:{srv.port}{path}", "--origin", origin, *extra],
                                   capture_output=True, text=True, timeout=30)
                times.append(time.perf_counter() - t)
                rc |= r.returncode
            report("cli", name, rc == 0, runs=5, wall_p50_s=round(pct(times, 50), 2), wall_max_s=round(max(times), 2), exit_code=rc,
                   output=(r.stdout.strip().splitlines() or [""])[-1][:60])
        finally:
            srv.stop()


EXAMPLES = {"exchange": ex_exchange, "chat": ex_chat, "chart": ex_chart, "console": ex_console, "passkey": ex_passkey, "cli": ex_cli}


async def main(a):
    want = list(EXAMPLES) if not a.only else a.only.split(",")
    for name in want:
        if name not in EXAMPLES:
            sys.exit(f"неизвестный пример: {name} (доступны: {', '.join(EXAMPLES)})")
        print(f"\n=== {name} ===", flush=True)
        try:
            await EXAMPLES[name](a)
        except Exception as e:  # noqa: BLE001
            report(name, "сценарий прерван", False, error=f"{type(e).__name__}: {e}")
    out = OUT / (f"examples.{'-'.join(want)}.json" if a.only else "examples.json")
    out.write_text(json.dumps(RESULTS, ensure_ascii=False, indent=1))
    bad = [r for r in RESULTS if not r["ok"]]
    print(f"\nитого: {len(RESULTS)} проверок, не пройдено {len(bad)}  (результаты: {out})")
    for r in bad:
        print(f"  НЕ ПРОЙДЕНО: {r['example']} / {r['scenario']}")
    return 1 if bad else 0


if __name__ == "__main__":
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--only", help="exchange,chat,chart,console,passkey,cli")
    p.add_argument("--scale", type=float, default=1.0, help="множитель числа клиентов/сообщений")
    sys.exit(asyncio.run(main(p.parse_args())))
