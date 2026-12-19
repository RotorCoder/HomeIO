<?php
// shared/fuel.php - Fuel use for a device that burns fuel, like the garage's kerosene heater (2026-12-19). Device
// settings > General > Track fuel use turns it on; Device settings > Fuel (js/fuel.js) logs each refill (when, how
// much, what it cost, whether it was filled to full) and shows what running it costs.
//
// How it's worked out: the device's plug says when it's burning (drawing at least burn_watts; the heater has one heat
// setting, so it's simply on or off), and device_power_log (a reading about every minute) gives the hours it burned.
// Each refill stores the burning hours since the refill before it (run_hours), so the history outlives the power log
// (POWER_KEEP_DAYS). Filling to full makes the fuel put in at a full fill exactly what burned since the full fill
// before it, so usage = fuel added / hours burned, over every stretch that ends in a full fill (partial top-ups
// in between count towards the next full fill). Cost per hour = usage x the average price paid.

require_once __DIR__ . '/schema_cache.php';

const FUEL_DEFAULT_WATTS = 20;    // burning above this (the heater draws ~180 W running, ~0 off)
const FUEL_READING_GAP = 120;     // a reading counts for at most this many seconds (the log writes about every minute)

function ensureFuelTables($pdo) {
    static $done = false;
    if ($done || schemaReady(__FUNCTION__, __FILE__)) { $done = true; return; }
    $pdo->exec("CREATE TABLE IF NOT EXISTS fuel_devices (
        device VARCHAR(64) NOT NULL PRIMARY KEY,
        fuel VARCHAR(30) NOT NULL DEFAULT 'Kerosene',
        unit VARCHAR(10) NOT NULL DEFAULT 'gal',
        burn_watts FLOAT NOT NULL DEFAULT " . FUEL_DEFAULT_WATTS . ",
        tank FLOAT NULL,
        updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fuel_fills (
        id INT AUTO_INCREMENT PRIMARY KEY,
        device VARCHAR(64) NOT NULL,
        filled_at DATETIME NOT NULL,
        amount DECIMAL(8,3) NOT NULL,
        cost DECIMAL(9,2) NULL,
        full TINYINT(1) NOT NULL DEFAULT 1,
        run_hours DECIMAL(10,3) NULL,
        note VARCHAR(100) NULL,
        added_by VARCHAR(50) NULL,
        created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_device_time (device, filled_at)
    )");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// Fuel tracking for this device: [fuel, unit, burn_watts, tank], or null when it's off
function fuelSettings($pdo, $device) {
    ensureFuelTables($pdo);
    $stmt = $pdo->prepare("SELECT fuel, unit, burn_watts, tank FROM fuel_devices WHERE device = ?");
    $stmt->execute([$device]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    return ['fuel' => $row['fuel'], 'unit' => $row['unit'], 'burn_watts' => (float)$row['burn_watts'],
            'tank' => $row['tank'] !== null ? (float)$row['tank'] : null];
}

function saveFuelSettings($pdo, $device, $enabled, array $values) {
    ensureFuelTables($pdo);
    if (!$enabled) {
        $pdo->prepare("DELETE FROM fuel_devices WHERE device = ?")->execute([$device]);  // its refills stay, for turning it back on
        return null;
    }
    $fuel = trim(mb_substr((string)($values['fuel'] ?? 'Kerosene'), 0, 30)) ?: 'Kerosene';
    $unit = in_array($values['unit'] ?? 'gal', ['gal', 'L'], true) ? $values['unit'] : 'gal';
    $watts = max(1, min(5000, (float)($values['burn_watts'] ?? FUEL_DEFAULT_WATTS)));
    $tank = isset($values['tank']) && $values['tank'] !== '' && (float)$values['tank'] > 0 ? (float)$values['tank'] : null;
    $pdo->prepare("INSERT INTO fuel_devices (device, fuel, unit, burn_watts, tank) VALUES (?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE fuel = VALUES(fuel), unit = VALUES(unit), burn_watts = VALUES(burn_watts), tank = VALUES(tank)")
        ->execute([$device, $fuel, $unit, $watts, $tank]);
    recomputeFuelHours($pdo, $device);  // a new threshold changes the hours
    return fuelSettings($pdo, $device);
}

// Hours the device was burning (drawing at least $watts) from $from to $to (DATETIMEs), from its power log. Each reading
// counts until the next one (at most FUEL_READING_GAP seconds, so a gap in the log isn't taken as burning).
function fuelBurnHours($pdo, $device, $from, $to, $watts) {
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(CASE WHEN power >= ? THEN LEAST(GREATEST(TIMESTAMPDIFF(SECOND, recorded_at, COALESCE(next_at, ?)), 0), ?) END), 0) / 3600
        FROM (SELECT recorded_at, power, LEAD(recorded_at) OVER (ORDER BY recorded_at) AS next_at
              FROM device_power_log WHERE device = ? AND recorded_at >= ? AND recorded_at < ?) readings");
    $stmt->execute([$watts, $to, FUEL_READING_GAP, $device, $from, $to]);
    return (float)$stmt->fetchColumn();
}

// Each refill's burning hours since the one before it, worked out again (a refill added, moved or removed, or a new
// threshold). Stretches older than the power log keep the hours they had.
function recomputeFuelHours($pdo, $device) {
    $settings = fuelSettings($pdo, $device);
    $watts = $settings['burn_watts'] ?? FUEL_DEFAULT_WATTS;
    $stmt = $pdo->prepare("SELECT id, filled_at FROM fuel_fills WHERE device = ? ORDER BY filled_at, id");
    $stmt->execute([$device]);
    $fills = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $logStart = strtotime('-' . (defined('POWER_KEEP_DAYS') ? POWER_KEEP_DAYS : 90) . ' days');
    $set = $pdo->prepare("UPDATE fuel_fills SET run_hours = ? WHERE id = ?");
    foreach ($fills as $i => $fill) {
        if ($i === 0) { $set->execute([null, $fill['id']]); continue; }  // nothing before the first refill to measure
        $from = $fills[$i - 1]['filled_at'];
        if (strtotime($from) < $logStart) continue;
        $set->execute([round(fuelBurnHours($pdo, $device, $from, $fill['filled_at'], $watts), 3), $fill['id']]);
    }
}

function addFuelFill($pdo, $device, array $data, $who) {
    ensureFuelTables($pdo);
    if (!fuelSettings($pdo, $device)) throw new Exception('Fuel tracking is off for this device');
    $amount = (float)($data['amount'] ?? 0);
    if ($amount <= 0 || $amount > 1000) throw new Exception('Enter how much fuel went in');
    $cost = isset($data['cost']) && $data['cost'] !== '' && $data['cost'] !== null ? round((float)$data['cost'], 2) : null;
    if ($cost !== null && ($cost < 0 || $cost > 100000)) throw new Exception('That cost doesn\'t look right');
    $at = !empty($data['filled_at']) ? strtotime((string)$data['filled_at']) : time();
    if (!$at || $at > time() + 300) throw new Exception('Pick when it was filled (not in the future)');
    $pdo->prepare("INSERT INTO fuel_fills (device, filled_at, amount, cost, full, note, added_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
        ->execute([$device, date('Y-m-d H:i:s', $at), $amount, $cost, empty($data['full']) ? 0 : 1,
                   trim(mb_substr((string)($data['note'] ?? ''), 0, 100)) ?: null, substr((string)$who, 0, 50)]);
    recomputeFuelHours($pdo, $device);
}

function deleteFuelFill($pdo, $id) {
    ensureFuelTables($pdo);
    $stmt = $pdo->prepare("SELECT device FROM fuel_fills WHERE id = ?");
    $stmt->execute([(int)$id]);
    $device = $stmt->fetchColumn();
    if ($device === false) throw new Exception('No such refill');
    $pdo->prepare("DELETE FROM fuel_fills WHERE id = ?")->execute([(int)$id]);
    recomputeFuelHours($pdo, $device);
    return $device;
}

// Everything the Fuel tab shows: settings, the refills (newest first) and the numbers worked out from them
function fuelSummary($pdo, $device) {
    $settings = fuelSettings($pdo, $device);
    if (!$settings) return ['enabled' => false];
    $stmt = $pdo->prepare("SELECT id, filled_at, amount, cost, full, run_hours, note, added_by FROM fuel_fills WHERE device = ? ORDER BY filled_at, id");
    $stmt->execute([$device]);
    $fills = array_map(fn($r) => ['id' => (int)$r['id'], 'filled_at' => $r['filled_at'], 'amount' => (float)$r['amount'],
        'cost' => $r['cost'] !== null ? (float)$r['cost'] : null, 'full' => (bool)$r['full'],
        'run_hours' => $r['run_hours'] !== null ? (float)$r['run_hours'] : null, 'note' => $r['note'], 'added_by' => $r['added_by']],
        $stmt->fetchAll(PDO::FETCH_ASSOC));

    // Usage: over the stretches that end in a full fill (the first refill only sets the starting point)
    $used = 0; $hours = 0; $pendingUsed = 0; $pendingHours = 0;
    foreach ($fills as $i => $fill) {
        if ($i === 0 || $fill['run_hours'] === null) continue;
        $pendingUsed += $fill['amount'];
        $pendingHours += $fill['run_hours'];
        if ($fill['full']) { $used += $pendingUsed; $hours += $pendingHours; $pendingUsed = $pendingHours = 0; }
    }
    $perHour = $hours > 0.1 ? $used / $hours : null;  // under ~6 minutes measured is too little to go on

    // Price: the average paid per unit (refills with a cost), and the latest
    $priced = array_filter($fills, fn($f) => $f['cost'] !== null && $f['amount'] > 0);
    $spent = array_sum(array_column($priced, 'cost'));
    $pricedAmount = array_sum(array_column($priced, 'amount'));
    $avgPrice = $pricedAmount > 0 ? $spent / $pricedAmount : null;
    $lastPriced = $priced ? end($priced) : null;
    $lastPrice = $lastPriced ? $lastPriced['cost'] / $lastPriced['amount'] : null;

    // Since the last refill: hours burned so far, and what that's used and cost at the usual rate
    $last = $fills ? end($fills) : null;
    $sinceHours = $last ? fuelBurnHours($pdo, $device, $last['filled_at'], date('Y-m-d H:i:s'), $settings['burn_watts']) : null;
    $sinceUsed = $sinceHours !== null && $perHour !== null ? $sinceHours * $perHour : null;
    $remaining = null; $hoursLeft = null;
    if ($settings['tank'] && $last && $last['full'] && $sinceUsed !== null) {
        $remaining = max(0, $settings['tank'] - $sinceUsed);
        $hoursLeft = $perHour > 0 ? $remaining / $perHour : null;
    }

    // Burning right now: its latest reading
    $stmt = $pdo->prepare("SELECT power FROM devices WHERE device = ?");
    $stmt->execute([$device]);
    $power = $stmt->fetchColumn();

    $round = fn($v, $d = 3) => $v === null ? null : round($v, $d);
    return [
        'enabled' => true,
        'settings' => $settings,
        'fills' => array_reverse($fills),
        'stats' => [
            'per_hour' => $round($perHour),
            'cost_per_hour' => $perHour !== null && $avgPrice !== null ? round($perHour * $avgPrice, 3) : null,
            'avg_price' => $round($avgPrice),
            'last_price' => $round($lastPrice),
            'measured_hours' => round($hours, 2),
            'measured_used' => round($used, 3),
            'total_bought' => round(array_sum(array_column($fills, 'amount')), 3),
            'total_spent' => round($spent, 2),
            'total_hours' => round(array_sum(array_map(fn($f) => (float)$f['run_hours'], $fills)) + (float)$sinceHours, 2),
            'since_hours' => $round($sinceHours, 2),
            'since_used' => $round($sinceUsed),
            'since_cost' => $sinceUsed !== null && ($lastPrice ?? $avgPrice) !== null ? round($sinceUsed * ($lastPrice ?? $avgPrice), 2) : null,
            'remaining' => $round($remaining, 2),
            'hours_left' => $round($hoursLeft, 1),
            'burning' => $power !== false && $power !== null && (float)$power >= $settings['burn_watts'],
        ],
    ];
}
