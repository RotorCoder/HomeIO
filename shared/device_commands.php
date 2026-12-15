<?php
// Queue an on/off or brightness command for a device or group: used by the /queue-command API route
// (the dashboard buttons) and by the schedule runner. The caller logs the activity.

// Devices that must stay on (the "On/off" choice in device settings), in devices.power_lock:
//   'locked'  - no on/off buttons on its card, and nothing in HomeIO can switch it off
//   'keep_on' - the same, and if it's switched off some other way (its app, its button, a power blip) the
//               schedule runner switches it back on (runKeepOnDevices)
// The database itself refuses the "off": a trigger marks any turn-off command for such a device as skipped as it's
// queued, whatever queued it (dashboard, groups, schedules, remotes), and the state synchronizer then shows it on.
require_once __DIR__ . '/schema_cache.php';  // ensure*() run once (not every request)
const POWER_LOCKS = ['locked', 'keep_on'];
const KEEP_ON_RETRY_SECONDS = 120;

// Whether the devices table already has these columns. Asked before any ALTER: even an ALTER that adds nothing
// ("ADD COLUMN IF NOT EXISTS" for columns that exist) counts as a table change, which broke the nightly backup's
// consistent snapshot (mariadb-dump: "Table definition has changed") when a request ran one during it.
function devicesHasColumns($pdo, array $columns) {
    $marks = implode(',', array_fill(0, count($columns), '?'));
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
                           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devices' AND COLUMN_NAME IN ($marks)");
    $stmt->execute($columns);
    return (int)$stmt->fetchColumn() === count($columns);
}

