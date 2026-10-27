<?php
// Nightly database maintenance (cron, after the 03:15 backup):
// - Sensor readings older than RAW_DAYS are rolled up into 15-minute averages (with min/max) in
//   thermometer_history_15min, then deleted from thermometer_history. Works one sensor-day at a time
//   in its own transaction, so a stopped run loses nothing and can simply run again.
// - Govee API call log rows older than GOVEE_LOG_DAYS are deleted (only the newest row is ever read).
// Usage: php history-maintenance.php [--optimize]   (--optimize also compacts the table afterwards)

require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';

const RAW_DAYS = 90;
const GOVEE_LOG_DAYS = 30;
const BUCKET_SECONDS = 900;

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);
$db = $config['db_config'];
$pdo = new PDO(
    "mysql:host={$db['host']};dbname={$db['dbname']};charset=utf8mb4",
    $db['user'],
    $db['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$pdo->exec("CREATE TABLE IF NOT EXISTS thermometer_history_15min (
    mac VARCHAR(17) NOT NULL,
    timestamp DATETIME NOT NULL,
    temperature DECIMAL(5,1),
    humidity DECIMAL(5,1),
    temp_min INT,
    temp_max INT,
    humidity_min INT,
    humidity_max INT,
    readings INT NOT NULL,
    PRIMARY KEY (mac, timestamp)
)");

$cutoff = date('Y-m-d 00:00:00', strtotime('-' . RAW_DAYS . ' days'));
$started = microtime(true);
$rolledUp = 0;
$deleted = 0;

$rollup = $pdo->prepare("
    INSERT INTO thermometer_history_15min
        (mac, timestamp, temperature, humidity, temp_min, temp_max, humidity_min, humidity_max, readings)
    SELECT mac, FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(timestamp) / " . BUCKET_SECONDS . ") * " . BUCKET_SECONDS . ") AS bucket,
           ROUND(AVG(temperature), 1), ROUND(AVG(humidity), 1),
           MIN(temperature), MAX(temperature), MIN(humidity), MAX(humidity), COUNT(*)
    FROM thermometer_history
    WHERE mac = :mac AND timestamp >= :start AND timestamp < :end
    GROUP BY mac, bucket
");
$delete = $pdo->prepare("DELETE FROM thermometer_history WHERE mac = :mac AND timestamp >= :start AND timestamp < :end");

// Per sensor, from its oldest raw reading up to the cutoff, a day at a time (uses idx_mac_timestamp)
$sensors = $pdo->prepare("SELECT mac, MIN(timestamp) FROM thermometer_history WHERE mac = ? AND timestamp < ?");
foreach ($pdo->query("SELECT DISTINCT mac FROM thermometer_history")->fetchAll(PDO::FETCH_COLUMN) as $mac) {
    $sensors->execute([$mac, $cutoff]);
    $oldest = $sensors->fetch(PDO::FETCH_NUM)[1];
    if (!$oldest) continue;

    for ($day = date('Y-m-d 00:00:00', strtotime($oldest)); $day < $cutoff; $day = $next) {
        $next = date('Y-m-d 00:00:00', strtotime("$day +1 day"));
        $range = ['mac' => $mac, 'start' => $day, 'end' => min($next, $cutoff)];
        $pdo->beginTransaction();
        try {
            $rollup->execute($range);
            $rolledUp += $rollup->rowCount();
            $delete->execute($range);
            $deleted += $delete->rowCount();
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}

// Govee call log, oldest first in batches so the table isn't locked for long
$goveeDeleted = 0;
$goveeCutoff = date('Y-m-d H:i:s', strtotime('-' . GOVEE_LOG_DAYS . ' days'));
do {
    $count = $pdo->exec("DELETE FROM govee_api_calls WHERE date_inserted < " . $pdo->quote($goveeCutoff) . " ORDER BY id LIMIT 10000");
    $goveeDeleted += $count;
} while ($count > 0);

if (in_array('--optimize', $argv, true)) {
    $pdo->query("OPTIMIZE TABLE thermometer_history")->fetchAll();
    $pdo->query("OPTIMIZE TABLE govee_api_calls")->fetchAll();
}

$message = sprintf("Rolled %d raw readings into %d 15-minute rows, deleted %d old Govee log rows (%.1fs)",
    $deleted, $rolledUp, $goveeDeleted, microtime(true) - $started);
$log->logInfoMsg($message);
echo $message, "\n";
