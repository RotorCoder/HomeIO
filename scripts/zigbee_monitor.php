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

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

const HOLD_OFFSET = 10;
const MQTT_HOST = '127.0.0.1';
const BASE_TOPIC = 'zigbee2mqtt';
const POWER_POLL_SECONDS = 30;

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
$byName = [];       // Zigbee2MQTT name => ['ieee', 'device', 'power' => bool]
$lastPower = [];    // device id => [unix time saved, watts, volts, kWh today]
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

// Zigbee2MQTT's device list: add new switchable devices, refresh names and abilities, rebuild the name map
function handleDeviceList($list) {
    global $byName, $log;
    $pdo = db();
    $known = [];
    foreach ($pdo->query("SELECT ieee, device FROM zigbee_devices") as $row) $known[$row['ieee']] = $row['device'];

    $map = [];
    foreach ($list as $dev) {
        if (($dev['type'] ?? '') === 'Coordinator' || empty($dev['definition'])) continue;
        $features = exposedFeatures($dev['definition']['exposes'] ?? []);
        $switchable = isset($features['state']) && (($features['state']['access'] ?? 0) & 2);
        if (!$switchable) continue;  // remotes and sensors aren't devices to switch

        $ieee = $dev['ieee_address'];
        $name = $dev['friendly_name'];
        $measures = isset($features['power']);
        $cmds = array_values(array_filter(['turn', isset($features['brightness']) ? 'brightness' : null, $measures ? 'power' : null]));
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
        $map[$name] = ['ieee' => $ieee, 'device' => $known[$ieee], 'power' => $measures];
    }
    if (array_keys($map) !== array_keys($byName)) {
        $log->logInfoMsg("Zigbee devices: " . (implode(', ', array_keys($map)) ?: 'none'));
    }
    $byName = $map;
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

function savePower($id, $watts, $volts, $energy) {
    global $lastPower;
    recordPowerReading(db(), $id, $watts, $volts, $energy);
    $lastPower[$id] = [time(), $watts, $volts, $energy];
}

function handleState($dev, $data) {
    global $lastPower;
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
    $pdo->prepare("UPDATE devices SET " . implode(', ', $sets) . " WHERE device = ?")->execute($args);

    $off = ($data['state'] ?? null) === 'OFF';
    if ($dev['power'] && (isset($data['power']) || isset($data['energy']) || $off)) {
        $prev = $lastPower[$id] ?? [0, null, null, null];
        $watts = isset($data['power']) && is_numeric($data['power']) ? (float)$data['power'] : $prev[1];
        if ($off) $watts = 0.0;  // switched off it draws nothing (the power beside it may be a stale value)
        $volts = isset($data['voltage']) && is_numeric($data['voltage']) ? (float)$data['voltage'] : $prev[2];
        $energy = isset($data['energy']) && is_numeric($data['energy']) ? energyToday($dev['ieee'], (float)$data['energy']) : $prev[3];
        if ($watts !== null) savePower($id, $watts, $volts, $energy);
    }
}

function handleAvailability($dev, $payload) {
    global $lastPower;
    $data = json_decode($payload, true);
    $state = is_array($data) ? ($data['state'] ?? '') : trim($payload);
    $online = $state === 'online';
    db()->prepare("UPDATE devices SET online = ? WHERE device = ?")->execute([$online ? 1 : 0, $dev['device']]);
    if (!$online) unset($lastPower[$dev['device']]);
}

// Ask every power plug for a fresh reading (its answer comes back as a state message), so the history and appliances
// see real readings even from a plug that has stopped reporting on its own
$lastPoll = 0;
function pollPower() {
    global $byName, $lastPoll;
    if (time() - $lastPoll < POWER_POLL_SECONDS) return;
    $lastPoll = time();
    foreach ($byName as $name => $dev) {
        if (!$dev['power']) continue;
        exec(sprintf('mosquitto_pub -h %s -t %s -m %s 2>/dev/null', escapeshellarg(MQTT_HOST),
            escapeshellarg(BASE_TOPIC . '/' . $name . '/get'),
            escapeshellarg(json_encode(['state' => '', 'power' => '', 'voltage' => '', 'energy' => '']))));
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
    global $byName;
    $prefix = BASE_TOPIC . '/';
    if (strncmp($topic, $prefix, strlen($prefix)) !== 0) return;
    $name = substr($topic, strlen($prefix));

    if ($name === 'bridge/devices') {
        $list = json_decode($payload, true);
        if (is_array($list)) handleDeviceList($list);
        return;
    }
    if ($name === 'bridge' || strncmp($name, 'bridge/', 7) === 0) return;

    if (substr($name, -13) === '/availability') {
        $device = substr($name, 0, -13);
        if (isset($byName[$device])) handleAvailability($byName[$device], $payload);
        return;
    }
    if (preg_match('#/(set|get)(/|$)#', $name)) return;

    $data = json_decode($payload, true);
    if (!is_array($data)) return;
    if (isset($byName[$name])) {
        handleState($byName[$name], $data);
    }
    $action = $data['action'] ?? '';
    if (is_string($action) && $action !== '') {
        handleAction($name, $action);
    }
}

$log->logInfoMsg("Starting Zigbee monitor");

while (true) {
    // mosquitto_sub prints one "topic<TAB>payload" line per message (Zigbee2MQTT payloads are single-line JSON)
    $cmd = sprintf('exec mosquitto_sub -h %s -k 30 -t %s -F %s',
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
        $ready = @stream_select($read, $write, $except, 5);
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
