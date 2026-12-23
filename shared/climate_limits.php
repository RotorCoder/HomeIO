<?php
// shared/climate_limits.php - The heating limit for heaters on smart plugs (2026-12-23): none heats the house above
// heat_max (°F), set in Configuration > Temperature limits (settings climate_limits). Only smart-plug heaters (the
// owner's choice): air conditioners, cooling plugs and the thermostat have no limit here.
//   thermostat mode - a heater's range can't go above it, and Auto keeps to it even for a range saved earlier
//                     (shared/climate.php)
//   hard cutoff     - a heater that's on, however it was switched on, is switched off once its temperature reaches it,
//                     and can't be switched on while it's there (below; shared/device_commands.php)
const CLIMATE_LIMITS_DEFAULT = ['heat_max' => 75];
const CLIMATE_LIMITS_RANGE = [50, 90];  // what the limit can be set to

function climateLimits(PDO $pdo) {
    $limits = CLIMATE_LIMITS_DEFAULT;
    try {
        $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = 'climate_limits'");
        $stmt->execute();
        $saved = json_decode((string)$stmt->fetchColumn(), true);
        if (isset($saved['heat_max']) && is_numeric($saved['heat_max'])) $limits['heat_max'] = (int)$saved['heat_max'];
    } catch (PDOException $e) {
        // no settings table: the default
    }
    return $limits;
}

function climateSaveLimits(PDO $pdo, array $data) {
    [$min, $max] = CLIMATE_LIMITS_RANGE;
    if (!isset($data['heat_max']) || !is_numeric($data['heat_max']) || (int)$data['heat_max'] < $min || (int)$data['heat_max'] > $max) {
        throw new Exception("Don't heat above: $min to $max °F");
    }
    $limits = ['heat_max' => (int)$data['heat_max']];
    $pdo->prepare("INSERT INTO settings (name, value) VALUES ('climate_limits', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute([json_encode($limits)]);
    return $limits;
}

// ---- Hard cutoff for heaters on smart plugs (2026-12-23): whatever switched it on (its card, a timer, an automation,
// a remote, Auto), a heater is switched off once its temperature reaches heat_max, and can't be switched on while it's
// there. A heater: a plug in thermostat mode as a heater, or one with a flame icon. Its temperature: its thermostat-mode
// sensor, else the sensor shown on its card, else the warmest sensor in its rooms. No fresh reading (none for
// HEATER_READING_MINUTES): no cutoff (Auto already switches off a heater whose sensor stops).
const HEATER_FLAME_ICONS = ['fa-fire', 'fa-fire-flame-curved', 'fa-fire-flame-simple'];
const HEATER_READING_MINUTES = 15;

// Every heater: device => [name, sensor ids]
function heaterPlugs(PDO $pdo, ?string $only = null) {
    $rows = $pdo->query("SELECT d.device, COALESCE(NULLIF(d.preferredName, ''), d.device_name) AS name, d.icon, d.card_sensor,
                                c.sensor AS climate_sensor, c.mode, c.enabled
                         FROM devices d LEFT JOIN plug_climate c ON c.device = d.device")->fetchAll(PDO::FETCH_ASSOC);
    $roomsOf = [];
    foreach ($pdo->query("SELECT id, devices FROM rooms")->fetchAll(PDO::FETCH_ASSOC) as $room) {
        foreach (json_decode((string)$room['devices'], true) ?: [] as $d) $roomsOf[(string)$d][] = (int)$room['id'];
    }
    $roomSensors = [];
    foreach ($pdo->query("SELECT mac, rooms FROM thermometers WHERE rooms IS NOT NULL AND rooms <> '[]'")->fetchAll(PDO::FETCH_ASSOC) as $t) {
        foreach (json_decode((string)$t['rooms'], true) ?: [] as $r) $roomSensors[(int)$r][] = $t['mac'];
    }
    $out = [];
    foreach ($rows as $r) {
        if ($only !== null && $r['device'] !== $only) continue;
        $heatMode = $r['enabled'] && $r['mode'] === 'heat';
        if (!$heatMode && !in_array($r['icon'], HEATER_FLAME_ICONS, true)) continue;
        if ($heatMode && $r['climate_sensor']) $sensors = [$r['climate_sensor']];
        elseif ($r['card_sensor']) $sensors = [$r['card_sensor']];
        else {
            $sensors = [];
            foreach ($roomsOf[$r['device']] ?? [] as $room) $sensors = array_merge($sensors, $roomSensors[$room] ?? []);
        }
        $out[$r['device']] = [$r['name'], array_values(array_unique($sensors))];
    }
    return $out;
}

// The heater's temperature if it's at or above the heating limit: [°F, sensor name, limit], else null
function heaterOverLimit(PDO $pdo, string $device, ?array $heater = null) {
    $heater ??= heaterPlugs($pdo, $device)[$device] ?? null;
    if (!$heater || !$heater[1]) return null;
    $limit = climateLimits($pdo)['heat_max'];
    $marks = implode(',', array_fill(0, count($heater[1]), '?'));
    $stmt = $pdo->prepare("SELECT temp, COALESCE(NULLIF(display_name, ''), name) AS name FROM thermometers
                           WHERE mac IN ($marks) AND temp IS NOT NULL AND updated > NOW() - INTERVAL " . HEATER_READING_MINUTES . " MINUTE
                           ORDER BY temp DESC LIMIT 1");
    $stmt->execute($heater[1]);
    $warmest = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$warmest || (float)$warmest['temp'] < $limit) return null;
    return [(float)$warmest['temp'], $warmest['name'], $limit];
}

// Every few seconds (scripts/schedule_runner.php): switch off each heater that's on at or above the limit
function runHeaterCutoff(PDO $pdo, $log) {
    static $alerted = [];  // device => when the last alert went out (one per crossing, at most every 30 minutes)
    $switched = 0;
    foreach (heaterPlugs($pdo) as $device => $heater) {
        $stmt = $pdo->prepare("SELECT online, powerState, preferredPowerState FROM devices WHERE device = ?");
        $stmt->execute([$device]);
        $d = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$d || !$d['online'] || ($d['preferredPowerState'] !== 'on' && $d['powerState'] !== 'on')) continue;
        $over = heaterOverLimit($pdo, $device, $heater);
        if (!$over) continue;
        [$temp, $sensor, $limit] = $over;
        try {
            queueDeviceCommand($pdo, 'device', $device, 'turn', 'off');
            if (function_exists('logActivity')) logActivity($pdo, 'auto', 'Temperature limits', 'device', $device, $heater[0], ['name' => 'turn', 'value' => 'off']);
            $log->logInfoMsg("Heater cutoff: {$heater[0]} off ($sensor {$temp}°, limit {$limit}°)");
            $switched++;
            if (time() - ($alerted[$device] ?? 0) > 1800 && function_exists('notifyConfigured') && notifyConfigured('climate')) {
                $alerted[$device] = time();
                sendNotification("{$heater[0]} switched off", "$sensor reached {$temp}°, the {$limit}° heating limit, so it was switched off. "
                    . "It can be switched on again once it's below {$limit}°.", 4, ['fire'], 'climate');
            }
        } catch (Exception $e) {
            $log->logErrorMsg("Heater cutoff failed for {$heater[0]}: " . $e->getMessage());
        }
    }
    return $switched;
}
