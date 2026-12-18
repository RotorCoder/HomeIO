<?php
// camera-live.php?id=<camera id>[&quality=main][&register=1]
// Live video from a camera in $config['cameras'], for logged-in users only: an MP4 stream the page plays in
// a <video>. go2rtc (a service on this server, listening on 127.0.0.1:1984 only) reads the camera's RTSP
// stream once and shares it, without re-encoding. The camera's RTSP address, login included, is handed to
// go2rtc here from config.php, so the login never reaches the browser or go2rtc's config file.
require_once __DIR__ . '/shared/camera_viewers.php';
require_once __DIR__ . '/shared/camera_view_log.php';

// From the low-latency relay only (scripts/live_ws_relay.py, on the loopback address): ?end=<token> its stream
// ended; ?relay_started=1 it (re)started, so nothing it relayed before is still being watched
if (in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) && (isset($_GET['end']) || isset($_GET['relay_started']))) {
    header('Content-Type: application/json');
    if (isset($_GET['end'])) cameraViewEnd(authDb(), null, (string)$_GET['end']);
    else cameraViewEndAllRelayed(authDb());
    echo json_encode(['success' => true]);
    exit;
}

// A logged-in user, or a paired dashboard allowed this camera (camera-view.php)
$access = cameraAccessRequire((string)($_GET['id'] ?? ''), true);
$viewer = cameraViewWho($access);  // for Camera Settings > Activity (shared/camera_view_log.php)
session_write_close();  // a stream can run for a long time; don't hold the session lock

$r = include __DIR__ . '/config/config.php';
$config = is_array($r) ? $r : $config;
const GO2RTC = 'http://127.0.0.1:1984';

function liveError($code, $message) {
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

$id = $_GET['id'] ?? '';
$camera = null;
foreach ($config['cameras'] ?? [] as $candidate) {
    if (($candidate['id'] ?? null) === $id) {
        $camera = $candidate;
        break;
    }
}
if (!$camera || !preg_match('/^[a-z0-9-]+$/', $id)) {
    liveError(404, 'Unknown camera');
}
require_once __DIR__ . '/shared/camera_privacy.php';
if (cameraPrivateNow($id)) cameraPrivacyRefuse();  // Camera Settings > Privacy
if (($camera['user'] ?? '') === '' || ($camera['password'] ?? '') === '') {
    liveError(503, 'Camera login not set up in config.php');
}

// A port-9000-only camera has no RTSP of its own; 'rtsp_url' / 'rtsp_sub_url' in config.php can give full RTSP
// addresses instead, e.g. the Neolink bridge on this server (/opt/neolink) that turns its stream into RTSP
if (($camera['type'] ?? '') === 'port9000' && empty($camera['rtsp_url'])) {
    liveError(404, 'This camera has no RTSP, so only snapshots');
}

// ?quality=sub (default): the camera's small H.264 stream, which every browser plays (the grid).
// ?quality=main: the full stream, which on the Driveway camera is H.265 at 7680x2160 (full-size view, only
// in browsers that can play H.265). Reolink paths: h264Preview_01_sub / h264Preview_01_main; config.php can
// override with 'rtsp_sub_path' / 'rtsp_path'.
$quality = ($_GET['quality'] ?? 'sub') === 'main' ? 'main' : 'sub';
$channel = (int)($camera['channel'] ?? 0) + 1;
$path = $quality === 'main'
    ? ($camera['rtsp_path'] ?? sprintf('h264Preview_%02d_main', $channel))
    : ($camera['rtsp_sub_path'] ?? sprintf('h264Preview_%02d_sub', $channel));
$rtsp = sprintf('rtsp://%s:%s@%s:554/%s', rawurlencode($camera['user']), rawurlencode($camera['password']),
    $camera['host'], ltrim($path, '/'));
if (!empty($camera['rtsp_url'])) {  // full addresses given in config.php (main, and optionally sub)
    $rtsp = $quality === 'main' ? $camera['rtsp_url'] : ($camera['rtsp_sub_url'] ?? $camera['rtsp_url']);
}
// The name carries a fingerprint of the address (login included): go2rtc hides the login when it lists streams,
// so the name is what says whether the stream it has is this one. A new password makes a new stream.
$stream = "$id-$quality-" . substr(hash('sha256', $rtsp), 0, 10);

// Register the stream with go2rtc only when it doesn't have it, or has it with another address (e.g. a new
// password). Every viewer then shares the one camera connection. Re-registering on every view replaced the
// stream each time, and a replaced stream kept its own camera connection while an abandoned viewer still held
// it, until the camera ran out of RTSP connections and live video stopped.
$streamList = function () {
    $curl = curl_init(GO2RTC . '/api/streams');
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    $streams = json_decode((string)curl_exec($curl), true);
    curl_close($curl);
    return is_array($streams) ? $streams : null;
};
$streams = $streamList();
if ($streams === null) {
    liveError(502, 'The camera stream service (go2rtc) is not running');
}
if (!array_key_exists($stream, $streams)) {
    // go2rtc also tries to save new streams into its config file and answers 400 when it can't; it can never
    // write there (sandboxed, on purpose: the RTSP address holds the login), so check the stream list instead
    $curl = curl_init(GO2RTC . '/api/streams?' . http_build_query(['name' => $stream, 'src' => $rtsp]));
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    curl_exec($curl);
    curl_close($curl);
    $streams = $streamList();
    if (!is_array($streams) || !array_key_exists($stream, $streams)) {
        liveError(502, 'The camera stream service (go2rtc) is not running');
    }
}

// ?register=1: only make sure go2rtc has the stream and say its name, for the low-latency live view
// (scripts/live_ws_relay.py asks this with the viewer's login cookie, then relays go2rtc's WebSocket stream)
if (!empty($_GET['register'])) {
    $view = cameraViewStart(authDb(), $viewer, $id, $quality, 'live');  // the relay ends it with the token
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['success' => true, 'stream' => $stream, 'view_token' => $view['token']]);
    exit;
}

