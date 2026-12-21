<?php
// camera-view.php - Camera live view for a dashboard: just the picture, full screen, no menus.
//   camera-view.php                       every camera this browser may see (a grid when more than one)
//   camera-view.php?camera=driveway       just that one (several: camera=driveway,garage)
//   &quality=sub                          the small stream (less data; default: the best this browser can play)
//   &label=0                              no camera names over the picture
//   ?code=XXXXXXXX                        pair this browser with a one-time code from Cameras > Settings > Dashboards
// A logged-in HomeIO user sees every camera. Otherwise the browser must be paired (shared/camera_viewers.php): it may
// then watch the cameras chosen for it, and nothing else in HomeIO. Camera privacy covers the picture here too. The
// page heals itself: lost streams reconnect, a stalled picture restarts, and it pauses while the screen is off.
require_once __DIR__ . '/shared/camera_viewers.php';
require_once __DIR__ . '/shared/camera_privacy.php';
$r = include __DIR__ . '/config/config.php';
$config = is_array($r) ? $r : $config;

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
$pdo = authDb();
$keep = array_intersect_key($_GET, array_flip(['camera', 'quality', 'label']));

// Pairing: a code in the link or typed in the form
$error = null;
$code = $_POST['code'] ?? $_GET['code'] ?? null;
if ($code !== null) {
    $result = cameraViewerRedeem($pdo, (string)$code, $_SERVER['REMOTE_ADDR'] ?? '');
    if ($result === true) {
        header('Location: camera-view.php' . ($keep ? '?' . http_build_query($keep) : ''), true, 303);  // the code leaves the address bar
        exit;
    }
    $error = $result;
}

$user = authCurrentUser();
session_write_close();
$viewer = $user ? null : cameraViewerCurrent($pdo);
$cameras = [];
foreach ($config['cameras'] ?? [] as $camera) {
    if (($camera['user'] ?? '') === '' || ($camera['password'] ?? '') === '') continue;
    if (!$user && !in_array($camera['id'], $viewer['cameras'] ?? [], true)) continue;
    $cameras[$camera['id']] = $camera;
}

// ?status=1: privacy now, for the page's check every few seconds (a revoked pairing gets 401 and shows the form)
if (!empty($_GET['status'])) {
    header('Content-Type: application/json');
    if (!$cameras) {
        http_response_code(401);
        echo json_encode(['success' => false]);
        exit;
    }
    $privacy = [];
    foreach (array_keys($cameras) as $id) $privacy[$id] = cameraPrivateNow($id);
    echo json_encode(['success' => true, 'privacy' => $privacy]);
    exit;
}

$want = array_filter(explode(',', (string)($_GET['camera'] ?? '')));
$show = $want ? array_values(array_filter(array_keys($cameras), fn($id) => in_array($id, $want, true))) : array_keys($cameras);
$list = array_map(fn($id) => [
    'id' => $id,
    'name' => $cameras[$id]['name'] ?? $id,
    'live' => ($cameras[$id]['type'] ?? '') !== 'port9000' || !empty($cameras[$id]['rtsp_url']),
    'main_h264' => !empty($cameras[$id]['main_h264']),
    'saved' => !empty($cameras[$id]['capture']),
    'aspect' => $cameras[$id]['aspect'] ?? '16/9',
    'privacy' => cameraPrivateNow($id),
], $show);
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#000000">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<title><?= $list ? $h(implode(' · ', array_column($list, 'name'))) : 'HomeIO camera' ?></title>
<style>
    html, body { margin: 0; height: 100%; background: #000; color: #e5e7eb; font-family: system-ui, sans-serif; overflow: hidden; }
    .grid { display: grid; gap: 2px; width: 100vw; height: 100vh; height: 100dvh; }
    .tile { position: relative; overflow: hidden; background: #000; min-width: 0; min-height: 0; }
    .tile video, .tile img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: contain; }
    .label { position: absolute; left: .6rem; bottom: .5rem; z-index: 2; padding: .15rem .5rem; border-radius: 6px;
             background: rgba(0,0,0,.45); font-size: clamp(.75rem, 1.6vw, 1rem); }
    .status { position: absolute; right: .6rem; top: .5rem; z-index: 2; font-size: .8rem; color: #9ca3af; }
    .cover { position: absolute; inset: 0; z-index: 1; display: flex; flex-direction: column; align-items: center;
             justify-content: center; gap: .5rem; color: #9ca3af; text-align: center;
             background: repeating-linear-gradient(135deg, #0b0b0b 0 16px, #121212 16px 32px); }
    .cover svg { width: 3rem; height: 3rem; }
    .pair { max-width: 26rem; margin: 12vh auto 0; padding: 1.5rem; text-align: center; }
    .pair h1 { font-size: 1.4rem; margin: 0 0 .5rem; }
    .pair p { color: #9ca3af; line-height: 1.45; }
    .pair input { width: 100%; box-sizing: border-box; margin: 1rem 0 .75rem; padding: .8rem; border: 1px solid #374151; border-radius: 10px;
                  background: #111; color: #fff; font-size: 1.6rem; letter-spacing: .3em; text-align: center; text-transform: uppercase; }
    .pair button { width: 100%; padding: .8rem; border: none; border-radius: 10px; background: #2563eb; color: #fff; font-size: 1.05rem; }
    .pair .error { color: #f87171; }
</style>
</head>
<body>
<?php if (!$cameras): ?>
    <form class="pair" method="post" action="camera-view.php<?= $keep ? '?' . $h(http_build_query($keep)) : '' ?>">
        <h1>Show a HomeIO camera here</h1>
        <p>In HomeIO, open Cameras, then Settings, then Dashboards, and make a code. Enter it below. It works once,
            for <?= CAMERA_VIEWER_CODE_MINUTES ?> minutes, and this screen stays paired after that.</p>
        <?php if ($error): ?><p class="error"><?= $h($error) ?></p><?php endif; ?>
        <input name="code" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="12" placeholder="CODE" autofocus required>
        <button type="submit">Pair this screen</button>
    </form>
<?php elseif (!$list): ?>
    <div class="pair"><h1>No such camera</h1><p>This screen may show: <?= $h(implode(', ', array_map(fn($c) => $c['name'] ?? $c['id'], $cameras))) ?>.</p></div>
<?php else: ?>
    <div class="grid" id="grid"></div>
    <script src="js/live-video.js?v=<?= filemtime(__DIR__ . '/js/live-video.js') ?>"></script>
    <script type="application/json" id="camera-view-data"><?= json_encode(['cameras' => $list,
        'show_label' => ($_GET['label'] ?? '1') !== '0',
        'force_quality' => ($_GET['quality'] ?? '') === 'sub' ? 'sub' : null], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <script src="js/camera-view.js?v=<?= filemtime(__DIR__ . '/js/camera-view.js') ?>"></script>
<?php endif; ?>
</body>
</html>
