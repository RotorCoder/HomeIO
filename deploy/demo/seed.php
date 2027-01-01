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
    ['0D:E0:00:00:00:09', 'Basement', 11, 63, 1, 52],
];
// Smooth pseudo-random wiggle for a sensor: values at fixed knots ($step seconds apart, from a hash, so the same time
// always gives the same value), eased between. -1..1.
$wiggle = function ($key, $t, $step) {
    $k = (int)floor($t / $step);
    $at = fn($i) => (crc32("$key|$step|$i") % 2001) / 1000 - 1;
    $f = ($t - $k * $step) / $step;
    $f = (1 - cos($f * M_PI)) / 2;
    return $at($k) * (1 - $f) + $at($k + 1) * $f;
};
// A reading at time t, like a real room: a daily curve (coolest before dawn), weather fronts over a few days, smaller
// swings within a day, and humidity moving against the temperature; the battery runs down slowly, the signal wavers
$reading = function ($s, $t) use ($wiggle) {
    [$mac, , , $base, $swing, $hum] = $s;
    $hour = (int)date('G', $t) + (int)date('i', $t) / 60;
    $day = sin(($hour - 9) / 24 * 2 * M_PI);
    $front = $wiggle($mac, $t, 3 * 86400) * ($swing * 0.9 + 1);   // a cold snap or a mild spell
    $short = $wiggle($mac, $t, 5 * 3600) * ($swing * 0.35 + 0.5); // the sun out, a door left open, cooking
    $temp = $base + $day * $swing + $front + $short;
    $humidity = $hum - $day * 3 - $front * 1.5 + $wiggle("$mac-h", $t, 8 * 3600) * 4;
    $battery = (int)round(99 - (crc32($mac) % 30) - (time() - $t < 0 ? 0 : (30 * 86400 - min(30 * 86400, time() - $t)) / 86400 * 0.25));
    $rssi = (int)round(-74 - (crc32($mac) % 10) + $wiggle("$mac-s", $t, 1800) * 5);
    return [round($temp, 1), (int)round(max(15, min(95, $humidity))), $battery, $rssi];
};

// The thermostat at time t: 69° by day, set back to 66° at night, the furnace cycling about half a degree either side
$thermostatAt = function ($t) {
    $hour = (int)date('G', $t);
    $set = $hour >= 6 && $hour < 22 ? 69 : 66;
    $phase = sin($t / 2400);  // a heating cycle about every 2.5 hours
    return ['temp' => round($set + 0.6 * $phase + 0.3, 1), 'humidity' => (int)round(44 + 2 * sin($t / 86400 * 2 * M_PI)),
            'set' => $set, 'heating' => $phase < -0.2 ? 1 : 0];
};
$addThermostatHistory = function ($t) use ($pdo, $thermostatAt, $at) {
    static $stmt = null;
    $stmt = $stmt ?: $pdo->prepare("INSERT INTO sensi_history (thermostat_id, recorded_at, temp, humidity, mode, set_temp, heat_set, cool_set,
        fan_mode, heat_demand, aux_demand, cool_demand, fan_demand, hold, online) VALUES ('demo-thermostat', ?, ?, ?, 'heat', ?, ?, 76, 'auto', ?, 0, 0, ?, 'off', 1)");
    $r = $thermostatAt($t);
    $stmt->execute([$at($t), $r['temp'], $r['humidity'], $r['set'], $r['set'], $r['heating'] ? 100 : 0, $r['heating'] ? 100 : 0]);
    return $r;
};

