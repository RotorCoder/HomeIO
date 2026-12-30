<?php
// zigbee_monitor.php - Everything HomeIO hears from Zigbee2MQTT (via the local Mosquitto broker). Runs as
// zigbee-monitor.service.
//
// Devices: Zigbee2MQTT's device list (zigbee2mqtt/bridge/devices) adds every device that can be switched to HomeIO
// (brand 'zigbee'; zigbee_devices maps it, see api/zigbee.php), and keeps its name and abilities current. Its state
// messages set on/off (and brightness), its availability sets online, and plugs that measure power have each
// reading saved with recordPowerReading() (shared/power.php). Zigbee2MQTT's energy is a running total in kWh; HomeIO
// keeps kWh today, so the total at the day's first reading is kept as that day's base. Zigbee2MQTT repeats a device's
// last known values in every message, so a plug that stops reporting (its reporting lost in a firmware update, say)
// would look stuck: each power plug is asked for a fresh reading every POWER_POLL_SECONDS instead, and a plug that's
// off counts as drawing 0 W whatever stale power its message carries.
//
// Remotes: button presses are queued in remote_buttons, where ble_remote_monitor.php runs the mapped action as it
// does for the Hue bridge and Govee remotes. The Zigbee2MQTT name is the remote_name, so a remote moved here from the
// Hue bridge keeps its mappings when given the same name. Numbering matches hue_remote_monitor.php: a short press of
// button N is queued as N; holding it is queued once as N + HOLD_OFFSET.

require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/power.php';
require_once __DIR__ . '/../shared/mqtt.php';
require_once __DIR__ . '/../shared/device_signal.php';
require_once __DIR__ . '/../shared/zigbee_sensors.php';  // temperature/humidity sensors become thermometers

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

const HOLD_OFFSET = 10;
const MQTT_HOST = '127.0.0.1';
const BASE_TOPIC = 'zigbee2mqtt';
const POWER_POLL_SECONDS = 75;  // power, voltage and energy read when a plug is asked (was every 3 s: with 8 plugs that
                                // was ~12 Zigbee messages a second, the busy mesh lost routes, and a remote's command to the
                                // fan took 11 s on 2026-12-19). Since then each plug is set (Zigbee2MQTT reporting) to send
                                // on/off at once, power on a 1 W change, voltage on 1 V, and all of it at least every 60 s,
                                // so asking is only a backup for one that has gone quiet.

// Zigbee2MQTT action prefix => button number (Hue dimmer switch: 1 on, 2 up, 3 down, 4 off / Hue button)
const BUTTONS = ['on' => 1, 'up' => 2, 'down' => 3, 'off' => 4];

