# HomeIO

A self-hosted, phone-friendly smart home web app written in PHP. It puts lights, plugs, air conditioners,
thermostats, sensors, remotes, cameras and the house's power on one fast page that updates live, without ads or
cloud dashboards.

<p align="center">
    <img src="assets/images/readme/phone-favorites.png" width="260" alt="The Favorites tab on a phone">
    &nbsp;
    <img src="assets/images/readme/phone-bedroom.png" width="260" alt="A tab holding two rooms">
    &nbsp;
    <img src="assets/images/readme/phone-ups.png" width="260" alt="Server page with the UPS and its measured battery">
</p>

<p align="center">
    <img src="assets/images/readme/desktop-rooms.png" width="820" alt="Every room at once on a desktop">
</p>

<sub>Camera pictures are blurred in these screenshots.</sub>

## Features

### Rooms, devices and live updates
- **Rooms and groups**: rooms with icons and device cards in any order, a second room shown on another room's
  tab (with or without its icon on the tab button), groups that control several devices at once, preferred
  names, custom brightness steps and color temperatures named as colors.
- **Live**: changes arrive over a WebSocket (MQTT behind it) the moment they happen: device state, room layout,
  camera detections. On phones the room bar scrolls when there are many rooms, with Configuration pinned.
- **Automations**: When / If / Then rules. Triggers are times (or sunrise and sunset), motion, or a sensor
  reading crossing a value; conditions can be nested AND / OR groups; actions are a sequence of device actions
  and waits. Each automation has its own Activity tab. **Timers** for lights, plugs and groups.
- **Remotes**: Govee 1, 2 and 6 button Bluetooth remotes and Hue dimmer switches (on the Hue Bridge or Zigbee).
  Press and hold, several actions per button, and copying a remote's setup to another. Hue remote buttons run
  on the Hue Bridge itself when they can.

<p align="center"><img src="assets/images/readme/desktop-automations.png" width="820" alt="Automations"></p>

### Users and access
- Admins and regular users, logins with refresh tokens, login history and rate-limited attempts.
- **Two-factor sign-in** (optional per user, under Account): a code from any authenticator app, or one of ten
  one-time backup codes; codes can't be reused, secrets are stored encrypted, and an admin can switch it off for
  someone who loses their phone.
- **Passkeys** (Account): sign in with the phone's or computer's own lock (fingerprint, face, PIN) or a security
  key, no password or code; HomeIO stores only the public key.
- **Automatic blackout**: addresses that fail to sign in, probe for secrets (.env, .git, wp-login...) or flood the
  server with errors are blocked at the firewall for good (Network › Threats lists, unblocks and allowlists them);
  sign-in and sessions only from the US (plus the home network).
- **Per user**: which rooms they see, which cameras they may watch, which pages they get (Cameras, the House Map
  and each of its views), their own room order and hidden rooms, and °F or °C. The server enforces all of it,
  not just the menus.
- **View as**: an admin sees HomeIO exactly as another user does, with a bar to go back.

### Climate
- Govee Bluetooth thermometers, Hue motion sensors' temperature, air conditioners' own sensors and the Sensi
  thermostat, with history charts, comfort-zone colors, high/low, and a stale-sensor alert.
- Air conditioners: LG (ThinQ) and Midea / Arctic King units, with modes, fan and target temperature.
- Smart plugs used as thermostats (a heater or fan plug with Auto mode and a timer).
- **House Map**: a floor plan with three views (temperatures, cameras, devices), each arranged by dragging.
- **Weather and windows**: an Open-Meteo forecast page, and open/close-the-windows advice from an inside sensor,
  the outside sensor and the forecast.

<p align="center"><img src="assets/images/readme/desktop-sensors.png" width="820" alt="Sensor data"></p>

### Power
- Watts, energy and cost history for plugs that measure power (Zigbee, Kasa, VeSync); voltage and line
  frequency where the plug reports them.
