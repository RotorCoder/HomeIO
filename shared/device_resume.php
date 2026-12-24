<?php
// shared/device_resume.php - Changes made to a device while it's offline are kept and applied when it's back
// (2026-12-23): on, off, a brightness, an air conditioner's settings. The latest one wins, whoever makes it.
//   kept for      a person's own changes (a card, a timer: queueDeviceCommand's $remember). An automation's command isn't
//                 kept by itself (a light due on at 5 PM shouldn't come on at noon the next day), but replaces one that is.
//   heater plugs  thermostat-mode plugs keep everything, and one that was on when it lost power is turned on again: the
//                 Shop's outlets are switched off at the wall. In Auto a plug just carries on in Auto.
// One row per device in device_resume, gone once done. runDeviceResume (scripts/schedule_runner.php, every few seconds)
// sends the change when the device is back, until the device says it's so. A heater at its limit stays off.
// The thermostat's commands wait in the queue instead (scripts/sensi_monitor.php sendSensiCommands).
require_once __DIR__ . '/schema_cache.php';

const DEVICE_RESUME_RETRY_SECONDS = 8;
const DEVICE_RESUME_TRIES = 6;
const DEVICE_POWER_CUT_MINUTES = 5;  // off this long: a plug's run limit starts afresh (less may just be a radio dropout)

function ensureDeviceResumeTable($pdo) {
    static $done = false;
    if ($done) return;
    if (!schemaReady(__FUNCTION__, __FILE__)) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS device_resume (
            device VARCHAR(100) NOT NULL PRIMARY KEY,
            offline_since DATETIME NOT NULL,
            name VARCHAR(16) NULL,
            value VARCHAR(255) NULL,
            by_user TINYINT(1) NOT NULL DEFAULT 0,
            sent DATETIME NULL,
            tries TINYINT NOT NULL DEFAULT 0
        )");
        schemaMarkReady(__FUNCTION__, __FILE__);
    }
    $done = true;
}

