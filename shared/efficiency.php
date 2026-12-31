<?php
// efficiency.php - How hard the furnace (or air conditioner) works for the weather: the thermostat's Efficiency tab (js/efficiency.js).
// A house loses heat in proportion to how much warmer it is inside than out, so the hours of heating a day follow a straight line:
//   hours = base + slope x (average inside - average outside)          (cooling: outside - inside)
// The line is fitted to the house's own last 365 days (thermostat_daily, and the Outside sensor's 15-minute summary); each day is then
// set against it: more hours than the line is a day that took more heating than its weather explains. Run time isn't fuel: gas is
// estimated from the furnace's rated input, and space heaters, cooking and sun make it look better than it is.
require_once __DIR__ . '/year_history.php';
require_once __DIR__ . '/sensor_history.php';

const EFFICIENCY_DEFAULTS = ['furnace_btu' => 60000,  // BTU an hour in: the Carrier 59SC6A060M17 (its data sheet)
                             'gas_price' => 1.00,     // $ per Ccf: about Michigan's average home price, delivery included (EIA, January 2026)
                             // The furnace's electricity. Its data sheet has no watts, so these are estimates: heating moves about 900 CFM
                             // (870-995 by duct pressure) at the 0.33-0.5 W per CFM measured for this kind of motor, plus the small exhaust
                             // fan: 300-500 W. The fan alone runs at its lowest speed
                             'blower_watts' => 400, 'fan_watts' => 100,  // (electric_price: electricityRate(), shared/power.php)
                             'ac_watts' => 2500,     // the air conditioner outside while cooling: a guess for a house this size (about 2.5 tons)
                             // The prices are the whole bill's, its fixed monthly charges included (the owner's choice, 2026-12-31): what it
                             // really costs. How much of each is those charges, which heating less doesn't lower: left out of savings
                             'gas_fixed' => 0, 'electric_fixed' => 0];
const BTU_PER_CCF = 103700;
const EFFICIENCY_FIT_DAYS = 365;
const EFFICIENCY_MIN_DAYS = 14;         // fewer than this and there's no line yet
const EFFICIENCY_MIN_DIFFERENCE = 10;   // °F, heating: on milder days sun and people decide, not the furnace
const EFFICIENCY_MIN_READINGS = 2500;   // of a day's 2880 from the thermostat...
const EFFICIENCY_MIN_QUARTERS = 80;     // ...and 96 quarter-hours outside: else the day isn't whole

function efficiencySettings($pdo) {
    $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = 'efficiency'");
    $stmt->execute();
    return array_map('floatval', array_intersect_key(json_decode((string)$stmt->fetchColumn(), true) ?: [], EFFICIENCY_DEFAULTS) + EFFICIENCY_DEFAULTS)
        + ['electric_price' => electricityRate($pdo)];
}

function saveEfficiencySettings($pdo, array $data) {
    $settings = efficiencySettings($pdo);
    foreach (['furnace_btu' => [10000, 300000, 'The furnace size must be 10,000 to 300,000 BTU an hour'],
              'gas_price' => [0, 20, 'The gas price must be $0 to $20 per Ccf'],
              'blower_watts' => [0, 2000, 'The furnace\'s watts must be 0 to 2,000'],
              'fan_watts' => [0, 2000, 'The fan\'s watts must be 0 to 2,000'],
              'ac_watts' => [0, 10000, 'The air conditioner\'s watts must be 0 to 10,000'],
              'electric_price' => [0, 5, 'The electricity price must be $0 to $5 per kWh'],
              'gas_fixed' => [0, 20, 'The fixed part of the gas price must be $0 to $20 per Ccf'],
              'electric_fixed' => [0, 5, 'The fixed part of the electricity price must be $0 to $5 per kWh']] as $key => [$min, $max, $error]) {
        if (!array_key_exists($key, $data)) continue;
        if (!is_numeric($data[$key]) || $data[$key] < $min || $data[$key] > $max) throw new Exception($error);
        $settings[$key] = round((float)$data[$key], 4);
    }
    if ($settings['gas_fixed'] > $settings['gas_price'] || $settings['electric_fixed'] > $settings['electric_price']) {
        throw new Exception('The fixed part can\'t be more than the price it is part of');
    }
    if (array_key_exists('electric_price', $data)) saveElectricityRate($pdo, $settings['electric_price']);
    unset($settings['electric_price']);
    $pdo->prepare("INSERT INTO settings (name, value) VALUES ('efficiency', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")->execute([json_encode($settings)]);
    return efficiencySettings($pdo);
}

