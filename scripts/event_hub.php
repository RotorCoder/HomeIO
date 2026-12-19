<?php
// event_hub.php - Builds what the dashboard shows, once for everyone, and publishes it over MQTT when it changes
// (homeio-events.service). Before this, every open page asked for it every half second to see whether anything
// had changed.
//
// It looks as soon as something publishes homeio/nudge: whatever saves something the dashboard shows announces it
// (the API after any change or device update, the command processors, the Zigbee listener, the Bluetooth
// thermometers, the Hue sensors, Sensi, the state synchronizer). Every HUB_CHECK_SECONDS it also looks anyway, for
// anything that didn't announce itself. When the dashboard changed it publishes:
//   homeio/state/dashboard (retained)  {version, update}: what the dashboard-update API returns
//   homeio/changed                     {sections}: which parts changed (the schedule runner reacts to it)
// and the same for power readings on homeio/state/power (power-now) and the Activity log's newest entry on
// homeio/state/activity (activity-version).
// scripts/events_ws.py passes the state topics to logged-in browsers over a WebSocket (js/api-secure.js); pages
// that can't connect check by themselves as before.
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/api_sign.php';  // signed API requests
require_once __DIR__ . '/../shared/mqtt.php';
$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

const HUB_CHECK_SECONDS = 1.0;    // the dashboard and power readings, when nothing nudged
const NUDGE_MIN_SECONDS = 0.05;   // looks at most this often (a burst of nudges is one look)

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
        CURLOPT_HTTPHEADER => apiSignedHeaders('GET', $config['internal_api_url'] . $endpoint)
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
$last = ['dashboard' => null, 'power' => null, 'activity' => null];
$sections = [];
$next = 0;
$lastLook = 0;

while (true) {
    try {
        if (!$mqtt->connected()) {
            $mqtt->connect();
            $log->logInfoMsg('Connected to the MQTT broker');
            $last = ['dashboard' => null, 'power' => null, 'activity' => null];  // publish them all again
        }
        if (microtime(true) >= $next) {
            $lastLook = microtime(true);
            $next = $lastLook + HUB_CHECK_SECONDS;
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
            // Power readings and the Activity log's newest entry: the same, each on its own topic
            foreach (['power' => 'power-now', 'activity' => 'activity-version'] as $name => $endpoint) {
                $body = hubFetch($endpoint);
                $version = $body !== null ? md5($body) : null;
                if ($version && $version !== ($last[$name] ?? null)) {
                    $mqtt->publish("homeio/state/$name", '{"version":"' . $version . '","update":' . $body . '}', true);
                    $last[$name] = $version;
                }
            }
        }
        // Until the next look, or a nudge: then look now (or once NUDGE_MIN_SECONDS have passed since the last)
        if ($mqtt->wait(max(0, $next - microtime(true)))) {
            $next = max(microtime(true), $lastLook + NUDGE_MIN_SECONDS);
            while (($left = $next - microtime(true)) > 0) $mqtt->wait($left);  // nudges meanwhile are part of this look
            while ($mqtt->wait(0)) {}
        }
    } catch (Throwable $e) {
        $log->logErrorMsg('Event hub: ' . $e->getMessage());
        $mqtt->close();
        sleep(2);
    }
}
