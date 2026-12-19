# HomeIO

A self-hosted smart home platform built around **identity, access control and defense in depth**. One fast,
phone-first web app runs lights, plugs, air conditioners, thermostats, sensors, remotes, cameras and the house's
power for a whole family, with every user, session and request going through the same authentication and
authorization layer.

<p align="center">
    <img src="assets/images/readme/security/login-passkey.png" width="250" alt="Sign-in with password or passkey">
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
| **Step-up MFA** | Admins must have TOTP or a passkey enrolled to use admin screens. Admin changes, View as, Frigate SSO and changes to sign-in methods also need a second factor proven in the last 10 minutes, so a session restored from a remember-me cookie, or a password-only one, can't make them. The page asks "Confirm it's you" (passkey or code) and replays the refused request. Failed confirmations count toward the lockout and appear in login history | [`auth.php`](auth.php), [`reauth.php`](reauth.php), [`js/reauth.js`](js/reauth.js) |
| **Authorization** | Role-based (admin / user / read-only service account) plus per-user, attribute-style scopes: rooms, cameras, pages and map views. Enforced server-side on every request, not just hidden in the UI (least privilege) | [`api-proxy.php`](api-proxy.php), [`shared/room_access.php`](shared/room_access.php) |
| **Impersonation with audit** | Admins can **View as** another user to verify exactly what they can reach; every action taken is attributed as `admin (as user)` | [`view-as.php`](view-as.php) |
| **API protection** | Backend-for-frontend pattern: the browser never holds an API credential; a proxy authenticates the session and passes the user's scopes to the API, which filters and refuses accordingly. The API answers only this server (loopback), and every request is HMAC-SHA256 signed over the method, path, time, body hash and the identity/scope headers, with a 60 s window: the key never travels, and a caller can't widen a request's scopes without breaking the signature. Keys have ids, so they rotate without downtime | [`api-proxy.php`](api-proxy.php), [`shared/api_sign.php`](shared/api_sign.php), [`api/index.php`](api/index.php) |
| **SSO to a downstream app** | Admins open Frigate (camera NVR) already signed in, after a fresh second factor: HomeIO authenticates as a dedicated service account and hands over the session | [`frigate-sso.php`](frigate-sso.php) |
| **Identity-aware proxy** | Being on the home network is not enough to reach the admin tools. Frigate's and Zigbee2MQTT's pages listen on loopback only, behind Apache, as does phpMyAdmin; each request needs an HMAC-signed gate cookie (8 h) that HomeIO issues to an admin after a fresh second factor, and Apache re-checks that the user is still an admin (30 s cache, fails closed). The tools' own logins still apply behind it. The database port is closed to the network | [`admin-gate.php`](admin-gate.php), [`deploy/homeio-gate-map`](deploy/homeio-gate-map), [`deploy/apache-homeio-admin-tools.conf`](deploy/apache-homeio-admin-tools.conf) |
| **Conditional access** | Geo-fencing at two layers: the firewall admits only US addresses to the web ports, and the app itself refuses sign-ins and existing sessions from outside the US (a stolen cookie can't be used abroad) | [`deploy/homeio-geoblock-update`](deploy/homeio-geoblock-update), [`shared/ip_guard.php`](shared/ip_guard.php) |
| **Threat response** | An automatic blackout service follows the web logs and blocks attackers at the firewall: repeated failed sign-ins, probes for secrets (`.env`, `.git`, `wp-login.php`...) or error floods. Allowlist, manual block/unblock and history in the UI; security alerts to phones | [`deploy/homeio-autoban`](deploy/homeio-autoban), [`js/threats.js`](js/threats.js) |
| **Auditing** | Login history (result, IP, browser), device activity with actor attribution, and a camera access log of who watched which live camera and when | Users › Login History, Activity, Camera Settings › Activity |
| **Secrets** | Credentials live in git-ignored config; the TOTP key and service-account password are server-only files; camera logins never reach the browser (the server streams for it) | `config/` |
| **Platform hardening** | HSTS, `nosniff`, frame protection; directory listing off and config/backup/VCS paths denied; OS security updates installable from the Server page, with a CVE report; encrypted off-site backups; certificate monitoring | Server page |

### How a request is authorized

```mermaid
flowchart TD
    B[Browser<br/>session cookie only] --> P
    P["api-proxy.php<br/>authenticate the session<br/>country check, role check,<br/>fresh MFA for admin changes;<br/>sign the request"] --> A
    A["API middleware (loopback only)<br/>verifies the HMAC signature over the request<br/>and the user's scopes: rooms, cameras, pages"] --> C{Endpoint allowed for<br/>this user? Every device,<br/>camera and sensor id in scope?}
    C -- no --> R[403 refused]
    C -- yes --> H[Route handler] --> F[Reply filtered to the<br/>user's rooms and cameras] --> B
```

### How someone signs in

```mermaid
flowchart TD
    S[Sign-in page] --> G{From an allowed<br/>country?}
    G -- no --> X[Refused and logged]
    G -- yes --> M{Method}
    M -- passkey --> W[WebAuthn assertion<br/>user verification required] --> OK
    M -- password --> PW{Password OK?<br/>throttled per user + IP}
    PW -- no --> F[Failure logged;<br/>repeated failures blackout the IP]
    PW -- yes --> T{2FA on?}
    T -- no --> OK
    T -- yes --> C[TOTP or backup code<br/>5 tries, 5 minutes, no reuse] --> OK
    OK[Session issued, ID regenerated,<br/>optional rotating remember-me token]
```

<p align="center">
    <img src="assets/images/readme/security/login-2fa.png" width="200" alt="Two-factor code step">
    &nbsp;
    <img src="assets/images/readme/security/users-access.png" width="200" alt="Per-user rooms and cameras">
    &nbsp;
    <img src="assets/images/readme/security/users-pages.png" width="200" alt="Per-user pages and room order">
    &nbsp;
    <img src="assets/images/readme/security/view-as.png" width="200" alt="View as another user">
</p>
<p align="center">
    <img src="assets/images/readme/security/login-history.png" width="250" alt="Login history audit">
    &nbsp;
    <img src="assets/images/readme/security/blocked-addresses.png" width="250" alt="Automatic blackout: blocked addresses">
</p>

## Features

### Rooms, devices and live updates
- **Rooms and groups**: rooms with icons and device cards in any order, a second room shown on another room's
  tab, groups that control several devices at once, preferred names, custom brightness steps and color
  temperatures named as colors.
- **Live**: changes arrive over a WebSocket (MQTT behind it) the moment they happen: device state, room layout,
  camera detections.
- **Automations**: When / If / Then rules. Triggers are times (or sunrise and sunset), motion, or a sensor
  reading crossing a value; conditions can be nested AND / OR groups; actions are a sequence of device actions
  and waits. **Timers** for lights, plugs and groups.
- **Remotes**: Govee Bluetooth remotes and Hue dimmer switches, with press and hold and several actions per
  button.

<p align="center">
    <img src="assets/images/readme/phone-bedroom.png" width="260" alt="A tab holding two rooms">
    &nbsp;
    <img src="assets/images/readme/phone-automations.png" width="260" alt="Automations">
</p>

### Users
- Per user: rooms, cameras, pages, room order, hidden rooms, °F or °C (see above for how it's enforced).
- Two-factor sign-in and passkeys managed by each user under **Account**.

### Climate
- Govee Bluetooth thermometers, Hue motion sensors' temperature, air conditioners' own sensors and the Sensi
  thermostat, with history charts, comfort-zone colors, high/low, and a stale-sensor alert.
- Air conditioners: LG (ThinQ) and Midea / Arctic King units, with modes, fan and target temperature.
- Smart plugs used as thermostats (a heater or fan plug with Auto mode and a timer).
- **House Map**: a floor plan with three views (temperatures, cameras, devices), each arranged by dragging.
- **Weather and windows**: an Open-Meteo forecast page, and open/close-the-windows advice from an inside sensor,
  the outside sensor and the forecast.

<p align="center"><img src="assets/images/readme/phone-sensors.png" width="260" alt="Sensor data"></p>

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
    <img src="assets/images/readme/phone-electricity.png" width="260" alt="House power: voltage and frequency">
    &nbsp;
    <img src="assets/images/readme/phone-power.png" width="260" alt="A plug's power history">
    &nbsp;
    <img src="assets/images/readme/phone-ups.png" width="260" alt="UPS with its measured battery">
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
