<?php
// Power readings from plugs that measure them (VeSync and Kasa outlets), and appliances watched through them.
//
// recordPowerReading() is called with every reading: it saves the latest on the device, adds one to
// device_power_log about once a minute (the Power graph), and moves an appliance between idle and running.
//
// An appliance (washer, dryer or other, set in the plug's settings) is running once it draws at least its
// threshold, and done once it has stayed below it for its idle minutes, so pauses mid-cycle (a washer filling or
// soaking) don't end the cycle. Each cycle is kept in appliance_cycles, and starts and finishes go in Activity.
// A dryer's door can be sensed too: with the drum stopped and the door open, only its drum light draws power, a
// small steady wattage measured once in the plug's settings (appliance_door_watts).

require_once __DIR__ . '/schema_cache.php';  // ensure*() run once (not every request)
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/notify.php';

const POWER_LOG_SECONDS = 55;      // one history row per plug about every minute
const POWER_KEEP_DAYS = 90;
const POWER_GAP_SECONDS = 120;     // readings further apart than this don't count toward a cycle's energy
const APPLIANCE_CYCLE_KEEP_DAYS = 3660;  // ten years: a few thousand rows a year, for comparing years (shared/year_history.php)
// "Done right away" still waits this long below its watts: a washer can drop to 0 W for 20-30 seconds between wash
// and spin (its timer moving on), which a shorter wait took as the end of the load
const APPLIANCE_OFF_GRACE_SECONDS = 120;
const APPLIANCE_PEAK_SECONDS = 5;        // a load's peak is the most it drew for this long (not a motor's start-up surge)
const APPLIANCE_TYPICAL_CYCLES = 5;      // the time remaining is from the median of this many recent loads
// The dryer's door opening during a load: someone checking the clothes (then starting it again) or unloading. Opened
// this far into a load and left open APPLIANCE_DOOR_CHECK_MINUTES, the load is over. Started again, it's the same load,
// unless the washer has a finished load waiting (one that ended after this load began): then it's the next load.
// A load ended by its door sends no Done alert: whoever opened it already knows.
const APPLIANCE_DOOR_ENDS_AFTER_MINUTES = 10;
const APPLIANCE_DOOR_CHECK_MINUTES = 5;
const APPLIANCE_DOOR_LOG_SECONDS = 3;  // open this long before Activity notes it (not a flicker in the light's reading)

// Defaults per kind: watts that mean it's running, and minutes below that before it counts as done
const APPLIANCE_TYPES = [
    'washer' => ['label' => 'Washer', 'watts' => 8, 'idle_minutes' => 10],  // washers pause to fill and soak
    'dryer' => ['label' => 'Dryer', 'watts' => 50, 'idle_minutes' => 3],
    'other' => ['label' => 'Appliance', 'watts' => 10, 'idle_minutes' => 3],
    // A sump pump runs for seconds at a time, often: a run ends a few seconds after it stops drawing power, and runs
    // send no alerts ('quiet'); its runs go in Activity like a load, with how many seconds it ran
    'pump' => ['label' => 'Sump pump', 'watts' => 50, 'idle_minutes' => 1, 'off_watts' => 50, 'off_grace' => 6, 'quiet' => true],
    // A dehumidifier: on (its fan, about 80 W) above 'watts', a run lasting while the fan goes; drying (the compressor,
    // 350-400 W) above 'drying_watts', each stretch kept in appliance_drying. No alerts.
    'dehumidifier' => ['label' => 'Dehumidifier', 'watts' => 40, 'idle_minutes' => 1, 'off_watts' => 40, 'off_grace' => 30,
                       'drying_watts' => 200, 'quiet' => true],
    // The shop's refrigerator (2026-12-24): its plug feeds an Inkbird controller (about 2 W) that switches the refrigerator,
    // or on cold days a small heating pad inside it. Measured together: 34 W heating, 71 to 76 W cooling. The watts tell which: heating above 'watts', cooling (the
    // compressor) above 'cool_watts'. Every stretch, idle too, is kept in appliance_modes. No alerts.
    'fridge' => ['label' => 'Refrigerator', 'watts' => 12, 'idle_minutes' => 1, 'cool_watts' => 53, 'quiet' => true]
];
const FRIDGE_SETTLE_SECONDS = 10;  // heating or idle counts once it has lasted this long: the watts pass by on the way to and from cooling
const FRIDGE_GAP_SECONDS = 900;    // no reading for this long (the plug was offline): what it did meanwhile isn't known
// The compressor stops for good once below drying_watts this long (not a dip in one reading)
const DRYING_OFF_GRACE_SECONDS = 30;

