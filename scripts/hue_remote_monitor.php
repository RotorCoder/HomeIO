<?php
// hue_remote_monitor.php - Listens to the Hue Bridge event stream for remote (dimmer switch)
// button presses and queues them in remote_buttons, where ble_remote_monitor.php runs the
// mapped action exactly as it does for the Govee Bluetooth remotes.
// A short press of button N is queued as button N; holding it is queued once as N + HOLD_OFFSET.

require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/command_wake.php';
require_once __DIR__ . '/../shared/activity.php';
require_once __DIR__ . '/../shared/hue_sensors.php';
require_once __DIR__ . '/../shared/device_commands.php';   // motion automations, run as motion starts
require_once __DIR__ . '/../shared/schedules.php';
require_once __DIR__ . '/../shared/climate.php';
require_once __DIR__ . '/../shared/mqtt.php';

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

function getDatabaseConnection($config) {
    return new PDO(
        "mysql:host={$config['db_config']['host']};dbname={$config['db_config']['dbname']};charset=utf8mb4",
        $config['db_config']['user'],
        $config['db_config']['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

function hueGet($config, $resource) {
    $curl = curl_init("https://{$config['hue_bridge_ip']}/clip/v2/resource/$resource");
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_SSL_VERIFYPEER => 0,
        CURLOPT_HTTPHEADER => ['hue-application-key: ' . $config['hue_api_key']]
    ]);
    $body = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($code !== 200) {
        throw new Exception("Bridge request for $resource failed with code $code");
    }
    return json_decode($body, true)['data'] ?? [];
}

// Map each button service id to its remote's name and button number (1-4 on a dimmer switch).
// The remote's Hue name is used as remote_name (max 20 chars, the mappings column size).
function loadButtonMap($config) {
    $deviceNames = [];
    foreach (hueGet($config, 'device') as $device) {
        $deviceNames[$device['id']] = substr($device['metadata']['name'] ?? 'Hue remote', 0, 20);
    }
    $map = [];
    foreach (hueGet($config, 'button') as $button) {
        $owner = $button['owner']['rid'] ?? null;
        if ($owner && isset($deviceNames[$owner])) {
            $map[$button['id']] = [
                'remote' => $deviceNames[$owner],
                'number' => (int)($button['metadata']['control_id'] ?? 0)
            ];
        }
    }
    return $map;
}

const HOLD_OFFSET = 10;

$buttonMap = [];
$pdo = null;
$buffer = '';

// Queue one press for ble_remote_monitor.php to act on
function queuePress($remote, $number, $event) {
    global $pdo, $config, $log;
    for ($attempt = 0; $attempt < 2; $attempt++) {
        try {
            if (!$pdo) {
                $pdo = getDatabaseConnection($config);
            }
            $pdo->prepare("
                INSERT INTO remote_buttons (remote_name, button_number, status, raw_data)
                VALUES (?, ?, 'received', ?)
            ")->execute([$remote, $number, 'hue:' . $event]);
            homeioPublish('homeio/remote');  // ble_remote_monitor.php runs it now
            $log->logInfoMsg("Queued $remote button $number ($event)");
            return;
        } catch (PDOException $e) {
            $pdo = null; // reconnect and retry once
            if ($attempt === 1) {
                $log->logErrorMsg("Failed to queue $remote button $number: " . $e->getMessage());
            }
        }
    }
}

function handleEvents($json) {
    global $buttonMap, $config, $log;
    $events = json_decode($json, true);
    if (!is_array($events)) return;

    foreach ($events as $event) {
        foreach ($event['data'] ?? [] as $item) {
            if (in_array($item['type'] ?? '', ['motion', 'temperature', 'light_level'], true)) {
                // A Hue motion sensor's reading (shared/hue_sensors.php)
                global $pdo;
                try {
                    if (!$pdo) $pdo = getDatabaseConnection($config);
                    hueSensorEvent($pdo, $item);
                } catch (Throwable $e) {
                    $pdo = null;
                    $log->logErrorMsg("Hue sensor event: " . $e->getMessage());
                }
                continue;
            }
            if (($item['type'] ?? '') !== 'button') continue;

            // short_release = a tap; long_press fires once when a hold is recognised.
            // initial_press, repeat and long_release are ignored.
            $action = $item['button']['button_report']['event'] ?? $item['button']['last_event'] ?? null;
            // Timing (to see where a press's delay goes): when the bridge says it happened, and when it got here
            $log->logInfoMsg(sprintf("Button event %s: bridge %s, received %s", $action,
                $item['button']['button_report']['updated'] ?? '?', DateTime::createFromFormat('U.u', sprintf('%.6F', microtime(true)))
                    ->setTimezone(new DateTimeZone('UTC'))->format('H:i:s.v') . 'Z'));
            if ($action !== 'short_release' && $action !== 'long_press') continue;

            if (!isset($buttonMap[$item['id']])) {
                // A remote paired since we started: refresh the map once
                try {
                    $buttonMap = loadButtonMap($config);
                } catch (Exception $e) {
                    $log->logErrorMsg($e->getMessage());
                }
            }
            if (isset($buttonMap[$item['id']])) {
                $button = $buttonMap[$item['id']];
                $number = $button['number'] + ($action === 'long_press' ? HOLD_OFFSET : 0);
                queuePress($button['remote'], $number, $action);
            }
        }
    }
}

$log->logInfoMsg("Starting Hue remote monitor");

while (true) {
    try {
        $buttonMap = loadButtonMap($config);
        $log->logInfoMsg("Watching " . count($buttonMap) . " Hue remote buttons");

        $buffer = '';
        $connectedAt = time();
        $curl = curl_init("https://{$config['hue_bridge_ip']}/eventstream/clip/v2");
        curl_setopt_array($curl, [
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 0,
            // The bridge sends nothing while no one presses a button, so silence isn't a dead connection (treating
            // 5 quiet minutes as one reconnected every 5 minutes, missing presses in each gap). TCP keepalive finds
            // a truly broken one instead: probed after a minute idle, given up after about 4 more minutes unanswered.
            CURLOPT_TCP_KEEPALIVE => 1,
            CURLOPT_TCP_KEEPIDLE => 60,
            CURLOPT_TCP_KEEPINTVL => 30,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_SSL_VERIFYPEER => 0,
            CURLOPT_HTTPHEADER => [
                'hue-application-key: ' . $config['hue_api_key'],
                'Accept: text/event-stream'
            ],
            CURLOPT_WRITEFUNCTION => function ($curl, $chunk) {
                global $buffer;
                $buffer .= str_replace("\r\n", "\n", $chunk);
                // Server-sent events are separated by a blank line
                while (($end = strpos($buffer, "\n\n")) !== false) {
                    $message = substr($buffer, 0, $end);
                    $buffer = substr($buffer, $end + 2);
                    $data = '';
                    foreach (explode("\n", $message) as $line) {
                        if (strncmp($line, 'data:', 5) === 0) {
                            $data .= ltrim(substr($line, 5));
                        }
                    }
                    if ($data !== '') {
                        handleEvents($data);
                    }
                }
                return strlen($chunk);
            }
        ]);
        curl_exec($curl);
        $error = curl_error($curl);
        curl_close($curl);
        $log->logInfoMsg("Event stream ended" . ($error ? ": $error" : '') . "; reconnecting");
        // A connection that ran a while just dropped: straight back (presses are missed while it's down). One that
        // failed at once (the bridge restarting, say): wait a little before trying again.
        sleep(time() - $connectedAt > 30 ? 1 : 5);
        continue;
    } catch (Exception $e) {
        $log->logErrorMsg("Hue remote monitor error: " . $e->getMessage());
    }
    sleep(5);
}
