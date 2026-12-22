<?php
// shared/zigbee_sensors.php - Zigbee temperature/humidity sensors (Zigbee2MQTT; e.g. SONOFF SNZB-02DR2, 2026-12-21) in
// HomeIO: each one is a thermometer like the Govee and Hue ones - rooms, room headers, House Map, history graphs,
// thermostat mode, alerts. scripts/zigbee_monitor.php finds them in Zigbee2MQTT's device list (anything that reports
// temperature and can't be switched) and passes each reading here.
// A sensor's thermometer key is "Z" + its 16-digit IEEE address (thermometers.mac holds 17). Readings come in Celsius
// and are kept in Fahrenheit, as the other thermometers are. Zigbee has no RSSI (rssi 0): its link quality (0-255, as
// the receiving Zigbee device heard it) is kept in its own column, lqi, and charted on its own scale.
require_once __DIR__ . '/mqtt.php';

const ZIGBEE_SENSOR_HISTORY_SECONDS = 60;  // history at most this often (like the other thermometers)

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

// A state message: temperature (°C), humidity (%), battery (%)
function zigbeeSensorReading($pdo, $mac, array $data) {
    if (!isset($data['temperature']) || !is_numeric($data['temperature'])) return;
    $f = (int)round((float)$data['temperature'] * 9 / 5 + 32);
    $humidity = isset($data['humidity']) && is_numeric($data['humidity']) ? (int)round((float)$data['humidity']) : null;
    $battery = isset($data['battery']) && is_numeric($data['battery']) ? (int)$data['battery'] : null;
    $lqi = isset($data['linkquality']) && is_numeric($data['linkquality']) ? max(0, min(255, (int)$data['linkquality'])) : null;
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
