<?php
// frigate-sso.php - Opens Frigate's own page (config.php frigate_ui_url) already signed in, for HomeIO administrators.
// HomeIO signs in to Frigate (its local API, 127.0.0.1:5000) as the "homeio" Frigate admin account
// (config/frigate-sso.config.php, server only) and hands the browser that session cookie (frigate_token). Cookies
// belong to the host name, not the port, so a cookie set here for rotorcoder.com is sent to rotorcoder.com:8971 too.
// Anyone else (and if anything fails) is just sent to Frigate's login page. Added 2026-12-18 at the user's request.
require_once __DIR__ . '/auth.php';

$user = authRequirePage();
$frigate = $config['frigate_ui_url'] ?? null;
if (!$frigate) {
    http_response_code(404);
    exit('Frigate is not set up');
}
// Signing in to Frigate as its admin is an admin action: it needs a second factor proven in the last few minutes
// (auth.php step-up MFA). Not yet: this page asks "Confirm it's you" (js/reauth.js), then opens again; cancelled,
// it goes to Frigate's own login page. An admin with no second factor at all just gets Frigate's login page.
$adminSso = $user['is_admin'] && !isset($user['real_user']) && authHasMfa((int)$user['id']);
if ($adminSso && !authMfaFresh()) {
    session_write_close();
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    $back = json_encode($frigate, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
       . '<title>Frigate - HomeIO</title><style>body{background:#181818;margin:0}</style></head><body>'
       . '<script src="js/webauthn.js?v=202612191306"></script><script src="js/reauth.js?v=202612191311"></script>'
       . "<script>reauthPrompt().then(ok => { if (ok) location.reload(); else location.href = $back; });</script>"
       . '</body></html>';
    exit;
}
session_write_close();

$target = $frigate;
// Admins only (not the view-only screenshot login, not someone being viewed as), and only when Frigate's page is on
// this same host name (the cookie couldn't reach it otherwise)
$sameHost = strcasecmp((string)parse_url($frigate, PHP_URL_HOST), (string)strtok($_SERVER['HTTP_HOST'] ?? '', ':')) === 0;
$credentials = is_readable(__DIR__ . '/config/frigate-sso.config.php') ? include __DIR__ . '/config/frigate-sso.config.php' : null;
if ($adminSso && $sameHost && is_array($credentials)) {
    $curl = curl_init('http://127.0.0.1:5000/api/login');
    $cookie = null;
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['user' => $credentials['user'], 'password' => $credentials['password']]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$cookie) {
            if (preg_match('/^set-cookie:\s*frigate_token=([^;\s]+)/i', $header, $m)) $cookie = $m[1];
            return strlen($header);
        },
    ]);
    curl_exec($curl);
    $code = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $ok = $code === 200;
    curl_close($curl);
    if ($ok && $cookie) {
        // The same cookie Frigate itself sets: 30 days (its auth.session_length), HTTPS only, not readable by scripts
        setcookie('frigate_token', $cookie, ['expires' => time() + 30 * 86400, 'path' => '/', 'secure' => true,
                                             'httponly' => true, 'samesite' => 'Lax']);
    } else {
        error_log("HomeIO Frigate sign-in failed (HTTP $code)");
    }
}

header('Cache-Control: no-store');
header('Location: ' . $target, true, 302);
