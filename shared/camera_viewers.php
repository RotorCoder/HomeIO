<?php
// camera_viewers.php - Dashboards that show camera live views without a HomeIO login (camera-view.php).
//
// An administrator makes a one-time pairing code in Camera Settings > Dashboards, for chosen cameras. The code works
// once, within CAMERA_VIEWER_CODE_MINUTES: opening camera-view.php?code=... (or typing it there) pairs that browser,
// which gets a long random token in the homeio_camview cookie (only its SHA-256 is stored). That browser can then
// watch those cameras' live video and newest picture, nothing else (no API, no history, no device control), until
// the pairing is revoked. Camera privacy (shared/camera_privacy.php) applies to dashboards too.
require_once __DIR__ . '/../auth.php';

const CAMERA_VIEWER_COOKIE = 'homeio_camview';
const CAMERA_VIEWER_CODE_MINUTES = 15;
const CAMERA_VIEWER_CODE_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';  // no 0/O or 1/I
const CAMERA_VIEWER_MAX_FAILURES = 10;  // wrong codes per address per CAMERA_VIEWER_CODE_MINUTES

function cameraViewerTables(PDO $pdo) {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS camera_viewers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(64) NOT NULL,
        cameras TEXT NOT NULL,
        token_hash CHAR(64) NULL UNIQUE,
        code_hash CHAR(64) NULL UNIQUE,
        code_expires DATETIME NULL,
        created_at DATETIME NOT NULL,
        paired_at DATETIME NULL,
        last_used_at DATETIME NULL,
        last_ip VARCHAR(45) NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS camera_viewer_failures (ip VARCHAR(45) NOT NULL, at DATETIME NOT NULL, KEY (ip, at))");
    $done = true;
}

function cameraViewerIds($config) {
    return array_column($config['cameras'] ?? [], 'id');
}

// A new pairing code for $cameras (camera ids): [id, code, expires]
function cameraViewerCreateCode(PDO $pdo, $config, string $name, array $cameras) {
    cameraViewerTables($pdo);
    $cameras = array_values(array_intersect(cameraViewerIds($config), $cameras));
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 64) throw new Exception('Give the dashboard a name (up to 64 characters)');
    if (!$cameras) throw new Exception('Choose at least one camera');
    $code = '';
    for ($i = 0; $i < 8; $i++) $code .= CAMERA_VIEWER_CODE_CHARS[random_int(0, strlen(CAMERA_VIEWER_CODE_CHARS) - 1)];
    $expires = time() + CAMERA_VIEWER_CODE_MINUTES * 60;
    $pdo->prepare("INSERT INTO camera_viewers (name, cameras, code_hash, code_expires, created_at) VALUES (?, ?, ?, FROM_UNIXTIME(?), NOW())")
        ->execute([$name, json_encode($cameras), hash('sha256', $code), $expires]);
    return ['id' => (int)$pdo->lastInsertId(), 'code' => $code, 'expires' => $expires];
}

