<?php
// shared/zigbee_sensors.php - Zigbee temperature/humidity sensors (Zigbee2MQTT; e.g. SONOFF SNZB-02DR2, 2026-12-21) in
// HomeIO: each one is a thermometer like the Govee and Hue ones - rooms, room headers, House Map, history graphs,
// thermostat mode, alerts. scripts/zigbee_monitor.php finds them in Zigbee2MQTT's device list (anything that reports
// temperature and can't be switched) and passes each reading here.
// A sensor's thermometer key is "Z" + its 16-digit IEEE address (thermometers.mac holds 17). Readings come in Celsius
// and are kept in Fahrenheit, as the other thermometers are. Zigbee has no RSSI (rssi 0): its link quality (0-255) is
// kept in its own column, lqi, and charted on its own scale. It's how well the device the sensor is connected through hears
// it, asked every minute (scripts/zigbee_sensor_signal.js -> zigbeeSensorSignal), not the number that comes with a reading
// (that's the last hop to the dongle, some relay's signal).
require_once __DIR__ . '/mqtt.php';

const ZIGBEE_SENSOR_HISTORY_SECONDS = 60;  // history at most this often (like the other thermometers)

// How often the sensors report (2026-12-22): on a 0.2 °C or 0.5 % change, and at least every minute anyway. A firmware
// update (or a re-pair) puts a sensor back on its factory settings (1 °C / 1 %, hourly), so HomeIO checks every sensor's
// settings in Zigbee2MQTT's device list and, if they differ, sends these right after the sensor's next report - the
// moment it's awake to take them (scripts/zigbee_monitor.php). Change: hundredths of a degree / percent.
const ZIGBEE_SENSOR_REPORTING = [
    'msTemperatureMeasurement' => ['min' => 10, 'max' => 60, 'change' => 20],
    'msRelativeHumidity'       => ['min' => 10, 'max' => 60, 'change' => 50],
];

// The clusters whose reporting differs from ZIGBEE_SENSOR_REPORTING (from a device-list entry)
function zigbeeSensorReportingToFix(array $dev) {
    $have = [];
    foreach ($dev['endpoints'] ?? [] as $endpoint) {
        foreach ($endpoint['configured_reportings'] ?? [] as $r) {
            if (($r['attribute'] ?? '') === 'measuredValue') $have[$r['cluster']] = $r;
        }
    }
    $fix = [];
    foreach (ZIGBEE_SENSOR_REPORTING as $cluster => $want) {
        $r = $have[$cluster] ?? null;
        if (!$r && $cluster === 'msRelativeHumidity' && !isset($have['msTemperatureMeasurement'])) continue;  // not this kind of sensor
        if (!$r || (int)$r['minimum_report_interval'] !== $want['min'] || (int)$r['maximum_report_interval'] !== $want['max']
            || (int)$r['reportable_change'] !== $want['change']) $fix[] = $cluster;
    }
    return $fix;
}

// Send the settings for these clusters (the sensor has just reported, so it's awake for a few seconds)
function zigbeeSensorSendReporting($name, array $clusters) {
    foreach ($clusters as $cluster) {
        $want = ZIGBEE_SENSOR_REPORTING[$cluster];
        homeioPublish('zigbee2mqtt/bridge/request/device/configure_reporting', json_encode([
            'id' => $name, 'endpoint' => 1, 'cluster' => $cluster, 'attribute' => 'measuredValue',
            'minimum_report_interval' => $want['min'], 'maximum_report_interval' => $want['max'], 'reportable_change' => $want['change'],
        ]));
    }
}

function zigbeeSensorKey($ieee) {
    return 'Z' . strtoupper(substr(preg_replace('/^0x/i', '', (string)$ieee), 0, 16));
}

// From the device list: make sure the sensor is a thermometer (its Zigbee2MQTT name is the default name; a name or
// rooms given in HomeIO are kept)
function zigbeeSensorRegister($pdo, $ieee, $name, $model) {
    $mac = zigbeeSensorKey($ieee);
    $pdo->prepare("INSERT INTO thermometers (mac, model, name, display_name, rssi, battery, added, rooms)
                   VALUES (?, ?, ?, '', 0, 0, NOW(), '[]')
                   ON DUPLICATE KEY UPDATE model = VALUES(model), name = VALUES(name), updated = updated")
        ->execute([$mac, mb_substr((string)$model, 0, 50), mb_substr((string)$name, 0, 50)]);
    return $mac;
}

// How well a sensor is heard, and by which device (via, its IEEE address): kept for its next readings
const ZIGBEE_SIGNAL_SECONDS = 300;  // older than this isn't its signal now: its readings go without
function zigbeeSensorSignal($pdo, array $sensors) {
    foreach ($sensors as $ieee => $signal) {
        if (!isset($signal['lqi'], $signal['via'])) continue;
        $lqi = max(0, min(255, (int)$signal['lqi']));
        $GLOBALS['zigbeeSignals'][zigbeeSensorKey($ieee)] = ['lqi' => $lqi, 'at' => time()];
        $pdo->prepare("UPDATE thermometers SET lqi = ?, lqi_via = ?, updated = updated WHERE mac = ?")
            ->execute([$lqi, substr((string)$signal['via'], 0, 20), zigbeeSensorKey($ieee)]);
    }
}

// A state message: temperature (°C), humidity (%), battery (%)
function zigbeeSensorReading($pdo, $mac, array $data) {
    if (!isset($data['temperature']) || !is_numeric($data['temperature'])) return;
    $f = round((float)$data['temperature'] * 9 / 5 + 32, 1);  // tenths: the 60-minute chart shows them
    $humidity = isset($data['humidity']) && is_numeric($data['humidity']) ? (int)round((float)$data['humidity']) : null;
    $battery = isset($data['battery']) && is_numeric($data['battery']) ? (int)$data['battery'] : null;
    $signal = $GLOBALS['zigbeeSignals'][$mac] ?? null;
    $lqi = $signal && time() - $signal['at'] < ZIGBEE_SIGNAL_SECONDS ? $signal['lqi'] : null;
    $pdo->prepare("UPDATE thermometers SET temp = ?, humidity = ?, battery = COALESCE(?, battery), lqi = COALESCE(?, lqi), updated = NOW() WHERE mac = ?")
        ->execute([$f, $humidity, $battery, $lqi, $mac]);
    homeioPublish("homeio/reading/$mac", json_encode(['temp' => $f, 'humidity' => $humidity]));
    homeioNudge('zigbee-sensor');

    $stmt = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, MAX(timestamp), NOW()) FROM thermometer_history WHERE mac = ?");
    $stmt->execute([$mac]);
    $since = $stmt->fetchColumn();
    if ($since === null || $since === false || (int)$since >= ZIGBEE_SENSOR_HISTORY_SECONDS) {
        $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(display_name, ''), name), battery FROM thermometers WHERE mac = ?");
        $stmt->execute([$mac]);
        [$name, $batt] = $stmt->fetch(PDO::FETCH_NUM) ?: [$mac, $battery];
        $pdo->prepare("INSERT INTO thermometer_history (mac, name, rssi, temperature, humidity, battery, lqi, timestamp)
                       VALUES (?, ?, 0, ?, ?, ?, ?, NOW())")->execute([$mac, mb_substr((string)$name, 0, 50), $f, $humidity, $batt, $lqi]);
    }
}
