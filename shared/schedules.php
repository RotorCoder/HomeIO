<?php
// Device schedules: turn a device or group on/off or to a brightness preset at a time of day, or at
// sunrise/sunset (with an offset), once or on chosen days of the week. A "keep" schedule instead holds that
// state for a time window (run_time to end_time, which may cross midnight) and puts it back if it changes. scripts/schedule_runner.php
// (cron, every minute) runs whatever is due. Sun times use $config['weather_location'].

const SCHEDULE_ACTIONS = ['on', 'off', 'low', 'medium', 'high', 'auto'];  // auto: thermostat mode (shared/climate.php)
const SCHEDULE_TRIGGERS = ['time', 'sunrise', 'sunset', 'keep', 'motion'];  // motion: runMotionAutomations below
// A keep schedule corrects a device at most this often, so a device that won't stay put isn't flooded
const SCHEDULE_KEEP_RETRY_SECONDS = 120;
const SCHEDULE_MAX_OFFSET = 240;  // minutes before/after sunrise or sunset
// A run missed by up to this long (server busy, rebooting) still happens; older ones are skipped
const SCHEDULE_CATCHUP_SECONDS = 900;
const SCHEDULE_TIMEZONE = 'America/Detroit';  // same zone as shared/logger.php

function ensureScheduleTable($pdo) {
    static $done = false;
    if ($done) return;
    // trigger_type: 'time' (run_time) or 'sunrise'/'sunset' plus offset_minutes (negative = before).
    // days: weekday numbers 0 (Sunday) to 6 as "1,3,5"; empty means run once, on run_date.
    // last_run: occurrences at or before it are done (set to now on save so a time already past today
    // doesn't run straight away).
    $pdo->exec("CREATE TABLE IF NOT EXISTS device_schedules (
        id INT AUTO_INCREMENT PRIMARY KEY,
        target_type VARCHAR(10) NOT NULL,
        target_id VARCHAR(64) NOT NULL,
        action VARCHAR(10) NOT NULL,
        trigger_type VARCHAR(8) NOT NULL DEFAULT 'time',
        run_time TIME NOT NULL,
        offset_minutes SMALLINT NOT NULL DEFAULT 0,
        days VARCHAR(13) NOT NULL DEFAULT '',
        run_date DATE NULL,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        last_run DATETIME NULL,
        created_by VARCHAR(50),
        created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_target (target_type, target_id)
    )");
    // Tables made before sunrise/sunset schedules
    $pdo->exec("ALTER TABLE device_schedules
        ADD COLUMN IF NOT EXISTS trigger_type VARCHAR(8) NOT NULL DEFAULT 'time' AFTER action,
        ADD COLUMN IF NOT EXISTS offset_minutes SMALLINT NOT NULL DEFAULT 0 AFTER run_time,
        ADD COLUMN IF NOT EXISTS end_time TIME NULL AFTER offset_minutes");
    // Motion automations: the sensor (thermometers.mac of a Hue motion sensor), minutes without motion before turning
    // off (null: never), the lux it must be at or under (null: any light), whether run_time-end_time limits it, and
    // whether it turned the target on (so only what it turned on is turned off again)
    $pdo->exec("ALTER TABLE device_schedules
        ADD COLUMN IF NOT EXISTS sensor VARCHAR(17) NULL,
        ADD COLUMN IF NOT EXISTS off_minutes SMALLINT NULL,
        ADD COLUMN IF NOT EXISTS max_lux FLOAT NULL,
        ADD COLUMN IF NOT EXISTS motion_window TINYINT(1) NOT NULL DEFAULT 0,
        ADD COLUMN IF NOT EXISTS motion_on TINYINT(1) NOT NULL DEFAULT 0");
    $done = true;
}

function scheduleNow() {
    return new DateTime('now', new DateTimeZone(SCHEDULE_TIMEZONE));
}

// Sunrise and sunset on $date ('Y-m-d') as DateTimes, or null if the location isn't set
function scheduleSunTimes($date, $location) {
    if (empty($location['lat']) && empty($location['lon'])) {
        return null;
    }
    $zone = new DateTimeZone(SCHEDULE_TIMEZONE);
    $noon = new DateTime("$date 12:00:00", $zone);
    $sun = date_sun_info($noon->getTimestamp(), (float)$location['lat'], (float)$location['lon']);
    if (!is_int($sun['sunrise'] ?? null) || !is_int($sun['sunset'] ?? null)) {
        return null;  // no sunrise or sunset that day (polar day/night)
    }
    return [
        'sunrise' => (new DateTime('@' . $sun['sunrise']))->setTimezone($zone),
        'sunset' => (new DateTime('@' . $sun['sunset']))->setTimezone($zone),
    ];
}

// When a schedule runs for $date, as 'Y-m-d H:i:s' (an offset can move it to another day), or null
function scheduleRunAt($trigger, $time, $offset, $date, $location) {
    if ($trigger === 'time') {
        return $date . ' ' . (strlen($time) === 5 ? "$time:00" : $time);
    }
    $sun = scheduleSunTimes($date, $location);
    if (!$sun) {
        return null;
    }
    $at = clone $sun[$trigger];
    $at->setTime((int)$at->format('H'), (int)$at->format('i'), 0);  // whole minutes, like set times
    $at->modify(((int)$offset >= 0 ? '+' : '') . (int)$offset . ' minutes');
    return $at->format('Y-m-d H:i:s');
}

// A one-time schedule runs today if its time is still ahead, otherwise tomorrow
function scheduleOnceDate($trigger, $time, $offset, $location) {
    $now = scheduleNow();
    $date = $now->format('Y-m-d');
    $runAt = scheduleRunAt($trigger, $time, $offset, $date, $location);
    if ($runAt === null || $runAt <= $now->format('Y-m-d H:i:s')) {
        $date = (clone $now)->modify('+1 day')->format('Y-m-d');
    }
    return $date;
}

// The command an action sends; brightness presets are looked up when it runs, so changing a device's
// Low/Medium/High percentages also changes its schedules. A group uses its first device's presets,
// like its card does.
function scheduleCommand($pdo, $type, $id, $action) {
    if ($action === 'on' || $action === 'off') {
        return ['turn', $action];
    }
    if ($type === 'group') {
        $stmt = $pdo->prepare("
            SELECT d.low, d.medium, d.high FROM device_groups dg
            JOIN devices d ON d.device = JSON_UNQUOTE(JSON_EXTRACT(dg.devices, '$[0]'))
            WHERE dg.id = ?
        ");
    } else {
        $stmt = $pdo->prepare("SELECT low, medium, high FROM devices WHERE device = ?");
    }
    $stmt->execute([$id]);
    $presets = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $defaults = ['low' => 25, 'medium' => 50, 'high' => 100];
    return ['brightness', (int)($presets[$action] ?? $defaults[$action])];
}

// Run every schedule that is due; returns how many ran
function runDueSchedules($pdo, $log, $location) {
    ensureScheduleTable($pdo);
    $now = scheduleNow();
    $nowStr = $now->format('Y-m-d H:i:s');
    $oldest = (clone $now)->modify('-' . SCHEDULE_CATCHUP_SECONDS . ' seconds')->format('Y-m-d H:i:s');
    $ran = 0;

    // Devices set to stay on have no schedules running (their schedules are switched off; this also covers any left on)
    if (function_exists('ensurePowerLock')) ensurePowerLock($pdo);
    $schedules = $pdo->query("SELECT * FROM device_schedules WHERE enabled = 1 AND trigger_type NOT IN ('keep', 'motion')"
        . " AND NOT (target_type = 'device' AND target_id IN (SELECT device FROM devices WHERE power_lock IS NOT NULL))")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($schedules as $schedule) {
        $repeating = $schedule['days'] !== '';
        if ($repeating) {
            // Yesterday too: an offset after a late sunset can land after midnight
            $dates = [];
            foreach ([(clone $now)->modify('-1 day'), $now] as $day) {
                if (in_array($day->format('w'), explode(',', $schedule['days']), true)) {
                    $dates[] = $day->format('Y-m-d');
                }
            }
        } else {
            $dates = [$schedule['run_date']];
        }

        // The earliest run that has come and isn't done yet (sun times are null without a location)
        $due = null;
        foreach ($dates as $date) {
            $runAt = scheduleRunAt($schedule['trigger_type'], $schedule['run_time'], $schedule['offset_minutes'], $date, $location);
            if ($runAt !== null && $runAt <= $nowStr && ($schedule['last_run'] === null || $runAt > $schedule['last_run'])) {
                $due = $runAt;
                break;
            }
        }
        if ($due === null) {
            continue;  // not yet, or already done
        }
        if ($due < $oldest) {
            // Missed (server was down): a one-time schedule is spent, a repeating one waits for its next day
            if ($repeating) {
                $pdo->prepare("UPDATE device_schedules SET last_run = ? WHERE id = ?")->execute([$due, $schedule['id']]);
            } else {
                $pdo->prepare("UPDATE device_schedules SET last_run = ?, enabled = 0 WHERE id = ?")->execute([$due, $schedule['id']]);
            }
            $log->logInfoMsg("Skipped schedule {$schedule['id']} ({$schedule['target_type']} {$schedule['target_id']}): missed at $due");
            continue;
        }

        // Mark it done first, so a failure can't make it repeat every minute
        $pdo->prepare("UPDATE device_schedules SET last_run = ?" . ($repeating ? '' : ', enabled = 0') . " WHERE id = ?")
            ->execute([$due, $schedule['id']]);
        try {
            if ($schedule['action'] === 'auto') {
                // Thermostat mode: the plug switches itself for its sensor from now on
                enterPlugAuto($pdo, $schedule['target_id'], 'auto', 'Schedule', $log);
                $log->logInfoMsg("Ran schedule {$schedule['id']}: {$schedule['target_id']} to Auto (due $due)");
                $ran++;
                continue;
            }
            leavePlugAuto($pdo, $schedule['target_type'], $schedule['target_id']);  // On or Off leaves Auto
            [$name, $value] = scheduleCommand($pdo, $schedule['target_type'], $schedule['target_id'], $schedule['action']);
            $targetName = queueDeviceCommand($pdo, $schedule['target_type'], $schedule['target_id'], $name, $value);
            logActivity($pdo, 'auto', 'Schedule', $schedule['target_type'], $schedule['target_id'], $targetName,
                ['name' => $name, 'value' => $value]);
            $log->logInfoMsg("Ran schedule {$schedule['id']}: " . ($targetName ?? $schedule['target_id']) . " $name $value (due $due)");
            $ran++;
        } catch (Exception $e) {
            $log->logErrorMsg("Schedule {$schedule['id']} failed: " . $e->getMessage());
        }
    }
    return $ran;
}

// Whether a keep schedule's window is on now: from run_time to end_time on its days, a window that crosses
// midnight belonging to the day it starts
function scheduleKeepActive($schedule, DateTime $now) {
    $days = $schedule['days'] === '' ? [] : explode(',', $schedule['days']);
    $start = substr($schedule['run_time'], 0, 5);
    $end = substr((string)$schedule['end_time'], 0, 5);
    $time = $now->format('H:i');
    $today = $now->format('w');
    $yesterday = (clone $now)->modify('-1 day')->format('w');
    if ($start < $end) {
        return in_array($today, $days, true) && $time >= $start && $time < $end;
    }
    // Crosses midnight: the evening part is today's window, the morning part yesterday's
    return ($time >= $start && in_array($today, $days, true)) || ($time < $end && in_array($yesterday, $days, true));
}

// Whether a device is already as the keep schedule wants (its last reported state); offline devices count as
// fine, since a command can't reach them
function scheduleKeepSatisfied($device, $name, $value) {
    if (empty($device['online'])) return true;
    $on = ($device['powerState'] ?? '') === 'on';
    if ($name === 'turn') return $on === ($value === 'on');
    return $on && abs((int)$device['brightness'] - (int)$value) <= 3;  // brightness: on, at that level
}

// Put back any device a keep schedule's window says should be otherwise; returns how many were corrected
function runKeepSchedules($pdo, $log) {
    ensureScheduleTable($pdo);
    $now = scheduleNow();
    $corrected = 0;
    if (function_exists('ensurePowerLock')) ensurePowerLock($pdo);
    $schedules = $pdo->query("SELECT * FROM device_schedules WHERE enabled = 1 AND trigger_type = 'keep' AND end_time IS NOT NULL"
        . " AND NOT (target_type = 'device' AND target_id IN (SELECT device FROM devices WHERE power_lock IS NOT NULL))")
        ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($schedules as $schedule) {
        if (!scheduleKeepActive($schedule, $now)) continue;
        if ($schedule['last_run'] !== null && $now->getTimestamp() - strtotime($schedule['last_run']) < SCHEDULE_KEEP_RETRY_SECONDS) continue;

        if ($schedule['target_type'] === 'group') {
            $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
            $stmt->execute([$schedule['target_id']]);
            $members = json_decode($stmt->fetchColumn() ?: '[]', true) ?: [];
        } else {
            $members = [$schedule['target_id']];
        }
        foreach ($members as $deviceId) {
            $stmt = $pdo->prepare("SELECT device, online, powerState, brightness FROM devices WHERE device = ?");
            $stmt->execute([$deviceId]);
            $device = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$device) continue;
            if ($schedule['action'] === 'auto') {
                // Keep in Auto: put it back in Auto if it was switched to On or Off
                $climate = getPlugClimate($pdo, $deviceId);
                if (!$climate || !$climate['enabled'] || $climate['auto']) continue;
                $pdo->prepare("UPDATE device_schedules SET last_run = ? WHERE id = ?")->execute([$now->format('Y-m-d H:i:s'), $schedule['id']]);
                try {
                    enterPlugAuto($pdo, $deviceId, 'auto', 'Schedule (keep)', $log);
                    $corrected++;
                } catch (Exception $e) {
                    $log->logErrorMsg("Keep schedule {$schedule['id']} failed: " . $e->getMessage());
                }
                continue;
            }
            // Each light's own preset, like the dashboard buttons
            [$name, $value] = scheduleCommand($pdo, 'device', $deviceId, $schedule['action']);
            if (scheduleKeepSatisfied($device, $name, $value)) continue;

            $pdo->prepare("UPDATE device_schedules SET last_run = ? WHERE id = ?")->execute([$now->format('Y-m-d H:i:s'), $schedule['id']]);
            try {
                leavePlugAuto($pdo, 'device', $deviceId);
                $targetName = queueDeviceCommand($pdo, 'device', $deviceId, $name, $value);
                logActivity($pdo, 'auto', 'Schedule (keep)', 'device', $deviceId, $targetName, ['name' => $name, 'value' => $value]);
                $log->logInfoMsg("Keep schedule {$schedule['id']}: put " . ($targetName ?? $deviceId) . " back to $name $value");
                $corrected++;
            } catch (Exception $e) {
                $log->logErrorMsg("Keep schedule {$schedule['id']} failed: " . $e->getMessage());
            }
        }
    }
    return $corrected;
}

// ---- Motion automations: when a motion sensor sees motion, set the target (only if it's off, so a light someone set
// isn't changed); after off_minutes without motion, turn off what the automation turned on. Optional: only at or
// under max_lux (the sensor's light level), only on its days, only in its window (run_time to end_time).

// Whether a motion automation applies now (days, window, light)
function motionAutomationReady($pdo, $schedule, DateTime $now) {
    if ($schedule['motion_window'] && $schedule['end_time'] !== null) {
        // only in its window, on its days (a window crossing midnight belongs to the day it starts)
        if (!scheduleKeepActive($schedule, $now)) return false;
    } elseif (!in_array($now->format('w'), explode(',', $schedule['days']), true)) {
        return false;
    }
    if ($schedule['max_lux'] !== null) {
        $stmt = $pdo->prepare("SELECT light_lux FROM hue_sensors WHERE mac = ?");
        $stmt->execute([$schedule['sensor']]);
        $lux = $stmt->fetchColumn();
        if ($lux !== false && $lux !== null && (float)$lux > (float)$schedule['max_lux']) return false;  // light enough
    }
    return true;
}

// Whether the target is on (a group by its first member): what it last reported, or what HomeIO last told it.
// Some devices (Govee through its cloud) take a while to report a change, so "told to be on" counts as on.
function motionTargetOn($pdo, $schedule) {
    if ($schedule['target_type'] === 'group') {
        $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
        $stmt->execute([$schedule['target_id']]);
        $device = (json_decode($stmt->fetchColumn() ?: '[]', true) ?: [null])[0];
    } else {
        $device = $schedule['target_id'];
    }
    $stmt = $pdo->prepare("SELECT powerState = 'on' OR preferredPowerState = 'on' FROM devices WHERE device = ?");
    $stmt->execute([$device]);
    return (bool)$stmt->fetchColumn();
}

// Motion started on a sensor (shared/hue_sensors.php calls this as it happens)
function runMotionAutomations($pdo, $mac, $log = null) {
    ensureScheduleTable($pdo);
    $stmt = $pdo->prepare("SELECT * FROM device_schedules WHERE enabled = 1 AND trigger_type = 'motion' AND sensor = ?
        AND NOT (target_type = 'device' AND target_id IN (SELECT device FROM devices WHERE power_lock IS NOT NULL))");
    $stmt->execute([$mac]);
    $now = scheduleNow();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $schedule) {
        try {
            if (!motionAutomationReady($pdo, $schedule, $now)) continue;
            if ($schedule['action'] === 'off') {
                if (!motionTargetOn($pdo, $schedule)) continue;
            } elseif ($schedule['motion_on'] || motionTargetOn($pdo, $schedule)) {
                continue;  // it's on already (turned on by this, or set by someone): leave it as it is
            }
            if ($schedule['action'] === 'auto') {
                enterPlugAuto($pdo, $schedule['target_id'], 'auto', 'Motion', $log);
            } else {
                leavePlugAuto($pdo, $schedule['target_type'], $schedule['target_id']);
                [$name, $value] = scheduleCommand($pdo, $schedule['target_type'], $schedule['target_id'], $schedule['action']);
                $targetName = queueDeviceCommand($pdo, $schedule['target_type'], $schedule['target_id'], $name, $value);
                logActivity($pdo, 'auto', 'Motion', $schedule['target_type'], $schedule['target_id'], $targetName, ['name' => $name, 'value' => $value]);
            }
            $pdo->prepare("UPDATE device_schedules SET motion_on = ?, last_run = NOW() WHERE id = ?")
                ->execute([$schedule['action'] === 'off' ? 0 : 1, $schedule['id']]);
            if ($log) $log->logInfoMsg("Motion automation {$schedule['id']}: {$schedule['action']}");
        } catch (Exception $e) {
            if ($log) $log->logErrorMsg("Motion automation {$schedule['id']} failed: " . $e->getMessage());
        }
    }
}

// Every minute: turn off what a motion automation turned on once its sensor has had no motion for off_minutes
function runMotionOffTimers($pdo, $log = null) {
    ensureScheduleTable($pdo);
    $rows = $pdo->query("SELECT s.*, h.motion, h.motion_at FROM device_schedules s JOIN hue_sensors h ON h.mac = s.sensor
                         WHERE s.trigger_type = 'motion' AND s.motion_on = 1")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $schedule) {
        try {
            if (!motionTargetOn($pdo, $schedule) && $schedule['action'] !== 'auto'
                && (!$schedule['last_run'] || time() - strtotime($schedule['last_run']) > 180)) {
                // switched off some other way (allowing a slow device a few minutes to report): nothing left to turn off
                $pdo->prepare("UPDATE device_schedules SET motion_on = 0 WHERE id = ?")->execute([$schedule['id']]);
                continue;
            }
            if ($schedule['off_minutes'] === null || (int)$schedule['off_minutes'] <= 0 || $schedule['motion']) continue;
            if ($schedule['motion_at'] && time() - strtotime($schedule['motion_at']) < (int)$schedule['off_minutes'] * 60) continue;
            leavePlugAuto($pdo, $schedule['target_type'], $schedule['target_id']);
            $targetName = queueDeviceCommand($pdo, $schedule['target_type'], $schedule['target_id'], 'turn', 'off');
            logActivity($pdo, 'auto', 'Motion (no motion)', $schedule['target_type'], $schedule['target_id'], $targetName, ['name' => 'turn', 'value' => 'off']);
            $pdo->prepare("UPDATE device_schedules SET motion_on = 0 WHERE id = ?")->execute([$schedule['id']]);
            if ($log) $log->logInfoMsg("Motion automation {$schedule['id']}: off after {$schedule['off_minutes']} min without motion");
        } catch (Exception $e) {
            if ($log) $log->logErrorMsg("Motion automation {$schedule['id']} off failed: " . $e->getMessage());
        }
    }
}
