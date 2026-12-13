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
        'runtime_minutes' => isset($vars['battery.runtime']) ? (int)round($vars['battery.runtime'] / 60) : null,
        'load' => isset($vars['ups.load']) ? (int)$vars['ups.load'] : null,
        'input_voltage' => isset($vars['input.voltage']) ? (float)$vars['input.voltage'] : null,
        'status' => $vars['ups.status'] ?? ''
    ];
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
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// The last few outages for the Services page, newest first
function recentPowerOutages($pdo, $limit = 5) {
    ensurePowerOutageTable($pdo);
    return $pdo->query("SELECT started_at, ended_at, seconds, lowest_charge FROM power_outages ORDER BY id DESC LIMIT " . (int)$limit)
        ->fetchAll(PDO::FETCH_ASSOC);
}

// "18 s", "4 min 10 s", "2 h 5 min"
function powerDurationText($seconds) {
    $seconds = max(0, (int)$seconds);
    if ($seconds < 60) return "$seconds s";
    if ($seconds < 3600) return intdiv($seconds, 60) . ' min' . ($seconds % 60 ? ' ' . ($seconds % 60) . ' s' : '');
    return intdiv($seconds, 3600) . ' h' . (intdiv($seconds % 3600, 60) ? ' ' . intdiv($seconds % 3600, 60) . ' min' : '');
}
