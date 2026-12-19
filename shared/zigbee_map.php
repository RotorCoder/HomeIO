<?php
// zigbee_map.php - The Zigbee network as Zigbee2MQTT sees it, for Configuration > Zigbee Map (js/zigbee-map.js):
// every device, its role (the coordinator, a router that relays for others, an end device), and each link with how
// well each end hears the other (LQI, 0-255). A scan asks Zigbee2MQTT for its "raw" network map over MQTT (every
// router reports its neighbours; takes some seconds, a little extra radio traffic), and the result is kept in
// settings.zigbee_networkmap, so opening the page shows the last one at once.
require_once __DIR__ . '/mqtt.php';

const ZIGBEE_MAP_TIMEOUT = 180;  // seconds Zigbee2MQTT gets to answer (minutes when a device isn't answering: it waits on each)

// A fresh map from Zigbee2MQTT, saved; throws if it doesn't answer
function scanZigbeeMap($pdo) {
    $mqtt = new MqttClient('homeio-zigbee-map-' . getmypid());
    $mqtt->connect();
    $mqtt->subscribe(['zigbee2mqtt/bridge/response/networkmap', 'zigbee2mqtt/bridge/devices']);
    $mqtt->publish('zigbee2mqtt/bridge/request/networkmap', json_encode(['type' => 'raw', 'routes' => false]));
    $deadline = microtime(true) + ZIGBEE_MAP_TIMEOUT;
    $map = $devices = null;
    while ((!$map || !$devices) && ($left = $deadline - microtime(true)) > 0) {
        foreach ($mqtt->wait($left) as [$topic, $payload]) {
            if ($topic === 'zigbee2mqtt/bridge/devices') $devices = json_decode($payload, true);
            elseif ($topic === 'zigbee2mqtt/bridge/response/networkmap') $map = json_decode($payload, true);
        }
    }
    $mqtt->close();
    if (!$map || ($map['status'] ?? '') !== 'ok') throw new Exception('Zigbee2MQTT did not send a network map' . (!empty($map['error']) ? ": {$map['error']}" : ''));

    $homeio = zigbeeHomeioNames($pdo);
    $info = [];
    foreach ($devices ?: [] as $d) $info[$d['ieee_address']] = $d;

    $nodes = [];
    foreach ($map['data']['value']['nodes'] ?? [] as $n) {
        $ieee = $n['ieeeAddr'];
        $d = $info[$ieee] ?? [];
        $nodes[] = ['ieee' => $ieee, 'name' => $homeio[$ieee] ?? ($n['type'] === 'Coordinator' ? 'Zigbee dongle' : ($n['friendlyName'] ?? $ieee)),
                    'z2m_name' => $n['friendlyName'] ?? null, 'type' => $n['type'] ?? ($d['type'] ?? null),
                    'model' => trim(($d['definition']['vendor'] ?? '') . ' ' . ($d['definition']['model'] ?? '')) ?: null,
                    'power' => $d['power_source'] ?? null, 'last_seen' => $n['lastSeen'] ?? null];
    }
    // "source -> target, lqi": the target heard the source this well (each router reports its neighbour table)
    $links = [];
    foreach ($map['data']['value']['links'] ?? [] as $l) {
        $links[] = ['from' => $l['source']['ieeeAddr'], 'to' => $l['target']['ieeeAddr'], 'lqi' => (int)($l['lqi'] ?? $l['linkquality'] ?? 0),
                    'depth' => $l['depth'] ?? null];
    }
    $result = ['scanned' => time(), 'nodes' => $nodes, 'links' => $links];
    $pdo->prepare("INSERT INTO settings (name, value) VALUES ('zigbee_networkmap', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute([json_encode($result)]);
    return $result;
}

// HomeIO's names for the devices (their preferred name, else the device name; zigbee_devices maps the Zigbee2MQTT name
// to the HomeIO device), by IEEE address
function zigbeeHomeioNames($pdo) {
    $names = [];
    foreach ($pdo->query("SELECT z.ieee, COALESCE(NULLIF(d.preferredName, ''), d.device_name) AS name
                          FROM zigbee_devices z JOIN devices d ON d.device = z.device") as $row) $names[$row['ieee']] = $row['name'];
    return $names;
}

// The last scan, with today's names: a device renamed since the scan shows its new name
function lastZigbeeMap($pdo) {
    $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = 'zigbee_networkmap'");
    $stmt->execute();
    $map = json_decode($stmt->fetchColumn() ?: 'null', true);
    if (!is_array($map)) return $map;
    $names = zigbeeHomeioNames($pdo);
    foreach ($map['nodes'] ?? [] as $i => $node) {
        if (isset($names[$node['ieee'] ?? ''])) $map['nodes'][$i]['name'] = $names[$node['ieee']];
    }
    return $map;
}