function ensurePowerLock($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    if (!devicesHasColumns($pdo, ['power_lock', 'power_lock_retry'])) {
        $pdo->exec("ALTER TABLE devices
            ADD COLUMN IF NOT EXISTS power_lock VARCHAR(8) NULL,
            ADD COLUMN IF NOT EXISTS power_lock_retry DATETIME NULL");
    }
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS homeio_power_lock BEFORE INSERT ON command_queue FOR EACH ROW
        BEGIN
            IF JSON_VALUE(NEW.command, '$.name') = 'turn' AND JSON_VALUE(NEW.command, '$.value') = 'off'
               AND EXISTS (SELECT 1 FROM devices WHERE device = NEW.device AND power_lock IS NOT NULL) THEN
                SET NEW.status = 'skipped', NEW.error_message = 'Kept on (device settings)';
            END IF;
        END");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// Device state history (the Activity tab's state graph): a trigger notes every change to a device's on/off, brightness
// or online state as it happens, whatever made it (HomeIO, the brand's app, a switch), in device_state_log. Each
// device's state when the log started is noted too, so the graph knows where it began. Kept STATE_LOG_KEEP_DAYS days.
const STATE_LOG_KEEP_DAYS = 90;

function ensureStateLog($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS device_state_log (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        device VARCHAR(64) NOT NULL,
        changed_at DATETIME NOT NULL,
        power_state VARCHAR(8) NULL,
        brightness INT NULL,
        online TINYINT(1) NULL,
        KEY idx_device_time (device, changed_at)
    )");
    if (!$pdo->query("SELECT 1 FROM device_state_log LIMIT 1")->fetchColumn()) {
        $pdo->exec("INSERT INTO device_state_log (device, changed_at, power_state, brightness, online)
                    SELECT device, NOW(), powerState, brightness, online FROM devices");
    }
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS homeio_state_log AFTER UPDATE ON devices FOR EACH ROW
        BEGIN
            IF NOT (OLD.powerState <=> NEW.powerState) OR NOT (OLD.brightness <=> NEW.brightness)
               OR NOT (OLD.online <=> NEW.online) THEN
                INSERT INTO device_state_log (device, changed_at, power_state, brightness, online)
                VALUES (NEW.device, NOW(), NEW.powerState, NEW.brightness, NEW.online);
            END IF;
        END");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// Switch back on any keep-on device found off; returns how many. Offline devices are left until they're back.
function runKeepOnDevices($pdo, $log) {
    ensurePowerLock($pdo);
    ensureStateLog($pdo);  // the runner makes sure state changes are being noted (and prunes now and then)
    if (mt_rand(1, 1440) === 1) {
        $pdo->exec("DELETE FROM device_state_log WHERE changed_at < NOW() - INTERVAL " . STATE_LOG_KEEP_DAYS . " DAY");
    }
    $stmt = $pdo->prepare("SELECT device FROM devices
        WHERE power_lock = 'keep_on' AND online = 1 AND powerState = 'off'
          AND (power_lock_retry IS NULL OR power_lock_retry < NOW() - INTERVAL " . KEEP_ON_RETRY_SECONDS . " SECOND)");
    $stmt->execute();
    $count = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $deviceId) {
        $pdo->prepare("UPDATE devices SET power_lock_retry = NOW() WHERE device = ?")->execute([$deviceId]);
        try {
            $name = queueDeviceCommand($pdo, 'device', $deviceId, 'turn', 'on');
            logActivity($pdo, 'auto', 'Keep on', 'device', $deviceId, $name, ['name' => 'turn', 'value' => 'on']);
            $log->logInfoMsg("Keep on: switched " . ($name ?? $deviceId) . " back on");
            $count++;
        } catch (Exception $e) {
            $log->logErrorMsg("Keep on failed for $deviceId: " . $e->getMessage());
        }
    }
    return $count;
}

// $type is 'device' or 'group'; $name is 'turn' (value 'on'/'off') or 'brightness' (value in %).
// Returns the target's display name.
function queueDeviceCommand($pdo, $type, $id, $name, $value) {
    switch ($type) {
        case 'group':
            $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
            $stmt->execute([$id]);
            $devices = json_decode($stmt->fetchColumn() ?: '[]', true) ?: [];
            break;
        case 'device':
            $devices = [$id];
            break;
        default:
            throw new Exception('Invalid device type');
    }

    ensurePowerLock($pdo);
    $locked = $pdo->prepare("SELECT power_lock IS NOT NULL FROM devices WHERE device = ?");
    foreach ($devices as $deviceId) {
        if ($name === 'turn' && $value === 'off') {
            $locked->execute([$deviceId]);
            if ($locked->fetchColumn()) continue;  // stays on (a group's other members still turn off)
        }
        switch ($name) {
            case 'brightness':
                $pdo->prepare("UPDATE devices SET preferredBrightness = ?, preferredPowerState = 'on' WHERE device = ?")
                    ->execute([(int)$value, $deviceId]);
                break;
            case 'turn':
                $pdo->prepare("UPDATE devices SET preferredPowerState = ? WHERE device = ?")
                    ->execute([$value, $deviceId]);
                break;
            case 'ac':  // an air conditioner's mode, temperature (°F) or fan (shared/lg.php); a mode also switches it on
                if (!is_array($value) || array_diff(array_keys($value), ['power', 'mode', 'target', 'fan'])) throw new Exception('Invalid AC settings');
                if (isset($value['mode']) || ($value['power'] ?? null) === 'on') {
                    $value['power'] = 'on';
                    $pdo->prepare("UPDATE devices SET preferredPowerState = 'on' WHERE device = ?")->execute([$deviceId]);
                }
                break;
            default:
                throw new Exception('Invalid command type');
        }

        $pdo->prepare("
            INSERT INTO command_queue (device, model, command, brand)
            SELECT device, model, :command, brand FROM devices WHERE device = :device
        ")->execute([
            'command' => json_encode(['name' => $name, 'value' => $value]),
            'device' => $deviceId
        ]);
    }

    wakeCommandProcessor();  // brand comes from the devices table, so wake every processor

    $nameStmt = $type === 'group'
        ? $pdo->prepare("SELECT name FROM device_groups WHERE id = ?")
        : $pdo->prepare("SELECT COALESCE(NULLIF(preferredName, ''), device_name) FROM devices WHERE device = ?");
    $nameStmt->execute([$id]);
    return $nameStmt->fetchColumn() ?: null;
}
