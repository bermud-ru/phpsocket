#!/usr/bin/env python3
"""
spreadsheet.load.py — нагрузочный тест общей таблицы (examples/SpreadsheetServer.php) через WebSocket.

Сам поднимает сервер, подключает много клиентов, каждый из которых ведёт СВОЮ модель таблицы по ревизиям (как браузер), и
проверяет не только скорость, но и гарантии коллективной работы:
  * сходимость — после нагрузки модель каждого клиента равна свежему снимку сервера (diverged = 0);
  * порядок — сообщения приходят без пропусков ревизий (gaps = 0);
  * конфликты — при гонке за одну ячейку ровно одна правка побеждает, остальные получают conflict.

    ./spreadsheet.load.py                          # все сценарии
    ./spreadsheet.load.py --only join,edits,hot    # выбранные: join edits saturate hot fanout presence struct idle ratelimit
    ./spreadsheet.load.py --scale 0.5              # меньше клиентов/операций (медленная машина)

Сценарии: join (подключение N клиентов к заполненной таблице) · edits (правки разных ячеек, два уровня нагрузки) · saturate (предел пропускной
способности сервера) · hot (все правят одну ячейку) · fanout (одна ячейка — тысячи зависимых формул) · presence (шторм курсоров) ·
struct (вставка/удаление строк под нагрузкой) · idle (простой с 200 клиентами) · ratelimit (один «шумный» клиент и спокойный сосед).

Клиент и сервер делят CPU: сравнивайте относительные значения (до/после правки), а не абсолют. Код возврата 1 — расхождение моделей,
пропуск ревизий или провал сценария.
"""
import argparse
import asyncio
import importlib.util
import json
import os
import random
import sys
import time
from pathlib import Path

import websockets

HERE = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location("exload", HERE / "examples.load.py")
ex = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ex)                                     # Srv, Meter, pct, ms — общие средства стенда примеров

ORIGIN = "http://localhost:8080"
OUT = ex.OUT
RESULTS = []
RUN = [0]                                                       # номер прогона drive(): разные случайные последовательности, иначе повтор значений даёт «пустые» правки
SENT = {}                                                       # (server_id_автора, id_операции) → момент отправки: общий для всех клиентов процесса
pct, ms = ex.pct, ex.ms


# --------------------------------------------------------------------------- адреса и сдвиг (зеркало Sheet.php / spreadsheet.html)

def col_name(n):
    s = ""
    while n > 0:
        n, r = divmod(n - 1, 26)
        s = chr(65 + r) + s
    return s


def col_index(s):
    n = 0
    for ch in s:
        n = n * 26 + (ord(ch) - 64)
    return n


def parse_addr(a):
    i = 0
    while i < len(a) and a[i].isalpha():
        i += 1
    return col_index(a[:i]), int(a[i:])


def addr(c, r):
    return f"{col_name(c)}{r}"


def shift_point(op, at, c, r):
    is_row = op.endswith("Row")
    ins = op[0] == "i"
    v = r if is_row else c
    if ins:
        if v >= at:
            v += 1
    else:
        if v == at:
            return None
        if v > at:
            v -= 1
    return (c, v) if is_row else (v, r)


# --------------------------------------------------------------------------- клиент

