<?php
// Queue an on/off or brightness command for a device or group: used by the /queue-command API route
// (the dashboard buttons) and by the schedule runner. The caller logs the activity.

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

    foreach ($devices as $deviceId) {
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
