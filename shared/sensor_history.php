<?php
// sensor_history.php - Sensor readings summed up per 15 minutes (thermometer_history_15min), so charts over days or
// weeks (the All Temperatures chart, api/index.php all-thermometer-history) read a few thousand summary rows instead
// of averaging hundreds of thousands of raw readings each time (a 30-day chart: 0.8 s before).
//
// Every row holds a sensor's 15-minute bucket (timestamp = its start, on a multiple of 15 minutes): the sums and
// counts (so any longer bucket's average is exact), min/max, and its averages. The buckets of the last
// newest bucket onwards are worked out again from the raw readings every minute (freshSensorSummary), so the newest
// readings are always in; the first time, all of history is (about a minute). The nightly
// history-maintenance.php, which turns raw readings older than its limit into these rows and deletes them, writes
// the same table, so a bucket keeps its numbers once its raw readings are gone.
require_once __DIR__ . '/schema_cache.php';

const SENSOR_SUMMARY_BUCKET_SECONDS = 900;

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
    // ...and before the battery level was (2026-12-15: the history's Battery & Signal tab)
    $pdo->exec("ALTER TABLE thermometer_history_15min ADD COLUMN IF NOT EXISTS battery_sum DOUBLE NULL AFTER rssi_n,
                ADD COLUMN IF NOT EXISTS battery_n INT NOT NULL DEFAULT 0 AFTER battery_sum");
    // Zigbee link quality (0-255; shared/zigbee_sensors.php): kept beside the readings, summed here like the rest
    $pdo->exec("ALTER TABLE thermometer_history ADD COLUMN IF NOT EXISTS lqi SMALLINT NULL");
    $pdo->exec("ALTER TABLE thermometer_history_15min ADD COLUMN IF NOT EXISTS lqi_sum DOUBLE NULL AFTER battery_n,
                ADD COLUMN IF NOT EXISTS lqi_n INT NOT NULL DEFAULT 0 AFTER lqi_sum");
    // lqi: how well the sensor's parent hears it, since 2026-12-24 (lqi_via: which; scripts/zigbee_sensor_signal.js). Before,
    // it was the last hop to the dongle, another device's signal: those readings are kept apart, in lqi_dongle
    if (!$pdo->query("SHOW COLUMNS FROM thermometer_history LIKE 'lqi_dongle'")->fetch()) {
        $pdo->exec("ALTER TABLE thermometers ADD COLUMN IF NOT EXISTS lqi_via VARCHAR(20) NULL");
        $pdo->exec("ALTER TABLE thermometer_history ADD COLUMN lqi_dongle SMALLINT NULL");
        $pdo->exec("UPDATE thermometer_history SET lqi_dongle = lqi, lqi = NULL WHERE lqi IS NOT NULL AND mac IN (SELECT mac FROM thermometers WHERE mac LIKE 'Z%')");
        $pdo->exec("UPDATE thermometer_history_15min SET lqi_sum = NULL, lqi_n = 0 WHERE lqi_n > 0");
        $pdo->exec("UPDATE thermometers SET lqi = NULL WHERE mac LIKE 'Z%'");
    }
    // Readings in tenths of a degree (2026-12-24; whole degrees before)
    $types = $pdo->query("SELECT table_name, data_type FROM information_schema.columns WHERE table_schema = DATABASE()
                          AND (table_name = 'thermometer_history' AND column_name = 'temperature' OR table_name = 'thermometers' AND column_name = 'temp')")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    if (($types['thermometer_history'] ?? '') === 'int') $pdo->exec("ALTER TABLE thermometer_history MODIFY temperature DECIMAL(5,1) NULL");
    if (($types['thermometers'] ?? '') === 'int') $pdo->exec("ALTER TABLE thermometers MODIFY temp DOUBLE NULL");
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
                                               battery_sum, battery_n, lqi_sum, lqi_n, readings)
        SELECT mac, FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(timestamp) / $b) * $b) AS bucket,
               ROUND(AVG(temperature), 1), ROUND(AVG(humidity), 1),
               MIN(temperature), MAX(temperature), MIN(humidity), MAX(humidity),
               SUM(temperature), COUNT(temperature), SUM(humidity), COUNT(humidity),
               SUM(CASE WHEN rssi < 0 THEN rssi END), COUNT(CASE WHEN rssi < 0 THEN 1 END),
               SUM(battery), COUNT(battery), SUM(lqi), COUNT(lqi), COUNT(*)
        FROM thermometer_history
        WHERE timestamp >= FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(?) / $b) * $b)"
        . ($until !== null ? " AND timestamp < ?" : '') . ($mac !== null ? " AND mac = ?" : '') . "
        GROUP BY mac, bucket
        ON DUPLICATE KEY UPDATE temperature = VALUES(temperature), humidity = VALUES(humidity),
            temp_min = VALUES(temp_min), temp_max = VALUES(temp_max), humidity_min = VALUES(humidity_min),
            humidity_max = VALUES(humidity_max), temp_sum = VALUES(temp_sum), temp_n = VALUES(temp_n),
            humidity_sum = VALUES(humidity_sum), humidity_n = VALUES(humidity_n), rssi_sum = VALUES(rssi_sum),
            rssi_n = VALUES(rssi_n), battery_sum = VALUES(battery_sum), battery_n = VALUES(battery_n),
            lqi_sum = VALUES(lqi_sum), lqi_n = VALUES(lqi_n), readings = VALUES(readings)";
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

