<?php
// camera-snapshot.php?id=<camera id>[&size=small]
// A fresh JPEG from a Reolink camera in $config['cameras'], for logged-in users only. The camera is asked
// from the server (its Snap API over HTTPS), so the camera login never reaches the browser and the
// Cameras page works away from home without the camera being reachable from outside.
require_once __DIR__ . '/shared/camera_viewers.php';
// A logged-in user, or a paired dashboard allowed this camera (camera-view.php)
cameraAccessRequire((string)($_GET['id'] ?? ''), true);
session_write_close();  // don't hold the session lock while waiting on the camera

$r = include __DIR__ . '/config/config.php';
$config = is_array($r) ? $r : $config;

function cameraError($code, $message) {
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
if (!$camera) {
    cameraError(404, 'Unknown camera');
}
require_once __DIR__ . '/shared/camera_privacy.php';
if (cameraPrivateNow($id)) cameraPrivacyRefuse();  // Camera Settings > Privacy
if (($camera['user'] ?? '') === '' || ($camera['password'] ?? '') === '') {
    cameraError(503, 'Camera login not set up in config.php');
}

// Cameras with only Reolink's port 9000 ('type' => 'port9000', e.g. the E1): homeio-reolink.service on this
// server (scripts/reolink_snapshot_service.py) takes the picture
if (($camera['type'] ?? '') === 'port9000') {
    $curl = curl_init('http://127.0.0.1:1985/snapshot');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_POSTFIELDS => json_encode(['host' => $camera['host'], 'user' => $camera['user'],
            'password' => $camera['password'], 'channel' => (int)($camera['channel'] ?? 0)]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($body === false) {
        cameraError(502, 'The camera snapshot service (homeio-reolink) is not running');
    }
    if ($status !== 200 || strncmp($body, "\xFF\xD8", 2) !== 0) {
        cameraError(502, json_decode($body, true)['error'] ?? 'Camera refused the snapshot');
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . strlen($body));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $body;
    exit;
}

function cameraRequest($camera, $query, $json = null) {
    $curl = curl_init('https://' . $camera['host'] . '/cgi-bin/api.cgi?' . http_build_query($query));
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,  // cameras use a self-signed certificate; this is only on the LAN
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);
    if ($json !== null) {
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($json),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
    }
    $body = curl_exec($curl);
    $error = curl_error($curl);
    curl_close($curl);
    if ($body === false) {
        cameraError(504, 'Camera did not answer' . ($error ? ": $error" : ''));
    }
    return $body;
}

// This firmware refuses a login in the Snap URL, so log in for a token (valid an hour) and reuse it. It is
// kept in Apache's private temp folder, readable by HomeIO only. A failed login is never retried, because
// the camera locks the account after 10 failures.
$tokenFile = sys_get_temp_dir() . '/homeio-camera-' . $id . '.token';
function cameraToken($camera, $tokenFile, $fresh = false) {
    if (!$fresh && is_file($tokenFile)) {
        $saved = json_decode((string)file_get_contents($tokenFile), true);
        if (($saved['expires'] ?? 0) > time()) {
            return $saved['token'];
        }
    }
    $reply = json_decode(cameraRequest($camera, ['cmd' => 'Login'], [[
        'cmd' => 'Login',
        'param' => ['User' => ['Version' => '0', 'userName' => $camera['user'], 'password' => $camera['password']]]
    ]]), true)[0] ?? [];
    if (($reply['code'] ?? 1) !== 0 || empty($reply['value']['Token']['name'])) {
        @unlink($tokenFile);
        $left = $reply['error']['auth_warning_info']['remain_times'] ?? null;
        cameraError(502, 'Camera login failed' . ($left !== null ? " ($left tries left before it locks)" : '')
            . '; check the login in config.php');
    }
    $token = $reply['value']['Token']['name'];
    $lease = (int)($reply['value']['Token']['leaseTime'] ?? 3600);
    $old = umask(0077);
    file_put_contents($tokenFile, json_encode(['token' => $token, 'expires' => time() + max(60, $lease - 120)]));
    umask($old);
    return $token;
}

$params = [
    'cmd' => 'Snap',
    'channel' => (int)($camera['channel'] ?? 0),
    'rs' => bin2hex(random_bytes(6)),  // Reolink wants a random value per request (no cached picture)
];
// A smaller picture for the page: the Driveway camera's full picture is 7680x2160 (about 3.6 MB). It keeps
// its own shape, so small comes back 2560x720 (about 430 KB); it ignores larger requests and sends full size.
$sizes = ['small' => [1280, 720], 'card' => [640, 480]];  // card (rooms): 1536x432, about 150 KB
if (isset($sizes[$_GET['size'] ?? ''])) {
    [$params['width'], $params['height']] = $sizes[$_GET['size']];
}

$body = cameraRequest($camera, $params + ['token' => cameraToken($camera, $tokenFile)]);
if (strncmp($body, "\xFF\xD8", 2) !== 0 && is_array(json_decode($body, true))
    && (!is_file($tokenFile) || time() - filemtime($tokenFile) > 60)) {  // at most one new login a minute
    // The camera refused the saved token: it drops tokens early (restarts, too many sessions) and says so in more
    // than one way (-6, -10, -11, and -104 "err check num", which kept every snapshot failing until the token
    // expired). Log in again, at most once a minute (each login takes one of the camera's few sessions); a login
    // it rejects is never retried (cameraToken).
    $body = cameraRequest($camera, $params + ['token' => cameraToken($camera, $tokenFile, true)]);
}
// A JPEG starts with FF D8; anything else is the camera's JSON error
if (strncmp($body, "\xFF\xD8", 2) !== 0) {
    $detail = json_decode($body, true)[0]['error']['detail'] ?? null;
    cameraError(502, 'Camera refused the snapshot' . ($detail ? ": $detail" : ''));
}

header('Content-Type: image/jpeg');
header('Content-Length: ' . strlen($body));
header('Cache-Control: no-store');  // always a new picture
header('X-Content-Type-Options: nosniff');
echo $body;
