<?php
// account-2fa.php - Account > Two-factor sign-in (js/account.js; shared/totp.php), for the signed-in user:
//   GET                     -> {enabled, backup_left}
//   POST {action: start}    -> a new secret (kept in the session until confirmed) with its QR code and text
//   POST {action: confirm, code}       -> turns it on; returns ten backup codes (shown once)
//   POST {action: backup, code}        -> ten new backup codes (needs a current code)
//   POST {action: disable, code}       -> turns it off (needs a current code or a backup code)
//   POST {action: admin_disable, user} -> an administrator turns it off for someone who lost their phone
// Not during View as. Setting it up when the account already has a passkey, and admin_disable, need a second factor
// proven in the last few minutes (auth.php step-up MFA); confirming a new setup counts as one.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/shared/totp.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function twoFactorReply($code, array $body) {
    http_response_code($code);
    echo json_encode($body);
    exit;
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== $_SERVER['HTTP_HOST']) twoFactorReply(403, ['success' => false, 'error' => 'Refused']);
$user = authCurrentUser();
if (!$user) twoFactorReply(401, ['success' => false, 'error' => 'Authentication required']);
if (isset($user['real_user'])) twoFactorReply(403, ['success' => false, 'error' => 'Not while viewing as someone else']);
if (authViewOnlyAdmin($user)) twoFactorReply(403, ['success' => false, 'error' => 'Not for this account']);
$pdo = authDb();
$id = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    twoFactorReply(200, ['success' => true, 'enabled' => totpEnabled($pdo, $id), 'backup_left' => totpBackupCodesLeft($pdo, $id)]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') twoFactorReply(405, ['success' => false, 'error' => 'POST only']);
if (authKeycloakOnly()) twoFactorReply(403, ['success' => false, 'error' => 'Authenticator codes are managed in your Keycloak account now.']);

$data = json_decode((string)file_get_contents('php://input'), true) ?: [];
$action = (string)($data['action'] ?? '');
$code = (string)($data['code'] ?? '');

switch ($action) {
    case 'start':
        authRequireRecentMfa($user, false);  // a first factor can always be set up; adding another needs proof
        $secret = totpNewSecret();
        $_SESSION['totp_setup'] = ['secret' => $secret, 'at' => time()];
        $uri = totpUri($secret, $user['username']);
        twoFactorReply(200, ['success' => true, 'secret' => trim(chunk_split($secret, 4, ' ')), 'qr' => totpQrSvg($uri), 'uri' => $uri]);

    case 'confirm':
        $setup = $_SESSION['totp_setup'] ?? null;
        if (!$setup || time() - $setup['at'] > 900) twoFactorReply(400, ['success' => false, 'error' => 'Start again: the setup expired']);
        $step = totpMatch($setup['secret'], $code);
        if ($step === null) twoFactorReply(400, ['success' => false, 'error' => 'That code didn\'t match. Check the app shows HomeIO and try the newest code.']);
        $codes = totpEnable($pdo, $id, $setup['secret'], $step);
        unset($_SESSION['totp_setup']);
        authMarkMfa();
        authLogHistory($user['username'], $_SERVER['REMOTE_ADDR'] ?? '', '2fa_on');
        twoFactorReply(200, ['success' => true, 'backup_codes' => $codes]);

    case 'backup':
        if (!totpVerifyLogin($pdo, $id, $code)) twoFactorReply(400, ['success' => false, 'error' => 'That code didn\'t work']);
        twoFactorReply(200, ['success' => true, 'backup_codes' => totpNewBackupCodes($pdo, $id)]);

    case 'disable':
        if (!totpVerifyLogin($pdo, $id, $code)) twoFactorReply(400, ['success' => false, 'error' => 'That code didn\'t work']);
        totpDisable($pdo, $id);
        authLogHistory($user['username'], $_SERVER['REMOTE_ADDR'] ?? '', '2fa_off');
        twoFactorReply(200, ['success' => true]);

    case 'admin_disable':
        if (!$user['is_admin']) twoFactorReply(403, ['success' => false, 'error' => 'Administrator access required']);
        authRequireRecentMfa($user);
        $target = (int)($data['user'] ?? 0);
        $row = totpUser($pdo, $target);
        if (!$row) twoFactorReply(404, ['success' => false, 'error' => 'No such user']);
        totpDisable($pdo, $target);
        authLogHistory($row['username'], $_SERVER['REMOTE_ADDR'] ?? '', '2fa_off');
        twoFactorReply(200, ['success' => true]);
}
twoFactorReply(400, ['success' => false, 'error' => 'Unknown action']);
