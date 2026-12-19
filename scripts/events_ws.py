#!/usr/bin/env python3
"""events_ws.py - Live dashboard updates for HomeIO's pages (homeio-events-ws.service, 127.0.0.1:1989).

The page opens wss://<site>/homeio/events-ws; Apache passes the WebSocket here. The viewer's login is checked by
asking events-auth.php with the viewer's own cookie (over the loopback address), and again every few minutes,
so a logout or an expired session ends the stream. Then every message scripts/event_hub.php publishes on
homeio/state/<name> (MQTT, the local Mosquitto broker) is sent on as {"topic": "<name>", "body": <its JSON>}: the
latest of each as soon as the page connects, then each change as it happens. Messages on homeio/live/<name>
(a new camera snapshot, a Frigate detection, a new Activity entry) are passed on as they come, and not kept. Read through mosquitto_sub, so no MQTT
library is needed.
"""
import asyncio
import json
import logging
import os
import urllib.request

import websockets
from websockets.asyncio.server import broadcast

LISTEN = ('127.0.0.1', 1989)
VERIFY = 'http://127.0.0.1/homeio/events-auth.php'
RECHECK_SECONDS = 300

logging.basicConfig(level=logging.INFO, format='%(asctime)s %(message)s')
log = logging.getLogger('events-ws')

latest = {}      # topic name -> the message sent to pages, for one that connects later
clients = set()


def logged_in(cookie):
    request = urllib.request.Request(VERIFY, headers={'Cookie': cookie, 'Host': 'localhost'})
    try:
        with urllib.request.urlopen(request, timeout=10) as response:
            return bool(json.loads(response.read()).get('success'))
    except Exception as e:
        log.info('session check failed: %s', e)
        return False


async def mqtt_reader():
    """Follows homeio/state/# and homeio/live/# for as long as this runs (restarting mosquitto_sub if it stops)."""
    while True:
        try:
            process = await asyncio.create_subprocess_exec(
                'mosquitto_sub', '-h', '127.0.0.1', '-k', '30', '-v', '-t', 'homeio/state/#', '-t', 'homeio/live/#',
                stdout=asyncio.subprocess.PIPE, limit=16 * 1024 * 1024,
                # Signed in as HomeIO: mosquitto_sub reads its login from this folder, not the command line
                env={**os.environ, 'XDG_CONFIG_HOME': '/etc/homeio/mqtt-cli'})
            while line := await process.stdout.readline():
                topic, _, payload = line.decode('utf-8', 'replace').rstrip('\n').partition(' ')
                name = topic.rsplit('/', 1)[-1]
                message = '{"topic":%s,"body":%s}' % (json.dumps(name), payload)
                if topic.startswith('homeio/state/'):
                    latest[name] = message
                broadcast(clients, message)
            await process.wait()
            log.info('mosquitto_sub exited (%s); restarting', process.returncode)
        except Exception as e:
            log.info('mosquitto_sub failed: %s', e)
        await asyncio.sleep(2)


async def handler(client):
    cookie = client.request.headers.get('Cookie', '')
    if not cookie or not await asyncio.to_thread(logged_in, cookie):
        await client.close(4401, 'Not logged in')
        return
    for message in list(latest.values()):
        await client.send(message)
    clients.add(client)
    try:
        while True:
            try:
                # Pages don't send anything; this just notices the connection closing
                await asyncio.wait_for(client.recv(), RECHECK_SECONDS)
            except asyncio.TimeoutError:
                if not await asyncio.to_thread(logged_in, cookie):
                    await client.close(4401, 'Session ended')
                    return
    except websockets.ConnectionClosed:
        pass
    finally:
        clients.discard(client)


async def main():
    asyncio.create_task(mqtt_reader())
    async with websockets.serve(handler, *LISTEN, ping_interval=20, ping_timeout=20, max_size=2 ** 16):
        log.info('listening on %s:%s', *LISTEN)
        await asyncio.Future()


if __name__ == '__main__':
    asyncio.run(main())
