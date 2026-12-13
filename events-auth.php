<?php
// events-auth.php - For scripts/events_ws.py: whether the cookie it passes on belongs to a logged-in session.
// Unlike verify-session.php it never falls back to the remember-me cookie: that rotates the cookie, and the new one
// would go back to the relay, not the browser (whose next request would then look like a stolen cookie). A page
// whose session needs restoring does it itself (js/api-secure.js) and connects again.
require_once __DIR__ . '/auth.php';

header('Content-Type: application/json');
$ok = false;
try {
    authStartSession();
    if (($_SESSION['auth_version'] ?? null) === AUTH_VERSION && isset($_SESSION['user_id'])) {
        $stmt = authDb()->prepare("SELECT 1 FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $ok = (bool)$stmt->fetchColumn();
    }
    session_write_close();
} catch (Exception $e) {
    error_log('HomeIO events session check error: ' . $e->getMessage());
}
echo json_encode(['success' => $ok]);
