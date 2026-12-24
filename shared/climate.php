<?php
// Thermostat mode for smart plugs: set up once in the plug's settings (General tab: sensor, what it runs, range),
// it gives the plug an Auto state beside On and Off. In Auto the plug switches on and off to keep the sensor's
// reading in the range, e.g. a heater on the Bedroom thermometer at 68-70 degrees. Auto is chosen with the card's
// Auto button, a timer run as Auto, or a schedule's Auto action; On or Off (from anywhere) leaves Auto.
// The schedule runner (scripts/schedule_runner.php) checks each plug in Auto every minute (runPlugClimate).
//
//   mode 'heat'       temperature: on below the low, off once it reaches the high (a heater)
//   mode 'cool'       temperature: on above the high, off once it's down to the low (a fan, an air conditioner)
//   mode 'humidify'   humidity: on below the low, off once it reaches the high (a humidifier)
//   mode 'dehumidify' humidity: on above the high, off once it's down to the low (a dehumidifier)
//
// Run limit (optional, max_on_minutes + rest_minutes): in Auto it runs at most max_on minutes at a stretch, then is
// switched off and rests rest_minutes before Auto may switch it on again, whatever the reading (e.g. a kerosene
// heater: 10 minutes on, at least 5 off). on_since: when this run started; rest_until: the end of the rest.
// Safety: a sensor that hasn't updated for CLIMATE_STALE_MINUTES switches the plug off (and sends an alert), so a
// heater never runs on a reading that has stopped (it stays in Auto and carries on once the sensor reads again).
// Devices set to stay on (Lock on / Keep on) can't use it.
//
// plug_climate.enabled: thermostat mode is set up (the Auto button shows); auto: the plug is in Auto now.

