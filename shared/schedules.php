<?php
// Device schedules: turn a device or group on/off or to a brightness preset at a time of day, or at
// sunrise/sunset (with an offset), once or on chosen days of the week. scripts/schedule_runner.php
// (cron, every minute) runs whatever is due. Sun times use $config['weather_location'].

const SCHEDULE_ACTIONS = ['on', 'off', 'low', 'medium', 'high'];
const SCHEDULE_TRIGGERS = ['time', 'sunrise', 'sunset'];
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
        ADD COLUMN IF NOT EXISTS offset_minutes SMALLINT NOT NULL DEFAULT 0 AFTER run_time");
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

    $schedules = $pdo->query("SELECT * FROM device_schedules WHERE enabled = 1")->fetchAll(PDO::FETCH_ASSOC);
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
