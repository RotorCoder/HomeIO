<?php
// year_history.php - A year at a time, by the month (js/year-history.js). Readings a minute apart are only kept for POWER_KEEP_DAYS,
// and a year of them would be slow to add up, so each day's totals are kept for good:
//   device_power_daily: a plug's energy, average and peak watts, and its line voltage
//   thermostat_daily:   how long heat, cool and the fan ran, and the temperature
// dailyCatchUp() adds the days that are over: whenever a year is asked for, and before old power readings are dropped
// (shared/power.php). Today is worked out from the readings each time.
require_once __DIR__ . '/schema_cache.php';
require_once __DIR__ . '/history_period.php';
require_once __DIR__ . '/power.php';

const YEAR_HOURS = 8760;
const DAILY_SETTLE_SECONDS = 600;  // a day is over this long after midnight: its last readings are in

function ensureYearTables($pdo) {
    static $done = false;
    if ($done) return;
    if (!schemaReady(__FUNCTION__, __FILE__)) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS device_power_daily (
            device VARCHAR(64) NOT NULL,
            day DATE NOT NULL,
            samples INT NOT NULL,
            power_avg FLOAT NOT NULL,
            power_max FLOAT NOT NULL,
            energy_kwh DOUBLE NOT NULL,
            measured TINYINT(1) NOT NULL DEFAULT 0,
            volts_sum DOUBLE NULL,
            volts_n INT NOT NULL DEFAULT 0,
            volts_min FLOAT NULL,
            volts_max FLOAT NULL,
            PRIMARY KEY (device, day),
            KEY idx_day (day)
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS thermostat_daily (
            thermostat_id VARCHAR(64) NOT NULL,
            day DATE NOT NULL,
            heat_seconds INT NOT NULL,
            cool_seconds INT NOT NULL,
            fan_seconds INT NOT NULL,
            temp_sum DOUBLE NULL,
            temp_n INT NOT NULL DEFAULT 0,
            PRIMARY KEY (thermostat_id, day)
        )");
        schemaMarkReady(__FUNCTION__, __FILE__);
    }
    $done = true;
}

// The first day not in a daily table yet (null: no readings at all). $source: the readings' table
function dailyNext($pdo, $table, $source) {
    $last = $pdo->query("SELECT MAX(day) FROM $table")->fetchColumn();
    if ($last) return date('Y-m-d', strtotime("$last +1 day"));
    $first = $pdo->query("SELECT MIN(recorded_at) FROM $source")->fetchColumn();
    return $first ? substr($first, 0, 10) : null;
}

function dailyCatchUp($pdo) {
    ensurePowerTables($pdo);
    ensureYearTables($pdo);
    $until = date('Y-m-d', time() - DAILY_SETTLE_SECONDS);  // that day isn't over
    foreach (['device_power_daily' => ['device_power_log', 'powerDays'], 'thermostat_daily' => ['sensi_history', 'thermostatDays']] as $table => [$source, $days]) {
        try {
            $from = dailyNext($pdo, $table, $source);
            if (!$from || $from >= $until) continue;
            foreach ($days($pdo, $from, $until) as $row) {
                $columns = array_keys($row);
                $pdo->prepare("REPLACE INTO $table (" . implode(', ', $columns) . ") VALUES (" . implode(', ', array_fill(0, count($columns), '?')) . ")")
                    ->execute(array_values($row));
            }
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') throw $e;  // no thermostat: its readings have no table
        }
    }
}

