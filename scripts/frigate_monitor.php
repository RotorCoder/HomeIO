<?php
// frigate_monitor.php - Camera alerts from Frigate (Docker, /opt/frigate). Runs as frigate-monitor.service.
//
// Frigate publishes each object it tracks on MQTT (frigate/events: new, update, end). Once an object is confirmed
// (false_positive false) on a camera whose alert settings include its kind (Configuration > Notifications > Camera
// alerts; settings.camera_alerts, shared/notify.php cameraAlertSettings), one alert goes to everyone with Cameras
// ticked, with the snapshot attached; tapping it opens HomeIO. The same camera and kind then stays quiet for the
// cooldown, so someone walking about doesn't send a stream of alerts. Each object alerts at most once.

require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/notify.php';

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

const MQTT_HOST = '127.0.0.1';
const TOPIC = 'frigate/events';
const HOMEIO_URL = 'https://rotorcoder.com/homeio/';
const LABELS = ['person' => 'Person', 'car' => 'Car', 'dog' => 'Dog', 'cat' => 'Cat'];
const EMOJI = ['person' => 'bust_in_silhouette', 'car' => 'red_car', 'dog' => 'dog', 'cat' => 'cat'];

$frigate = rtrim($config['frigate_url'] ?? 'http://127.0.0.1:5000', '/');
$alerted = [];   // object id => when, so each object alerts once
$lastAlert = []; // "camera|label" => when, for the cooldown
$settings = null;
$settingsAt = 0;

// HomeIO's name for a Frigate camera (config.php 'frigate' => '<name>'), for the alert's title
function cameraName($config, $frigateName) {
    foreach ($config['cameras'] ?? [] as $camera) {
        if (($camera['frigate'] ?? null) === $frigateName) return $camera['name'] ?? $frigateName;
    }
    return ucfirst($frigateName);
}

function snapshot($frigate, $id) {
    $curl = curl_init("$frigate/api/events/" . rawurlencode($id) . '/snapshot.jpg?bbox=1&height=720&quality=80');
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10]);
    $jpeg = curl_exec($curl);
    $ok = curl_getinfo($curl, CURLINFO_HTTP_CODE) === 200 && is_string($jpeg) && strncmp($jpeg, "\xFF\xD8", 2) === 0;
    curl_close($curl);
    return $ok ? $jpeg : null;
}

function handleEvent($payload) {
    global $config, $log, $frigate, $alerted, $lastAlert, $settings, $settingsAt;
    $event = json_decode($payload, true);
    $after = $event['after'] ?? null;
    if (!is_array($after) || !in_array($event['type'] ?? '', ['new', 'update'], true)) return;
    $id = (string)($after['id'] ?? '');
    $camera = (string)($after['camera'] ?? '');
    $label = (string)($after['label'] ?? '');
    if ($id === '' || isset($alerted[$id]) || ($after['false_positive'] ?? true) !== false) return;  // not confirmed yet

    if (!$settings || time() - $settingsAt > 30) {  // settings changes apply within half a minute
        $settings = cameraAlertSettings(notifyPdo());
        $settingsAt = time();
    }
    if (!in_array($label, (array)($settings['cameras'][$camera] ?? []), true)) return;
    $alerted[$id] = time();
    $key = "$camera|$label";
    if (isset($lastAlert[$key]) && time() - $lastAlert[$key] < $settings['cooldown_minutes'] * 60) return;
    if (!notifyConfigured('cameras')) return;
    $lastAlert[$key] = time();

    $what = LABELS[$label] ?? ucfirst($label);
    $where = cameraName($config, $camera);
    $zones = array_filter((array)($after['current_zones'] ?? []));
    $message = "$what seen on the $where camera" . ($zones ? ' (' . implode(', ', $zones) . ')' : '') . ' at ' . date('g:i A') . '.';
    $sent = sendNotification("$what on the $where", $message, 4, [EMOJI[$label] ?? 'eyes'], 'cameras', null,
        snapshot($frigate, $id), HOMEIO_URL);
    $log->logInfoMsg(($sent ? 'Alert sent' : 'Alert failed') . ": $what on $camera ($id)");
}

$log->logInfoMsg("Starting Frigate monitor");

while (true) {
    $cmd = sprintf('exec mosquitto_sub -h %s -k 30 -t %s', escapeshellarg(MQTT_HOST), escapeshellarg(TOPIC));
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        $log->logErrorMsg("Could not start mosquitto_sub");
        sleep(5);
        continue;
    }
    $log->logInfoMsg("Subscribed to " . TOPIC);
    $startedAt = time();
    while (($line = fgets($pipes[1])) !== false) {  // one event (single-line JSON) per line
        try {
            handleEvent(trim($line));
        } catch (Throwable $e) {
            $log->logErrorMsg("Handling event: " . $e->getMessage());
        }
        // forget objects and cooldowns from over an hour ago
        if (count($alerted) > 500) $alerted = array_filter($alerted, fn($t) => $t > time() - 3600);
    }
    $err = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $log->logInfoMsg("mosquitto_sub exited ($code)" . ($err !== '' ? ": $err" : '') . "; reconnecting");
    sleep(time() - $startedAt > 30 ? 1 : 5);
}