class Cl:
    """Клиент протокола с собственной моделью таблицы, счётчиками и измерением задержек."""

    def __init__(self, name, url):
        self.name, self.url = name, url
        self.model, self.rev, self.rows, self.cols = {}, 0, 0, 0
        self.me = None
        self.seq = 1
        self.inflight = set()
        self.slot = asyncio.Event()
        self.ack, self.fan, self.struct_lat = [], [], []
        self.counts = {"cells": 0, "struct": 0, "presence": 0, "conflict": 0, "ack": 0, "error": 0, "gaps": 0, "stale": 0, "rate_limited": 0}
        self.bytes_rx = 0
        self.snap_bytes = 0
        self.snap_ms = 0.0
        self.syncing = False
        self.ready = asyncio.Event()
        self.struct_ids = {}
        self.ws = None
        self.task = None

    async def open(self, timeout=10):
        t = time.perf_counter()
        self.ws = await ex.ws_open(self.url, ORIGIN, None, timeout)
        self.t_open = t
        self.task = asyncio.create_task(self.pump())
        await asyncio.wait_for(self.ready.wait(), timeout)
        return self

    async def close(self):
        try:
            await self.ws.close()
        except Exception:                                       # noqa: BLE001
            pass
        if self.task:
            await ex.wait_tasks([self.task], 1)

    async def send(self, **m):
        await self.ws.send(json.dumps(m))

    async def pump(self):
        try:
            async for raw in self.ws:
                self.bytes_rx += len(raw)
                self.handle(json.loads(raw), len(raw))
        except websockets.ConnectionClosed:
            pass

    def done(self, op_id):
        self.inflight.discard(op_id)
        self.slot.set()

    def handle(self, m, size):
        t = m["type"]
        now = time.perf_counter_ns()
        if t == "ready":
            asyncio.ensure_future(self.send(type="hello", name=self.name))
        elif t == "snapshot":
            self.model = {a: tuple(v) for a, v in m["cells"].items()}
            self.rev, self.rows, self.cols, self.me = m["rev"], m["rows"], m["cols"], m["you"]["id"]
            self.snap_bytes, self.snap_ms = size, (time.perf_counter() - self.t_open) * 1000
            self.syncing = False
            self.ready.set()
        elif t == "cells":
            if self.syncing:
                return
            if m["rev"] != self.rev + 1:
                self.counts["gaps"] += 1
                self.syncing = True
                asyncio.ensure_future(self.send(type="resync"))
                return
            self.rev = m["rev"]
            self.counts["cells"] += 1
            for a, raw, shown, ver in m["changes"]:
                if raw == "":
                    self.model.pop(a, None)
                else:
                    self.model[a] = (raw, shown, ver)
            sent = SENT.get((m["by"], m["id"])) if m.get("id") is not None else None
            if sent is not None:                                 # задержку считаем по общим часам процесса: автору — подтверждение, остальным — доставка
                if m["by"] == self.me:
                    self.ack.append(ms(now - sent))
                else:
                    self.fan.append(ms(now - sent))
            if m["by"] == self.me and m.get("id") is not None:
                self.done(m["id"])
        elif t == "struct":
            if self.syncing:
                return
            if m["rev"] != self.rev + 1:
                self.counts["gaps"] += 1
                self.syncing = True
                asyncio.ensure_future(self.send(type="resync"))
                return
            self.rev = m["rev"]
            self.counts["struct"] += 1
            moved = {}
            for a, v in self.model.items():
                c, r = parse_addr(a)
                p = shift_point(m["op"], m["at"], c, r)
                if p:
                    moved[addr(*p)] = v
            self.model = moved
            if m["op"] == "insertRow": self.rows += 1
            elif m["op"] == "deleteRow": self.rows -= 1
            elif m["op"] == "insertCol": self.cols += 1
            else: self.cols -= 1
            for a, raw, shown, ver in m["changes"]:
                if raw == "":
                    self.model.pop(a, None)
                else:
                    self.model[a] = (raw, shown, ver)
            t0 = SENT.get(("struct", m["by"], m["id"])) if m.get("id") is not None else None
            if t0 is not None and m["by"] == self.me:
                self.struct_lat.append(ms(now - t0))
            if m["by"] == self.me and m.get("id") is not None:
                self.done(m["id"])
        elif t == "presence":
            self.counts["presence"] += 1
        elif t == "ack":
            self.counts["ack"] += 1
            self.done(m.get("id"))
        elif t == "conflict":
            self.counts["conflict"] += 1
            if m.get("code") == "stale":
                self.counts["stale"] += 1
            self.done(m.get("id"))
            c = m.get("cell")
            if c:                                              # актуальное значение из ответа — в модель, как делает браузер
                if c[1] == "":
                    self.model.pop(c[0], None)
                else:
                    self.model[c[0]] = (c[1], c[2], c[3])
        elif t == "error":
            code = m.get("code", "error")
            self.counts["rate_limited" if code == "rate_limited" else "error"] += 1
            if m.get("id") is not None:
                self.done(m["id"])

    async def edit(self, cell, value, base=None, force=False, window=None):
        if window:
            while len(self.inflight) >= window:
                self.slot.clear()
                await self.slot.wait()
        i = self.seq
        self.seq += 1
        self.inflight.add(i)
        SENT[(self.me, i)] = time.perf_counter_ns()
        msg = dict(type="edit", id=i, cell=cell, value=str(value), seen=self.rev)
        if base is not None:
            msg["base"] = base
        if force:
            msg["force"] = True
        await self.send(**msg)
        return i

    async def struct(self, op, at):
        i = self.seq
        self.seq += 1
        self.inflight.add(i)
        SENT[("struct", self.me, i)] = time.perf_counter_ns()
        await self.send(type="struct", id=i, op=op, at=at, seen=self.rev)
        return i


