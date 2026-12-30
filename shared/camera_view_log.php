<?php
// camera_view_log.php - Who watched which live camera, and when (Camera Settings > Activity, admins only).
// camera-live.php opens a row when a live stream starts: the plain MP4 stream closes its own row when the viewer
// leaves; the low-latency stream (scripts/live_ws_relay.py) gets a token with its stream name and closes the row
// with it when the WebSocket ends. A page that reconnects (a dropped or behind stream starts again within a second)
// carries on the same row instead of starting a new one. Every change is published on homeio/live/camera-views so
// an open Activity tab updates at once.

require_once __DIR__ . '/mqtt.php';

const CAMERA_VIEW_REJOIN_SECONDS = 30;   // a stream that starts again this soon after ending continues its row
const CAMERA_VIEW_KEEP_DAYS = 90;

function cameraViewLogTable(PDO $pdo) {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS camera_view_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        viewer VARCHAR(120) NOT NULL,
        camera VARCHAR(40) NOT NULL,
        quality VARCHAR(8) NOT NULL,
        via VARCHAR(8) NOT NULL,
        ip VARCHAR(45) NULL,
        user_agent VARCHAR(255) NULL,
        token CHAR(32) NULL,
        started_at DATETIME NOT NULL,
        ended_at DATETIME NULL,
        INDEX (started_at),
        INDEX (viewer, camera, quality, ended_at),
        INDEX (token)
    )");
    $done = true;
}

// Who is asking, for the log: the HomeIO user ("sjones (as Mel)" during View as), or the paired dashboard's name
function cameraViewWho(string $access) {
    if ($access === 'dashboard') {
        $viewer = cameraViewerCurrent(authDb());
        return 'Dashboard: ' . ($viewer['name'] ?? '?');
    }
    $user = authCurrentUser();
    return $user ? authActingName($user) : '?';
}

// The viewer's address and browser: the relay passes them on (it asks from the loopback address)
function cameraViewClient() {
    $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    $ip = $local && !empty($_SERVER['HTTP_X_HOMEIO_CLIENT_IP']) ? $_SERVER['HTTP_X_HOMEIO_CLIENT_IP'] : ($_SERVER['REMOTE_ADDR'] ?? null);
    $agent = $local && !empty($_SERVER['HTTP_X_HOMEIO_CLIENT_UA']) ? $_SERVER['HTTP_X_HOMEIO_CLIENT_UA'] : ($_SERVER['HTTP_USER_AGENT'] ?? null);
    return [filter_var(trim((string)$ip), FILTER_VALIDATE_IP) ?: null, $agent === null ? null : mb_substr($agent, 0, 255)];
}

// A stream started: its row id and a token to end it with
function cameraViewStart(PDO $pdo, string $who, string $camera, string $quality, string $via) {
    cameraViewLogTable($pdo);
    [$ip, $agent] = cameraViewClient();
    $token = bin2hex(random_bytes(16));
    $stmt = $pdo->prepare("SELECT id FROM camera_view_log
                           WHERE viewer = ? AND camera = ? AND quality = ? AND ip <=> ?
                             AND ended_at IS NOT NULL AND ended_at >= NOW() - INTERVAL ? SECOND
                           ORDER BY ended_at DESC LIMIT 1");
    $stmt->execute([$who, $camera, $quality, $ip, CAMERA_VIEW_REJOIN_SECONDS]);
    $id = $stmt->fetchColumn();
    if ($id) {
        $pdo->prepare("UPDATE camera_view_log SET ended_at = NULL, token = ?, via = ? WHERE id = ?")->execute([$token, $via, $id]);
    } else {
        $pdo->prepare("INSERT INTO camera_view_log (viewer, camera, quality, via, ip, user_agent, token, started_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, NOW())")->execute([$who, $camera, $quality, $via, $ip, $agent, $token]);
        $id = (int)$pdo->lastInsertId();
        if (random_int(1, 200) === 1) {
            $pdo->prepare("DELETE FROM camera_view_log WHERE started_at < NOW() - INTERVAL ? DAY")->execute([CAMERA_VIEW_KEEP_DAYS]);
        }
    }
    homeioPublish('homeio/live/camera-views', json_encode(['id' => (int)$id, 'camera' => $camera, 'started' => true]));
    return ['id' => (int)$id, 'token' => $token];
}

// The stream ended (by its row id, or by the token the relay was given)
function cameraViewEnd(PDO $pdo, ?int $id, ?string $token = null) {
    cameraViewLogTable($pdo);
    if ($token !== null) {
        $stmt = $pdo->prepare("UPDATE camera_view_log SET ended_at = NOW(), token = NULL WHERE token = ? AND ended_at IS NULL");
        $stmt->execute([$token]);
    } else {
        $stmt = $pdo->prepare("UPDATE camera_view_log SET ended_at = NOW(), token = NULL WHERE id = ? AND ended_at IS NULL");
        $stmt->execute([$id]);
    }
    if ($stmt->rowCount()) homeioPublish('homeio/live/camera-views', json_encode(['ended' => true]));
}

// The relay (re)started: whatever it was relaying has ended
function cameraViewEndAllRelayed(PDO $pdo) {
    cameraViewLogTable($pdo);
    $pdo->exec("UPDATE camera_view_log SET ended_at = NOW(), token = NULL WHERE ended_at IS NULL AND via = 'live'");
    homeioPublish('homeio/live/camera-views', json_encode(['ended' => true]));
}

// For the Activity tab: the newest views (watching now first) in a period (shared/history_period.php; one that's over: only its own)
function cameraViewList(PDO $pdo, array $period, int $limit = 500) {
    cameraViewLogTable($pdo);
    $stmt = $pdo->prepare("SELECT id, viewer, camera, quality, via, ip, user_agent,
                                  UNIX_TIMESTAMP(started_at) AS started, UNIX_TIMESTAMP(ended_at) AS ended
                           FROM camera_view_log WHERE (started_at >= ? AND started_at < ?) OR (ended_at IS NULL AND ?)
                           ORDER BY ended_at IS NULL DESC, started_at DESC LIMIT ?");
    $stmt->bindValue(1, $period['from']);
    $stmt->bindValue(2, $period['to']);
    $stmt->bindValue(3, $period['complete'] ? 0 : 1, PDO::PARAM_INT);
    $stmt->bindValue(4, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return array_map(fn($r) => ['id' => (int)$r['id'], 'viewer' => $r['viewer'], 'camera' => $r['camera'],
        'quality' => $r['quality'], 'via' => $r['via'], 'ip' => $r['ip'], 'user_agent' => $r['user_agent'],
        'started' => (int)$r['started'], 'ended' => $r['ended'] === null ? null : (int)$r['ended']], $stmt->fetchAll(PDO::FETCH_ASSOC));
}
