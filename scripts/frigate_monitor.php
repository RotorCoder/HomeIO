<?php
// frigate_monitor.php - Camera alerts from Frigate (Docker, /opt/frigate). Runs as frigate-monitor.service.
//
// One alert per visit: Frigate groups everything seen on a camera in one stretch (a car pulling in, someone getting
// out, the car leaving) into a review item, published on MQTT (frigate/reviews: new, update, end). When a visit
// includes a kind of object chosen for that camera (Configuration > Notifications > Camera alerts;
// settings.camera_alerts, shared/notify.php cameraAlertSettings), one alert goes to everyone with Cameras ticked,
// e.g. "Car and person on the Driveway", with a picture; tapping it opens HomeIO. It waits VISIT_GRACE_SECONDS after
// the visit starts so what arrives together is told together, and the camera then stays quiet for the cooldown.

require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/notify.php';
require_once __DIR__ . '/../shared/mqtt.php';

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

const MQTT_HOST = '127.0.0.1';
const TOPIC = 'frigate/reviews';
const HOMEIO_URL = 'https://rotorcoder.com/homeio/';
const VISIT_GRACE_SECONDS = 6;
const LABELS = ['person' => 'person', 'car' => 'car', 'dog' => 'dog', 'cat' => 'cat'];
const EMOJI = ['person' => 'bust_in_silhouette', 'car' => 'red_car', 'dog' => 'dog', 'cat' => 'cat'];
const ORDER = ['car', 'person', 'dog', 'cat'];  // how a visit's objects are listed

$frigate = rtrim($config['frigate_url'] ?? 'http://127.0.0.1:5000', '/');
$pending = [];    // review id => ['camera', 'since', 'objects' => [...], 'detections' => [...], 'ended']
$alerted = [];    // review id => when
$lastAlert = [];  // camera => when, for the cooldown
$settings = null;
$settingsAt = 0;

function alertSettings() {
    global $settings, $settingsAt;
    if (!$settings || time() - $settingsAt > 30) {  // changes apply within half a minute
        $settings = cameraAlertSettings(notifyPdo());
        $settingsAt = time();
    }
    return $settings;
}

// The HomeIO camera watched by this Frigate camera (its config.php entry), or null
function homeioCamera($config, $frigateName) {
    foreach ($config['cameras'] ?? [] as $camera) {
        if (($camera['frigate'] ?? null) === $frigateName) return $camera;
    }
    return null;
}

function cameraName($config, $frigateName) {
    foreach ($config['cameras'] ?? [] as $camera) {
        if (($camera['frigate'] ?? null) === $frigateName) return $camera['name'] ?? $frigateName;
    }
    return ucfirst($frigateName);
}

// "Car and person", "Person", "Car, person and dog"
function objectList(array $labels) {
    usort($labels, fn($a, $b) => array_search($a, ORDER) <=> array_search($b, ORDER));
    $words = array_map(fn($l) => LABELS[$l] ?? $l, $labels);
    $text = count($words) > 1 ? implode(', ', array_slice($words, 0, -1)) . ' and ' . end($words) : $words[0];
    return ucfirst($text);
}

function fetchJpeg($url) {
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10]);
    $jpeg = curl_exec($curl);
    $ok = curl_getinfo($curl, CURLINFO_HTTP_CODE) === 200 && is_string($jpeg) && strncmp($jpeg, "\xFF\xD8", 2) === 0;
    curl_close($curl);
    return $ok ? $jpeg : null;
}

// The visit's best picture: the snapshot of its most telling object (a person before a car), with its box
function visitPicture($frigate, array $detections) {
    $best = null;
    foreach ($detections as $id) {
        $event = json_decode((string)@file_get_contents("$frigate/api/events/" . rawurlencode($id)), true);
        if (!$event || empty($event['has_snapshot'])) continue;
        $rank = array_search($event['label'] ?? '', ['person', 'car', 'dog', 'cat']);
        if ($best === null || ($rank !== false && $rank < $best[0])) $best = [$rank === false ? 9 : $rank, $id];
    }
    return $best ? fetchJpeg("$frigate/api/events/" . rawurlencode($best[1]) . '/snapshot.jpg?bbox=1&height=720&quality=80') : null;
}