# --------------------------------------------------------------------------- общие шаги

def report(scenario, ok, **m):
    row = {"scenario": scenario, "ok": ok, **m}
    RESULTS.append(row)
    print(f"[{'ok  ' if ok else 'FAIL'}] {scenario:<34} " + "  ".join(f"{k}={v}" for k, v in m.items()), flush=True)


def start_server(name, **env):
    e = {"APP_URL": ORIGIN, "SHEET_SEED": "0", "SHEET_RATE": "0", "SHEET_ROWS": "200", "SHEET_COLS": "26", **{k: str(v) for k, v in env.items()}}
    srv = ex.Srv(name, "SpreadsheetServer.php", env=e).start()
    srv.url = f"ws://127.0.0.1:{srv.port}/sheet"
    return srv


async def open_many(srv, n, prefix="c", batch=25):
    out = []
    for s in range(0, n, batch):
        out += await asyncio.gather(*(Cl(f"{prefix}{i}", srv.url).open() for i in range(s, min(n, s + batch))))
    return out


async def prefill(srv, rows=200, cols=26, formula_cols=4):
    """Заполняет таблицу одним клиентом, не дожидаясь ответов (конвейер): числа и формулы вида SUM/умножение/IF/AVG."""
    loader = await Cl("loader", srv.url).open()
    last = col_name(cols - formula_cols)
    edits = []
    rnd = random.Random(7)
    for r in range(1, rows + 1):
        for c in range(1, cols - formula_cols + 1):
            edits.append((addr(c, r), str(rnd.randint(1, 99))))
        k = cols - formula_cols
        edits += [(addr(k + 1, r), f"=SUM(A{r}:{last}{r})"), (addr(k + 2, r), f"={addr(k + 1, r)}*2"),
                  (addr(k + 3, r), f"=IF({addr(k + 2, r)}>100,1,0)"), (addr(cols, r), f"=AVG(A{r}:{last}{r})+MAX(A{r}:B{r})")]
    rev0 = loader.rev
    t = time.perf_counter()
    for a, v in edits:
        await loader.edit(a, v)
    while loader.rev < rev0 + len(edits):
        await asyncio.sleep(0.01)
        if time.perf_counter() - t > 120:
            raise TimeoutError("таблица не заполнилась")
    dt = time.perf_counter() - t
    await loader.close()
    return len(edits), dt


async def truth_of(srv):
    t = await Cl("truth", srv.url).open()
    return t


async def check_convergence(srv, clients, settle=8.0):
    """Ждёт, пока клиенты догонят сервер, и сравнивает их модели со свежим снимком."""
    truth = await truth_of(srv)
    end = time.time() + settle
    while time.time() < end and any(c.rev != truth.rev for c in clients):
        await asyncio.sleep(0.05)
        if any(c.syncing for c in clients):
            continue
    bad = [c.name for c in clients if c.model != truth.model or c.rev != truth.rev or (c.rows, c.cols) != (truth.rows, truth.cols)]
    gaps = sum(c.counts["gaps"] for c in clients)
    await truth.close()
    return len(bad), gaps, truth.rev


def lat(values, prefix):
    return {f"{prefix}_p50_ms": round(pct(values, 50), 1), f"{prefix}_p95_ms": round(pct(values, 95), 1), f"{prefix}_p99_ms": round(pct(values, 99), 1)}


async def drive(clients, seconds, rate=None, window=4, cell_fn=None):
    """Каждый клиент правит свои ячейки: rate операций/с (None — как можно быстрее, не более window «в пути»)."""
    deadline = time.perf_counter() + seconds
    sent = [0] * len(clients)
    RUN[0] += 1
    run_id = RUN[0]

    async def one(idx, c):
        rnd = random.Random(idx * 7919 + run_id * 104729)
        gap = 1.0 / rate if rate else 0.0
        nxt = time.perf_counter()
        while time.perf_counter() < deadline:
            a = cell_fn(idx, rnd) if cell_fn else addr(rnd.randint(1, 22), idx + 1)
            await c.edit(a, rnd.randint(1, 999), window=window)
            sent[idx] += 1
            if gap:
                nxt += gap
                await asyncio.sleep(max(0.0, nxt - time.perf_counter()))
            else:
                await asyncio.sleep(0)
    await asyncio.gather(*(one(i, c) for i, c in enumerate(clients)))
    return sum(sent)


# --------------------------------------------------------------------------- сценарии

