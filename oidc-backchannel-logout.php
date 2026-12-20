<?php
// oidc-backchannel-logout.php - Keycloak tells HomeIO a Keycloak session ended (signed out there, timed out, or ended by
// an administrator): a signed logout token (OIDC Back-Channel Logout 1.0). The HomeIO sessions and remember-me logins
// that sign-in started end too (shared/oidc.php oidcEndSessions). Only POST from Keycloak; the token's signature is checked.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/shared/oidc.php';

header('Cache-Control: no-store');
$c = oidcConfig();
if (!$c || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(404);
    exit;
}
try {
    $claims = oidcVerifyJwt($c, (string)($_POST['logout_token'] ?? ''));
    $events = (array)($claims['events'] ?? []);
    if (!array_key_exists('http://schemas.openid.net/event/backchannel-logout', $events)) throw new RuntimeException('Not a logout token');
    if (isset($claims['nonce'])) throw new RuntimeException('Logout token with a nonce');
    if (!isset($claims['iat']) || abs(time() - $claims['iat']) > 300) throw new RuntimeException('Logout token too old');
    if (!isset($claims['jti'])) throw new RuntimeException('Logout token without jti');
    // (Keycloak also reports sessions HomeIO never had, such as a Keycloak sign-in that didn't come back here: nothing to do)
    foreach (oidcEndSessions($claims['sid'] ?? null, $claims['sub']) as $userId) {
        $stmt = authDb()->prepare("SELECT username FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        authLogHistory((string)$stmt->fetchColumn(), $_SERVER['REMOTE_ADDR'] ?? '', 'oidc_logout');
    }
    http_response_code(200);
} catch (Throwable $e) {
    error_log('HomeIO OIDC back-channel logout refused: ' . $e->getMessage());
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'invalid_request']);
}
