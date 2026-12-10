#!/usr/bin/env python3

import argparse
import asyncio
import json
import sys

from websockets import connect
from websockets.exceptions import WebSocketException


def parse_args():
    parser = argparse.ArgumentParser(description="PHPSocket mock console client")
    parser.add_argument("--url", default="ws://localhost:18004/console")
    parser.add_argument("--origin", default="http://localhost:8081")
    parser.add_argument("--profile", help="demo profile: bash, sh, or powershell")
    parser.add_argument("--command", help="send one demo command and exit")
    args = parser.parse_args()
    if args.command is not None and len(args.command) > 80:
        parser.error("--command must be at most 80 characters")
    return args


async def receive_event(websocket):
    raw = await asyncio.wait_for(websocket.recv(), timeout=10)
    try:
        event = json.loads(raw)
    except json.JSONDecodeError as error:
        raise RuntimeError("Сервер прислал некорректный JSON.") from error
    if not isinstance(event, dict):
        raise RuntimeError("Сервер прислал событие неверного формата.")
    if event.get("type") == "error":
        raise RuntimeError(event.get("text", "Ошибка демо-сервера."))
    return event


async def choose_profile(websocket, profiles, requested=None):
    print("Доступные демо-профили:")
    for profile, label in profiles.items():
        print("  {0}: {1}".format(profile, label))

    if requested is None:
        default = next(iter(profiles))
        try:
            answer = await asyncio.to_thread(input, "Профиль [{0}]: ".format(default))
        except EOFError:
            return None
        requested = answer.strip() or default
    if requested not in profiles:
        raise RuntimeError("Неизвестный демо-профиль: " + requested)

    await websocket.send(json.dumps({"type": "select_profile", "profile": requested}))
    event = await receive_event(websocket)
    if event.get("type") != "profile_selected":
        raise RuntimeError("Сервер не подтвердил выбор профиля.")
    prompt = event.get("prompt", "demo$ ")
    print("Профиль: {0}".format(event.get("label", requested)))
    return prompt


def show_result(event):
    event_type = event.get("type")
    if event_type == "result":
        print(event.get("output", ""))
    elif event_type == "clear":
        print("\n" * 40, end="")
    elif event_type == "error":
        print("Ошибка: " + event.get("text", "ошибка"), file=sys.stderr)
    else:
        raise RuntimeError("Неожиданный ответ демо-сервера.")


async def send_command(websocket, prompt, command):
    print(prompt + command)
    await websocket.send(json.dumps({"type": "command", "command": command}))
    show_result(await receive_event(websocket))


async def run_console(args):
    async with connect(args.url, origin=args.origin, open_timeout=10, max_size=4096) as websocket:
        ready = await receive_event(websocket)
        if ready.get("type") != "ready" or not isinstance(ready.get("profiles"), dict) or not ready["profiles"]:
            raise RuntimeError("Сервер не прислал список демо-профилей.")
        print(ready.get("notice", "Подключено к mock-консоли."))

        prompt = await choose_profile(websocket, ready["profiles"], args.profile)
        if prompt is None:
            return
        if args.command is not None:
            await send_command(websocket, prompt, args.command)
            return

        print("Команды только имитируются; /shell меняет демо-профиль, /quit завершает работу.")
        while True:
            try:
                command = await asyncio.to_thread(input, prompt)
            except EOFError:
                break
            command = command.strip()
            if command in {"/quit", "/exit"}:
                break
            if command == "/shell":
                prompt = await choose_profile(websocket, ready["profiles"])
                if prompt is None:
                    break
                continue
            if not command:
                continue
            if len(command) > 80:
                print("Команда длиннее 80 символов.", file=sys.stderr)
                continue
            await send_command(websocket, prompt, command)


def main():
    args = parse_args()
    try:
        asyncio.run(run_console(args))
    except (OSError, WebSocketException, asyncio.TimeoutError, RuntimeError) as error:
        print("Ошибка консоли: " + str(error), file=sys.stderr)
        return 1
    except KeyboardInterrupt:
        print("\nВыход из консоли.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
