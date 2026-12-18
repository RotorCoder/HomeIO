<?php
// line_power.php - The house's power line as the plugs see it (Electricity > House power): voltage from every plug that
// measures it (Innr, Third Reality, Kasa) and frequency from those that measure that too (Third Reality Gen3), averaged
// across the plugs reporting now. The plugs' readings are logged once a minute (device_power_log, shared/power.php).
// scripts/ups_monitor.php calls lineWatch() to send a Power alert when the frequency (or, if chosen, the voltage) leaves
// its range for a while, and again when it's back: on the grid it holds 60 Hz; a generator can wander off it.

require_once __DIR__ . '/notify.php';

const LINE_FRESH_SECONDS = 180;  // a plug's reading older than this doesn't count as "now"
const LINE_ALERT_DEFAULTS = [
    'frequency' => ['enabled' => true, 'low' => 59.5, 'high' => 60.5],
    'voltage' => ['enabled' => false, 'low' => 110, 'high' => 130],
    'seconds' => 30,  // out of range this long before an alert (one odd reading isn't worth one)
];

function linePowerSettings(PDO $pdo) {
    $saved = notifySetting($pdo, 'line_alerts');
    $out = LINE_ALERT_DEFAULTS;
    foreach (['frequency', 'voltage'] as $kind) {
        foreach (['enabled', 'low', 'high'] as $key) {
            if (isset($saved[$kind][$key])) $out[$kind][$key] = $key === 'enabled' ? (bool)$saved[$kind][$key] : (float)$saved[$kind][$key];
        }
    }
    if (isset($saved['seconds'])) $out['seconds'] = max(5, min(3600, (int)$saved['seconds']));
    return $out;
}

function linePowerSaveSettings(PDO $pdo, array $data) {
    $out = linePowerSettings($pdo);
    $limits = ['frequency' => [40, 70], 'voltage' => [80, 160]];
    foreach (['frequency', 'voltage'] as $kind) {
        if (!isset($data[$kind]) || !is_array($data[$kind])) continue;
        if (isset($data[$kind]['enabled'])) $out[$kind]['enabled'] = (bool)$data[$kind]['enabled'];
        foreach (['low', 'high'] as $key) {
            if (isset($data[$kind][$key]) && is_numeric($data[$kind][$key])) {
                $out[$kind][$key] = round(max($limits[$kind][0], min($limits[$kind][1], (float)$data[$kind][$key])), 2);
            }
        }
        if ($out[$kind]['low'] >= $out[$kind]['high']) throw new Exception(ucfirst($kind) . ': the low end must be below the high end');
    }
    if (isset($data['seconds']) && is_numeric($data['seconds'])) $out['seconds'] = max(5, min(3600, (int)$data['seconds']));
    notifySaveSetting($pdo, 'line_alerts', $out);
    return $out;
}

