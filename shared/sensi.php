<?php
// Sensi thermostat storage, shared by the sensi-monitor service and the API.
// The service writes each thermostat's state here as Sensi pushes it; the API reads it and queues commands.

require_once __DIR__ . '/schema_cache.php';  // ensure*() run once (not every request)
const SENSI_HEARTBEAT_SECONDS = 120;  // the service is "connected" if its heartbeat is newer than this
const SENSI_FAN_TIMER_SECONDS = 1800; // a fan switched from Auto to On goes back to Auto after this long, unless the
                                      // thermostat's settings say otherwise (fan_timer_minutes; 0 = stays on)
// The Unix time a fan switched On now goes back to Auto, as SQL for a sensi_thermostats row (NULL: it stays on)
const SENSI_FAN_OFF_AT_SQL = "IF(COALESCE(fan_timer_minutes, " . (SENSI_FAN_TIMER_SECONDS / 60) . ") > 0,
    UNIX_TIMESTAMP() + COALESCE(fan_timer_minutes, " . (SENSI_FAN_TIMER_SECONDS / 60) . ") * 60, NULL)";

function ensureSensiTable($pdo) {
    if (schemaReady(__FUNCTION__, __FILE__)) return;  // already run (shared/schema_cache.php)
    $pdo->exec("CREATE TABLE IF NOT EXISTS sensi_thermostats (
        id VARCHAR(64) PRIMARY KEY,
        name VARCHAR(100),
        model VARCHAR(50),
        temp DECIMAL(5,1),
        humidity INT,
        scale CHAR(1),
        mode VARCHAR(10),
        heat_set INT,
        cool_set INT,
        fan VARCHAR(10),
        running VARCHAR(10),
        online TINYINT(1) NOT NULL DEFAULT 0,
        rooms TEXT,
        state MEDIUMTEXT,
        fan_off_at INT UNSIGNED NULL,
        updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");

    // Added after the table first shipped; checked once per process
    static $checked = false;
    if (!$checked) {
        // Times that must survive daylight-saving changes are Unix times, not local DATETIMEs: when the
        // clocks fall back, a local time in the repeated hour is ambiguous and can be read an hour late
        $pdo->exec("ALTER TABLE sensi_thermostats ADD COLUMN IF NOT EXISTS fan_off_at INT UNSIGNED NULL");
        // How long Fan On runs before going back to Auto, in minutes (NULL: SENSI_FAN_TIMER_SECONDS; 0: until switched)
        $pdo->exec("ALTER TABLE sensi_thermostats ADD COLUMN IF NOT EXISTS fan_timer_minutes SMALLINT NULL");
        // The room whose header shows its reading, like a thermometer's room (its control card's rooms are 'rooms')
        $pdo->exec("ALTER TABLE sensi_thermostats ADD COLUMN IF NOT EXISTS sensor_room INT NULL");
        $pdo->exec("ALTER TABLE command_queue ADD COLUMN IF NOT EXISTS not_before INT UNSIGNED NULL");

        // One row per reading from Sensi (every refresh, about every 30 seconds). Demand columns are
        // Sensi's 0-100 output levels: above 0 means heating, cooling or the fan is running.
        $pdo->exec("CREATE TABLE IF NOT EXISTS sensi_history (
            id INT AUTO_INCREMENT PRIMARY KEY,
            thermostat_id VARCHAR(64) NOT NULL,
            recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            temp DECIMAL(5,1),
            humidity INT,
            mode VARCHAR(10),
            set_temp INT,
            heat_set INT,
            cool_set INT,
            fan_mode VARCHAR(10),
            heat_demand TINYINT UNSIGNED,
            aux_demand TINYINT UNSIGNED,
            cool_demand TINYINT UNSIGNED,
            fan_demand TINYINT UNSIGNED,
            hold VARCHAR(20),
            online TINYINT(1),
            KEY idx_thermostat_time (thermostat_id, recorded_at)
        )");
        $checked = true;
    }
    schemaMarkReady(__FUNCTION__, __FILE__);
}