// ---- --tick (every 5 minutes, homeio-demo-tick): a new reading from every sensor, as if they were live, so they never
// look stale between resets. Nothing is wiped.
if (($argv[2] ?? '') === '--tick') {
    $add = $pdo->prepare("INSERT INTO thermometer_history (mac, name, rssi, temperature, humidity, battery, timestamp) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $set = $pdo->prepare("UPDATE thermometers SET temp = ?, humidity = ?, battery = ?, rssi = ?, updated = ? WHERE mac = ?");
    foreach ($sensors as $s) {
        [$temp, $hum, $battery, $rssi] = $reading($s, $now);
        $add->execute([$s[0], $s[1], $rssi, $temp, $hum, $battery, $at($now)]);
        $set->execute([$temp, $hum, $battery, $rssi, $at($now), $s[0]]);
    }
    $r = $addThermostatHistory($now);
    $pdo->prepare("UPDATE sensi_thermostats SET temp = ?, humidity = ?, heat_set = ?, running = ?, updated = ? WHERE id = 'demo-thermostat'")
        ->execute([$r['temp'], $r['humidity'], $r['set'], $r['heating'] ? 'heat' : 'off', $at($now)]);
    $pdo->prepare("REPLACE INTO settings (name, value) VALUES ('sensi_heartbeat', ?)")->execute([(string)$now]);  // connected
    // The washer and dryer stay 27 minutes into their loads (the demo shows them mid-load, not finishing)
    $pdo->prepare("UPDATE appliance_cycles SET started_at = ? WHERE ended_at IS NULL AND device IN ('demo-washer', 'demo-dryer')")->execute([$at($now - 27 * 60)]);
    $pdo->prepare("UPDATE devices SET appliance_since = ?, appliance_last_active = ?, appliance_last_on = ?, power_updated = ?
                   WHERE device IN ('demo-washer', 'demo-dryer') AND appliance_state = 'running'")->execute([$at($now - 27 * 60), $at($now), $at($now), $at($now)]);
    require __DIR__ . '/../../shared/schema_cache.php';
    require __DIR__ . '/../../shared/sensor_history.php';
    refreshSensorSummary($pdo, $at($now - 1800));
    exit;
}

// ---- Start clean: every table empty (schema stays) - except who visited (shared/demo_visits.php), which the real
// HomeIO shows in Users > Demo visitors
foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
    if ($table === 'demo_visits') continue;
    $pdo->exec("DELETE FROM `$table`");
}

// ---- Rooms (id 1 is the app's system default; real rooms start at 2)
$rooms = [
    2 => ['Favorites', 'fa-star', 1],
    3 => ['Living Room', 'fa-couch', 2],
    5 => ['Bedroom', 'fa-bed', 3],
    6 => ["Kids' Room", 'fa-child-reaching', 4],
    11 => ['Basement', 'fa-stairs', 5],
    10 => ['Outside', 'fa-tree', 6],
];

// ---- Devices: [id, brand, model, name, room, icon, supportCmds, on, brightness, extra]
$light = ['turn', 'brightness'];
$color = ['turn', 'brightness', 'color', 'colorTem'];
$plug = ['turn', 'power'];
// A few of each kind, each card on one tab only. The washer and dryer are in no room's list: they show as the one
// laundry card (settings laundry_card, Favorites); the two living room lamps only as their group's card.
$devices = [
    // Favorites (+ the thermostat, the washer & dryer and the Backyard camera)
    ['demo-lr-backlight', 'govee', 'H6099', 'TV Backlight', 2, null, $color, 1, 40, ['light_color' => '#8b5cf6']],
    ['demo-tree', 'kasa', 'EP25', 'Christmas Tree', 2, 'fa-tree', $plug, 1, null, ['power' => 48]],
    // Living Room: its lights as a group (the two lamps have no cards of their own), a fireplace, a sound bar
    ['demo-lr-lamp', 'hue', 'sultan_bulb', 'Lamp', null, 'fa-lamp', $light, 1, 60],
    ['demo-lr-floor', 'hue', 'sultan_bulb', 'Floor Lamp', null, 'fa-lamp-floor', $light, 1, 60],
    ['demo-fireplace', 'kasa', 'EP25', 'Electric Fireplace', 3, 'fa-fire', $plug, 1, null, ['power' => 1380]],
    ['demo-soundbar', 'kasa', 'EP25', 'Sound Bar', 3, 'fa-volume-high', $plug, 1, null, ['power' => 14]],
    // Bedroom
    ['demo-bed-lamp', 'hue', 'sultan_bulb', 'Bedside Lamp', 5, 'fa-lamp', $light, 0, 30],
    ['demo-bed-fan', 'kasa', 'EP25', 'Ceiling Fan', 5, 'fa-fan', $plug, 1, null, ['power' => 32, 'spin_when_on' => 1]],
    ['demo-humidifier', 'kasa', 'EP25', 'Humidifier', 5, 'fa-droplet', $plug, 0, null, ['power' => 0]],
    // Kids' Room
    ['demo-kids-night', 'govee', 'H6008', 'Night Light', 6, 'fa-moon', $color, 1, 15, ['light_color' => '#f59e0b']],
    ['demo-kids-stars', 'govee', 'H6008', 'Star Projector', 6, 'fa-star', $color, 1, 50, ['light_color' => '#6366f1']],
    ['demo-kids-light', 'hue', 'sultan_bulb', "Kids' Room Light", 6, 'fa-lightbulb', $light, 0, 70],
    // Basement
    ['demo-sump', 'kasa', 'EP25', 'Sump Pump', 11, 'fa-sump-pump', $plug, 1, null, ['power' => 0, 'appliance_type' => 'pump', 'appliance_state' => 'idle', 'show_power' => 0]],
    ['demo-dehumidifier', 'kasa', 'EP25', 'Dehumidifier', 11, 'fa-wind', $plug, 1, null, ['power' => 285]],
    ['demo-basement-light', 'hue', 'sultan_bulb', 'Basement Light', 11, 'fa-lightbulb', $light, 0, 100],
    // Outside (+ the Garden camera)
    ['demo-porch', 'hue', 'sultan_bulb', 'Porch Light', 10, 'fa-lightbulb', $light, 1, 100],
    ['demo-string', 'kasa', 'EP25', 'String Lights', 10, 'fa-lights-holiday', $plug, 1, null, ['power' => 18]],
    // The washer and dryer: only on the Washer & Dryer card (Favorites)
    ['demo-washer', 'kasa', 'EP25', 'Washer', null, 'fa-shirt', $plug, 1, null, ['power' => 0, 'appliance_type' => 'washer', 'appliance_state' => 'idle', 'show_power' => 0]],
    ['demo-dryer', 'kasa', 'EP25', 'Dryer', null, 'fa-wind', $plug, 1, null, ['power' => 0, 'appliance_type' => 'dryer', 'appliance_state' => 'idle', 'show_power' => 0]],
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
        isset($x['appliance_type']) ? $at($now - 5400) : null, $measures ? ($x['show_power'] ?? 1) : 0, $at($now - 90 * 86400), $at($now)]);
    if ($room !== null) $roomDevices[$room][] = $id;
}

