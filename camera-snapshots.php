<?php
// camera-snapshots.php: the snapshots scripts/camera_snapshot_capture.py saves every few seconds from cameras with
// 'capture' in config.php, at <camera_recordings_path>/snapshots/<id>/<YYYY-MM-DD>/<HH>/<HHMMSS>.jpg.
//   ?id=<camera>                                 -> JSON: the days, each with how many snapshots in each hour
//   ?id=<camera>&day=<YYYY-MM-DD>&hour=<HH>      -> JSON: that hour's snapshot times (HHMMSS), in order
//   ?id=<camera>&day=...&hour=...&frame=<HHMMSS> -> that snapshot (JPEG); &download=1 saves it
// Continuous capture names snapshots <HHMMSS>_<milliseconds> (several can fall in one second); both forms work.
//   ?id=<camera>&latest=1                        -> the newest picture: the full-size latest.jpg a camera captured
//                                                   from its RTSP stream keeps (when fresh), else a redirect to the
//                                                   newest saved snapshot (the camera cards show it, so
//                                                   viewers never ask the camera itself); 503 when none is newer
//                                                   than SNAPSHOT_FRESH_SECONDS (capture stopped: ask the camera)
// Logged-in users only, like camera-recordings.php; files are read from that camera's snapshot folder only.
require_once __DIR__ . '/shared/camera_viewers.php';
// A logged-in user; a paired dashboard (camera-view.php) only for the newest picture
$access = cameraAccessRequire((string)($_GET['id'] ?? ''), !empty($_GET['latest']));
session_write_close();

$r = include __DIR__ . '/config/config.php';
$config = is_array($r) ? $r : $config;

function snapshotsReply($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}

$id = $_GET['id'] ?? '';
$camera = null;
foreach ($config['cameras'] ?? [] as $candidate) {
    if (($candidate['id'] ?? null) === $id && !empty($candidate['capture'])) {
        $camera = $candidate;
        break;
    }
}
if (!$camera || !preg_match('/^[A-Za-z0-9_-]+$/', $id)) {
    snapshotsReply(['success' => false, 'error' => 'This camera has no snapshots'], 404);
}
$base = rtrim($config['camera_recordings_path'] ?? '/srv/cameras', '/') . "/snapshots/$id";

// Privacy on (Camera Settings > Privacy): no newest picture, and nothing taken since it started (until it ends)
require_once __DIR__ . '/shared/camera_privacy.php';
$privacy = cameraPrivateNow($id);
$private = fn($day, $name) => $privacy && strtotime("$day " . substr($name, 0, 2) . ':' . substr($name, 2, 2) . ':' . substr($name, 4, 2)) >= $privacy['since'];
$jpgs = fn($dir) => array_values(array_filter(scandir($dir) ?: [], fn($f) => preg_match('/^\d{6}(_\d{3})?\.jpg$/', $f)
    && !$private(basename(dirname($dir)), $f)));

// The newest snapshot: the last file of the newest hour of the newest day
const SNAPSHOT_FRESH_SECONDS = 20;
if (!empty($_GET['latest'])) {
    if ($privacy) cameraPrivacyRefuse();
    // Full size first: cameras captured from their RTSP stream keep their newest frame at full size
    $full = "$base/latest.jpg";
    clearstatcache(true, $full);
    if (is_file($full) && time() - filemtime($full) <= SNAPSHOT_FRESH_SECONDS) {
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($full));
        header('Cache-Control: no-store');
        readfile($full);
        exit;
    }
    $last = fn($dir, $pattern) => ($names = array_values(array_filter(is_dir($dir) ? (scandir($dir) ?: []) : [],
        fn($f) => preg_match($pattern, $f)))) ? end($names) : null;
    $d = $last($base, '/^\d{4}-\d{2}-\d{2}$/');
    $h = $d ? $last("$base/$d", '/^\d{2}$/') : null;
    $files = $h ? $jpgs("$base/$d/$h") : [];
    $newest = $files ? end($files) : null;
    if (!$newest || time() - filemtime("$base/$d/$h/$newest") > SNAPSHOT_FRESH_SECONDS) {
        snapshotsReply(['success' => false, 'error' => 'No recent snapshot'], 503);
    }
    header('Cache-Control: no-store');
    if ($access === 'dashboard') {  // a dashboard may not open saved snapshots by name: the picture itself
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize("$base/$d/$h/$newest"));
        readfile("$base/$d/$h/$newest");
        exit;
    }
    header('Location: camera-snapshots.php?' . http_build_query(['id' => $id, 'day' => $d, 'hour' => $h, 'frame' => substr($newest, 0, -4)]), true, 302);
    exit;
}

$day = $_GET['day'] ?? null;
$hour = $_GET['hour'] ?? null;
$frame = $_GET['frame'] ?? null;
if ($day !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) snapshotsReply(['success' => false, 'error' => 'Bad day'], 400);
if ($hour !== null && !preg_match('/^\d{2}$/', $hour)) snapshotsReply(['success' => false, 'error' => 'Bad hour'], 400);
if ($frame !== null && !preg_match('/^\d{6}(_\d{3})?$/', $frame)) snapshotsReply(['success' => false, 'error' => 'Bad time'], 400);

// One snapshot
if ($frame !== null) {
    $path = "$base/$day/$hour/$frame.jpg";
    if ($day === null || $hour === null || !is_file($path) || $private($day, $frame)) snapshotsReply(['success' => false, 'error' => 'Snapshot not found'], 404);
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=86400, immutable');  // a saved snapshot never changes
    if (!empty($_GET['download'])) {
        header("Content-Disposition: attachment; filename=\"$id-$day-$frame.jpg\"");
    }
    readfile($path);
    exit;
}

// An hour's snapshot times
if ($day !== null && $hour !== null) {
    $dir = "$base/$day/$hour";
    $frames = is_dir($dir) ? array_map(fn($f) => substr($f, 0, -4), $jpgs($dir)) : [];  // sorted: names sort by time
    snapshotsReply(['success' => true, 'frames' => $frames]);
}

// The days and how many snapshots each hour has
$days = [];
foreach (is_dir($base) ? array_reverse(scandir($base) ?: []) : [] as $d) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !is_dir("$base/$d")) continue;
    $hours = [];
    foreach (scandir("$base/$d") ?: [] as $h) {
        if (preg_match('/^\d{2}$/', $h) && is_dir("$base/$d/$h")) {
            $count = count($jpgs("$base/$d/$h"));
            if ($count) $hours[$h] = $count;
        }
    }
    if ($hours) $days[] = ['day' => $d, 'hours' => $hours];
}
snapshotsReply(['success' => true, 'every' => (int)$camera['capture'], 'days' => $days]);
