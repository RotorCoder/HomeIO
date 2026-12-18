<?php
// frigate.php: the cameras' Frigate footage for HomeIO's Footage viewer (js/frigate.js), through HomeIO's login.
// Frigate (Docker, /opt/frigate) answers on 127.0.0.1:5000 without a login, so only this server reaches it; this
// passes on a fixed set of read-only requests for cameras in config.php that have 'frigate' => '<its Frigate name>'.
//   ?action=events&camera=<id>[&before=<unix>][&label=person]  -> JSON: detected events, newest first
//   ?action=thumb&id=<event>      -> the event's thumbnail (JPEG)
//   ?action=snapshot&id=<event>   -> the event's best picture, with its box (JPEG); &download=1 saves it
//   ?action=clip&id=<event>       -> the event's video clip (MP4)
//   ?action=days&camera=<id>      -> JSON: days and hours with recordings (local time), with motion and event counts
//   ?action=segments&camera=<id>&after=<unix>&before=<unix> -> JSON: stretches of recorded footage in that window
//   ?action=range&camera=<id>&start=<unix>&end=<unix>  -> MP4 of that stretch (at most 30 minutes)
require_once __DIR__ . '/auth.php';
authRequireAllCameras(authRequireApi());  // footage of every camera: not for a user limited to some rooms or cameras
session_write_close();

$r = include __DIR__ . '/config/config.php';
$config = is_array($r) ? $r : $config;
$frigate = rtrim($config['frigate_url'] ?? 'http://127.0.0.1:5000', '/');

function frigateFail($code, $message) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

// The camera asked for, by HomeIO id, and its name in Frigate
function frigateCamera($config, $id) {
    foreach ($config['cameras'] ?? [] as $camera) {
        if (($camera['id'] ?? null) === $id && !empty($camera['frigate'])) return (string)$camera['frigate'];
    }
    frigateFail(404, 'This camera has no Frigate footage');
}

function frigateJson($url) {
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 20]);
    $body = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($code !== 200) frigateFail(502, 'Frigate is not answering');
    $data = json_decode($body, true);
    if ($data === null) frigateFail(502, 'Frigate gave an unexpected answer');
    return $data;
}

function frigateReply($data) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['success' => true] + $data);
    exit;
}

// Pictures and video are passed on as they arrive (with Range for seeking in a video), never held in memory
function frigateStream($url, $cache, $downloadName = null) {
    set_time_limit(0);
    while (ob_get_level()) ob_end_clean();
    $headers = [];
    if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=\d*-\d*$/', $_SERVER['HTTP_RANGE'])) {
        $headers[] = 'Range: ' . $_SERVER['HTTP_RANGE'];
    }
    $started = false;
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$started, $cache, $downloadName) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) {
                http_response_code((int)$m[1]);
            } elseif (preg_match('/^(Content-Type|Content-Length|Content-Range|Accept-Ranges):/i', $line)) {
                header(trim($line));
            } elseif (trim($line) === '' && !$started) {
                $started = true;
                header("Cache-Control: $cache");
                if ($downloadName) header("Content-Disposition: attachment; filename=\"$downloadName\"");
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => function ($curl, $chunk) {
            echo $chunk;
            flush();
            return connection_aborted() ? 0 : strlen($chunk);
        },
    ]);
    curl_exec($curl);
    if (!$started && curl_errno($curl)) frigateFail(502, 'Frigate is not answering');
    curl_close($curl);
    exit;
}

$action = $_GET['action'] ?? '';
$id = $_GET['id'] ?? '';
$validEvent = fn($id) => preg_match('/^[0-9.]+-[a-z0-9]+$/', $id);
$unix = fn($name) => isset($_GET[$name]) && is_numeric($_GET[$name]) ? (float)$_GET[$name] : null;

