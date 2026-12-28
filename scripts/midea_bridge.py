#!/opt/homeio-midea/venv/bin/python
"""midea_bridge.py - Local control of Midea-made air conditioners (the Arctic King portable) for HomeIO
(homeio-midea-bridge.service, 127.0.0.1:47831).

Talks to each unit directly on the home network with msmart-ng (/opt/homeio-midea/venv): no cloud once paired. The
units' local keys are in /var/lib/homeio-midea/devices.json (www-data only), fetched once from Midea's SmartHome cloud.
scripts/midea_service.php asks over a loopback TCP connection, one JSON request per line:
  {"op": "state"}                                           -> {"ok": true, "devices": [state, ...]}
  {"op": "set", "id": ..., "power"?, "mode"?, "target_f"?, "fan"?}  -> {"ok": true, "device": state}
A state is {id, name, online, power, mode, target_f, current_f, fan, eco}; modes and fans use the LG card's names
(COOL, AIR_DRY, FAN, ENERGY_SAVING; LOW, MID, HIGH, AUTO) so both kinds of AC share one card.
"""
import asyncio
import json
import logging

from msmart.device import AirConditioner as AC

LISTEN = ('127.0.0.1', 47831)
OFFLINE_AFTER_SECONDS = 30  # the unit drops idle connections every couple of minutes: only this long without an answer is offline
DEVICES_FILE = '/var/lib/homeio-midea/devices.json'

logging.basicConfig(level=logging.INFO, format='%(asctime)s %(message)s')
# The library has a line for every try that fails: the unit hanging up on an idle connection (every couple of minutes, about 700
# a day; refresh() connects again at once), and every few seconds while it's unplugged. refresh() says once that a unit has
# stopped answering, and once that it's back, so only what isn't about the connection is taken from the library.
logging.getLogger('msmart').setLevel(logging.CRITICAL)
log = logging.getLogger('midea-bridge')

MODES = {AC.OperationalMode.COOL: 'COOL', AC.OperationalMode.DRY: 'AIR_DRY', AC.OperationalMode.SMART_DRY: 'AIR_DRY',
         AC.OperationalMode.FAN_ONLY: 'FAN', AC.OperationalMode.AUTO: 'AUTO', AC.OperationalMode.HEAT: 'HEAT'}
TO_MODE = {'COOL': AC.OperationalMode.COOL, 'ENERGY_SAVING': AC.OperationalMode.COOL, 'AIR_DRY': AC.OperationalMode.DRY,
           'FAN': AC.OperationalMode.FAN_ONLY}
TO_FAN = {'LOW': AC.FanSpeed.LOW, 'MID': AC.FanSpeed.MEDIUM, 'HIGH': AC.FanSpeed.HIGH, 'AUTO': AC.FanSpeed.AUTO}


def f_from_c(c):
    return None if c is None else round(c * 9 / 5 + 32)


def c_from_f(f):
    return round((f - 32) * 5 / 9 * 2) / 2  # the units take half degrees Celsius


def fan_name(speed):
    value = speed.value if hasattr(speed, 'value') else speed
    if value is None:
        return None
    if value > 100:
        return 'AUTO'  # 102
    return 'LOW' if value <= 40 else 'MID' if value <= 60 else 'HIGH'


class Unit:
    def __init__(self, entry):
        self.entry = entry
        self.ac = None
        self.lock = asyncio.Lock()
        self.last_good = None   # (time, state) of the last answer, shown through a brief reconnect
        self.away = False       # noted as not answering: said once, and once more when it's back
        self.why = ''


    async def connect(self):
        e = self.entry
        self.ac = AC(ip=e['ip'], port=e.get('port', 6444), device_id=int(e['id']))
        await self.ac.authenticate(e['token'], e['key'])
        await self.ac.get_capabilities()

    async def refresh(self):
        async with self.lock:
            for attempt in (1, 2):  # a dropped connection (or no answer): once more on a fresh one
                try:
                    if self.ac is None:
                        await self.connect()
                    await self.ac.refresh()
                    if self.ac.online:
                        break
                except Exception as ex:
                    self.why = str(ex) or type(ex).__name__
                self.ac = None
            state = self.state()
            loop = asyncio.get_running_loop()
            if state['online']:
                self.last_good = (loop.time(), state)
                if self.away:
                    log.info('%s: answering again', self.entry['name'])
                    self.away = False
            elif self.last_good and loop.time() - self.last_good[0] < OFFLINE_AFTER_SECONDS:
                return self.last_good[1]  # a moment without an answer is not offline yet
            elif not self.away:
                log.warning('%s: not answering (%s)', self.entry['name'], self.why or 'no answer')
                self.away = True
            return state

    def state(self):
        ac = self.ac
        base = {'id': str(self.entry['id']), 'name': self.entry.get('name', 'Air conditioner')}
        if ac is None or not ac.online:
            return {**base, 'online': False}
        mode = MODES.get(ac.operational_mode, 'COOL')
        if mode == 'COOL' and getattr(ac, 'eco', False):
            mode = 'ENERGY_SAVING'
        return {**base, 'online': True, 'power': 'on' if ac.power_state else 'off', 'mode': mode,
                'target_f': f_from_c(ac.target_temperature), 'current_f': f_from_c(ac.indoor_temperature),
                'fan': fan_name(ac.fan_speed), 'eco': bool(getattr(ac, 'eco', False))}

    async def set(self, req):
        async with self.lock:
            if self.ac is None:
                await self.connect()
            ac = self.ac
            await ac.refresh()  # start from what the unit has now
            if 'power' in req:
                ac.power_state = req['power'] == 'on'
            if req.get('mode') in TO_MODE:
                ac.power_state = True
                ac.operational_mode = TO_MODE[req['mode']]
                if getattr(ac, 'supports_eco', False):
                    ac.eco = req['mode'] == 'ENERGY_SAVING'
            if req.get('target_f') is not None:
                ac.target_temperature = max(ac.min_target_temperature, min(ac.max_target_temperature, c_from_f(int(req['target_f']))))
            if req.get('fan') in TO_FAN:
                ac.fan_speed = TO_FAN[req['fan']]
            ac.fahrenheit = True  # the unit's own display in °F
            await ac.apply()
            await asyncio.sleep(0.3)
            await ac.refresh()
            return self.state()


def load_units():
    with open(DEVICES_FILE) as f:
        return {str(e['id']): Unit(e) for e in json.load(f)['devices']}


UNITS = load_units()


async def handle(reader, writer):
    try:
        while line := await reader.readline():
            try:
                req = json.loads(line)
                if req.get('op') == 'state':
                    states = await asyncio.gather(*(u.refresh() for u in UNITS.values()))
                    reply = {'ok': True, 'devices': list(states)}
                elif req.get('op') == 'set' and str(req.get('id')) in UNITS:
                    reply = {'ok': True, 'device': await UNITS[str(req['id'])].set(req)}
                else:
                    reply = {'ok': False, 'error': 'Unknown request'}
            except Exception as ex:
                reply = {'ok': False, 'error': str(ex) or type(ex).__name__}
            writer.write((json.dumps(reply) + '\n').encode())
            await writer.drain()
    finally:
        writer.close()


async def main():
    server = await asyncio.start_server(handle, *LISTEN)
    log.info('listening on %s:%s for %d unit(s)', *LISTEN, len(UNITS))
    async with server:
        await server.serve_forever()


if __name__ == '__main__':
    asyncio.run(main())