function ensurePowerTables($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    require_once __DIR__ . '/device_commands.php';  // devicesHasColumns()
    if (!devicesHasColumns($pdo, ['power_updated', 'appliance_type', 'show_power', 'appliance_recent', 'appliance_door_logged',
                                  'appliance_drying_watts', 'appliance_drying_since', 'appliance_drying_last', 'in_use_watts']))
    $pdo->exec("ALTER TABLE devices
        ADD COLUMN IF NOT EXISTS power_updated DATETIME NULL AFTER voltage,
        ADD COLUMN IF NOT EXISTS appliance_type VARCHAR(12) NULL,
        ADD COLUMN IF NOT EXISTS show_power TINYINT(1) NOT NULL DEFAULT 0,
        ADD COLUMN IF NOT EXISTS appliance_watts FLOAT NULL,
        ADD COLUMN IF NOT EXISTS appliance_idle_minutes INT NULL,
        ADD COLUMN IF NOT EXISTS appliance_state VARCHAR(8) NULL,
        ADD COLUMN IF NOT EXISTS appliance_since DATETIME NULL,
        ADD COLUMN IF NOT EXISTS appliance_last_active DATETIME NULL,
        ADD COLUMN IF NOT EXISTS appliance_door_watts FLOAT NULL,
        ADD COLUMN IF NOT EXISTS appliance_door_since DATETIME NULL,
        ADD COLUMN IF NOT EXISTS appliance_off_watts FLOAT NULL,
        ADD COLUMN IF NOT EXISTS appliance_last_on DATETIME NULL,
        ADD COLUMN IF NOT EXISTS appliance_unloaded_at DATETIME NULL,
        ADD COLUMN IF NOT EXISTS appliance_door_seen_at DATETIME NULL,
        ADD COLUMN IF NOT EXISTS appliance_recent TEXT NULL,
        ADD COLUMN IF NOT EXISTS appliance_door_logged TINYINT(1) NOT NULL DEFAULT 0,
        ADD COLUMN IF NOT EXISTS appliance_drying_watts FLOAT NULL,
        ADD COLUMN IF NOT EXISTS appliance_drying_since DATETIME NULL,
        ADD COLUMN IF NOT EXISTS appliance_drying_last DATETIME NULL,
        ADD COLUMN IF NOT EXISTS in_use_watts FLOAT NULL");  // shared/climate.php plugTimeline
    $pdo->exec("CREATE TABLE IF NOT EXISTS appliance_drying (
        id INT AUTO_INCREMENT PRIMARY KEY,
        device VARCHAR(64) NOT NULL,
        started_at DATETIME NOT NULL,
        ended_at DATETIME NULL,
        energy_kwh FLOAT NOT NULL DEFAULT 0,
        KEY idx_device_start (device, started_at)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS appliance_modes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        device VARCHAR(64) NOT NULL,
        mode VARCHAR(8) NOT NULL,
        started_at DATETIME NOT NULL,
        ended_at DATETIME NULL,
        energy_kwh FLOAT NOT NULL DEFAULT 0,
        KEY idx_device_start (device, started_at)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS device_power_log (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        device VARCHAR(64) NOT NULL,
        recorded_at DATETIME NOT NULL,
        power FLOAT NOT NULL,
        voltage FLOAT NULL,
        frequency FLOAT NULL,
        energy_today FLOAT NULL,
        KEY idx_device_time (device, recorded_at)
    )");
    // Line frequency (Hz) from plugs that measure it (Third Reality Gen3), beside voltage (2026-12-18)
    $pdo->exec("ALTER TABLE devices ADD COLUMN IF NOT EXISTS frequency FLOAT NULL AFTER voltage");
    $pdo->exec("ALTER TABLE device_power_log ADD COLUMN IF NOT EXISTS frequency FLOAT NULL AFTER voltage");
    $pdo->exec("CREATE TABLE IF NOT EXISTS appliance_cycles (
        id INT AUTO_INCREMENT PRIMARY KEY,
        device VARCHAR(64) NOT NULL,
        started_at DATETIME NOT NULL,
        ended_at DATETIME NULL,
        peak_power FLOAT NOT NULL DEFAULT 0,
        energy_kwh FLOAT NOT NULL DEFAULT 0,
        KEY idx_device_start (device, started_at)
    )");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// Make a plug watch a kind of appliance ('' or null for none). A change starts fresh: any open cycle ends and the
// next reading decides running or idle. Returns whether it changed.
function setApplianceType($pdo, $deviceId, $type) {
    ensurePowerTables($pdo);
    $type = $type ?: null;
    if ($type !== null && !isset(APPLIANCE_TYPES[$type])) {
        throw new Exception('Invalid appliance type');
    }
    $stmt = $pdo->prepare("SELECT appliance_type FROM devices WHERE device = ?");
    $stmt->execute([$deviceId]);
    if ($stmt->fetchColumn() === $type) return false;
    $pdo->prepare("UPDATE devices SET appliance_type = ?, appliance_state = NULL, appliance_since = NULL, appliance_last_active = NULL,
                   appliance_door_since = NULL, appliance_recent = NULL
                   WHERE device = ?")->execute([$type, $deviceId]);
    $pdo->prepare("UPDATE appliance_modes SET ended_at = NOW() WHERE device = ? AND ended_at IS NULL")->execute([$deviceId]);
    $pdo->prepare("UPDATE appliance_cycles SET ended_at = NOW() WHERE device = ? AND ended_at IS NULL")->execute([$deviceId]);
    return true;
}

// The appliance settings a device uses: its own, or its kind's defaults; null when it isn't an appliance
function applianceSettings($device) {
    $type = $device['appliance_type'] ?? null;
    if (!$type || !isset(APPLIANCE_TYPES[$type])) return null;
    $defaults = APPLIANCE_TYPES[$type];
    return [
        'type' => $type,
        'watts' => $device['appliance_watts'] !== null && $device['appliance_watts'] !== '' ? (float)$device['appliance_watts'] : $defaults['watts'],
        'idle_minutes' => $device['appliance_idle_minutes'] !== null && $device['appliance_idle_minutes'] !== ''
            ? (int)$device['appliance_idle_minutes'] : $defaults['idle_minutes'],
        // Done right away below this (e.g. a washer that sits at a few watts while paused and drops to 0 at the end);
        // null: only the idle minutes end a load
        'off_watts' => isset($device['appliance_off_watts']) && $device['appliance_off_watts'] !== null && $device['appliance_off_watts'] !== ''
            ? (float)$device['appliance_off_watts'] : ($defaults['off_watts'] ?? null),
        'off_grace' => $defaults['off_grace'] ?? APPLIANCE_OFF_GRACE_SECONDS,
        // The refrigerator's compressor (its own number is kept in the same column as a dehumidifier's)
        'cool_watts' => isset($defaults['cool_watts'])
            ? (isset($device['appliance_drying_watts']) && $device['appliance_drying_watts'] !== null && $device['appliance_drying_watts'] !== ''
                ? (float)$device['appliance_drying_watts'] : $defaults['cool_watts'])
            : null,
        'drying_watts' => isset($defaults['drying_watts'])
            ? (isset($device['appliance_drying_watts']) && $device['appliance_drying_watts'] !== null && $device['appliance_drying_watts'] !== ''
                ? (float)$device['appliance_drying_watts'] : $defaults['drying_watts'])
            : null,
        'quiet' => !empty($defaults['quiet'])
    ];
}

// power: watts now (0 for a plug that's switched off); voltage and energy (kWh today) when the plug reports them.
// at: when it was read (default now). Never throws: a failure here must not stop the plug's own update.
// estimated: watts worked out from current (the plug's power lags its current for a moment): it can start a load, but
// it isn't kept in the history or counted toward a load's peak or energy
function recordPowerReading($pdo, $deviceId, $power, $voltage = null, $energy = null, $at = null, $estimated = false, $frequency = null) {
    try {
        ensurePowerTables($pdo);
        $now = $at ?? date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("SELECT device, device_name, preferredName, power, power_updated, appliance_type, appliance_watts,
                                      appliance_idle_minutes, appliance_state, appliance_since, appliance_last_active,
                                      appliance_door_watts, appliance_door_since, appliance_off_watts, appliance_last_on,
                                      appliance_unloaded_at, appliance_door_seen_at, appliance_recent,
                                      appliance_door_logged, appliance_drying_watts, appliance_drying_since, appliance_drying_last
                               FROM devices WHERE device = ?");
        $stmt->execute([$deviceId]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$device) return;
        $previousAt = $device['power_updated'];

        $pdo->prepare("UPDATE devices SET power = ?, voltage = COALESCE(?, voltage), frequency = COALESCE(?, frequency),
                       energy_today = COALESCE(?, energy_today), power_updated = ? WHERE device = ?")
            ->execute([$power, $voltage, $frequency, $energy, $now, $deviceId]);

        $stmt = $pdo->prepare("SELECT MAX(recorded_at) FROM device_power_log WHERE device = ?");
        $stmt->execute([$deviceId]);
        $lastLogged = $stmt->fetchColumn();
        // A sump pump runs for seconds at a time, between the once-a-minute rows: every reading while it runs (and the
        // first after it stops) is kept too, so each run shows on the Power graph like it does in its runs
        $pumpRun = $device['appliance_type'] === 'pump' && ($settings = applianceSettings($device))
            && ($power >= $settings['watts'] || (float)$device['power'] >= $settings['watts']);
        if (!$estimated && (!$lastLogged || $pumpRun || strtotime($now) - strtotime($lastLogged) >= POWER_LOG_SECONDS)) {
            // A washer's or dryer's minute row is what it held over the last few seconds, so the one reading kept each
            // minute can't land on a motor's start-up surge (it showed in the history's Peak)
            $logged = $power;
            if (in_array($device['appliance_type'], ['washer', 'dryer', 'other'], true)) {
                foreach (json_decode($device['appliance_recent'] ?? '', true) ?: [] as $recent) {
                    if (is_array($recent) && $recent[0] >= strtotime($now) - APPLIANCE_PEAK_SECONDS) {
                        $logged = min($logged, (float)$recent[1]);
                    }
                }
            }
            $pdo->prepare("INSERT INTO device_power_log (device, recorded_at, power, voltage, frequency, energy_today) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$deviceId, $now, $logged, $voltage, $frequency, $energy]);
        }

        updateApplianceState($pdo, $device, (float)$power, $now, $previousAt, $device['power'], $estimated);

        if (mt_rand(1, 1000) === 1) {  // now and then, drop old history (each day's totals are kept)
            require_once __DIR__ . '/year_history.php';
            dailyCatchUp($pdo);
            $pdo->exec("DELETE FROM device_power_log WHERE recorded_at < NOW() - INTERVAL " . POWER_KEEP_DAYS . " DAY");
            $pdo->exec("DELETE FROM appliance_cycles WHERE started_at < NOW() - INTERVAL " . APPLIANCE_CYCLE_KEEP_DAYS . " DAY");
            $pdo->exec("DELETE FROM appliance_drying WHERE started_at < NOW() - INTERVAL " . APPLIANCE_CYCLE_KEEP_DAYS . " DAY");
            $pdo->exec("DELETE FROM appliance_modes WHERE started_at < NOW() - INTERVAL " . APPLIANCE_CYCLE_KEEP_DAYS . " DAY");
        }
    } catch (Exception $e) {
        error_log('HomeIO power reading error: ' . $e->getMessage());
    }
}

// previousAt / previousPower: the reading before this one, for the cycle's energy
function updateApplianceState($pdo, $device, $power, $now, $previousAt, $previousPower, $estimated = false) {
    $settings = applianceSettings($device);
    if (!$settings) return;
    if ($settings['type'] === 'fridge') {
        if (!$estimated) updateFridgeState($pdo, $device, $settings, $power, $now, $previousAt, $previousPower);
        return;
    }
    $id = $device['device'];
    $name = $device['preferredName'] ?: $device['device_name'];
    $label = APPLIANCE_TYPES[$settings['type']]['label'];
    $active = $power >= $settings['watts'];
    $running = $device['appliance_state'] === 'running';
    if ($settings['drying_watts'] !== null) {
        updateDryingState($pdo, $device, $settings, $power, $now, $previousAt, $previousPower, $estimated);
    }

    // Door open: the drum light alone, a steady small draw near the wattage measured for it (the motor is far above)
    $doorWatts = (float)($device['appliance_door_watts'] ?? 0);
    $doorOpen = $doorWatts > 0 && !$active && abs($power - $doorWatts) <= max(3, $doorWatts * 0.35);
    if ($doorOpen !== ($device['appliance_door_since'] !== null)) {
        $pdo->prepare("UPDATE devices SET appliance_door_since = ? WHERE device = ?")->execute([$doorOpen ? $now : null, $id]);
        if (!$doorOpen && $device['appliance_door_logged']) {
            $pdo->prepare("UPDATE devices SET appliance_door_logged = 0 WHERE device = ?")->execute([$id]);
            logActivity($pdo, 'auto', $label, 'device', $id, $name, ['name' => 'door', 'value' => 'closed'], $now);
        }
        // The door opening once a load is over means it's being unloaded: no longer "Done", just idle
        if ($doorOpen && $device['appliance_state'] !== 'running') {
            $pdo->prepare("UPDATE devices SET appliance_unloaded_at = ? WHERE device = ?")->execute([$now, $id]);
        }
    }

    $start = function () use ($pdo, $id, $name, $label, $now, $settings) {
        // Started: a new cycle
        $pdo->prepare("UPDATE devices SET appliance_state = 'running', appliance_since = ?, appliance_last_active = ?, appliance_last_on = ?,
                       appliance_door_seen_at = NULL, appliance_recent = NULL WHERE device = ?")->execute([$now, $now, $now, $id]);
        // The peak builds from readings held across two in a row (below), not a start-up blip
        $pdo->prepare("INSERT INTO appliance_cycles (device, started_at, peak_power) VALUES (?, ?, 0)")->execute([$id, $now]);
        if ($settings['type'] === 'dryer') {
            // The dryer starting means the washer's finished load moved over: the washer is unloaded
            $washer = notifySetting($pdo, 'laundry_card')['washer'] ?? null;
            if ($washer) {
                $pdo->prepare("UPDATE devices SET appliance_unloaded_at = ? WHERE device = ? AND appliance_state <> 'running'")
                    ->execute([$now, $washer]);
            }
        }
        logActivity($pdo, 'auto', $label, 'device', $id, $name, ['name' => 'cycle', 'value' => 'started'], $now);
        if (!$settings['quiet']) applianceAlert($pdo, $id, 'started');
    };
    // Activity notes the door opening (at when it opened) once it has stayed open a moment, and its closing
    if ($doorOpen && $device['appliance_door_since'] && !$device['appliance_door_logged']
        && strtotime($now) - strtotime($device['appliance_door_since']) >= APPLIANCE_DOOR_LOG_SECONDS) {
        $pdo->prepare("UPDATE devices SET appliance_door_logged = 1 WHERE device = ?")->execute([$id]);
        logActivity($pdo, 'auto', $label, 'device', $id, $name, ['name' => 'door', 'value' => 'open'], $device['appliance_door_since']);
    }

    if ($active && !$running) {
        $start();
        return;
    }
    if (!$running) {
        if ($device['appliance_state'] === null) {
            $pdo->prepare("UPDATE devices SET appliance_state = 'idle', appliance_since = ? WHERE device = ?")->execute([$now, $id]);
        }
        return;
    }

    // Running: add this reading to the open cycle
    $stmt = $pdo->prepare("SELECT id FROM appliance_cycles WHERE device = ? AND ended_at IS NULL ORDER BY id DESC LIMIT 1");
    $stmt->execute([$id]);
    $cycleId = $stmt->fetchColumn();
    // The door during a load (see APPLIANCE_DOOR_CHECK_MINUTES): note when it was last seen open, so a pause with the
    // door opened ends without a Done alert, and isn't counted from before the door closed
    $lateInLoad = strtotime($now) - strtotime($device['appliance_since']) >= APPLIANCE_DOOR_ENDS_AFTER_MINUTES * 60;
    $doorSeenAt = $device['appliance_door_seen_at'];
    if ($doorOpen) {
        $pdo->prepare("UPDATE devices SET appliance_door_seen_at = ? WHERE device = ?")->execute([$now, $id]);
        $doorSeenAt = $now;
    }
    $doorOpenFor = $doorOpen && $device['appliance_door_since'] ? strtotime($now) - strtotime($device['appliance_door_since']) : 0;
    $doorEnds = $doorOpen && $lateInLoad && $doorOpenFor >= APPLIANCE_DOOR_CHECK_MINUTES * 60;
    if ($cycleId && !$estimated) {
        $seconds = $previousAt ? strtotime($now) - strtotime($previousAt) : 0;
        // The average of this reading and the one before, over the time between them
        $average = $previousPower !== null ? ($power + (float)$previousPower) / 2 : $power;
        $kwh = $seconds > 0 && $seconds <= POWER_GAP_SECONDS ? $average * $seconds / 3600 / 1000 : 0;
        // Peak: the most held for APPLIANCE_PEAK_SECONDS, so a motor's start-up surge (a second or two) doesn't count.
        // The recent readings are kept on the device: those in the last few seconds, plus the one just before them.
        $t = strtotime($now);
        $recent = array_values(array_filter(json_decode($device['appliance_recent'] ?? '', true) ?: [],
            fn($r) => is_array($r) && $r[0] <= $t));
        $recent[] = [$t, $power];
        while (count($recent) > 1 && $recent[1][0] <= $t - APPLIANCE_PEAK_SECONDS) array_shift($recent);
        $pdo->prepare("UPDATE devices SET appliance_recent = ? WHERE device = ?")->execute([json_encode($recent), $id]);
        $held = $recent[0][0] <= $t - APPLIANCE_PEAK_SECONDS && $t - $recent[0][0] <= APPLIANCE_PEAK_SECONDS + 10
            ? min(array_column($recent, 1)) : 0;
        $pdo->prepare("UPDATE appliance_cycles SET peak_power = GREATEST(peak_power, ?), energy_kwh = energy_kwh + ? WHERE id = ?")
            ->execute([$held, $kwh, $cycleId]);
    }

    $lastActive = $device['appliance_last_active'] ?: $device['appliance_since'];
    if ($active && $settings['type'] === 'pump') {
        pumpLongRunCheck($pdo, $id, $name, $device['appliance_since'], $now);  // a run going on too long: alert now
    }
    if ($active) {
        if ($doorSeenAt && $lateInLoad && $settings['type'] === 'dryer'
            && (washerLoadWaiting($pdo, $cycleId, $now)
                || washerWentQuiet($pdo, date('Y-m-d H:i:s', strtotime($doorSeenAt) - SWITCHOVER_WINDOW_SECONDS), $now))) {
            // Started again after the door opened, with the washer's load waiting (or the washer stopped at the same
            // time: the switchover, the wet load moved across): that's the next load
            finishApplianceCycle($pdo, $device, $settings, $cycleId, $lastActive, true);
            $start();
            return;
        }
        if ($settings['type'] === 'washer' && $lateInLoad && $device['appliance_last_on']
            && strtotime($now) - strtotime($device['appliance_last_on']) >= SWITCHOVER_MIN_PAUSE_SECONDS
            && dryerDoorOpened($pdo, date('Y-m-d H:i:s', strtotime($device['appliance_last_on']) - SWITCHOVER_WINDOW_SECONDS), $now)) {
            // Running again after stopping while the dryer's door was opened: the switchover (the load moved to the dryer,
            // a new one started), quicker than the pause it takes to count as done
            finishApplianceCycle($pdo, $device, $settings, $cycleId, $lastActive, true);
            $start();
            return;
        }
        // Running again (after a pause, or the clothes were checked): the same load
        $pdo->prepare("UPDATE devices SET appliance_last_active = ?, appliance_last_on = ?, appliance_door_seen_at = NULL WHERE device = ?")
            ->execute([$now, $now, $id]);
        return;
    }
    $offWatts = $settings['off_watts'];
    if ($offWatts !== null && $power >= $offWatts) {
        // Paused (filling, soaking): still drawing a little, so still in the load
        $pdo->prepare("UPDATE devices SET appliance_last_on = ? WHERE device = ?")->execute([$now, $id]);
    }
    $lastOn = $offWatts !== null && $power >= $offWatts ? $now : ($device['appliance_last_on'] ?: $lastActive);
    $switchedOff = $offWatts !== null && $power < $offWatts && strtotime($now) - strtotime($lastOn) >= $settings['off_grace'];
    // A pause counts from when it last ran, or when its door was last seen open (checking the clothes takes a moment)
    $pauseFrom = max(strtotime($lastActive), $doorSeenAt ? strtotime($doorSeenAt) : 0);
    if (!$switchedOff && !$doorEnds && strtotime($now) - $pauseFrom < $settings['idle_minutes'] * 60) {
        return;  // a pause, not the end
    }
    finishApplianceCycle($pdo, $device, $settings, $cycleId, $lastActive, (bool)$doorSeenAt);
}

// A dehumidifier's compressor: drying from the first reading at or above drying_watts until it has stayed below for
// DRYING_OFF_GRACE_SECONDS (ended at its last reading above). Each stretch is a row in appliance_drying, with its energy,
// and its start and end go in Activity.
function updateDryingState($pdo, $device, $settings, $power, $now, $previousAt, $previousPower, $estimated) {
    $id = $device['device'];
    $name = $device['preferredName'] ?: $device['device_name'];
    $label = APPLIANCE_TYPES[$settings['type']]['label'];
    $drying = $power >= $settings['drying_watts'];
    $since = $device['appliance_drying_since'];
    if ($drying && !$since) {
        $pdo->prepare("UPDATE devices SET appliance_drying_since = ?, appliance_drying_last = ? WHERE device = ?")->execute([$now, $now, $id]);
        $pdo->prepare("INSERT INTO appliance_drying (device, started_at) VALUES (?, ?)")->execute([$id, $now]);
        logActivity($pdo, 'auto', $label, 'device', $id, $name, ['name' => 'drying', 'value' => 'started'], $now);
        return;
    }
    if (!$since) return;
    $stmt = $pdo->prepare("SELECT id FROM appliance_drying WHERE device = ? AND ended_at IS NULL ORDER BY id DESC LIMIT 1");
    $stmt->execute([$id]);
    $runId = $stmt->fetchColumn();
    if ($runId && !$estimated) {
        $seconds = $previousAt ? strtotime($now) - strtotime($previousAt) : 0;
        $average = $previousPower !== null ? ($power + (float)$previousPower) / 2 : $power;
        $kwh = $seconds > 0 && $seconds <= POWER_GAP_SECONDS ? $average * $seconds / 3600 / 1000 : 0;
        $pdo->prepare("UPDATE appliance_drying SET energy_kwh = energy_kwh + ? WHERE id = ?")->execute([$kwh, $runId]);
    }
    if ($drying) {
        $pdo->prepare("UPDATE devices SET appliance_drying_last = ? WHERE device = ?")->execute([$now, $id]);
        return;
    }
    $last = $device['appliance_drying_last'] ?: $since;
    if (strtotime($now) - strtotime($last) < DRYING_OFF_GRACE_SECONDS) return;
    $pdo->prepare("UPDATE devices SET appliance_drying_since = NULL WHERE device = ?")->execute([$id]);
    if ($runId) $pdo->prepare("UPDATE appliance_drying SET ended_at = ? WHERE id = ?")->execute([$last, $runId]);
    $minutes = intdiv(max(0, strtotime($last) - strtotime($since)), 60);
    logActivity($pdo, 'auto', $label, 'device', $id, $name, ['name' => 'drying', 'value' => 'stopped', 'minutes' => $minutes], $last);
}

// The refrigerator: cooling, heating or idle (devices.appliance_state, since appliance_since), by its watts. Cooling counts at
// once (nothing else draws that much); a change to heating or idle once it has lasted FRIDGE_SETTLE_SECONDS, from when it
// began (kept in appliance_recent until then). Each cooling and heating run's start and end go in Activity.
function updateFridgeState($pdo, $device, $settings, $power, $now, $previousAt, $previousPower) {
    $id = $device['device'];
    $name = $device['preferredName'] ?: $device['device_name'];
    $label = APPLIANCE_TYPES['fridge']['label'];
    $mode = $power >= $settings['cool_watts'] ? 'cooling' : ($power >= $settings['watts'] ? 'heating' : 'idle');
    $state = in_array($device['appliance_state'], ['cooling', 'heating', 'idle'], true) ? $device['appliance_state'] : null;
    $since = $device['appliance_since'];

    $end = function ($at) use ($pdo, $id, $name, $label, &$state, $since) {
        $pdo->prepare("UPDATE appliance_modes SET ended_at = ? WHERE device = ? AND ended_at IS NULL")->execute([$at, $id]);
        if ($state && $state !== 'idle') {
            $seconds = max(0, strtotime($at) - strtotime($since));
            logActivity($pdo, 'auto', $label, 'device', $id, $name, ['name' => 'fridge', 'value' => $state, 'event' => 'stopped', 'seconds' => $seconds], $at);
        }
        $state = null;
    };
    $begin = function ($mode, $at) use ($pdo, $id, $name, $label) {
        $pdo->prepare("INSERT INTO appliance_modes (device, mode, started_at) VALUES (?, ?, ?)")->execute([$id, $mode, $at]);
        $pdo->prepare("UPDATE devices SET appliance_state = ?, appliance_since = ?, appliance_recent = NULL WHERE device = ?")->execute([$mode, $at, $id]);
        if ($mode !== 'idle') {
            logActivity($pdo, 'auto', $label, 'device', $id, $name, ['name' => 'fridge', 'value' => $mode, 'event' => 'started'], $at);
        }
    };

    $gap = $previousAt ? strtotime($now) - strtotime($previousAt) : 0;
    if ($state && $gap > FRIDGE_GAP_SECONDS) $end($previousAt);
    if (!$state) {
        $begin($mode, $now);
        return;
    }
    if ($gap > 0 && $gap <= POWER_GAP_SECONDS) {
        $average = $previousPower !== null ? ($power + (float)$previousPower) / 2 : $power;
        $pdo->prepare("UPDATE appliance_modes SET energy_kwh = energy_kwh + ? WHERE device = ? AND ended_at IS NULL")
            ->execute([$average * $gap / 3600 / 1000, $id]);
    }
    $waiting = json_decode($device['appliance_recent'] ?? '', true);
    if ($mode === $state) {
        if ($waiting) $pdo->prepare("UPDATE devices SET appliance_recent = NULL WHERE device = ?")->execute([$id]);
        return;
    }
    if ($mode === 'cooling') {
        $end($now);
        $begin($mode, $now);
    } elseif (($waiting['mode'] ?? null) !== $mode) {
        $pdo->prepare("UPDATE devices SET appliance_recent = ? WHERE device = ?")->execute([json_encode(['mode' => $mode, 'at' => $now]), $id]);
    } elseif (strtotime($now) - strtotime($waiting['at']) >= FRIDGE_SETTLE_SECONDS) {
        $end($waiting['at']);
        $begin($mode, $waiting['at']);
    }
}

// The refrigerator's stretches (cooling, heating, idle) in a period (shared/history_period.php), newest first
function fridgeModes($pdo, $deviceId, $period) {
    $stmt = $pdo->prepare("SELECT mode, started_at, ended_at, TIMESTAMPDIFF(SECOND, started_at, COALESCE(ended_at, NOW())) AS seconds,
                                  ROUND(energy_kwh, 5) AS energy_kwh
                           FROM appliance_modes WHERE device = ? AND COALESCE(ended_at, NOW()) > ? AND started_at < ?
                           ORDER BY started_at DESC, id DESC LIMIT 10000");
    $stmt->execute([$deviceId, $period['from'], $period['to']]);
    return array_map(fn($r) => ['seconds' => (int)$r['seconds'], 'energy_kwh' => (float)$r['energy_kwh']] + $r, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

// When the last run before $from began (null: none kept), to measure the time between runs from
function pumpRunBefore($pdo, $deviceId, $from) {
    $stmt = $pdo->prepare("SELECT MAX(started_at) FROM appliance_cycles WHERE device = ? AND started_at < ?");
    $stmt->execute([$deviceId, $from]);
    return $stmt->fetchColumn() ?: null;
}

// A sump pump's runs each day for the last $days days, today (so far) last, or of the days chosen (period: shared/history_period.php): [{day, runs, seconds}], from the first day it was
// watched. A day without a run is 0; that first day only counts if it's all there is, as it was watched for just part of it.
function pumpRunsPerDay($pdo, $deviceId, $days, $period) {
    $lastDay = date('Y-m-d', $period['end'] - 1);
    $firstDay = $period['chosen'] ? date('Y-m-d', $period['start']) : date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $stmt = $pdo->prepare("SELECT MIN(started_at) FROM appliance_cycles WHERE device = ?");
    $stmt->execute([$deviceId]);
    $first = $stmt->fetchColumn();
    if (!$first) return [];
    $stmt = $pdo->prepare("SELECT DATE(started_at) AS day, COUNT(*) AS runs, SUM(TIMESTAMPDIFF(SECOND, started_at, COALESCE(ended_at, NOW()))) AS seconds
                           FROM appliance_cycles WHERE device = ? AND started_at >= ? AND started_at < ? + INTERVAL 1 DAY GROUP BY day");
    $stmt->execute([$deviceId, $firstDay, $lastDay]);
    $found = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'day');
    $from = max($firstDay, min(date('Y-m-d'), date('Y-m-d', strtotime(substr($first, 0, 10) . ' +1 day'))));
    $out = [];
    for ($day = $from; $day <= $lastDay; $day = date('Y-m-d', strtotime("$day +1 day"))) {
        $out[] = ['day' => $day, 'runs' => (int)($found[$day]['runs'] ?? 0), 'seconds' => (int)($found[$day]['seconds'] ?? 0)];
    }
    return $out;
}

// Its runs in blocks of $hours hours, up to now: [{at, runs, seconds}]. 6: from midnight, 6 AM, noon and 6 PM, for the last 7
// days; 1: each of the last 24 hours. Or of the period chosen. Before it was watched, runs is null: not 0, unknown.
function pumpRunsPerBlock($pdo, $deviceId, $hours, $period) {
    $now = $period['end'] - 1;
    $from = $period['chosen'] ? $period['start'] : ($hours === 1 ? strtotime(date('Y-m-d H:00:00', $now)) - 23 * 3600 : strtotime(date('Y-m-d', $now) . ' -6 days'));
    $block = fn($t) => date('Y-m-d ', $t) . sprintf('%02d:00:00', intdiv((int)date('G', $t), $hours) * $hours);
    $stmt = $pdo->prepare("SELECT started_at, TIMESTAMPDIFF(SECOND, started_at, COALESCE(ended_at, NOW())) AS seconds FROM appliance_cycles
                           WHERE device = ? AND started_at >= ? AND started_at < ?");
    $stmt->execute([$deviceId, date('Y-m-d H:i:s', $from), $period['to']]);
    $found = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $run) {
        $at = $block(strtotime($run['started_at']));
        $found[$at] = [($found[$at][0] ?? 0) + 1, ($found[$at][1] ?? 0) + (int)$run['seconds']];
    }
    $stmt = $pdo->prepare("SELECT MIN(started_at) FROM appliance_cycles WHERE device = ?");
    $stmt->execute([$deviceId]);
    $first = strtotime((string)$stmt->fetchColumn()) ?: PHP_INT_MAX;
    $out = [];
    for ($t = $from; $t <= $now; $t += 3600) {  // by the hour, so a clock change doesn't put it out
        $at = $block($t);
        if ($out && end($out)['at'] === $at) continue;
        $out[] = ['at' => $at, 'runs' => $first < $t + $hours * 3600 ? ($found[$at][0] ?? 0) : null, 'seconds' => $found[$at][1] ?? 0];
    }
    return $out;
}

// A load is over: it ended when it last drew power. byDoor: its door was opened (being unloaded, so no Done alert).
function finishApplianceCycle($pdo, $device, $settings, $cycleId, $lastActive, $byDoor) {
    $id = $device['device'];
    $name = $device['preferredName'] ?: $device['device_name'];
    $label = APPLIANCE_TYPES[$settings['type']]['label'];
    $now = date('Y-m-d H:i:s');

    // Done: the cycle ended when it last drew power. Ended by its door opening, it's being unloaded too.
    $pdo->prepare("UPDATE devices SET appliance_state = 'idle', appliance_since = ?, appliance_door_seen_at = NULL WHERE device = ?")
        ->execute([$lastActive, $id]);
    if ($byDoor) {
        $pdo->prepare("UPDATE devices SET appliance_unloaded_at = ? WHERE device = ?")->execute([$now, $id]);
    }
    $minutes = 0;
    $seconds = 0;
    if ($cycleId) {
        $pdo->prepare("UPDATE appliance_cycles SET ended_at = ? WHERE id = ?")->execute([$lastActive, $cycleId]);
        $stmt = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, started_at, ended_at) FROM appliance_cycles WHERE id = ?");
        $stmt->execute([$cycleId]);
        $seconds = (int)$stmt->fetchColumn();
        $minutes = intdiv($seconds, 60);
    }
    // noted at when it really stopped, so it lists before a next load that revealed it had ended
    logActivity($pdo, 'auto', $label, 'device', $id, $name,
        ['name' => 'cycle', 'value' => 'finished', 'minutes' => $minutes, 'seconds' => $seconds], $lastActive);
    if (!$settings['quiet'] && !$byDoor) {  // ended by opening its door: whoever opened it already knows, so no Done alert
        applianceAlert($pdo, $id, 'finished', $minutes);
    }
}

// The switchover (the washer's load moved to the dryer, both started again) can take a minute: quicker than a washer's
// usual done-after pause. It's recognised by the two machines together: the washer stopping (near 0 W) and the dryer's
// door opening within SWITCHOVER_WINDOW_SECONDS of each other.
const SWITCHOVER_WINDOW_SECONDS = 300;
const SWITCHOVER_MIN_PAUSE_SECONDS = 15;

function washerWentQuiet($pdo, $from, $to) {
    $washer = notifySetting($pdo, 'laundry_card')['washer'] ?? null;
    if (!$washer) return false;
    $stmt = $pdo->prepare("SELECT MIN(power) FROM device_power_log WHERE device = ? AND recorded_at BETWEEN ? AND ?");
    $stmt->execute([$washer, $from, $to]);
    $min = $stmt->fetchColumn();
    return $min !== null && $min !== false && (float)$min < 2;
}

function dryerDoorOpened($pdo, $from, $to) {
    $dryer = notifySetting($pdo, 'laundry_card')['dryer'] ?? null;
    if (!$dryer) return false;
    $stmt = $pdo->prepare("SELECT 1 FROM activity_log WHERE target_type = 'device' AND target_id = ?
                           AND JSON_VALUE(command, '$.name') = 'door' AND JSON_VALUE(command, '$.value') = 'open'
                           AND created_at BETWEEN ? AND ? LIMIT 1");
    $stmt->execute([$dryer, $from, $to]);
    if ($stmt->fetchColumn()) return true;
    $stmt = $pdo->prepare("SELECT appliance_door_since FROM devices WHERE device = ?");  // open right now
    $stmt->execute([$dryer]);
    $since = $stmt->fetchColumn();
    return $since && $since >= $from;
}

// Whether the washer has a finished load waiting for the dryer: one that ended after the dryer's current load began
// (and by now)
function washerLoadWaiting($pdo, $dryerCycleId, $now) {
    $washer = notifySetting($pdo, 'laundry_card')['washer'] ?? null;
    if (!$washer || !$dryerCycleId) return false;
    $stmt = $pdo->prepare("SELECT 1 FROM appliance_cycles w JOIN appliance_cycles d ON d.id = ?
                           WHERE w.device = ? AND w.ended_at IS NOT NULL AND w.ended_at >= d.started_at AND w.ended_at <= ? LIMIT 1");
    $stmt->execute([$dryerCycleId, $washer, $now]);
    return (bool)$stmt->fetchColumn();
}

// Whether a machine has been emptied since its last load ended: its own record (the dryer's door opened), or for the
// washer, the dryer having started a load since (asked directly, so a start missed for any reason still counts)
function applianceUnloaded($pdo, $device, $settings, $last) {
    if (!$last) return false;
    if (!empty($device['appliance_unloaded_at']) && $device['appliance_unloaded_at'] >= $last['ended_at']) return true;
    if ($settings['type'] !== 'washer') return false;
    $dryer = notifySetting($pdo, 'laundry_card')['dryer'] ?? null;
    if (!$dryer) return false;
    $stmt = $pdo->prepare("SELECT 1 FROM appliance_cycles WHERE device = ? AND started_at >= ? LIMIT 1");
    $stmt->execute([$dryer, $last['ended_at']]);
    return (bool)$stmt->fetchColumn();
}

// A sump pump's runs per hour (last hour, day, week, month), or a dehumidifier's last 24 hours (drying minutes), over the hours it was watched
// (24, or since its first record if newer). Whole minutes and finished runs only, so the card data stays steady.
function applianceDayStats($pdo, $deviceId, $type) {
    if ($type === 'fridge') {  // minutes cooling and heating in the last 24 hours
        $minutes = ['cooling' => 0, 'heating' => 0];
        $stmt = $pdo->prepare("SELECT mode, SUM(TIMESTAMPDIFF(SECOND, GREATEST(started_at, NOW() - INTERVAL 24 HOUR), ended_at)) FROM appliance_modes
                               WHERE device = ? AND ended_at IS NOT NULL AND ended_at > NOW() - INTERVAL 24 HOUR AND mode <> 'idle' GROUP BY mode");
        $stmt->execute([$deviceId]);
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $mode => $seconds) $minutes[$mode] = (int)round($seconds / 60);
        $stmt = $pdo->prepare("SELECT MIN(started_at) FROM appliance_modes WHERE device = ?");
        $stmt->execute([$deviceId]);
        $first = $stmt->fetchColumn();
        return ['hours' => $first ? max(1, min(24, (int)floor((time() - strtotime($first)) / 3600))) : 24] + $minutes;
    }
    $table = $type === 'dehumidifier' ? 'appliance_drying' : 'appliance_cycles';
    $stmt = $pdo->prepare("SELECT MIN(started_at) FROM $table WHERE device = ?");
    $stmt->execute([$deviceId]);
    $first = $stmt->fetchColumn();
    $hours = $first ? max(1, min(24, (int)floor((time() - strtotime($first)) / 3600))) : 24;
    if ($type === 'dehumidifier') {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(TIMESTAMPDIFF(SECOND, GREATEST(started_at, NOW() - INTERVAL 24 HOUR), ended_at)), 0)
                               FROM appliance_drying WHERE device = ? AND ended_at IS NOT NULL AND ended_at > NOW() - INTERVAL 24 HOUR");
        $stmt->execute([$deviceId]);
        return ['hours' => $hours, 'drying_minutes' => (int)round($stmt->fetchColumn() / 60)];
    }
    // A sump pump: its average runs per hour and per 24 hours over the last hour, day, week and month (each over the
    // hours it was watched, if that's less), to one decimal; the runs in the last hour; and each window's trend against
    // the window before it (up / down when the pace differs by 10% or more, else steady; null before there's a whole
    // earlier window to compare). The card shows the last hour's runs, then runs per 24 hours.
    $watched = $first ? (time() - strtotime($first)) / 3600 : 0;
    $perHour = $perDay = $trend = [];
    $lastHour = 0;
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM appliance_cycles WHERE device = ? AND started_at > NOW() - INTERVAL ? HOUR");
    $before = $pdo->prepare("SELECT COUNT(*) FROM appliance_cycles WHERE device = ?
                             AND started_at > NOW() - INTERVAL ? HOUR AND started_at <= NOW() - INTERVAL ? HOUR");
    foreach ([1, 24, 168, 720] as $window) {
        $stmt->execute([$deviceId, $window]);
        $runs = (int)$stmt->fetchColumn();
        if ($window === 1) $lastHour = $runs;
        $span = max(1, min($window, $watched));
        $perHour[$window] = round($runs / $span, 1);
        $perDay[$window] = round($runs / $span * 24, 1);
        $trend[$window] = null;
        if ($watched >= 2 * $window) {
            $before->execute([$deviceId, 2 * $window, $window]);
            $previous = (int)$before->fetchColumn();
            // a difference of a single run in an hour is noise, not a trend
            if ($window === 1 && abs($runs - $previous) <= 1) $trend[$window] = 'steady';
            elseif ($runs > $previous * 1.1 && $runs > $previous) $trend[$window] = 'up';
            elseif ($runs < $previous * 0.9 && $runs < $previous) $trend[$window] = 'down';
            else $trend[$window] = 'steady';
        }
    }
    return ['hours' => $hours, 'per_hour' => $perHour, 'per_day' => $perDay, 'last_hour' => $lastHour, 'trend' => $trend];
}

function lastDrying($pdo, $deviceId) {
    $stmt = $pdo->prepare("SELECT started_at, ended_at, TIMESTAMPDIFF(SECOND, started_at, ended_at) AS seconds FROM appliance_drying
                           WHERE device = ? AND ended_at IS NOT NULL ORDER BY id DESC LIMIT 1");
    $stmt->execute([$deviceId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? ['started_at' => $row['started_at'], 'ended_at' => $row['ended_at'], 'seconds' => (int)$row['seconds']] : null;
}

function lastFridgeModes($pdo, $deviceId) {
    $stmt = $pdo->prepare("SELECT mode, MAX(ended_at) FROM appliance_modes WHERE device = ? AND mode <> 'idle' AND ended_at IS NOT NULL GROUP BY mode");
    $stmt->execute([$deviceId]);
    return (object)$stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

// A device's appliance status for its card: null when it isn't an appliance
function applianceStatus($pdo, $device) {
    $settings = applianceSettings($device);
    if (!$settings) return null;
    $stmt = $pdo->prepare("SELECT started_at, ended_at, TIMESTAMPDIFF(MINUTE, started_at, ended_at) AS minutes,
                                  TIMESTAMPDIFF(SECOND, started_at, ended_at) AS seconds, energy_kwh
                           FROM appliance_cycles WHERE device = ? AND ended_at IS NOT NULL ORDER BY id DESC LIMIT 1");
    $stmt->execute([$device['device']]);
    $last = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    // A typical load's length, for the time left while running: the median of the recent loads (10 min or more)
    $stmt = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, started_at, ended_at) / 60 FROM appliance_cycles
                           WHERE device = ? AND ended_at IS NOT NULL AND TIMESTAMPDIFF(MINUTE, started_at, ended_at) >= 10
                           ORDER BY id DESC LIMIT " . APPLIANCE_TYPICAL_CYCLES);
    $stmt->execute([$device['device']]);
    $lengths = array_map('floatval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    sort($lengths);
    $count = count($lengths);
    $typical = $count >= 2
        ? round($count % 2 ? $lengths[intdiv($count, 2)] : ($lengths[$count / 2 - 1] + $lengths[$count / 2]) / 2)
        : null;  // one load isn't enough to go on
    return [
        'typical_minutes' => $typical,
        'type' => $settings['type'],
        'label' => APPLIANCE_TYPES[$settings['type']]['label'],
        'state' => $device['appliance_state'] ?: 'idle',
        'since' => $device['appliance_since'],
        'door_since' => $device['appliance_door_since'] ?? null,  // door open (its light is on) since, or null
        // A dehumidifier: drying (compressor on) since, or null, and its last finished drying stretch
        'drying_since' => $settings['drying_watts'] !== null ? ($device['appliance_drying_since'] ?? null) : null,
        // The last 24 hours summed up for the card (finished runs only, so it only changes as a run ends)
        'day_stats' => in_array($settings['type'], ['pump', 'dehumidifier', 'fridge'], true) ? applianceDayStats($pdo, $device['device'], $settings['type']) : null,
        // The refrigerator: when it last cooled and last heated
        'last_modes' => $settings['type'] === 'fridge' ? lastFridgeModes($pdo, $device['device']) : null,
        'last_drying' => $settings['drying_watts'] !== null ? lastDrying($pdo, $device['device']) : null,
        // Emptied since its last load ended (the washer when the dryer started; the dryer when its door opened): idle,
        // not "Done"
        'unloaded' => applianceUnloaded($pdo, $device, $settings, $last),
        // Whether being emptied can be seen at all: the dryer by its door (its light measured), the washer by the
        // dryer starting (a dryer on the card). Then the card says Done until it's emptied, not just for a few hours.
        'senses_unload' => ($settings['type'] === 'dryer' && (float)($device['appliance_door_watts'] ?? 0) > 0)
            || ($settings['type'] === 'washer' && !empty(notifySetting($pdo, 'laundry_card')['dryer'])),
        'last_cycle' => $last ? [
            'started_at' => $last['started_at'],
            'ended_at' => $last['ended_at'],
            'minutes' => (int)$last['minutes'],
            'seconds' => (int)$last['seconds'],
            'energy_kwh' => round((float)$last['energy_kwh'], 3)
        ] : null
    ];
}

// What electricity costs, in dollars per kWh (settings electricity_rate): one price for every cost shown, set in Configuration >
// Electricity or under Cost in the thermostat's Efficiency tab
const ELECTRICITY_RATE_DEFAULT = 0.25;

function electricityRate($pdo) {
    $rate = $pdo->query("SELECT value FROM settings WHERE name = 'electricity_rate'")->fetchColumn();
    return is_numeric($rate) ? (float)$rate : ELECTRICITY_RATE_DEFAULT;
}

function saveElectricityRate($pdo, $rate) {
    if (!is_numeric($rate) || $rate < 0 || $rate > 5) throw new Exception('The rate must be between $0 and $5 per kWh');
    $pdo->prepare("INSERT INTO settings (name, value) VALUES ('electricity_rate', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute([(string)round((float)$rate, 4)]);
    return electricityRate($pdo);
}
