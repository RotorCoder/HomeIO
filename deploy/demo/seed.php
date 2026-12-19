<?php
// deploy/demo/seed.php - Fills the public demo's database (homeio_demo) with a made-up home: rooms, devices, groups,
// sensors with 30 days of history, a thermostat, a washer and dryer, a week of power readings, schedules, activity,
// users and a sign-in history (documentation-only IP addresses). Nothing here is real. Run by homeio-demo-reset
// (as the homeio-demo user) on a timer, so visitors always find it fresh:
//   php seed.php /var/www/html/homeio-demo/config/config.php
// It refuses to touch any database but the demo's.

$configFile = $argv[1] ?? '';
if (!is_file($configFile)) exit("usage: seed.php <demo config.php>\n");
require $configFile;
if (empty($config['demo']) || ($config['db_config']['dbname'] ?? '') !== 'homeio_demo') {
    exit("Refusing: that config isn't the demo's (demo => true, dbname homeio_demo)\n");
}
$db = $config['db_config'];
$pdo = new PDO("mysql:host={$db['host']};dbname={$db['dbname']};charset=utf8mb4", $db['user'], $db['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
mt_srand(20261219);  // the same home every time (the readings still follow the clock)

$now = time();
$at = fn($t) => date('Y-m-d H:i:s', $t);
$json = fn($v) => json_encode($v);

// ---- Sensors (Govee-style thermometers): [mac, name, room, base °F, swing, humidity]
$sensors = [
    ['0D:E0:00:00:00:01', 'Living Room', 3, 70, 1.5, 42],
    ['0D:E0:00:00:00:02', 'Kitchen', 4, 71, 2.5, 45],
    ['0D:E0:00:00:00:03', 'Bedroom', 5, 67, 1.5, 47],
    ['0D:E0:00:00:00:04', "Kids' Room", 6, 69, 1.5, 46],
    ['0D:E0:00:00:00:05', 'Office', 7, 68, 3, 40],
    ['0D:E0:00:00:00:06', 'Laundry', 8, 66, 2, 55],
    ['0D:E0:00:00:00:07', 'Garage', 9, 44, 6, 58],
    ['0D:E0:00:00:00:08', 'Outside', 10, 34, 9, 70],
];
// A reading at time t: a daily curve (coolest before dawn) plus a slow weather drift
$reading = function ($s, $t) {
    [, , , $base, $swing, $hum] = $s;
    $hour = (int)date('G', $t) + (int)date('i', $t) / 60;
    $day = sin(($hour - 9) / 24 * 2 * M_PI);
    $drift = sin($t / 86400 / 4.3 + ord($s[0][16])) * $swing * 0.6;
    return [(int)round($base + $day * $swing + $drift), (int)round($hum - $day * 4 + $drift)];
};

// ---- --tick (every 5 minutes, homeio-demo-tick): a new reading from every sensor, as if they were live, so they never
// look stale between resets. Nothing is wiped.
if (($argv[2] ?? '') === '--tick') {
    $add = $pdo->prepare("INSERT INTO thermometer_history (mac, name, rssi, temperature, humidity, battery, timestamp) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $set = $pdo->prepare("UPDATE thermometers SET temp = ?, humidity = ?, updated = ? WHERE mac = ?");
    foreach ($sensors as $s) {
        [$temp, $hum] = $reading($s, $now);
        $add->execute([$s[0], $s[1], -70 - mt_rand(0, 15), $temp, $hum, 80, $at($now)]);
        $set->execute([$temp, $hum, $at($now), $s[0]]);
    }
    $pdo->prepare("UPDATE sensi_thermostats SET updated = ? WHERE id = 'demo-thermostat'")->execute([$at($now)]);
    $pdo->prepare("REPLACE INTO settings (name, value) VALUES ('sensi_heartbeat', ?)")->execute([(string)$now]);  // connected
    require __DIR__ . '/../../shared/schema_cache.php';
    require __DIR__ . '/../../shared/sensor_history.php';
    refreshSensorSummary($pdo, $at($now - 1800));
    exit;
}

// ---- Start clean: every table empty (schema stays)
foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
    $pdo->exec("DELETE FROM `$table`");
}

// ---- Rooms (id 1 is the app's system default; real rooms start at 2)
$rooms = [
    2 => ['Favorites', 'fa-star', 1],
    3 => ['Living Room', 'fa-couch', 2],
    4 => ['Kitchen', 'fa-kitchen-set', 3],
    5 => ['Bedroom', 'fa-bed', 4],
    6 => ["Kids' Room", 'fa-child-reaching', 5],
    7 => ['Office', 'fa-computer', 6],
    8 => ['Laundry', 'fa-shirt', 7],
    9 => ['Garage', 'fa-warehouse', 8],
    10 => ['Outside', 'fa-tree', 9],
];

// ---- Devices: [id, brand, model, name, room, icon, supportCmds, on, brightness, extra]
$light = ['turn', 'brightness'];
$color = ['turn', 'brightness', 'color', 'colorTem'];
$plug = ['turn', 'power'];
$devices = [
    ['demo-lr-lamp', 'hue', 'sultan_bulb', 'Living Room - Lamp', 3, 'fa-lamp', $light, 1, 60],
    ['demo-lr-backlight', 'govee', 'H6099', 'Living Room - TV Backlight', 3, null, $color, 1, 40, ['light_color' => '#8b5cf6']],
    ['demo-lr-floor', 'hue', 'sultan_bulb', 'Floor Lamp', 3, 'fa-lamp-floor', $light, 0, 80],
    ['demo-tree', 'kasa', 'EP25', 'Christmas Tree', 3, 'fa-tree', $plug, 1, null, ['power' => 48]],
    ['demo-kit-pendant-1', 'hue', 'sultan_bulb', 'Kitchen Pendant 1', 4, 'fa-lightbulb', $light, 1, 100],
    ['demo-kit-pendant-2', 'hue', 'sultan_bulb', 'Kitchen Pendant 2', 4, 'fa-lightbulb', $light, 1, 100],
    ['demo-coffee', 'kasa', 'EP25', 'Coffee Maker', 4, 'fa-mug-hot', $plug, 0, null, ['power' => 0]],
    ['demo-bed-lamp-1', 'hue', 'sultan_bulb', 'Bedside Lamp Left', 5, 'fa-lamp', $light, 0, 30],
    ['demo-bed-lamp-2', 'hue', 'sultan_bulb', 'Bedside Lamp Right', 5, 'fa-lamp', $light, 0, 30],
    ['demo-bed-fan', 'kasa', 'EP25', 'Bedroom - Fan', 5, 'fa-fan', $plug, 1, null, ['power' => 34, 'spin_when_on' => 1]],
    ['demo-kids-night', 'govee', 'H6008', 'Night Light', 6, 'fa-moon', $color, 1, 15, ['light_color' => '#f59e0b']],
    ['demo-kids-light', 'hue', 'sultan_bulb', "Kids' Room - Light", 6, 'fa-lightbulb', $light, 0, 70],
    ['demo-office-light', 'hue', 'sultan_bulb', 'Office - Light', 7, 'fa-lightbulb', $light, 1, 90],
    ['demo-desk-lamp', 'govee', 'H6008', 'Desk Lamp', 7, 'fa-lamp-desk', $color, 1, 70, ['light_color' => '#22d3ee']],
    ['demo-heater', 'kasa', 'EP25', 'Space Heater', 7, 'fa-fire', $plug, 0, null, ['power' => 0]],
    ['demo-washer', 'kasa', 'EP25', 'Washer', 8, 'fa-shirt', $plug, 1, null, ['power' => 0, 'appliance_type' => 'washer', 'appliance_state' => 'idle']],
    ['demo-dryer', 'kasa', 'EP25', 'Dryer', 8, 'fa-wind', $plug, 1, null, ['power' => 0, 'appliance_type' => 'dryer', 'appliance_state' => 'idle']],
    ['demo-garage-light', 'zigbee', 'SP 244', 'Garage - Light', 9, 'fa-lightbulb', ['turn', 'power'], 0, null, ['power' => 0]],
    ['demo-freezer', 'kasa', 'EP25', 'Freezer', 9, 'fa-snowflake', $plug, 1, null, ['power' => 92]],
    ['demo-porch', 'hue', 'sultan_bulb', 'Porch Light', 10, 'fa-lightbulb', $light, 1, 100],
    ['demo-string', 'kasa', 'EP25', 'String Lights', 10, 'fa-star', $plug, 1, null, ['power' => 18]],
];
$insertDevice = $pdo->prepare("INSERT INTO devices (device, brand, model, device_name, icon, controllable, retrievable, show_in_room,
    supportCmds, online, powerState, brightness, preferredPowerState, preferredBrightness, low, medium, high, power, voltage,
    power_updated, light_color, spin_when_on, appliance_type, appliance_state, appliance_since, show_power, added, updated)
    VALUES (?, ?, ?, ?, ?, 1, 1, 1, ?, 1, ?, ?, ?, ?, 10, 50, 100, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
$roomDevices = array_fill_keys(array_keys($rooms), []);
foreach ($devices as $d) {
    [$id, $brand, $model, $name, $room, $icon, $cmds, $on, $bright] = $d;
    $x = $d[9] ?? [];
    $state = $on ? 'on' : 'off';
    $measures = in_array('power', $cmds, true);
    $insertDevice->execute([$id, $brand, $model, $name, $icon, $json($cmds), $state, $bright, $state, $bright,
        $measures ? ($x['power'] ?? 0) : null, $measures ? 121.8 : null, $measures ? $at($now) : null,
        $x['light_color'] ?? null, $x['spin_when_on'] ?? null, $x['appliance_type'] ?? null, $x['appliance_state'] ?? null,
        isset($x['appliance_type']) ? $at($now - 5400) : null, $measures ? 1 : 0, $at($now - 90 * 86400), $at($now)]);
    $roomDevices[$room][] = $id;
}

// ---- Groups
$groups = [
    [1, 'Bedroom - Lamps', 'fa-lamps-bedside', [5], ['demo-bed-lamp-1', 'demo-bed-lamp-2']],
    [2, 'Kitchen - Pendants', 'fa-lights-holiday', [4, 2], ['demo-kit-pendant-1', 'demo-kit-pendant-2']],
];
$insertGroup = $pdo->prepare("INSERT INTO device_groups (id, name, tab_order, rooms, model, devices, icon) VALUES (?, ?, ?, ?, 'light', ?, ?)");
foreach ($groups as $i => [$id, $name, $icon, $groupRooms, $members]) {
    $insertGroup->execute([$id, $name, $i + 1, $json($groupRooms), $json($members), $icon]);
}

$insertSensor = $pdo->prepare("INSERT INTO thermometers (mac, model, name, display_name, room, rooms, rssi, temp, humidity, battery, added, updated)
    VALUES (?, 'GVH5075', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
$insertHistory = $pdo->prepare("INSERT INTO thermometer_history (mac, name, rssi, temperature, humidity, battery, timestamp) VALUES (?, ?, ?, ?, ?, ?, ?)");
$pdo->beginTransaction();
foreach ($sensors as $s) {
    [$mac, $name, $room] = $s;
    for ($t = $now - 30 * 86400; $t <= $now; $t += 600) {  // every 10 minutes for 30 days
        [$temp, $hum] = $reading($s, $t);
        $insertHistory->execute([$mac, $name, -70 - mt_rand(0, 15), $temp, $hum, 80, $at($t)]);
    }
    [$temp, $hum] = $reading($s, $now);
    $insertSensor->execute([$mac, $name, $name, $room, $json([$room]), -72, $temp, $hum, 80, $at($now - 60 * 86400), $at($now)]);
    $roomDevices[$room][] = $mac;
}
$pdo->commit();
require __DIR__ . '/../../shared/schema_cache.php';
require __DIR__ . '/../../shared/sensor_history.php';
ensureSensorSummary($pdo);
rebuildSensorSummary($pdo);

// ---- Thermostat (a Sensi-style one, read-only in the demo)
$pdo->prepare("INSERT INTO sensi_thermostats (id, name, model, temp, humidity, scale, mode, heat_set, cool_set, fan, running, online, rooms, sensor_rooms, updated)
               VALUES ('demo-thermostat', 'Thermostat', 'Demo Thermostat', 69.5, 44, 'F', 'heat', 69, 76, 'auto', 'heat', 1, ?, ?, ?)")
    ->execute([$json([2, 3]), $json([3]), $at($now)]);  // its rooms are its own column, not the rooms' device lists

// ---- Rooms, with what's on each tab (Favorites: a few of everything)
$roomDevices[2] = array_merge($roomDevices[2], ['demo-lr-backlight', 'demo-tree', 'demo-porch', 'demo-washer', 'demo-dryer']);
$insertRoom = $pdo->prepare("INSERT INTO rooms (id, room_name, tab_order, icon, devices, tab_icon) VALUES (?, ?, ?, ?, ?, 1)");
foreach ($rooms as $id => [$name, $icon, $order]) {
    $insertRoom->execute([$id, $name, $order, $icon, $json(array_values(array_unique($roomDevices[$id])))]);
}

// ---- Power: a week of readings every 5 minutes for the plugs that measure it
$insertPower = $pdo->prepare("INSERT INTO device_power_log (device, recorded_at, power, voltage, frequency, energy_today) VALUES (?, ?, ?, ?, 60, ?)");
$profiles = [
    'demo-tree' => fn($h) => $h >= 16 && $h < 23 ? 48 : 0,
    'demo-coffee' => fn($h) => $h >= 6.5 && $h < 7 ? 850 : 1,
    'demo-bed-fan' => fn($h) => $h >= 22 || $h < 7 ? 34 : 0,
    'demo-heater' => fn($h) => $h >= 8 && $h < 12 ? (fmod($h, 0.5) < 0.3 ? 1450 : 0) : 0,
    'demo-freezer' => fn($h) => fmod($h, 1) < 0.35 ? 92 : 2,
    'demo-string' => fn($h) => $h >= 17 && $h < 23 ? 18 : 0,
    'demo-washer' => fn($h) => 0,
    'demo-dryer' => fn($h) => 0,
    'demo-garage-light' => fn($h) => 0,
];
$pdo->beginTransaction();
foreach ($profiles as $device => $watts) {
    $energy = 0; $day = null;
    for ($t = $now - 7 * 86400; $t <= $now; $t += 300) {
        if (date('Y-m-d', $t) !== $day) { $day = date('Y-m-d', $t); $energy = 0; }
        $h = (int)date('G', $t) + (int)date('i', $t) / 60;
        $w = $watts($h) * (0.95 + mt_rand(0, 10) / 100);
        $energy += $w * 300 / 3600 / 1000;
        $insertPower->execute([$device, $at($t), round($w, 1), 121 + mt_rand(0, 20) / 10, round($energy, 3)]);
    }
}
$pdo->commit();

// ---- Laundry: loads over the past week (the washer, then the dryer an hour later)
$insertCycle = $pdo->prepare("INSERT INTO appliance_cycles (device, started_at, ended_at, peak_power, energy_kwh) VALUES (?, ?, ?, ?, ?)");
foreach ([6, 4, 2, 1] as $daysAgo) {
    $start = strtotime(date('Y-m-d 10:15', $now - $daysAgo * 86400));
    $insertCycle->execute(['demo-washer', $at($start), $at($start + 52 * 60), 512, 0.21]);
    $insertCycle->execute(['demo-dryer', $at($start + 60 * 60), $at($start + 125 * 60), 705, 0.31]);
}

// ---- Schedules (Automations)
$insertSchedule = $pdo->prepare("INSERT INTO device_schedules (target_type, target_id, action, trigger_type, run_time, offset_minutes, days, enabled, created_by)
    VALUES (?, ?, ?, ?, ?, ?, ?, 1, 'Alex')");
foreach ([
    ['device', 'demo-porch', 'on', 'sunset', '00:00', 0, '0,1,2,3,4,5,6'],
    ['device', 'demo-porch', 'off', 'time', '23:30', 0, '0,1,2,3,4,5,6'],
    ['device', 'demo-string', 'on', 'sunset', '00:00', 15, '0,1,2,3,4,5,6'],
    ['device', 'demo-tree', 'on', 'time', '16:00', 0, '0,1,2,3,4,5,6'],
    ['device', 'demo-tree', 'off', 'time', '23:00', 0, '0,1,2,3,4,5,6'],
    ['device', 'demo-coffee', 'on', 'time', '06:30', 0, '1,2,3,4,5'],
    ['group', '1', 'off', 'time', '23:45', 0, '0,1,2,3,4,5,6'],
] as $s) $insertSchedule->execute($s);

// ---- Users (all made up). The demo account is the one visitors use: it sees the admin menus read-only.
$insertUser = $pdo->prepare("INSERT INTO users (id, username, password, is_admin, rooms, temp_unit, last_login, totp_enabled) VALUES (?, ?, ?, ?, ?, NULL, ?, ?)");
$nobody = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);  // no one can sign in with these passwords
$insertUser->execute([1, 'Alex', $nobody, 1, null, $at($now - 3600), 1]);
$insertUser->execute([2, 'Sam', $nobody, 0, $json([3, 6]), $at($now - 86400), 0]);
$insertUser->execute([3, 'demo', $nobody, 0, null, null, 0]);

// ---- Sign-in history (RFC 5737 documentation addresses only)
$insertLogin = $pdo->prepare("INSERT INTO login_history (username, ip_address, result, user_agent, attempted_at) VALUES (?, ?, ?, ?, ?)");
foreach ([
    ['Alex', '198.51.100.24', 'passkey', 3600], ['Sam', '198.51.100.31', 'success', 86400],
    ['admin', '203.0.113.77', 'unknown_user', 2 * 86400], ['admin', '203.0.113.77', 'unknown_user', 2 * 86400 - 20],
    ['Alex', '198.51.100.24', 'password_ok', 3 * 86400], ['Alex', '198.51.100.24', 'success', 3 * 86400 - 30],
    ['Sam', '192.0.2.10', 'bad_password', 4 * 86400], ['Alex', '198.51.100.24', 'reauth', 3500],
] as [$user, $ip, $result, $ago]) {
    $insertLogin->execute([$user, $ip, $result, 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X)', $at($now - $ago)]);
}

// ---- Activity (Configuration > Activity, the device history)
$insertActivity = $pdo->prepare("INSERT INTO activity_log (created_at, source_type, source_name, target_type, target_id, target_name, command) VALUES (?, ?, ?, ?, ?, ?, ?)");
foreach ([
    [600, 'user', 'Alex', 'device', 'demo-lr-backlight', 'Living Room - TV Backlight', ['name' => 'turn', 'value' => 'on']],
    [1800, 'auto', 'Schedule', 'device', 'demo-porch', 'Porch Light', ['name' => 'turn', 'value' => 'on']],
    [3600, 'user', 'Sam', 'device', 'demo-kids-night', 'Night Light', ['name' => 'brightness', 'value' => 15]],
    [7200, 'auto', 'Washer', 'device', 'demo-washer', 'Washer', ['name' => 'cycle', 'value' => 'started']],
    [9000, 'auto', 'Schedule', 'device', 'demo-tree', 'Christmas Tree', ['name' => 'turn', 'value' => 'on']],
] as [$ago, $type, $name, $target, $id, $targetName, $cmd]) {
    $insertActivity->execute([$at($now - $ago), $type, $name, $target, $id, $targetName, $json($cmd)]);
}

// ---- Settings: House Map positions (percent of the plan), laundry card, electricity rate
$settings = [
    'house_map_layout' => [
        '0D:E0:00:00:00:01' => ['x' => 33, 'y' => 66, 'floor' => 'main'], '0D:E0:00:00:00:02' => ['x' => 41, 'y' => 26, 'floor' => 'main'],
        '0D:E0:00:00:00:03' => ['x' => 86, 'y' => 26, 'floor' => 'main'], '0D:E0:00:00:00:04' => ['x' => 86, 'y' => 66, 'floor' => 'main'],
        '0D:E0:00:00:00:05' => ['x' => 66, 'y' => 26, 'floor' => 'main'], '0D:E0:00:00:00:06' => ['x' => 66, 'y' => 84, 'floor' => 'main'],
        '0D:E0:00:00:00:07' => ['x' => 14, 'y' => 68, 'floor' => 'main'], '0D:E0:00:00:00:08' => ['x' => 13, 'y' => 26, 'floor' => 'main'],
        'thermostat:demo-thermostat' => ['x' => 48, 'y' => 47, 'floor' => 'main'],
    ],
    'house_map_devices' => [
        'demo-lr-backlight' => ['x' => 45, 'y' => 62, 'floor' => 'main'], 'demo-tree' => ['x' => 33, 'y' => 82, 'floor' => 'main'],
        'demo-lr-lamp' => ['x' => 33, 'y' => 72, 'floor' => 'main'], 'group:2' => ['x' => 41, 'y' => 14, 'floor' => 'main'],
        'group:1' => ['x' => 86, 'y' => 40, 'floor' => 'main'], 'demo-kids-night' => ['x' => 86, 'y' => 80, 'floor' => 'main'],
        'demo-desk-lamp' => ['x' => 66, 'y' => 12, 'floor' => 'main'], 'demo-washer' => ['x' => 66, 'y' => 72, 'floor' => 'main'],
        'demo-dryer' => ['x' => 66, 'y' => 90, 'floor' => 'main'], 'demo-freezer' => ['x' => 14, 'y' => 84, 'floor' => 'main'],
        'demo-porch' => ['x' => 13, 'y' => 40, 'floor' => 'main'],
    ],
    'house_map_cameras' => (object)[],
    'laundry_card' => ['washer' => 'demo-washer', 'dryer' => 'demo-dryer', 'rooms' => [2, 8]],
    'electricity_rate' => 0.15,
    'camera_rooms' => (object)[],
    'sensi_heartbeat' => $now,  // the thermostat counts as connected (api/sensi.php); --tick keeps it fresh
];
$insertSetting = $pdo->prepare("INSERT INTO settings (name, value) VALUES (?, ?)");
foreach ($settings as $name => $value) $insertSetting->execute([$name, $json($value)]);

echo "Demo seeded: " . count($devices) . " devices, " . count($sensors) . " sensors, " . count($rooms) . " rooms\n";
