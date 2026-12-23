<?php
// lg.php - LG ThinQ appliances (air conditioners) through LG's official ThinQ Connect API (cloud; config.php
// $config['lg_thinq']: a personal access token from connect-pat.lgthinq.com, the country, and this client's id).
// scripts/lg_service.php keeps them in the devices table (brand 'lg', supportCmds ["turn","ac"]) and their AC state in
// ac_state, checking every LG_POLL_SECONDS, and runs queued commands straight away (woken like the other brands).
//
// Commands (command_queue, brand 'lg'): {name: 'turn', value: 'on'|'off'} or {name: 'ac', value: {mode?, target?, fan?}}
// with mode COOL | FAN | AIR_DRY | ENERGY_SAVING, target in °F (60-86), fan LOW | MID | HIGH. LG only takes a
// temperature or fan speed while the unit is on.

require_once __DIR__ . '/mqtt.php';
require_once __DIR__ . '/climate_limits.php';  // ACs kept to the house's temperature limits
require_once __DIR__ . '/activity.php';        // ...with an Activity entry when one is put back

const LG_API_KEY = 'v6GFvkweNo7DK7yD3ylIZ9w52aKBU0eJ7wLXkSR3';  // the public key LG's own SDK (thinqconnect) sends
const LG_POLL_SECONDS = 15;
const LG_AC_MODES = ['COOL' => 'Cool', 'FAN' => 'Fan', 'AIR_DRY' => 'Dry', 'ENERGY_SAVING' => 'Eco'];
const LG_AC_FANS = ['LOW' => 'Low', 'MID' => 'Medium', 'HIGH' => 'High'];  // this window unit has no AUTO fan

class LgException extends Exception {
    public $lgCode = null;
}

function lgRegion($country) {
    // ThinQ regions: the Americas are AIC; Europe/Africa/Middle East EIC; Asia/Pacific KIC
    return in_array($country, ['US', 'CA', 'MX', 'BR', 'AR', 'CL', 'CO', 'PE'], true) ? 'aic' : 'eic';
}

function lgRequest($config, $path, $method = 'GET', $body = null) {
    $lg = $config['lg_thinq'] ?? null;
    if (empty($lg['token'])) throw new Exception('LG ThinQ is not set up in config.php');
    $curl = curl_init('https://api-' . lgRegion($lg['country'] ?? 'US') . '.lgthinq.com/' . $path);
    $headers = [
        'Authorization: Bearer ' . $lg['token'],
        'x-country: ' . ($lg['country'] ?? 'US'),
        'x-message-id: ' . rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
        'x-client-id: ' . $lg['client_id'],
        'x-api-key: ' . LG_API_KEY,
        'x-service-phase: OP',
        'Content-Type: application/json',
    ];
    if ($method === 'POST') $headers[] = 'x-conditional-control: true';
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
                              CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]);
    if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body));
    $raw = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    $data = json_decode((string)$raw, true);
    if ($raw === false) throw new Exception("LG ThinQ not reachable: $error");
    if ($code >= 400 || isset($data['error'])) {
        $e = new LgException('LG: ' . ($data['error']['message'] ?? "HTTP $code"));
        $e->lgCode = $data['error']['code'] ?? null;
        throw $e;
    }
    return $data['response'] ?? null;
}

