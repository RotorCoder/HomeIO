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
require_once __DIR__ . '/../shared/sensor_alerts.php';
require_once __DIR__ . '/../shared/laundry_light.php';
require_once __DIR__ . '/../shared/mqtt.php';
require_once __DIR__ . '/../shared/threats.php';
require_once __DIR__ . '/../shared/ip_guard.php';
require_once __DIR__ . '/../shared/certs.php';
require_once __DIR__ . '/../shared/sensor_history.php';
require_once __DIR__ . '/../shared/device_signal.php';
require_once __DIR__ . '/../shared/efficiency.php';
$log = new logger(basename(__FILE__, '.php')."_", __DIR__);
const FAST_CHECK_SECONDS = 5;  // thermostat mode, reading automations and Keep on, between the once-a-minute runs...
const EVENT_CHECK_SECONDS = 0.25;  // ...and as soon as the dashboard changes (homeio/changed), at most this often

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
    runSensorBatteryAlerts($pdo, $log);  // a sensor's battery low (shared/notify.php)
    ensureNotifyCategory($pdo, 'sensors');
    runSensorReadingAlerts($pdo, $log);  // a reading past its limits for its time (shared/sensor_alerts.php)
    runGoveeLimitAlert($pdo, $log); // Govee cloud requests running low (shared/notify.php)
    runThreatAlerts($pdo, $log);
    runBanAlerts($pdo, $log);       // addresses blocked for failed sign-ins (shared/ip_guard.php, homeio-autoban)    // new high-severity internet threats (shared/threats.php)
    if (date('H:i') === '09:05') runCertificateAlerts($pdo, $log);  // HTTPS certificates close to expiry (shared/certs.php)
    try {
        freshSensorSummary($pdo);  // the 15-minute sensor summary the charts read, kept current (shared/sensor_history.php)
    } catch (Throwable $e) {
        $log->logErrorMsg('Sensor summary: ' . $e->getMessage());
    }
    try {
        recordWifiSignals($pdo, $config);  // the Wi-Fi devices' signal, for their graphs (shared/device_signal.php)
    } catch (Throwable $e) {
        $log->logErrorMsg('Device signals: ' . $e->getMessage());
    }
    if (date('H:i') === '08:15') {
        try {
            runEfficiencyAlerts($pdo, $log);  // days of heating or cooling well over what the weather explains (shared/efficiency.php)
        } catch (Throwable $e) {
            $log->logErrorMsg('Efficiency: ' . $e->getMessage());
        }
    }
    if (date('H:i') === '04:35') pruneGoveeCallLog($pdo, $log);  // the Govee call log kept to 2 days (shared/notify.php)
    runDeviceResume($pdo, $log);   // changes made while a device was offline, now it's back (shared/device_resume.php)
    runPlugClimate($pdo, $log);    // plugs in thermostat mode (shared/climate.php)
    runHeaterCutoff($pdo, $log);   // heater plugs off at their own limit (shared/heater_limit.php)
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
    // more than CLIMATE_MIN_SWITCH_SECONDS apart), sensor-reading automations, Keep on and the laundry light. Those
    // also run as soon as scripts/event_hub.php says the dashboard changed (a reading, a device, a machine finishing).
    $stopAt = time() + 50;
    $lastFast = microtime(true);
    $events = new MqttClient('homeio-schedule-runner-' . getmypid());
    $events->subscribe(['homeio/changed', 'homeio/reading/#']);  // a sensor reading: straight from its receiver
    $fastChecks = function () use ($pdo, $log, &$lastFast) {
        $lastFast = microtime(true);
        runDeviceResume($pdo, $log);
        runPlugClimate($pdo, $log);
        runHeaterCutoff($pdo, $log);
        runReadingAutomations($pdo, $log);
        runKeepOnDevices($pdo, $log);
        runLaundryLight($pdo, $log);
        runSensorReadingAlerts($pdo, $log);
    };
    while (true) {
        runDueTimers($pdo, $log, 0);  // whatever is due now
        if (time() >= $stopAt) break;
        // Until the next second (timers), running the fast checks whenever a change comes in
        $nextTick = floor(microtime(true)) + 1;
        $pending = false;
        while (($left = $nextTick - microtime(true)) > 0) {
            // A change that came too soon after the last run waits only until it may run again
            $wait = $pending ? max(0, min($left, $lastFast + EVENT_CHECK_SECONDS - microtime(true))) : $left;
            if (homeioMqttWait($events, $wait, $wait)) $pending = true;
            if ($pending && microtime(true) - $lastFast >= EVENT_CHECK_SECONDS) {
                $pending = false;
                $fastChecks();
            }
        }
        if ($pending || microtime(true) - $lastFast >= FAST_CHECK_SECONDS) $fastChecks();
    }
    $events->close();
} catch (Exception $e) {
    $log->logErrorMsg("Schedule runner error: " . $e->getMessage());
    exit(1);
}
