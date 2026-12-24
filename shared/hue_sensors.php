<?php
// Hue motion sensors (e.g. SML003) in HomeIO: their temperature joins the thermometers (rooms, history, thermostat
// mode), their motion goes in Activity (each time motion starts, after a quiet spell) and their light level shows on
// the Sensors card. Live from the bridge's event stream (scripts/hue_remote_monitor.php calls hueSensorEvent), and
// checked every minute by the schedule runner (refreshHueSensors) in case an event was missed.
// A sensor's thermometer key is "HUE" + 14 characters of its Hue device id (thermometers.mac holds 17).
// Each change is announced over MQTT (shared/mqtt.php): readings on homeio/reading/<mac>, and a nudge for open pages.
require_once __DIR__ . '/schema_cache.php';  // ensure*() run once (not every request)
require_once __DIR__ . '/mqtt.php';

const HUE_SENSOR_MOTION_GAP_SECONDS = 120;  // motion starting again within this is the same visit: not noted again
const HUE_SENSOR_HISTORY_SECONDS = 60;      // temperature history at most this often (like the thermometers)

function hueSensorKey($deviceRid) {
    return 'HUE' . strtoupper(substr(str_replace('-', '', $deviceRid), 0, 14));
}

function ensureHueSensorTable($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS hue_sensors (
        mac VARCHAR(17) NOT NULL PRIMARY KEY,
        device_rid VARCHAR(64) NOT NULL,
        motion TINYINT(1) NOT NULL DEFAULT 0,
        motion_at DATETIME NULL,
        light_lux FLOAT NULL,
        light_at DATETIME NULL,
        KEY idx_device (device_rid)
    )");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// Hue's light level is 10000 * log10(lux) + 1
function hueLux($level) {
    return $level === null ? null : round(pow(10, ((int)$level - 1) / 10000), $level > 20001 ? 0 : 1);
}

function hueCelsiusToF($celsius) {
    return round($celsius * 9 / 5 + 32, 1);  // tenths: the 60-minute chart shows them
}

// A temperature reading: the thermometer's current value, and its history now and then
function hueSensorTemperature($pdo, $mac, $celsius) {
    $f = hueCelsiusToF($celsius);
    $pdo->prepare("UPDATE thermometers SET temp = ?, updated = NOW() WHERE mac = ?")->execute([$f, $mac]);
    homeioPublish("homeio/reading/$mac", json_encode(['temp' => $f, 'humidity' => null]));
    homeioNudge('hue-sensor');
    $stmt = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, MAX(timestamp), NOW()) FROM thermometer_history WHERE mac = ?");
    $stmt->execute([$mac]);
    $since = $stmt->fetchColumn();
    if ($since === null || $since === false || (int)$since >= HUE_SENSOR_HISTORY_SECONDS) {
        $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(display_name, ''), name), battery FROM thermometers WHERE mac = ?");
        $stmt->execute([$mac]);
        [$name, $battery] = $stmt->fetch(PDO::FETCH_NUM) ?: [$mac, null];
        $pdo->prepare("INSERT INTO thermometer_history (mac, name, rssi, temperature, humidity, battery, timestamp)
                       VALUES (?, ?, NULL, ?, NULL, ?, NOW())")->execute([$mac, mb_substr($name, 0, 50), $f, $battery]);
    }
}

// Motion now (true/false): Activity notes each start after a quiet spell
function hueSensorMotion($pdo, $mac, $motion) {
    $stmt = $pdo->prepare("SELECT motion, motion_at FROM hue_sensors WHERE mac = ?");
    $stmt->execute([$mac]);
    $before = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$before) return;
    if ($motion && !$before['motion']) {
        $quiet = !$before['motion_at'] || time() - strtotime($before['motion_at']) >= HUE_SENSOR_MOTION_GAP_SECONDS;
        if ($quiet && function_exists('logActivity')) {
            $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(display_name, ''), name) FROM thermometers WHERE mac = ?");
            $stmt->execute([$mac]);
            logActivity($pdo, 'auto', 'Motion sensor', 'sensor', $mac, $stmt->fetchColumn() ?: 'Motion sensor', ['name' => 'motion', 'value' => 'detected']);
        }
    }
    $pdo->prepare("UPDATE hue_sensors SET motion = ?, motion_at = IF(?, NOW(), motion_at) WHERE mac = ?")
        ->execute([$motion ? 1 : 0, $motion ? 1 : 0, $mac]);
    homeioNudge('hue-sensor');
    // Motion automations (shared/schedules.php) act on it straight away
    if ($motion && !$before['motion'] && function_exists('runMotionAutomations')) {
        runMotionAutomations($pdo, $mac);
    }
}

function hueSensorLight($pdo, $mac, $level) {
    $pdo->prepare("UPDATE hue_sensors SET light_lux = ?, light_at = NOW() WHERE mac = ?")->execute([hueLux($level), $mac]);
    homeioNudge('hue-sensor');
}

