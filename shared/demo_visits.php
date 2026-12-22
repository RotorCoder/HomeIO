<?php
// shared/demo_visits.php - Who uses the public demo (2026-12-22): one row per visit in the demo's own database
// (homeio_demo.demo_visits; the 30-minute reset leaves it alone, deploy/demo/seed.php). The demo's sign-in page says
// visits are recorded. The real HomeIO reads the table (homeio_app has SELECT on that one table only) and shows it
// in Users > Demo visitors. Nothing here runs outside the demo.
//   arrival   - the demo's page opened: when, address, its host name, browser, languages, and where they came from
//               (the Referer) - one row per browser session, whether or not they go in (login.php)
//   sign-in   - they tapped "Enter the demo": noted on the same row (signed_in_at)
//   page load - what the browser itself says: screen, window, time zone, languages, platform, touch, dark mode,
//               connection type (js/demo-visit.js -> demo-visit.php)
// Who visits, not what they do there (the owner's choice, 2026-12-22): nothing they click is recorded.
// Plain request data and what the browser reports openly; no fingerprinting tricks, no cookies beyond the session.

require_once __DIR__ . '/demo.php';

function demoVisitPdo() {
    return authDb();  // in the demo, HomeIO's database is the demo's own
}

// The demo's page opened (login.php, GET): the visit is recorded straight away (once per browser session)
function demoVisitLanding() {
    if (!demoMode()) return;
    authStartSession();
    if (!empty($_SESSION['demo_visit_id'])) return;
    try {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        $host = $public ? @gethostbyaddr($ip) : null;
        if ($host === $ip || $host === false) $host = null;
        $referrer = substr((string)($_SERVER['HTTP_REFERER'] ?? ''), 0, 512);
        demoVisitPdo()->prepare("INSERT INTO demo_visits (landed_at, ip_address, hostname, user_agent, accept_language, referrer)
                                 VALUES (NOW(), ?, ?, ?, ?, ?)")
            ->execute([$ip, $host ? substr($host, 0, 255) : null, substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512),
                       substr((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 255), $referrer !== '' ? $referrer : null]);
        $_SESSION['demo_visit_id'] = (int)demoVisitPdo()->lastInsertId();
    } catch (Throwable $e) {
        error_log('HomeIO demo visit: ' . $e->getMessage());
    }
}

// They went in ("Enter the demo"): the same visit, now signed in ($visitId: read before the sign-in's fresh session)
function demoVisitStart($visitId) {
    if (!demoMode() || !$visitId) return;
    try {
        demoVisitPdo()->prepare("UPDATE demo_visits SET signed_in_at = NOW(), last_seen_at = NOW() WHERE id = ?")->execute([$visitId]);
        $_SESSION['demo_visit_id'] = (int)$visitId;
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
                                    touch = ?, color_scheme = ?, connection = ?, last_seen_at = NOW()
                             WHERE id = ?")
        ->execute([$str('screen', 32), $str('viewport', 32), is_numeric($c['pixel_ratio'] ?? null) ? min(99, (float)$c['pixel_ratio']) : null,
                   $str('timezone', 64), $str('languages', 255), $str('platform', 64),
                   isset($c['touch']) ? ((int)(bool)$c['touch']) : null, $str('color_scheme', 8), $str('connection', 16), $id]);
}
