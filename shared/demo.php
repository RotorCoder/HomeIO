<?php
// shared/demo.php - The public demo (https://rotorcoder.com/homeio-demo/, 2026-12-19): the same code, run from its
// own copy with $config['demo'] = true, its own database (homeio_demo), its own PHP-FPM pool and Unix user
// (open_basedir: only its own files; no shell commands), its own session store and cookie path, and a config with
// no real credentials. Visitors sign in with one tap (login.php) as the view-only demo account.
//
// The rules here keep it a showcase: visitors can switch the fake devices (simulated: demoApplyCommands), and read
// what's in the demo database; anything that touches the server, the network or real devices, or that changes
// shared settings or text (names, rooms, users, automations), is refused. The data is reset from the seed
// regularly (scripts/demo/seed.php, homeio-demo-reset).

function demoMode() {
    global $config;
    return !empty($config['demo']);
}

// API calls the demo answers: reads of its own database only (no device, network or host access)
const DEMO_API_READS = [
    'activity', 'activity-version', 'all-devices', 'all-schedules', 'all-thermometer-history', 'automation-activity',
    'available-groups', 'camera-order', 'camera-rooms', 'cameras', 'dashboard-update', 'dashboard-version',
    'device-config', 'device-schedules', 'fuel', 'device-state-history', 'electricity-rate', 'group-devices',
    'house-map-layout', 'laundry-card', 'login-history', 'page-start', 'plug-climate', 'power-history', 'power-now',
    'remote-history', 'remote-mapping', 'remote-mappings', 'room-tab', 'room-temperature', 'rooms',
    'thermometer-history', 'thermometer-list', 'thermostat-history', 'thermostat-timeline', 'thermostat-efficiency', 'thermostat-settings', 'thermostats', 'timer',
    'scenes', 'sensor-alerts', 'users', 'weather', 'outside-temperature', 'window-advice', 'window-settings',
];
// ...and the changes it accepts: switching devices and groups, and scenes that do (applied at once, demoApplyCommands)
const DEMO_API_WRITES = ['queue-command', 'run-scene'];

// For api-proxy.php: null if the demo answers this call, else why not
function demoRefusal($endpoint, $method) {
    if (!demoMode()) return null;
    $allowed = $method === 'GET' ? DEMO_API_READS : DEMO_API_WRITES;
    if (in_array($endpoint, $allowed, true)) return null;
    return $method === 'GET' ? 'Not available in the demo' : 'Changes like this are turned off in the demo';
}

// The demo has no device processors: a queued command takes effect straight away, as if the device had done it
function demoApplyCommands(PDO $pdo) {
    if (!demoMode()) return;
    $rows = $pdo->query("SELECT id, device, command FROM command_queue WHERE status = 'pending' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $set = $pdo->prepare("UPDATE devices SET powerState = ?, brightness = COALESCE(?, brightness), online = 1 WHERE device = ?");
    // A plug's watts follow it (settings demo_watts: what each draws while on), so cards and flames act like real ones
    $demoWatts = json_decode((string)$pdo->query("SELECT value FROM settings WHERE name = 'demo_watts'")->fetchColumn(), true) ?: [];
    $setWatts = $pdo->prepare("UPDATE devices SET power = ?, power_updated = NOW() WHERE device = ?");
    $done = $pdo->prepare("UPDATE command_queue SET status = 'completed', processed_at = NOW() WHERE id = ?");
    foreach ($rows as $row) {
        $cmd = json_decode($row['command'], true) ?: [];
        if (($cmd['name'] ?? '') === 'turn') {
            $set->execute([$cmd['value'] === 'on' ? 'on' : 'off', null, $row['device']]);
            if (isset($demoWatts[$row['device']])) $setWatts->execute([$cmd['value'] === 'on' ? $demoWatts[$row['device']] : 0, $row['device']]);
        }
        if (($cmd['name'] ?? '') === 'brightness') $set->execute(['on', max(1, min(100, (int)$cmd['value'])), $row['device']]);
        $done->execute([$row['id']]);
    }
}