async def sc_join(a):
    srv = start_server("sheet-join")
    try:
        n_cells, dt = await prefill(srv)
        report("заполнение таблицы 200×26", True, cells=n_cells, seconds=round(dt, 1), ops_s=round(n_cells / dt), note="один клиент, конвейер без ожидания ответов")
        for n in (10, int(50 * a.scale) or 1, int(200 * a.scale) or 1):
            meter = ex.Meter(srv)
            t = time.perf_counter()
            cls = await open_many(srv, n)
            total = time.perf_counter() - t
            m = meter.done()
            snaps = [c.snap_ms for c in cls]
            report(f"join {n} клиентов", len(cls) == n, snapshot_kb=round(cls[0].snap_bytes / 1024), cells=len(cls[0].model), total_s=round(total, 2),
                   snap_p50_ms=round(pct(snaps, 50)), snap_p95_ms=round(pct(snaps, 95)), snap_max_ms=round(max(snaps)), **m)
            await asyncio.gather(*(c.close() for c in cls))
    finally:
        srv.stop()


async def run_edits(srv, name, n, rate, seconds, window=4):
    cls = await open_many(srv, n)
    meter = ex.Meter(srv)
    t = time.perf_counter()
    sent = await drive(cls, seconds, rate=rate, window=window)
    await asyncio.sleep(0.5)
    dt = time.perf_counter() - t
    m = meter.done()
    diverged, gaps, rev = await check_convergence(srv, cls)
    ack = [x for c in cls for x in c.ack]
    fan = [x for c in cls for x in c.fan]
    acked = len(ack)
    rx = sum(c.counts["cells"] for c in cls)
    unacked = sum(len(c.inflight) for c in cls)
    noop = sum(c.counts["ack"] for c in cls)                           # правка не изменила ячейку (то же значение): ответ ack без новой ревизии
    report(name, diverged == 0 and gaps == 0 and unacked == 0 and sum(c.counts["error"] for c in cls) == 0, clients=n, sent=sent, acked=acked, unacked=unacked, noop=noop,
           ops_s=round(acked / dt), deliveries_s=round(rx / dt), **lat(ack, "ack"), **lat(fan, "fanout"), diverged=diverged, gaps=gaps,
           conflicts=sum(c.counts["conflict"] for c in cls), mb_rx=round(sum(c.bytes_rx for c in cls) / 1048576, 1), **m)
    await asyncio.gather(*(c.close() for c in cls))
    return acked / dt


async def sc_edits(a):
    srv = start_server("sheet-edits")
    try:
        await prefill(srv)
        n = int(30 * a.scale) or 2
        await run_edits(srv, f"правки {n}×5/с (≈{n * 5} оп/с)", n, 5, 8)
        await run_edits(srv, f"правки {n}×20/с (≈{n * 20} оп/с)", n, 20, 8)
    finally:
        srv.stop()


async def sc_saturate(a):
    srv = start_server("sheet-sat")
    try:
        await prefill(srv)
        for n in (4, int(20 * a.scale) or 2):
            await run_edits(srv, f"предел: {n} клиентов без пауз", n, None, 6, window=8)
    finally:
        srv.stop()


async def sc_hot(a):
    srv = start_server("sheet-hot")
    try:
        n = int(20 * a.scale) or 2
        cls = await open_many(srv, n)
        won = [0] * n
        meter = ex.Meter(srv)
        deadline = time.perf_counter() + 6

        async def fight(i, c):
            rnd = random.Random(i)
            while time.perf_counter() < deadline:
                cur = c.model.get("A1")
                before = c.rev
                await c.edit("A1", rnd.randint(1, 10 ** 6), base=cur[2] if cur else 0, window=1)
                while c.inflight and time.perf_counter() < deadline + 2:
                    await asyncio.sleep(0.001)
                if c.counts["conflict"] == getattr(c, "_c", 0):
                    won[i] += 1
                c._c = c.counts["conflict"]
        await asyncio.gather(*(fight(i, c) for i, c in enumerate(cls)))
        m = meter.done()
        diverged, gaps, rev = await check_convergence(srv, cls)
        total_ok, total_conf = sum(won), sum(c.counts["conflict"] for c in cls)
        report(f"одна ячейка, {n} клиентов", diverged == 0 and gaps == 0 and total_ok > 0, accepted=total_ok, conflicts=total_conf,
               conflict_pct=round(100 * total_conf / max(1, total_ok + total_conf)), accepted_s=round(total_ok / 6),
               fairness_min_max=f"{min(won)}..{max(won)}", diverged=diverged, gaps=gaps, **lat([x for c in cls for x in c.ack], "ack"), **m)
        await asyncio.gather(*(c.close() for c in cls))
    finally:
        srv.stop()


