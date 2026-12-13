<?php
// sensor_history.php - Sensor readings summed up per 15 minutes (thermometer_history_15min), so charts over days or
// weeks (the All Temperatures chart, api/index.php all-thermometer-history) read a few thousand summary rows instead
// of averaging hundreds of thousands of raw readings each time (a 30-day chart: 0.8 s before).
//
// Every row holds a sensor's 15-minute bucket (timestamp = its start, on a multiple of 15 minutes): the sums and
// counts (so any longer bucket's average is exact), min/max, and its averages. The buckets of the last
// SENSOR_SUMMARY_REFRESH_MINUTES are worked out again from the raw readings before each chart (a few hundred rows),
// so the newest readings are always in; the first time, all of history is (about a minute). The nightly
// history-maintenance.php, which turns raw readings older than its limit into these rows and deletes them, writes
// the same table, so a bucket keeps its numbers once its raw readings are gone.
require_once __DIR__ . '/schema_cache.php';

const SENSOR_SUMMARY_BUCKET_SECONDS = 900;
const SENSOR_SUMMARY_REFRESH_MINUTES = 35;  // the current bucket and the two before it

function ensureSensorSummary($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS thermometer_history_15min (
        mac VARCHAR(17) NOT NULL,
        timestamp DATETIME NOT NULL,
        temperature DECIMAL(5,1) NULL,
        humidity DECIMAL(5,1) NULL,
        temp_min DECIMAL(5,1) NULL,
        temp_max DECIMAL(5,1) NULL,
        humidity_min DECIMAL(5,1) NULL,
        humidity_max DECIMAL(5,1) NULL,
        temp_sum DOUBLE NULL,
        temp_n INT NOT NULL DEFAULT 0,
        humidity_sum DOUBLE NULL,
        humidity_n INT NOT NULL DEFAULT 0,
        rssi_sum DOUBLE NULL,
        rssi_n INT NOT NULL DEFAULT 0,
        readings INT NOT NULL,
        PRIMARY KEY (mac, timestamp),
        KEY idx_timestamp (timestamp)
    )");
    // Made before the signal strength was summed (Bluetooth sensors; 0 or none = not recorded): added, and filled in
    // for existing rows by the next refresh of their buckets
    $pdo->exec("ALTER TABLE thermometer_history_15min ADD COLUMN IF NOT EXISTS rssi_sum DOUBLE NULL AFTER humidity_n,
                ADD COLUMN IF NOT EXISTS rssi_n INT NOT NULL DEFAULT 0 AFTER rssi_sum");
    // Empty (just made): all of history now
    if (!$pdo->query("SELECT 1 FROM thermometer_history_15min LIMIT 1")->fetchColumn()) rebuildSensorSummary($pdo);
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// Works the buckets from $since (a DATETIME; rounded down to its bucket) to now out again from the raw readings.
// $until (optional) stops before it; $mac (optional) one sensor. Also used by history-maintenance.php for a day at a time.
function refreshSensorSummary($pdo, $since, $until = null, $mac = null) {
    $b = SENSOR_SUMMARY_BUCKET_SECONDS;
    $sql = "
        INSERT INTO thermometer_history_15min (mac, timestamp, temperature, humidity, temp_min, temp_max, humidity_min,
                                               humidity_max, temp_sum, temp_n, humidity_sum, humidity_n, rssi_sum, rssi_n,
                                               readings)
        SELECT mac, FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(timestamp) / $b) * $b) AS bucket,
               ROUND(AVG(temperature), 1), ROUND(AVG(humidity), 1),
               MIN(temperature), MAX(temperature), MIN(humidity), MAX(humidity),
               SUM(temperature), COUNT(temperature), SUM(humidity), COUNT(humidity),
               SUM(CASE WHEN rssi < 0 THEN rssi END), COUNT(CASE WHEN rssi < 0 THEN 1 END), COUNT(*)
        FROM thermometer_history
        WHERE timestamp >= FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(?) / $b) * $b)"
        . ($until !== null ? " AND timestamp < ?" : '') . ($mac !== null ? " AND mac = ?" : '') . "
        GROUP BY mac, bucket
        ON DUPLICATE KEY UPDATE temperature = VALUES(temperature), humidity = VALUES(humidity),
            temp_min = VALUES(temp_min), temp_max = VALUES(temp_max), humidity_min = VALUES(humidity_min),
            humidity_max = VALUES(humidity_max), temp_sum = VALUES(temp_sum), temp_n = VALUES(temp_n),
            humidity_sum = VALUES(humidity_sum), humidity_n = VALUES(humidity_n), rssi_sum = VALUES(rssi_sum),
            rssi_n = VALUES(rssi_n), readings = VALUES(readings)";
    $args = [$since];
    if ($until !== null) $args[] = $until;
    if ($mac !== null) $args[] = $mac;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return $stmt->rowCount();
}

// Every bucket worked out again from the raw readings, a sensor-month at a time (short statements, so the receivers'
// writes never wait long on them): about two minutes for all of history
function rebuildSensorSummary($pdo) {
    $oldest = $pdo->prepare("SELECT MIN(timestamp) FROM thermometer_history WHERE mac = ?");
    foreach (sensorHistoryMacs($pdo) as $mac) {
        $oldest->execute([$mac]);
        for ($from = $oldest->fetchColumn(); $from && $from < date('Y-m-d H:i:s'); $from = $to) {
            $to = date('Y-m-01 00:00:00', strtotime("$from +1 month"));
            refreshSensorSummary($pdo, $from, $to, $mac);
        }
    }
}

// Every sensor with raw readings (read from the index: instant)
function sensorHistoryMacs($pdo) {
    return $pdo->query("SELECT DISTINCT mac FROM thermometer_history")->fetchAll(PDO::FETCH_COLUMN);
}

// Before a chart: the summary made if needed, and its newest buckets brought up to date. One sensor at a time: the
// raw readings are indexed by sensor, then time, so a time range alone would read the whole table.
function freshSensorSummary($pdo, $mac = null) {
    ensureSensorSummary($pdo);
    $since = date('Y-m-d H:i:s', time() - SENSOR_SUMMARY_REFRESH_MINUTES * 60);
    foreach ($mac !== null ? [$mac] : sensorHistoryMacs($pdo) as $one) refreshSensorSummary($pdo, $since, null, $one);
}
