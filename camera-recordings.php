<?php
// camera-recordings.php?id=<camera id>                  -> JSON list of the camera's uploaded footage
// camera-recordings.php?id=<camera id>&file=<path>      -> that file (video, picture), with Range support
//                                                         so videos can be scrubbed; &download=1 saves it
// The cameras upload clips and snapshots over FTP (vsftpd) to $config['camera_recordings_path']
// (default /srv/cameras, the Seagate drive), each into its own folder: the camera's 'ftp_dir' in
// config.php, else its id. Logged-in users only, like camera-snapshot.php; files are read from that
// camera's folder only.
require_once __DIR__ . '/auth.php';
$recordingsUser = authRequireApi();
if (!authCameraAllowed($recordingsUser, (string)($_GET['id'] ?? ''))) authRequireAllRooms($recordingsUser);  // not one of their rooms' cameras
session_write_close();  // don't hold the session lock while a video streams

$r = include __DIR__ . '/config/config.php';
$config = is_array($r) ? $r : $config;

function recordingsError($code, $message) {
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
    recordingsError(404, 'Unknown camera');
}

$root = rtrim($config['camera_recordings_path'] ?? '/srv/cameras', '/');
$folder = $camera['ftp_dir'] ?? $camera['id'];
if (!preg_match('/^[A-Za-z0-9._-]+$/', $folder) || $folder === '.' || $folder === '..') {
    recordingsError(500, 'Bad ftp_dir for this camera in config.php');
}
$base = realpath("$root/$folder");
if ($base === false || !is_dir($base)) {
    // Nothing uploaded yet (or the drive isn't mounted): an empty list, not an error
    if (!isset($_GET['file'])) {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode(['success' => true, 'files' => [], 'total' => 0, 'bytes' => 0, 'disk' => null,
            'note' => is_dir($root) ? 'No recordings from this camera yet' : 'The recordings drive is not mounted']);
        exit;
    }
    recordingsError(404, 'No recordings for this camera');
}

$types = [
    'mp4' => ['video', 'video/mp4'], 'mov' => ['video', 'video/quicktime'], 'mkv' => ['video', 'video/x-matroska'],
    'jpg' => ['image', 'image/jpeg'], 'jpeg' => ['image', 'image/jpeg'], 'png' => ['image', 'image/png'],
];

// One file
if (isset($_GET['file'])) {
    $relative = (string)$_GET['file'];
    if ($relative === '' || strpos($relative, "\0") !== false) {
        recordingsError(400, 'Bad file name');
    }
    $path = realpath($base . '/' . ltrim($relative, '/'));
    if ($path === false || strpos($path, $base . '/') !== 0 || !is_file($path)) {
        recordingsError(404, 'Recording not found');
    }
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $mime = $types[$ext][1] ?? 'application/octet-stream';
    $size = filesize($path);
    $start = 0;
    $end = $size - 1;

    // A single byte range ("bytes=500-", "bytes=500-999", "bytes=-500"), which browsers use to seek in videos
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m)
        && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') {
            $start = max(0, $size - (int)$m[2]);
        } else {
            $start = (int)$m[1];
            if ($m[2] !== '') {
                $end = min((int)$m[2], $size - 1);
            }
        }
        if ($start > $end || $start >= $size) {
            header("Content-Range: bytes */$size");
            recordingsError(416, 'Range not satisfiable');
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }

    $name = basename($path);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . ($end - $start + 1));
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=3600');  // a recording never changes
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: ' . (!empty($_GET['download']) || !isset($types[$ext]) ? 'attachment' : 'inline')
        . '; filename="' . str_replace(['"', '\\'], '', $name) . '"');

    set_time_limit(0);
    while (ob_get_level()) {
        ob_end_clean();
    }
    $handle = fopen($path, 'rb');
    fseek($handle, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($handle) && !connection_aborted()) {
        $chunk = fread($handle, min(65536, $left));
        if ($chunk === false) {
            break;
        }
        echo $chunk;
        flush();
        $left -= strlen($chunk);
    }
    fclose($handle);
    exit;
}

// The list: every file in the camera's folder (the cameras make date subfolders), newest first
$files = [];
$bytes = 0;
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::LEAVES_ONLY,
    RecursiveIteratorIterator::CATCH_GET_CHILD  // skip folders it can't read
);
foreach ($iterator as $info) {
    if (!$info->isFile()) {
        continue;
    }
    $ext = strtolower($info->getExtension());
    $bytes += $info->getSize();
    $files[] = [
        'path' => substr($info->getPathname(), strlen($base) + 1),
        'name' => $info->getFilename(),
        'size' => $info->getSize(),
        'time' => $info->getMTime(),
        'type' => $types[$ext][0] ?? 'other',
        'uploading' => time() - $info->getMTime() < 30,  // still being written by the camera
    ];
}
usort($files, fn($a, $b) => $b['time'] <=> $a['time'] ?: strcmp($b['path'], $a['path']));
$total = count($files);
$limit = 5000;  // plenty for 30 days; the page shows them a page at a time

$diskTotal = @disk_total_space($root);
$diskFree = @disk_free_space($root);

header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode([
    'success' => true,
    'files' => array_slice($files, 0, $limit),
    'total' => $total,
    'bytes' => $bytes,
    'disk' => $diskTotal ? ['total' => $diskTotal, 'used' => $diskTotal - $diskFree] : null,
]);