// The summary brought up to date: for each sensor, from its newest summarized bucket (redone, it may have been
// partial) to now, so however long since the last refresh nothing is left out. (It used to redo only the last 35
// minutes before each chart, which left a gap for every stretch nobody opened one: fixed 2026-12-13.) Run every
// minute by the schedule runner and before each chart. One sensor at a time: the raw readings are indexed by sensor,
// then time, so a time range alone would read the whole table.
function freshSensorSummary($pdo, $mac = null) {
    ensureSensorSummary($pdo);
    $newest = $pdo->prepare("SELECT MAX(timestamp) FROM thermometer_history_15min WHERE mac = ?");
    $oldestRaw = $pdo->prepare("SELECT MIN(timestamp) FROM thermometer_history WHERE mac = ?");
    foreach ($mac !== null ? [$mac] : sensorHistoryMacs($pdo) as $one) {
        $newest->execute([$one]);
        $since = $newest->fetchColumn();
        if (!$since) {  // a sensor new to the summary: all of its readings
            $oldestRaw->execute([$one]);
            $since = $oldestRaw->fetchColumn();
        }
        if ($since) refreshSensorSummary($pdo, $since, null, $one);
    }
}

// The sensor named Outside (its MAC), or false
function outsideSensorMac($pdo) {
    return $pdo->query("SELECT mac FROM thermometers WHERE COALESCE(NULLIF(display_name, ''), name) = 'Outside' LIMIT 1")->fetchColumn();
}

// The average temperature outside for each bar of a usage graph (js/activity.js): [[from: Unix time, degrees F], ...].
// $each: 300 seconds (from the readings), 3600 or 86400, a local day (from the 15-minute summary)
function outsideTemperatures($pdo, array $period, int $each) {
    $mac = outsideSensorMac($pdo);
    if (!$mac) return [];
    $from = date('Y-m-d H:i:s', $each === 86400 ? strtotime('today', $period['start']) : intdiv($period['start'], $each) * $each);
    $bucket = $each === 86400 ? 'UNIX_TIMESTAMP(DATE(timestamp))' : "FLOOR(UNIX_TIMESTAMP(timestamp) / $each) * $each";
    if ($each < SENSOR_SUMMARY_BUCKET_SECONDS) {
        $sql = "SELECT $bucket AS t, AVG(temperature) AS temp FROM thermometer_history
                WHERE mac = ? AND timestamp >= ? AND timestamp < ? AND temperature IS NOT NULL GROUP BY t ORDER BY t";
    } else {
        freshSensorSummary($pdo, $mac);
        $sql = "SELECT $bucket AS t, SUM(temp_sum) / SUM(temp_n) AS temp FROM thermometer_history_15min
                WHERE mac = ? AND timestamp >= ? AND timestamp < ? AND temp_n > 0 GROUP BY t ORDER BY t";
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$mac, $from, $period['to']]);
    return array_map(fn($r) => [(int)$r['t'], round((float)$r['temp'], 1)], $stmt->fetchAll(PDO::FETCH_ASSOC));
}
