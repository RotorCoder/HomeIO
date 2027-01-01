<?php
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/mqtt.php';
require_once __DIR__ . '/../shared/device_resume.php';
require_once __DIR__ . '/../shared/light_fade.php';

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

const SYNC_GRACE_SECONDS = 5;  // after a command completes, wait this long for the device to report its new state

// Define database connection function locally since it's not available in scripts
function getDatabaseConnection($config) {
    return new PDO(
        "mysql:host={$config['db_config']['host']};dbname={$config['db_config']['dbname']};charset=utf8mb4",
        $config['db_config']['user'],
        $config['db_config']['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

try {
    $log->logInfoMsg("Starting device state synchronizer");
    
    // Runs every quarter second (a grace period ending is a matter of time, not an event), and also as soon as
    // something the dashboard shows changes (homeio/changed, from scripts/event_hub.php)
    $events = new MqttClient('homeio-state-synchronizer');
    $events->subscribe(['homeio/changed']);

    // Main processing loop
    while (true) {
        try {
            $pdo = getDatabaseConnection($config);
            
            ensureDeviceResumeTable($pdo);
            ensureLightFades($pdo);
            // Find all devices where current state doesn't match preferred state
            // and there are no pending or processing commands for the device.
            // A command that just completed also counts for a few seconds: the light has changed but its
            // updater may not have reported it yet (Hue's event stream lags the command slightly), and
            // syncing in that gap briefly flips the button back to the old state.
            // preferredColorTem is a setting (the warmth HomeIO turns lights on at), so it isn't synced here.
            $stmt = $pdo->prepare("
                UPDATE devices d
                LEFT JOIN (
                    SELECT DISTINCT device 
                    FROM command_queue 
                    WHERE status IN ('pending', 'processing')
                       OR (status = 'completed'
                           AND created_at > NOW() - INTERVAL 2 HOUR  -- narrows the scan (index); exact test below
                           AND UNIX_TIMESTAMP(processed_at) > UNIX_TIMESTAMP() - " . SYNC_GRACE_SECONDS . ")
                ) q ON d.device = q.device
                SET 
                    d.preferredPowerState = d.powerState,
                    d.preferredBrightness = d.brightness
                WHERE 
                    q.device IS NULL
                    -- a change waiting for an offline device stays on its card (shared/device_resume.php)
                    AND NOT EXISTS (SELECT 1 FROM device_resume r WHERE r.device = d.device AND r.name IS NOT NULL)
                    -- a light changing slowly stays on where it's going (shared/light_fade.php)
                    AND NOT EXISTS (SELECT 1 FROM light_fades f WHERE f.device = d.device AND f.ends_at > UNIX_TIMESTAMP(NOW(6)) - " . LIGHT_FADE_GRACE . ")
                    AND (
                        -- <=> also counts a device with no preferred state yet (NULL: just added) as out of step
                        NOT (d.preferredPowerState <=> d.powerState)
                        OR (d.preferredBrightness IS NOT NULL AND d.brightness IS NOT NULL AND d.preferredBrightness != d.brightness)
                    )
            ");
            
            $stmt->execute();
            $updatedRows = $stmt->rowCount();
            
            if ($updatedRows > 0) {
                homeioNudge('state-synchronizer');
                $log->logInfoMsg("Synchronized $updatedRows devices' preferred states with actual states");
            }
            
            // Sleep for 1 seconds before next check
            homeioMqttWait($events, 0.25, 0.25);  // a device that drifted from its set state is put back within a quarter second (after its grace)
            
        } catch (Exception $e) {
            $log->logErrorMsg("Error synchronizing states: " . $e->getMessage());
            sleep(10); // Sleep longer on error to prevent rapid error loops
        }
    }
    
} catch (Exception $e) {
    $log->logErrorMsg("Fatal error: " . $e->getMessage());
    exit(5);
}