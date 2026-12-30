<?php
// line_power.php - The house's power line as the plugs see it (Electricity > House power): voltage from every plug that
// measures it (Innr, Third Reality, Kasa) and frequency from those that measure that too (Third Reality Gen3), averaged
// across the plugs reporting now. The plugs' readings are logged once a minute (device_power_log, shared/power.php).
// scripts/ups_monitor.php calls lineWatch() to send a Power alert when the frequency (or, if chosen, the voltage) leaves
// its range for a while, and again when it's back: on the grid it holds 60 Hz; a generator can wander off it.
// And utilityWatch(): after an outage, when the house has gone from the generator back to utility power.

require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/history_period.php';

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
// (params: a chosen start and end, else the last $hours)
function linePowerHistory(PDO $pdo, int $hours, array $params = []) {
    if ($hours === 8760) {  // by the day
        require_once __DIR__ . '/year_history.php';
        return ['hours' => $hours, 'step' => 86400, 'points' => linePowerYear($pdo, historyPeriod($params, $hours * 3600))];
    }
    $steps = [1 => 60, 24 => 300, 168 => 1800, 720 => 7200, 2160 => 21600];
    $hours = isset($steps[$hours]) ? $hours : 24;
    $step = $steps[$hours];
    $period = historyPeriod($params, $hours * 3600);
    $stmt = $pdo->prepare("
        SELECT FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(recorded_at) / $step) * $step) AS at,
               ROUND(AVG(NULLIF(voltage, 0)), 1) AS volts, MIN(NULLIF(voltage, 0)) AS volts_min, MAX(voltage) AS volts_max,
               ROUND(AVG(NULLIF(frequency, 0)), 2) AS hz, MIN(NULLIF(frequency, 0)) AS hz_min, MAX(frequency) AS hz_max
        FROM device_power_log
        WHERE recorded_at >= ? AND recorded_at < ? AND (voltage IS NOT NULL OR frequency IS NOT NULL)
        GROUP BY at ORDER BY at");
    $stmt->execute([$period['from'], $period['to']]);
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

// ---- Back on utility power (2026-12-24)
// Nothing says which one is feeding the house, but the generator runs about 2.5 V below the utility here. After an outage,
// each plug is compared with its own average in the hour before it, and the middle plug's difference, minute by minute, is
// the house's (plugs read a volt or two apart, and one with a motor starting dips). Clearly below: it's the generator.
// Then a lasting step up from the generator's own level is the utility coming back. Not "back to where it was": the
// utility moves around too (on 2026-12-24 it came back 1 V lower than before the outage, 1.4 V above the generator).
const UTILITY_MIN_OUTAGE = 8;       // seconds: the generator needs longer than this to start and take over (20 s on 2026-12-24)
const UTILITY_BELOW_VOLTS = 1.5;   // this far below before the outage: on the generator
const UTILITY_STEP_VOLTS = 0.9;    // this far above the generator's level...
const UTILITY_STEP_MINUTES = 5;    // ...as the middle of this many minutes
const UTILITY_SETTLE_SECONDS = 180;  // after the changeover, before it counts (motors starting again)
const UTILITY_DECIDE_SECONDS = 720;  // no generator seen this long after the power came back: it was the utility