// Pairs this browser with a code: true, or an error message
function cameraViewerRedeem(PDO $pdo, string $code, string $ip) {
    cameraViewerTables($pdo);
    $pdo->exec("DELETE FROM camera_viewer_failures WHERE at < NOW() - INTERVAL " . CAMERA_VIEWER_CODE_MINUTES . " MINUTE");
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM camera_viewer_failures WHERE ip = ?");
    $stmt->execute([$ip]);
    if ($stmt->fetchColumn() >= CAMERA_VIEWER_MAX_FAILURES) return 'Too many wrong codes. Try again in ' . CAMERA_VIEWER_CODE_MINUTES . ' minutes.';
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    $stmt = $pdo->prepare("SELECT id FROM camera_viewers WHERE code_hash = ? AND code_expires > NOW() AND token_hash IS NULL");
    $stmt->execute([hash('sha256', $code)]);
    $id = $stmt->fetchColumn();
    if (!$id) {
        $pdo->prepare("INSERT INTO camera_viewer_failures (ip, at) VALUES (?, NOW())")->execute([$ip]);
        return 'That code is wrong, already used, or expired. Make a new one in HomeIO: Cameras > Settings > Dashboards.';
    }
    $token = bin2hex(random_bytes(32));
    $pdo->prepare("UPDATE camera_viewers SET token_hash = ?, code_hash = NULL, code_expires = NULL, paired_at = NOW(),
                   last_used_at = NOW(), last_ip = ? WHERE id = ?")->execute([hash('sha256', $token), $ip, $id]);
    setcookie(CAMERA_VIEWER_COOKIE, $token, ['expires' => time() + 10 * 365 * 86400, 'path' => function_exists('authCookiePath') ? authCookiePath() : '/homeio/', 'secure' => true,
                                             'httponly' => true, 'samesite' => 'Lax']);
    $_COOKIE[CAMERA_VIEWER_COOKIE] = $token;
    return true;
}

// The paired dashboard this browser is (its row, cameras decoded), or null
function cameraViewerCurrent(PDO $pdo) {
    $token = $_COOKIE[CAMERA_VIEWER_COOKIE] ?? '';
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) return null;
    cameraViewerTables($pdo);
    $stmt = $pdo->prepare("SELECT id, name, cameras, last_used_at, last_used_at < NOW() - INTERVAL 1 MINUTE AS stale FROM camera_viewers WHERE token_hash = ?");
    $stmt->execute([hash('sha256', $token)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    if ($row['stale'] || $row['last_used_at'] === null) {  // when it was last seen, at most once a minute
        $pdo->prepare("UPDATE camera_viewers SET last_used_at = NOW(), last_ip = ? WHERE id = ?")->execute([$_SERVER['REMOTE_ADDR'] ?? null, $row['id']]);
    }
    $row['cameras'] = json_decode($row['cameras'], true) ?: [];
    return $row;
}

// For camera-live.php and the snapshot scripts: a logged-in user, or (when $dashboardOk) a paired dashboard allowed
// this camera: 'user' or 'dashboard'. Anyone else gets 401 and the script stops.
function cameraAccessRequire(string $cameraId, bool $dashboardOk = true) {
    if ($user = authCurrentUser()) {
        if (authCameraAllowed($user, $cameraId)) return 'user';
        http_response_code(403);  // a user who sees only some rooms, and this camera isn't in them
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Not available for your account']);
        exit;
    }
    if ($dashboardOk) {
        $viewer = cameraViewerCurrent(authDb());
        if ($viewer && in_array($cameraId, $viewer['cameras'], true)) return 'dashboard';
    }
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Authentication required']);
    exit;
}

// Camera Settings > Dashboards: the pairings (and codes not used yet), newest first
function cameraViewerList(PDO $pdo) {
    cameraViewerTables($pdo);
    $pdo->exec("DELETE FROM camera_viewers WHERE token_hash IS NULL AND code_expires < NOW()");  // codes never used
    $rows = $pdo->query("SELECT id, name, cameras, UNIX_TIMESTAMP(created_at) AS created, UNIX_TIMESTAMP(paired_at) AS paired,
                         UNIX_TIMESTAMP(last_used_at) AS last_used, last_ip, UNIX_TIMESTAMP(code_expires) AS code_expires
                         FROM camera_viewers ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'cameras' => json_decode($r['cameras'], true) ?: [],
        'created' => (int)$r['created'], 'paired' => $r['paired'] ? (int)$r['paired'] : null,
        'last_used' => $r['last_used'] ? (int)$r['last_used'] : null, 'last_ip' => $r['last_ip'],
        'code_expires' => $r['code_expires'] ? (int)$r['code_expires'] : null], $rows);
}

function cameraViewerRevoke(PDO $pdo, int $id) {
    cameraViewerTables($pdo);
    $pdo->prepare("DELETE FROM camera_viewers WHERE id = ?")->execute([$id]);
}
