<?php
// zigbee_map_scan.php - Rescans the Zigbee network map every 10 minutes (/etc/cron.d/homeio-zigbee-map), so
// Configuration > Zigbee Map and each Zigbee device's connection info are never more than 10 minutes old.
// Its own cron job, not schedule_runner: a scan can take minutes while a device isn't answering.
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/zigbee_map.php';

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

// A slow scan never overlaps the next one
$lock = fopen(sys_get_temp_dir() . '/homeio-zigbee-map.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

try {
    $pdo = new PDO("mysql:host={$config['db_config']['host']};dbname={$config['db_config']['dbname']};charset=utf8mb4",
        $config['db_config']['user'], $config['db_config']['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $t = microtime(true);
    $map = scanZigbeeMap($pdo);
    $secs = microtime(true) - $t;
    if ($secs > 60) $log->logInfoMsg(sprintf('Scan took %.0f s (%d devices, %d links)', $secs, count($map['nodes']), count($map['links'])));
} catch (Throwable $e) {
    $log->logErrorMsg('Zigbee map scan failed: ' . $e->getMessage());
}