function medianOf(array $values) {
    if (!$values) return null;
    sort($values);
    $n = count($values);
    return ($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2;
}

// The middle plug's difference from its baseline for each minute (unix minute => volts), between two times
function utilityDifferences(PDO $pdo, array $baseline, int $from, int $to) {
    $marks = implode(',', array_fill(0, count($baseline), '?'));
    $stmt = $pdo->prepare("SELECT device, FLOOR(UNIX_TIMESTAMP(recorded_at) / 60) AS minute, AVG(voltage) AS volts FROM device_power_log
                           WHERE device IN ($marks) AND recorded_at >= FROM_UNIXTIME(?) AND recorded_at < FROM_UNIXTIME(?) AND voltage > 0
                           GROUP BY device, minute");
    $stmt->execute([...array_map('strval', array_keys($baseline)), $from, $to]);
    $minutes = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $minutes[(int)$r['minute']][] = $r['volts'] - $baseline[$r['device']];
    ksort($minutes);
    return array_map('medianOf', array_filter($minutes, fn($plugs) => count($plugs) >= 3));
}

// One look. $last: the latest outage that's over ({id, started, ended}). $state: {outage, phase, baseline, since}; phase
// 'checking' (generator or utility?), 'generator' or 'done' (after the generator: with since, when it took over, and back).
// Returns [new state, null or what to tell].
function utilityStep(PDO $pdo, array $state, array $last, int $now) {
    $active = in_array($state['phase'] ?? '', ['checking', 'generator'], true);
    if (!$active) {
        if (($state['outage'] ?? 0) >= $last['id']) return [$state, null];
        if ($last['ended'] - $last['started'] < UTILITY_MIN_OUTAGE) return [['outage' => $last['id']] + $state + ['phase' => 'done'], null];
        $stmt = $pdo->prepare("SELECT device, AVG(voltage) FROM device_power_log
                               WHERE recorded_at >= FROM_UNIXTIME(?) AND recorded_at < FROM_UNIXTIME(?) AND voltage > 0 GROUP BY device HAVING COUNT(*) >= 10");
        $stmt->execute([$last['started'] - 3600, $last['started'] - 60]);
        $baseline = array_map(fn($v) => round((float)$v, 2), $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        $state = ['outage' => $last['id'], 'first' => $last['id'], 'phase' => count($baseline) >= 3 ? 'checking' : 'done', 'baseline' => $baseline, 'since' => $last['ended']];
        if ($state['phase'] === 'done') return [$state, null];
    } elseif ($last['id'] > $state['outage']) {
        // Out again meanwhile (switching over makes a blink of its own): still compared with before the first outage
        $state['outage'] = $last['id'];
        if ($state['phase'] === 'checking') $state['since'] = $last['ended'];
    }
    $settled = $state['since'] + UTILITY_SETTLE_SECONDS;
    $recentFrom = $now - UTILITY_STEP_MINUTES * 60;
    if ($recentFrom < $settled) return [$state, null];
    $recent = utilityDifferences($pdo, $state['baseline'], $recentFrom, $now);
    if (count($recent) < UTILITY_STEP_MINUTES - 1) return [$state, null];  // the plugs aren't all reporting
    $level = medianOf($recent);
    $usual = array_sum($state['baseline']) / count($state['baseline']);
    if ($state['phase'] === 'checking') {
        if ($level <= -UTILITY_BELOW_VOLTS) {
            $state['phase'] = 'generator';
            return [$state, ['now' => 'generator', 'volts' => round($usual + $level, 1), 'usual' => round($usual, 1)]];
        }
        if ($now - $state['since'] > UTILITY_DECIDE_SECONDS) $state = ['outage' => $state['outage'], 'phase' => 'done'];
        return [$state, null];
    }
    // The generator's level: its first hour (not the latest one, which would take on a step that was just missed)
    $before = utilityDifferences($pdo, $state['baseline'], $settled, min($settled + 3600, $recentFrom));
    if (count($before) < UTILITY_STEP_MINUTES) return [$state, null];
    $generator = medianOf($before);
    if ($level - $generator < UTILITY_STEP_VOLTS) return [$state, null];
    $event = ['now' => 'utility', 'from' => round($usual + $generator, 1), 'to' => round($usual + $level, 1), 'seconds' => max(60, $recentFrom - $state['since'])];
    return [['outage' => $last['id'], 'phase' => 'done', 'since' => $state['since'], 'back' => $recentFrom], $event];
}

// Every minute from scripts/ups_monitor.php, while no outage is going on. State in settings.utility_watch.
function utilityWatch(PDO $pdo, $log) {
    $last = $pdo->query("SELECT id, UNIX_TIMESTAMP(started_at) AS started, UNIX_TIMESTAMP(ended_at) AS ended FROM power_outages
                         WHERE ended_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$last) return;
    $state = notifySetting($pdo, 'utility_watch');
    [$new, $event] = utilityStep($pdo, $state, array_map('intval', $last), time());
    if ($new != $state) {
        notifySaveSetting($pdo, 'utility_watch', $new);  // before the alert, so it's never sent twice
        if (($new['phase'] ?? '') !== ($state['phase'] ?? '')) $log->logInfoMsg('After the outage: ' . $new['phase']);
    }
    if (!$event) return;
    // Kept with the outage it started with, for the Electricity page
    $first = (int)($state['first'] ?? $new['first'] ?? $last['id']);
    if ($event['now'] === 'generator') {
        $pdo->prepare("UPDATE power_outages SET generator_from = FROM_UNIXTIME(?), generator_volts = ?, usual_volts = ? WHERE id = ?")
            ->execute([$new['since'], $event['volts'], $event['usual'], $first]);
        $log->logInfoMsg("Running on the generator: {$event['volts']} V, usually {$event['usual']} V");
        powerActivity($pdo, 'is coming from the generator');
        sendNotification('Running on generator', 'The generator has most likely taken over since ' . date('g:i A', $new['since'])
            . ": the house is at about {$event['volts']} V, from {$event['usual']} V before the power went out. "
            . "You'll be told when the utility looks to be back.", 3, ['zap'], 'power');
        return;
    }
    $pdo->prepare("UPDATE power_outages SET generator_to = FROM_UNIXTIME(?) WHERE id = ?")->execute([$new['back'], $first]);
    $ran = powerDurationText($event['seconds']);
    $log->logInfoMsg("Probably back on utility power: {$event['from']} to {$event['to']} V");
    powerActivity($pdo, "is probably back on the utility, after about $ran on the generator");
    sendNotification('Probably back on utility power', "The house's voltage went up from about {$event['from']} to {$event['to']} V and stayed there, "
        . "so the utility is most likely back, after about $ran on the generator. The Mobile Link app can confirm it.",
        3, ['zap', 'white_check_mark'], 'power');
}

// What's feeding the house, for the Electricity page (js/electricity.js): {source: 'generator', since}, or for a day
// after it {source: 'utility', since, generator_since}. Null otherwise (nothing to say), and while the power is out.
const POWER_SOURCE_SHOW_BACK = 86400;
function powerSource(PDO $pdo) {
    $state = notifySetting($pdo, 'utility_watch');
    if (($state['phase'] ?? '') === 'generator') {
        if ($pdo->query("SELECT 1 FROM power_outages WHERE ended_at IS NULL LIMIT 1")->fetchColumn()) return null;
        return ['source' => 'generator', 'since' => (int)$state['since']];
    }
    // From the runs, not the state: another outage since (a UPS test) starts that over
    $stmt = $pdo->prepare("SELECT UNIX_TIMESTAMP(generator_from) AS started, UNIX_TIMESTAMP(generator_to) AS back FROM power_outages
                           WHERE generator_to > FROM_UNIXTIME(?) ORDER BY id DESC LIMIT 1");
    $stmt->execute([time() - POWER_SOURCE_SHOW_BACK]);
    $run = $stmt->fetch(PDO::FETCH_ASSOC);
    return $run ? ['source' => 'utility', 'since' => (int)$run['back'], 'generator_since' => (int)$run['started']] : null;
}
