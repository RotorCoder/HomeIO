<?php
// reauth.php - "Confirm it's you" (auth.php step-up MFA, js/reauth.js), for the person really signed in (the admin,
// during View as):
//   GET               -> {fresh, window, seconds_left, totp, passkeys, keycloak}: whether a second factor was proven recently, and which
//                        ones the account can use
//   POST {code}       -> a code from the authenticator app (or a backup code) stamps the session
// Passkeys confirm through passkey.php (reauth_options / reauth_finish). Wrong codes count toward the same lockout as
// signing in (auth.php MAX_FAILED_LOGINS) and show in Login History.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/shared/totp.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function reauthReply($code, array $body) {
    http_response_code($code);
    echo json_encode($body);
    exit;
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== $_SERVER['HTTP_HOST']) reauthReply(403, ['success' => false, 'error' => 'Refused']);
$user = authCurrentUser();
if (!$user) reauthReply(401, ['success' => false, 'error' => 'Authentication required']);
if (authViewOnlyAdmin($user)) reauthReply(403, ['success' => false, 'error' => 'Not for this account']);
$pdo = authDb();
$id = authRealUserId($user);
$name = $user['real_user']['username'] ?? $user['username'];
$ip = $_SERVER['REMOTE_ADDR'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM user_passkeys WHERE user_id = ?");
    $stmt->execute([$id]);
    reauthReply(200, ['success' => true, 'fresh' => authMfaFresh(),
        'window' => MFA_FRESH_SECONDS,
        'seconds_left' => max(0, MFA_FRESH_SECONDS - (time() - (int)($_SESSION['mfa_at'] ?? 0))),
        // Keycloak only: confirming is a fresh Keycloak sign-in, never HomeIO's own code or passkey
        'totp' => !authKeycloakOnly() && totpEnabled($pdo, $id), 'passkeys' => authKeycloakOnly() ? 0 : (int)$stmt->fetchColumn(),
        'keycloak' => !empty($_SESSION['oidc'])]);  // signed in with Keycloak: it can confirm (oidc-login.php?stepup=1)
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') reauthReply(405, ['success' => false, 'error' => 'POST only']);

$data = json_decode((string)file_get_contents('php://input'), true) ?: [];
if (authKeycloakOnly()) reauthReply(403, ['success' => false, 'error' => 'Confirm with Keycloak']);
if (authTooManyFailedLogins($name, $ip)) {
    reauthReply(429, ['success' => false, 'error' => 'Too many failed attempts. Try again in ' . FAILED_LOGIN_WINDOW_MINUTES . ' minutes.']);
}
if (!totpEnabled($pdo, $id) || !totpVerifyLogin($pdo, $id, (string)($data['code'] ?? ''))) {
    authRecordFailedLogin($name, $ip);
    authLogHistory($name, $ip, 'reauth_failed');
    reauthReply(400, ['success' => false, 'error' => 'That code didn\'t work. Try the newest one from your app.']);
}
authMarkMfa();
authLogHistory($name, $ip, 'reauth');
reauthReply(200, ['success' => true]);