async def sc_fanout(a):
    for kind, k in (("зависимых", 100), ("зависимых", 1000), ("зависимых", 4900), ("цепочка", 2000)):
        srv = start_server(f"sheet-fan{k}")
        try:
            loader = await Cl("loader", srv.url).open()
            await loader.edit("A1", 1)
            if kind == "цепочка":
                pos = lambda i: addr(1 + (i - 1) // 100, ((i - 1) % 100) + 1)          # noqa: E731  A1..A100, B1..
                await loader.edit(pos(1), 1)
                for i in range(2, k + 1):
                    await loader.edit(pos(i), f"={pos(i - 1)}+1")
                src = pos(1)
            else:
                for i in range(k):
                    await loader.edit(addr(2 + i % 25, 2 + i // 25), f"=A1*{i + 1}")
                src = "A1"
            t_wait = time.perf_counter()
            while loader.rev < k + (2 if kind == "цепочка" else 1):
                await asyncio.sleep(0.01)
                if time.perf_counter() - t_wait > 60 or loader.counts["error"]:
                    raise TimeoutError(f"таблица не заполнилась: rev={loader.rev}, ошибок={loader.counts['error']}")
            obs = await Cl("obs", srv.url).open()
            meter = ex.Meter(srv)
            loader.ack.clear()
            for i in range(20):
                await loader.edit(src, 100 + i, window=1)
                while loader.inflight:
                    await asyncio.sleep(0.001)
            await asyncio.sleep(0.5)
            m = meter.done()
            diverged, gaps, rev = await check_convergence(srv, [loader, obs])
            kb = obs.bytes_rx / max(1, obs.counts["cells"]) / 1024
            report(f"{kind} {k}: правка источника", diverged == 0 and gaps == 0, **lat(loader.ack, "ack"), **lat(obs.fan, "fanout"),
                   msg_kb=round(kb, 1), diverged=diverged, **m)
            await loader.close(); await obs.close()
        finally:
            srv.stop()


async def sc_presence(a):
    srv = start_server("sheet-pres")
    try:
        await prefill(srv)
        n = int(50 * a.scale) or 3
        cls = await open_many(srv, n)
        probe = await Cl("probe", srv.url).open()
        seconds, per_s = 5, 20
        meter = ex.Meter(srv)
        deadline = time.perf_counter() + seconds
        sent = [0]

        async def mover(i, c):
            rnd = random.Random(i)
            while time.perf_counter() < deadline:
                await c.send(type="select", cell=addr(rnd.randint(1, 26), rnd.randint(1, 200)), editing=rnd.random() < .2)
                sent[0] += 1
                await asyncio.sleep(1.0 / per_s)

        async def prober():
            rnd = random.Random(99)
            while time.perf_counter() < deadline:
                await probe.edit(addr(rnd.randint(1, 22), 150), rnd.randint(1, 99), window=2)
                await asyncio.sleep(0.05)

        await asyncio.gather(prober(), *(mover(i, c) for i, c in enumerate(cls)))
        await asyncio.sleep(1.0)
        m = meter.done()
        expected = sent[0] * (n + 1 - 1)                                   # каждому, кроме отправителя (n движущихся + 1 пробный получатель)
        got = sum(c.counts["presence"] for c in cls) + probe.counts["presence"]
        diverged, gaps, rev = await check_convergence(srv, cls + [probe])
        report(f"курсоры: {n} клиентов × {per_s}/с", diverged == 0 and gaps == 0 and got >= 0.99 * expected, selects=sent[0], deliveries=f"{got}/{expected}",
               loss_pct=round(100 * (1 - got / expected), 2) if expected else 0, deliveries_s=round(got / seconds), **lat(probe.ack, "edit_ack"),
               diverged=diverged, gaps=gaps, **m)
        await asyncio.gather(probe.close(), *(c.close() for c in cls))
    finally:
        srv.stop()


async def sc_struct(a):
    srv = start_server("sheet-struct")
    try:
        await prefill(srv)
        n = int(20 * a.scale) or 2
        cls = await open_many(srv, n)
        boss = await Cl("boss", srv.url).open()
        seconds = 8
        deadline = time.perf_counter() + seconds
        meter = ex.Meter(srv)

        async def restructure():
            i = 0
            while time.perf_counter() < deadline:
                await boss.struct("insertRow" if i % 2 == 0 else "deleteRow", 100)
                i += 1
                await asyncio.sleep(0.25)

        await asyncio.gather(restructure(), drive(cls, seconds, rate=10, window=4, cell_fn=lambda i, rnd: addr(rnd.randint(1, 22), i + 1)))
        await asyncio.sleep(0.8)
        m = meter.done()
        everyone = cls + [boss]
        diverged, gaps, rev = await check_convergence(srv, everyone)
        stale = sum(c.counts["stale"] for c in cls)
        report(f"вставка/удаление строк при {n} правящих", diverged == 0 and gaps == 0, struct_ops=boss.counts["struct"],
               **lat(boss.struct_lat, "struct"), stale_conflicts=stale, edits_acked=sum(len(c.ack) for c in cls), diverged=diverged, gaps=gaps, **m)
        await asyncio.gather(boss.close(), *(c.close() for c in cls))
    finally:
        srv.stop()


async def sc_idle(a):
    srv = start_server("sheet-idle")
    try:
        await prefill(srv, rows=50, cols=12)
        n = int(200 * a.scale) or 5
        cls = await open_many(srv, n)
        await asyncio.sleep(1)
        meter = ex.Meter(srv)
        await asyncio.sleep(5)
        m = meter.done()
        report(f"простой, {n} клиентов", m["cpu_pct"] < 5, connected=len(cls), **m)
        await asyncio.gather(*(c.close() for c in cls))
    finally:
        srv.stop()


async def sc_ratelimit(a):
    for label, env in (("без ограничителя (SHEET_RATE=0)", {"SHEET_RATE": 0}), ("с ограничителем 100 оп/с, всплеск 200", {"SHEET_RATE": 100, "SHEET_BURST": 200})):
        srv = start_server("sheet-rate", **env)
        try:
            noisy, calm = await Cl("noisy", srv.url).open(), await Cl("calm", srv.url).open()
            meter = ex.Meter(srv)
            deadline = time.perf_counter() + 5

            async def flood():
                rnd = random.Random(1)
                while time.perf_counter() < deadline:
                    await noisy.edit(addr(rnd.randint(1, 10), 1), rnd.randint(1, 999), window=60)

            async def probe():
                rnd = random.Random(2)
                while time.perf_counter() < deadline:
                    await calm.edit(addr(rnd.randint(1, 10), 20), rnd.randint(1, 999), window=2)
                    await asyncio.sleep(0.05)
            await asyncio.gather(flood(), probe())
            await asyncio.sleep(0.5)
            m = meter.done()
            diverged, gaps, _ = await check_convergence(srv, [noisy, calm])
            report(f"шумный сосед, {label}", diverged == 0 and gaps == 0, noisy_accepted_s=round(len(noisy.ack) / 5), noisy_rejected=noisy.counts["rate_limited"],
                   **lat(calm.ack, "calm_ack"), diverged=diverged, gaps=gaps, **m)
            await noisy.close(); await calm.close()
        finally:
            srv.stop()


SCENARIOS = {"join": sc_join, "edits": sc_edits, "saturate": sc_saturate, "hot": sc_hot, "fanout": sc_fanout, "presence": sc_presence,
             "struct": sc_struct, "idle": sc_idle, "ratelimit": sc_ratelimit}


async def main(a):
    want = list(SCENARIOS) if not a.only else a.only.split(",")
    for name in want:
        if name not in SCENARIOS:
            sys.exit(f"неизвестный сценарий: {name} (доступны: {', '.join(SCENARIOS)})")
        print(f"\n=== {name} ===", flush=True)
        SENT.clear()
        try:
            await SCENARIOS[name](a)
        except Exception as e:  # noqa: BLE001
            report(name, False, error=f"{type(e).__name__}: {e}")
    out = OUT / (f"spreadsheet.{'-'.join(want)}.json" if a.only else "spreadsheet.json")
    out.write_text(json.dumps(RESULTS, ensure_ascii=False, indent=1))
    bad = [r for r in RESULTS if not r["ok"]]
    print(f"\nитого: {len(RESULTS)} проверок, не пройдено {len(bad)}  (результаты: {out})")
    for r in bad:
        print(f"  НЕ ПРОЙДЕНО: {r['scenario']}")
    return 1 if bad else 0


if __name__ == "__main__":
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--only", help=",".join(SCENARIOS))
    p.add_argument("--scale", type=float, default=1.0, help="множитель числа клиентов")
    sys.exit(asyncio.run(main(p.parse_args())))