// ---- A light group: the living room's two lamps, switched as one card
$pdo->prepare("INSERT INTO device_groups (id, name, tab_order, rooms, model, devices, icon) VALUES (1, 'Living Room Lights', 1, ?, 'light', ?, 'fa-lightbulb')")
    ->execute([$json([3]), $json(['demo-lr-lamp', 'demo-lr-floor'])]);

$insertSensor = $pdo->prepare("INSERT INTO thermometers (mac, model, name, display_name, room, rooms, rssi, temp, humidity, battery, added, updated)
    VALUES (?, 'GVH5075', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
$insertHistory = $pdo->prepare("INSERT INTO thermometer_history (mac, name, rssi, temperature, humidity, battery, timestamp) VALUES (?, ?, ?, ?, ?, ?, ?)");
$pdo->beginTransaction();
foreach ($sensors as $s) {
    [$mac, $name, $room] = $s;
    for ($t = $now - 30 * 86400; $t <= $now; $t += 600) {  // every 10 minutes for 30 days
        [$temp, $hum, $battery, $rssi] = $reading($s, $t);
        $insertHistory->execute([$mac, $name, $rssi, $temp, $hum, $battery, $at($t)]);
    }
    [$temp, $hum, $battery, $rssi] = $reading($s, $now);
    $tab = isset($rooms[$room]) ? $room : null;  // the Kitchen and Garage have no tab: on the House Map only
    $insertSensor->execute([$mac, $name, $name, $tab, $json($tab ? [$tab] : []), $rssi, $temp, $hum, $battery, $at($now - 60 * 86400), $at($now)]);
    if ($tab) $roomDevices[$tab][] = $mac;
}
$pdo->commit();
require __DIR__ . '/../../shared/schema_cache.php';
require __DIR__ . '/../../shared/sensor_history.php';
ensureSensorSummary($pdo);
rebuildSensorSummary($pdo);

// ---- Thermostat (a Sensi-style one, read-only in the demo)
$pdo->prepare("INSERT INTO sensi_thermostats (id, name, model, temp, humidity, scale, mode, heat_set, cool_set, fan, running, online, rooms, sensor_rooms, updated)
               VALUES ('demo-thermostat', 'Thermostat', 'Demo Thermostat', 69.5, 44, 'F', 'heat', 69, 76, 'auto', 'heat', 1, ?, ?, ?)")
    ->execute([$json([2]), $json([]), $at($now)]);  // no room's header shows it: one sensor per room  // its rooms are its own column, not the rooms' device lists
// ...and its history (the thermostat's chart): every 5 minutes for 30 days
$pdo->beginTransaction();
for ($t = $now - 30 * 86400; $t <= $now; $t += 300) $r = $addThermostatHistory($t);
$pdo->commit();
$pdo->prepare("UPDATE sensi_thermostats SET temp = ?, humidity = ?, heat_set = ?, running = ? WHERE id = 'demo-thermostat'")
    ->execute([$r['temp'], $r['humidity'], $r['set'], $r['heating'] ? 'heat' : 'off']);

// ---- Rooms, with what's on each tab (Favorites: a few of everything)
// Favorites' cards in this order: the thermostat on top, the washer & dryer below it, then its devices
$cardOrder = [2 => ['d:thermostat-demo-thermostat', 'd:scene-card-1', 'd:laundry-card', 'd:camera-backyard', 'd:demo-lr-backlight', 'd:demo-tree']];
$insertRoom = $pdo->prepare("INSERT INTO rooms (id, room_name, tab_order, icon, devices, card_order, tab_icon) VALUES (?, ?, ?, ?, ?, ?, 1)");
foreach ($rooms as $id => [$name, $icon, $order]) {
    $insertRoom->execute([$id, $name, $order, $icon, $json(array_values(array_unique($roomDevices[$id]))),
        isset($cardOrder[$id]) ? $json($cardOrder[$id]) : null]);
}

// ---- Power: a week of readings every 5 minutes for the plugs that measure it
$insertPower = $pdo->prepare("INSERT INTO device_power_log (device, recorded_at, power, voltage, frequency, energy_today) VALUES (?, ?, ?, ?, 60, ?)");
$profiles = [
    'demo-tree' => fn($h) => $h >= 16 && $h < 23 ? 48 : 0,
    'demo-fireplace' => fn($h) => $h >= 17 && $h < 22 ? 1380 : 0,
    'demo-soundbar' => fn($h) => $h >= 18 && $h < 23 ? 14 : 2,
    'demo-bed-fan' => fn($h) => $h >= 22 || $h < 7 ? 32 : 0,
    'demo-humidifier' => fn($h) => $h >= 21 || $h < 6 ? 28 : 0,
    'demo-dehumidifier' => fn($h) => fmod($h, 3) < 1.5 ? 285 : 3,
    'demo-string' => fn($h) => $h >= 17 && $h < 23 ? 18 : 0,
    'demo-washer' => fn($h) => 0,
    'demo-dryer' => fn($h) => 0,
    'demo-sump' => fn($h) => 0,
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
// ...and now: both running, started 27 minutes ago (--tick keeps it at that)
$insertCycle->execute(['demo-washer', $at($now - 27 * 60), null, 520, 0.11]);
$insertCycle->execute(['demo-dryer', $at($now - 27 * 60), null, 705, 0.3]);
$pdo->prepare("UPDATE devices SET appliance_state = 'running', appliance_since = ?, appliance_last_active = ?, appliance_last_on = ?,
               power = ?, power_updated = ? WHERE device = ?")
    ->execute([$at($now - 27 * 60), $at($now), $at($now), 480, $at($now), 'demo-washer']);
$pdo->prepare("UPDATE devices SET appliance_state = 'running', appliance_since = ?, appliance_last_active = ?, appliance_last_on = ?,
               power = ?, power_updated = ? WHERE device = ?")
    ->execute([$at($now - 27 * 60), $at($now), $at($now), 705, $at($now), 'demo-dryer']);

// ---- Sump pump: short runs (about 7 s near 790 W), roughly 16 a day for 30 days, the last a few minutes ago
$t = $now - 30 * 86400;
while (true) {
    $t += mt_rand(60, 120) * 60;
    if ($t > $now - 240) break;
    $seconds = mt_rand(6, 9);
    $insertCycle->execute(['demo-sump', $at($t), $at($t + $seconds), 760 + mt_rand(0, 50), round(790 * $seconds / 3600 / 1000, 5)]);
}
$insertCycle->execute(['demo-sump', $at($now - 360), $at($now - 353), 784, 0.00154]);  // the latest run, a few minutes ago
// Kept on, like a real sump pump: its card shows its runs, not Off/On (and it can't be switched off)
$pdo->exec("UPDATE devices SET power_lock = 'keep_on', appliance_last_active = '" . $at($now - 353) . "' WHERE device = 'demo-sump'");

// ---- Schedules (Automations)
$insertSchedule = $pdo->prepare("INSERT INTO device_schedules (target_type, target_id, action, trigger_type, run_time, offset_minutes, days, enabled, created_by)
    VALUES (?, ?, ?, ?, ?, ?, ?, 1, 'Alex')");
foreach ([
    ['device', 'demo-porch', 'on', 'sunset', '00:00', 0, '0,1,2,3,4,5,6'],
    ['device', 'demo-porch', 'off', 'time', '23:30', 0, '0,1,2,3,4,5,6'],
    ['device', 'demo-tree', 'on', 'time', '16:00', 0, '0,1,2,3,4,5,6'],
    ['device', 'demo-tree', 'off', 'time', '23:00', 0, '0,1,2,3,4,5,6'],
    ['scene', '2', 'run', 'time', '22:30', 0, '0,1,2,3,4,5,6'],  // Bedtime (the scenes are below)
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
    [600, 'user', 'Alex', 'device', 'demo-lr-backlight', 'TV Backlight', ['name' => 'turn', 'value' => 'on']],
    [1800, 'auto', 'Schedule', 'device', 'demo-porch', 'Porch Light', ['name' => 'turn', 'value' => 'on']],
    [3600, 'user', 'Sam', 'device', 'demo-kids-night', 'Night Light', ['name' => 'brightness', 'value' => 15]],
    [1620, 'auto', 'Dryer', 'device', 'demo-dryer', 'Dryer', ['name' => 'cycle', 'value' => 'started']],
    [1620, 'auto', 'Washer', 'device', 'demo-washer', 'Washer', ['name' => 'cycle', 'value' => 'started']],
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
        '0D:E0:00:00:00:09' => ['x' => 35, 'y' => 30, 'floor' => 'basement'],
    ],
    'house_map_devices' => [
        'demo-lr-backlight' => ['x' => 45, 'y' => 62, 'floor' => 'main'], 'demo-tree' => ['x' => 33, 'y' => 82, 'floor' => 'main'],
        'group:1' => ['x' => 33, 'y' => 72, 'floor' => 'main'], 'demo-bed-lamp' => ['x' => 86, 'y' => 40, 'floor' => 'main'],
        'demo-kids-night' => ['x' => 86, 'y' => 80, 'floor' => 'main'],
        'demo-washer' => ['x' => 66, 'y' => 72, 'floor' => 'main'], 'demo-dryer' => ['x' => 66, 'y' => 90, 'floor' => 'main'],
        'demo-porch' => ['x' => 13, 'y' => 40, 'floor' => 'main'],
        'demo-fireplace' => ['x' => 45, 'y' => 76, 'floor' => 'main'],
        'demo-kids-stars' => ['x' => 86, 'y' => 66, 'floor' => 'main'], 'demo-bed-fan' => ['x' => 86, 'y' => 14, 'floor' => 'main'],
        'demo-string' => ['x' => 13, 'y' => 18, 'floor' => 'main'],
        'demo-sump' => ['x' => 82, 'y' => 44, 'floor' => 'basement'], 'demo-dehumidifier' => ['x' => 45, 'y' => 66, 'floor' => 'basement'],
        'demo-basement-light' => ['x' => 35, 'y' => 48, 'floor' => 'basement'],
    ],
    'house_map_cameras' => (object)[],
    'laundry_card' => ['washer' => 'demo-washer', 'dryer' => 'demo-dryer', 'rooms' => [2]],
    'electricity_rate' => 0.15,
    'camera_rooms' => ['backyard' => [2], 'garden' => [10]],
    // What each demo plug draws while on (shared/demo.php demoApplyCommands: switching it sets its watts)
    'demo_watts' => ['demo-tree' => 48, 'demo-fireplace' => 1380, 'demo-soundbar' => 14, 'demo-bed-fan' => 32,
                     'demo-humidifier' => 28, 'demo-dehumidifier' => 285, 'demo-string' => 18],
    'sensi_heartbeat' => $now,  // the thermostat counts as connected (api/sensi.php); --tick keeps it fresh
];
$insertSetting = $pdo->prepare("REPLACE INTO settings (name, value) VALUES (?, ?)");  // --tick may have just written one
foreach ($settings as $name => $value) $insertSetting->execute([$name, $json($value)]);

// ---- Scenes (shared/scenes.php) and the card with their buttons, on Favorites
require_once __DIR__ . '/../../shared/scenes.php';
ensureSceneTables($pdo);
$insertScene = $pdo->prepare("INSERT INTO scenes (id, name, icon, actions, sort_order) VALUES (?, ?, ?, ?, ?)");
foreach ([
    ['Movie night', 'fa-film', [['type' => 'group', 'id' => '1', 'do' => 'brightness', 'value' => 10],
        ['type' => 'device', 'id' => 'demo-lr-backlight', 'do' => 'brightness', 'value' => 30], ['type' => 'device', 'id' => 'demo-soundbar', 'do' => 'on']]],
    ['Bedtime', 'fa-moon', [['type' => 'group', 'id' => '1', 'do' => 'off'], ['type' => 'device', 'id' => 'demo-lr-backlight', 'do' => 'off'],
        ['type' => 'device', 'id' => 'demo-tree', 'do' => 'off'], ['type' => 'device', 'id' => 'demo-fireplace', 'do' => 'off'],
        ['type' => 'device', 'id' => 'demo-bed-lamp', 'do' => 'brightness', 'value' => 10]]],
    ['Good morning', 'fa-sun', [['type' => 'group', 'id' => '1', 'do' => 'brightness', 'value' => 100],
        ['type' => 'device', 'id' => 'demo-tree', 'do' => 'on'], ['type' => 'device', 'id' => 'demo-bed-lamp', 'do' => 'brightness', 'value' => 60]]],
] as $i => [$name, $icon, $actions]) $insertScene->execute([$i + 1, $name, $icon, $json($actions), $i + 1]);
$pdo->prepare("INSERT INTO scene_cards (id, name, rooms, scenes, sort_order) VALUES (1, 'Scenes', ?, ?, 1)")->execute([$json([2]), $json([1, 2, 3])]);

echo "Demo seeded: " . count($devices) . " devices, " . count($sensors) . " sensors, " . count($rooms) . " rooms\n";
