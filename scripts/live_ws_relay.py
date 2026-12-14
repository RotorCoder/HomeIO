#!/usr/bin/env python3
"""live_ws_relay.py - Low-latency live camera video for HomeIO (homeio-live-ws.service, 127.0.0.1:1988).

The browser opens wss://<site>/homeio/live-ws?id=<camera>&quality=<sub|main>; Apache passes the WebSocket here. The
viewer's login is checked by asking camera-live.php?register=1 with the viewer's own cookie (over the loopback
address), which also makes sure go2rtc has the camera's stream and gives its name. Then this relays go2rtc's
WebSocket stream (/api/ws, MSE: fragmented MP4 sent as it's made) both ways until either side closes. Nothing is
buffered here, so the picture arrives as fast as the camera sends it (js/cameras.js plays it with MediaSource and
keeps playback at the live edge).
"""
import asyncio
import json
import logging
import time
import urllib.error
import urllib.parse
import urllib.request

import websockets

LISTEN = ('127.0.0.1', 1988)
REGISTER = 'http://127.0.0.1/homeio/camera-live.php'
GO2RTC_WS = 'ws://127.0.0.1:1984/api/ws?src={}'
# Camera Settings > Privacy (shared/camera_privacy.php keeps this copy): a camera that goes private mid-stream is
# cut off within PRIVACY_CHECK_SECONDS, for every viewer (new streams are refused by camera-live.php)
PRIVACY_FILE = '/tmp/homeio-camera-privacy.json'
PRIVACY_CHECK_SECONDS = 0.5

logging.basicConfig(level=logging.INFO, format='%(asctime)s %(message)s')
log = logging.getLogger('live-ws')


def private_now(camera):
    try:
        with open(PRIVACY_FILE) as f:
            entry = (json.load(f) or {}).get(camera)
    except (OSError, ValueError, AttributeError):
        return False
    return bool(entry) and (int(entry.get('until') or 0) == 0 or int(entry['until']) > time.time())


async def privacy_watch(camera):
    while not private_now(camera):
        await asyncio.sleep(PRIVACY_CHECK_SECONDS)


def register(camera, quality, cookie):
    """The go2rtc stream name for this camera, if the cookie belongs to a logged-in HomeIO user (else None)."""
    query = urllib.parse.urlencode({'id': camera, 'quality': quality, 'register': 1})
    request = urllib.request.Request(f'{REGISTER}?{query}', headers={'Cookie': cookie, 'Host': 'localhost'})
    try:
        with urllib.request.urlopen(request, timeout=10) as response:
            data = json.loads(response.read())
    except urllib.error.HTTPError as e:
        log.info('%s %s: register refused (HTTP %s)', camera, quality, e.code)
        return None
    except Exception as e:
        log.info('%s %s: register failed: %s', camera, quality, e)
        return None
    return data.get('stream') if data.get('success') else None


async def relay(client):
    request = client.request
    params = urllib.parse.parse_qs(urllib.parse.urlparse(request.path).query)
    camera = (params.get('id') or [''])[0]
    quality = 'main' if (params.get('quality') or [''])[0] == 'main' else 'sub'
    cookie = request.headers.get('Cookie', '')
    if not camera or not cookie:
        await client.close(4401, 'Not logged in')
        return
    stream = await asyncio.to_thread(register, camera, quality, cookie)
    if not stream:
        await client.close(4401, 'Not logged in, or no such camera')
        return
    try:
        async with websockets.connect(GO2RTC_WS.format(urllib.parse.quote(stream)), max_size=None,
                                      ping_interval=None) as upstream:
            async def down():
                async for message in upstream:
                    await client.send(message)

            async def up():
                async for message in client:
                    await upstream.send(message)

            watch = asyncio.create_task(privacy_watch(camera))
            tasks = [asyncio.create_task(down()), asyncio.create_task(up()), watch]
            await asyncio.wait(tasks, return_when=asyncio.FIRST_COMPLETED)
            for task in tasks:
                task.cancel()
            if watch.done():
                log.info('%s %s: privacy on, stream closed', camera, quality)
                await client.close(4423, 'Privacy is on for this camera')
    except Exception as e:
        log.info('%s %s ended: %s', camera, quality, e)


async def main():
    async with websockets.serve(relay, *LISTEN, max_size=None, ping_interval=20, ping_timeout=20,
                                compression=None):
        log.info('listening on %s:%s', *LISTEN)
        await asyncio.Future()


if __name__ == '__main__':
    asyncio.run(main())
