<?php
// Runs due device schedules. Started every minute by cron (/etc/cron.d/homeio-schedules):
//   * * * * * www-data /usr/bin/php /var/www/html/homeio/scripts/schedule_runner.php >/dev/null
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/command_wake.php';
require_once __DIR__ . '/../shared/activity.php';
require_once __DIR__ . '/../shared/device_commands.php';
require_once __DIR__ . '/../shared/schedules.php';
require_once __DIR__ . '/../shared/timers.php';
require_once __DIR__ . '/../shared/climate.php';
require_once __DIR__ . '/../shared/hue_sync.php';
require_once __DIR__ . '/../shared/hue_sensors.php';
require_once __DIR__ . '/../shared/notify.php';
require_once __DIR__ . '/../shared/laundry_light.php';
$log = new logger(basename(__FILE__, '.php')."_", __DIR__);
const FAST_CHECK_SECONDS = 5;  // thermostat mode, reading automations and Keep on, between the once-a-minute runs

// Never let two runs overlap (a slow database could make one run past the next minute)
$lock = fopen(sys_get_temp_dir() . '/homeio-schedule-runner.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

try {
    $pdo = new PDO(
        "mysql:host={$config['db_config']['host']};dbname={$config['db_config']['dbname']};charset=utf8mb4",
        $config['db_config']['user'],
        $config['db_config']['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    runDueSchedules($pdo, $log, $config['weather_location'] ?? null);
    runKeepSchedules($pdo, $log);
    runReadingAutomations($pdo, $log);  // a sensor reading crossing a value (shared/schedules.php)
    runKeepOnDevices($pdo, $log);  // devices set to "Keep on" in their settings
    runLaundryAlerts($pdo, $log);  // Washer & Dryer reminders (shared/notify.php)
    runLaundryLight($pdo, $log);   // a light red while a load waits to be emptied (shared/laundry_light.php)
    runPumpAlerts($pdo, $log);     // sump pump plug offline / hasn't run (shared/notify.php)
    runGoveeLimitAlert($pdo, $log); // Govee cloud requests running low (shared/notify.php)
    runPlugClimate($pdo, $log);    // plugs in thermostat mode (shared/climate.php)
    // Hue remotes on the bridge (shared/hue_sync.php): after a preset or group change, and hourly to catch edits
    $huePending = $pdo->query("SELECT value FROM settings WHERE name = 'hue_sync_pending'")->fetchColumn();
    try {
        refreshHueSensors($pdo, $log);  // Hue motion sensors: temperature, motion, light (shared/hue_sensors.php)
    } catch (Throwable $e) {
        $log->logErrorMsg("Hue sensors: " . $e->getMessage());
    }
    if ($huePending || date('i') === '23') {
        $pdo->exec("DELETE FROM settings WHERE name = 'hue_sync_pending'");
        syncHueRemotesQuietly($pdo, $log);
    }
    // The rest of the minute: device timers ending and automation steps carrying on, to the second (shared/timers.php),
    // and every FAST_CHECK_SECONDS the things that follow live readings: thermostat-mode plugs (still never switched
    // more than CLIMATE_MIN_SWITCH_SECONDS apart), sensor-reading automations, Keep on and the laundry light
    $stopAt = time() + 50;
    $lastFast = time();
    while (true) {
        runDueTimers($pdo, $log, 0);  // whatever is due now
        if (time() >= $stopAt) break;
        sleep(1);
        if (time() - $lastFast >= FAST_CHECK_SECONDS) {
            $lastFast = time();
            runPlugClimate($pdo, $log);
            runReadingAutomations($pdo, $log);
            runKeepOnDevices($pdo, $log);
            runLaundryLight($pdo, $log);
        }
    }
} catch (Exception $e) {
    $log->logErrorMsg("Schedule runner error: " . $e->getMessage());
    exit(1);
}
