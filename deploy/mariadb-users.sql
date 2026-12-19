-- deploy/mariadb-users.sql - HomeIO's database accounts (zero trust, 2026-12-19): one per role, local only, each with
-- only what it uses. Run as root (sudo mariadb < deploy/mariadb-users.sql) after replacing the two passwords; put
-- them in config/config.php (db_config) and the Bluetooth receivers' govee_config.py.
CREATE DATABASE IF NOT EXISTS homeio CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;

-- The web pages, the API and every script (config.php db_config). The code creates and extends its own tables and
-- triggers as it runs (the ensure*() functions), so it may CREATE, ALTER, INDEX and TRIGGER, but not DROP anything,
-- touch another database, grant, read files, or create routines or events.
CREATE USER IF NOT EXISTS 'homeio_app'@'localhost' IDENTIFIED BY 'CHANGE-ME-app';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, CREATE TEMPORARY TABLES, TRIGGER
    ON homeio.* TO 'homeio_app'@'localhost';

-- The Govee Bluetooth receivers (/opt/homeio-ble): readings, history and remote presses, nothing else
CREATE USER IF NOT EXISTS 'homeio_ble'@'localhost' IDENTIFIED BY 'CHANGE-ME-ble';
CREATE TABLE IF NOT EXISTS homeio.thermometers (id INT AUTO_INCREMENT PRIMARY KEY, mac VARCHAR(17) NOT NULL UNIQUE,
    model VARCHAR(50), name VARCHAR(50), rssi INT, temp INT, humidity INT, battery INT,
    updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP);
CREATE TABLE IF NOT EXISTS homeio.thermometer_history (id INT AUTO_INCREMENT PRIMARY KEY, mac VARCHAR(17) NOT NULL,
    name VARCHAR(50), rssi INT, temperature INT, humidity INT, battery INT, timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_mac_timestamp (mac, timestamp));
CREATE TABLE IF NOT EXISTS homeio.remote_buttons (id INT AUTO_INCREMENT PRIMARY KEY, remote_name VARCHAR(50) NOT NULL,
    button_number INT NOT NULL, raw_data VARCHAR(100), timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_remote_timestamp (remote_name, timestamp));
GRANT SELECT, INSERT, UPDATE, CREATE ON homeio.thermometers TO 'homeio_ble'@'localhost';
GRANT INSERT, CREATE ON homeio.thermometer_history TO 'homeio_ble'@'localhost';
GRANT INSERT, CREATE ON homeio.remote_buttons TO 'homeio_ble'@'localhost';

-- Backups (mariadb-dump) run as root over the local socket. MariaDB itself listens on 127.0.0.1 only
-- (bind-address in mariadb.conf.d/50-server.cnf).