// ac_state: every air conditioner's settings and room temperature, LG's and Midea's (shared/midea.php) alike
function lgEnsureTable(PDO $pdo) {
    static $done = false;
    if ($done) return;
    if ($pdo->query("SHOW TABLES LIKE 'lg_ac'")->fetchColumn() && !$pdo->query("SHOW TABLES LIKE 'ac_state'")->fetchColumn()) {
        $pdo->exec("RENAME TABLE lg_ac TO ac_state");  // its first name, when only LG units used it
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS ac_state (
        device VARCHAR(80) PRIMARY KEY,
        mode VARCHAR(20) NULL,
        target_f INT NULL,
        current_f INT NULL,
        target_min_f INT NULL,
        target_max_f INT NULL,
        fan VARCHAR(10) NULL,
        filter_used INT NULL,
        filter_life INT NULL,
        updated DATETIME NULL
    )");
    $done = true;
}

// One AC's state from LG, as stored: [online, power, ac_state fields]
function lgParseState(array $state) {
    $f = null;
    foreach ($state['temperatureInUnits'] ?? [] as $t) if (($t['unit'] ?? '') === 'F') $f = $t;
    return [
        'power' => ($state['operation']['airConOperationMode'] ?? '') === 'POWER_ON' ? 'on' : 'off',
        'mode' => $state['airConJobMode']['currentJobMode'] ?? null,
        'target_f' => isset($f['targetTemperature']) ? (int)round($f['targetTemperature']) : null,
        'current_f' => isset($f['currentTemperature']) ? (int)round($f['currentTemperature']) : null,
        'fan' => $state['airFlow']['windStrength'] ?? null,
        'filter_used' => $state['filterInfo']['usedTime'] ?? null,
        'filter_life' => $state['filterInfo']['filterLifetime'] ?? null,
    ];
}

// Every LG AC from the account into devices / ac_state; returns whether anything the dashboard shows changed
function lgSync(PDO $pdo, $config, ?string $only = null) {
    lgEnsureTable($pdo);
    $changed = false;
    $list = lgRequest($config, 'devices') ?: [];
    foreach ($list as $dev) {
        $id = $dev['deviceId'];
        if ($only && $id !== $only) continue;
        if (($dev['deviceInfo']['deviceType'] ?? '') !== 'DEVICE_AIR_CONDITIONER') continue;
        $online = 1;
        $parsed = null;
        try {
            $parsed = lgParseState(lgRequest($config, "devices/$id/state") ?: []);
        } catch (Exception $e) {
            if (!($e instanceof LgException) || $e->lgCode !== '1222') throw $e;  // 1222: "Not connected device" (offline)
            $online = 0;
        }
        $exists = $pdo->prepare("SELECT online, powerState FROM devices WHERE device = ?");
        $exists->execute([$id]);
        $row = $exists->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->prepare("INSERT INTO devices (device, brand, model, device_name, controllable, retrievable, supportCmds, online,
                           powerState, preferredPowerState, added) VALUES (?, 'lg', ?, ?, 1, 1, '[\"turn\",\"ac\"]', ?, ?, ?, NOW())")
                ->execute([$id, $dev['deviceInfo']['modelName'] ?? null, $dev['deviceInfo']['alias'] ?? 'LG air conditioner',
                           $online, $parsed['power'] ?? 'off', $parsed['power'] ?? 'off']);
            $changed = true;
        } else {
            $pdo->prepare("UPDATE devices SET online = ?, model = ?" . ($parsed ? ", powerState = ?, preferredPowerState = ?" : '') . " WHERE device = ?")
                ->execute($parsed ? [$online, $dev['deviceInfo']['modelName'] ?? null, $parsed['power'], $parsed['power'], $id]
                                  : [$online, $dev['deviceInfo']['modelName'] ?? null, $id]);
            if ((int)$row['online'] !== $online || ($parsed && $row['powerState'] !== $parsed['power'])) $changed = true;
        }
        if ($parsed) {
            $before = $pdo->prepare("SELECT mode, target_f, current_f, fan FROM ac_state WHERE device = ?");
            $before->execute([$id]);
            $old = $before->fetch(PDO::FETCH_ASSOC) ?: [];
            $pdo->prepare("INSERT INTO ac_state (device, mode, target_f, current_f, fan, filter_used, filter_life, updated)
                           VALUES (?, ?, ?, ?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE mode = VALUES(mode), target_f = VALUES(target_f),
                           current_f = VALUES(current_f), fan = VALUES(fan), filter_used = VALUES(filter_used),
                           filter_life = VALUES(filter_life), updated = NOW()")
                ->execute([$id, $parsed['mode'], $parsed['target_f'], $parsed['current_f'], $parsed['fan'], $parsed['filter_used'], $parsed['filter_life']]);
            foreach (['mode', 'target_f', 'current_f', 'fan'] as $k) if ((string)($old[$k] ?? '') !== (string)$parsed[$k]) $changed = true;
            if ($parsed['current_f'] !== null) acSensorReading($pdo, $id, $parsed['current_f']);
            // Set outside the house's temperature limits (its remote, the LG app): put back (shared/climate_limits.php)
            $limited = climateLimitAcTarget(climateLimits($pdo), $parsed['mode'], $parsed['target_f']);
            if ($parsed['power'] === 'on' && $limited !== null && $limited !== $parsed['target_f'] && acLimitDue($id)) {
                try {
                    lgSendCommand($config, $id, ['name' => 'ac', 'value' => ['target' => $limited]]);
                    acLimitLog($pdo, $id, $parsed['target_f'], $limited);
                } catch (Exception $e) {
                    error_log("HomeIO: couldn't put {$id} back to {$limited}°: " . $e->getMessage());
                }
            }
        }
    }
    return $changed;
}

// ---- Each AC's room temperature as a sensor, like a thermometer (the way Hue motion sensors join them,
// shared/hue_sensors.php): a thermometers row "AC" + 15 characters (the card's reading opens its history), the current
// value, and history at most every AC_SENSOR_HISTORY_SECONDS, so it's in Sensor Data, its rooms and the 15-minute
// summary. The unit measures at its air intake: near the unit, and pulled toward its output while it runs.
const AC_SENSOR_HISTORY_SECONDS = 60;

// An AC set outside the temperature limits is put back at most once a minute each (one that won't take it isn't asked
// every poll), with an Activity entry saying why
function acLimitDue(string $device) {
    static $last = [];
    if (time() - ($last[$device] ?? 0) < 60) return false;
    $last[$device] = time();
    return true;
}

function acLimitLog(PDO $pdo, string $device, $from, int $to) {
    $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(preferredName, ''), device_name) FROM devices WHERE device = ?");
    $stmt->execute([$device]);
    if (function_exists('logActivity')) {
        logActivity($pdo, 'auto', 'Temperature limits', 'device', $device, $stmt->fetchColumn() ?: null, ['name' => 'ac', 'value' => ['target' => $to]]);
    }
    error_log("HomeIO: $device was set to {$from}°, outside the temperature limits: put back to {$to}°");
}

function acSensorKey(string $device) {
    return 'AC' . strtoupper(substr(md5($device), 0, 15));
}

// The unit's Wi-Fi signal (dBm) as the UniFi controller last saw it (its client matched in device_network), or null
function acWifiSignal(PDO $pdo, string $device) {
    static $clients = null, $readAt = 0;
    if (time() - $readAt > 30) {  // /usr/local/sbin/homeio-unifi-clients rewrites it every minute
        $report = json_decode(@file_get_contents('/var/lib/homeio-unifi/clients.json') ?: 'null', true);
        $clients = [];
        foreach ($report['clients'] ?? [] as $c) $clients[strtolower(str_replace('-', ':', $c['mac'] ?? ''))] = $c;
        $readAt = time();
    }
    $stmt = $pdo->prepare("SELECT mac FROM device_network WHERE device = ?");
    $stmt->execute([$device]);
    $mac = strtolower((string)$stmt->fetchColumn());
    $c = $clients[$mac] ?? null;
    return $c && !empty($c['online']) && isset($c['signal']) && (int)$c['signal'] < 0 ? (int)$c['signal'] : null;
}

function acSensorReading(PDO $pdo, string $device, int $f) {
    $mac = acSensorKey($device);
    $rssi = acWifiSignal($pdo, $device);  // the sensor's signal: the unit's Wi-Fi
    $stmt = $pdo->prepare("SELECT brand, COALESCE(NULLIF(preferredName, ''), device_name) FROM devices WHERE device = ?");
    $stmt->execute([$device]);
    [$brand, $name] = $stmt->fetch(PDO::FETCH_NUM) ?: ['', 'Air conditioner'];
    $pdo->prepare("INSERT INTO thermometers (mac, model, name, display_name, rssi, temp, battery, added, rooms)
                   VALUES (?, ?, ?, '', ?, ?, 100, NOW(), '[]')
                   ON DUPLICATE KEY UPDATE name = VALUES(name), rssi = VALUES(rssi), temp = VALUES(temp), updated = NOW()")
        ->execute([$mac, $brand === 'lg' ? 'LG AC' : 'Midea AC', $name, $rssi ?? 0, $f]);
    homeioPublish("homeio/reading/$mac", json_encode(['temp' => $f, 'humidity' => null]));
    $stmt = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, MAX(timestamp), NOW()) FROM thermometer_history WHERE mac = ?");
    $stmt->execute([$mac]);
    $since = $stmt->fetchColumn();
    if ($since === null || $since === false || (int)$since >= AC_SENSOR_HISTORY_SECONDS) {
        $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(display_name, ''), name) FROM thermometers WHERE mac = ?");
        $stmt->execute([$mac]);
        $pdo->prepare("INSERT INTO thermometer_history (mac, name, rssi, temperature, humidity, battery, timestamp)
                       VALUES (?, ?, ?, ?, NULL, NULL, NOW())")->execute([$mac, mb_substr($stmt->fetchColumn() ?: $name, 0, 50), $rssi, $f]);
    }
}

// For the dashboard: {device: {mode, target_f, current_f, fan, filter_used, filter_life}} of every AC (LG and Midea)
function lgAcStates(PDO $pdo) {
    lgEnsureTable($pdo);
    $out = [];
    foreach ($pdo->query("SELECT device, mode, target_f, current_f, fan, filter_used, filter_life FROM ac_state")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['device']] = ['mode' => $r['mode'], 'target_f' => $r['target_f'] !== null ? (int)$r['target_f'] : null,
            'current_f' => $r['current_f'] !== null ? (int)$r['current_f'] : null, 'fan' => $r['fan'],
            'filter_used' => $r['filter_used'] !== null ? (int)$r['filter_used'] : null,
            'filter_life' => $r['filter_life'] !== null ? (int)$r['filter_life'] : null, 'sensor' => acSensorKey($r['device'])];
    }
    return $out;
}