// The whole days of the period, oldest first: [{day, in, out, diff, hours, fan: hours the fan ran by itself}]. mode: heat or cool
function efficiencyDays($pdo, string $thermostat, string $mode, array $period) {
    $mac = outsideSensorMac($pdo);
    if (!$mac) return [];
    freshSensorSummary($pdo);
    $stmt = $pdo->prepare("SELECT DATE(timestamp) AS day, SUM(temp_sum) / SUM(temp_n) AS temp, COUNT(*) AS n FROM thermometer_history_15min
                           WHERE mac = ? AND timestamp >= ? AND timestamp < ? AND temp_n > 0 GROUP BY day");
    $stmt->execute([$mac, date('Y-m-d', $period['start']), $period['to']]);
    $outside = $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $rows = dailyRows($pdo, 'thermostat_daily', $period, ' AND thermostat_id = ?', [$thermostat],
        fn($from, $until) => array_filter(thermostatDays($pdo, $from, $until), fn($r) => $r['thermostat_id'] === $thermostat));
    $whole = function_exists('demoMode') && demoMode() ? EFFICIENCY_MIN_READINGS / 10 : EFFICIENCY_MIN_READINGS;  // the demo's are 5 minutes apart
    $days = [];
    foreach ($rows as $row) {
        $out = $outside[$row['day']] ?? null;
        if ($row['day'] >= date('Y-m-d') || !$out || $out['n'] < EFFICIENCY_MIN_QUARTERS || $row['temp_n'] < $whole) continue;
        $in = $row['temp_sum'] / $row['temp_n'];
        $diff = $mode === 'cool' ? $out['temp'] - $in : $in - $out['temp'];
        $days[] = ['day' => $row['day'], 'in' => round($in, 1), 'out' => round((float)$out['temp'], 1), 'diff' => round($diff, 2),
                   'hours' => round($row["{$mode}_seconds"] / 3600, 3),
                   'fan' => round(max(0, $row['fan_seconds'] - $row['heat_seconds'] - $row['cool_seconds']) / 3600, 3)];
    }
    return $days;
}

// Days the line can speak for: cold enough (or for cooling, it ran), and the heat not just switched off
function efficiencyCounts(array $day, string $mode) {
    return $day['hours'] > 0 && ($mode === 'cool' || $day['diff'] >= EFFICIENCY_MIN_DIFFERENCE);
}

// The straight line through the days: {base, slope: hours per °F, r2: the share of the differences it explains, sd: a day's usual
// distance from it, hours; n}, or null
function efficiencyFit(array $days, string $mode) {
    $days = array_values(array_filter($days, fn($d) => efficiencyCounts($d, $mode)));
    $n = count($days);
    if ($n < EFFICIENCY_MIN_DAYS) return null;
    $mx = array_sum(array_column($days, 'diff')) / $n;
    $my = array_sum(array_column($days, 'hours')) / $n;
    $xx = $xy = $yy = 0;
    foreach ($days as $d) {
        $xx += ($d['diff'] - $mx) ** 2;
        $xy += ($d['diff'] - $mx) * ($d['hours'] - $my);
        $yy += ($d['hours'] - $my) ** 2;
    }
    if ($xx <= 0 || $yy <= 0 || $xy <= 0) return null;  // all alike, or no relation to the weather yet
    $slope = $xy / $xx;
    return ['base' => round($my - $slope * $mx, 4), 'slope' => round($slope, 5), 'r2' => round($xy * $xy / $xx / $yy, 3),
            'sd' => round(sqrt(max(0, $yy - $slope * $xy) / ($n - 2)), 3), 'n' => $n];
}

function efficiencyExpected(array $fit, float $diff) {
    return round(max(0, $fit['base'] + $fit['slope'] * $diff), 3);
}

// Totals of some days: hours of all of them; expected against the hours of those the line speaks for
function efficiencyTotals(array $days) {
    $scored = array_filter($days, fn($d) => $d['expected'] !== null);
    $avg = fn($key) => $days ? round(array_sum(array_column($days, $key)) / count($days), 1) : null;
    $expected = array_sum(array_column($scored, 'expected'));
    return ['days' => count($days), 'hours' => round(array_sum(array_column($days, 'hours')), 2),
            'fan' => round(array_sum(array_column($days, 'fan')), 2), 'in' => $avg('in'), 'out' => $avg('out'),
            'scored' => count($scored), 'ratio' => $expected > 0 ? round(array_sum(array_column($scored, 'hours')) / $expected, 3) : null];
}

function efficiencyReport($pdo, string $thermostat, string $mode, array $period) {
    $now = time();
    $all = efficiencyDays($pdo, $thermostat, $mode, ['start' => $now - EFFICIENCY_FIT_DAYS * 86400, 'end' => $now + 1, 'to' => date('Y-m-d H:i:s', $now + 1)]);
    $fit = efficiencyFit($all, $mode);
    $score = fn($days) => array_map(fn($d) => $d + ['expected' => $fit && efficiencyCounts($d, $mode) ? efficiencyExpected($fit, $d['diff']) : null], $days);
    $all = $score($all);
    $months = [];
    foreach ($all as $d) $months[substr($d['day'], 0, 7)][] = $d;
    $days = $score(efficiencyDays($pdo, $thermostat, $mode, $period));
    // What a degree is worth: the recent days' line, against what they took
    $recent = array_filter(array_slice($all, -30), fn($d) => $d['expected'] !== null);
    $hours = $recent ? array_sum(array_column($recent, 'expected')) / count($recent) : 0;
    return ['mode' => $mode, 'fit' => $fit, 'days' => $days, 'total' => efficiencyTotals($days), 'latest' => $all ? end($all) : null,
            'degree' => $fit && $hours > 0 ? ['hours' => $fit['slope'], 'share' => round($fit['slope'] / $hours, 3)] : null,
            'months' => array_reverse(array_map(fn($m) => ['month' => $m] + efficiencyTotals($months[$m]), array_keys($months))),
            'settings' => efficiencySettings($pdo) + ['btu_per_ccf' => BTU_PER_CCF]];
}

// The last days all well over the line, though it was fitted without them: a filter, a window, or the furnace itself
const EFFICIENCY_ALERT_DAYS = 3;
const EFFICIENCY_ALERT_OVER = 1.15;     // together, this much more than expected
const EFFICIENCY_ALERT_BASELINE = 30;   // days the line needs behind it (with 21, a mild November made a normal December look bad)
const EFFICIENCY_ALERT_AGAIN_DAYS = 14;

// {ratio, hours, expected} if the EFFICIENCY_ALERT_DAYS up to $day call for an alert, else null. $all: efficiencyDays
function efficiencyTrouble(array $all, string $mode, string $day) {
    $first = date('Y-m-d', strtotime("$day -" . (EFFICIENCY_ALERT_DAYS - 1) . ' days'));
    $last = array_filter($all, fn($d) => $d['day'] >= $first && $d['day'] <= $day && efficiencyCounts($d, $mode));
    $before = date('Y-m-d', strtotime("$day -14 days"));
    $fit = efficiencyFit(array_filter($all, fn($d) => $d['day'] < $before), $mode);
    if (count($last) < EFFICIENCY_ALERT_DAYS || !$fit || $fit['n'] < EFFICIENCY_ALERT_BASELINE || $fit['r2'] < .5) return null;
    $hours = $expected = 0;
    foreach ($last as $d) {
        $e = efficiencyExpected($fit, $d['diff']);
        if ($d['hours'] < $e + $fit['sd']) return null;
        $hours += $d['hours'];
        $expected += $e;
    }
    return $expected > 0 && $hours / $expected >= EFFICIENCY_ALERT_OVER ? ['ratio' => $hours / $expected, 'hours' => $hours, 'expected' => $expected] : null;
}

// Once a day (scripts/schedule_runner.php). settings efficiency_alerts: "<thermostat> <mode>" => the day it last said so
function runEfficiencyAlerts($pdo, $log) {
    if (!notifyConfigured('climate')) return;
    $now = time();
    $told = $before = notifySetting($pdo, 'efficiency_alerts');
    foreach ($pdo->query("SELECT id, name FROM sensi_thermostats")->fetchAll(PDO::FETCH_ASSOC) as $t) {
        foreach (['heat' => 'heating', 'cool' => 'cooling'] as $mode => $word) {
            $all = efficiencyDays($pdo, $t['id'], $mode, ['start' => $now - EFFICIENCY_FIT_DAYS * 86400, 'end' => $now + 1, 'to' => date('Y-m-d H:i:s', $now + 1)]);
            $trouble = efficiencyTrouble($all, $mode, date('Y-m-d', strtotime('yesterday')));
            $key = "{$t['id']} $mode";
            if (!$trouble || (isset($told[$key]) && strtotime($told[$key]) > $now - EFFICIENCY_ALERT_AGAIN_DAYS * 86400)) continue;
            $over = round(($trouble['ratio'] - 1) * 100);
            $ok = sendNotification("The $word is running more than it should", "It ran $over% more than the weather explains over the last " . EFFICIENCY_ALERT_DAYS
                . ' days (' . round($trouble['hours'], 1) . ' hours, ' . round($trouble['expected'], 1) . " expected). Check the filter, and for an open window or door.",
                3, ['house'], 'climate');
            if ($ok) {
                $told[$key] = date('Y-m-d');
                $log->logInfoMsg("Alert sent: $word $over% over expected");
            }
        }
    }
    if ($told !== $before) notifySaveSetting($pdo, 'efficiency_alerts', $told);
}