function handleReview($payload) {
    global $pending, $alerted;
    $review = json_decode($payload, true);
    $after = $review['after'] ?? null;
    if (!is_array($after)) return;
    $id = (string)($after['id'] ?? '');
    if ($id === '' || isset($alerted[$id])) return;
    $camera = (string)($after['camera'] ?? '');
    $wanted = (array)(alertSettings()['cameras'][$camera] ?? []);
    $objects = array_values(array_intersect((array)($after['data']['objects'] ?? []), $wanted));
    if (!$objects && !isset($pending[$id])) return;
    $entry = $pending[$id] ?? ['camera' => $camera, 'since' => time(), 'objects' => [], 'detections' => [], 'ended' => false];
    $before = $entry['objects'];
    $entry['objects'] = array_values(array_unique(array_merge($entry['objects'], $objects)));
    // Open pages show it at once (a banner, js/cameras.js), as soon as something alert-worthy is seen and again if
    // more turns up; unlike phone alerts there's no grace period or cooldown. Not while the camera is snoozed.
    if ($entry['objects'] && array_diff($entry['objects'], $before) && !isset(cameraSnoozes(notifyPdo())[$camera])) {
        global $config;
        homeioPublish('homeio/live/detection', json_encode(['camera' => homeioCamera($config, $camera)['id'] ?? null,
            'text' => objectList($entry['objects']) . ' on the ' . cameraName($config, $camera),
            'objects' => $entry['objects']]));
    }
    $entry['detections'] = array_values(array_unique(array_merge($entry['detections'], (array)($after['data']['detections'] ?? []))));
    if (($review['type'] ?? '') === 'end') $entry['ended'] = true;
    $pending[$id] = $entry;
}

// Visits past their grace period (or already over) are told, once each
function sendDue() {
    global $config, $log, $frigate, $pending, $alerted, $lastAlert;
    foreach ($pending as $id => $visit) {
        if (!$visit['ended'] && time() - $visit['since'] < VISIT_GRACE_SECONDS) continue;
        unset($pending[$id]);
        $alerted[$id] = time();
        if (!$visit['objects']) continue;
        $camera = $visit['camera'];
        $cooldown = alertSettings()['cooldown_minutes'] * 60;
        if (isset($lastAlert[$camera]) && time() - $lastAlert[$camera] < $cooldown) continue;
        if (isset(cameraSnoozes(notifyPdo())[$camera])) continue;  // snoozed (asked each time, so it applies at once)
        if (!notifyConfigured('cameras')) continue;
        $lastAlert[$camera] = time();
        $what = objectList($visit['objects']);
        $where = cameraName($config, $camera);
        $sent = sendNotification("$what on the $where", "$what seen on the $where camera at " . date('g:i A', $visit['since']) . '.',
            4, [EMOJI[$visit['objects'][0]] ?? 'eyes'], 'cameras', null, visitPicture($frigate, $visit['detections']), HOMEIO_URL,
            ['http, Snooze 4 h, ' . cameraSnoozeUrl(notifyPdo(), $camera, 4, HOMEIO_URL) . ', method=POST, clear=true']);
        $log->logInfoMsg(($sent ? 'Alert sent' : 'Alert failed') . ": $what on $camera ($id)");
    }
    if (count($alerted) > 500) $alerted = array_filter($alerted, fn($t) => $t > time() - 3600);
}

$log->logInfoMsg("Starting Frigate monitor");

while (true) {
    // Signed in as HomeIO (shared/mqtt.php homeioMqttCliEnv: the login comes from a file, not the command line)
    $cmd = sprintf('exec env ' . homeioMqttCliEnv() . 'mosquitto_sub -h %s -k 30 -t %s', escapeshellarg(MQTT_HOST), escapeshellarg(TOPIC));
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        $log->logErrorMsg("Could not start mosquitto_sub");
        sleep(5);
        continue;
    }
    $log->logInfoMsg("Subscribed to " . TOPIC);
    stream_set_blocking($pipes[1], false);
    $startedAt = time();
    $buffer = '';
    while (true) {
        $read = [$pipes[1]];
        $write = $except = null;
        $ready = @stream_select($read, $write, $except, 1);  // wakes each second to send visits that are due
        if ($ready === false) break;
        if ($ready > 0) {
            $chunk = fread($pipes[1], 65536);
            if (($chunk === '' || $chunk === false) && feof($pipes[1])) break;
            $buffer .= (string)$chunk;
            while (($nl = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $nl));
                $buffer = substr($buffer, $nl + 1);
                try {
                    if ($line !== '') handleReview($line);
                } catch (Throwable $e) {
                    $log->logErrorMsg("Handling review: " . $e->getMessage());
                }
            }
        }
        try {
            sendDue();
        } catch (Throwable $e) {
            $log->logErrorMsg("Sending alerts: " . $e->getMessage());
        }
    }
    $err = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $log->logInfoMsg("mosquitto_sub exited ($code)" . ($err !== '' ? ": $err" : '') . "; reconnecting");
    sleep(time() - $startedAt > 30 ? 1 : 5);
}
