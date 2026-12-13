<?php
// device_network.php - Which network client (the UniFi controller's list, Network Clients) each HomeIO device is.
// HomeIO knows its devices by its own ids; the network knows MAC and IP addresses. Matched by:
// - Kasa plugs: the Kasa service's MAC and IP for each plug (api/kasa.php, saved here every 10 minutes)
// - VeSync outlets: the MAC in VeSync's device list (api/vesync.php, saved as they update)
// - Govee lights: their LAN address (govee_lan), or the Wi-Fi MAC inside their device id (its last 6 bytes, for most)
// - cameras: their address in config.php; the Hue Bridge: hue_bridge_ip; Sensi thermostats: their hostname
//   ("Sensi-..."); this server: its own addresses
// Zigbee, Hue bulbs and Bluetooth sensors aren't on the network, so they have no client.
require_once __DIR__ . '/schema_cache.php';

function ensureDeviceNetworkTable($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS device_network (
        device VARCHAR(64) NOT NULL PRIMARY KEY,
        mac VARCHAR(17) NULL,
        ip VARCHAR(45) NULL,
        updated DATETIME NOT NULL
    )");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// "aa:bb:cc:dd:ee:ff" from any of "AA-BB-...", "aabbcc..."; null if it isn't a MAC
function normalizeMac($mac) {
    $hex = strtolower(preg_replace('/[^0-9a-fA-F]/', '', (string)$mac));
    return strlen($hex) === 12 ? implode(':', str_split($hex, 2)) : null;
}

function saveDeviceNetwork($pdo, $device, $mac, $ip) {
    $mac = normalizeMac($mac);
    if (!$mac && !$ip) return;
    ensureDeviceNetworkTable($pdo);
    $pdo->prepare("INSERT INTO device_network (device, mac, ip, updated) VALUES (?, ?, ?, NOW())
                   ON DUPLICATE KEY UPDATE mac = COALESCE(VALUES(mac), mac), ip = COALESCE(VALUES(ip), ip), updated = NOW()")
        ->execute([$device, $mac, $ip ?: null]);
}

// Every HomeIO device that's on the network: [{name, kind, mac, ip, hostname_prefix}]
function homeioNetworkDevices($pdo, $config) {
    ensureDeviceNetworkTable($pdo);
    $out = [];
    $kinds = ['kasa' => 'Kasa plug', 'vesync' => 'VeSync outlet', 'govee' => 'Govee light'];
    foreach ($pdo->query("SELECT d.device, d.brand, COALESCE(NULLIF(d.preferredName, ''), d.device_name) AS name, n.mac, n.ip, g.ip AS lan_ip
                          FROM devices d LEFT JOIN device_network n ON n.device = d.device
                          LEFT JOIN govee_lan g ON g.device = d.device
                          WHERE d.brand IN ('kasa', 'vesync', 'govee')") as $row) {
        $mac = $row['mac'];
        if (!$mac && $row['brand'] === 'govee') {
            // A Govee id is 8 bytes; for most models the last 6 are the light's Wi-Fi MAC
            $bytes = explode(':', $row['device']);
            if (count($bytes) === 8) $mac = normalizeMac(implode('', array_slice($bytes, 2)));
        }
        $out[] = ['name' => $row['name'], 'kind' => $kinds[$row['brand']], 'mac' => $mac, 'ip' => $row['ip'] ?: $row['lan_ip']];
    }
    foreach ($config['cameras'] ?? [] as $camera) {
        if (!empty($camera['host'])) $out[] = ['name' => ($camera['name'] ?? $camera['id']) . ' camera', 'kind' => 'Camera', 'mac' => null, 'ip' => $camera['host']];
    }
    if (!empty($config['hue_bridge_ip'])) $out[] = ['name' => 'Hue Bridge', 'kind' => 'Hue', 'mac' => null, 'ip' => $config['hue_bridge_ip']];
    try {
        foreach ($pdo->query("SELECT name FROM sensi_thermostats") as $row) {
            $out[] = ['name' => $row['name'] ?: 'Thermostat', 'kind' => 'Sensi thermostat', 'mac' => null, 'ip' => null, 'hostname_prefix' => 'Sensi-'];
        }
    } catch (PDOException $e) { /* no thermostat table */ }
    foreach (array_filter(explode(' ', trim((string)@shell_exec('hostname -I')))) as $ip) {
        $out[] = ['name' => 'HomeIO server', 'kind' => 'This server', 'mac' => null, 'ip' => $ip];
    }
    return $out;
}

// Adds 'homeio' => {name, kind} to each network client that is a HomeIO device (by MAC, then IP, then hostname)
function linkNetworkClients($pdo, $config, array $clients) {
    $devices = homeioNetworkDevices($pdo, $config);
    $byMac = $byIp = [];
    foreach ($devices as $d) {
        if ($d['mac']) $byMac[$d['mac']] = $d;
        if ($d['ip']) $byIp[$d['ip']] = $byIp[$d['ip']] ?? $d;
    }
    foreach ($clients as &$c) {
        $d = $byMac[normalizeMac($c['mac'] ?? '')] ?? ($c['ip'] ? ($byIp[$c['ip']] ?? null) : null);
        if (!$d) {
            foreach ($devices as $candidate) {
                if (!empty($candidate['hostname_prefix']) && str_starts_with((string)($c['hostname'] ?? ''), $candidate['hostname_prefix'])) {
                    $d = $candidate;
                    break;
                }
            }
        }
        if ($d) $c['homeio'] = ['name' => $d['name'], 'kind' => $d['kind']];
    }
    unset($c);
    return $clients;
}