// Each plug's days from $from up to (not) $until, worked out from its readings. Kasa and Zigbee plugs meter their own energy: a
// count for the day, back to 0 at midnight (or a minute after it, so a count that only carries on isn't a new one); for the
// others each reading stands for about a minute.
function powerDays($pdo, $from, $until, $device = null) {
    $only = $device === null ? '' : ' AND l.device = ?';
    $params = [$from, $until, ...($device === null ? [] : [$device])];
    $stmt = $pdo->prepare("SELECT l.device, DATE(l.recorded_at) AS day, COUNT(*) AS samples, AVG(l.power) AS power_avg, MAX(l.power) AS power_max,
                                  SUM(l.power) / 60000 AS energy_kwh, 0 AS measured, SUM(NULLIF(l.voltage, 0)) AS volts_sum,
                                  COUNT(NULLIF(l.voltage, 0)) AS volts_n, MIN(NULLIF(l.voltage, 0)) AS volts_min, MAX(NULLIF(l.voltage, 0)) AS volts_max
                           FROM device_power_log l WHERE l.recorded_at >= ? AND l.recorded_at < ?$only GROUP BY l.device, day ORDER BY l.device, day");
    $stmt->execute($params);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $rows["{$row['device']} {$row['day']}"] = $row;
    $stmt = $pdo->prepare("
        SELECT device, DATE(recorded_at) AS day,
               SUM(IF(before_count IS NOT NULL AND energy_today >= before_count
                      AND (DATE(before_at) = DATE(recorded_at) OR recorded_at < before_at + INTERVAL 1 HOUR), energy_today - before_count, energy_today)) AS kwh
        FROM (SELECT l.device, l.recorded_at, l.energy_today,
                     LAG(l.energy_today) OVER (PARTITION BY l.device ORDER BY l.recorded_at, l.id) AS before_count,
                     LAG(l.recorded_at) OVER (PARTITION BY l.device ORDER BY l.recorded_at, l.id) AS before_at
              FROM device_power_log l JOIN devices d ON d.device = l.device AND d.brand IN ('kasa', 'zigbee')
              WHERE l.recorded_at >= ? - INTERVAL 1 DAY AND l.recorded_at < ? AND l.energy_today IS NOT NULL$only) counts
        WHERE recorded_at >= ? GROUP BY device, day");
    $stmt->execute([...$params, $from]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = "{$row['device']} {$row['day']}";
        if (isset($rows[$key])) $rows[$key] = ['energy_kwh' => $row['kwh'], 'measured' => 1] + $rows[$key];
    }
    return array_values($rows);
}

// The thermostat's days, likewise: each reading counts until the next, at most 2 minutes (as api/sensi.php thermostat-history)
function thermostatDays($pdo, $from, $until) {
    $stmt = $pdo->prepare("
        SELECT thermostat_id, DATE(recorded_at) AS day, SUM(IF(heat_demand > 0 OR aux_demand > 0, gap, 0)) AS heat_seconds,
               SUM(IF(cool_demand > 0, gap, 0)) AS cool_seconds, SUM(IF(fan_demand > 0, gap, 0)) AS fan_seconds, SUM(temp) AS temp_sum, COUNT(temp) AS temp_n
        FROM (SELECT thermostat_id, recorded_at, heat_demand, aux_demand, cool_demand, fan_demand, temp,
                     LEAST(COALESCE(TIMESTAMPDIFF(SECOND, recorded_at, LEAD(recorded_at) OVER (PARTITION BY thermostat_id ORDER BY recorded_at)), 30), 120) AS gap
              FROM sensi_history WHERE recorded_at >= ? AND recorded_at < ?) readings
        GROUP BY thermostat_id, day");
    $stmt->execute([$from, $until]);
    return array_map(fn($r) => array_map(fn($v) => $v ?? 0, $r), $stmt->fetchAll(PDO::FETCH_ASSOC));
}

// A period's days: the kept ones, and those since from the readings
function dailyRows($pdo, $table, $period, $where, $params, $since) {
    dailyCatchUp($pdo);
    [$from, $to] = [date('Y-m-d', $period['start']), date('Y-m-d', $period['end'] - 1)];
    $stmt = $pdo->prepare("SELECT * FROM $table WHERE day >= ? AND day <= ?$where ORDER BY day");
    $stmt->execute([$from, $to, ...$params]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($to < date('Y-m-d', time() - DAILY_SETTLE_SECONDS)) return $rows;
    $last = $pdo->query("SELECT MAX(day) FROM $table")->fetchColumn();
    $next = $last ? date('Y-m-d', strtotime("$last +1 day")) : $from;
    return [...$rows, ...$since(max($from, $next), date('Y-m-d', strtotime("$to +1 day")))];
}

// The months of a period, each starting as $blank
function periodMonths($period, $blank) {
    $months = [];
    for ($month = date('Y-m', $period['start']), $last = date('Y-m', $period['end'] - 1); $month <= $last; $month = date('Y-m', strtotime("$month-01 +1 month"))) {
        $months[$month] = ['month' => $month] + $blank;
    }
    return $months;
}

// A plug's year: {months: [{month, kwh, days, peak, peak_day; and for an appliance runs, seconds, run_kwh, done, done_seconds
// (loads or runs), drying_seconds, cooling_seconds, cooling_kwh, heating_seconds, heating_kwh}], measured, since: first watched}
function powerYear($pdo, $device, $period) {
    $months = periodMonths($period, ['kwh' => null, 'days' => 0, 'peak' => null, 'peak_day' => null, 'runs' => 0, 'seconds' => 0, 'run_kwh' => 0.0,
        'done' => 0, 'done_seconds' => 0, 'drying_seconds' => 0, 'cooling_seconds' => 0, 'cooling_kwh' => 0.0, 'heating_seconds' => 0, 'heating_kwh' => 0.0]);
    $measured = false;
    foreach (dailyRows($pdo, 'device_power_daily', $period, ' AND device = ?', [$device], fn($from, $until) => powerDays($pdo, $from, $until, $device)) as $row) {
        $m = &$months[substr($row['day'], 0, 7)];
        $m['kwh'] = round(($m['kwh'] ?? 0) + $row['energy_kwh'], 4);
        $m['days']++;
        if ($m['peak'] === null || $row['power_max'] > $m['peak']) [$m['peak'], $m['peak_day']] = [round((float)$row['power_max'], 1), $row['day']];
        unset($m);
        $measured = $measured || $row['measured'];
    }
    $add = function ($sql, $use) use ($pdo, $device, $period, &$months) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$device, $period['from'], $period['to']]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $months[$row['month']] = $use($row) + $months[$row['month']];
    };
    // A run counts in the month it began
    $ran = "DATE_FORMAT(started_at, '%Y-%m') AS month, SUM(TIMESTAMPDIFF(SECOND, started_at, COALESCE(ended_at, NOW()))) AS seconds, SUM(energy_kwh) AS kwh";
    $where = "WHERE device = ? AND started_at >= ? AND started_at < ?";
    $add("SELECT $ran, COUNT(*) AS runs, COUNT(ended_at) AS done, COALESCE(SUM(TIMESTAMPDIFF(SECOND, started_at, ended_at)), 0) AS done_seconds FROM appliance_cycles $where GROUP BY month",
        fn($r) => ['runs' => (int)$r['runs'], 'seconds' => (int)$r['seconds'], 'run_kwh' => (float)$r['kwh'], 'done' => (int)$r['done'], 'done_seconds' => (int)$r['done_seconds']]);
    $add("SELECT $ran FROM appliance_drying $where GROUP BY month", fn($r) => ['drying_seconds' => (int)$r['seconds']]);
    foreach (['cooling', 'heating'] as $mode) {
        $add("SELECT $ran FROM appliance_modes $where AND mode = '$mode' GROUP BY month", fn($r) => ["{$mode}_seconds" => (int)$r['seconds'], "{$mode}_kwh" => (float)$r['kwh']]);
    }
    $stmt = $pdo->prepare("SELECT MIN(first) FROM (SELECT MIN(started_at) AS first FROM appliance_cycles WHERE device = ? UNION ALL SELECT MIN(started_at) FROM appliance_drying WHERE device = ?
                           UNION ALL SELECT MIN(started_at) FROM appliance_modes WHERE device = ?) firsts");
    $stmt->execute([$device, $device, $device]);
    return ['months' => array_values($months), 'measured' => (bool)$measured, 'since' => $stmt->fetchColumn() ?: null];
}

// The thermostat's: [{month, days, heat_seconds, cool_seconds, fan_seconds, avg_temp}]
function thermostatYear($pdo, $id, $period) {
    $months = periodMonths($period, ['days' => 0, 'heat_seconds' => 0, 'cool_seconds' => 0, 'fan_seconds' => 0, 'temp_sum' => 0, 'temp_n' => 0]);
    $since = null;
    foreach (dailyRows($pdo, 'thermostat_daily', $period, ' AND thermostat_id = ?', [$id],
        fn($from, $until) => array_filter(thermostatDays($pdo, $from, $until), fn($r) => $r['thermostat_id'] === $id)) as $row) {
        $since = $since ?? $row['day'];
        $m = &$months[substr($row['day'], 0, 7)];
        $m['days']++;
        foreach (['heat_seconds', 'cool_seconds', 'fan_seconds', 'temp_sum', 'temp_n'] as $key) $m[$key] += $row[$key];
        unset($m);
    }
    $sum = fn($key) => array_sum(array_column($months, $key));
    return ['summary' => ['heat_seconds' => (int)$sum('heat_seconds'), 'cool_seconds' => (int)$sum('cool_seconds'), 'fan_seconds' => (int)$sum('fan_seconds'),
                          'avg_temp' => $sum('temp_n') ? round($sum('temp_sum') / $sum('temp_n'), 1) : null, 'since' => $since ? "$since 00:00:00" : null],
            'months' => array_values(array_map(fn($m) => ['month' => $m['month'], 'days' => $m['days'], 'heat_seconds' => (int)$m['heat_seconds'], 'cool_seconds' => (int)$m['cool_seconds'],
                'fan_seconds' => (int)$m['fan_seconds'], 'avg_temp' => $m['temp_n'] ? round($m['temp_sum'] / $m['temp_n'], 1) : null], $months))];
}

// The house's voltage by the day (shared/line_power.php linePowerHistory's points)
function linePowerYear($pdo, $period) {
    $days = [];
    foreach (dailyRows($pdo, 'device_power_daily', $period, ' AND volts_n > 0', [], fn($from, $until) => powerDays($pdo, $from, $until)) as $row) {
        if (!$row['volts_n']) continue;
        $d = &$days[$row['day']];
        $d = $d ?? ['sum' => 0, 'n' => 0, 'min' => INF, 'max' => 0];
        $d = ['sum' => $d['sum'] + $row['volts_sum'], 'n' => $d['n'] + $row['volts_n'], 'min' => min($d['min'], (float)$row['volts_min']), 'max' => max($d['max'], (float)$row['volts_max'])];
        unset($d);
    }
    ksort($days);
    return array_map(fn($day, $d) => ['at' => "$day 00:00:00", 'volts' => round($d['sum'] / $d['n'], 1), 'volts_min' => round($d['min'], 1), 'volts_max' => round($d['max'], 1),
        'hz' => null, 'hz_min' => null, 'hz_max' => null], array_keys($days), $days);
}