switch ($action) {
    case 'events':
        $camera = frigateCamera($config, $_GET['camera'] ?? '');
        $query = ['cameras' => $camera, 'limit' => 60, 'include_thumbnails' => 0];
        if ($unix('before') !== null) $query['before'] = $unix('before');
        if (!empty($_GET['label']) && preg_match('/^[a-z_]+$/', $_GET['label'])) $query['labels'] = $_GET['label'];
        $events = frigateJson("$frigate/api/events?" . http_build_query($query));
        frigateReply(['events' => array_map(fn($e) => [
            'id' => $e['id'], 'label' => $e['label'], 'sub_label' => is_array($e['sub_label'] ?? null) ? $e['sub_label'][0] : ($e['sub_label'] ?? null),
            'start' => $e['start_time'], 'end' => $e['end_time'], 'score' => $e['data']['top_score'] ?? $e['top_score'] ?? null,
            'has_clip' => (bool)($e['has_clip'] ?? false), 'has_snapshot' => (bool)($e['has_snapshot'] ?? false),
            'zones' => $e['zones'] ?? []
        ], $events)]);

    case 'thumb':
        if (!$validEvent($id)) frigateFail(400, 'Bad event');
        frigateStream("$frigate/api/events/$id/thumbnail.jpg", 'private, max-age=86400');

    case 'snapshot':
        if (!$validEvent($id)) frigateFail(400, 'Bad event');
        frigateStream("$frigate/api/events/$id/snapshot.jpg?bbox=1", 'private, max-age=86400',
            !empty($_GET['download']) ? "event-$id.jpg" : null);

    case 'clip':
        if (!$validEvent($id)) frigateFail(400, 'Bad event');
        frigateStream("$frigate/api/events/$id/clip.mp4", 'private, max-age=3600',
            !empty($_GET['download']) ? "event-$id.mp4" : null);

    case 'days':
        $camera = frigateCamera($config, $_GET['camera'] ?? '');
        $summary = frigateJson("$frigate/api/$camera/recordings/summary?" . http_build_query(['timezone' => date_default_timezone_get()]));
        frigateReply(['days' => $summary]);

    case 'segments':
        $camera = frigateCamera($config, $_GET['camera'] ?? '');
        $after = $unix('after');
        $before = $unix('before');
        if ($after === null || $before === null || $before <= $after || $before - $after > 86400) frigateFail(400, 'Bad time window');
        $recordings = frigateJson("$frigate/api/$camera/recordings?" . http_build_query(['after' => $after, 'before' => $before]));
        // 10-second segments joined into stretches (a gap of over 15 s starts a new one), with their motion and objects
        usort($recordings, fn($a, $b) => $a['start_time'] <=> $b['start_time']);
        $stretches = [];
        foreach ($recordings as $seg) {
            $last = count($stretches) - 1;
            if ($last >= 0 && $seg['start_time'] - $stretches[$last]['end'] <= 15) {
                $stretches[$last]['end'] = max($stretches[$last]['end'], $seg['end_time']);
                $stretches[$last]['motion'] += (int)($seg['motion'] ?? 0);
                $stretches[$last]['objects'] += (int)($seg['objects'] ?? 0);
            } else {
                $stretches[] = ['start' => $seg['start_time'], 'end' => $seg['end_time'],
                                'motion' => (int)($seg['motion'] ?? 0), 'objects' => (int)($seg['objects'] ?? 0)];
            }
        }
        frigateReply(['stretches' => $stretches]);

    case 'range':
        $camera = frigateCamera($config, $_GET['camera'] ?? '');
        $start = $unix('start');
        $end = $unix('end');
        if ($start === null || $end === null || $end <= $start || $end - $start > 1800) frigateFail(400, 'Bad time range (30 minutes at most)');
        frigateStream(sprintf('%s/api/%s/start/%d/end/%d/clip.mp4', $frigate, rawurlencode($camera), floor($start), ceil($end)),
            'private, max-age=3600', !empty($_GET['download']) ? "$camera-" . date('Ymd-His', (int)$start) . '.mp4' : null);

    default:
        frigateFail(400, 'Unknown action');
}
