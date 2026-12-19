#!/usr/bin/env python3
"""camera_snapshot_capture.py - Saves a snapshot from cameras that can't upload footage themselves.

For every camera in config.php with 'capture' => N, a snapshot is saved every N seconds to
<camera_recordings_path>/snapshots/<camera id>/<YYYY-MM-DD>/<HH>/<HHMMSS>.jpg (the recordings drive), where the
Cameras page's Snapshots viewer (camera-snapshots.php) shows them. 'capture' => 'continuous' takes the next snapshot
as soon as the last one arrives (as fast as the camera answers), named <HHMMSS>_<milliseconds>.jpg. Port-9000 Reolink cameras are read through
homeio-reolink (127.0.0.1:1985); other Reolinks with a login through their own HTTPS API (Snap, at 'capture_size':
'card' 640x480 or 'small' 1280x720 requested, which a wide camera returns in its own shape; default card); anything
else through go2rtc (127.0.0.1:1984). A camera with 'capture_rtsp' (an RTSP address, e.g. its Neolink bridge stream)
is read by one ffmpeg kept running, which saves full-size frames at top JPEG quality ('capture_width' scales them
down; 'continuous' means 2 a second): far sharper than a port-9000 camera's own 640x360 snapshot. Each frame is also
copied to snapshots/<id>/latest.jpg (overwritten, so no storage), which the cards show while live video starts
(camera-snapshots.php?latest=1). One ffmpeg output only: a second output (a separate full-size latest.jpg) could
stall the whole pipeline, and with it the camera's bridged stream. The stream is decoded on the Intel GPU (VA-API,
/dev/dri/renderD128, the service runs with the render group): about half the CPU of decoding it in software (27% of
a core against 49% for the Nursery's 2560x1440 stream). Every decoded frame is copied back to memory, which is what
most of that is: keeping frames on the GPU and copying back only the picked ones would cost 9%, but with Debian's
ffmpeg 7.1 the whole pipeline fails about once a minute ("Failed to sync surface", the same moment for every
viewer of a stream), where this way a bad frame is just skipped. If the GPU can't be used, ffmpeg runs in software. Point 'capture_rtsp' at go2rtc's local restream
(rtsp://127.0.0.1:8555/<name>, set up in /etc/go2rtc/go2rtc.yaml), not at Neolink itself: Neolink pauses a camera
for every client when one joins or leaves, so go2rtc is its only client. Frames from the stream are named with
milliseconds (they can arrive two in one clock second), and a stream silent for 15s is reopened. The nightly camera-footage-cleanup keeps
30 days (and frees space oldest-first above 90% full), as for the FTP footage.

Each saved picture is announced on MQTT (homeio/live/camera, {"id": <camera id>}, the local broker), so open pages
fetch it as soon as it exists instead of asking every half second (scripts/events_ws.py, js/cameras.js).

Runs as camera-snapshot-capture.service (www-data). The camera list is re-read from config.php every few minutes,
so cameras can be added, removed or retimed there without a restart. Python standard library only.
"""
import json
import os
import secrets
import socket
import ssl
import urllib.parse
import subprocess
import sys
import threading
import time
import urllib.request
from datetime import datetime

CONFIG_PHP = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'config', 'config.php')
RELOAD_SECONDS = 300
REOLINK_URL = 'http://127.0.0.1:1985/snapshot'
GO2RTC_URL = 'http://127.0.0.1:1984/api/frame.jpeg?src={}'
VAAPI_DEVICE = '/dev/dri/renderD128'


def log(message):
    print(time.strftime('%Y-%m-%d %H:%M:%S'), message, flush=True)


def read_config():
    """The capture cameras (id, type, login, seconds) and the recordings path, from config.php."""
    php = ('$r = include $argv[1]; $c = is_array($r) ? $r : $config; '
           'echo json_encode(["root" => $c["camera_recordings_path"] ?? "/srv/cameras", '
           '"cameras" => array_values(array_filter($c["cameras"] ?? [], fn($cam) => !empty($cam["capture"])))]);')
    out = subprocess.run(['php', '-r', php, CONFIG_PHP], capture_output=True, text=True, timeout=20, check=True)
    data = json.loads(out.stdout)
    return data['root'].rstrip('/'), {cam['id']: cam for cam in data['cameras']}


SNAP_SIZES = {'card': (640, 480), 'small': (1280, 720), 'full': None}