// Now: the average (and the spread) of the plugs reporting in the last LINE_FRESH_SECONDS, and each plug
function linePowerNow(PDO $pdo) {
    $rows = $pdo->query("SELECT device, COALESCE(NULLIF(preferredName, ''), device_name) AS name, voltage, frequency,
                                UNIX_TIMESTAMP(power_updated) AS at
                         FROM devices WHERE online = 1 AND power_updated > NOW() - INTERVAL " . LINE_FRESH_SECONDS . " SECOND
                           AND (voltage IS NOT NULL OR frequency IS NOT NULL)
                         ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    $stat = function ($key) use ($rows) {
        $values = array_values(array_filter(array_map(fn($r) => $r[$key] === null ? null : (float)$r[$key], $rows), fn($v) => $v !== null && $v > 0));
        if (!$values) return null;
        return ['avg' => round(array_sum($values) / count($values), $key === 'frequency' ? 2 : 1),
                'min' => min($values), 'max' => max($values), 'plugs' => count($values)];
    };
    return [
        'voltage' => $stat('voltage'),
        'frequency' => $stat('frequency'),
        'plugs' => array_map(fn($r) => ['device' => $r['device'], 'name' => $r['name'],
            'voltage' => $r['voltage'] === null ? null : (float)$r['voltage'],
            'frequency' => $r['frequency'] === null ? null : (float)$r['frequency'], 'at' => (int)$r['at']], $rows),
    ];
}

// History: per step, the average across plugs and the lowest and highest any plug read
function linePowerHistory(PDO $pdo, int $hours) {
    $steps = [1 => 60, 24 => 300, 168 => 1800, 720 => 7200];
    $hours = isset($steps[$hours]) ? $hours : 24;
    $step = $steps[$hours];
    $stmt = $pdo->prepare("
        SELECT FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(recorded_at) / $step) * $step) AS at,
               ROUND(AVG(NULLIF(voltage, 0)), 1) AS volts, MIN(NULLIF(voltage, 0)) AS volts_min, MAX(voltage) AS volts_max,
               ROUND(AVG(NULLIF(frequency, 0)), 2) AS hz, MIN(NULLIF(frequency, 0)) AS hz_min, MAX(frequency) AS hz_max
        FROM device_power_log
        WHERE recorded_at > NOW() - INTERVAL ? HOUR AND (voltage IS NOT NULL OR frequency IS NOT NULL)
        GROUP BY at ORDER BY at");
    $stmt->execute([$hours]);
    $num = fn($v) => $v === null ? null : round((float)$v, 2);
    return ['hours' => $hours, 'step' => $step, 'points' => array_map(fn($r) => ['at' => $r['at'],
        'volts' => $num($r['volts']), 'volts_min' => $num($r['volts_min']), 'volts_max' => $num($r['volts_max']),
        'hz' => $num($r['hz']), 'hz_min' => $num($r['hz_min']), 'hz_max' => $num($r['hz_max'])], $stmt->fetchAll(PDO::FETCH_ASSOC))];
}

// Every few seconds from scripts/ups_monitor.php: the house average outside its range for the chosen time is a Power
// alert, once, and back inside it another. State in settings.line_alert_state, so a restart neither forgets nor repeats.
function lineWatch(PDO $pdo, $log) {
    $settings = linePowerSettings($pdo);
    $now = linePowerNow($pdo);
    $state = notifySetting($pdo, 'line_alert_state');
    $changed = false;
    $units = ['frequency' => 'Hz', 'voltage' => 'V'];
    foreach (['frequency', 'voltage'] as $kind) {
        $s = $state[$kind] ?? ['since' => null, 'alerted' => false];
        $reading = $now[$kind]['avg'] ?? null;
        $out = $settings[$kind]['enabled'] && $reading !== null
            && ($reading < $settings[$kind]['low'] || $reading > $settings[$kind]['high']);
        $shown = $reading === null ? '' : rtrim(rtrim(number_format($reading, $kind === 'frequency' ? 2 : 1, '.', ''), '0'), '.');
        $label = $kind === 'frequency' ? 'Power frequency' : 'Power voltage';
        if ($out) {
            if (!$s['since']) { $s['since'] = time(); $changed = true; }
            if (!$s['alerted'] && time() - $s['since'] >= $settings['seconds']) {
                $s['alerted'] = true;
                $changed = true;
                $range = "{$settings[$kind]['low']}–{$settings[$kind]['high']} {$units[$kind]}";
                $log->logInfoMsg("$label out of range: $shown {$units[$kind]}");
                sendNotification("$label $shown {$units[$kind]}", "The house's power is at $shown {$units[$kind]} (normal $range), "
                    . "averaged over {$now[$kind]['plugs']} plug" . ($now[$kind]['plugs'] === 1 ? '' : 's') . '. '
                    . ($kind === 'frequency' ? 'On the grid it holds 60 Hz: the generator may be running, or the grid is unsteady.'
                                             : 'A brown-out or a surge can harm motors and electronics.'),
                    4, ['zap'], 'power');
            }
        } elseif ($s['since'] && ($reading !== null || !$settings[$kind]['enabled'])) {
            if ($s['alerted'] && $reading !== null) {
                $log->logInfoMsg("$label back to normal: $shown {$units[$kind]}");
                sendNotification("$label back to normal", "The house's power is back to $shown {$units[$kind]}.", 2, ['white_check_mark'], 'power');
            }
            $s = ['since' => null, 'alerted' => false];
            $changed = true;
        }
        $state[$kind] = $s;
    }
    if ($changed) notifySaveSetting($pdo, 'line_alert_state', $state);
}
