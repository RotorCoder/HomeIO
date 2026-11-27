<?php
// Queue an on/off or brightness command for a device or group: used by the /queue-command API route
// (the dashboard buttons) and by the schedule runner. The caller logs the activity.

// Devices that must stay on (the "On/off" choice in device settings), in devices.power_lock:
//   'locked'  - no on/off buttons on its card, and nothing in HomeIO can switch it off
//   'keep_on' - the same, and if it's switched off some other way (its app, its button, a power blip) the
//               schedule runner switches it back on (runKeepOnDevices)
// The database itself refuses the "off": a trigger marks any turn-off command for such a device as skipped as it's
// queued, whatever queued it (dashboard, groups, schedules, remotes), and the state synchronizer then shows it on.
const POWER_LOCKS = ['locked', 'keep_on'];
const KEEP_ON_RETRY_SECONDS = 120;

function ensurePowerLock($pdo) {
    static $done = false;
    if ($done) return;
    $pdo->exec("ALTER TABLE devices
        ADD COLUMN IF NOT EXISTS power_lock VARCHAR(8) NULL,
        ADD COLUMN IF NOT EXISTS power_lock_retry DATETIME NULL");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS homeio_power_lock BEFORE INSERT ON command_queue FOR EACH ROW
        BEGIN
            IF JSON_VALUE(NEW.command, '$.name') = 'turn' AND JSON_VALUE(NEW.command, '$.value') = 'off'
               AND EXISTS (SELECT 1 FROM devices WHERE device = NEW.device AND power_lock IS NOT NULL) THEN
                SET NEW.status = 'skipped', NEW.error_message = 'Kept on (device settings)';
            END IF;
        END");
    $done = true;
}

// Switch back on any keep-on device found off; returns how many. Offline devices are left until they're back.
function runKeepOnDevices($pdo, $log) {
    ensurePowerLock($pdo);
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
