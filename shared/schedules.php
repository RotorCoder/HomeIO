<?php
// Device schedules: start a scene, or turn a device or group on/off or to a brightness preset at a time of day, or at
// sunrise/sunset (with an offset), once or on chosen days of the week. A "keep" schedule instead holds that
// state for a time window (run_time to end_time, which may cross midnight) and puts it back if it changes. scripts/schedule_runner.php
// (cron, every minute) runs whatever is due. Sun times use $config['weather_location'].

require_once __DIR__ . '/schema_cache.php';  // ensure*() run once (not every request)
require_once __DIR__ . '/scenes.php';        // an automation can also start a scene (target_type 'scene')
const SCHEDULE_ACTIONS = ['on', 'off', 'low', 'medium', 'high', 'auto'];  // auto: thermostat mode (shared/climate.php)
const SCHEDULE_SCENE_ACTIONS = ['run', 'off'];  // a scene: start it, or turn off what it turns on (shared/scenes.php)
const SCHEDULE_TRIGGERS = ['time', 'sunrise', 'sunset', 'keep', 'motion', 'reading'];  // motion, reading: below
// A keep schedule corrects a device at most this often, so a device that won't stay put isn't flooded
const SCHEDULE_KEEP_RETRY_SECONDS = 120;
const SCHEDULE_MAX_OFFSET = 240;  // minutes before/after sunrise or sunset
// A run missed by up to this long (server busy, rebooting) still happens; older ones are skipped
const SCHEDULE_CATCHUP_SECONDS = 900;
const SCHEDULE_TIMEZONE = 'America/Detroit';  // same zone as shared/logger.php

