#!/usr/bin/env python3
"""
ws.load.py — нагрузочный клиент для WebSocket-серверов на phpsocket (и любых, где сообщение рассылается остальным клиентам).

Сценарий: N клиентов подключаются, K из них (senders) шлют по M сообщений; сервер рассылает каждое сообщение всем,
кроме отправителя, поэтому ожидаемо доставок = K * M * (N - 1).
Меряем: время подключения (рукопожатие + приветствие), задержку доставки (от send у отправителя до recv у получателя —
часы одного процесса, поэтому значение честное), потери, пропускную способность доставки.

    ws.load.py --port 18001 --clients 50 --senders 5 --messages 50 [--origin https://site] [--tsv summary.tsv --name ws.single]

Клиент и сервер конкурируют за CPU на одной машине — смотрите на относительные значения и потери, не на абсолют.
"""
import argparse
import asyncio
import statistics
import sys
import time

import websockets


def pct(values, p):
    if not values:
        return float("nan")
    values = sorted(values)
    return values[min(len(values) - 1, int(round(p / 100 * (len(values) - 1))))]


async def main(a):
    uri = f"ws://{a.host}:{a.port}{a.path}"
    pad = "x" * max(0, a.size)
    latencies, connect_ms, errors = [], [], []
    state = {"first_send": None, "last_recv": None, "received": 0, "foreign": 0}
    sockets = []

    async def open_one(i):
        t = time.perf_counter()
        try:
            ws = await websockets.connect(uri, origin=a.origin, open_timeout=a.timeout, max_size=None,
                                          ping_interval=None, compression=None, close_timeout=a.close_timeout)
            await asyncio.wait_for(ws.recv(), a.timeout)          # приветствие сервера при подключении
        except Exception as e:                                    # noqa: BLE001
            errors.append(f"client {i}: {type(e).__name__}: {e}")
            return None
        connect_ms.append((time.perf_counter() - t) * 1000)
        return ws

    # --- подключение пачками, чтобы не упереться в backlog listen() ---
    t0 = time.perf_counter()
    results = []
    for start in range(0, a.clients, a.batch):
        results += await asyncio.gather(*(open_one(i) for i in range(start, min(a.clients, start + a.batch))))
    sockets = [w for w in results if w is not None]
    t_connect = time.perf_counter() - t0

    async def reader(ws):
        try:
            async for msg in ws:
                now = time.perf_counter_ns()
                if isinstance(msg, bytes):
                    msg = msg.decode("utf8", "replace")
                parts = msg.split(":", 3)
                if len(parts) < 4 or not parts[2].isdigit():
                    state["foreign"] += 1
                    continue
                latencies.append((now - int(parts[2])) / 1e6)
                state["received"] += 1
                state["last_recv"] = time.perf_counter()
        except websockets.ConnectionClosed:
            pass

    readers = [asyncio.create_task(reader(w)) for w in sockets]
    senders = sockets[: a.senders]

    async def sender(sid, ws):
        for seq in range(a.messages):
            if state["first_send"] is None:
                state["first_send"] = time.perf_counter()
            await ws.send(f"{sid}:{seq}:{time.perf_counter_ns()}:{pad}")
            if a.interval:
                await asyncio.sleep(a.interval / 1000)

    await asyncio.gather(*(sender(i, w) for i, w in enumerate(senders)))
    t_sent = time.perf_counter()

    expected = len(senders) * a.messages * (len(sockets) - 1)
    deadline = time.perf_counter() + a.settle
    while state["received"] < expected and time.perf_counter() < deadline:
        await asyncio.sleep(0.05)

    # закрываем параллельно и с коротким таймаутом: сервер может не отвечать на закрывающее рукопожатие
    t_close = time.perf_counter()
    await asyncio.gather(*(w.close() for w in sockets), return_exceptions=True)
    if readers:
        await asyncio.wait(readers, timeout=2)
    closed_in = time.perf_counter() - t_close

    got = state["received"]
    span = (state["last_recv"] or t_sent) - (state["first_send"] or t_sent)
    loss = 100 * (1 - got / expected) if expected else 0.0
    rate = got / span if span > 0 else 0.0

    print(f"подключено          {len(sockets)}/{a.clients} за {t_connect:.2f} с"
          f"   (рукопожатие p50 {pct(connect_ms, 50):.1f} / p95 {pct(connect_ms, 95):.1f} / max {max(connect_ms or [0]):.1f} мс)")
    print(f"отправлено          {len(senders) * a.messages} сообщений ({len(senders)} отправителей x {a.messages}, {a.size} байт + заголовок)")
    print(f"доставок            {got} из {expected} ожидаемых   потери {loss:.2f}%   чужих/прочих {state['foreign']}")
    print(f"задержка доставки   p50 {pct(latencies, 50):.2f}  p95 {pct(latencies, 95):.2f}  p99 {pct(latencies, 99):.2f}"
          f"  max {max(latencies or [0]):.2f} мс   mean {statistics.fmean(latencies) if latencies else 0:.2f}")
    print(f"пропускная способн. {rate:,.0f} доставок/с (за {span:.2f} с)")
    if closed_in > a.close_timeout + 1:
        print(f"закрытие            {closed_in:.1f} с (сервер медленно отвечает на закрывающее рукопожатие)")
    for e in errors[:5]:
        print("ОШИБКА", e)
    if len(errors) > 5:
        print(f"... и ещё {len(errors) - 5} ошибок")

    if a.tsv:
        with open(a.tsv, "a", encoding="utf8") as f:
            f.write("\t".join(map(str, [a.name, f"{rate:.1f}", f"{statistics.fmean(latencies) if latencies else 0:.2f}",
                                         f"{pct(latencies, 50):.1f}", f"{pct(latencies, 95):.1f}", f"{pct(latencies, 99):.1f}",
                                         f"{max(latencies or [0]):.1f}", f"{len(errors)}/{loss:.2f}%"])) + "\n")
    # ненулевой код — потери или ошибки подключения: удобно для CI
    return 1 if (errors or loss > a.max_loss) else 0


if __name__ == "__main__":
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--host", default="127.0.0.1")
    p.add_argument("--port", type=int, default=18001)
    p.add_argument("--path", default="/")
    p.add_argument("--origin", default=None, help="заголовок Origin (нужен серверу dashboard-web, где включена проверка)")
    p.add_argument("--clients", type=int, default=50)
    p.add_argument("--senders", type=int, default=5)
    p.add_argument("--messages", type=int, default=50, help="сообщений на отправителя")
    p.add_argument("--size", type=int, default=64, help="размер полезной нагрузки, байт")
    p.add_argument("--interval", type=float, default=0, help="пауза между сообщениями отправителя, мс")
    p.add_argument("--batch", type=int, default=25, help="сколько клиентов подключать одновременно")
    p.add_argument("--settle", type=float, default=5.0, help="сколько ждать запоздавшие доставки, с")
    p.add_argument("--timeout", type=float, default=10.0)
    p.add_argument("--close-timeout", dest="close_timeout", type=float, default=1.0)
    p.add_argument("--max-loss", type=float, default=0.0, help="допустимые потери, %% (иначе код возврата 1)")
    p.add_argument("--tsv", default=None, help="дописать строку сводки в файл")
    p.add_argument("--name", default="ws.load")
    sys.exit(asyncio.run(main(p.parse_args())))
