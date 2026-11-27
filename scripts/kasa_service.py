"""Kasa (TP-Link) smart plugs on the local network, for HomeIO (api/kasa.php).

Runs as homeio-kasa.service from /opt/homeio-kasa (this file is copied there), on 127.0.0.1:1986.
Finds the plugs by broadcast and at the addresses HomeIO lists (config.php kasa.hosts: plugs on another subnet,
e.g. behind NAT, which a broadcast can't reach), reads each one every POLL_SECONDS (on/off, watts, volts, today's energy) and keeps
the latest readings in memory. The Kasa login is never stored: HomeIO sends the one in config.php with each
request, and newer firmware (KLAP) needs it to talk to the plugs.

POST /state {username, password, hosts?}     -> {"devices": [...], "discovered_at": unix time or null}
POST /set   {username, password, id, on}     -> {"device": {...}}  (switch a plug on or off)

Plugs on firmware using TP-Link's TPAP encryption (e.g. EP25 hardware 2.6, firmware 1.4.x) need a python-kasa with
TPAP support: /opt/homeio-kasa runs python-kasa from PR #1592 (commit 8aa8392) until a release has it.
"""
import asyncio
import ipaddress
import time

from aiohttp import web
from kasa import Credentials, Discover, Module
from kasa.exceptions import AuthenticationError, KasaException

POLL_SECONDS = 5
DISCOVER_SECONDS = 300      # look for new plugs (or changed addresses) this often
DISCOVER_TIMEOUT = 5
UPDATE_TIMEOUT = 8
STALE_SECONDS = 60          # a plug that hasn't answered for this long counts as offline

credentials = None
hosts = []                  # addresses to ask directly, besides the broadcast
plugs = {}                  # device id -> Plug
discovered_at = None
discover_lock = asyncio.Lock()


class Plug:
    def __init__(self, device):
        self.device = device
        self.lock = asyncio.Lock()
        self.reading = None     # last good reading (dict)
        self.read_at = 0.0
        self.error = None

    def state(self):
        online = self.reading is not None and time.time() - self.read_at < STALE_SECONDS
        return {**(self.reading or self.identity()), "online": online, "error": None if online else self.error}

    def identity(self):
        d = self.device
        return {"id": d.device_id, "alias": d.alias, "model": d.model, "host": d.host, "mac": d.mac,
                "on": None, "power": None, "voltage": None, "energy_today": None, "measures_power": False}

    async def update(self):
        async with self.lock:
            try:
                async with asyncio.timeout(UPDATE_TIMEOUT):
                    await self.device.update()
            except AuthenticationError:
                self.error = "Kasa login rejected; check config.php"
                return
            except (KasaException, TimeoutError, OSError) as error:
                self.error = type(error).__name__
                return
            d = self.device
            energy = d.modules.get(Module.Energy)
            self.reading = {
                **self.identity(),
                "on": bool(d.is_on),
                "measures_power": energy is not None,
                "power": _number(energy.current_consumption) if energy else None,
                "voltage": _number(energy.voltage) if energy else None,
                "energy_today": _number(energy.consumption_today, 4) if energy else None,
            }
            self.read_at = time.time()
            self.error = None


def _number(value, digits=2):
    try:
        return None if value is None else round(float(value), digits)
    except (TypeError, ValueError):
        return None


async def discover():
    global discovered_at
    if credentials is None:
        return
    async with discover_lock:
        try:
            found = list((await Discover.discover(credentials=credentials, discovery_timeout=DISCOVER_TIMEOUT,
                                                  timeout=UPDATE_TIMEOUT)).values())
        except (KasaException, OSError) as error:
            print(f"Discovery failed: {type(error).__name__}", flush=True)
            found = []
        # The listed addresses the broadcast didn't answer from
        answered = {device.host for device in found}
        for host in hosts:
            if host in answered:
                continue
            try:
                async with asyncio.timeout(UPDATE_TIMEOUT + DISCOVER_TIMEOUT):
                    found.append(await Discover.discover_single(host, credentials=credentials,
                                                                discovery_timeout=DISCOVER_TIMEOUT, timeout=UPDATE_TIMEOUT))
            except (KasaException, TimeoutError, OSError) as error:
                print(f"{host}: {type(error).__name__}", flush=True)
        for device in found:
            try:
                async with asyncio.timeout(UPDATE_TIMEOUT):
                    await device.update()   # fills in device_id, alias and modules
            except AuthenticationError:
                print(f"{device.host}: Kasa login rejected", flush=True)
                continue
            except (KasaException, TimeoutError, OSError) as error:
                print(f"{device.host}: {type(error).__name__}", flush=True)
                continue
            plug = plugs.get(device.device_id)
            if plug is None or plug.device.host != device.host:
                if plug is not None:
                    await _disconnect(plug.device)
                plugs[device.device_id] = Plug(device)
                print(f"Found {device.alias} ({device.model}) at {device.host}", flush=True)
            else:
                await _disconnect(device)   # already polling this one over its own connection
        discovered_at = time.time()


async def _disconnect(device):
    try:
        await device.disconnect()
    except Exception:
        pass


async def poll_loop():
    while True:
        if credentials is not None and (discovered_at is None or time.time() - discovered_at > DISCOVER_SECONDS):
            await discover()
        if plugs:
            await asyncio.gather(*(plug.update() for plug in list(plugs.values())))
        await asyncio.sleep(POLL_SECONDS)


def _take_credentials(data):
    """Use the login (and plug addresses) HomeIO sent; a change means looking for the plugs again."""
    global credentials, discovered_at, hosts
    username, password = str(data.get("username") or ""), str(data.get("password") or "")
    if not username or not password:
        raise ValueError
    listed = sorted({str(ipaddress.IPv4Address(h)) for h in (data.get("hosts") or [])
                     if ipaddress.IPv4Address(h).is_private})  # local addresses only
    if listed != hosts:
        hosts = listed
        discovered_at = None
    if credentials is None or (credentials.username, credentials.password) != (username, password):
        credentials = Credentials(username, password)
        discovered_at = None


async def state(request):
    try:
        _take_credentials(await request.json())
    except (ValueError, TypeError, AttributeError):
        return web.json_response({"error": "Bad request"}, status=400)
    if discovered_at is None:
        await discover()
    return web.json_response({"devices": [plug.state() for plug in plugs.values()], "discovered_at": discovered_at})


async def set_power(request):
    try:
        data = await request.json()
        _take_credentials(data)
        plug, on = plugs[str(data["id"])], bool(data["on"])
    except KeyError:
        return web.json_response({"error": "Unknown plug"}, status=404)
    except (ValueError, TypeError, AttributeError):
        return web.json_response({"error": "Bad request"}, status=400)
    try:
        async with plug.lock:
            async with asyncio.timeout(UPDATE_TIMEOUT):
                await (plug.device.turn_on() if on else plug.device.turn_off())
    except (KasaException, TimeoutError, OSError) as error:
        return web.json_response({"error": f"Plug didn't respond ({type(error).__name__})"}, status=502)
    await plug.update()
    return web.json_response({"device": plug.state()})


async def start_polling(app):
    app["poller"] = asyncio.create_task(poll_loop())


app = web.Application(client_max_size=4096)
app.router.add_post("/state", state)
app.router.add_post("/set", set_power)
app.on_startup.append(start_polling)

if __name__ == "__main__":
    web.run_app(app, host="127.0.0.1", port=1986, print=None)
