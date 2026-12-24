<?php
// Timers: turn a light or plug (or a group) on now and off again after a while, e.g. the small heater for an hour.
// Started from a device's settings (the top of the Schedules tab). The schedule runner (scripts/schedule_runner.php, every
// minute) switches it off when the time is up, waiting within its minute so the off lands on time.
// A device set to stay on (Lock on / Keep on) can't have a timer: nothing may switch it off.
// A plug with thermostat mode set up can run its timer as Auto (shared/climate.php): Auto for that long, then off.

require_once __DIR__ . '/schema_cache.php';  // ensure*() run once (not every request)
const TIMER_MAX_MINUTES = 720;  // 12 hours

function ensureTimerTable($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS device_timers (
        target_type VARCHAR(8) NOT NULL,
        target_id VARCHAR(64) NOT NULL,
        off_at DATETIME NOT NULL,
        minutes INT NOT NULL,
        started_by VARCHAR(50) NULL,
        PRIMARY KEY (target_type, target_id)
    )");
    $pdo->exec("ALTER TABLE device_timers ADD COLUMN IF NOT EXISTS run_as VARCHAR(4) NOT NULL DEFAULT 'on'");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// Running timers as "type:id" => off time ("Y-m-d H:i:s"), for the cards
function activeTimers($pdo) {
    ensureTimerTable($pdo);
    $timers = [];
    foreach ($pdo->query("SELECT target_type, target_id, off_at FROM device_timers ORDER BY off_at") as $row) {
        $timers["{$row['target_type']}:{$row['target_id']}"] = $row['off_at'];
    }
    return $timers;
}

function getTimer($pdo, $type, $id) {
    ensureTimerTable($pdo);
    $stmt = $pdo->prepare("SELECT off_at, minutes, started_by, run_as FROM device_timers WHERE target_type = ? AND target_id = ?");
    $stmt->execute([$type, (string)$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Turn it on (runAs 'on') or put it in Auto ('auto'), and set it to switch off in $minutes (replacing any timer it
// had). Returns the off time.
function startTimer($pdo, $type, $id, $minutes, $user, $runAs = 'on') {
    $minutes = (int)$minutes;
    if ($minutes < 1 || $minutes > TIMER_MAX_MINUTES) throw new Exception('A timer runs 1 minute to 12 hours');
    if (!in_array($type, ['device', 'group'], true)) throw new Exception('Invalid device type');
    ensurePowerLock($pdo);
    if ($type === 'device') {
        $stmt = $pdo->prepare("SELECT power_lock FROM devices WHERE device = ?");
        $stmt->execute([$id]);
        $lock = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$lock) throw new Exception('Device not found');
        if ($lock['power_lock'] !== null) throw new Exception('This device is locked on or off (On/off in its settings), so it has no timer');
    }
    if ($runAs === 'auto' && ($type !== 'device' || !plugCanAuto($pdo, $id))) {
        throw new Exception('Set up thermostat mode in its settings (General tab) to run a timer as Auto');
    }
    ensureTimerTable($pdo);
    $offAt = date('Y-m-d H:i:s', time() + $minutes * 60);
    $pdo->prepare("REPLACE INTO device_timers (target_type, target_id, off_at, minutes, started_by, run_as) VALUES (?, ?, ?, ?, ?, ?)")
        ->execute([$type, (string)$id, $offAt, $minutes, $user, $runAs === 'auto' ? 'auto' : 'on']);
    if ($runAs === 'auto') {
        $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(preferredName, ''), device_name) FROM devices WHERE device = ?");
        $stmt->execute([$id]);
        logActivity($pdo, 'user', $user, $type, (string)$id, $stmt->fetchColumn() ?: null, ['name' => 'timer', 'value' => $minutes, 'as' => 'auto']);
        $pdo->prepare("UPDATE plug_climate SET auto = 1, last_switch = NULL WHERE device = ?")->execute([$id]);
        runPlugClimate($pdo, new class { function logInfoMsg($m) {} function logErrorMsg($m) { error_log($m); } }, $id);
    } else {
        leavePlugAuto($pdo, $type, $id);
        try {
            $name = queueDeviceCommand($pdo, $type, $id, 'turn', 'on', true);
        } catch (Exception $e) {  // refused (a heater at its limit): no timer either
            cancelTimer($pdo, $type, $id);
            throw $e;
        }
        logActivity($pdo, 'user', $user, $type, (string)$id, $name, ['name' => 'timer', 'value' => $minutes]);
    }
    return $offAt;
}

// Stop a timer (it stays as it is: on). $user null: quietly, e.g. because it was switched off by hand.
function cancelTimer($pdo, $type, $id, $user = null) {
    ensureTimerTable($pdo);
    $stmt = $pdo->prepare("DELETE FROM device_timers WHERE target_type = ? AND target_id = ?");
    $stmt->execute([$type, (string)$id]);
    if ($stmt->rowCount() && $user !== null) {
        logActivity($pdo, 'user', $user, $type, (string)$id, null, ['name' => 'timer', 'value' => 0]);
    }
}

// Switch off what's due, then keep watching until near the end of this minute so a timer ends on time rather than
// at the next run. Returns how many were switched off.
function runDueTimers($pdo, $log, $untilSeconds = 50) {
    ensureTimerTable($pdo);
    $stopAt = time() + $untilSeconds;
    $count = 0;
    while (true) {
        foreach ($pdo->query("SELECT target_type, target_id FROM device_timers WHERE off_at <= NOW()")->fetchAll(PDO::FETCH_ASSOC) as $timer) {
            // Gone first, so a failure can't make it repeat
            $pdo->prepare("DELETE FROM device_timers WHERE target_type = ? AND target_id = ?")
                ->execute([$timer['target_type'], $timer['target_id']]);
            try {
                leavePlugAuto($pdo, $timer['target_type'], $timer['target_id']);  // a timer run as Auto ends in Off too
                $name = queueDeviceCommand($pdo, $timer['target_type'], $timer['target_id'], 'turn', 'off');
                logActivity($pdo, 'auto', 'Timer', $timer['target_type'], $timer['target_id'], $name, ['name' => 'turn', 'value' => 'off']);
                $log->logInfoMsg("Timer: switched " . ($name ?? $timer['target_id']) . " off");
                $count++;
            } catch (Exception $e) {
                $log->logErrorMsg("Timer failed for {$timer['target_type']} {$timer['target_id']}: " . $e->getMessage());
            }
        }
        // Automation steps waiting to carry on (shared/schedules.php) end on time too
        if (function_exists('runAutomationRuns')) runAutomationRuns($pdo, $log);
        $next = $pdo->query("SELECT UNIX_TIMESTAMP(MIN(off_at)) FROM device_timers")->fetchColumn();
        if (function_exists('nextAutomationRunAt') && ($runAt = nextAutomationRunAt($pdo)) && (!$next || $runAt < $next)) $next = $runAt;
        if (!$next || $next > $stopAt) break;
        sleep(max(1, (int)$next - time()));
    }
    return $count;
}
