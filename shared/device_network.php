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
require_once __DIR__ . '/comfort_zones.php';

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
    $kinds = ['kasa' => 'Kasa plug', 'vesync' => 'VeSync outlet', 'govee' => 'Govee light', 'lg' => 'LG air conditioner', 'midea' => 'Air conditioner'];
    foreach ($pdo->query("SELECT d.device, d.brand, COALESCE(NULLIF(d.preferredName, ''), d.device_name) AS name, n.mac, n.ip, g.ip AS lan_ip
                          FROM devices d LEFT JOIN device_network n ON n.device = d.device
                          LEFT JOIN govee_lan g ON g.device = d.device
                          WHERE d.brand IN ('kasa', 'vesync', 'govee', 'lg', 'midea')") as $row) {
        $mac = $row['mac'];
        if (!$mac && $row['brand'] === 'govee') {
            // A Govee id is 8 bytes; for most models the last 6 are the light's Wi-Fi MAC
            $bytes = explode(':', $row['device']);
            if (count($bytes) === 8) $mac = normalizeMac(implode('', array_slice($bytes, 2)));
        }
        $out[] = ['name' => $row['name'], 'kind' => $kinds[$row['brand']], 'mac' => $mac, 'ip' => $row['ip'] ?: $row['lan_ip'],
                  'device' => $row['device']];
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

// The network client (from the report, clients.json) a homeioNetworkDevices() device is, or null
function deviceNetworkClient(array $device, array $report) {
    foreach ($report['clients'] ?? [] as $c) {
        if (($device['mac'] && normalizeMac($c['mac']) === $device['mac']) || ($device['ip'] && $c['ip'] === $device['ip'])) return $c;
    }
    return null;
}

// A device's connection for its settings (Connection row, js/config.js): how it's connected, through what, and how
// strong the signal is, with a plain verdict. Wi-Fi: the UniFi controller's latest reading of it (dBm, from the
// Network Clients summary); Zigbee: the link quality the dongle last heard it with, plus the last Zigbee Map scan
// (both directions and its best route); Hue bulbs: the Hue Bridge's own Zigbee network, which reports no signal.
function deviceConnection($pdo, $config, $deviceId) {
    $stmt = $pdo->prepare("SELECT brand FROM devices WHERE device = ?");
    $stmt->execute([$deviceId]);
    $brand = $stmt->fetchColumn();
    if ($brand === 'hue') {
        return ['type' => 'Zigbee, through the Hue Bridge', 'note' => "The Hue Bridge doesn't report signal strength"];
    }
    if ($brand === 'zigbee') {
        $stmt = $pdo->prepare("SELECT ieee, linkquality, lq_at FROM zigbee_devices WHERE device = ?");
        $stmt->execute([$deviceId]);
        $z = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$z) return ['type' => 'Zigbee'];
        [$fair, $good] = comfortZones($pdo)['link'];  // as its Signal graph's zones (Sensors > Config)
        $level = fn($lqi) => $lqi === null ? null : ($lqi >= $good ? 'good' : ($lqi >= $fair ? 'fair' : 'weak'));
        $out = ['type' => 'Zigbee', 'signal_kind' => 'zigbee', 'via' => 'Zigbee2MQTT', 'signal' => $z['linkquality'] === null ? null : (int)$z['linkquality'],
                'unit' => 'link quality (0-255)', 'level' => $level($z['linkquality'] === null ? null : (int)$z['linkquality']),
                'signal_at' => $z['lq_at']];
        $map = function_exists('lastZigbeeMap') ? lastZigbeeMap($pdo) : null;
        if ($map) {
            $coord = null; $names = [];
            foreach ($map['nodes'] as $n) { $names[$n['ieee']] = $n['name']; if ($n['type'] === 'Coordinator') $coord = $n['ieee']; }
            $hears = [];
            // Nobody hears it now: its links in the last scan that did (shared/zigbee_map.php)
            $me = array_values(array_filter($map['nodes'], fn($n) => $n['ieee'] === $z['ieee']))[0] ?? [];
            $offline = !empty($me['offline']);
            foreach ($offline ? ($me['last']['links'] ?? []) : $map['links'] as $l) $hears[$l['to']][$l['from']] = max($l['lqi'], $hears[$l['to']][$l['from']] ?? 0);
            $toDongle = $coord ? ($hears[$coord][$z['ieee']] ?? null) : null;
            $fromDongle = $coord ? ($hears[$z['ieee']][$coord] ?? null) : null;
            $best = null;
            foreach ($names as $ieee => $name) {
                if ($ieee === $z['ieee'] || $ieee === $coord) continue;
                $weak = min($hears[$z['ieee']][$ieee] ?? 0, $hears[$ieee][$z['ieee']] ?? 0);
                if ($weak > min($toDongle ?? 0, $fromDongle ?? 0) && (!$best || $weak > $best[1])) $best = [$name, $weak];
            }
            $out['offline'] = $offline;
            $out['map'] = $offline && empty($me['last']) ? null : ['scanned' => $offline ? $me['last']['at'] : $map['scanned'], 'dongle_hears' => $toDongle, 'hears_dongle' => $fromDongle,
                           'best_route' => $best ? ['via' => $best[0], 'lqi' => $best[1]] : null];
            if ($best) $out['via'] = 'through ' . $best[0];
            // The dongle hears it but it barely hears the dongle, with no better route: commands to it get lost
            if (!$best && $fromDongle !== null && $fromDongle < 20) {
                $out['level'] = 'weak';
                $out['note'] = "It barely hears the dongle ($fromDongle): a one-way link, so switching it can fail. A Zigbee plug in between would relay.";
            }
        }
        return $out;
    }
    // Wi-Fi (or wired) devices: the network client it is (as Network Clients matches them)
    $mine = array_values(array_filter(homeioNetworkDevices($pdo, $config), fn($d) => ($d['device'] ?? null) === $deviceId))[0] ?? null;
    $report = json_decode(@file_get_contents('/var/lib/homeio-unifi/clients.json') ?: 'null', true);
    $client = $mine && $report ? deviceNetworkClient($mine, $report) : null;
    if (!$client) {
        return ['type' => in_array($brand, ['kasa', 'vesync', 'govee', 'lg', 'midea'], true) ? 'Wi-Fi' : 'Unknown',
                'note' => 'Not found among the network clients' . ($brand === 'govee' ? ' (some Govee lights hide their network address)' : '')];
    }
    $band = ['ng' => '2.4 GHz', 'na' => '5 GHz', '6e' => '6 GHz'][$client['radio'] ?? ''] ?? null;
    $dbm = $client['signal'] ?? null;
    [$fair, $good] = comfortZones($pdo)['wifi'];
    return ['type' => $client['wired'] ? 'Wired' : 'Wi-Fi', 'signal_kind' => $client['wired'] ? null : 'wifi',
            'via' => $client['wired'] ? trim(($client['uplink'] ?? '') . (!empty($client['port']) ? " port {$client['port']}" : ''))
                                      : trim(($client['uplink'] ?? '') . ($band ? " $band" : '')),
            'signal' => $client['wired'] ? null : $dbm, 'unit' => 'dBm',
            'level' => $client['wired'] || $dbm === null ? null : ($dbm >= $good ? 'good' : ($dbm >= $fair ? 'fair' : 'weak')),
            'experience' => $client['satisfaction'] ?? null, 'online' => $client['online'] ?? null,
            'ip' => $client['ip'] ?? null, 'mac' => $client['mac'] ?? null, 'since' => $client['since'] ?? null];
}
