<?php
// shared/demo_visits.php - Who uses the public demo (2026-12-22): one row per visit in the demo's own database
// (homeio_demo.demo_visits; the 30-minute reset leaves it alone, deploy/demo/seed.php). The demo's sign-in page says
// visits are recorded. The real HomeIO reads the table (homeio_app has SELECT on that one table only) and shows it
// in Users > Demo visitors. Nothing here runs outside the demo.
//   landing   - the demo's sign-in page first seen (with where they came from: the Referer)
//   sign-in   - the visit starts: address, its host name, browser, languages (login.php)
//   page load - what the browser itself says: screen, window, time zone, languages, platform, touch, dark mode,
//               connection type (js/demo-visit.js -> demo-visit.php)
//   activity  - every API call they make, counted by kind, and each device they switch (api-proxy.php)
// Plain request data and what the browser reports openly; no fingerprinting tricks, no cookies beyond the session.

require_once __DIR__ . '/demo.php';

const DEMO_VISIT_CHANGES_KEPT = 100;  // device switches kept per visit

function demoVisitPdo() {
    return authDb();  // in the demo, HomeIO's database is the demo's own
}

// The sign-in page (GET): remember when they arrived and from where (the first time in this session)
function demoVisitLanding() {
    if (!demoMode()) return;
    authStartSession();
    if (isset($_SESSION['demo_landing'])) return;
    $_SESSION['demo_landing'] = ['at' => date('Y-m-d H:i:s'),
                                 'referrer' => substr((string)($_SERVER['HTTP_REFERER'] ?? ''), 0, 512)];
}

// The one-tap sign-in: the visit starts ($landing: demoVisitLanding's note, read before the sign-in's fresh session)
function demoVisitStart(array $landing = []) {
    if (!demoMode()) return;
    try {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        $host = $public ? @gethostbyaddr($ip) : null;
        if ($host === $ip || $host === false) $host = null;
        demoVisitPdo()->prepare("INSERT INTO demo_visits (landed_at, ip_address, hostname, user_agent, accept_language, referrer)
                                 VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$landing['at'] ?? null, $ip, $host ? substr($host, 0, 255) : null,
                       substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512),
                       substr((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 255),
                       ($landing['referrer'] ?? '') !== '' ? $landing['referrer'] : null]);
        $_SESSION['demo_visit_id'] = (int)demoVisitPdo()->lastInsertId();
    } catch (Throwable $e) {
        error_log('HomeIO demo visit: ' . $e->getMessage());
    }
}

// A page load: what the browser reports (js/demo-visit.js)
function demoVisitClient(array $c) {
    $id = (int)($_SESSION['demo_visit_id'] ?? 0);
    if (!demoMode() || !$id) return;
    $str = fn($k, $n) => isset($c[$k]) && is_scalar($c[$k]) ? substr((string)$c[$k], 0, $n) : null;
    demoVisitPdo()->prepare("UPDATE demo_visits SET screen = ?, viewport = ?, pixel_ratio = ?, timezone = ?, languages = ?, platform = ?,
                                    touch = ?, color_scheme = ?, connection = ?, page_loads = page_loads + 1, last_seen_at = NOW()
                             WHERE id = ?")
        ->execute([$str('screen', 32), $str('viewport', 32), is_numeric($c['pixel_ratio'] ?? null) ? min(99, (float)$c['pixel_ratio']) : null,
                   $str('timezone', 64), $str('languages', 255), $str('platform', 64),
                   isset($c['touch']) ? ((int)(bool)$c['touch']) : null, $str('color_scheme', 8), $str('connection', 16), $id]);
}

// Each API call (api-proxy.php): counted by endpoint; a device switched is noted with what and when
function demoVisitAction($endpoint, $method, $body) {
    $id = (int)($_SESSION['demo_visit_id'] ?? 0);
    if (!demoMode() || !$id) return;
    try {
        $pdo = demoVisitPdo();
        $key = '$."' . preg_replace('/[^a-z0-9-]/', '', $endpoint) . '"';
        $pdo->prepare("UPDATE demo_visits SET actions = actions + 1, last_seen_at = NOW(),
                       action_counts = JSON_SET(COALESCE(action_counts, '{}'), ?, COALESCE(JSON_EXTRACT(action_counts, ?), 0) + 1)
                       WHERE id = ?")->execute([$key, $key, $id]);
        if ($endpoint === 'queue-command' && $method === 'POST') {
            $data = json_decode((string)$body, true) ?: [];
            $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(preferredName, ''), device_name) FROM devices WHERE device = ?");
            $stmt->execute([(string)($data['id'] ?? '')]);
            $change = ['at' => date('Y-m-d H:i:s'), 'target' => $stmt->fetchColumn() ?: (string)($data['id'] ?? ''),
                       'command' => (string)($data['command'] ?? ''), 'value' => is_scalar($data['value'] ?? null) ? $data['value'] : null];
            $stmt = $pdo->prepare("SELECT changes FROM demo_visits WHERE id = ?");
            $stmt->execute([$id]);
            $changes = json_decode((string)$stmt->fetchColumn(), true) ?: [];
            if (count($changes) < DEMO_VISIT_CHANGES_KEPT) {
                $changes[] = $change;
                $pdo->prepare("UPDATE demo_visits SET changes = ? WHERE id = ?")->execute([json_encode($changes), $id]);
            }
        }
    } catch (Throwable $e) {
        error_log('HomeIO demo visit: ' . $e->getMessage());
    }
}
