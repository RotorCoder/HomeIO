<?php
// camera_privacy.php - Privacy for a camera (Camera Settings > Privacy): its live picture is hidden from everyone for
// a while, or until turned off. Enforced on the server, not just the page: camera-live.php (and so the low-latency
// relay, scripts/live_ws_relay.py, which registers through it and drops open streams), camera-snapshot.php and
// camera-snapshots.php?latest=1 refuse it, and snapshot history taken since privacy started stays hidden until it
// ends. Frigate keeps recording footage as usual.
//
// Saved in settings.camera_privacy as {camera id: {since, until}} (until 0: until turned off). The request-heavy
// scripts read a copy in CAMERA_PRIVACY_FILE instead of the database; cameraPrivacy() keeps it current (the live
// hub calls it every second through the dashboard update, so it's back within a second of a reboot).

const CAMERA_PRIVACY_FILE = '/tmp/homeio-camera-privacy.json';

function cameraPrivacyActive(array $saved, ?int $now = null) {
    $now ??= time();
    return array_filter($saved, fn($p) => is_array($p) && ((int)($p['until'] ?? 0) === 0 || (int)$p['until'] > $now));
}

// The cameras with privacy on now: {id: {since, until}}
function cameraPrivacy($pdo) {
    $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = 'camera_privacy'");
    $stmt->execute();
    $active = cameraPrivacyActive(json_decode($stmt->fetchColumn() ?: '{}', true) ?: []);
    $json = json_encode((object)$active);
    if (@file_get_contents(CAMERA_PRIVACY_FILE) !== $json) {
        $tmp = CAMERA_PRIVACY_FILE . '.' . getmypid();
        if (@file_put_contents($tmp, $json) !== false) @rename($tmp, CAMERA_PRIVACY_FILE);
    }
    return $active;
}

// Privacy on until $until (0: until turned off), or off ($until null)
function setCameraPrivacy($pdo, string $id, ?int $until) {
    $active = cameraPrivacy($pdo);
    if ($until === null) unset($active[$id]);
    else $active[$id] = ['since' => $active[$id]['since'] ?? time(), 'until' => $until];
    $pdo->prepare("INSERT INTO settings (name, value) VALUES ('camera_privacy', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute([json_encode((object)$active)]);
    return cameraPrivacy($pdo);
}

// For camera-live.php and the snapshot scripts: this camera's privacy {since, until} when on now, else null
function cameraPrivateNow(string $id) {
    $saved = json_decode(@file_get_contents(CAMERA_PRIVACY_FILE) ?: '{}', true) ?: [];
    return cameraPrivacyActive($saved)[$id] ?? null;
}

function cameraPrivacyRefuse() {
    http_response_code(423);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['success' => false, 'error' => 'Privacy is on for this camera', 'privacy' => true]);
    exit;
}
