<?php
// device_signal.php - How strong each device's signal has been: the Signal graph in its settings (js/signal-history.js), as sensors
// have. Kept as it comes, one row at most a minute:
// - Wi-Fi (Kasa, VeSync, Govee, air conditioners): dBm, as the access point hears it, every 5 minutes, from the UniFi
//   controller's own statistics (deploy/homeio-unifi-clients; shared/device_network.php says which client is which device)
// - Zigbee: the link quality (0-255) the dongle heard it with, up to once a minute (scripts/zigbee_monitor.php)
// Hue bulbs have none (the Hue Bridge doesn't say) and wired devices have no signal.
require_once __DIR__ . '/schema_cache.php';
require_once __DIR__ . '/device_network.php';

const DEVICE_SIGNAL_FILE = '/var/lib/homeio-unifi/clients.json';

function ensureDeviceSignalTable(PDO $pdo) {
    static $done = false;
    if ($done) return;
    if (!schemaReady(__FUNCTION__, __FILE__)) {
        // `signal`: dBm (below 0) for Wi-Fi, link quality (0-255) for Zigbee
        $pdo->exec("CREATE TABLE IF NOT EXISTS device_signal_log (
            device VARCHAR(64) NOT NULL,
            recorded_at DATETIME NOT NULL,
            `signal` SMALLINT NOT NULL,
            PRIMARY KEY (device, recorded_at)
        )");
        schemaMarkReady(__FUNCTION__, __FILE__);
    }
    $done = true;
}

// A Zigbee device was heard: the first of each minute is kept
function recordZigbeeSignal(PDO $pdo, string $device, int $lqi) {
    static $last = [];
    $minute = intdiv(time(), 60);
    if (($last[$device] ?? 0) === $minute) return;
    $last[$device] = $minute;
    ensureDeviceSignalTable($pdo);
    $pdo->prepare("INSERT IGNORE INTO device_signal_log (device, recorded_at, `signal`) VALUES (?, ?, ?)")
        ->execute([$device, date('Y-m-d H:i:s', $minute * 60), $lqi]);
}

// The Wi-Fi devices' new 5-minute readings (the report has the last 2 hours', so a missed minute leaves no gap). Every minute from
// scripts/schedule_runner.php. Each device's newest is written again, as the controller may still have been averaging it.
function recordWifiSignals(PDO $pdo, array $config) {
    $report = json_decode(@file_get_contents(DEVICE_SIGNAL_FILE) ?: 'null', true);
    if (empty($report['signals'])) return 0;
    saveNetworkMacs($pdo, $config, $report);
    ensureDeviceSignalTable($pdo);
    $newest = $pdo->prepare("SELECT UNIX_TIMESTAMP(MAX(recorded_at)) FROM device_signal_log WHERE device = ?");
    $save = $pdo->prepare("INSERT INTO device_signal_log (device, recorded_at, `signal`) VALUES (?, ?, ?)
                           ON DUPLICATE KEY UPDATE `signal` = VALUES(`signal`)");
    $saved = 0;
    foreach (homeioNetworkDevices($pdo, $config) as $device) {
        if (empty($device['device'])) continue;  // a camera, the bridge, this server
        $client = deviceNetworkClient($device, $report);
        $rows = $client && !$client['wired'] ? ($report['signals'][$client['mac']] ?? []) : [];
        if (!$rows) continue;
        $newest->execute([$device['device']]);
        $since = (int)$newest->fetchColumn();
        foreach ($rows as [$at, $dbm]) {
            if ($at < $since || $dbm >= 0) continue;
            $save->execute([$device['device'], date('Y-m-d H:i:s', $at), $dbm]);
            $saved++;
        }
    }
    return $saved;
}

// {kind: wifi|zigbee, now: {signal, at} or null, points: [{at, avg, low, high}]}, averaged over $step seconds (a day: 86400)
function deviceSignalHistory(PDO $pdo, string $device, string $kind, array $period, int $step) {
    ensureDeviceSignalTable($pdo);
    $bucket = $step >= 86400 ? 'DATE(recorded_at)' : "FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(recorded_at) / $step) * $step)";
    $stmt = $pdo->prepare("SELECT $bucket AS at, ROUND(AVG(`signal`), 1) AS avg, MIN(`signal`) AS low, MAX(`signal`) AS high
                           FROM device_signal_log WHERE device = ? AND recorded_at >= ? AND recorded_at < ?
                           GROUP BY 1 ORDER BY 1");
    $stmt->execute([$device, $period['from'], $period['to']]);
    $points = array_map(fn($r) => ['at' => $step >= 86400 ? "{$r['at']} 12:00:00" : $r['at'], 'avg' => (float)$r['avg'],
                                   'low' => (int)$r['low'], 'high' => (int)$r['high']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    $stmt = $pdo->prepare("SELECT `signal`, recorded_at AS at FROM device_signal_log WHERE device = ? ORDER BY recorded_at DESC LIMIT 1");
    $stmt->execute([$device]);
    $now = $stmt->fetch(PDO::FETCH_ASSOC);
    return ['kind' => $kind, 'now' => $now ? ['signal' => (int)$now['signal'], 'at' => $now['at']] : null, 'points' => $points];
}
