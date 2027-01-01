<?php
// Shared loop for the Govee, Hue and VeSync command processors.
//
// Waits for a wake-up on the brand's loopback UDP port (sent when a command is queued) or COMMAND_CHECK_SECONDS,
// whichever comes first, then checks the queue with one indexed query. Everything that queues a command sends the
// wake-up, so the timed check is only a safety net (it was every 100 ms: 50 queries a second for five processors). Only when commands are pending does it call the
// brand's process-*-commands API (plain HTTP on loopback, connection reused); it also calls it once a minute so stuck
// "processing" commands still get reset.

require_once __DIR__ . '/../shared/command_wake.php';
require_once __DIR__ . '/../shared/mqtt.php';
require_once __DIR__ . '/../shared/api_sign.php';  // signed API requests
require_once __DIR__ . '/../shared/govee_lan.php';
require_once __DIR__ . '/../shared/light_fade.php';

const COMMAND_CHECK_SECONDS = 1.0;
const COMMAND_HOUSEKEEPING_SECONDS = 60;

function runCommandProcessor($config, $log, $brand, $label) {
    $log->logInfoMsg("Starting $label command processor");

    $wake = @stream_socket_server('udp://127.0.0.1:' . COMMAND_WAKE_PORTS[$brand], $errno, $errstr, STREAM_SERVER_BIND);
    if ($wake) {
        stream_set_blocking($wake, false);
    } else {
        $log->logErrorMsg("Wake-up port unavailable ($errstr); checking the queue every 100 ms only");
    }

    $pdo = null;
    $pendingQuery = null;
    $curl = null;
    $lastBatch = 0;

    while (true) {
        try {
            if (!$pdo) {
                $db = $config['db_config'];
                $pdo = new PDO(
                    "mysql:host={$db['host']};dbname={$db['dbname']};charset=utf8mb4",
                    $db['user'],
                    $db['password'],
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
                );
                $pendingQuery = $pdo->prepare("SELECT 1 FROM command_queue WHERE status = 'pending' AND brand = ? LIMIT 1");
            }

            $pendingQuery->execute([$brand]);
            $pending = (bool)$pendingQuery->fetchColumn();
            $pendingQuery->closeCursor();

            if ($pending || microtime(true) - $lastBatch >= COMMAND_HOUSEKEEPING_SECONDS) {
                $lastBatch = microtime(true);
                $curl = $curl ?: curl_init();  // kept open so batches reuse the connection
                curl_setopt_array($curl, [
                    CURLOPT_URL => $config['internal_api_url'] . "process-$brand-commands?max=20",
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 10,
                    CURLOPT_TIMEOUT => 30,
                    CURLOPT_HTTPHEADER => apiSignedHeaders('GET', $config['internal_api_url'] . "process-$brand-commands?max=20", '',
                        ['Content-Type: application/json'])
                ]);
                $response = curl_exec($curl);
                $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);

                if ($httpCode === 200) {
                    $result = json_decode($response, true);
                    if (!empty($result['success']) && $result['processed'] > 0) {
                        $log->logInfoMsg("Processed {$result['processed']} $label commands");
                        homeioPublish('homeio/nudge', 'command');  // pages show the change now (scripts/event_hub.php)
                        continue;  // more may be waiting; check again straight away
                    }
                } else {
                    $log->logErrorMsg("API request failed with code $httpCode: $response");
                    curl_close($curl);
                    $curl = null;
                    sleep(1);
                }
            }

            // Govee lights changing slowly: their next steps are sent from here (shared/light_fade.php)
            $check = COMMAND_CHECK_SECONDS;
            if ($brand === 'govee') {
                $next = goveeFadeTick($pdo, $log);
                if ($next !== null) $check = min($check, $next);
                if ($next === 0) continue;  // one couldn't: its plain command is waiting
            }

            // Sleep until a wake-up arrives or the next check is due
            if ($wake) {
                $read = [$wake];
                $write = $except = null;
                $seconds = (int)$check;  // whole seconds and the rest: microseconds must stay under a million
                if (@stream_select($read, $write, $except, $seconds, (int)(($check - $seconds) * 1000000))) {
                    // Drain every queued wake-up; one queue check covers them all
                    do {
                        $data = @stream_socket_recvfrom($wake, 16);
                    } while ($data !== false && $data !== '');
                }
            } else {
                usleep(100000);  // no wake-ups: check often instead
            }

        } catch (Throwable $e) {
            $log->logErrorMsg("Error processing $label commands: " . $e->getMessage());
            $pdo = null;
            if ($curl) {
                curl_close($curl);
                $curl = null;
            }
            sleep(5);
        }
    }
}
