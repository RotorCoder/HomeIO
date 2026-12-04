#!/usr/bin/env python3
"""camera_snapshot_capture.py - Saves a snapshot from cameras that can't upload footage themselves.

For every camera in config.php with 'capture' => N, a snapshot is saved every N seconds to
<camera_recordings_path>/snapshots/<camera id>/<YYYY-MM-DD>/<HH>/<HHMMSS>.jpg (the recordings drive), where the
Cameras page's Snapshots viewer (camera-snapshots.php) shows them. 'capture' => 'continuous' takes the next snapshot
as soon as the last one arrives (as fast as the camera answers), named <HHMMSS>_<milliseconds>.jpg, where the
Cameras page's Snapshots viewer (camera-snapshots.php) shows them. Port-9000 Reolink cameras are read through
homeio-reolink (127.0.0.1:1985), others through go2rtc (127.0.0.1:1984). The nightly camera-footage-cleanup keeps
30 days (and frees space oldest-first above 90% full), as for the FTP footage.

Runs as camera-snapshot-capture.service (www-data). The camera list is re-read from config.php every few minutes,
so cameras can be added, removed or retimed there without a restart. Python standard library only.
"""
import json
import os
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


def fetch(camera, fresh=False):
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


def save(root, camera_id, when, jpeg, millis=False):
    folder = os.path.join(root, 'snapshots', camera_id, when.strftime('%Y-%m-%d'), when.strftime('%H'))
    os.makedirs(folder, exist_ok=True)
    name = when.strftime('%H%M%S') + (f'_{when.microsecond // 1000:03d}' if millis else '')
    path = os.path.join(folder, name + '.jpg')
    temp = path + '.part'
    with open(temp, 'wb') as f:
        f.write(jpeg)
    os.replace(temp, path)  # a viewer never sees half a picture


class Capture(threading.Thread):
    """One camera: a snapshot every 'capture' seconds, on the second boundary, until told to stop."""

    def __init__(self, root, camera):
        super().__init__(daemon=True)
        self.root, self.camera = root, camera
        self.stopping = threading.Event()
        self.failing = False

    def run(self):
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
                jpeg = fetch(self.camera, fresh=continuous)
                if jpeg != previous:
                    save(self.root, self.camera['id'], when, jpeg, millis=continuous)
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