class ReolinkHttp:
    """A Reolink camera's HTTPS API: one login (a token, kept for its lease) reused for every Snap. A refused token
    means a new login, at most once a minute; a refused login waits an hour (the camera locks after 10 failures)."""

    def __init__(self, camera):
        self.camera = camera
        self.token, self.expires, self.last_login, self.blocked_until = None, 0, 0, 0
        self.context = ssl._create_unverified_context()  # cameras use a self-signed certificate; LAN only

    def request(self, query, body=None):
        url = f"https://{self.camera['host']}/cgi-bin/api.cgi?" + urllib.parse.urlencode(query)
        data = json.dumps(body).encode() if body is not None else None
        request = urllib.request.Request(url, data=data, headers={'Content-Type': 'application/json'})
        with urllib.request.urlopen(request, timeout=10, context=self.context) as response:
            return response.read()

    def login(self):
        now = time.time()
        if now < self.blocked_until:
            raise RuntimeError('the camera refused the login; trying again later (check config.php)')
        if now - self.last_login < 60:
            raise RuntimeError('waiting a minute before logging in again')
        self.last_login = now
        reply = json.loads(self.request({'cmd': 'Login'}, [{'cmd': 'Login', 'param': {'User': {
            'Version': '0', 'userName': self.camera.get('user', ''), 'password': self.camera.get('password', '')}}}]))[0]
        token = (reply.get('value') or {}).get('Token') or {}
        if reply.get('code') != 0 or not token.get('name'):
            self.blocked_until = now + 3600
            raise RuntimeError('camera login failed; check the login in config.php')
        self.token = token['name']
        self.expires = now + max(60, int(token.get('leaseTime', 3600)) - 120)

    def snap(self):
        if not self.token or time.time() > self.expires:
            self.login()
        query = {'cmd': 'Snap', 'channel': int(self.camera.get('channel', 0)), 'rs': secrets.token_hex(6), 'token': self.token}
        size = SNAP_SIZES.get(self.camera.get('capture_size', 'card'), SNAP_SIZES['card'])
        if size:
            query['width'], query['height'] = size
        data = self.request(query)
        if not data.startswith(b'\xff\xd8'):
            self.token = None  # it refused the token (dropped early, restarted): log in again next time
            raise ValueError('the camera refused the snapshot')
        return data


def fetch(camera, fresh=False, http=None):
    if http is not None:
        return http.snap()
    if camera.get('type') == 'port9000':
        body = json.dumps({'host': camera['host'], 'user': camera.get('user', ''), 'fresh': fresh,
                           'password': camera.get('password', ''), 'channel': camera.get('channel', 0)}).encode()
        request = urllib.request.Request(REOLINK_URL, data=body, headers={'Content-Type': 'application/json'})
    else:
        request = urllib.request.Request(GO2RTC_URL.format(camera['id']))
    with urllib.request.urlopen(request, timeout=10) as response:
        data = response.read()
    if not data.startswith(b'\xff\xd8'):
        raise ValueError('not a JPEG')
    return data


MQTT_LOGIN_FILE = '/etc/homeio/mqtt.json'  # HomeIO's broker login (zero trust, 2026-12-19; shared/mqtt.php)


def mqtt_login():
    """(username, password) bytes from MQTT_LOGIN_FILE, or None if it can't be read"""
    try:
        with open(MQTT_LOGIN_FILE) as f:
            data = json.load(f)
        return data['username'].encode(), data['password'].encode()
    except (OSError, ValueError, KeyError) as e:
        log(f"MQTT login file unreadable ({e}); connecting without a login")
        return None


class MqttPublisher:
    """Fire-and-forget MQTT 3.1.1 publishing (QoS 0) to the local broker, over one kept connection shared by the
    camera threads. A failure drops the message and tries again 10s later: the pages fall back to checking.
    Signs in as HomeIO (mqtt_login): the broker takes no anonymous clients."""

    def __init__(self):
        self.lock = threading.Lock()
        self.sock, self.sent_at, self.failed_at = None, 0.0, 0.0

    @staticmethod
    def length(n):
        out = b''
        while True:
            byte, n = n % 128, n // 128
            out += bytes([byte | (0x80 if n else 0)])
            if not n:
                return out

    def publish(self, topic, payload):
        with self.lock:
            try:
                # Past the 60s keep-alive the broker has dropped an idle connection: start a new one
                if self.sock and time.time() - self.sent_at > 50:
                    self.sock.close()
                    self.sock = None
                if not self.sock:
                    if time.time() - self.failed_at < 10:
                        return
                    sock = socket.create_connection(('127.0.0.1', 1883), timeout=1)
                    client_id = b'homeio-camera-capture-%d' % os.getpid()
                    login = mqtt_login()
                    flags = 0x02 | (0xC0 if login else 0)  # clean session; username + password
                    body = b'\x00\x04MQTT\x04' + bytes([flags]) + b'\x00\x3c' + len(client_id).to_bytes(2, 'big') + client_id
                    if login:
                        body += b''.join(len(part).to_bytes(2, 'big') + part for part in login)
                    sock.sendall(bytes([0x10]) + self.length(len(body)) + body)
                    connack = sock.recv(4)
                    if connack[:1] != b'\x20' or connack[3:4] != b'\x00':
                        raise OSError('broker refused the connection')
                    self.sock = sock
                body = len(topic.encode()).to_bytes(2, 'big') + topic.encode() + payload.encode()
                self.sock.sendall(bytes([0x30]) + self.length(len(body)) + body)
                self.sent_at = time.time()
            except OSError:
                if self.sock:
                    self.sock.close()
                self.sock, self.failed_at = None, time.time()


