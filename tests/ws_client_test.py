import asyncio
import base64
import json
import os
from pathlib import Path
import re
import unittest

import websockets


HOST = os.environ.get("PHPSOCKET_TEST_HOST", "127.0.0.1")
PORT = int(os.environ.get("PHPSOCKET_TEST_PORT", "18001"))
SERVICE_SOCKET = os.environ.get("PHPSOCKET_SERVICE_SOCKET")
TIMEOUT = 5


class WebSocketClientTests(unittest.IsolatedAsyncioTestCase):
    async def connect(self, path="/"):
        socket = await websockets.connect(f"ws://{HOST}:{PORT}{path}")
        try:
            greeting = await asyncio.wait_for(socket.recv(), TIMEOUT)
            self.assertTrue(greeting.startswith("сonnected ["), greeting)
            worker = re.search(r"\bworker=(\d+)$", greeting)
            self.assertIsNotNone(worker, greeting)
            return socket, int(worker.group(1))
        except Exception:
            await socket.close()
            raise

    async def wait_for_worker_marker(self, marker):
        Path(marker).unlink(missing_ok=True)
        deadline = asyncio.get_running_loop().time() + TIMEOUT
        while asyncio.get_running_loop().time() < deadline:
            try:
                return int(Path(marker).read_text())
            except FileNotFoundError:
                await asyncio.sleep(0.01)
        self.fail(f"worker did not enter the hold handshake: {marker}")

    async def clients_on_different_workers(self):
        marker = os.environ.get("PHPSOCKET_TEST_HOLD_MARKER")
        self.assertTrue(marker, "worker hold marker was not configured")
        first_task = asyncio.create_task(self.connect("/hold"))
        first = None
        second = None
        try:
            first_worker = await self.wait_for_worker_marker(marker)
            second, second_worker = await self.connect()
            first, connected_worker = await asyncio.wait_for(first_task, TIMEOUT)
            self.assertEqual(first_worker, connected_worker)
            self.assertNotEqual(first_worker, second_worker)
            return first, second
        except Exception:
            if not first_task.done():
                first_task.cancel()
                await asyncio.gather(first_task, return_exceptions=True)
            for socket in (first, second):
                if socket is not None:
                    await socket.close()
            raise

    async def test_open_and_broadcast_to_other_client(self):
        receiver, _ = await self.connect()
        sender, _ = await self.connect()
        async with receiver:
            async with sender:
                message = "hello from sender"
                await sender.send(message)
                self.assertEqual(await asyncio.wait_for(receiver.recv(), TIMEOUT), message)
                with self.assertRaises(asyncio.TimeoutError):
                    await asyncio.wait_for(sender.recv(), 0.25)

    async def test_ping_pong_fragmentation_and_large_frames(self):
        receiver, _ = await self.connect()
        sender, _ = await self.connect()
        async with receiver:
            async with sender:
                pong = await sender.ping()
                await asyncio.wait_for(pong, TIMEOUT)

                await sender.send(["fragment ", "sequence"])
                self.assertEqual(
                    await asyncio.wait_for(receiver.recv(), TIMEOUT),
                    "fragment sequence",
                )

                large_message = "x" * 70000
                await sender.send(large_message)
                await sender.send("after-large-frame")
                self.assertEqual(
                    await asyncio.wait_for(receiver.recv(), TIMEOUT),
                    large_message,
                )
                self.assertEqual(
                    await asyncio.wait_for(receiver.recv(), TIMEOUT),
                    "after-large-frame",
                )

    async def test_broadcast_is_worker_local(self):
        if (
            int(os.environ.get("PHPSOCKET_TEST_WORKERS", "1")) < 2
            or os.environ.get("PHPSOCKET_TEST_EXCHANGE") == "1"
        ):
            self.skipTest("requires two workers without FORK_EXCHANGE")

        first, second = await self.clients_on_different_workers()
        try:
            await first.send("message from worker one")
            with self.assertRaises(asyncio.TimeoutError):
                await asyncio.wait_for(second.recv(), 0.25)

            await second.send("message from worker two")
            with self.assertRaises(asyncio.TimeoutError):
                await asyncio.wait_for(first.recv(), 0.25)
        finally:
            await first.close()
            await second.close()

    async def test_broadcast_crosses_workers_with_exchange(self):
        if os.environ.get("PHPSOCKET_TEST_EXCHANGE") != "1":
            self.skipTest("requires the FORK_EXCHANGE example server")

        first, second = await self.clients_on_different_workers()
        try:
            await first.send("broadcast from first worker")
            self.assertEqual(
                await asyncio.wait_for(second.recv(), TIMEOUT),
                "broadcast from first worker",
            )
            await second.send("broadcast from second worker")
            self.assertEqual(
                await asyncio.wait_for(first.recv(), TIMEOUT),
                "broadcast from second worker",
            )
        finally:
            await first.close()
            await second.close()

    async def test_unix_service_broadcast_crosses_workers(self):
        if os.environ.get("PHPSOCKET_TEST_EXCHANGE") != "1":
            self.skipTest("requires the FORK_EXCHANGE example server")
        self.assertTrue(SERVICE_SOCKET, "service socket path was not configured")

        first, second = await self.clients_on_different_workers()
        writer = None
        try:
            _, writer = await asyncio.open_unix_connection(SERVICE_SOCKET)
            record = json.dumps(
                {"payload": base64.b64encode(b"broadcast from unix service").decode()}
            )
            writer.write((record + "\n").encode())
            await writer.drain()
            writer.close()
            await writer.wait_closed()
            writer = None

            expected = "broadcast from unix service"
            self.assertEqual(await asyncio.wait_for(first.recv(), TIMEOUT), expected)
            self.assertEqual(await asyncio.wait_for(second.recv(), TIMEOUT), expected)
        finally:
            if writer is not None:
                writer.close()
                await writer.wait_closed()
            await first.close()
            await second.close()


if __name__ == "__main__":
    unittest.main(verbosity=2)
