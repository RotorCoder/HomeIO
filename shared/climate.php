<?php
// Thermostat mode for smart plugs: the plug switches on and off to keep a sensor's reading in a range, e.g. a
// heater on the Bedroom thermometer at 68-70 degrees. Set in the plug's settings (Schedules tab); the schedule
// runner (scripts/schedule_runner.php) checks each one every minute (runPlugClimate).
//
//   mode 'heat'       temperature: on below the low, off once it reaches the high (a heater)
//   mode 'cool'       temperature: on above the high, off once it's down to the low (a fan, an air conditioner)
//   mode 'humidify'   humidity: on below the low, off once it reaches the high (a humidifier)
//   mode 'dehumidify' humidity: on above the high, off once it's down to the low (a dehumidifier)
//
// Safety: a sensor that hasn't updated for CLIMATE_STALE_MINUTES switches the plug off (and sends an alert), so a
// heater never runs on a reading that has stopped. Pressing Off on the card turns thermostat mode off (it stays off),
// and while it's on, the plug's schedules don't run. Devices set to stay on (Lock on / Keep on) can't use it.

const CLIMATE_MODES = [
    'heat' => ['measure' => 'temp', 'on_when' => 'low', 'label' => 'heating'],
    'cool' => ['measure' => 'temp', 'on_when' => 'high', 'label' => 'cooling'],
    'humidify' => ['measure' => 'humidity', 'on_when' => 'low', 'label' => 'humidifying'],
    'dehumidify' => ['measure' => 'humidity', 'on_when' => 'high', 'label' => 'drying']
];
const CLIMATE_STALE_MINUTES = 15;
const CLIMATE_MIN_SWITCH_SECONDS = 120;  // never switch more often than this (protects the plug and what's on it)

function ensureClimateTable($pdo) {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS plug_climate (
        device VARCHAR(64) NOT NULL PRIMARY KEY,
        enabled TINYINT(1) NOT NULL DEFAULT 0,
        sensor VARCHAR(80) NULL,
        mode VARCHAR(12) NOT NULL DEFAULT 'heat',
        low FLOAT NULL,
        high FLOAT NULL,
        last_switch DATETIME NULL,
        stale_since DATETIME NULL
    )");
    $done = true;
}

