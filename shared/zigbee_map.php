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
    rememberZigbeeLinks($pdo, $result);
    return withLastZigbeeLinks($pdo, $result);
}

// ---- Last known links: a device nobody hears any more (no power, out of reach) keeps the links it had in the last scan
// that heard it (settings zigbee_last_links: ieee => {at, links}), so the map can still show where it was and how well
// it was heard.
function zigbeeLinksByNode(array $map) {
    $by = [];
    foreach ($map['links'] ?? [] as $l) {
        if ($l['lqi'] <= 0) continue;
        $link = ['from' => $l['from'], 'to' => $l['to'], 'lqi' => $l['lqi']];
        $by[$l['from']][] = $link;
        $by[$l['to']][] = $link;
    }
    return $by;
}

function zigbeeLastLinks($pdo) {
    return json_decode($pdo->query("SELECT value FROM settings WHERE name = 'zigbee_last_links'")->fetchColumn() ?: '[]', true) ?: [];
}

function rememberZigbeeLinks($pdo, array $map) {
    $known = array_column($map['nodes'], 'ieee');
    $last = array_intersect_key(zigbeeLastLinks($pdo), array_flip($known));  // not devices that have left the network
    foreach (zigbeeLinksByNode($map) as $ieee => $links) if (in_array($ieee, $known, true)) $last[$ieee] = ['at' => $map['scanned'], 'links' => $links];
    $pdo->prepare("INSERT INTO settings (name, value) VALUES ('zigbee_last_links', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute([json_encode($last)]);
}

// Each node nobody heard gets last {at, links}, and last_message {lqi, at}: how its last message reached the dongle
function withLastZigbeeLinks($pdo, array $map) {
    $now = zigbeeLinksByNode($map);
    $last = zigbeeLastLinks($pdo);
    $messages = [];
    foreach ($pdo->query("SELECT ieee, linkquality, UNIX_TIMESTAMP(lq_at) AS at FROM zigbee_devices WHERE linkquality IS NOT NULL") as $row) {
        $messages[$row['ieee']] = ['lqi' => (int)$row['linkquality'], 'at' => (int)$row['at']];
    }
    foreach ($map['nodes'] as &$node) {
        if ($node['type'] === 'Coordinator' || isset($now[$node['ieee']])) continue;
        $node['offline'] = true;
        $node['last'] = $last[$node['ieee']] ?? null;
        $node['last_message'] = $messages[$node['ieee']] ?? null;
    }
    unset($node);
    return $map;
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
    return withLastZigbeeLinks($pdo, $map);
}
