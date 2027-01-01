<?php

require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/command_wake.php';
require_once __DIR__ . '/../shared/remote_actions.php';
require_once __DIR__ . '/../shared/hue_sync.php';
require_once __DIR__ . '/../shared/mqtt.php';
require_once __DIR__ . '/../shared/scenes.php';

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);
$dbConfig = $config['db_config'];

function getDatabaseConnection($dbConfig) {
    $dsn = "mysql:host={$dbConfig['host']};dbname={$dbConfig['dbname']};charset=utf8mb4";
    
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4"
    ];

    try {
        $pdo = new PDO($dsn, $dbConfig['user'], $dbConfig['password'], $options);
        return $pdo;
    } catch (PDOException $e) {
        throw new Exception("Database connection failed: " . $e->getMessage());
    }
}

function addUnmappedButton($pdo, $remoteName, $buttonNumber) {
    global $log;
    $stmt = $pdo->prepare("
        INSERT INTO remote_button_mappings 
        (remote_name, button_number, command_name, mapped) 
        VALUES (?, ?, 'toggle', FALSE)
        ON DUPLICATE KEY UPDATE mapped = mapped
    ");
    
    try {
        $stmt->execute([$remoteName, $buttonNumber]);
        if ($stmt->rowCount() > 0) {
            $log->logInfoMsg("Added new unmapped button for remote {$remoteName} button {$buttonNumber}");
        }
    } catch (Exception $e) {
        $log->logErrorMsg("Failed to add unmapped button: " . $e->getMessage());
        throw $e;
    }
}

// A brightness action can name a preset ("low", "medium", "high") instead of a percentage: it is looked
// up in the device's own settings at each press, so changing a device's presets changes the button too
function resolvePresetBrightness($pdo, $deviceId, $command) {
    $level = $command['value'] ?? null;
    if (($command['name'] ?? null) !== 'brightness' || !in_array($level, ['low', 'medium', 'high'], true)) {
        return $command;
    }
    $stmt = $pdo->prepare("SELECT low, medium, high FROM devices WHERE device = ?");
    $stmt->execute([$deviceId]);
    $presets = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $defaults = ['low' => 25, 'medium' => 50, 'high' => 100];
    $command['value'] = (int)($presets[$level] ?? $defaults[$level]);
    return $command;
}

// The button's actions in order, each ['command' => [...], 'device', 'group' or 'scene' => id]; null if it has none
function getButtonMapping($pdo, $remoteName, $buttonNumber) {
    $stmt = $pdo->prepare("
        SELECT *
        FROM remote_button_mappings
        WHERE remote_name = ? AND button_number = ?
        ORDER BY position
    ");
    $stmt->execute([$remoteName, $buttonNumber]);
    $rows = $stmt->fetchAll();

    if (!$rows) {
        // If no mapping exists, add unmapped button entry
        addUnmappedButton($pdo, $remoteName, $buttonNumber);
        return null;
    }

    $actions = [];
    foreach ($rows as $mapping) {
        if (!$mapping['mapped'] || !$mapping['target_type'] || !$mapping['target_id']) {
            continue;
        }
        $command = ['name' => $mapping['command_name']];
        if ($mapping['command_value']) {
            $command['value'] = $mapping['command_value'];
        }
        if ($mapping['toggle_states']) {
            $command['states'] = json_decode($mapping['toggle_states'], true);
        }
        $actions[] = ['command' => $command, $mapping['target_type'] => $mapping['target_id']];
    }
    return $actions ?: null;
}

// An action's [target_type, target_id]
function buttonActionTarget($action) {
    foreach (['scene', 'group'] as $type) if (isset($action[$type])) return [$type, $action[$type]];
    return ['device', $action['device']];
}

// Start a scene, outside the press's transaction (which may hold devices the scene sets too: the API would wait for them).
// Returns what runButtonAction does, or null if it couldn't start.
function runButtonScene($pdo, $button, $sceneId) {
    global $log;
    $pdo->commit();
    try {
        $name = $button['remote_name'];
        try {
            $stmt = $pdo->prepare("SELECT display_name FROM remote_names WHERE remote_name = ?");
            $stmt->execute([$name]);
            $name = $stmt->fetchColumn() ?: $name;
        } catch (PDOException $e) {
            // no names yet
        }
        $result = requestScene($sceneId, $name, ['quiet' => true]);  // the press is its entry in Activity
        if ($result['problems']) $log->logInfoMsg("Scene {$result['name']}: not set: " . implode('. ', $result['problems']));
        return ['scene', $sceneId, ['name' => 'scene']];
    } catch (Exception $e) {
        $log->logErrorMsg("Scene $sceneId for {$button['remote_name']} {$button['button_number']} failed: " . $e->getMessage());
        return null;
    } finally {
        $pdo->beginTransaction();
    }
}

// Run one action: queue its command for the target (each device of a group) and return
// [target_type, target_id, command sent] for the press history, or null if the target is gone
function runButtonAction($pdo, $action) {
    if (isset($action['group'])) {
        $groupId = $action['group'];
        $devices = getGroupDevices($pdo, $groupId);
        if (empty($devices)) {
            return null;
        }
        $command = $action['command'];
        if ($command['name'] === 'toggle' && isset($command['states'])) {
            // Use first device in group to determine next state
            $command = getNextToggleState($pdo, $devices[0], $command['states']);
        }
        // A preset brightness uses each light's own preset
        $groupCommand = $command;
        foreach ($devices as $deviceId) {
            $command = resolvePresetBrightness($pdo, $deviceId, $groupCommand);
            updateDevicePreferences($pdo, $deviceId, $command);
            $pdo->prepare("
                INSERT INTO command_queue (device, model, command, brand)
                SELECT device, model, :command, brand FROM devices WHERE device = :device
            ")->execute(['command' => json_encode($command), 'device' => $deviceId]);
        }
        wakeCommandProcessor();
        return ['group', $groupId, $command];
    }

    $deviceId = $action['device'];
    $stmt = $pdo->prepare("SELECT model, brand FROM devices WHERE device = ?");
    $stmt->execute([$deviceId]);
    $device = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$device) {
        return null;
    }
    if ($action['command']['name'] === 'toggle' && isset($action['command']['states'])) {
        $command = getNextToggleState($pdo, $deviceId, $action['command']['states']);
    } else {
        $command = resolvePresetBrightness($pdo, $deviceId, $action['command']);
    }
    updateDevicePreferences($pdo, $deviceId, $command);
    $pdo->prepare("INSERT INTO command_queue (device, model, command, brand) VALUES (?, ?, ?, ?)")
        ->execute([$deviceId, $device['model'], json_encode($command), $device['brand']]);
    wakeCommandProcessor($device['brand']);
    return ['device', $deviceId, $command];
}

function getGroupDevices($pdo, $groupId) {
    $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
    $stmt->execute([$groupId]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $result ? json_decode($result['devices'], true) : [];
}

function getCurrentGroupState($pdo, $groupId) {
    $devices = getGroupDevices($pdo, $groupId);
    if (empty($devices)) return false;

    $stmt = $pdo->prepare("SELECT powerState FROM devices WHERE device = ?");
    $stmt->execute([$devices[0]]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $result ? $result['powerState'] : false;
}

function getCurrentDeviceState($pdo, $deviceId) {
    $stmt = $pdo->prepare("SELECT powerState FROM devices WHERE device = ?");
    $stmt->execute([$deviceId]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $result ? $result['powerState'] : false;
}

function getNextToggleState($pdo, $deviceId, $states) {
    // Get current device preferred states
    $stmt = $pdo->prepare("
        SELECT preferredPowerState, preferredBrightness, high, medium, low 
        FROM devices 
        WHERE device = ?
    ");
    $stmt->execute([$deviceId]);
    $device = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$device) {
        return null;
    }

    // Create map of brightness levels to their values
    $brightnessLevels = [
        'high' => $device['high'],
        'medium' => $device['medium'],
        'low' => $device['low']
    ];

    // Determine current state from preferred states
    $currentState = 'off';
    if ($device['preferredPowerState'] === 'on') {
        if ($device['preferredBrightness'] !== null) {
            // Find closest brightness level to preferred brightness
            $currentBrightness = $device['preferredBrightness'];
            $minDiff = PHP_FLOAT_MAX;
            foreach ($brightnessLevels as $level => $value) {
                if ($value !== null) {
                    $diff = abs($currentBrightness - $value);
                    if ($diff < $minDiff) {
                        $minDiff = $diff;
                        $currentState = $level;
                    }
                }
            }
            // If no brightness level matches closely enough, use 'on'
            if ($minDiff > 10) {  // threshold of 10% difference
                $currentState = 'on';
            }
        } else {
            $currentState = 'on';
        }
    }

    // For simple on/off toggle, handle directly
    if ($states === ['on', 'off']) {
        return [
            'name' => 'turn',
            'value' => ($device['preferredPowerState'] === 'on') ? 'off' : 'on'
        ];
    }

    // Find current state in array and get next state
    $currentIndex = array_search($currentState, $states);
    if ($currentIndex === false) {
        // If current state isn't in array, start from beginning
        $nextState = $states[0];
    } else {
        // Move to next state, wrapping around to start if at end
        $nextIndex = ($currentIndex + 1) % count($states);
        $nextState = $states[$nextIndex];
    }

    // Convert state to command
    if ($nextState === 'off') {
        return [
            'name' => 'turn',
            'value' => 'off'
        ];
    } else if ($nextState === 'on') {
        return [
            'name' => 'turn',
            'value' => 'on'
        ];
    } else if (isset($brightnessLevels[$nextState]) && $brightnessLevels[$nextState] !== null) {
        return [
            'name' => 'brightness',
            'value' => $brightnessLevels[$nextState]
        ];
    }

    // Fallback
    return [
        'name' => 'turn',
        'value' => 'on'
    ];
}

// Mark a press handled and record what it did, for the remote's press history
// $extraActions: further [target_type, target_id, command] a press ran after the first
function markButtonExecuted($pdo, $buttonId, $targetType = null, $targetId = null, $command = null, $extraActions = []) {
    homeioNudge('remote');  // an open Activity view shows the press now (scripts/event_hub.php)
    $extras = array_map(fn($a) => ['target_type' => $a[0], 'target_id' => $a[1], 'command' => $a[2]], $extraActions);
    try {
        $pdo->prepare("
            UPDATE remote_buttons
            SET status = 'executed', target_type = ?, target_id = ?, command = ?, extra_actions = ?
            WHERE id = ?
        ")->execute([$targetType, $targetId, $command ? json_encode($command) : null,
            $extras ? json_encode($extras) : null, $buttonId]);
    } catch (PDOException $e) {
        // History columns not added yet: still mark the press handled
        $pdo->prepare("UPDATE remote_buttons SET status = 'executed' WHERE id = ?")->execute([$buttonId]);
    }
}

function updateDevicePreferences($pdo, $deviceId, $command) {
    $stmt = $pdo->prepare("
        UPDATE devices 
        SET preferredPowerState = CASE 
                WHEN :cmd_name = 'turn' THEN :power_state
                WHEN :cmd_name = 'brightness' THEN 'on'
                ELSE preferredPowerState 
            END,
            preferredBrightness = CASE 
                WHEN :cmd_name = 'brightness' THEN :brightness
                ELSE preferredBrightness 
            END
        WHERE device = :device
    ");
    
    $stmt->execute([
        'cmd_name' => $command['name'],
        'power_state' => $command['name'] === 'turn' ? $command['value'] : null,
        'brightness' => $command['name'] === 'brightness' ? $command['value'] : null,
        'device' => $deviceId
    ]);
}

try {
    $log->logInfoMsg("Starting remote button monitor");
    $pdo = getDatabaseConnection($dbConfig);
    ensureRemoteActionSchema($pdo);
    // Whatever queues a press publishes homeio/remote, so it runs at once (shared/mqtt.php); the queue is still
    // checked every second in case one was missed, or every 100 ms while the broker is down
    $events = new MqttClient('homeio-remote-monitor');
    $events->subscribe(['homeio/remote']);
    
    while (true) {
        try {
            // Test connection and reconnect if needed
            try {
                $pdo->query("SELECT 1");
            } catch (PDOException $e) {
                $log->logInfoMsg("Reconnecting to database...");
                $pdo = getDatabaseConnection($dbConfig);
            }

            // Get new button presses
            $stmt = $pdo->prepare("
                SELECT id, remote_name, button_number 
                FROM remote_buttons 
                WHERE status = 'received'
                ORDER BY timestamp ASC
                LIMIT 10
            ");
            $stmt->execute();
            $buttons = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($buttons as $button) {
                $mapping = getButtonMapping($pdo, $button['remote_name'], $button['button_number']);

                if ($mapping) {
                    try {
                        $pdo->beginTransaction();

                        // Update status to processing
                        $stmt = $pdo->prepare("
                            UPDATE remote_buttons 
                            SET status = 'processing' 
                            WHERE id = ? AND status = 'received'
                        ");
                        $stmt->execute([$button['id']]);

                        if ($stmt->rowCount() > 0 && hueButtonOnBridge($pdo, $button['remote_name'], $button['button_number'])) {
                            // Programmed on the Hue Bridge (shared/hue_sync.php): it has already done it; just note it
                            $action = $mapping[0];
                            $first = isset($action['group']) ? (getGroupDevices($pdo, $action['group'])[0] ?? null) : $action['device'];
                            $command = $first ? resolvePresetBrightness($pdo, $first, $action['command']) : $action['command'];
                            markButtonExecuted($pdo, $button['id'], isset($action['group']) ? 'group' : 'device',
                                $action['group'] ?? $action['device'], $command);
                            $log->logInfoMsg("Button {$button['remote_name']} {$button['button_number']}: done by the Hue Bridge");
                        } elseif ($stmt->rowCount() > 0) {
                            // Run every action in order; each toggle works out its own next state
                            $ran = [];
                            foreach ($mapping as $action) {
                                $result = isset($action['scene']) ? runButtonScene($pdo, $button, $action['scene']) : runButtonAction($pdo, $action);
                                if ($result) {
                                    $ran[] = $result;
                                }
                            }

                            // History: the first action in the press's own columns, the rest in extra_actions
                            [$targetType, $targetId, $command] = $ran[0] ?? [...buttonActionTarget($mapping[0]), null];
                            markButtonExecuted($pdo, $button['id'], $targetType, $targetId, $command, array_slice($ran, 1));

                            $log->logInfoMsg("Button {$button['remote_name']} {$button['button_number']}: ran " . count($ran) .
                                " of " . count($mapping) . " actions (" .
                                implode(', ', array_map(fn($r) => "{$r[0]} {$r[1]}", $ran)) . ")");
                        }
                        
                        $pdo->commit();
                    } catch (Exception $e) {
                        $pdo->rollBack();
                        throw $e;
                    }
                } else {
                    // Mark unmapped buttons as executed; target_type 'none' tells the history
                    // view the button wasn't set up (older presses have no target recorded at all)
                    markButtonExecuted($pdo, $button['id'], 'none');

                    $log->logInfoMsg("No mapping found for remote {$button['remote_name']} button {$button['button_number']}");
                }
            }

            homeioMqttWait($events, 1.0, 0.1);
            
        } catch (Exception $e) {
            $log->logErrorMsg("Error processing buttons: " . $e->getMessage());
            sleep(5);
            
            // Attempt to reconnect
            try {
                $pdo = getDatabaseConnection($dbConfig);
            } catch (Exception $e) {
                $log->logErrorMsg("Failed to reconnect: " . $e->getMessage());
            }
        }
    }
    
} catch (Exception $e) {
    $log->logErrorMsg("Fatal error: " . $e->getMessage());
    exit(1);
}