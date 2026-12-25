# HomeIO

A self-hosted smart home platform built around **identity, access control and defense in depth**. One fast,
phone-first web app runs lights, plugs, air conditioners, thermostats, sensors, remotes, cameras and the house's
power for a whole family, with every user, session and request going through the same authentication and
authorization layer.

**[Try the live demo →](https://rotorcoder.com/homeio-demo/)** One tap signs you in to a made-up home with fake
devices you can switch on and off. It runs walled off from the real system and resets every 30 minutes. (The server
only accepts visitors from the US.)

<p align="center">
    <img src="assets/images/readme/security/login-screen.png" width="250" alt="Sign-in with password or passkey">
    &nbsp;
    <img src="assets/images/readme/security/account-security.png" width="250" alt="Account: two-factor and passkeys">
    &nbsp;
    <img src="assets/images/readme/phone-favorites.png" width="250" alt="The Favorites tab">
</p>

<sub>Screenshots use demo names and documentation IP addresses; camera pictures are blurred.</sub>

## Identity and security at a glance

| Area | What HomeIO does | Where |
|---|---|---|
| **Authentication** | Password sign-in (bcrypt via `password_hash`), throttled per username + IP (5 failures / 15 min), every attempt in an audit log | [`auth.php`](auth.php), [`login.php`](login.php) |
| **MFA (TOTP)** | RFC 6238 authenticator codes (implementation verified against the RFC's test vectors); replay-protected; secrets encrypted at rest (libsodium); 10 one-time backup codes stored only as hashes; admin reset for lost devices | [`shared/totp.php`](shared/totp.php), [`account-2fa.php`](account-2fa.php) |
| **Passwordless (FIDO2)** | WebAuthn passkeys: discoverable credentials, user verification required (so a passkey satisfies both factors), signature counters checked against cloned keys; only public keys stored | [`passkey.php`](passkey.php), [`js/webauthn.js`](js/webauthn.js) |
| **Sessions** | Session ID regenerated at sign-in (fixation), `Secure`/`HttpOnly`/`SameSite=Lax` cookies; "remember me" uses split selector/validator tokens (only the validator's SHA-256 stored), rotated on every use, with reuse of an old validator treated as theft and the token revoked | [`auth.php`](auth.php) |
| **Session management** | Every sign-in is tracked as a device: how it signed in (password, password + code, passkey), browser, network, last seen, remembered or not. People see their signed-in devices and can sign any of them out, or all but the current one. Admins can do the same for anyone and turn an account off or on (step-up required). Signing out a device destroys its server session and revokes its remember-me token, so it's out on its next request | [`shared/sessions.php`](shared/sessions.php), [`account-sessions.php`](account-sessions.php), [`js/sessions.js`](js/sessions.js) |
| **Sign-in alerts** | A phone alert when an account signs in from a device (browser on a kind of device) it hasn't used in 90 days, or succeeds right after several failed attempts. Admin accounts' alerts are higher priority. Versions are ignored, so a browser update isn't a "new device" | [`shared/sessions.php`](shared/sessions.php) |
| **Step-up MFA** | Admins must have TOTP or a passkey enrolled to use admin screens. Admin changes, View as, Frigate SSO and changes to sign-in methods also need a second factor proven in the last 10 minutes, so a session restored from a remember-me cookie, or a password-only one, can't make them. The page asks "Confirm it's you" (passkey or code) and replays the refused request. Unlocking a device that's locked off needs one proven at that moment, not just within the window. Failed confirmations count toward the lockout and appear in login history | [`auth.php`](auth.php), [`reauth.php`](reauth.php), [`js/reauth.js`](js/reauth.js) |
| **Authorization** | Role-based (admin / user / read-only service account) plus per-user, attribute-style scopes: rooms, cameras, pages and map views. Enforced server-side on every request, not just hidden in the UI (least privilege) | [`api-proxy.php`](api-proxy.php), [`shared/room_access.php`](shared/room_access.php) |
| **Impersonation with audit** | Admins can **View as** another user to verify exactly what they can reach; every action taken is attributed as `admin (as user)` | [`view-as.php`](view-as.php) |
| **API protection** | Backend-for-frontend pattern: the browser never holds an API credential; a proxy authenticates the session and passes the user's scopes to the API, which filters and refuses accordingly. The API answers only this server (loopback), and every request is HMAC-SHA256 signed over the method, path, time, body hash and the identity/scope headers, with a 60 s window: the key never travels, and a caller can't widen a request's scopes without breaking the signature. Keys have ids, so they rotate without downtime | [`api-proxy.php`](api-proxy.php), [`shared/api_sign.php`](shared/api_sign.php), [`api/index.php`](api/index.php) |
| **SSO to a downstream app** | Admins open Frigate (camera NVR) already signed in, after a fresh second factor: HomeIO authenticates as a dedicated service account and hands over the session | [`frigate-sso.php`](frigate-sso.php) |
| **Identity-aware proxy** | Being on the home network is not enough to reach the admin tools. Frigate's and Zigbee2MQTT's pages listen on loopback only, behind Apache, and phpMyAdmin is gated the same way; each request needs an HMAC-signed gate cookie (8 h) that HomeIO issues to an admin after a fresh second factor, and Apache re-checks that the user is still an admin (30 s cache, fails closed). The tools' own logins still apply behind it. The database port is closed to the network | [`admin-gate.php`](admin-gate.php), [`deploy/homeio-gate-map`](deploy/homeio-gate-map), [`deploy/apache-homeio-admin-tools.conf`](deploy/apache-homeio-admin-tools.conf) |
| **Message bus** | The MQTT broker takes no anonymous clients: HomeIO, the Bluetooth receivers, Zigbee2MQTT and Frigate each sign in with their own account (hashed password file) and an ACL limits each to its topics. HomeIO can only send Zigbee commands, not fake device state; the Bluetooth receivers can only publish readings; Frigate and Zigbee2MQTT can't touch HomeIO's topics. Logins live in root-only files, never on a command line. Plain TCP, since it's loopback plus a Docker bridge | [`shared/mqtt.php`](shared/mqtt.php), [`deploy/mosquitto-acl`](deploy/mosquitto-acl) |
| **Database accounts** | One local-only account per role: the app may read and write its own tables and extend its schema, but can't drop anything, grant, read files or reach another database; the Bluetooth receivers may only write readings to their three tables. Backups run as root over the local socket, and the database port is closed to the network | [`deploy/mariadb-users.sql`](deploy/mariadb-users.sql) |
| **Conditional access** | Geo-fencing at two layers: the firewall admits only US addresses to the web ports, and the app itself refuses sign-ins and existing sessions from outside the US (a stolen cookie can't be used abroad) | [`deploy/homeio-geoblock-update`](deploy/homeio-geoblock-update), [`shared/ip_guard.php`](shared/ip_guard.php) |
| **Threat response** | An automatic blackout service follows the web logs and blocks attackers at the firewall: repeated failed sign-ins, probes for secrets (`.env`, `.git`, `wp-login.php`...) or error floods. Allowlist, manual block/unblock and history in the UI; security alerts to phones. The gateway's threat detection is shown too, without internet-wide scanners knocking on the server from outside, so an alert means something real | [`deploy/homeio-autoban`](deploy/homeio-autoban), [`js/threats.js`](js/threats.js) |
| **Auditing** | Login history (result, IP, browser, including step-up confirmations, remote sign-outs and turned-off accounts), signed-in devices per user, device activity with actor attribution, and a camera access log of who watched which live camera and when | Users › Login History, Users › Sessions, Activity, Camera Settings › Activity |
| **Secrets** | Credentials live in git-ignored config; the TOTP key, API signing keys, admin-gate key, MQTT and database logins are server-only files (root-only where only root needs them), never on a command line; camera logins never reach the browser (the server streams for it) | `config/`, `/etc/homeio/` |
| **Public demo isolation** | The [live demo](https://rotorcoder.com/homeio-demo/) runs the same code, walled off in layers: its own PHP-FPM master (separate OPcache) as an unprivileged user in a systemd sandbox where the real site's code, config, secrets and data don't exist, `open_basedir` and no shell functions; its own database and account; its own sessions and cookie path; outbound traffic limited by the firewall to its own API, DNS and HTTPS; an allowlist of API calls (reads of its own data, and device switching, simulated); and a config with no real credentials. Visits are recorded (who, not what they do: address with a data center / VPN / proxy lookup, browser, referrer), and the sign-in page says so. They're kept in the demo's own database; the real HomeIO can read that one table and nothing else | [`shared/demo.php`](shared/demo.php), [`deploy/homeio-demo-fpm.service`](deploy/homeio-demo-fpm.service), [`deploy/demo/seed.php`](deploy/demo/seed.php) |
| **Patch management** | Every layer patches itself, each the safe way for its kind: OS security fixes within 5 minutes of release; other OS updates weekly once they've been out 7 days (after a database backup); Docker containers weekly within a version policy, health-checked and rolled back automatically if unhealthy; PHP libraries daily when an advisory appears, rolled back if HomeIO stops working. Every install or rollback sends a phone alert, the Server page's Updates tab shows each updater, and a CVE report (Debian security tracker, Composer audit, image ages) runs every 6 hours | [`deploy/server-security`](deploy/server-security), [`deploy/docker/homeio-docker-update`](deploy/docker/homeio-docker-update) |
| **Browser hardening (CSP)** | A strict Content-Security-Policy: scripts only from HomeIO's own files, with no inline JavaScript, no `eval` and no third-party script. The ~370 inline event handlers became `data-on*` attributes run by a small sandboxed dispatcher. It is a hand-written parser and interpreter, not `eval`, and can only call HomeIO's own functions and a short allowlist of DOM methods; it can't reach `window`, cookies, `innerHTML` or `location`. Page data passes as JSON blocks. The policy also sets `object-src 'none'`, `base-uri`, `form-action` and `frame-ancestors`, and adds Referrer- and Permissions-Policy. Violations are reported to an endpoint and logged | [`js/actions.js`](js/actions.js), [`csp-report.php`](csp-report.php), [`.htaccess`](.htaccess) |
| **Platform hardening** | SSH from the home network only, a single named account with no root login and 3 tries; HSTS, `nosniff`, frame protection; directory listing off and config/backup/VCS paths denied; the API returns no stack traces; encrypted off-site backups; certificate monitoring | Server page |

### Zero-trust hardening

Being inside the house's network isn't treated as proof of identity. Each hop authenticates:

- **People**: admins must use a second factor, and admin changes, impersonation and changes to sign-in methods
  need one proven in the last 10 minutes, so a long-lived "remember me" cookie alone can't make them.
- **The home network**: being on it isn't enough to reach the admin tools. Frigate, Zigbee2MQTT and phpMyAdmin sit
  behind an identity-aware proxy that only admits a current admin with a fresh second factor; the database port is closed.
- **Services calling the API**: no static key on the wire. Each request is HMAC-signed over its method, path,
  body, time and the user's scopes, and the API answers only the server itself.
- **The message bus**: no anonymous MQTT clients. Each component has its own account, limited by an ACL to the
  topics it needs.
- **The database**: one account per role with least privilege, instead of a single all-powerful login.
- **Sessions**: every signed-in device is listed and can be signed out remotely, which ends its server session and
  its remember-me token at once. A sign-in from a new device, or right after failed attempts, alerts a phone. An
  account an admin turns off is locked out on its very next request.
- **The browser**: a strict Content-Security-Policy with no inline JavaScript or `eval`, so injected markup can't
  run script.

### Patch management

Attackers now turn published fixes into exploits within minutes, so the gap between a fix's release and the server
having it is kept short, without letting an update break the house:

| Layer | When | Safety net |
|---|---|---|
| OS security fixes (Debian security archive) | checked every 5 minutes, installed at once | services using the old code restart (needrestart); a kernel fix asks for a restart rather than rebooting the house unannounced |
| Other OS updates | weekly, only those out for 7+ days | the week lets Debian catch and replace a bad update; a database dump runs first |
| Docker containers (Frigate, Zigbee2MQTT, UniFi, MongoDB) | weekly | only patch releases (Zigbee2MQTT: minor too); data backed up, health-checked after (cameras processing, Zigbee bridge online, controller answering), and the previous image and data restored automatically if not; bigger releases, which can migrate data, wait for a person; Neolink stays pinned |
| PHP libraries (Composer) | daily, when an advisory appears | only the affected packages, within composer.json's ranges; HomeIO checked after (login page, a signed API call), previous libraries restored if not |

Each install, rollback or update waiting for a person sends a phone alert, and the Server page's Updates tab shows
what each updater last did and when it runs next. A CVE report (Debian's security tracker, Composer audit, image ages)
refreshes every 6 hours. It separates fixes that can be installed now from fixes Debian has made but not yet released
for this release (which wait for a point release and then install by themselves), so the alarm only goes red when
there's something to install.

<p align="center">
    <img src="assets/images/readme/security/login-code.png" width="200" alt="Two-factor code step">
    &nbsp;
    <img src="assets/images/readme/security/user-rooms.png" width="200" alt="Per-user rooms and cameras">
    &nbsp;
    <img src="assets/images/readme/security/user-pages.png" width="200" alt="Per-user pages and room order">
    &nbsp;
    <img src="assets/images/readme/security/view-as.png" width="200" alt="View as another user">
</p>
<p align="center">
    <img src="assets/images/readme/security/signed-in-devices.png" width="250" alt="Signed-in devices: sign one out, or all others">
    &nbsp;
    <img src="assets/images/readme/security/login-attempts.png" width="250" alt="Login history audit">
    &nbsp;
    <img src="assets/images/readme/security/blocked-addresses.png" width="250" alt="Automatic blackout: blocked addresses">
</p>

## Features

### Rooms, devices and live updates
- **Rooms and groups**: rooms with icons and device cards in any order, a second room shown on another room's
  tab, groups that control several devices at once, preferred names, custom brightness steps and color
  temperatures named as colors.
- **Live**: changes arrive over a WebSocket (MQTT behind it) the moment they happen: device state, room layout,
  camera detections. An open page also reloads itself when HomeIO is updated, once nothing is being typed or read.
- **Offline devices** can still be changed: a change made by hand is kept and applied when the device is back online, and a heater
  plug whose outlet was switched off at the wall goes back to what it was doing.
- **Automations**: When / If / Then rules. Triggers are times (or sunrise and sunset), motion, or a sensor
  reading crossing a value; conditions can be nested AND / OR groups; actions are a sequence of device actions
  and waits. **Timers** for lights, plugs and groups.
- **Remotes**: Govee Bluetooth remotes and Hue dimmer switches, with press and hold and several actions per
  button.
- **Device locks**: *Keep on* (a sump pump: nothing in HomeIO can switch it off, and it's switched back on if
  something else does) and *Lock off* (a shop heater while nobody's there: nothing can switch it on). Both are
  enforced by a database trigger on the command queue, whatever sends the command: card, group, timer,
  automation, Auto mode or remote. A locked-off device turned on another way is switched back off, with an alert.
  Unlocking it needs a code or passkey proven at that moment.

<p align="center">
    <img src="assets/images/readme/phone-bedroom.png" width="260" alt="A tab holding two rooms">
    &nbsp;
    <img src="assets/images/readme/phone-automations.png" width="260" alt="Automations">
</p>

### Users
- Per user: rooms, cameras, pages, room order, hidden rooms, °F or °C (see above for how it's enforced).
- Two-factor sign-in and passkeys managed by each user under **Account**.

### Climate
- Govee Bluetooth thermometers, Zigbee temperature/humidity sensors, Hue motion sensors' temperature, air
  conditioners' own sensors and the Sensi thermostat, with history charts, comfort-zone colors and high/low,
  a warning when a sensor stops reporting, and a phone alert when its battery is low.
- **History**: 60 minutes (every reading at the second it arrived, in tenths of a degree), 24 hours, 7 and 30 days
  (averaged from 15-minute summaries, with the exact high and low and when they happened); battery and signal for
  sensors that report them. Each reading has its own chart, and pointing at one shows the same moment on the other. They fill
  the screen, update while they're open, and have the highs, lows and data table a tap away.
- **Comfort zones**, freezing to hot and very dry to very humid, with battery and signal levels too (Bluetooth, Wi-Fi and
  Zigbee): they shade the charts, with a line where each starts, and color the readings on cards, room headers and the House Map. An admin sets the limits.
- Air conditioners: LG (ThinQ) and Midea / Arctic King units, with modes, fan and target temperature.
- **Smart plugs as thermostats** (a heater, fan, humidifier or dehumidifier plug): the same card as the Sensi
  thermostat, with the temperature to keep, a timer and a mode (Auto, On, Off), and what it's doing (heating, idle,
  resting). In Auto it follows a sensor, with a set difference before it starts again and an optional run limit: at
  most N minutes at a stretch, then a rest of M minutes (a kerosene heater: 10 on, at least 5 off).
- **Heater safety**: each of those heaters has its own maximum temperature, a hard cutoff that switches it off
  however it was turned on and keeps it off until it's cooler. A sensor that stops reporting switches off a heater
  in Auto.
- **House Map**: a floor plan with three views (temperatures, cameras, devices), each arranged by dragging.
- **Weather and windows**: an Open-Meteo forecast page, and open/close-the-windows advice from an inside sensor,
  the outside sensor and the forecast.

<p align="center">
    <img src="assets/images/readme/phone-house-map.png" width="200" alt="House Map: live temperatures on the floor plan">
    &nbsp;
    <img src="assets/images/readme/sensor-data-zones.png" width="200" alt="Sensor Data: every sensor over the comfort zones">
    &nbsp;
    <img src="assets/images/readme/sensor-history-week.png" width="200" alt="A sensor's week: temperature and humidity over their zones">
    &nbsp;
    <img src="assets/images/readme/sensor-zones.png" width="200" alt="Setting where each comfort zone starts">
</p>

### Power
- Watts, energy and cost history for plugs that measure power (Zigbee, Kasa, VeSync), and voltage where the
  plug reports it.
- **Electricity page**, in four tabs:
  - **House power**: the house's voltage averaged across the plugs that measure it, live and over the last 30 days, with an
    alert when the voltage or line frequency leaves its range.
  - **UPS** (CyberPower over NUT): how long the server would last, from the battery's own measured runtime rather than the
    UPS's estimate, and its health compared with when it was new. Every power cut is recorded, and is an urgent alert that
    comes through blackout hours. On a low battery the server shuts down cleanly and starts again when power returns.
  - **Generator**: nothing wires it to HomeIO, so HomeIO works out who's feeding the house. After a power cut, each plug's
    voltage is compared with its own from before: a drop shared by all of them is the generator, and a lasting step back up
    is the utility returning. There's an alert for each and a history of runs, and its Wi-Fi module is watched too.
  - **Config**: the alert limits and the cost per kWh.
- **Washer & Dryer card** (running, done, door open) and appliance tracking for a dehumidifier, a sump pump
  and a shop refrigerator (when it cools, and when the heating pad inside keeps its drinks from freezing), with phone alerts.
- **Fuel tracking** for a fuel-burning device such as a kerosene heater: log each fill-up and its cost; HomeIO measures
  the hours it burned from its plug's power and works out fuel used and cost per hour, plus what's left in the tank.

<p align="center">
    <img src="assets/images/readme/phone-electricity.png" width="200" alt="House power: voltage across the plugs, back on utility">
    &nbsp;
    <img src="assets/images/readme/phone-ups.png" width="200" alt="UPS: time left, measured on its own battery">
    &nbsp;
    <img src="assets/images/readme/phone-generator.png" width="200" alt="Generator: runs in power cuts">
    &nbsp;
    <img src="assets/images/readme/phone-power.png" width="200" alt="A plug's power history">
</p>

### Cameras
- Reolink cameras with low-latency live video (go2rtc, relayed over a WebSocket) and snapshots, fetched by the
  server so camera logins never reach the browser. Port-9000-only models go through Neolink.
- Local object detection with [Frigate](https://frigate.video) on the integrated GPU: alerts for people and cars,
  a footage viewer, and Frigate's own page opened already signed in for admins.
- Privacy mode, paired view-only dashboards for a wall tablet, and an **Activity** log of who watched which live
  camera and when, updating as it happens.

### Network and server
- **Network**: the router's clients (UniFi), threats seen at the firewall, and a Zigbee network map that
  places devices by signal (the stronger a link, the shorter its line), with the last known links of offline ones.
- **Server**: CPU, memory, disks, certificates, security updates and a CVE report, and every HomeIO service with
  status, restart and logs.
- **Notifications**: phone alerts through [ntfy](https://ntfy.sh). Each person has their own kinds of alert and
  blackout hours (urgent ones can still come through), and every alert of the last 30 days is listed with who got it.
  Alerts are held for a few minutes after a reboot, so devices coming back don't page anyone.
- Light and dark themes, a collapsible desktop sidebar, full-screen menus on desktop, and a full-screen layout on
  phones.

<p align="center">
    <img src="assets/images/readme/zigbee-map.png" width="260" alt="Zigbee map: the stronger a link, the shorter its line">
</p>


## Supported devices

| Brand / system | How HomeIO talks to it |
|---|---|
| Zigbee (Innr, Third Reality, SONOFF, Hue dimmer switches, ...) | [Zigbee2MQTT](https://www.zigbee2mqtt.io) over MQTT; plugs are set to report on their own (on/off at once, power and voltage on small changes, every 60 s at most); temperature/humidity sensors (e.g. SONOFF SNZB-02DR2) become thermometers by themselves, reporting on small changes and every minute, with the signal to the plug each one connects through (a small Zigbee2MQTT extension, installed with `scripts/zigbee_extension.php`) |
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
  login and passes on what the user may see (rooms, cameras, pages). Every call to the API is HMAC-signed
  (`shared/api_sign.php`), and Apache lets only the server itself reach it.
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
| `homeio-ups` | UPS watch (power cuts, battery measurement), house power alerts, generator or utility, generator Wi-Fi and Bluetooth adapters |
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
3. Copy `config/config.php.template` to `config/config.php` and fill it in: database login, API signing key, Govee key,
   Hue bridge IP and key, weather location, cameras and ntfy topic. `config.php` (and `*.config.php`) are
   git-ignored; never commit them or copies of them.
4. Create the MariaDB database and its two accounts with `deploy/mariadb-users.sql` (set the passwords first), and
   install Mosquitto with `deploy/mosquitto-homeio.conf` and `deploy/mosquitto-acl` (a password file with its accounts:
   `mosquitto_passwd`). HomeIO's MQTT login goes in `/etc/homeio/mqtt.json` (see `shared/mqtt.php`).
5. Create the first user: `php scripts/set-password.php <username> --admin --create`.
6. Install and enable the systemd units and cron jobs above that you need, and the Apache configs in `deploy/`:
   `apache-homeio-api-loopback.conf` (the API answers only the server) and `apache-homeio-admin-tools.conf` (the
   admin gate in front of Frigate and Zigbee2MQTT, with `homeio-gate-map` and a key in `/etc/homeio/gate.key`).
7. For the Bluetooth receivers, copy `scripts/Bluetooth Monitoring/govee_config.py.template` to
   `govee_config.py` and set the database login.

### Tips

- Give every device a DHCP reservation (Hue Bridge, cameras, plugs): HomeIO finds them by IP.
- New Zigbee plugs: set them to report on their own (see Supported devices) so HomeIO doesn't have to ask.
- After editing PHP, OPcache can serve the old code for a couple of seconds. After editing JS or CSS, bump its
  `?v=` in `index.php` with a new, never-used value (a timestamp), or browsers keep the old file.
- Some source files use CRLF line endings; keep each file's own line endings when editing.