// Every minute: every Hue motion sensor's readings, adding any new sensor as a thermometer. enable: switch its
// motion, temperature and light level on at the bridge if they're off.
function refreshHueSensors($pdo, $log = null, $enable = false) {
    global $config;
    if (empty($config['hue_bridge_ip']) || empty($config['hue_api_key'])) return 0;
    if (!function_exists('hueSyncRequest')) require_once __DIR__ . '/hue_sync.php';
    ensureHueSensorTable($pdo);
    $byOwner = [];
    foreach (['motion', 'temperature', 'light_level', 'device_power', 'zigbee_connectivity'] as $type) {
        foreach (hueSyncRequest('GET', $type) as $item) $byOwner[$item['owner']['rid'] ?? ''][$type] = $item;
    }
    $count = 0;
    foreach (hueSyncRequest('GET', 'device') as $device) {
        $services = $byOwner[$device['id']] ?? [];
        if (!isset($services['motion'])) continue;
        $mac = hueSensorKey($device['id']);
        $name = $device['metadata']['name'] ?? 'Hue motion sensor';
        $battery = $services['device_power']['power_state']['battery_level'] ?? null;
        // No signal strength over Zigbee (rssi 0); updated is kept as it is (it says when the last reading came)
        $pdo->prepare("INSERT INTO thermometers (mac, model, name, display_name, rssi, battery, added, rooms)
                       VALUES (?, ?, ?, '', 0, ?, NOW(), '[]')
                       ON DUPLICATE KEY UPDATE model = VALUES(model), name = VALUES(name), battery = VALUES(battery), updated = updated")
            ->execute([$mac, $device['product_data']['model_id'] ?? 'Hue sensor', $name, (int)($battery ?? 0)]);
        $pdo->prepare("INSERT IGNORE INTO hue_sensors (mac, device_rid) VALUES (?, ?)")->execute([$mac, $device['id']]);

        if ($enable) {
            foreach (['motion', 'temperature', 'light_level'] as $type) {
                if (isset($services[$type]) && empty($services[$type]['enabled'])) {
                    hueSyncRequest('PUT', "$type/{$services[$type]['id']}", ['enabled' => true]);
                    if ($log) $log->logInfoMsg("Hue sensors: switched on $type for $name");
                }
            }
        }
        $temperature = $services['temperature']['temperature']['temperature_report']['temperature']
            ?? (!empty($services['temperature']['temperature']['temperature_valid']) ? $services['temperature']['temperature']['temperature'] : null);
        // It reports temperature only when it changes: while the bridge can reach it, the reading is current
        $connected = ($services['zigbee_connectivity']['status'] ?? 'connected') === 'connected';
        if ($temperature !== null && $connected) hueSensorTemperature($pdo, $mac, (float)$temperature);
        $motion = $services['motion']['motion']['motion_report']['motion'] ?? $services['motion']['motion']['motion'] ?? null;
        if ($motion !== null && !empty($services['motion']['enabled'])) hueSensorMotion($pdo, $mac, (bool)$motion);
        $level = $services['light_level']['light']['light_level_report']['light_level']
            ?? (!empty($services['light_level']['light']['light_level_valid']) ? $services['light_level']['light']['light_level'] : null);
        if ($level !== null) hueSensorLight($pdo, $mac, (int)$level);
        $count++;
    }
    return $count;
}

// One item from the bridge's event stream (scripts/hue_remote_monitor.php): a motion, temperature or light change
function hueSensorEvent($pdo, $item) {
    $type = $item['type'] ?? '';
    if (!in_array($type, ['motion', 'temperature', 'light_level'], true)) return;
    ensureHueSensorTable($pdo);
    $stmt = $pdo->prepare("SELECT mac FROM hue_sensors WHERE device_rid = ?");
    $stmt->execute([$item['owner']['rid'] ?? '']);
    $mac = $stmt->fetchColumn();
    if (!$mac) return;  // not added yet: the runner adds it within a minute
    if ($type === 'motion') {
        $motion = $item['motion']['motion_report']['motion'] ?? $item['motion']['motion'] ?? null;
        if ($motion !== null) hueSensorMotion($pdo, $mac, (bool)$motion);
    } elseif ($type === 'temperature') {
        $celsius = $item['temperature']['temperature_report']['temperature'] ?? $item['temperature']['temperature'] ?? null;
        if ($celsius !== null) hueSensorTemperature($pdo, $mac, (float)$celsius);
    } else {
        $level = $item['light']['light_level_report']['light_level'] ?? $item['light']['light_level'] ?? null;
        if ($level !== null) hueSensorLight($pdo, $mac, (int)$level);
    }
}

// Motion and light for the Sensors card, as mac => {motion, motion_at, light_lux}
function hueSensorExtras($pdo) {
    ensureHueSensorTable($pdo);
    $out = [];
    foreach ($pdo->query("SELECT mac, motion, motion_at, light_lux FROM hue_sensors")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[$row['mac']] = ['motion' => (bool)$row['motion'], 'motion_at' => $row['motion_at'],
                             'light_lux' => $row['light_lux'] !== null ? (float)$row['light_lux'] : null];
    }
    return $out;
}
