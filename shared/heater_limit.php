<?php
// shared/heater_limit.php - Each sensor-controlled heater plug's own temperature limit (2026-12-23): plug_climate.heat_max
// (°F, blank = none), set with its thermostat mode (device settings, General tab; shared/climate.php saves it). It's a
// hard cutoff: once the heater's sensor reaches it, the heater is switched off however it was switched on (its card, a
// timer, an automation, a remote, Auto), and it can't be switched on while it's there. Only plugs in thermostat mode as
// a heater. No reading for HEATER_READING_MINUTES: no cutoff (in Auto a sensor that stops switches the heater off).
const HEATER_LIMIT_DEFAULT = 75;       // a heater's limit until it's changed
const HEATER_LIMIT_RANGE = [40, 100];  // what it can be set to
const HEATER_READING_MINUTES = 15;
const HEATER_CUTOFF_RETRY_SECONDS = 30;  // a plug still reporting on after being switched off is told again this often

// A heater at or above its limit: [°F, sensor name, limit], else null (not a heater, no limit, no fresh reading, cooler)
function heaterOverLimit(PDO $pdo, string $device) {
    $stmt = $pdo->prepare("SELECT sensor, heat_max FROM plug_climate
                           WHERE device = ? AND enabled = 1 AND mode = 'heat' AND heat_max IS NOT NULL");
    $stmt->execute([$device]);
    $heater = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$heater || !$heater['sensor']) return null;
    $fresh = "temp IS NOT NULL AND updated > NOW() - INTERVAL " . HEATER_READING_MINUTES . " MINUTE";
    if (str_starts_with($heater['sensor'], 'thermostat:')) {  // the thermostat's own sensor
        $stmt = $pdo->prepare("SELECT temp, name FROM sensi_thermostats WHERE id = ? AND $fresh");
        $stmt->execute([substr($heater['sensor'], strlen('thermostat:'))]);
    } else {
        $stmt = $pdo->prepare("SELECT temp, COALESCE(NULLIF(display_name, ''), name) AS name FROM thermometers WHERE mac = ? AND $fresh");
        $stmt->execute([$heater['sensor']]);
    }
    $reading = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$reading || (float)$reading['temp'] < (float)$heater['heat_max']) return null;
    return [(float)$reading['temp'], $reading['name'], (int)$heater['heat_max']];
}

// Every few seconds, and as readings come in (scripts/schedule_runner.php): switch off each heater that's on at its limit
function runHeaterCutoff(PDO $pdo, $log) {
    static $sent = [];  // device => when it was last switched off here
    $switched = 0;
    // Not a device locked on or off (its lock decides, as for Auto)
    $heaters = $pdo->query("SELECT d.device, COALESCE(NULLIF(d.preferredName, ''), d.device_name) AS name, d.preferredPowerState
                            FROM plug_climate c JOIN devices d ON d.device = c.device
                            WHERE c.enabled = 1 AND c.mode = 'heat' AND c.heat_max IS NOT NULL AND d.online = 1 AND d.power_lock IS NULL
                              AND (d.powerState = 'on' OR d.preferredPowerState = 'on')")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($heaters as $heater) {
        $device = $heater['device'];
        $over = heaterOverLimit($pdo, $device);
        if (!$over) continue;
        // Already told to go off: give it time to report before telling it again
        $again = isset($sent[$device]) && $heater['preferredPowerState'] !== 'on';
        if ($again && time() - $sent[$device] < HEATER_CUTOFF_RETRY_SECONDS) continue;
        [$temp, $sensor, $limit] = $over;
        try {
            $sent[$device] = time();
            queueDeviceCommand($pdo, 'device', $device, 'turn', 'off');
            $pdo->prepare("UPDATE plug_climate SET last_switch = NOW(), on_since = NULL WHERE device = ?")->execute([$device]);
            $log->logInfoMsg("Heater limit: {$heater['name']} off ($sensor {$temp}°, limit {$limit}°)");
            $switched++;
            if ($again) continue;
            if (function_exists('logActivity')) logActivity($pdo, 'auto', 'Heater limit', 'device', $device, $heater['name'], ['name' => 'turn', 'value' => 'off']);
            if (function_exists('notifyConfigured') && notifyConfigured('climate')) {
                sendNotification("{$heater['name']} switched off", "$sensor reached {$temp}°, this heater's {$limit}° limit. "
                    . "It can be switched on again once it's below {$limit}°.", 4, ['fire'], 'climate');
            }
        } catch (Exception $e) {
            $log->logErrorMsg("Heater limit failed for {$heater['name']}: " . $e->getMessage());
        }
    }
    return $switched;
}
