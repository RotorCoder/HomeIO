# HomeIO

A self-hosted, phone-friendly smart home web app written in PHP. It puts lights, plugs, thermostats, sensors,
remotes and cameras from several brands on one fast page, without ads or cloud dashboards.

## Goals

- A simple UI: as few taps as possible, and no clutter.
- Device state that is live and correct, without sync delays.
- Physical remotes that respond instantly and can run any HomeIO action.
- Temperature, humidity and power history from cheap off-the-shelf sensors and plugs.
- Everything runs locally where the hardware allows it.

## Features

- **Rooms and groups**: rooms with icons and device categories, multi-room devices, groups that control
  several devices at once, preferred names, custom brightness steps and color temperatures named as colors.
- **Automations**: When / If / Then rules. Triggers are times, motion, or a sensor reading crossing a value.
  Conditions can be nested AND / OR groups. Actions are a sequence of device actions and waits. Each
  automation has its own Activity tab.
- **Timers** for lights, plugs and groups.
- **Remotes**: Govee 1, 2 and 6 button Bluetooth remotes and Hue dimmer switches. Buttons support press and
  hold, multiple actions per button, and copying a remote's setup to another. Hue remote buttons run on the
  Hue Bridge itself when they can.
- **Climate**: Govee thermometer/hygrometers with history graphs, a stale-sensor flag after 30 minutes,
  high/low per room, Sensi thermostats, and smart plugs used as thermostats (heater or fan plug, with Auto
  mode and a timer).
- **Weather and windows**: an Open-Meteo forecast page, and open/close-the-windows advice from an inside
  sensor, the outside sensor and the forecast.
- **Power**: watts and energy history for plugs that measure power (Kasa, VeSync), an electricity cost
  setup, and per-card power badges.
- **Washer & Dryer card**: running, done and door-open states from each machine's plug, with phone alerts.
  Sump pump alerts work the same way.
- **Phone alerts** through [ntfy](https://ntfy.sh).
- **House map**: a floor plan showing where each device is and its state.
- **Cameras**: Reolink snapshots and live view, fetched by the server so camera logins never reach the
  browser. FTP recordings can be viewed in a Recordings panel, with a disk-space bar.
- **Services page**: status, restart and logs for every HomeIO service, disk meters for the system and
  recordings drives, the Govee cloud allowance, and a Restart Server button.
- **Users**: logins with refresh tokens, admin and regular users, login history and rate-limited attempts.
- Light and dark themes, a collapsible desktop sidebar, and a full-screen layout on phones.

## Supported devices

| Brand | How HomeIO talks to it |
|---|---|
| Philips Hue | Hue Bridge local API, with an event stream for instant updates |
| Govee | Govee public cloud API; BLE for thermometers and remotes (decoded with [govee-ble](https://github.com/Bluetooth-Devices/govee-ble)) |
| VeSync | Cloud API (logic based on [pyvesync](https://github.com/webdjoe/pyvesync)) |
| Kasa / TP-Link | Local network, through the `homeio-kasa` Python service (including newer TPAP firmware) |
| Sensi | Sensi thermostat API |
| Reolink | Camera HTTPS API; port-9000-only models (e.g. E1) through the `homeio-reolink` service |

## How it works

- **Web app**: `index.php` plus `js/`, `templates/` and `assets/`. The browser polls one refresh endpoint
  every couple of seconds.
- **API**: `api/index.php` is a [Slim 4](https://www.slimframework.com/) app, with one file per brand
  (`api/govee.php`, `api/hue.php`, `api/vesync.php`, `api/kasa.php`, `api/sensi.php`) and `api/weather.php`
  and `api/windows.php`. API calls need a key or a logged-in session.
- **Command queue**: the UI queues commands in the database. Each brand's processor wakes on a loopback UDP
  message, sends the command and drops ones that have been superseded.
- **Updaters** poll each brand for device state, and the **state synchronizer** reconciles what the
  devices report with what was last commanded.
- **Shared code** used by both the API and the scripts lives in `shared/`.
- **Database**: MariaDB.

### Services (systemd)

| Unit | Purpose |
|---|---|
| `govee-processor`, `hue-processor`, `vesync-processor`, `kasa-processor` | Send queued commands |
| `govee-updater`, `hue-updater`, `vesync-updater`, `kasa-updater` | Poll device state |
| `state-synchronizer` | Reconcile reported and expected state |
| `hue-remote-monitor` | Hue dimmer switch presses from the bridge's event stream |
| `ble-remote-monitor` | Runs actions for Govee remote presses |
| `govee-thermometer`, `govee-remote` | BLE receivers (`scripts/Bluetooth Monitoring/`, installed to `/opt/homeio-ble`) |
| `homeio-kasa` | Local Kasa plug reader (`scripts/kasa_service.py`) |
| `homeio-reolink` | Snapshots from port-9000 Reolink cameras (`scripts/reolink_snapshot_service.py`) |
| `sensi-monitor` | Sensi thermostat state |

### Scheduled jobs (`/etc/cron.d`)

- `scripts/schedule_runner.php`, every minute: runs due automations and timers.
- `scripts/cleanup-sessions.php`, daily: removes expired sessions.
- Log cleanup, daily: deletes `scripts/logs` and `api/logs` files older than 30 days.
- Database backup and camera footage cleanup (keeps 30 days and stays under 90% full), daily.

## Installation

Tested on Debian 13 (x86_64) with Apache, PHP 8.4 and MariaDB 11.8.

1. Clone the repo to `/var/www/html/homeio`.
2. Install the PHP dependencies: `composer install`. They go in `/var/www/html/vendor`, one level above the
   repo (see `composer.json`).
3. Copy `config/config.php.template` to `config/config.php` and fill it in: database login, API keys,
   Govee key, Hue bridge IP and key, weather location, cameras and ntfy topic. `config.php` is git-ignored;
   never commit it or copies of it.
4. Create the MariaDB database and user named in the config.
5. Create the first user: `php scripts/set-password.php <username> --admin --create`.
6. Install and enable the systemd units listed above, and the cron jobs.
7. For the BLE receivers, copy `scripts/Bluetooth Monitoring/govee_config.py.template` to
   `govee_config.py` and set the database login.

### Tips

- Give every device a DHCP reservation (Hue Bridge, cameras, plugs): HomeIO finds them by IP.
- After editing PHP, OPcache can serve the old code for a couple of seconds.
- The source files use CRLF line endings; keep them when editing.