mqtt = MqttPublisher()


def save(root, camera_id, when, jpeg, millis=False, history=True):
    """The picture as snapshots/<id>/latest.jpg (for the cards), and unless history is off (the camera's
    'capture_history' => false: Frigate records its footage) in the dated history too."""
    base = os.path.join(root, 'snapshots', camera_id)
    os.makedirs(base, exist_ok=True)
    targets = [os.path.join(base, 'latest.jpg')]
    if history:
        folder = os.path.join(base, when.strftime('%Y-%m-%d'), when.strftime('%H'))
        os.makedirs(folder, exist_ok=True)
        name = when.strftime('%H%M%S') + (f'_{when.microsecond // 1000:03d}' if millis else '')
        targets.append(os.path.join(folder, name + '.jpg'))
    for path in targets:
        temp = path + '.part'
        with open(temp, 'wb') as f:
            f.write(jpeg)
        os.replace(temp, path)  # a viewer never sees half a picture
    mqtt.publish('homeio/live/camera', json.dumps({'id': camera_id}))


def jpeg_frames(stream):
    """Split ffmpeg's MJPEG output into JPEG pictures (each starts FFD8 and ends FFD9)."""
    buffer = b''
    while True:
        chunk = stream.read(65536)
        if not chunk:
            return
        buffer += chunk
        while True:
            start = buffer.find(b'\xff\xd8')
            end = buffer.find(b'\xff\xd9', start + 2) if start >= 0 else -1
            if start < 0 or end < 0:
                if start > 0:
                    buffer = buffer[start:]
                break
            yield buffer[start:end + 2]
            buffer = buffer[end + 2:]


