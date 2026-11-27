<?php
// Activity log: device actions made by people through HomeIO and by automations (like the thermostat fan
// timer). Remote presses are already kept in remote_buttons; the /activity endpoint merges the two.

function ensureActivityTable($pdo) {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS activity_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        source_type VARCHAR(10) NOT NULL,
        source_name VARCHAR(50),
        target_type VARCHAR(12) NOT NULL,
        target_id VARCHAR(64) NOT NULL,
        target_name VARCHAR(100),
        command TEXT,
        KEY idx_created (created_at)
    )");
    $done = true;
}

// source_type: 'user' (source_name = username) or 'auto' (source_name = what did it, e.g. "Fan timer").
// command uses the command_queue shape, e.g. ['name' => 'turn', 'value' => 'off']. Never lets a logging
// failure stop the action itself.
function logActivity($pdo, $sourceType, $sourceName, $targetType, $targetId, $targetName, array $command) {
    try {
        ensureActivityTable($pdo);
        $pdo->prepare("
            INSERT INTO activity_log (source_type, source_name, target_type, target_id, target_name, command)
            VALUES (?, ?, ?, ?, ?, ?)
        ")->execute([$sourceType, $sourceName, $targetType, $targetId, $targetName, json_encode($command)]);
    } catch (Exception $e) {
        error_log('HomeIO activity log error: ' . $e->getMessage());
    }
}

// "turned off", "set to 25%", "set to 68°", "switched to Cool", "fan on", "resumed the schedule"
function describeActivityCommand($command) {
    $name = $command['name'] ?? '';
    $value = $command['value'] ?? null;
    switch ($name) {
        case 'turn':
            return $value === 'on' ? 'turned on' : 'turned off';
        case 'brightness':
            return "set to {$value}%";
        case 'setpoint':
            return "set to {$value}°";
        case 'mode':
            return 'switched to ' . ucfirst((string)$value);
        case 'fan':
            return $value === 'on' ? 'fan on' : 'fan back to Auto';
        case 'resume':
            return 'resumed the schedule';
        case 'colorTem':
            return "color set to {$value}K";
        case 'toggle':
            return 'toggled';
        case 'cycle':  // an appliance watched through its plug (shared/power.php)
            if ($value === 'started') return 'started';
            $minutes = (int)($command['minutes'] ?? 0);
            return 'finished' . ($minutes > 0 ? ' (' . ($minutes >= 60 ? intdiv($minutes, 60) . ' h ' . ($minutes % 60) . ' min' : "$minutes min") . ')' : '');
        default:
            return $name !== '' ? $name . ($value !== null ? " $value" : '') : 'changed';
    }
}
