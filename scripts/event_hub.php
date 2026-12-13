<?php
// event_hub.php - Builds what the dashboard shows, once for everyone, and publishes it over MQTT when it changes
// (homeio-events.service). Before this, every open page asked for it every half second to see whether anything
// had changed.
//
// It looks every HUB_CHECK_SECONDS, and at once when something publishes homeio/nudge (a command just went
// through, a reading or a remote press was just saved). When the dashboard changed it publishes:
//   homeio/state/dashboard (retained)  {version, update}: what the dashboard-update API returns
//   homeio/changed                     {sections}: which parts changed (the schedule runner reacts to it)
// and the same for power readings on homeio/state/power (power-now) every POWER_CHECK_SECONDS.
// scripts/events_ws.py passes the state topics to logged-in browsers over a WebSocket (js/api-secure.js); pages
// that can't connect check by themselves as before.
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/mqtt.php';
$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

const HUB_CHECK_SECONDS = 0.25;   // the dashboard, when nothing nudged
const POWER_CHECK_SECONDS = 1.0;  // power badges (plugs report about every second)
const NUDGE_MIN_SECONDS = 0.01;   // a burst of nudges is one look

$log->logInfoMsg('Starting the event hub');
$curl = null;

// One API response body (loopback, the connection kept open), or null
function hubFetch($endpoint) {
    global $config, $curl, $log;
    $curl = $curl ?: curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => $config['internal_api_url'] . $endpoint,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['X-API-Key: ' . $config['homeio_api_key']]
    ]);
    $body = curl_exec($curl);
    if ($body === false || curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
        $log->logErrorMsg("$endpoint failed: " . ($body === false ? curl_error($curl) : 'HTTP ' . curl_getinfo($curl, CURLINFO_HTTP_CODE)));
        curl_close($curl);
        $curl = null;
        return null;
    }
    return $body;
}

$mqtt = new MqttClient('homeio-event-hub');
$mqtt->subscribe(['homeio/nudge']);
$last = ['dashboard' => null, 'power' => null];
$sections = [];
$nextDashboard = 0;
$nextPower = 0;

while (true) {
    try {
        if (!$mqtt->connected()) {
            $mqtt->connect();
            $log->logInfoMsg('Connected to the MQTT broker');
            $last = ['dashboard' => null, 'power' => null];  // publish both again
        }
        $now = microtime(true);
        if ($now >= $nextDashboard) {
            $nextDashboard = $now + HUB_CHECK_SECONDS;
            $body = hubFetch('dashboard-update');
            $version = $body !== null ? md5($body) : null;
            if ($version && $version !== $last['dashboard']) {
                $mqtt->publish('homeio/state/dashboard', '{"version":"' . $version . '","update":' . $body . '}', true);
                // Which parts changed, by comparing each one with last time
                $changed = [];
                foreach (json_decode($body, true) ?: [] as $key => $value) {
                    if ($key === 'success') continue;
                    $hash = md5(json_encode($value));
                    if (($sections[$key] ?? null) !== $hash) $changed[] = $key;
                    $sections[$key] = $hash;
                }
                if ($last['dashboard'] !== null && $changed) $mqtt->publish('homeio/changed', json_encode(['sections' => $changed]));
                $last['dashboard'] = $version;
            }
        }
        if ($now >= $nextPower) {
            $nextPower = $now + POWER_CHECK_SECONDS;
            $body = hubFetch('power-now');
            $version = $body !== null ? md5($body) : null;
            if ($version && $version !== $last['power']) {
                $mqtt->publish('homeio/state/power', '{"version":"' . $version . '","update":' . $body . '}', true);
                $last['power'] = $version;
            }
        }
        // Until the next look, or a nudge (then the dashboard is looked at now; power too if a nudge says so)
        $messages = $mqtt->wait(max(0, min($nextDashboard, $nextPower) - microtime(true)));
        if ($messages) {
            usleep((int)(NUDGE_MIN_SECONDS * 1e6));
            $mqtt->wait(0);  // and any that came with it
            $nextDashboard = 0;
            foreach ($messages as [, $payload]) {
                if ($payload === 'power') $nextPower = 0;
            }
        }
    } catch (Throwable $e) {
        $log->logErrorMsg('Event hub: ' . $e->getMessage());
        $mqtt->close();
        sleep(2);
    }
}