class Capture(threading.Thread):
    """One camera: a snapshot every 'capture' seconds, on the second boundary, until told to stop."""

    def __init__(self, root, camera):
        super().__init__(daemon=True)
        self.root, self.camera = root, camera
        self.stopping = threading.Event()
        self.failing = False
        # A Reolink with its own HTTPS API (not port-9000-only) is asked directly
        self.http = ReolinkHttp(camera) if camera.get('type') != 'port9000' and camera.get('user') else None

    def run(self):
        if self.camera.get('capture_rtsp'):
            return self.run_ffmpeg()
        setting = str(self.camera['capture']).strip().lower()
        continuous = setting in ('continuous', 'max', 'fastest')
        every = 0 if continuous else max(1, int(setting))
        log(f"{self.camera['id']}: " + ('snapshots as fast as it answers' if continuous else f'a snapshot every {every}s'))
        previous = None
        while not self.stopping.is_set():
            started = time.time()
            when = datetime.fromtimestamp(started)
            try:
                # Continuous asks for a new picture each time (not one shared with viewers this second), and a
                # picture identical to the last one isn't saved again
                jpeg = fetch(self.camera, fresh=continuous, http=self.http)
                if jpeg != previous:
                    save(self.root, self.camera['id'], when, jpeg, millis=continuous,
                         history=self.camera.get('capture_history', True) is not False)
                    previous = jpeg
                if self.failing:
                    log(f"{self.camera['id']}: snapshots working again")
                    self.failing = False
            except Exception as e:  # log a problem once, and when it clears
                if not self.failing:
                    log(f"{self.camera['id']}: snapshot failed: {e}")
                    self.failing = True
            if continuous:
                self.stopping.wait(1 if self.failing else 0.02)  # straight on (a moment's pause while it's failing)
                continue
            # next tick on a multiple of the interval, so files land on round seconds
            delay = every - (time.time() % every)
            self.stopping.wait(delay if delay > 0.2 else delay + every)


    def run_ffmpeg(self):
        """Frames from the camera's RTSP stream: one ffmpeg, restarted if it stops."""
        setting = str(self.camera['capture']).strip().lower()
        fps = 2 if setting in ('continuous', 'max', 'fastest') else 1 / max(1, int(setting))
        width = int(self.camera.get('capture_width', 0))  # 0: full size
        log(f"{self.camera['id']}: {fps:g} a second from its RTSP stream, " + (f'{width}px wide' if width else 'full size'))
        latest = os.path.join(self.root, 'snapshots', self.camera['id'], 'latest.jpg')
        os.makedirs(os.path.dirname(latest), exist_ok=True)
        gpu = os.access(VAAPI_DEVICE, os.R_OK | os.W_OK)
        log(f"{self.camera['id']}: decoding on the " + ('GPU' if gpu else 'CPU (no access to ' + VAAPI_DEVICE + ')'))
        while not self.stopping.is_set():
            # The first frame of each 1/fps-second slot of the stream, picked out (never made up): the fps filter fills a
            # jump in the stream's timestamps (the bridge restarting) with copies of one frame, thousands in a few minutes.
            # A jump backwards picks the next frame too, rather than waiting for the clock to catch up.
            gap = 1 / fps
            pick = (f"select='isnan(prev_selected_t)+gt(floor(t/{gap:g})\\,floor(prev_selected_t/{gap:g}))"
                    f"+lt(t\\,prev_selected_t)'")
            # Decoded on the GPU, each frame copied back (see above), then picked and encoded as before
            hw = ['-hwaccel', 'vaapi', '-hwaccel_device', VAAPI_DEVICE] if gpu else []
            command = ['ffmpeg', '-nostdin', '-v', 'error', *hw, '-rtsp_transport', 'tcp', '-i', self.camera['capture_rtsp'], '-an',
                       '-vf', pick + (f',scale={width}:-2' if width else ''),
                       '-fps_mode', 'vfr', '-q:v', '2', '-f', 'image2pipe', '-vcodec', 'mjpeg', '-']
            started = time.time()
            process = subprocess.Popen(command, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            # ffmpeg's messages (decode errors from a lossy Wi-Fi stream, say) are read as they come: left in a full
            # pipe, they block ffmpeg, which stops reading the stream, which stalls the camera's bridge
            last_error = []
            def drain(pipe=process.stderr):
                for line in iter(pipe.readline, b''):
                    last_error[:] = [line.decode(errors='replace').strip()]
            threading.Thread(target=drain, daemon=True).start()
            # a stream that goes quiet without closing (the bridge pausing it) is dropped after 15s and reopened
            last_frame = [time.time()]
            def watchdog(proc=process):
                while proc.poll() is None:
                    if time.time() - last_frame[0] > 15:
                        last_error[:] = ['no picture for 15s']
                        proc.kill()
                        return
                    time.sleep(1)
            threading.Thread(target=watchdog, daemon=True).start()
            previous, saved_at = None, 0.0
            try:
                for jpeg in jpeg_frames(process.stdout):
                    if self.stopping.is_set():
                        break
                    last_frame[0] = time.time()
                    # never the same picture twice, nor a burst far faster than the interval (by the clock; frames can
                    # arrive a little bunched, so only a flood is dropped)
                    if jpeg == previous or time.time() - saved_at < gap / 4:
                        continue
                    previous, saved_at = jpeg, time.time()
                    # milliseconds in the name: frames can arrive bunched, two in one clock second
                    save(self.root, self.camera['id'], datetime.now(), jpeg, millis=True,
                         history=self.camera.get('capture_history', True) is not False)
                    if self.failing:
                        log(f"{self.camera['id']}: snapshots working again")
                        self.failing = False
            except Exception as e:
                log(f"{self.camera['id']}: {e}")
            finally:
                process.kill()
                process.wait()
                error = last_error[:]
            # The GPU refused (no frames, an error at once): software from now on
            if gpu and not previous and time.time() - started < 15 and error and any(
                    word in error[-1] for word in ('VA', 'vaapi', 'hwaccel', 'Device creation')):
                log(f"{self.camera['id']}: GPU decoding failed ({error[-1]}); decoding on the CPU")
                gpu = False
                continue
            if not self.stopping.is_set():
                if not self.failing:
                    log(f"{self.camera['id']}: its stream stopped ({error[-1] if error else 'no error'}); reconnecting")
                    self.failing = True
                self.stopping.wait(5)

def main():
    threads = {}
    signature = None
    while True:
        try:
            root, cameras = read_config()
            if not os.path.ismount(root) and not os.path.isdir(root):
                raise RuntimeError(f'{root} is not available')
            wanted = json.dumps(cameras, sort_keys=True)
            if wanted != signature:
                for thread in threads.values():
                    thread.stopping.set()
                threads = {cid: Capture(root, cam) for cid, cam in cameras.items()}
                for thread in threads.values():
                    thread.start()
                signature = wanted
                log(f"capturing: {', '.join(cameras) or 'no cameras'}")
        except Exception as e:
            log(f'config: {e}')
        time.sleep(RELOAD_SECONDS)


if __name__ == '__main__':
    try:
        main()
    except KeyboardInterrupt:
        sys.exit(0)
