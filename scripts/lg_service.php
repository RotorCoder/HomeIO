<?php
// lg_service.php - LG ThinQ air conditioners (homeio-lg.service, shared/lg.php): checks every LG_POLL_SECONDS for
// changes made anywhere (the LG app, the unit's own buttons), and runs queued commands as soon as a wake-up arrives
// on the brand's loopback port, then reads the unit back. Announces changes to the live hub (homeio/nudge).
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'] . '/logger.php';
require_once __DIR__ . '/../shared/command_wake.php';
require_once __DIR__ . '/../shared/mqtt.php';
require_once __DIR__ . '/../shared/lg.php';

$log = new logger(basename(__FILE__, '.php') . "_", __DIR__);
$log->logInfoMsg('Starting LG ThinQ service');

$wake = @stream_socket_server('udp://127.0.0.1:' . COMMAND_WAKE_PORTS['lg'], $errno, $errstr, STREAM_SERVER_BIND);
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
        $ran = lgProcessCommands($pdo, $config, $log);
        if ($ran) {
            usleep(700000);  // LG reports the new state a moment after it accepts a command
            if (lgSync($pdo, $config)) homeioPublish('homeio/nudge', 'lg');
            $nextPoll = microtime(true) + LG_POLL_SECONDS;
        }
        if (microtime(true) >= $nextPoll) {
            if (lgSync($pdo, $config)) homeioPublish('homeio/nudge', 'lg');
            $nextPoll = microtime(true) + LG_POLL_SECONDS;
            if ($failures) $log->logInfoMsg('LG ThinQ answering again');
            $failures = 0;
        }
    } catch (Throwable $e) {
        if ($failures++ < 3 || $failures % 40 === 0) $log->logErrorMsg('LG ThinQ: ' . $e->getMessage());
        if ($e instanceof PDOException) $pdo = null;
        $nextPoll = microtime(true) + min(300, LG_POLL_SECONDS * $failures);  // back off while LG is unreachable
    }
    $wait = max(0.05, min(LG_POLL_SECONDS, $nextPoll - microtime(true)));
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