// Called for every command queued (shared/device_commands.php)
function deviceResumeNote($pdo, $device, $name, $value, $remember) {
    if (!empty($GLOBALS['deviceResumeSending'])) return;  // runDeviceResume's own
    ensureDeviceResumeTable($pdo);
    $stmt = $pdo->prepare("SELECT d.online, c.enabled AS thermostat, r.device AS kept, r.name, r.value
                           FROM devices d LEFT JOIN plug_climate c ON c.device = d.device LEFT JOIN device_resume r ON r.device = d.device
                           WHERE d.device = ?");
    $stmt->execute([$device]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return;
    if ($row['online']) {  // it can take this one itself: nothing older to put back
        if ($row['kept']) $pdo->prepare("DELETE FROM device_resume WHERE device = ?")->execute([$device]);
        return;
    }
    if (!$remember && !$row['thermostat'] && !$row['name']) return;
    // An air conditioner's settings add up (cooler, then the fan); On adds to them, Off replaces them
    if ($row['name'] === 'ac' && ($name === 'ac' || $value === 'on')) {
        $value = array_merge(json_decode((string)$row['value'], true) ?: [], $name === 'ac' ? $value : ['power' => 'on']);
        $name = 'ac';
    } elseif ($name === 'ac' && $row['name'] === 'turn') {
        $value += ['power' => json_decode((string)$row['value'], true)];
    }
    $pdo->prepare("INSERT INTO device_resume (device, offline_since, name, value, by_user) VALUES (?, NOW(), ?, ?, ?)
                   ON DUPLICATE KEY UPDATE name = VALUES(name), value = VALUES(value), by_user = VALUES(by_user), sent = NULL, tries = 0")
        ->execute([$device, $name, json_encode($value), $remember ? 1 : 0]);
}

// What's waiting for devices that are offline: device => {name, value, by_user}
function deviceResumeWaiting($pdo) {
    ensureDeviceResumeTable($pdo);
    $out = [];
    foreach ($pdo->query("SELECT r.device, r.name, r.value, r.by_user FROM device_resume r JOIN devices d ON d.device = r.device
                          WHERE r.name IS NOT NULL AND d.online = 0")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[$row['device']] = ['name' => $row['name'], 'value' => json_decode($row['value'], true), 'by_user' => (bool)$row['by_user']];
    }
    return $out;
}

// Whether the device now is as it was told: its last command went through and what it reports agrees
function deviceResumeDone($pdo, $row, $value) {
    $stmt = $pdo->prepare("SELECT status FROM command_queue WHERE device = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$row['device']]);
    if ($stmt->fetchColumn() !== 'completed') return false;
    if ($row['name'] === 'turn') return $row['powerState'] === $value;
    if ($row['name'] === 'brightness') return $row['powerState'] === 'on' && abs((int)$row['brightness'] - (int)$value) <= 3;
    return true;
}

function runDeviceResume($pdo, $log) {
    ensureDeviceResumeTable($pdo);
    ensurePowerLock($pdo);
    ensureClimateTable($pdo);
    // A thermostat-mode plug that has just dropped out: On again if it was on (in Auto, Auto sees to it)
    $pdo->exec("INSERT IGNORE INTO device_resume (device, offline_since, name, value)
                SELECT c.device, NOW(), IF(c.auto = 0 AND d.powerState = 'on', 'turn', NULL), IF(c.auto = 0 AND d.powerState = 'on', '\"on\"', NULL)
                FROM plug_climate c JOIN devices d ON d.device = c.device WHERE c.enabled = 1 AND d.online = 0");
    $pdo->exec("UPDATE device_resume r JOIN devices d ON d.device = r.device SET r.tries = 0, r.sent = NULL WHERE d.online = 0 AND r.tries > 0");
    $rows = $pdo->query("SELECT r.*, d.powerState, d.brightness, d.power_lock, COALESCE(NULLIF(d.preferredName, ''), d.device_name) AS label,
                                COALESCE(c.enabled = 1 AND c.auto = 1, 0) AS auto,
                                TIMESTAMPDIFF(MINUTE, r.offline_since, NOW()) AS off_minutes, TIMESTAMPDIFF(SECOND, r.sent, NOW()) AS sent_ago
                         FROM device_resume r JOIN devices d ON d.device = r.device LEFT JOIN plug_climate c ON c.device = r.device
                         WHERE d.online = 1")->fetchAll(PDO::FETCH_ASSOC);
    $done = $pdo->prepare("DELETE FROM device_resume WHERE device = ?");
    foreach ($rows as $row) {
        $value = json_decode((string)$row['value'], true);
        $tries = (int)$row['tries'];
        if ($row['auto'] && (int)$row['off_minutes'] >= DEVICE_POWER_CUT_MINUTES) {
            $pdo->prepare("UPDATE plug_climate SET last_switch = NULL, on_since = NULL, rest_until = NULL WHERE device = ?")->execute([$row['device']]);
        }
        if ($row['auto'] || $row['name'] === null || $row['power_lock'] === 'lock_off' || ($tries && deviceResumeDone($pdo, $row, $value))) {
            $done->execute([$row['device']]);
            continue;
        }
        if ($tries && (int)$row['sent_ago'] < DEVICE_RESUME_RETRY_SECONDS) continue;
        if ($tries >= DEVICE_RESUME_TRIES) {
            $log->logErrorMsg("{$row['label']} is back but didn't take its waiting change after $tries tries");
            $done->execute([$row['device']]);
            continue;
        }
        $GLOBALS['deviceResumeSending'] = true;
        try {
            // Sent whatever it last reported: that may be from before it went offline
            queueDeviceCommand($pdo, 'device', $row['device'], $row['name'], $value);
            $pdo->prepare("UPDATE device_resume SET tries = tries + 1, sent = NOW() WHERE device = ?")->execute([$row['device']]);
            if (!$tries) {
                logActivity($pdo, 'auto', 'Back online', 'device', $row['device'], $row['label'], ['name' => $row['name'], 'value' => $value]);
                $log->logInfoMsg("{$row['label']} is back: {$row['name']} " . json_encode($value));
            }
        } catch (Exception $e) {  // a heater at its limit
            $log->logInfoMsg("{$row['label']} is back but its waiting change was refused: " . $e->getMessage());
            $done->execute([$row['device']]);
        } finally {
            $GLOBALS['deviceResumeSending'] = false;
        }
    }
}
