"""Snapshots from Reolink cameras that only offer port 9000 (e.g. the E1), for camera-snapshot.php.

Runs as homeio-reolink.service from /opt/homeio-reolink (this file is copied there), on 127.0.0.1:1985.
POST /snapshot with JSON {host, user, password, channel} returns a JPEG ("fresh": true skips the second-long shared
picture, for scripts/camera_snapshot_capture.py's continuous capture). Logins are never stored: HomeIO sends
the one in config.php each time, and only the open camera connection is kept here.
"""
import asyncio
import hashlib
import ipaddress
import time

from aiohttp import web
from reolink_aio.api import Host
from reolink_aio.exceptions import CredentialsInvalidError, LoginError, ReolinkError

REJECTED_SECONDS = 600   # a rejected login is not tried again for this long (cameras lock after 10 failures)
IDLE_SECONDS = 60        # log out of a camera nobody is looking at

cameras = {}    # key -> Camera
rejected = {}   # key -> time it was rejected


class Camera:
    def __init__(self, host, user, password):
        self.api = Host(host, user, password, bc_only=True)
        self.lock = asyncio.Lock()
        self.used = time.monotonic()
        self.last = None    # (time, channel, jpeg): shared by viewers asking at the same moment


async def snapshot(request):
    try:
        data = await request.json()
        host = str(ipaddress.IPv4Address(data["host"]))
        user, password, channel = str(data["user"]), str(data["password"]), int(data.get("channel", 0))
    except (ValueError, KeyError, TypeError, AttributeError):
        return web.json_response({"error": "Bad request"}, status=400)
    if not ipaddress.IPv4Address(host).is_private:
        return web.json_response({"error": "Not a local camera address"}, status=400)

    key = hashlib.sha256("\0".join((host, user, password)).encode()).hexdigest()
    camera = cameras.get(key) or cameras.setdefault(key, Camera(host, user, password))
    camera.used = time.monotonic()
    async with camera.lock:
        if time.monotonic() - rejected.get(key, -REJECTED_SECONDS) < REJECTED_SECONDS:
            return web.json_response({"error": "Camera login failed; check the login in config.php"}, status=502)
        fresh = bool(data.get("fresh"))
        if not fresh and camera.last and camera.last[1] == channel and time.monotonic() - camera.last[0] < 1:
            return web.Response(body=camera.last[2], content_type="image/jpeg")
        try:
            async with asyncio.timeout(9):
                await camera.api.baichuan.login()
                image = await camera.api.baichuan.snapshot(channel)
        except CredentialsInvalidError:
            rejected[key] = time.monotonic()
            return web.json_response({"error": "Camera login failed; check the login in config.php"}, status=502)
        except LoginError:  # the library refuses a second login within 15 seconds
            return web.json_response({"error": "Camera is reconnecting"}, status=503)
        except (ReolinkError, TimeoutError, OSError) as error:
            await close(camera)
            print(f"{host}: {type(error).__name__}", flush=True)
            return web.json_response({"error": "Camera did not answer"}, status=504)
        camera.last = (time.monotonic(), channel, image)
        camera.used = time.monotonic()
        return web.Response(body=image, content_type="image/jpeg")


async def close(camera):
    try:
        async with asyncio.timeout(5):
            await camera.api.baichuan.logout()
    except (ReolinkError, TimeoutError, OSError):
        pass


async def drop_idle(app):
    while True:
        await asyncio.sleep(15)
        for key, camera in list(cameras.items()):
            if time.monotonic() - camera.used > IDLE_SECONDS and not camera.lock.locked():
                cameras.pop(key, None)
                await close(camera)


async def on_start(app):
    app["idle"] = asyncio.create_task(drop_idle(app))


async def on_stop(app):
    app["idle"].cancel()
    for camera in cameras.values():
        await close(camera)


app = web.Application(client_max_size=4096)
app.router.add_post("/snapshot", snapshot)
app.on_startup.append(on_start)
app.on_cleanup.append(on_stop)
web.run_app(app, host="127.0.0.1", port=1985, access_log=None, print=None)
