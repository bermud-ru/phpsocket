#!/usr/bin/env python3

import argparse
import asyncio
import json
import sys

from websockets import connect
from websockets.exceptions import WebSocketException


def parse_args():
    parser = argparse.ArgumentParser(description="PHPSocket WebSocket chat client")
    parser.add_argument("--url", default="ws://localhost:18003/chat")
    parser.add_argument("--origin", default="http://localhost:8080")
    parser.add_argument("--name", default="Python CLI", help="chat nickname (up to 24 characters)")
    parser.add_argument(
        "--message",
        help="send one message, wait for its broadcast, and exit",
    )
    args = parser.parse_args()
    if len(args.name) > 24:
        parser.error("--name must be at most 24 characters")
    if args.message is not None and (not args.message.strip() or len(args.message) > 1000):
        parser.error("--message must contain 1 to 1000 characters")
    return args


def show_event(raw):
    try:
        event = json.loads(raw)
    except json.JSONDecodeError:
        print(raw, flush=True)
        return None

    event_type = event.get("type")
    if event_type == "message":
        print(
            "[{time}] {nickname}: {text}".format(
                time=event.get("time", "--:--:--"),
                nickname=event.get("nickname", "Гость"),
                text=event.get("text", ""),
            ),
            flush=True,
        )
    elif event_type == "system":
        print("* " + event.get("text", ""), flush=True)
    elif event_type == "error":
        print("Ошибка: " + event.get("text", ""), file=sys.stderr, flush=True)
    elif event_type == "ready":
        print("Подключено к PHPSocket.", flush=True)
    return event


async def receive_one_shot(websocket, args):
    await websocket.send(json.dumps({"type": "message", "text": args.message}))
    while True:
        event = show_event(await asyncio.wait_for(websocket.recv(), timeout=10))
        if event and event.get("type") == "error":
            raise RuntimeError(event.get("text", "Сервер отклонил сообщение."))
        if (
            event
            and event.get("type") == "message"
            and event.get("nickname") == args.name
            and event.get("text") == args.message.strip()
        ):
            return


async def receive_messages(websocket):
    async for raw in websocket:
        show_event(raw)


async def run_chat(args):
    async with connect(args.url, origin=args.origin, open_timeout=10, max_size=4096) as websocket:
        await websocket.send(json.dumps({"type": "join", "name": args.name}))
        if args.message is not None:
            await receive_one_shot(websocket, args)
            return

        receiver = asyncio.create_task(receive_messages(websocket))
        try:
            while True:
                try:
                    line = await asyncio.to_thread(input, "> ")
                except EOFError:
                    break
                text = line.strip()
                if text in {"/quit", "/exit"}:
                    break
                if not text:
                    continue
                if len(text) > 1000:
                    print("Сообщение длиннее 1000 символов.", file=sys.stderr, flush=True)
                    continue
                await websocket.send(json.dumps({"type": "message", "text": text}))
        finally:
            receiver.cancel()
            try:
                await receiver
            except asyncio.CancelledError:
                pass


def main():
    args = parse_args()
    try:
        asyncio.run(run_chat(args))
    except (OSError, WebSocketException, asyncio.TimeoutError, RuntimeError) as error:
        print("Ошибка чата: " + str(error), file=sys.stderr)
        return 1
    except KeyboardInterrupt:
        print("\nВыход из чата.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
