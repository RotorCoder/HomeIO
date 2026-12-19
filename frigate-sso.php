<?php
// frigate-sso.php - Opens Frigate's own page (config.php frigate_ui_url) already signed in, for HomeIO administrators.
// HomeIO signs in to Frigate (its local API, 127.0.0.1:5000) as the "homeio" Frigate admin account
// (config/frigate-sso.config.php, server only) and hands the browser that session cookie (frigate_token). Cookies
// belong to the host name, not the port, so a cookie set here for rotorcoder.com is sent to rotorcoder.com:8971 too.
// If the Frigate sign-in fails, the admin just gets Frigate's own login page. Added 2026-12-18 at the user's request.
require_once __DIR__ . '/auth.php';

$user = authRequirePage();
$frigate = $config['frigate_ui_url'] ?? null;
if (!$frigate) {
    http_response_code(404);
    exit('Frigate is not set up');
}
// Frigate sits behind the admin gate (auth.php; Apache lets only gate-cookie holders reach :8971) and this signs in
// to it as its admin, so it's for administrators with a second factor proven in the last few minutes. Not yet: this
// page asks "Confirm it's you" (js/reauth.js), then opens again. Frigate has only admin accounts, so everyone else is
// refused here rather than sent to a page they couldn't use.
if (!authGateAdmin($user)) authMessagePage(403, 'Administrators only', 'Only HomeIO administrators can open Frigate.');
if (!authHasMfa((int)$user['id'])) {
    authMessagePage(403, 'Set up a second factor', 'Administrators need two-factor sign-in or a passkey to open Frigate. Set one up under Account.');
}
if (!authMfaFresh()) authStepUpPage('index.php');
session_write_close();

$target = $frigate;
// Only when Frigate's page is on this same host name (the cookie couldn't reach it otherwise)
$sameHost = strcasecmp((string)parse_url($frigate, PHP_URL_HOST), (string)strtok($_SERVER['HTTP_HOST'] ?? '', ':')) === 0;
$credentials = is_readable(__DIR__ . '/config/frigate-sso.config.php') ? include __DIR__ . '/config/frigate-sso.config.php' : null;
authIssueGateCookie($user);
if ($sameHost && is_array($credentials)) {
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
