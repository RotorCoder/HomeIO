<?php
// midea_service.php - Midea air conditioners (homeio-midea.service, shared/midea.php, through scripts/midea_bridge.py):
// checks every MIDEA_POLL_SECONDS for changes made anywhere (the SmartHome app, the remote, the unit), and runs queued commands as soon as a wake-up arrives
// on the brand's loopback port, then reads the unit back. Announces changes to the live hub (homeio/nudge).
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'] . '/logger.php';
require_once __DIR__ . '/../shared/command_wake.php';
require_once __DIR__ . '/../shared/mqtt.php';
require_once __DIR__ . '/../shared/midea.php';

$log = new logger(basename(__FILE__, '.php') . "_", __DIR__);
$log->logInfoMsg('Starting Midea AC service');

$wake = @stream_socket_server('udp://127.0.0.1:' . COMMAND_WAKE_PORTS['midea'], $errno, $errstr, STREAM_SERVER_BIND);
if ($wake) stream_set_blocking($wake, false);
else $log->logErrorMsg("Wake-up port unavailable ($errstr); commands wait for the next check");

$pdo = null;
$nextPoll = 0;
$failures = 0;
while (true) {
    try {
        if (!$pdo) {
            $db = $config['db_config'];
            $pdo = new PDO("mysql:host={$db['host']};dbname={$db['dbname']};charset=utf8mb4", $db['user'], $db['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        }
        $ran = mideaProcessCommands($pdo, $log);
        if ($ran) {
            homeioPublish('homeio/nudge', 'midea');  // each command stored the state the unit read back
            $nextPoll = microtime(true) + MIDEA_POLL_SECONDS;
        }
        if (microtime(true) >= $nextPoll) {
            if (mideaSync($pdo)) homeioPublish('homeio/nudge', 'midea');
            $nextPoll = microtime(true) + MIDEA_POLL_SECONDS;
            if ($failures) $log->logInfoMsg('Midea bridge answering again');
            $failures = 0;
        }
    } catch (Throwable $e) {
        if ($failures++ < 3 || $failures % 40 === 0) $log->logErrorMsg('Midea: ' . $e->getMessage());
        if ($e instanceof PDOException) $pdo = null;
        $nextPoll = microtime(true) + min(300, MIDEA_POLL_SECONDS * $failures);  // back off while the bridge or unit is unreachable
    }
    $wait = max(0.05, min(MIDEA_POLL_SECONDS, $nextPoll - microtime(true)));
    if ($wake) {
        $read = [$wake];
        $write = $except = null;
        $sec = (int)$wait;
        if (@stream_select($read, $write, $except, $sec, (int)(($wait - $sec) * 1000000))) {
            do { $data = @stream_socket_recvfrom($wake, 16); } while ($data !== false && $data !== '');
        }
    } else {
        usleep((int)($wait * 1000000));
    }
}