- **House power** (Electricity): the house's voltage and frequency averaged across the plugs, with a chart and a
  Power alert when the frequency (or voltage) leaves its range, such as when the generator takes over.
- **Washer & Dryer card** (running, done, door open) and appliance tracking for a dehumidifier and a sump pump,
  with phone alerts.
- **UPS** (CyberPower over NUT): power cuts recorded and alerted, the server shut down cleanly on a low battery,
  and the battery's real runtime and health measured in each power cut instead of trusting the UPS's guess.
- The whole-house generator's Wi-Fi module is watched too.

<p align="center">
    <img src="assets/images/readme/desktop-electricity.png" width="560" alt="House power: voltage and frequency">
    &nbsp;
    <img src="assets/images/readme/phone-power.png" width="230" alt="A plug's power history">
</p>

### Cameras
- Reolink cameras with low-latency live video (go2rtc, relayed over a WebSocket) and snapshots, fetched by the
  server so camera logins never reach the browser. Port-9000-only models go through Neolink.
- Local object detection with [Frigate](https://frigate.video) on the integrated GPU: alerts for people and cars,
  a footage viewer, and Frigate's own page opened already signed in for admins.
- Privacy mode, paired view-only dashboards for a wall tablet, and an **Activity** log of who watched which live
  camera and when, updating as it happens.

### Network and server
- **Network**: the router's clients (UniFi), threats seen at the firewall, and a Zigbee network map showing how
  well each device hears the others.
- **Server**: CPU, memory, disks, certificates, security updates and a CVE report, and every HomeIO service with
  status, restart and logs.
- Phone alerts through [ntfy](https://ntfy.sh), with categories each person picks, held for a few minutes after a
  reboot so devices coming back don't page anyone.
- Light and dark themes, a collapsible desktop sidebar, full-screen menus on desktop, and a full-screen layout on
  phones.

<p align="center"><img src="assets/images/readme/desktop-zigbee.png" width="820" alt="Zigbee network map"></p>

## Supported devices

| Brand / system | How HomeIO talks to it |
|---|---|
| Zigbee (Innr, Third Reality, Hue dimmer switches, ...) | [Zigbee2MQTT](https://www.zigbee2mqtt.io) over MQTT; plugs are set to report on their own (on/off at once, power and voltage on small changes, every 60 s at most) |
| Philips Hue | Hue Bridge local API, with its event stream for instant updates |
| Govee | Local LAN API for lights with LAN Control on, else the Govee cloud API; Bluetooth for thermometers and remotes (decoded with [govee-ble](https://github.com/Bluetooth-Devices/govee-ble)) |
| Kasa / TP-Link | Local network, through the `homeio-kasa` Python service (including newer TPAP firmware) |
| VeSync | Cloud API (logic based on [pyvesync](https://github.com/webdjoe/pyvesync)) |
| LG air conditioners | LG ThinQ, through `homeio-lg` |
| Midea / Arctic King air conditioners | Local network, through `homeio-midea` and its bridge |
| Sensi | Sensi thermostat API |
| Reolink | HTTPS API and RTSP through go2rtc; port-9000-only models (e.g. E1) through [Neolink](https://github.com/QuantumEntangledAndy/neolink) |
| Frigate | Its local API (events, footage, detections over MQTT) |
| UPS | [NUT](https://networkupstools.org) (Network UPS Tools) |

## How it works

- **Web app**: `index.php` plus `js/`, `templates/` and `assets/`. The first view comes in the page itself;
  after that, changes are pushed over a WebSocket (`homeio-events-ws`, fed by MQTT topics `homeio/state/*` and
  `homeio/live/*`), with polling only as a fallback.
- **API**: `api/index.php` is a [Slim 4](https://www.slimframework.com/) app, with one file per brand
  (`api/govee.php`, `api/hue.php`, `api/vesync.php`, `api/kasa.php`, `api/zigbee.php`, `api/sensi.php`) plus
  `api/weather.php` and `api/windows.php`. The browser reaches it only through `api-proxy.php`, which checks the
  login and passes on what the user may see (rooms, cameras, pages); the API key never leaves the server.
- **Command queue**: the UI queues commands in the database. Each brand's processor wakes on a loopback message,
  sends the command and drops ones that have been superseded.
- **Updaters** and listeners keep device state current, and the **state synchronizer** reconciles what devices
  report with what was last commanded.
- **Shared code** used by the API and the scripts lives in `shared/`. **Database**: MariaDB.

### Services (systemd)

| Unit | Purpose |
|---|---|
| `govee-processor`, `hue-processor`, `vesync-processor`, `kasa-processor`, `zigbee-processor` | Send queued commands |
| `govee-updater`, `hue-updater`, `vesync-updater`, `kasa-updater` | Poll device state |
| `zigbee-monitor` | Zigbee2MQTT devices, power readings and remote presses |
| `state-synchronizer` | Reconcile reported and expected state |
| `hue-remote-monitor`, `ble-remote-monitor` | Hue dimmer switch presses; actions for Govee remote presses |
| `govee-thermometer`, `govee-remote` | Bluetooth receivers (`scripts/Bluetooth Monitoring/`, installed to `/opt/homeio-ble`) |
| `homeio-kasa`, `homeio-lg`, `homeio-midea`, `homeio-midea-bridge` | Local Kasa plug reader; LG and Midea air conditioners |
| `homeio-reolink`, `camera-snapshot-capture`, `go2rtc` | Camera snapshots and the shared live streams |
| `homeio-live-ws` | Low-latency live video relay (and the camera Activity log) |
| `frigate-monitor` | Camera alerts from Frigate's detections |
| `homeio-events`, `homeio-events-ws` | The live update hub and its WebSocket |
| `homeio-ups` | UPS watch (power cuts, battery measurement), house power alerts, generator Wi-Fi and Bluetooth adapters |
| `sensi-monitor` | Sensi thermostat state |

Zigbee2MQTT, Frigate and Neolink run in Docker.

### Scheduled jobs (`/etc/cron.d`)

- `homeio-schedules`: runs due automations and timers every minute.
- `homeio-db-backup` and `homeio-offsite-backup`: nightly database dump, and an encrypted off-site copy.
- `camera-footage-cleanup` and `homeio-footage-report`: keep the recordings drive under 90% full, and report
  what's on it.
- `homeio-cleanup`: expired sessions and old logs. `homeio-unifi-clients`, `homeio-zigbee-map`,
  `homeio-web-probes`, `homeio-geoip-update`: the Network page's data.

## Installation

Tested on Debian 13 (x86_64) with Apache (event MPM, PHP-FPM, HTTP/2), PHP 8.4, MariaDB 11.8 and Mosquitto.

1. Clone the repo to `/var/www/html/homeio`.
2. Install the PHP dependencies: `composer install`. They go in `/var/www/html/vendor`, one level above the repo
   (see `composer.json`).
3. Copy `config/config.php.template` to `config/config.php` and fill it in: database login, API keys, Govee key,
   Hue bridge IP and key, weather location, cameras and ntfy topic. `config.php` (and `*.config.php`) are
   git-ignored; never commit them or copies of them.
4. Create the MariaDB database and user named in the config, and install Mosquitto (listening on localhost).
5. Create the first user: `php scripts/set-password.php <username> --admin --create`.
6. Install and enable the systemd units and cron jobs above that you need.
7. For the Bluetooth receivers, copy `scripts/Bluetooth Monitoring/govee_config.py.template` to
   `govee_config.py` and set the database login.

### Tips

- Give every device a DHCP reservation (Hue Bridge, cameras, plugs): HomeIO finds them by IP.
- New Zigbee plugs: set them to report on their own (see Supported devices) so HomeIO doesn't have to ask.
- After editing PHP, OPcache can serve the old code for a couple of seconds. After editing JS or CSS, bump its
  `?v=` in `index.php` with a new, never-used value (a timestamp), or browsers keep the old file.
- Some source files use CRLF line endings; keep each file's own line endings when editing.