// One queued command to LG's control API
function lgSendCommand($config, string $device, array $cmd) {
    if (($cmd['name'] ?? '') === 'turn') {
        return lgRequest($config, "devices/$device/control", 'POST',
            ['operation' => ['airConOperationMode' => $cmd['value'] === 'on' ? 'POWER_ON' : 'POWER_OFF']]);
    }
    if (($cmd['name'] ?? '') !== 'ac' || !is_array($cmd['value'] ?? null)) throw new Exception('Unknown LG command');
    $v = $cmd['value'];
    if (isset($v['power'])) lgSendCommand($config, $device, ['name' => 'turn', 'value' => $v['power']]);
    if (isset($v['mode'])) {
        if (!isset(LG_AC_MODES[$v['mode']])) throw new Exception('Unknown mode');
        lgRequest($config, "devices/$device/control", 'POST', ['airConJobMode' => ['currentJobMode' => $v['mode']]]);
    }
    if (isset($v['target'])) {
        $t = max(60, min(86, (int)$v['target']));
        lgRequest($config, "devices/$device/control", 'POST', ['temperatureInUnits' => ['coolTargetTemperature' => $t, 'unit' => 'F']]);
    }
    if (isset($v['fan'])) {
        if (!isset(LG_AC_FANS[$v['fan']])) throw new Exception('Unknown fan speed');
        lgRequest($config, "devices/$device/control", 'POST', ['airFlow' => ['windStrength' => $v['fan']]]);
    }
    return true;
}

