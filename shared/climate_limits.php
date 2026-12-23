<?php
// shared/climate_limits.php - Temperature limits for everything that heats or cools (2026-12-23): nothing cools the
// house below cool_min or heats it above heat_max (°F), whoever asks - a card, an automation, Auto, a remote or the
// unit's own app. Set in Configuration > Temperature limits (settings climate_limits).
//   thermostat-mode plugs - a heater's range can't go above heat_max, a fan/AC plug's below cool_min, and Auto keeps
//                           to the limit even for a range saved earlier (shared/climate.php)
//   air conditioners      - a target below cool_min is raised to it (shared/device_commands.php), and one set lower
//                           on the unit, its remote or its app is put back as soon as it's seen (shared/lg.php, midea.php)
//   the thermostat        - setpoints are kept inside the limits (api/sensi.php), and one set outside them on the
//                           thermostat or the Sensi app is put back (scripts/sensi_monitor.php)
const CLIMATE_LIMITS_DEFAULT = ['cool_min' => 65, 'heat_max' => 75];
const CLIMATE_LIMITS_RANGE = [50, 90];  // what either limit can be set to

function climateLimits(PDO $pdo) {
    $limits = CLIMATE_LIMITS_DEFAULT;
    try {
        $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = 'climate_limits'");
        $stmt->execute();
        $saved = json_decode((string)$stmt->fetchColumn(), true);
        foreach (array_keys($limits) as $k) if (isset($saved[$k]) && is_numeric($saved[$k])) $limits[$k] = (int)$saved[$k];
    } catch (PDOException $e) {
        // no settings table: the defaults
    }
    return $limits;
}

function climateSaveLimits(PDO $pdo, array $data) {
    [$min, $max] = CLIMATE_LIMITS_RANGE;
    $limits = [];
    foreach (['cool_min' => "Don't cool below", 'heat_max' => "Don't heat above"] as $k => $label) {
        if (!isset($data[$k]) || !is_numeric($data[$k]) || (int)$data[$k] < $min || (int)$data[$k] > $max) {
            throw new Exception("$label: $min to $max °F");
        }
        $limits[$k] = (int)$data[$k];
    }
    if ($limits['cool_min'] > $limits['heat_max']) throw new Exception("\"Don't cool below\" can't be above \"Don't heat above\"");
    $pdo->prepare("INSERT INTO settings (name, value) VALUES ('climate_limits', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute([json_encode($limits)]);
    return $limits;
}

// An air conditioner's target kept to the limits for its mode (fan only: no target to limit)
function climateLimitAcTarget(array $limits, $mode, $target) {
    if ($target === null) return null;
    $mode = strtoupper((string)$mode);
    if (in_array($mode, ['FAN', 'FAN_ONLY'], true)) return (int)$target;
    if ($mode === 'HEAT') return min((int)$target, $limits['heat_max']);
    return max((int)$target, $limits['cool_min']);
}