function getDatabaseConnection($config) {
    return new PDO(
        "mysql:host={$config['db_config']['host']};dbname={$config['db_config']['dbname']};charset=utf8mb4",
        $config['db_config']['user'],
        $config['db_config']['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

$pdo = null;
$byName = [];       // Zigbee2MQTT name => ['ieee', 'device', 'power' => bool, 'frequency' => bool]
$sensorsByName = [];  // Zigbee2MQTT name => thermometer key (shared/zigbee_sensors.php)
$sensorReportingFix = [];  // Zigbee2MQTT name => clusters whose report settings need correcting
$sensorFixSentAt = [];     // Zigbee2MQTT name => when they were last sent
$lastPower = [];    // device id => [unix time saved, watts, volts, kWh today]
$offline = [];      // Zigbee2MQTT name => true while it isn't answering
$lastHeard = [];    // Zigbee2MQTT name => unix time of its last message
$asked = [];        // Zigbee2MQTT name => unix time it was asked for its state and hasn't answered since
const CHECK_SECONDS = 75;     // a plug not heard from in this long (it reports every 60 s) is asked for its state and power
const CHECK_TICK_SECONDS = 15;  // how often the plugs are looked over for one that has gone quiet
const ANSWER_SECONDS = 12;    // no answer within this long: it's offline (Zigbee2MQTT gives up on a read after 10 s)
const OFFLINE_ASK_SECONDS = 15;      // an offline plug is first asked again after this long, then each wait doubles
const OFFLINE_ASK_MAX_SECONDS = 300; // up to 5 minutes: each unanswered read takes Zigbee2MQTT 10 s and shows an error
                                     // in its web page, and asking faster only queued them up (2026-12-18)
$offlineAsked = [];  // Zigbee2MQTT name => unix time an offline plug was last asked
$offlineWait = [];   // Zigbee2MQTT name => seconds until it's asked again (doubling while it stays offline)
const FLAKY_SECONDS = 600;      // a plug that dropped out twice this recently is flaky: an answer brings it back online, but
const FLAKY_ASK_SECONDS = 30;   // it's only asked for its on/off this often (no power reads) and keeps its back-off,
$flakyUntil = [];               // so one that comes and goes at the edge of range doesn't fill Zigbee2MQTT with errors
$lastDrop = [];                 // Zigbee2MQTT name => unix time it last stopped answering
$holdQueued = [];   // remote => true once its current hold has been queued (Zigbee2MQTT repeats *_hold)

function db() {
    global $pdo, $config;
    if (!$pdo) {
        $pdo = getDatabaseConnection($config);
        $pdo->exec("CREATE TABLE IF NOT EXISTS zigbee_devices (
            ieee VARCHAR(20) NOT NULL PRIMARY KEY,
            device VARCHAR(64) NOT NULL UNIQUE,
            friendly_name VARCHAR(100) NOT NULL,
            energy_base DOUBLE NULL,
            energy_base_date DATE NULL
        )");
        // The link quality the dongle last heard each device with (0-255), for its settings' Connection row
        $pdo->exec("ALTER TABLE zigbee_devices ADD COLUMN IF NOT EXISTS linkquality SMALLINT NULL,
                    ADD COLUMN IF NOT EXISTS lq_at DATETIME NULL");
    }
    return $pdo;
}

// Every feature a device exposes, flattened (a switch's 'state' sits inside its features)
function exposedFeatures($exposes) {
    $out = [];
    foreach ($exposes ?: [] as $expose) {
        if (isset($expose['property'])) $out[$expose['property']] = $expose;
        if (!empty($expose['features'])) $out += exposedFeatures($expose['features']);
    }
    return $out;
}

// Zigbee2MQTT's device list: add new switchable devices, refresh names and abilities, rebuild the name map; sensors
// that report temperature become thermometers (shared/zigbee_sensors.php)
function handleDeviceList($list) {
    global $byName, $sensorsByName, $sensorReportingFix, $log;
    $sensors = [];
    $pdo = db();
    $known = [];
    foreach ($pdo->query("SELECT ieee, device FROM zigbee_devices") as $row) $known[$row['ieee']] = $row['device'];

    $map = [];
    foreach ($list as $dev) {
        if (($dev['type'] ?? '') === 'Coordinator' || empty($dev['definition'])) continue;
        $features = exposedFeatures($dev['definition']['exposes'] ?? []);
        $switchable = isset($features['state']) && (($features['state']['access'] ?? 0) & 2);
        if (!$switchable && isset($features['temperature'])) {
            $sensors[$dev['friendly_name']] = zigbeeSensorRegister($pdo, $dev['ieee_address'], $dev['friendly_name'], $dev['definition']['model'] ?? 'zigbee');
            // Its report settings drifted (a firmware update resets them): fix them at its next report
            $fix = zigbeeSensorReportingToFix($dev);
            if ($fix) $sensorReportingFix[$dev['friendly_name']] = $fix;
            else unset($sensorReportingFix[$dev['friendly_name']]);
            continue;
        }
        if (!$switchable) continue;  // remotes and other sensors aren't devices to switch

        $ieee = $dev['ieee_address'];
        $name = $dev['friendly_name'];
        $measures = isset($features['power']);
        $hertz = $measures && isset($features['ac_frequency']);  // line frequency too (Third Reality Gen3)
        $cmds = array_values(array_filter(['turn', isset($features['brightness']) ? 'brightness' : null, $measures ? 'power' : null,
                                           $hertz ? 'frequency' : null]));
        $model = substr((string)($dev['definition']['model'] ?? 'zigbee'), 0, 50);

        if (!isset($known[$ieee])) {
            // New to HomeIO: its IEEE address is its id
            $exists = $pdo->prepare("SELECT 1 FROM devices WHERE device = ?");
            $exists->execute([$ieee]);
            if (!$exists->fetchColumn()) {
                $pdo->prepare("INSERT INTO devices (device, brand, model, device_name, controllable, retrievable, online,
                               powerState, preferredPowerState, supportCmds) VALUES (?, 'zigbee', ?, ?, 1, 1, 0, 'off', 'off', ?)")
                    ->execute([$ieee, $model, substr($name, 0, 100), json_encode($cmds)]);
                $log->logInfoMsg("Added Zigbee device $name ($model)");
            }
            $pdo->prepare("INSERT INTO zigbee_devices (ieee, device, friendly_name) VALUES (?, ?, ?)")->execute([$ieee, $ieee, $name]);
            $known[$ieee] = $ieee;
        } else {
            $pdo->prepare("UPDATE zigbee_devices SET friendly_name = ? WHERE ieee = ?")->execute([$name, $ieee]);
        }
        $pdo->prepare("UPDATE devices SET brand = 'zigbee', model = ?, device_name = ?, controllable = 1, retrievable = 1,
                       supportCmds = ? WHERE device = ?")
            ->execute([$model, substr($name, 0, 100), json_encode($cmds), $known[$ieee]]);
        $map[$name] = ['ieee' => $ieee, 'device' => $known[$ieee], 'power' => $measures, 'frequency' => $hertz];
    }
    if (array_keys($map) !== array_keys($byName)) {
        $log->logInfoMsg("Zigbee devices: " . (implode(', ', array_keys($map)) ?: 'none'));
    }
    if (array_keys($sensors) !== array_keys($sensorsByName)) {
        $log->logInfoMsg("Zigbee sensors: " . (implode(', ', array_keys($sensors)) ?: 'none'));
    }
    $byName = $map;
    $sensorsByName = $sensors;
    homeioNudge('zigbee-devices');
}

// kWh today from Zigbee2MQTT's running total
function energyToday($ieee, $total) {
    $pdo = db();
    $stmt = $pdo->prepare("SELECT energy_base, energy_base_date FROM zigbee_devices WHERE ieee = ?");
    $stmt->execute([$ieee]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $today = date('Y-m-d');
    if (!$row || $row['energy_base'] === null || $row['energy_base_date'] !== $today || $total < (float)$row['energy_base']) {
        // A new day (or the plug's count restarting): today starts from here
        $pdo->prepare("UPDATE zigbee_devices SET energy_base = ?, energy_base_date = ? WHERE ieee = ?")->execute([$total, $today, $ieee]);
        return 0.0;
    }
    return round($total - (float)$row['energy_base'], 4);
}

function savePower($id, $watts, $volts, $energy, $hertz = null) {
    global $lastPower;
    recordPowerReading(db(), $id, $watts, $volts, $energy, null, false, $hertz);
    // The same reading comes every few seconds: only a different one is worth a look by the hub
    if (round((float)$watts, 1) !== round((float)($lastPower[$id][1] ?? -1), 1)) homeioNudge('zigbee-power');
    $lastPower[$id] = [time(), $watts, $volts, $energy, $hertz];
}

function handleState($dev, $data, $name = null) {
    global $lastPower, $offline, $lastHeard;
    global $asked;
    if ($name !== null) {
        $lastHeard[$name] = time();
        unset($asked[$name]);
        if (isset($offline[$name])) {
            unset($offline[$name]);  // it answered: online again (set below); its back-off stays while it's flaky
            if (time() >= ($GLOBALS['flakyUntil'][$name] ?? 0)) unset($GLOBALS['offlineWait'][$name]);
            $GLOBALS['log']->logInfoMsg("Zigbee: $name is answering again; online");
        }
    }
    $pdo = db();
    $id = $dev['device'];
    $sets = ['online = 1'];
    $args = [];
    if (isset($data['state']) && in_array($data['state'], ['ON', 'OFF'], true)) {
        $sets[] = 'powerState = ?';
        $args[] = strtolower($data['state']);
    }
    if (isset($data['brightness']) && is_numeric($data['brightness'])) {
        $sets[] = 'brightness = ?';
        $args[] = max(1, (int)round($data['brightness'] * 100 / 254));
    }
    $args[] = $id;
    $update = $pdo->prepare("UPDATE devices SET " . implode(', ', $sets) . " WHERE device = ?");
    $update->execute($args);
    if (isset($data['linkquality']) && is_numeric($data['linkquality'])) {
        $pdo->prepare("UPDATE zigbee_devices SET linkquality = ?, lq_at = NOW() WHERE device = ?")->execute([(int)$data['linkquality'], $id]);
        recordZigbeeSignal($pdo, $id, (int)$data['linkquality']);  // its Signal graph (shared/device_signal.php)
    }
    if ($update->rowCount()) homeioNudge('zigbee');  // pages show it now (scripts/event_hub.php)

    $off = ($data['state'] ?? null) === 'OFF';
    if ($dev['power'] && (isset($data['power']) || isset($data['energy']) || $off)) {
        $prev = $lastPower[$id] ?? [0, null, null, null, null];
        $watts = isset($data['power']) && is_numeric($data['power']) ? (float)$data['power'] : $prev[1];
        if ($off) $watts = 0.0;  // switched off it draws nothing (the power beside it may be a stale value)
        $volts = isset($data['voltage']) && is_numeric($data['voltage']) ? (float)$data['voltage'] : $prev[2];
        $energy = isset($data['energy']) && is_numeric($data['energy']) ? energyToday($dev['ieee'], (float)$data['energy']) : $prev[3];
        // Line frequency, from plugs that measure it (ac_frequency: Third Reality Gen3)
        $hertz = isset($data['ac_frequency']) && is_numeric($data['ac_frequency']) ? (float)$data['ac_frequency'] : ($prev[4] ?? null);
        if ($watts !== null) savePower($id, $watts, $volts, $energy, $hertz);
    }
}

function handleAvailability($dev, $payload, $name = null) {
    global $lastPower, $offline;
    $data = json_decode($payload, true);
    $state = is_array($data) ? ($data['state'] ?? '') : trim($payload);
    $online = $state === 'online';
    if ($name !== null) {
        if ($online) unset($offline[$name]); else $offline[$name] = true;
    }
    $update = db()->prepare("UPDATE devices SET online = ? WHERE device = ?");
    $update->execute([$online ? 1 : 0, $dev['device']]);
    if ($update->rowCount()) homeioNudge('zigbee');
    if (!$online) unset($lastPower[$dev['device']]);
}

// Every CHECK_SECONDS each plug is asked for its on/off state, and every POWER_POLL_SECONDS (the same 75 s) a plug that
// measures power for its readings too (answers come back as state messages), so on/off, online and the power history stay current
// even for a plug that has stopped reporting on its own. A plug that hasn't answered ANSWER_SECONDS after being asked
// is offline at once; its next answer brings it back.
$lastCheck = 0;
$lastPoll = 0;
function pollPower() {
    global $byName, $lastCheck, $lastPoll, $offline, $asked, $offlineAsked, $offlineWait, $flakyUntil, $lastDrop, $lastHeard, $log;
    $now = time();
    foreach ($asked as $name => $at) {
        if ($now - $at >= ANSWER_SECONDS && !isset($offline[$name]) && isset($byName[$name])) {
            $log->logInfoMsg("Zigbee: $name isn't answering; offline");
            handleAvailability($byName[$name], '{"state":"offline"}', $name);
            if ($now - ($lastDrop[$name] ?? 0) < FLAKY_SECONDS) $flakyUntil[$name] = $now + FLAKY_SECONDS;  // the second time
            $lastDrop[$name] = $now;
            $offlineAsked[$name] = $now;
        }
    }
    if ($now - $lastCheck < CHECK_TICK_SECONDS) return;
    $lastCheck = $now;
    $withPower = true;  // a plug that's asked has been quiet: ask for its power readings with its state
    if ($withPower) $lastPoll = $now;
    foreach ($byName as $name => $dev) {
        // Still waiting on the last ask: don't queue another behind it (Zigbee2MQTT reads one at a time)
        if (isset($asked[$name]) && $now - $asked[$name] < ANSWER_SECONDS) continue;
        // It reported on its own lately (a change, or its regular report): nothing to ask
        if (!isset($offline[$name]) && $now - ($lastHeard[$name] ?? 0) < CHECK_SECONDS - 1) continue;
        if (isset($offline[$name])) {
            $wait = $offlineWait[$name] ?? OFFLINE_ASK_SECONDS;
            if ($now - ($offlineAsked[$name] ?? 0) < $wait) continue;
            $offlineAsked[$name] = $now;
            $offlineWait[$name] = min(OFFLINE_ASK_MAX_SECONDS, $wait * 2);
            unset($asked[$name]);  // this ask starts its own wait
        } elseif ($now < ($flakyUntil[$name] ?? 0)) {
            if ($now - ($offlineAsked[$name] ?? 0) < FLAKY_ASK_SECONDS) continue;
            $offlineAsked[$name] = $now;
            homeioPublish(BASE_TOPIC . '/' . $name . '/get', json_encode(['state' => '']));
            if (!isset($asked[$name])) $asked[$name] = $now;
            continue;
        }
        $request = $withPower && $dev['power'] && !isset($offline[$name])
            ? ['state' => '', 'power' => '', 'voltage' => '', 'energy' => ''] + (!empty($dev['frequency']) ? ['ac_frequency' => ''] : [])
            : ['state' => ''];
        homeioPublish(BASE_TOPIC . '/' . $name . '/get', json_encode($request));  // kept connection (shared/mqtt.php)
        if (!isset($asked[$name])) $asked[$name] = $now;  // the time of the first unanswered ask
    }
}

// Queue one press for ble_remote_monitor.php to act on
function queuePress($remote, $number, $action) {
    global $pdo, $log;
    for ($attempt = 0; $attempt < 2; $attempt++) {
        try {
            db()->prepare("
                INSERT INTO remote_buttons (remote_name, button_number, status, raw_data)
                VALUES (?, ?, 'received', ?)
            ")->execute([$remote, $number, 'z2m:' . $action]);
            homeioPublish('homeio/remote');  // ble_remote_monitor.php runs it now
            $log->logInfoMsg("Queued $remote button $number ($action)");
            return;
        } catch (PDOException $e) {
            $pdo = null; // reconnect and retry once
            if ($attempt === 1) {
                $log->logErrorMsg("Failed to queue $remote button $number: " . $e->getMessage());
            }
        }
    }
}

function handleAction($name, $action) {
    global $holdQueued, $log;
    // e.g. on_press, on_press_release, on_hold, on_hold_release
    if (!preg_match('/^(on|off|up|down)_(press_release|hold|press|hold_release)$/', $action, $m)) {
        $log->logInfoMsg("Ignoring action '$action' from $name");
        return;
    }
    $number = BUTTONS[$m[1]];
    $remote = substr($name, 0, 20);   // the mappings column size
    switch ($m[2]) {
        case 'press':
            $holdQueued[$remote] = false;   // a new press: the next hold counts again
            break;
        case 'press_release':               // a tap
            queuePress($remote, $number, $action);
            break;
        case 'hold':                        // queued once per hold
            if (empty($holdQueued[$remote])) {
                $holdQueued[$remote] = true;
                queuePress($remote, $number + HOLD_OFFSET, $action);
            }
            break;
        case 'hold_release':
            $holdQueued[$remote] = false;
            break;
    }
}

function handleMessage($topic, $payload) {
    global $byName, $sensorsByName, $sensorReportingFix, $sensorFixSentAt, $log;
    $prefix = BASE_TOPIC . '/';
    if (strncmp($topic, $prefix, strlen($prefix)) !== 0) return;
    $name = substr($topic, strlen($prefix));

    if ($name === 'bridge/devices') {
        $list = json_decode($payload, true);
        if (is_array($list)) handleDeviceList($list);
        return;
    }
    if ($name === 'bridge/event') {
        // A plug just powered up (its outlet switched back on): ask for its state now, not at the next try (up to 5 min)
        global $offline, $offlineAsked, $offlineWait, $asked;
        $event = json_decode($payload, true);
        $device = $event['data']['friendly_name'] ?? '';
        if (($event['type'] ?? '') === 'device_announce' && isset($byName[$device]) && isset($offline[$device])) {
            $offlineAsked[$device] = time();
            $offlineWait[$device] = OFFLINE_ASK_SECONDS;
            unset($asked[$device]);
            homeioPublish(BASE_TOPIC . '/' . $device . '/get', json_encode(['state' => '']));
            $log->logInfoMsg("Zigbee: $device has power again; asking for its state");
        }
        return;
    }
    if ($name === 'bridge' || strncmp($name, 'bridge/', 7) === 0) return;

    if (substr($name, -13) === '/availability') {
        $device = substr($name, 0, -13);
        if (isset($byName[$device])) handleAvailability($byName[$device], $payload, $device);
        return;
    }
    if ($name === 'homeio/sensor-signal') {  // how well each battery sensor is heard (scripts/zigbee_sensor_signal.js)
        zigbeeSensorSignal(db(), json_decode($payload, true)['sensors'] ?? []);
        return;
    }
    if (preg_match('#/(set|get)(/|$)#', $name)) return;

    $data = json_decode($payload, true);
    if (!is_array($data)) return;
    if (isset($byName[$name])) {
        handleState($byName[$name], $data, $name);
    }
    if (isset($sensorsByName[$name])) {
        zigbeeSensorReading(db(), $sensorsByName[$name], $data);
        // Awake right now: the moment to correct its report settings (at most every 5 minutes, until the device list
        // shows them right)
        if (!empty($sensorReportingFix[$name]) && time() - ($sensorFixSentAt[$name] ?? 0) > 300) {
            $sensorFixSentAt[$name] = time();
            zigbeeSensorSendReporting($name, $sensorReportingFix[$name]);
            $log->logInfoMsg("Zigbee sensor $name: report settings were off (" . implode(', ', $sensorReportingFix[$name]) . "): sent the right ones");
        }
    }
    $action = $data['action'] ?? '';
    if (is_string($action) && $action !== '') {
        handleAction($name, $action);
    }
}

$log->logInfoMsg("Starting Zigbee monitor");

while (true) {
    // mosquitto_sub prints one "topic<TAB>payload" line per message (Zigbee2MQTT payloads are single-line JSON)
    // Signed in as HomeIO (shared/mqtt.php homeioMqttCliEnv: the login comes from a file, not the command line)
    $cmd = sprintf('exec env ' . homeioMqttCliEnv() . 'mosquitto_sub -h %s -k 30 -t %s -F %s',
        escapeshellarg(MQTT_HOST), escapeshellarg(BASE_TOPIC . '/#'), escapeshellarg("%t\t%p"));
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        $log->logErrorMsg("Could not start mosquitto_sub");
        sleep(5);
        continue;
    }
    stream_set_blocking($pipes[2], false);
    $log->logInfoMsg("Subscribed to " . BASE_TOPIC . "/#");
    $startedAt = time();
    $buffer = '';
    while (true) {
        $read = [$pipes[1]];
        $write = $except = null;
        $ready = @stream_select($read, $write, $except, 1);
        if ($ready === false) break;
        if ($ready > 0) {
            $chunk = fread($pipes[1], 65536);
            if ($chunk === '' || $chunk === false) {
                if (feof($pipes[1])) break;
                continue;
            }
            $buffer .= $chunk;
            while (($nl = strpos($buffer, "\n")) !== false) {
                $line = rtrim(substr($buffer, 0, $nl), "\r");
                $buffer = substr($buffer, $nl + 1);
                $tab = strpos($line, "\t");
                if ($tab === false) continue;
                try {
                    handleMessage(substr($line, 0, $tab), substr($line, $tab + 1));
                } catch (PDOException $e) {
                    $pdo = null;
                    $log->logErrorMsg("Database: " . $e->getMessage());
                } catch (Throwable $e) {
                    $log->logErrorMsg("Handling message: " . $e->getMessage());
                }
            }
        }
        try {
            pollPower();
        } catch (Throwable $e) {
            $pdo = null;
            $log->logErrorMsg("Polling power readings: " . $e->getMessage());
        }
    }
    $err = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $log->logInfoMsg("mosquitto_sub exited ($code)" . ($err !== '' ? ": $err" : '') . "; reconnecting");
    sleep(time() - $startedAt > 30 ? 1 : 5);
}