require_once __DIR__ . '/schema_cache.php';  // ensure*() run once (not every request)
require_once __DIR__ . '/heater_limit.php';  // a heater's own temperature limit (heat_max)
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
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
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
    $pdo->exec("ALTER TABLE plug_climate ADD COLUMN IF NOT EXISTS auto TINYINT(1) NOT NULL DEFAULT 0 AFTER enabled");
    $pdo->exec("ALTER TABLE plug_climate ADD COLUMN IF NOT EXISTS max_on_minutes SMALLINT NULL, ADD COLUMN IF NOT EXISTS rest_minutes SMALLINT NULL,
                ADD COLUMN IF NOT EXISTS on_since DATETIME NULL, ADD COLUMN IF NOT EXISTS rest_until DATETIME NULL");
    $pdo->exec("ALTER TABLE plug_climate ADD COLUMN IF NOT EXISTS heat_max SMALLINT NULL DEFAULT " . HEATER_LIMIT_DEFAULT);  // shared/heater_limit.php
    $pdo->exec("ALTER TABLE plug_climate ADD COLUMN IF NOT EXISTS offline_since DATETIME NULL, ADD COLUMN IF NOT EXISTS resume_state VARCHAR(4) NULL,
                ADD COLUMN IF NOT EXISTS resume_sent DATETIME NULL, ADD COLUMN IF NOT EXISTS resume_tries TINYINT NOT NULL DEFAULT 0");  // runPlugResume
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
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
    $stmt = $pdo->prepare("SELECT enabled, auto, sensor, mode, low, high, max_on_minutes, rest_minutes, rest_until, heat_max FROM plug_climate WHERE device = ?");
    $stmt->execute([$device]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    return ['enabled' => (bool)$row['enabled'], 'auto' => (bool)$row['auto'], 'sensor' => $row['sensor'], 'mode' => $row['mode'],
            'low' => $row['low'] !== null ? (float)$row['low'] : null, 'high' => $row['high'] !== null ? (float)$row['high'] : null,
            'max_on' => $row['max_on_minutes'] !== null ? (int)$row['max_on_minutes'] : null,
            'rest' => $row['rest_minutes'] !== null ? (int)$row['rest_minutes'] : null,
            'heat_max' => $row['heat_max'] !== null ? (int)$row['heat_max'] : null,
            'resting_until' => $row['rest_until'] && strtotime($row['rest_until']) > time() ? $row['rest_until'] : null];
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
    // Run limit: both or neither (blank or 0 = no limit)
    $maxOn = isset($data['max_on']) && $data['max_on'] !== '' && (int)$data['max_on'] > 0 ? (int)$data['max_on'] : null;
    $rest = isset($data['rest']) && $data['rest'] !== '' && (int)$data['rest'] > 0 ? (int)$data['rest'] : null;
    if ($maxOn !== null && ($maxOn < 3 || $maxOn > 720)) throw new Exception('Run at most: 3 to 720 minutes');
    if ($rest !== null && ($rest < 3 || $rest > 720)) throw new Exception('Rest: 3 to 720 minutes');
    if (($maxOn === null) !== ($rest === null)) throw new Exception('Set both the run time and the rest, or neither');
    // A heater's temperature limit (shared/heater_limit.php; blank = none). Not sent, or not a heater: left as it is
    if ($mode === 'heat' && array_key_exists('heat_max', $data)) {
        $heatMax = $data['heat_max'] !== '' && $data['heat_max'] !== null ? (int)$data['heat_max'] : null;
        [$limitMin, $limitMax] = HEATER_LIMIT_RANGE;
        if ($heatMax !== null && ($heatMax < $limitMin || $heatMax > $limitMax)) throw new Exception("Never above: $limitMin to $limitMax °F, or blank for no limit");
    } else {
        $saved = getPlugClimate($pdo, $device);
        $heatMax = $saved ? $saved['heat_max'] : HEATER_LIMIT_DEFAULT;
    }
    if ($enabled) {
        if ($row['power_lock'] !== null) throw new Exception('This device is locked on or off (On/off in its settings), so it can\'t use thermostat mode');
        if (!climateSensor($pdo, $sensor)) throw new Exception('Choose a sensor');
        if ($low === null || $high === null) throw new Exception('Set the temperature or humidity to keep, and the difference');
        [$min, $max] = CLIMATE_MODES[$mode]['measure'] === 'temp' ? [32, 100] : [5, 95];
        if ($low < $min || $high > $max) throw new Exception("Set to and the difference must stay within $min to $max");
        if ($high - $low < 1) throw new Exception('The difference must be at least 1');
        if ($mode === 'heat' && $heatMax !== null && $high > $heatMax) {
            throw new Exception("It's set to heat to {$high}°, above a {$heatMax}° limit: lower the temperature on its card first");
        }
    }
    // Taking thermostat mode away also leaves Auto (the plug stays as it is)
    $pdo->prepare("INSERT INTO plug_climate (device, enabled, sensor, mode, low, high, max_on_minutes, rest_minutes, heat_max) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), sensor = VALUES(sensor), mode = VALUES(mode),
                                           low = VALUES(low), high = VALUES(high), stale_since = NULL,
                                           max_on_minutes = VALUES(max_on_minutes), rest_minutes = VALUES(rest_minutes),
                                           heat_max = VALUES(heat_max),
                                           rest_until = IF(VALUES(max_on_minutes) IS NULL, NULL, rest_until),
                                           auto = IF(VALUES(enabled) = 1, auto, 0)")
        ->execute([$device, $enabled ? 1 : 0, $sensor ?: null, $mode, $low, $high, $maxOn, $rest, $heatMax]);
    return getPlugClimate($pdo, $device);
}

// The card's temperature button (js/plug-thermostat.js): the end of the range it works towards - the high for a heater or
// humidifier, the low for a cooler or dehumidifier. The other end moves with it, so the gap stays as set up.
function setPlugSetpoint($pdo, $device, $value, $user) {
    $climate = getPlugClimate($pdo, $device);
    if (!$climate || !$climate['enabled'] || $climate['low'] === null || $climate['high'] === null) throw new Exception('Set up thermostat mode in its settings (General tab) first');
    if (!is_numeric($value)) throw new Exception('Invalid temperature');
    $value = (float)$value;
    $gap = max(1, $climate['high'] - $climate['low']);
    [$low, $high] = CLIMATE_MODES[$climate['mode']]['on_when'] === 'low' ? [$value - $gap, $value] : [$value, $value + $gap];
    $temp = CLIMATE_MODES[$climate['mode']]['measure'] === 'temp';
    [$min, $max] = $temp ? [32, 100] : [5, 95];
    if ($low < $min || $high > $max) throw new Exception("Set to and the difference must stay within $min to $max");
    if ($climate['mode'] === 'heat' && $climate['heat_max'] !== null && $high > $climate['heat_max']) {
        throw new Exception("That's above this heater's {$climate['heat_max']}° limit");
    }
    $pdo->prepare("UPDATE plug_climate SET low = ?, high = ? WHERE device = ?")->execute([$low, $high, $device]);
    $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(preferredName, ''), device_name) FROM devices WHERE device = ?");
    $stmt->execute([$device]);
    logActivity($pdo, 'user', $user, 'device', $device, $stmt->fetchColumn() ?: null, ['name' => 'setpoint', 'value' => $value] + ($temp ? [] : ['unit' => '%']));
    if ($climate['auto']) runPlugClimate($pdo, new class { function logInfoMsg($m) {} function logErrorMsg($m) { error_log($m); } }, $device);
    return getPlugClimate($pdo, $device);
}

// Whether a device has thermostat mode set up (so it can go to Auto)
function plugCanAuto($pdo, $device) {
    ensureClimateTable($pdo);
    $stmt = $pdo->prepare("SELECT 1 FROM plug_climate c JOIN devices d ON d.device = c.device
                           WHERE c.device = ? AND c.enabled = 1 AND d.power_lock IS NULL");
    $stmt->execute([$device]);
    return (bool)$stmt->fetchColumn();
}

// Put a plug in Auto: it switches for its sensor straight away. sourceType/sourceName: who, for Activity.
function enterPlugAuto($pdo, $device, $sourceType, $sourceName, $log = null) {
    if (!plugCanAuto($pdo, $device)) throw new Exception('Set up thermostat mode in its settings (General tab) first');
    $pdo->prepare("UPDATE plug_climate SET auto = 1, last_switch = NULL, on_since = NULL, rest_until = NULL WHERE device = ?")->execute([$device]);
    $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(preferredName, ''), device_name) FROM devices WHERE device = ?");
    $stmt->execute([$device]);
    logActivity($pdo, $sourceType, $sourceName, 'device', $device, $stmt->fetchColumn() ?: null, ['name' => 'auto', 'value' => 'on']);
    runPlugClimate($pdo, $log ?? new class { function logInfoMsg($m) {} function logErrorMsg($m) { error_log($m); } }, $device);
}

// On or Off from anywhere (a card button, a timer, a schedule) leaves Auto. type 'group': its members.
function leavePlugAuto($pdo, $type, $id) {
    ensureClimateTable($pdo);
    if ($type === 'group') {
        $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
        $stmt->execute([$id]);
        $devices = array_map('strval', json_decode($stmt->fetchColumn() ?: '[]', true) ?: []);
    } else {
        $devices = [(string)$id];
    }
    $leave = $pdo->prepare("UPDATE plug_climate SET auto = 0 WHERE device = ?");
    foreach ($devices as $device) $leave->execute([$device]);
}

// Plugs with thermostat mode set up as device => {auto, mode, measure, low, high, value}, for the cards (Auto button)
function activePlugClimates($pdo) {
    ensureClimateTable($pdo);
    $sensors = [];
    foreach (climateSensors($pdo) as $sensor) $sensors[$sensor['id']] = $sensor;
    $out = [];
    foreach ($pdo->query("SELECT c.device, c.auto, c.sensor, c.mode, c.low, c.high, c.heat_max, c.rest_until, IF(d.online = 1, NULL, c.resume_state) AS resume_state FROM plug_climate c
                          JOIN devices d ON d.device = c.device WHERE c.enabled = 1 AND d.power_lock IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $measure = CLIMATE_MODES[$row['mode']]['measure'] ?? 'temp';
        $sensor = $sensors[$row['sensor']] ?? null;
        $out[$row['device']] = ['auto' => (bool)$row['auto'], 'mode' => $row['mode'], 'measure' => $measure,
                                'low' => (float)$row['low'], 'high' => (float)$row['high'], 'value' => $sensor[$measure] ?? null,
                                'sensor' => $row['sensor'], 'sensor_name' => $sensor['name'] ?? null,
                                'heat_max' => $row['heat_max'] !== null ? (int)$row['heat_max'] : null,
                                'resume' => $row['resume_state'],  // offline: what it'll be put to when it's back (runPlugResume)
                                'resting_until' => $row['rest_until'] && strtotime($row['rest_until']) > time() ? $row['rest_until'] : null,
                                'temp' => $sensor['temp'] ?? null, 'humidity' => $sensor['humidity'] ?? null,  // both, for the card
                                // not updating: Auto holds it off (runPlugClimate); the card says so
                                'stale' => !$sensor || empty($sensor['updated'])
                                    || time() - strtotime($sensor['updated']) > CLIMATE_STALE_MINUTES * 60];
    }
    return $out;
}

// A device can show a sensor's humidity on its card just for reading (devices.card_sensor, set in its General
// settings), e.g. the dehumidifier showing the room's humidity. Display only: nothing is switched for it.
// device -> {sensor, sensor_name, humidity, temp, stale}
function ensureCardSensorColumn($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    require_once __DIR__ . '/device_commands.php';  // devicesHasColumns()
    if (!devicesHasColumns($pdo, ['card_sensor'])) {
        $pdo->exec("ALTER TABLE devices ADD COLUMN IF NOT EXISTS card_sensor VARCHAR(64) NULL");
    }
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

function cardSensorReadings($pdo) {
    ensureCardSensorColumn($pdo);
    $rows = $pdo->query("SELECT device, card_sensor FROM devices WHERE card_sensor IS NOT NULL AND card_sensor <> ''")->fetchAll(PDO::FETCH_KEY_PAIR);
    if (!$rows) return [];
    $sensors = [];
    foreach (climateSensors($pdo) as $sensor) $sensors[$sensor['id']] = $sensor;
    $out = [];
    foreach ($rows as $device => $id) {
        $sensor = $sensors[$id] ?? null;
        if (!$sensor) continue;
        $out[$device] = ['sensor' => $id, 'sensor_name' => $sensor['name'], 'humidity' => $sensor['humidity'], 'temp' => $sensor['temp'],
                         'stale' => empty($sensor['updated']) || time() - strtotime($sensor['updated']) > CLIMATE_STALE_MINUTES * 60];
    }
    return $out;
}

// Every minute: switch each plug in Auto on or off for its sensor's reading ($only: just that plug, e.g. as it goes
// to Auto). Returns how many switched.
function runPlugClimate($pdo, $log, $only = null) {
    ensureClimateTable($pdo);
    ensurePowerLock($pdo);
    $stmt = $pdo->prepare("SELECT c.*, d.online, d.powerState, d.preferredPowerState, d.power_lock,
                                  COALESCE(NULLIF(d.preferredName, ''), d.device_name) AS name
                           FROM plug_climate c JOIN devices d ON d.device = c.device
                           WHERE c.enabled = 1 AND c.auto = 1" . ($only !== null ? " AND c.device = ?" : ''));
    $stmt->execute($only !== null ? [$only] : []);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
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
                if (function_exists('notifyConfigured') && notifyConfigured('climate')) {
                    sendNotification("{$row['name']} switched off", "$sensorName hasn't updated for " . CLIMATE_STALE_MINUTES
                        . " minutes, so Auto switched it off to be safe. It carries on once the sensor reads again.", 4, ['warning'], 'climate');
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
        // Run limit: a run that has lasted max_on minutes is ended and rests; while resting it stays off
        $limited = $row['max_on_minutes'] !== null && $row['rest_minutes'] !== null;
        if ($limited && $isOn) {
            $since = $row['on_since'] ?: $row['last_switch'];
            if (!$row['on_since']) {  // on already when this started counting (e.g. it went to Auto while on)
                $since = $since ?: date('Y-m-d H:i:s');
                $pdo->prepare("UPDATE plug_climate SET on_since = ? WHERE device = ?")->execute([$since, $row['device']]);
            }
            if (time() - strtotime($since) >= (int)$row['max_on_minutes'] * 60) {
                $pdo->prepare("UPDATE plug_climate SET rest_until = NOW() + INTERVAL ? MINUTE WHERE device = ?")
                    ->execute([(int)$row['rest_minutes'], $row['device']]);
                $switched += climateSwitch($pdo, $log, $row, 'off',
                    "ran {$row['max_on_minutes']} min: resting {$row['rest_minutes']} min");
                continue;
            }
        }
        $resting = $limited && $row['rest_until'] && strtotime($row['rest_until']) > time();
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
        if ($want === 'on' && $resting) $want = null;  // resting after a full run: not yet
        if ($want) {
            $unit = $mode['measure'] === 'temp' ? '°' : '%';
            $switched += climateSwitch($pdo, $log, $row, $want, "{$value}{$unit}, range {$low}–{$high}{$unit}");
        }
    }
    return $switched;
}

// Outlets switched off at the wall (the Shop's heaters): a thermostat-mode plug that loses power goes back to what it
// should be doing when it returns. resume_state is On if it was on when it dropped out, or whatever was last asked for
// while it was off (queueDeviceCommand sets it); a plug in Auto just carries on in Auto. A heater at its temperature limit
// stays off. Run every few seconds (scripts/schedule_runner.php), before runPlugClimate.
const PLUG_RESUME_RETRY_SECONDS = 8;
const PLUG_RESUME_TRIES = 6;
const PLUG_POWER_CUT_MINUTES = 5;  // off this long: the run limit starts afresh (a shorter gap may just be a radio dropout)
function runPlugResume($pdo, $log) {
    ensureClimateTable($pdo);
    ensurePowerLock($pdo);
    $pdo->exec("UPDATE plug_climate c JOIN devices d ON d.device = c.device
                SET c.offline_since = NOW(), c.resume_state = COALESCE(c.resume_state, IF(c.auto = 0 AND d.powerState = 'on', 'on', NULL))
                WHERE c.enabled = 1 AND d.online = 0 AND c.offline_since IS NULL");
    $pdo->exec("UPDATE plug_climate c JOIN devices d ON d.device = c.device SET c.resume_tries = 0, c.resume_sent = NULL
                WHERE d.online = 0 AND c.resume_tries > 0");
    $rows = $pdo->query("SELECT c.device, c.auto, c.resume_state, c.resume_tries, d.powerState, d.power_lock,
                                COALESCE(NULLIF(d.preferredName, ''), d.device_name) AS name,
                                TIMESTAMPDIFF(MINUTE, c.offline_since, NOW()) AS off_minutes,
                                TIMESTAMPDIFF(SECOND, c.resume_sent, NOW()) AS sent_ago
                         FROM plug_climate c JOIN devices d ON d.device = c.device
                         WHERE c.offline_since IS NOT NULL AND d.online = 1")->fetchAll(PDO::FETCH_ASSOC);
    $set = $pdo->prepare("UPDATE plug_climate SET resume_state = ?, resume_tries = ?, resume_sent = NOW() WHERE device = ?");
    $done = $pdo->prepare("UPDATE plug_climate SET offline_since = NULL, resume_state = NULL, resume_sent = NULL, resume_tries = 0 WHERE device = ?");
    foreach ($rows as $row) {
        $want = $row['resume_state'];
        $tries = (int)$row['resume_tries'];
        if ($row['auto'] && (int)$row['off_minutes'] >= PLUG_POWER_CUT_MINUTES) {
            $pdo->prepare("UPDATE plug_climate SET last_switch = NULL, on_since = NULL, rest_until = NULL WHERE device = ?")->execute([$row['device']]);
        }
        // Done: in Auto (it takes over), locked, nothing to put back, or it has said it's as asked
        if ($row['auto'] || $row['power_lock'] !== null || !$want || ($tries && $row['powerState'] === $want)) {
            $done->execute([$row['device']]);
            continue;
        }
        if ($tries && (int)$row['sent_ago'] < PLUG_RESUME_RETRY_SECONDS) continue;
        if ($tries >= PLUG_RESUME_TRIES) {
            $log->logErrorMsg("{$row['name']} is back but didn't turn $want after $tries tries");
            $done->execute([$row['device']]);
            continue;
        }
        try {
            // Sent whatever it last reported: that may be from before the power went
            queueDeviceCommand($pdo, 'device', $row['device'], 'turn', $want);
            $set->execute([$want, $tries + 1, $row['device']]);
            if (!$tries) {
                logActivity($pdo, 'auto', 'Power back', 'device', $row['device'], $row['name'], ['name' => 'turn', 'value' => $want]);
                $log->logInfoMsg("{$row['name']} is back: turning it $want");
            }
        } catch (Exception $e) {  // a heater at its limit
            $log->logInfoMsg("{$row['name']} is back but stays off: " . $e->getMessage());
            $done->execute([$row['device']]);
        }
    }
}

function climateSwitch($pdo, $log, $row, $state, $why) {
    try {
        // A run starts when it's switched on (the run limit counts from here) and ends when it's switched off
        $pdo->prepare("UPDATE plug_climate SET last_switch = NOW(), on_since = IF(? = 'on', NOW(), NULL) WHERE device = ?")
            ->execute([$state, $row['device']]);
        $name = queueDeviceCommand($pdo, 'device', $row['device'], 'turn', $state);
        logActivity($pdo, 'auto', 'Auto', 'device', $row['device'], $name, ['name' => 'turn', 'value' => $state]);
        $log->logInfoMsg("Thermostat mode: {$row['name']} $state ($why)");
        return 1;
    } catch (Exception $e) {
        $log->logErrorMsg("Thermostat mode failed for {$row['device']}: " . $e->getMessage());
        return 0;
    }
}