// Every pending LG command, oldest first (a newer command for the same device replaces older ones of the same kind);
// returns how many ran
function lgProcessCommands(PDO $pdo, $config, $log) {
    $pdo->exec("UPDATE command_queue SET status = 'pending', processed_at = NULL
                WHERE status = 'processing' AND brand = 'lg' AND processed_at < NOW() - INTERVAL 5 MINUTE");
    $rows = $pdo->query("SELECT id, device, command FROM command_queue WHERE status = 'pending' AND brand = 'lg' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $done = [];
    foreach ($rows as $row) {
        $pdo->prepare("UPDATE command_queue SET status = 'processing', processed_at = NOW() WHERE id = ?")->execute([$row['id']]);
        $cmd = json_decode($row['command'], true) ?: [];
        try {
            lgSendCommand($config, $row['device'], $cmd);
            $pdo->prepare("UPDATE command_queue SET status = 'completed', processed_at = NOW(), error_message = NULL WHERE id = ?")->execute([$row['id']]);
        } catch (Exception $e) {
            $pdo->prepare("UPDATE command_queue SET status = 'failed', processed_at = NOW(), error_message = ? WHERE id = ?")
                ->execute([mb_substr($e->getMessage(), 0, 250), $row['id']]);
            $log->logErrorMsg("LG command for {$row['device']} failed: " . $e->getMessage());
        }
        $done[$row['device']] = true;
    }
    return array_keys($done);
}
