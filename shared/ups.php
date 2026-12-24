<?php
// ups.php - The UPS the server runs on (a CyberPower CP685AVR over USB), read through NUT (Network UPS Tools: its
// driver and upsd run on this server, upsd listening on 127.0.0.1:3493 only). NUT's upsmon shuts the server down
// cleanly on a low battery; HomeIO watches it for power cuts (scripts/ups_monitor.php) and shows it on the Services
// page (system-stats).
//
// With the whole-house generator, a power cut shows here as a short spell on battery (until the generator's transfer
// switch brings power back, usually within a minute), so the UPS can't tell utility power from the generator's:
// "power back" means power is back, from either.
require_once __DIR__ . '/schema_cache.php';

const UPS_NAME = 'cyberpower';  // its name in /etc/nut/ups.conf

// The UPS's variables (battery.charge, ups.status, ...) as name => value, or null if NUT can't be reached
function upsQuery($name = UPS_NAME) {
    $socket = @stream_socket_client('tcp://127.0.0.1:3493', $errno, $errstr, 1);
    if (!$socket) return null;
    stream_set_timeout($socket, 2);
    fwrite($socket, "LIST VAR $name\n");
    $vars = [];
    $ok = false;
    while (($line = fgets($socket)) !== false) {
        $line = rtrim($line, "\r\n");
        if (preg_match('/^VAR \S+ (\S+) "(.*)"$/', $line, $m)) {
            $vars[$m[1]] = stripcslashes($m[2]);
        } elseif (str_starts_with($line, 'END LIST VAR')) {
            $ok = true;
            break;
        } elseif (str_starts_with($line, 'ERR')) {
            break;  // e.g. DATA-STALE: the driver lost the UPS
        }
    }
    fwrite($socket, "LOGOUT\n");
    fclose($socket);
    return $ok && $vars ? $vars : null;
}

// What HomeIO shows: on utility power or battery, charge, minutes left, load, voltage. null if it can't be read.
function upsSummary($vars) {
    if (!$vars) return null;
    $flags = preg_split('/\s+/', trim($vars['ups.status'] ?? ''));
    return [
        'model' => trim(($vars['device.mfr'] ?? '') === 'CPS' ? 'CyberPower ' . ($vars['device.model'] ?? '') : ($vars['device.model'] ?? 'UPS')),
        'on_battery' => in_array('OB', $flags, true),
        'low_battery' => in_array('LB', $flags, true),
        'replace_battery' => in_array('RB', $flags, true),
        'charging' => in_array('CHRG', $flags, true),
        'charge' => isset($vars['battery.charge']) ? (int)$vars['battery.charge'] : null,
        'runtime_minutes' => isset($vars['battery.runtime']) ? (int)round($vars['battery.runtime'] / 60) : null,  // the UPS's own guess
        'runtime_seconds' => isset($vars['battery.runtime']) ? (int)$vars['battery.runtime'] : null,
        'charge_low' => isset($vars['battery.charge.low']) ? (int)$vars['battery.charge.low'] : 10,  // NUT shuts the server down here
        'load' => isset($vars['ups.load']) ? (int)$vars['ups.load'] : null,
        'input_voltage' => isset($vars['input.voltage']) ? (float)$vars['input.voltage'] : null,
        'status' => $vars['ups.status'] ?? ''
    ];
}

// The battery as measured, not as the UPS guesses: the UPS works out minutes left from a new battery's capacity, so a
// worn one reads "64 min" and lasts under two (a test on 2026-12-19: 100% to 31% in 69 s at 12% load). Each spell on
// battery long enough to tell (UPS_MEASURE_* below; scripts/ups_monitor.php) records how fast the charge fell, at
// what load, and what the UPS had promised for a full battery; HomeIO then shows minutes from that instead, scaled by
// the load now, and the battery's health. Kept in settings.ups_battery_test.
// Health is measured against this battery when it was new (settings.ups_battery_new: a deep test that beats the one there
// becomes it, so a new battery is noticed by itself), as even a new one doesn't last as long as the UPS promises (38 min
// of a promised 63 on 2026-12-24). Without one, against the promise.
const UPS_USUAL_LOAD_POINTS = 5;
const UPS_NEW_MIN_DROP = 50;  // a test this deep can say what a new battery does
const UPS_MEASURE_MIN_SECONDS = 30;  // on battery at least this long,
const UPS_MEASURE_MIN_DROP = 10;     // and the charge down at least this many points

function upsBatteryTest(PDO $pdo) {
    $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = 'ups_battery_test'");
    $stmt->execute();
    $test = json_decode((string)$stmt->fetchColumn(), true);
    return is_array($test) && ($test['pct_per_second'] ?? 0) > 0 ? $test : null;
}