// The sensors to choose from: thermometers (by MAC) and the thermostat ("thermostat:<id>"), with their latest readings
function climateSensors($pdo) {
    $sensors = [];
    foreach ($pdo->query("SELECT mac, COALESCE(NULLIF(display_name, ''), name) AS name, temp, humidity, updated
                          FROM thermometers ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sensors[] = ['id' => $row['mac'], 'name' => $row['name'], 'temp' => $row['temp'] !== null ? (float)$row['temp'] : null,
                      'humidity' => $row['humidity'] !== null ? (float)$row['humidity'] : null, 'updated' => $row['updated']];
    }
    try {
        foreach ($pdo->query("SELECT id, name, temp, humidity, updated FROM sensi_thermostats ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sensors[] = ['id' => "thermostat:{$row['id']}", 'name' => $row['name'], 'temp' => $row['temp'] !== null ? (float)$row['temp'] : null,
                          'humidity' => $row['humidity'] !== null ? (float)$row['humidity'] : null, 'updated' => $row['updated']];
        }
    } catch (PDOException $e) {
        // no thermostat table
    }
    return $sensors;
}

function climateSensor($pdo, $id) {
    foreach (climateSensors($pdo) as $sensor) {
        if ($sensor['id'] === $id) return $sensor;
    }
    return null;
}

function getPlugClimate($pdo, $device) {
    ensureClimateTable($pdo);
    $stmt = $pdo->prepare("SELECT enabled, sensor, mode, low, high FROM plug_climate WHERE device = ?");
    $stmt->execute([$device]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    return ['enabled' => (bool)$row['enabled'], 'sensor' => $row['sensor'], 'mode' => $row['mode'],
            'low' => $row['low'] !== null ? (float)$row['low'] : null, 'high' => $row['high'] !== null ? (float)$row['high'] : null];
}

function savePlugClimate($pdo, $device, $data, $user) {
    ensureClimateTable($pdo);
    ensurePowerLock($pdo);
    $stmt = $pdo->prepare("SELECT power_lock, COALESCE(NULLIF(preferredName, ''), device_name) AS name FROM devices WHERE device = ?");
    $stmt->execute([$device]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new Exception('Device not found');
    $enabled = !empty($data['enabled']);
    $mode = $data['mode'] ?? 'heat';
    if (!isset(CLIMATE_MODES[$mode])) throw new Exception('Invalid mode');
    $low = isset($data['low']) && $data['low'] !== '' ? (float)$data['low'] : null;
    $high = isset($data['high']) && $data['high'] !== '' ? (float)$data['high'] : null;
    $sensor = (string)($data['sensor'] ?? '');
    if ($enabled) {
        if ($row['power_lock'] !== null) throw new Exception('This device is set to stay on, so it can\'t use thermostat mode');
        if (!climateSensor($pdo, $sensor)) throw new Exception('Choose a sensor');
        if ($low === null || $high === null) throw new Exception('Set the low and high of the range');
        [$min, $max] = CLIMATE_MODES[$mode]['measure'] === 'temp' ? [32, 100] : [5, 95];
        if ($low < $min || $high > $max) throw new Exception("The range must be within $min to $max");
        if ($high - $low < 1) throw new Exception('The high must be at least 1 above the low');
    }
    $before = getPlugClimate($pdo, $device);
    $pdo->prepare("INSERT INTO plug_climate (device, enabled, sensor, mode, low, high) VALUES (?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), sensor = VALUES(sensor), mode = VALUES(mode),
                                           low = VALUES(low), high = VALUES(high), stale_since = NULL")
        ->execute([$device, $enabled ? 1 : 0, $sensor ?: null, $mode, $low, $high]);
    if (($before['enabled'] ?? false) !== $enabled) {
        logActivity($pdo, 'user', $user, 'device', $device, $row['name'],
            ['name' => 'climate', 'value' => $enabled ? 'on' : 'off', 'mode' => $mode, 'low' => $low, 'high' => $high]);
    }
    return getPlugClimate($pdo, $device);
}

// Turned off by hand (the card's Off button): thermostat mode stops, so it stays off
function stopPlugClimate($pdo, $device, $user) {
    ensureClimateTable($pdo);
    $stmt = $pdo->prepare("UPDATE plug_climate SET enabled = 0 WHERE device = ? AND enabled = 1");
    $stmt->execute([$device]);
    if ($stmt->rowCount()) logActivity($pdo, 'user', $user, 'device', $device, null, ['name' => 'climate', 'value' => 'off']);
}

// Plugs in thermostat mode as device => {mode, low, high, value, on}, for the cards
function activePlugClimates($pdo) {
    ensureClimateTable($pdo);
    $sensors = [];
    foreach (climateSensors($pdo) as $sensor) $sensors[$sensor['id']] = $sensor;
    $out = [];
    foreach ($pdo->query("SELECT device, sensor, mode, low, high FROM plug_climate WHERE enabled = 1")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $measure = CLIMATE_MODES[$row['mode']]['measure'] ?? 'temp';
        $sensor = $sensors[$row['sensor']] ?? null;
        $out[$row['device']] = ['mode' => $row['mode'], 'measure' => $measure, 'low' => (float)$row['low'], 'high' => (float)$row['high'],
                                'value' => $sensor[$measure] ?? null];
    }
    return $out;
}

// Every minute: switch each plug in thermostat mode on or off for its sensor's reading. Returns how many switched.
function runPlugClimate($pdo, $log) {
    ensureClimateTable($pdo);
    ensurePowerLock($pdo);
    $rows = $pdo->query("SELECT c.*, d.online, d.powerState, d.preferredPowerState, d.power_lock,
                                COALESCE(NULLIF(d.preferredName, ''), d.device_name) AS name
                         FROM plug_climate c JOIN devices d ON d.device = c.device WHERE c.enabled = 1")->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 0;
    $sensors = [];
    foreach (climateSensors($pdo) as $sensor) $sensors[$sensor['id']] = $sensor;
    $switched = 0;
    foreach ($rows as $row) {
        if ($row['power_lock'] !== null || !$row['online']) continue;
        $mode = CLIMATE_MODES[$row['mode']] ?? null;
        if (!$mode) continue;
        $isOn = ($row['powerState'] ?: $row['preferredPowerState']) === 'on';
        $sensor = $sensors[$row['sensor']] ?? null;
        $value = $sensor[$mode['measure']] ?? null;
        $stale = !$sensor || $value === null || !$sensor['updated']
            || time() - strtotime($sensor['updated']) > CLIMATE_STALE_MINUTES * 60;

        if ($stale) {
            // The reading has stopped: off, to be safe, and say so once
            if ($row['stale_since'] === null) {
                $pdo->prepare("UPDATE plug_climate SET stale_since = NOW() WHERE device = ?")->execute([$row['device']]);
                $sensorName = $sensor['name'] ?? 'its sensor';
                $log->logInfoMsg("Thermostat mode: {$row['name']} - $sensorName not updating, switching off");
                if (function_exists('notifyConfigured') && notifyConfigured()) {
                    sendNotification("{$row['name']} switched off", "$sensorName hasn't updated for " . CLIMATE_STALE_MINUTES
                        . " minutes, so thermostat mode switched it off to be safe. It carries on once the sensor reads again.", 4, ['warning']);
                }
            }
            if ($isOn) {
                $switched += climateSwitch($pdo, $log, $row, 'off', 'sensor not updating');
            }
            continue;
        }
        if ($row['stale_since'] !== null) {
            $pdo->prepare("UPDATE plug_climate SET stale_since = NULL WHERE device = ?")->execute([$row['device']]);
        }
        if ($row['last_switch'] && time() - strtotime($row['last_switch']) < CLIMATE_MIN_SWITCH_SECONDS) continue;

        $low = (float)$row['low'];
        $high = (float)$row['high'];
        $want = null;
        if ($mode['on_when'] === 'low') {
            if (!$isOn && $value < $low) $want = 'on';
            elseif ($isOn && $value >= $high) $want = 'off';
        } else {
            if (!$isOn && $value > $high) $want = 'on';
            elseif ($isOn && $value <= $low) $want = 'off';
        }
        if ($want) {
            $unit = $mode['measure'] === 'temp' ? '°' : '%';
            $switched += climateSwitch($pdo, $log, $row, $want, "{$value}{$unit}, range {$low}–{$high}{$unit}");
        }
    }
    return $switched;
}

function climateSwitch($pdo, $log, $row, $state, $why) {
    try {
        $pdo->prepare("UPDATE plug_climate SET last_switch = NOW() WHERE device = ?")->execute([$row['device']]);
        $name = queueDeviceCommand($pdo, 'device', $row['device'], 'turn', $state);
        logActivity($pdo, 'auto', 'Thermostat mode', 'device', $row['device'], $name, ['name' => 'turn', 'value' => $state]);
        $log->logInfoMsg("Thermostat mode: {$row['name']} $state ($why)");
        return 1;
    } catch (Exception $e) {
        $log->logErrorMsg("Thermostat mode failed for {$row['device']}: " . $e->getMessage());
        return 0;
    }
}