// Pass the stream through as it arrives, until the viewer leaves
set_time_limit(0);
// Keep running when the viewer leaves: the write callback sees connection_aborted() and ends the transfer, so the
// connection to go2rtc is closed below. Letting PHP abort mid-transfer instead (ignore_user_abort(false)) skipped
// that cleanup: the Apache process kept the go2rtc connection open, go2rtc kept a viewer that no longer read,
// and those piled up until the camera's shared stream stalled for everyone.
ignore_user_abort(true);
if (function_exists('apache_setenv')) {
    apache_setenv('no-gzip', '1');  // compressing would hold video back in a buffer
}
while (ob_get_level() > 0) {
    ob_end_flush();
}

$started = false;
// Camera Settings > Activity: watched from now until this script ends (the viewer left, or the stream stopped)
$view = cameraViewStart(authDb(), $viewer, $id, $quality, 'mp4');
register_shutdown_function(fn() => cameraViewEnd(authDb(), $view['id']));
$curl = curl_init(GO2RTC . '/api/stream.mp4?' . http_build_query(['src' => $stream]));
curl_setopt_array($curl, [
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 0,
    CURLOPT_LOW_SPEED_LIMIT => 1,
    CURLOPT_LOW_SPEED_TIME => 20,  // no video for 20 seconds: the camera stopped sending
    CURLOPT_HEADERFUNCTION => function ($curl, $header) {
        return strlen($header);
    },
    CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use (&$started) {
        if (!$started) {
            if (curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
                return -1;
            }
            $started = true;
            header('Content-Type: video/mp4');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            header('X-Accel-Buffering: no');
        }
        echo $chunk;
        flush();
        return connection_aborted() ? -1 : strlen($chunk);  // viewer gone: stop reading the camera
    },
]);
curl_exec($curl);
curl_close($curl);

if (!$started) {
    liveError(502, 'The camera did not send video (check the RTSP login, or rtsp_path for an H.265 camera)');
}
