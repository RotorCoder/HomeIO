<?php
// Activity log: device actions made by people through HomeIO and by automations (like the thermostat fan
// timer). Remote presses are already kept in remote_buttons; the /activity endpoint merges the two.

require_once __DIR__ . '/schema_cache.php';  // ensure*() run once (not every request)
function ensureActivityTable($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS activity_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        source_type VARCHAR(10) NOT NULL,
        source_name VARCHAR(50),
        target_type VARCHAR(12) NOT NULL,
        target_id VARCHAR(64) NOT NULL,
        target_name VARCHAR(100),
        command TEXT,
        KEY idx_created (created_at)
    )");
    // To the millisecond since 2026-12-24 (remote presses too: shared/remote_actions.php); older entries end in .000
    $pdo->exec("ALTER TABLE activity_log MODIFY created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// source_type: 'user' (source_name = username, or "Thermostat or Sensi app": shared/thermostat_changes.php) or 'auto' (source_name = what did it, e.g. "Fan timer").
// command uses the command_queue shape, e.g. ['name' => 'turn', 'value' => 'off']. Never lets a logging
// failure stop the action itself. at: when it happened, if not now (e.g. a load found later to have ended earlier).
function logActivity($pdo, $sourceType, $sourceName, $targetType, $targetId, $targetName, array $command, $at = null) {
    try {
        ensureActivityTable($pdo);
        $pdo->prepare("
            INSERT INTO activity_log (created_at, source_type, source_name, target_type, target_id, target_name, command)
            VALUES (COALESCE(?, NOW(3)), ?, ?, ?, ?, ?, ?)
        ")->execute([$at, $sourceType, $sourceName, $targetType, $targetId, $targetName, json_encode($command)]);
        if (function_exists('homeioNudge')) homeioNudge('activity');  // an open Activity view shows it now
    } catch (Exception $e) {
        error_log('HomeIO activity log error: ' . $e->getMessage());
    }
}

// "turned off", "set to 25%", "set to 68°", "switched to Cool", "fan on", "resumed the schedule"
function describeActivityCommand($command) {
    $name = $command['name'] ?? '';
    $value = $command['value'] ?? null;
    $over = !empty($command['fade']) ? ' over ' . describeFade((int)$command['fade']) : '';  // a light changing slowly
    switch ($name) {
        case 'turn':
            return ($value === 'on' ? 'turned on' : 'turned off') . $over;
        case 'brightness':
            return "set to {$value}%$over";
        case 'setpoint':
            return "set to {$value}" . ($command['unit'] ?? '°');  // a humidifier plug's is %
        case 'mode':
            return 'switched to ' . ucfirst((string)$value);
        case 'fan':
            return $value === 'on' ? 'fan on' : 'fan back to Auto';
        case 'resume':
            return 'resumed the schedule';
        case 'colorTem':
            return "color set to {$value}K";
        case 'power':  // a power cut (scripts/ups_monitor.php); label says what happened
            return $command['label'] ?? 'changed';
        case 'color':  // value {r, g, b}; label says why (shared/laundry_light.php)
            return $command['label'] ?? 'color changed';
        case 'scene':  // a scene's button (shared/scenes.php); what it set follows as "Scene: <name>"
            return $value === 'off' ? 'scene turned off' : 'scene started';
        case 'toggle':
            return 'toggled';
        case 'ac':  // an air conditioner (shared/lg.php): {mode?, target?, fan?}
            $parts = [];
            $modes = ['COOL' => 'Cool', 'FAN' => 'Fan', 'AIR_DRY' => 'Dry', 'ENERGY_SAVING' => 'Eco'];
            if (isset($value['mode'])) $parts[] = 'switched to ' . ($modes[$value['mode']] ?? $value['mode']);
            if (isset($value['target'])) $parts[] = "set to {$value['target']}°";
            if (isset($value['fan'])) $parts[] = 'fan ' . (['LOW' => 'low', 'MID' => 'medium', 'HIGH' => 'high', 'AUTO' => 'auto'][$value['fan']] ?? $value['fan']);
            return $parts ? implode(', ', $parts) : 'changed';
        case 'auto':  // a plug put in Auto: thermostat mode (shared/climate.php)
            return 'set to Auto';
        case 'motion':  // a Hue motion sensor (shared/hue_sensors.php)
            return 'motion detected';
        case 'door':  // a dryer's door, sensed from its drum light (shared/power.php)
            return $value === 'open' ? 'door opened' : 'door closed';
        case 'timer':  // shared/timers.php: minutes, 0 when cancelled
            $minutes = (int)$value;
            if ($minutes <= 0) return 'timer cancelled';
            $length = $minutes < 60 ? "$minutes min" : intdiv($minutes, 60) . ' h' . ($minutes % 60 ? ' ' . ($minutes % 60) . ' min' : '');
            return ($command['as'] ?? '') === 'auto' ? "Auto for $length (timer)" : "turned on for $length (timer)";
        case 'drying':  // a dehumidifier's compressor (shared/power.php)
            if ($value === 'started') return 'started drying';
            $minutes = (int)($command['minutes'] ?? 0);
            return 'stopped drying' . ($minutes > 0 ? ' (' . ($minutes >= 60 ? intdiv($minutes, 60) . ' h ' . ($minutes % 60) . ' min' : "$minutes min") . ')' : '');
        case 'fridge':  // a refrigerator with a heating pad (shared/power.php updateFridgeState)
            $doing = $value === 'heating' ? 'heating' : 'cooling';
            if (($command['event'] ?? '') === 'started') return "started $doing";
            $seconds = (int)($command['seconds'] ?? 0);
            $minutes = intdiv($seconds, 60);
            return "stopped $doing (" . ($seconds < 120 ? "$seconds s" : ($minutes >= 60 ? intdiv($minutes, 60) . ' h ' . ($minutes % 60) . ' min' : "$minutes min")) . ')';
        case 'unload':  // a washer's or dryer's finished load marked as taken out (the card's settings)
            return 'marked as emptied';
        case 'cycle':  // an appliance watched through its plug (shared/power.php)
            if ($value === 'started') return 'started';
            // a short run (a sump pump's): its seconds
            if (isset($command['seconds']) && (int)$command['seconds'] < 120) return 'stopped (ran ' . (int)$command['seconds'] . ' s)';
            $minutes = (int)($command['minutes'] ?? 0);
            return 'finished' . ($minutes > 0 ? ' (' . ($minutes >= 60 ? intdiv($minutes, 60) . ' h ' . ($minutes % 60) . ' min' : "$minutes min") . ')' : '');
        default:
            return $name !== '' ? $name . ($value !== null ? " $value" : '') : 'changed';
    }
}
