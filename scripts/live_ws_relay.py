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
# A viewer whose connection can't keep up (a phone on weak Wi-Fi or mobile data, or a full-quality stream bigger than
# its link) used to fall further and further behind: sending waits while the viewer's link is full, so the camera's
# video queued up before the relay and the picture ran seconds late, drifting further. The relay now keeps a running
# estimate of how far behind it is: time spent waiting to send adds to it, time spent waiting for the camera's next
# piece (nothing queued: caught up) takes it away. Past BEHIND_SECONDS the stream is closed so the page reconnects at
# once and starts again from the newest frame (js/live-video.js reconnects a dropped stream in 1 s).
BEHIND_SECONDS = 2.0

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


def register(camera, quality, cookie, client_ip, user_agent):
    """(go2rtc stream name, view-log token) for this camera, if the cookie belongs to a logged-in HomeIO user (else
    None). The viewer's address and browser go along for Camera Settings > Activity (shared/camera_view_log.php)."""
    query = urllib.parse.urlencode({'id': camera, 'quality': quality, 'register': 1})
    request = urllib.request.Request(f'{REGISTER}?{query}', headers={
        'Cookie': cookie, 'Host': 'localhost', 'X-HomeIO-Client-IP': client_ip, 'X-HomeIO-Client-UA': user_agent})
    try:
        with urllib.request.urlopen(request, timeout=10) as response:
            data = json.loads(response.read())
    except urllib.error.HTTPError as e:
        log.info('%s %s: register refused (HTTP %s)', camera, quality, e.code)
        return None
    except Exception as e:
        log.info('%s %s: register failed: %s', camera, quality, e)
        return None
    return (data.get('stream'), data.get('view_token')) if data.get('success') and data.get('stream') else None


def view_ended(token=None):
    """Tells camera-live.php a view ended (token), or that the relay just started (None): Camera Settings > Activity."""
    query = urllib.parse.urlencode({'end': token} if token else {'relay_started': 1})
    try:
        urllib.request.urlopen(urllib.request.Request(f'{REGISTER}?{query}', headers={'Host': 'localhost'}), timeout=10).read()
    except Exception as e:
        log.info('view log update failed: %s', e)


async def relay(client):
    request = client.request
    params = urllib.parse.parse_qs(urllib.parse.urlparse(request.path).query)
    camera = (params.get('id') or [''])[0]
    quality = 'main' if (params.get('quality') or [''])[0] == 'main' else 'sub'
    cookie = request.headers.get('Cookie', '')
    if not camera or not cookie:
        await client.close(4401, 'Not logged in')
        return
    client_ip = request.headers.get('X-Forwarded-For', '').split(',')[0].strip()
    registered = await asyncio.to_thread(register, camera, quality, cookie, client_ip,
                                         request.headers.get('User-Agent', '')[:255])
    if not registered:
        await client.close(4401, 'Not logged in, or no such camera')
        return
    stream, view_token = registered
    try:
        async with websockets.connect(GO2RTC_WS.format(urllib.parse.quote(stream)), max_size=None,
                                      ping_interval=None) as upstream:
            behind = asyncio.Event()

            async def down():
                loop = asyncio.get_running_loop()
                backlog = 0.0
                started = loop.time()
                while True:
                    t0 = loop.time()
                    message = await upstream.recv()
                    t1 = loop.time()
                    await client.send(message)
                    t2 = loop.time()
                    backlog = max(0.0, backlog + (t2 - t1) - (t1 - t0))
                    # (the first seconds burst in from the stream's starting keyframe: not a sign of falling behind)
                    if backlog > BEHIND_SECONDS and t2 - started > 5:
                        behind.set()  # the viewer is falling behind: start it again at the live edge
                        return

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
            elif behind.is_set():
                peer = request.headers.get('X-Forwarded-For', '?').split(',')[0]
                log.info('%s %s: viewer %s fell over %.0f s behind, restarted at the live edge',
                         camera, quality, peer, BEHIND_SECONDS)
                await client.close(1011, 'Behind: reconnect')
    except Exception as e:
        log.info('%s %s ended: %s', camera, quality, e)
    finally:
        if view_token:
            await asyncio.to_thread(view_ended, view_token)


async def main():
    await asyncio.to_thread(view_ended)  # nothing from before a restart is still being watched
    async with websockets.serve(relay, *LISTEN, max_size=None, ping_interval=20, ping_timeout=20,
                                compression=None):
        log.info('listening on %s:%s', *LISTEN)
        await asyncio.Future()


if __name__ == '__main__':
    asyncio.run(main())