function ensureScheduleTable($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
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
    // "Only if" conditions (automationConditionsMet below): a JSON list, and whether all or any must hold
    $pdo->exec("ALTER TABLE device_schedules
        ADD COLUMN IF NOT EXISTS conditions TEXT NULL,
        ADD COLUMN IF NOT EXISTS condition_match VARCHAR(3) NOT NULL DEFAULT 'all'");
    // "Then" as a sequence (runAutomationSteps below): [{type: 'set', action, fade?: seconds}, {type: 'wait', minutes}, ...];
    // null means just `action`. A run waiting between steps is kept in automation_runs.
    $pdo->exec("ALTER TABLE device_schedules ADD COLUMN IF NOT EXISTS steps TEXT NULL");
    // Each automation's own history (its editor's Activity tab): what set it off, each step, and why it didn't act
    $pdo->exec("CREATE TABLE IF NOT EXISTS automation_log (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        schedule_id INT NOT NULL,
        at DATETIME NOT NULL,
        kind VARCHAR(12) NOT NULL,
        text VARCHAR(255) NOT NULL,
        KEY idx_schedule_at (schedule_id, at)
    )");
    // Reading triggers (runReadingAutomations below): which reading of `sensor`, which way it crosses which value,
    // and whether it's past the line now (null: not checked yet, so a reading already past fires once)
    $pdo->exec("ALTER TABLE device_schedules
        MODIFY COLUMN sensor VARCHAR(64) NULL,
        ADD COLUMN IF NOT EXISTS reading VARCHAR(10) NULL,
        ADD COLUMN IF NOT EXISTS reading_op VARCHAR(5) NULL,
        ADD COLUMN IF NOT EXISTS reading_value FLOAT NULL,
        ADD COLUMN IF NOT EXISTS reading_past TINYINT(1) NULL");
    $pdo->exec("CREATE TABLE IF NOT EXISTS automation_runs (
        schedule_id INT NOT NULL PRIMARY KEY,
        next_step INT NOT NULL,
        resume_at DATETIME NOT NULL,
        source VARCHAR(30) NOT NULL DEFAULT 'Schedule'
    )");
    // Motion automations made before steps turned off after off_minutes without motion: that's now
    // "set it, wait that long, off" (each new motion starts the steps again, so the wait counts from the last)
    $pdo->exec("UPDATE device_schedules SET steps = JSON_ARRAY(JSON_OBJECT('type', 'set', 'action', action),
                    JSON_OBJECT('type', 'wait', 'minutes', off_minutes), JSON_OBJECT('type', 'set', 'action', 'off')),
                    off_minutes = NULL
                WHERE trigger_type = 'motion' AND steps IS NULL AND off_minutes IS NOT NULL AND off_minutes > 0");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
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
    $schedules = $pdo->query("SELECT * FROM device_schedules WHERE enabled = 1 AND trigger_type NOT IN ('keep', 'motion', 'reading')"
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
        $when = $schedule['trigger_type'] === 'time' ? 'At ' . date('g:i A', strtotime($due)) : ucfirst($schedule['trigger_type'])
            . ($schedule['offset_minutes'] ? ' (' . ($schedule['offset_minutes'] > 0 ? '+' : '') . $schedule['offset_minutes'] . ' min)' : '');
        if (!automationConditionsMet($pdo, $schedule, $location)) {
            logAutomation($pdo, $schedule['id'], 'skipped', "$when: its conditions weren't met, so it didn't act");
            $log->logInfoMsg("Schedule {$schedule['id']}: its conditions aren't met, so it didn't run (due $due)");
            continue;
        }
        try {
            logAutomation($pdo, $schedule['id'], 'trigger', $when);
            runAutomationSteps($pdo, $schedule, 0, 'Schedule', $log);  // its Then: one action, or steps with waits
            $log->logInfoMsg("Ran schedule {$schedule['id']} (due $due)");
            $ran++;
        } catch (Exception $e) {
            logAutomation($pdo, $schedule['id'], 'failed', 'Failed: ' . $e->getMessage());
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
        if (!automationConditionsMet($pdo, $schedule)) continue;  // its "only if" conditions don't hold now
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
                    logAutomation($pdo, $schedule['id'], 'step', 'Put it back in Auto (it had been changed)');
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
                logAutomation($pdo, $schedule['id'], 'step', 'Put ' . ($targetName ?? 'it') . ' back: ' . describeActivityCommand(['name' => $name, 'value' => $value]) . ' (it had been changed)');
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
// isn't changed); after off_minutes without motion, turn off what the automation turned on. Only on its days; light
// level, times and the rest are its "only if" conditions (automationConditionsMet). (max_lux and motion_window, its
// own light and time options before conditions, are still honored for any automation saved with them.)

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
    if ($schedule['target_type'] === 'scene') return sceneAlreadySet($pdo, $schedule['target_id']);
    if ($schedule['target_type'] === 'group') {
        $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
        $stmt->execute([$schedule['target_id']]);
        $device = (json_decode($stmt->fetchColumn() ?: '[]', true) ?: [null])[0];
    } else {
        $device = $schedule['target_id'];
    }
    if (isset(lightsFadingOff($pdo)[(string)$device])) return false;  // still lit, but on its way off
    $stmt = $pdo->prepare("SELECT powerState = 'on' OR preferredPowerState = 'on' FROM devices WHERE device = ?");
    $stmt->execute([$device]);
    return (bool)$stmt->fetchColumn();
}

// Motion started on a sensor (shared/hue_sensors.php calls this as it happens). An automation whose steps are still
// running (it lit the light and is waiting to turn it off) starts them again, so a wait counts from the last motion;
// otherwise it starts only if the light is off, so one someone set by hand is left alone.
function runMotionAutomations($pdo, $mac, $log = null) {
    ensureScheduleTable($pdo);
    $stmt = $pdo->prepare("SELECT * FROM device_schedules WHERE enabled = 1 AND trigger_type = 'motion' AND sensor = ?
        AND NOT (target_type = 'device' AND target_id IN (SELECT device FROM devices WHERE power_lock IS NOT NULL))");
    $stmt->execute([$mac]);
    $now = scheduleNow();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $schedule) {
        try {
            if (!motionAutomationReady($pdo, $schedule, $now)) continue;  // not one of its days
            $sensorName = automationSensorName($pdo, $mac);
            if (!automationConditionsMet($pdo, $schedule)) {
                logAutomation($pdo, $schedule['id'], 'skipped', "Motion on $sensorName: its conditions weren't met, so it didn't act", 10);
                continue;
            }
            $running = $pdo->prepare("SELECT 1 FROM automation_runs WHERE schedule_id = ?");
            $running->execute([$schedule['id']]);
            $restart = (bool)$running->fetchColumn();
            $first = automationSteps($schedule)[0] ?? ['type' => 'set', 'action' => $schedule['action']];
            if (!$restart && ($first['action'] ?? '') !== 'off' && motionTargetOn($pdo, $schedule)) {
                // on already, set by someone: leave it as it is
                logAutomation($pdo, $schedule['id'], 'skipped', "Motion on $sensorName: " . ($schedule['target_type'] === 'scene'
                    ? 'what the scene sets was already that way, so it was left alone' : 'it was already on (set by hand), so it was left alone'), 10);
                continue;
            }
            // Steps already running and the light still on: just restart the wait (the actions before it are done and
            // still hold, so sending them again would only repeat a command); if it was switched off meanwhile, start over
            $from = 0;
            if ($restart && motionTargetOn($pdo, $schedule)) {
                foreach (automationSteps($schedule) as $i => $step) {
                    if ($step['type'] === 'wait') { $from = $i; break; }
                }
            }
            logAutomation($pdo, $schedule['id'], 'trigger', "Motion on $sensorName" . ($restart ? ($from ? ': restarted its wait' : ': started its steps again') : ''));
            runAutomationSteps($pdo, $schedule, $from, 'Motion', $log);
            $pdo->prepare("UPDATE device_schedules SET last_run = NOW() WHERE id = ?")->execute([$schedule['id']]);
            if ($log) $log->logInfoMsg("Motion automation {$schedule['id']}: started its steps");
        } catch (Exception $e) {
            logAutomation($pdo, $schedule['id'], 'failed', 'Failed: ' . $e->getMessage());
            if ($log) $log->logErrorMsg("Motion automation {$schedule['id']} failed: " . $e->getMessage());
        }
    }
}

// ---- Reading triggers: when a sensor's temperature, humidity or light level crosses a value (drops below / rises
// above), checked every minute by the schedule runner. It fires as the reading goes past the line, then waits until the
// reading has come back past it by a margin before it can fire again, so a reading hovering on the line doesn't
// keep triggering it. A stale reading is left alone.
function readingMargin($reading, $value) {
    if ($reading === 'humidity') return 2;
    if ($reading === 'light') return max(1, abs($value) * 0.1);
    return 1;  // degrees
}

function runReadingAutomations($pdo, $log = null) {
    ensureScheduleTable($pdo);
    $schedules = $pdo->query("SELECT * FROM device_schedules WHERE enabled = 1 AND trigger_type = 'reading'
        AND NOT (target_type = 'device' AND target_id IN (SELECT device FROM devices WHERE power_lock IS NOT NULL))")->fetchAll(PDO::FETCH_ASSOC);
    $now = scheduleNow();
    $fired = 0;
    foreach ($schedules as $schedule) {
        try {
            [$value, $updated] = automationSensorReading($pdo, $schedule['sensor'], $schedule['reading']);
            if ($value === null || !$updated || time() - strtotime($updated) > CONDITION_STALE_MINUTES * 60) continue;
            $line = (float)$schedule['reading_value'];
            $below = $schedule['reading_op'] === 'below';
            $past = $below ? $value < $line : $value > $line;
            $margin = readingMargin($schedule['reading'], $line);
            $back = $below ? $value >= $line + $margin : $value <= $line - $margin;
            if ($past && !$schedule['reading_past']) {
                $pdo->prepare("UPDATE device_schedules SET reading_past = 1 WHERE id = ?")->execute([$schedule['id']]);
                if (!in_array($now->format('w'), explode(',', $schedule['days']), true)) continue;
                $unit = ['temp' => '°F', 'humidity' => '%', 'light' => ' lux'][$schedule['reading']] ?? '';
                $what = automationSensorName($pdo, $schedule['sensor']) . ' ' . ['temp' => 'temperature', 'humidity' => 'humidity', 'light' => 'light level'][$schedule['reading']]
                    . " {$value}{$unit} went {$schedule['reading_op']} {$line}{$unit}";
                if (!automationConditionsMet($pdo, $schedule)) {
                    logAutomation($pdo, $schedule['id'], 'skipped', "$what: its conditions weren't met, so it didn't act");
                    continue;
                }
                logAutomation($pdo, $schedule['id'], 'trigger', ucfirst($what));
                runAutomationSteps($pdo, $schedule, 0, 'Reading', $log);
                $pdo->prepare("UPDATE device_schedules SET last_run = NOW() WHERE id = ?")->execute([$schedule['id']]);
                if ($log) $log->logInfoMsg("Reading automation {$schedule['id']}: {$schedule['reading']} $value went {$schedule['reading_op']} $line");
                $fired++;
            } elseif ($back && $schedule['reading_past'] !== '0' && $schedule['reading_past'] !== 0) {
                // back on the other side, past the margin: it can fire again
                $pdo->prepare("UPDATE device_schedules SET reading_past = 0 WHERE id = ?")->execute([$schedule['id']]);
            }
        } catch (Exception $e) {
            logAutomation($pdo, $schedule['id'], 'failed', 'Failed: ' . $e->getMessage());
            if ($log) $log->logErrorMsg("Reading automation {$schedule['id']} failed: " . $e->getMessage());
        }
    }
    return $fired;
}

// ---- Then: an automation's steps, in order: set the target (an action), or wait some minutes. A wait is kept in
// automation_runs and picked up by runAutomationRuns (the schedule runner, waiting within its minute for it).
const AUTOMATION_MAX_STEPS = 10;

function automationSteps($schedule) {
    $steps = json_decode($schedule['steps'] ?? '', true);
    return is_array($steps) && $steps ? $steps : [['type' => 'set', 'action' => $schedule['action']]];
}

// Check and tidy steps from the editor; returns [steps JSON or null, the first action] or throws
function cleanAutomationSteps($steps, $type, $id, $pdo, $keep) {
    if (!is_array($steps) || !$steps) throw new Exception('Add something for it to do');
    if (count($steps) > AUTOMATION_MAX_STEPS) throw new Exception('Up to ' . AUTOMATION_MAX_STEPS . ' steps');
    $clean = [];
    foreach (array_values($steps) as $i => $step) {
        $n = $i + 1;
        if (($step['type'] ?? '') === 'wait') {
            $minutes = (int)($step['minutes'] ?? 0);
            if ($minutes < 1 || $minutes > 1440) throw new Exception("Step $n: wait 1 minute to 24 hours");
            $clean[] = ['type' => 'wait', 'minutes' => $minutes];
        } else {
            $action = $step['action'] ?? '';
            if (!in_array($action, $type === 'scene' ? SCHEDULE_SCENE_ACTIONS : SCHEDULE_ACTIONS, true)) throw new Exception("Step $n: pick what to do");
            if ($action === 'auto' && ($type !== 'device' || !function_exists('plugCanAuto') || !plugCanAuto($pdo, $id))) {
                throw new Exception('Set up thermostat mode in its settings (General tab) to use Auto');
            }
            // A light can take its time: on or off slowly (shared/light_fade.php). A scene has its own for starting it.
            $fade = $keep || in_array($action, ['run', 'on', 'auto'], true) ? 0 : cleanFade($step['fade'] ?? 0);
            if ($fade && !automationTargetFades($pdo, $type, $id)) $fade = 0;
            $clean[] = ['type' => 'set', 'action' => $action] + ($fade ? ['fade' => $fade] : []);
        }
    }
    $sets = array_values(array_filter($clean, fn($s) => $s['type'] === 'set'));
    if (!$sets) throw new Exception('Add something for it to do');
    if ($keep && count($clean) > 1) throw new Exception('Keep during holds one state: it has no waits or further steps');
    return [count($clean) === 1 && empty($clean[0]['fade']) ? null : json_encode($clean), $sets[0]['action']];
}

// Whether an automation's target has a light that can fade
function automationTargetFades($pdo, $type, $id) {
    $fades = lightsThatFade($pdo);
    if ($type === 'device') return isset($fades[(string)$id]);
    if ($type === 'scene') return (bool)$fades;  // (its lights that can't just switch off)
    $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
    $stmt->execute([$id]);
    return (bool)array_intersect_key(array_flip(array_map('strval', json_decode($stmt->fetchColumn() ?: '[]', true) ?: [])), $fades);
}

// Set the automation's target to one action ('on', 'off', 'low' ... or 'auto' for thermostat mode)
function applyAutomationAction($pdo, $schedule, $action, $source, $log = null, $fade = 0) {
    $over = $fade ? ['fade' => $fade] : [];
    if ($schedule['target_type'] === 'scene') {
        $result = requestScene($schedule['target_id'], $source, ['off' => $action === 'off'] + $over);
        logAutomation($pdo, $schedule['id'], 'step', ($action === 'off' ? "Turned off what {$result['name']} turns on" . ($fade ? ' over ' . describeFade($fade) : '') : "Started {$result['name']}")
            . ($result['problems'] ? '. Not set: ' . implode('. ', $result['problems']) : ''));
        return;
    }
    if ($action === 'auto') {
        enterPlugAuto($pdo, $schedule['target_id'], 'auto', $source, $log);
        logAutomation($pdo, $schedule['id'], 'step', 'Set to Auto (thermostat mode)');
        return;
    }
    leavePlugAuto($pdo, $schedule['target_type'], $schedule['target_id']);  // On or Off leaves Auto
    [$name, $value] = scheduleCommand($pdo, $schedule['target_type'], $schedule['target_id'], $action);
    $targetName = queueDeviceCommand($pdo, $schedule['target_type'], $schedule['target_id'], $name, $value, false, $fade);
    logActivity($pdo, 'auto', $source, $schedule['target_type'], $schedule['target_id'], $targetName, ['name' => $name, 'value' => $value] + $over);
    logAutomation($pdo, $schedule['id'], 'step', ucfirst(describeActivityCommand(['name' => $name, 'value' => $value] + $over)));
}

// One line of an automation's history. dedupeMinutes: skip it if the same line was noted that recently (a busy
// motion sensor that keeps being skipped for the same reason shouldn't fill the list)
function logAutomation($pdo, $scheduleId, $kind, $text, $dedupeMinutes = 0) {
    try {
        if ($dedupeMinutes > 0) {
            $stmt = $pdo->prepare("SELECT 1 FROM automation_log WHERE schedule_id = ? AND text = ? AND at > NOW() - INTERVAL ? MINUTE LIMIT 1");
            $stmt->execute([$scheduleId, mb_substr($text, 0, 255), $dedupeMinutes]);
            if ($stmt->fetchColumn()) return;
        }
        $pdo->prepare("INSERT INTO automation_log (schedule_id, at, kind, text) VALUES (?, NOW(), ?, ?)")
            ->execute([$scheduleId, $kind, mb_substr($text, 0, 255)]);
        if (mt_rand(1, 500) === 1) $pdo->exec("DELETE FROM automation_log WHERE at < NOW() - INTERVAL 30 DAY");
    } catch (Exception $e) {
        error_log('HomeIO automation log: ' . $e->getMessage());
    }
}

function automationSensorName($pdo, $sensor) {
    $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(display_name, ''), name) FROM thermometers WHERE mac = ?");
    $stmt->execute([$sensor]);
    $name = $stmt->fetchColumn();
    if (!$name && strpos((string)$sensor, 'thermostat:') === 0) {
        $stmt = $pdo->prepare("SELECT name FROM sensi_thermostats WHERE id = ?");
        $stmt->execute([substr($sensor, strlen('thermostat:'))]);
        $name = $stmt->fetchColumn();
    }
    return $name ?: 'sensor';
}

// Run the steps from $from until a wait (kept for later) or the end (any earlier run of it is replaced)
function runAutomationSteps($pdo, $schedule, $from, $source, $log = null) {
    $steps = automationSteps($schedule);
    $pdo->prepare("DELETE FROM automation_runs WHERE schedule_id = ?")->execute([$schedule['id']]);
    for ($i = $from; $i < count($steps); $i++) {
        $step = $steps[$i];
        if ($step['type'] === 'wait') {
            if ($i + 1 >= count($steps)) return;  // a wait at the end has nothing to wait for
            $pdo->prepare("INSERT INTO automation_runs (schedule_id, next_step, resume_at, source) VALUES (?, ?, NOW() + INTERVAL ? MINUTE, ?)")
                ->execute([$schedule['id'], $i + 1, (int)$step['minutes'], $source]);
            $minutes = (int)$step['minutes'];
            logAutomation($pdo, $schedule['id'], 'wait', 'Waiting ' . ($minutes < 60 ? "$minutes min" : ($minutes / 60) . ' h'));
            return;
        }
        applyAutomationAction($pdo, $schedule, $step['action'], $source, $log, (int)($step['fade'] ?? 0));
    }
}

// Carry on any run whose wait is over (an automation switched off or deleted meanwhile is dropped)
function runAutomationRuns($pdo, $log = null) {
    ensureScheduleTable($pdo);
    $due = $pdo->query("SELECT r.*, s.id AS sid, s.enabled FROM automation_runs r LEFT JOIN device_schedules s ON s.id = r.schedule_id
                        WHERE r.resume_at <= NOW()")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($due as $run) {
        if (!$run['sid'] || !$run['enabled']) {
            $pdo->prepare("DELETE FROM automation_runs WHERE schedule_id = ?")->execute([$run['schedule_id']]);
            continue;
        }
        $stmt = $pdo->prepare("SELECT * FROM device_schedules WHERE id = ?");
        $stmt->execute([$run['schedule_id']]);
        $schedule = $stmt->fetch(PDO::FETCH_ASSOC);
        try {
            logAutomation($pdo, $schedule['id'], 'wait', 'Wait over, carrying on');
            runAutomationSteps($pdo, $schedule, (int)$run['next_step'], $run['source'], $log);
            if ($log) $log->logInfoMsg("Automation {$schedule['id']}: carried on after its wait");
        } catch (Exception $e) {
            $pdo->prepare("DELETE FROM automation_runs WHERE schedule_id = ?")->execute([$run['schedule_id']]);
            if ($log) $log->logErrorMsg("Automation {$schedule['id']} step failed: " . $e->getMessage());
        }
    }
    return count($due);
}

// When the next run carries on (Unix time), or null: the schedule runner waits within its minute for it
function nextAutomationRunAt($pdo) {
    $next = $pdo->query("SELECT UNIX_TIMESTAMP(MIN(resume_at)) FROM automation_runs")->fetchColumn();
    return $next ? (int)$next : null;
}

// ---- "Only if" conditions on an automation, joined by AND (condition_match 'all') or OR ('any'):
//   {type: 'time', from: 'HH:MM', until: 'HH:MM'}                       now is in that window (may cross midnight)
//   {type: 'sun', when: 'dark' | 'light'}                                after sunset and before sunrise, or between
//   {type: 'device', target_type: 'device' | 'group', target_id, state: 'on' | 'off'}
//   {type: 'sensor', sensor, reading: 'temp' | 'humidity' | 'light', op: 'above' | 'below', value}
//                                         sensor: a thermometer's mac or "thermostat:<id>"; a stale reading fails it
//   {type: 'motion', sensor, seen: true | false, minutes}                 motion was / wasn't seen in the last N min
//   {type: 'group', match: 'all' | 'any', conditions: [...]}              a nested group with its own AND / OR
//                                                                         (up to CONDITION_MAX_DEPTH levels)
const CONDITION_TYPES = ['time', 'sun', 'device', 'sensor', 'motion', 'group'];
const CONDITION_MAX_DEPTH = 3;
const CONDITION_MAX_TOTAL = 20;
const CONDITION_STALE_MINUTES = 30;  // a sensor reading older than this doesn't count

// Check and tidy a list of conditions from the editor; returns it ready to store (JSON), or throws
function cleanAutomationConditions($conditions) {
    if (!is_array($conditions)) return null;
    $total = 0;
    $clean = cleanConditionList($conditions, 1, $total);
    return $clean ? json_encode($clean) : null;
}

// One level of conditions (a group's, or the automation's own), checked and tidied; $total counts every condition
function cleanConditionList($conditions, $depth, &$total, $where = '') {
    $validTime = fn($t) => is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
    $clean = [];
    foreach (array_values($conditions) as $i => $c) {
        $n = $where . ($i + 1);
        if (++$total > CONDITION_MAX_TOTAL) throw new Exception('Up to ' . CONDITION_MAX_TOTAL . ' conditions');
        switch ($c['type'] ?? '') {
            case 'group':
                if ($depth >= CONDITION_MAX_DEPTH) throw new Exception('Groups go up to ' . CONDITION_MAX_DEPTH . ' levels deep');
                $inner = cleanConditionList(is_array($c['conditions'] ?? null) ? $c['conditions'] : [], $depth + 1, $total, "$n.");
                if ($inner) $clean[] = ['type' => 'group', 'match' => ($c['match'] ?? '') === 'any' ? 'any' : 'all', 'conditions' => $inner];
                break;
            case 'time':
                if (!$validTime($c['from'] ?? null) || !$validTime($c['until'] ?? null) || $c['from'] === $c['until']) {
                    throw new Exception("Condition $n: pick two different times");
                }
                $clean[] = ['type' => 'time', 'from' => $c['from'], 'until' => $c['until']];
                break;
            case 'sun':
                $clean[] = ['type' => 'sun', 'when' => ($c['when'] ?? '') === 'light' ? 'light' : 'dark'];
                break;
            case 'device':
                if (!in_array($c['target_type'] ?? '', ['device', 'group'], true) || empty($c['target_id'])) {
                    throw new Exception("Condition $n: pick a device or group");
                }
                $clean[] = ['type' => 'device', 'target_type' => $c['target_type'], 'target_id' => (string)$c['target_id'],
                            'state' => ($c['state'] ?? '') === 'off' ? 'off' : 'on'];
                break;
            case 'sensor':
                if (empty($c['sensor']) || !in_array($c['reading'] ?? '', ['temp', 'humidity', 'light'], true) || !is_numeric($c['value'] ?? null)) {
                    throw new Exception("Condition $n: pick a sensor, a reading and a value");
                }
                $clean[] = ['type' => 'sensor', 'sensor' => (string)$c['sensor'], 'reading' => $c['reading'],
                            'op' => ($c['op'] ?? '') === 'below' ? 'below' : 'above', 'value' => (float)$c['value']];
                break;
            case 'motion':
                if (empty($c['sensor'])) throw new Exception("Condition $n: pick the motion sensor");
                $clean[] = ['type' => 'motion', 'sensor' => (string)$c['sensor'], 'seen' => !empty($c['seen']),
                            'minutes' => max(1, min(1440, (int)($c['minutes'] ?? 5)))];
                break;
            default:
                throw new Exception("Condition $n: unknown kind");
        }
    }
    return $clean;
}

function automationConditionsMet($pdo, $schedule, $location = null) {
    $conditions = json_decode($schedule['conditions'] ?? '', true);
    if (!is_array($conditions) || !$conditions) return true;
    if ($location === null) {
        global $config;
        $location = $config['weather_location'] ?? null;
    }
    return conditionListMet($pdo, $conditions, ($schedule['condition_match'] ?? 'all') === 'any', $location);
}

// A list of conditions: all of them (AND) or any one (OR); an empty group counts as met
function conditionListMet($pdo, $conditions, $any, $location) {
    if (!$conditions) return true;
    foreach ($conditions as $condition) {
        try {
            $met = automationConditionMet($pdo, $condition, $location);
        } catch (Exception $e) {
            $met = false;
        }
        if ($any && $met) return true;
        if (!$any && !$met) return false;
    }
    return !$any;
}

function automationConditionMet($pdo, $c, $location) {
    $now = scheduleNow();
    switch ($c['type']) {
        case 'group':
            return conditionListMet($pdo, $c['conditions'] ?? [], ($c['match'] ?? 'all') === 'any', $location);
        case 'time':
            $time = $now->format('H:i');
            return $c['from'] < $c['until'] ? ($time >= $c['from'] && $time < $c['until'])
                : ($time >= $c['from'] || $time < $c['until']);
        case 'sun':
            $sun = scheduleSunTimes($now->format('Y-m-d'), $location);
            if (!$sun) return false;
            $dark = $now < $sun['sunrise'] || $now >= $sun['sunset'];
            return $c['when'] === 'dark' ? $dark : !$dark;
        case 'device':
            if ($c['target_type'] === 'group') {
                $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
                $stmt->execute([$c['target_id']]);
                $devices = json_decode($stmt->fetchColumn() ?: '[]', true) ?: [];
                if (!$devices) return false;
                $marks = implode(',', array_fill(0, count($devices), '?'));
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM devices WHERE device IN ($marks) AND powerState = 'on'");
                $stmt->execute(array_values($devices));
                $on = (int)$stmt->fetchColumn() > 0;  // a group is on while any of it is
            } else {
                $stmt = $pdo->prepare("SELECT powerState FROM devices WHERE device = ?");
                $stmt->execute([$c['target_id']]);
                $on = $stmt->fetchColumn() === 'on';
            }
            return $c['state'] === 'on' ? $on : !$on;
        case 'sensor':
            [$value, $updated] = automationSensorReading($pdo, $c['sensor'], $c['reading']);
            if ($value === null || !$updated || time() - strtotime($updated) > CONDITION_STALE_MINUTES * 60) return false;
            return $c['op'] === 'above' ? $value > $c['value'] : $value < $c['value'];
        case 'motion':
            $stmt = $pdo->prepare("SELECT motion, motion_at FROM hue_sensors WHERE mac = ?");
            $stmt->execute([$c['sensor']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) return false;
            $seen = $row['motion'] || ($row['motion_at'] && time() - strtotime($row['motion_at']) <= $c['minutes'] * 60);
            return $c['seen'] ? (bool)$seen : !$seen;
    }
    return false;
}

// A sensor's reading and when it was taken: [value, updated] (value null when it has none)
function automationSensorReading($pdo, $sensor, $reading) {
    if ($reading === 'light') {
        $stmt = $pdo->prepare("SELECT light_lux, light_at FROM hue_sensors WHERE mac = ?");
        $stmt->execute([$sensor]);
        $row = $stmt->fetch(PDO::FETCH_NUM);
        // light is reported as it changes: while the sensor's thermometer row is fresh, the last level stands
        if ($row) {
            $stmt = $pdo->prepare("SELECT updated FROM thermometers WHERE mac = ?");
            $stmt->execute([$sensor]);
            return [$row[0] !== null ? (float)$row[0] : null, $stmt->fetchColumn() ?: $row[1]];
        }
        return [null, null];
    }
    $column = $reading === 'humidity' ? 'humidity' : 'temp';
    if (strpos($sensor, 'thermostat:') === 0) {
        $stmt = $pdo->prepare("SELECT $column, updated FROM sensi_thermostats WHERE id = ?");
        $stmt->execute([substr($sensor, strlen('thermostat:'))]);
    } else {
        $stmt = $pdo->prepare("SELECT $column, updated FROM thermometers WHERE mac = ?");
        $stmt->execute([$sensor]);
    }
    $row = $stmt->fetch(PDO::FETCH_NUM);
    return $row ? [$row[0] !== null ? (float)$row[0] : null, $row[1]] : [null, null];
}