// From an outage: $from / $to charge over $seconds at $load %, the UPS's promised full runtime at its start
function upsSaveBatteryTest(PDO $pdo, int $seconds, int $from, int $to, ?float $load, ?int $ratedFullSeconds, ?string $at = null) {
    if ($seconds < UPS_MEASURE_MIN_SECONDS || $from - $to < UPS_MEASURE_MIN_DROP) return null;
    $rate = ($from - $to) / $seconds;
    $test = ['at' => $at ?? date('Y-m-d H:i:s'), 'seconds' => $seconds, 'charge_from' => $from, 'charge_to' => $to,
             'load' => $load, 'pct_per_second' => round($rate, 4), 'full_seconds' => (int)round(100 / $rate),
             'rated_full_seconds' => $ratedFullSeconds,
             'health' => $ratedFullSeconds ? min(100, (int)round(100 * (100 / $rate) / $ratedFullSeconds)) : null];
    $save = $pdo->prepare("INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
    $new = upsBatteryNew($pdo);
    $percent = $new ? 100 * $test['full_seconds'] / upsNewFullSeconds($new, $load) : null;
    if ($from - $to >= UPS_NEW_MIN_DROP && ($percent === null ? ($test['health'] ?? 0) >= 50 : $percent > 100)) {
        $save->execute(['ups_battery_new', json_encode(['at' => $test['at'], 'full_seconds' => $test['full_seconds'], 'load' => $load])]);
        $percent = 100;
    }
    // The first part of a charge falls slower than the rest: a short spell doesn't replace a deep test, unless it did worse
    $saved = upsBatteryTest($pdo);
    if ($saved && $from - $to < UPS_NEW_MIN_DROP && $saved['charge_from'] - $saved['charge_to'] >= UPS_NEW_MIN_DROP
        && $test['full_seconds'] * max(1, (float)$load) >= $saved['full_seconds'] * max(1, (float)$saved['load'])) return null;
    if ($percent !== null) $test['health'] = (int)round(min(100, $percent));
    $save->execute(['ups_battery_test', json_encode($test)]);
    return $test;
}

function upsBatteryNew(PDO $pdo) {
    $new = json_decode((string)$pdo->query("SELECT value FROM settings WHERE name = 'ups_battery_new'")->fetchColumn(), true);
    return is_array($new) && ($new['full_seconds'] ?? 0) > 0 ? $new : null;
}

// How long the battery lasted when new, at this load (about in proportion to it)
function upsNewFullSeconds(array $new, $load) {
    return $new['full_seconds'] * max(1, (float)($new['load'] ?? $load ?? 1)) / max(1, (float)($load ?? $new['load'] ?? 1));
}

// The summary with the measured runtime added: seconds until NUT's shutdown level and to empty at the load now, the
// battery's health %, and when it was measured (no change when nothing has been measured yet)
function upsWithMeasured(PDO $pdo, $summary) {
    if (!$summary) return $summary;
    $test = upsBatteryTest($pdo);
    if (!$test) return $summary + ['measured' => null];
    // The charge falls about in proportion to the load. Near the load it was measured at, that one: the load moves a few points
    // from one reading to the next, and the time left would jump about with it
    $load = $summary['load'];
    if ($test['load'] && abs((float)($load ?? $test['load']) - $test['load']) <= UPS_USUAL_LOAD_POINTS) $load = (float)$test['load'];
    $rate = $test['pct_per_second'] * max(1, (float)($load ?? $test['load'] ?? 1)) / max(1, (float)($test['load'] ?? $load ?? 1));
    $charge = (float)($summary['charge'] ?? 0);
    $new = upsBatteryNew($pdo);
    return $summary + ['measured' => [
        'to_shutdown_seconds' => (int)round(max(0, $charge - $summary['charge_low']) / $rate),
        'to_empty_seconds' => (int)round($charge / $rate),
        'full_seconds' => (int)round(100 / $rate),
        'health' => $test['health'],
        'at' => $test['at'],
        'new_at' => $new['at'] ?? null,
        'new_full_seconds' => $new ? (int)round(upsNewFullSeconds($new, $load)) : $test['rated_full_seconds'],
        'test' => $test,
    ]];
}

// Each spell on battery: when it started and ended, how long, and the lowest charge it reached
function ensurePowerOutageTable($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS power_outages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        started_at DATETIME NOT NULL,
        ended_at DATETIME NULL,
        seconds INT NULL,
        lowest_charge INT NULL,
        alerted TINYINT(1) NOT NULL DEFAULT 0,
        KEY idx_started (started_at)
    )");
    // The generator's run after it, as told from the voltage (shared/line_power.php utilityWatch)
    $pdo->exec("ALTER TABLE power_outages ADD COLUMN IF NOT EXISTS generator_from DATETIME NULL, ADD COLUMN IF NOT EXISTS generator_to DATETIME NULL,
                ADD COLUMN IF NOT EXISTS generator_volts FLOAT NULL, ADD COLUMN IF NOT EXISTS usual_volts FLOAT NULL");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// The last few outages for the Electricity page, newest first
function recentPowerOutages($pdo, $limit = 10) {
    ensurePowerOutageTable($pdo);
    return $pdo->query("SELECT started_at, ended_at, seconds, lowest_charge, generator_from, generator_to, generator_volts, usual_volts FROM power_outages ORDER BY id DESC LIMIT " . (int)$limit)
        ->fetchAll(PDO::FETCH_ASSOC);
}

// "18 s", "4 min 10 s", "2 h 5 min"
function powerDurationText($seconds) {
    $seconds = max(0, (int)$seconds);
    if ($seconds < 60) return "$seconds s";
    if ($seconds < 3600) return intdiv($seconds, 60) . ' min' . ($seconds % 60 ? ' ' . ($seconds % 60) . ' s' : '');
    return intdiv($seconds, 3600) . ' h' . (intdiv($seconds % 3600, 60) ? ' ' . intdiv($seconds % 3600, 60) . ' min' : '');
}
