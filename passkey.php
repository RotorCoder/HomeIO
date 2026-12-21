<?php
// passkey.php - Passkeys (WebAuthn / FIDO2, 2026-12-19): sign in with the phone's or computer's own lock (fingerprint,
// face, PIN) or a security key instead of a password. The device keeps the private key; HomeIO stores only the public
// key (user_passkeys). Signing in with one needs the device's own check (user verification), so it stands for both the
// password and the two-factor code. The US-only rule (auth.php) and the blackout (homeio-autoban) still apply.
// Uses lbuchs/webauthn (composer). A passkey belongs to the host name it was made on (rotorcoder.com).
//   POST {action: login_options}                                    -> options for navigator.credentials.get
//   POST {action: login_finish, id, clientDataJSON, authenticatorData, signature, remember}
//   GET  (signed in)                                                -> {passkeys: [...]}
//   POST {action: register_options} / {action: register_finish, clientDataJSON, attestationObject, name}
//   POST {action: rename, id, name} / {action: delete, id}
//   POST {action: reauth_options} / {action: reauth_finish, id, clientDataJSON, authenticatorData, signature}
//        -> "Confirm it's you" (js/reauth.js) with one of your own passkeys: stamps the session (auth.php step-up MFA)
// Adding a passkey to an account that already has a second factor, and removing one, need that proof first.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../vendor/autoload.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function passkeyReply($code, array $body) {
    http_response_code($code);
    echo json_encode($body);
    exit;
}

function b64url($binary) {
    return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
}

function unb64url($text) {
    return base64_decode(strtr((string)$text, '-_', '+/') . str_repeat('=', (4 - strlen((string)$text) % 4) % 4), true);
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$host = strtolower((string)strtok($_SERVER['HTTP_HOST'] ?? '', ':'));
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== $host) passkeyReply(403, ['success' => false, 'error' => 'Refused']);
if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || filter_var($host, FILTER_VALIDATE_IP)) {
    passkeyReply(400, ['success' => false, 'error' => 'Passkeys work at the site\'s name (https://rotorcoder.com), not an IP address']);
}
\lbuchs\WebAuthn\Binary\ByteBuffer::$useBase64UrlEncoding = true;
$webauthn = new \lbuchs\WebAuthn\WebAuthn('HomeIO', $host, ['none', 'packed', 'apple', 'android-key', 'android-safetynet', 'fido-u2f', 'tpm'], true);
$pdo = authDb();
$data = $_SERVER['REQUEST_METHOD'] === 'POST' ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : [];
$action = (string)($data['action'] ?? '');
// Keycloak only (auth.php authKeycloakOnly): HomeIO's own passkeys are retired; passkeys live in Keycloak now
if (authKeycloakOnly() && in_array($action, ['login_options', 'login_finish', 'register_options', 'register_finish', 'reauth_options', 'reauth_finish'], true)) {
    passkeyReply(403, ['success' => false, 'error' => 'Passkeys are managed in your Keycloak account now.']);
}
$ip = $_SERVER['REMOTE_ADDR'] ?? '';

// ---- Signing in (no one signed in yet)
if ($action === 'login_options') {
    authStartSession();
    if (!authFromAllowedCountry()) passkeyReply(403, ['success' => false, 'error' => 'Signing in isn\'t available from your location.']);
    // Empty allow list: the device offers whichever HomeIO passkeys it holds (no username needed)
    $args = $webauthn->getGetArgs([], 60, true, true, true, true, true, 'required');
    unset($args->publicKey->extensions);  // only standard options (see register_options)
    $_SESSION['passkey_login'] = ['challenge' => $webauthn->getChallenge()->getBinaryString(), 'at' => time()];
    passkeyReply(200, ['success' => true, 'options' => $args]);
}
if ($action === 'login_finish') {
    authStartSession();
    $pending = $_SESSION['passkey_login'] ?? null;
    unset($_SESSION['passkey_login']);
    if (!$pending || time() - $pending['at'] > 120) passkeyReply(400, ['success' => false, 'error' => 'That took too long. Try again.']);
    if (!authFromAllowedCountry()) passkeyReply(403, ['success' => false, 'error' => 'Signing in isn\'t available from your location.']);
    $stmt = $pdo->prepare("SELECT p.id, p.user_id, p.public_key, p.sign_count, u.username, u.is_admin
                           FROM user_passkeys p JOIN users u ON u.id = p.user_id WHERE p.credential_id = ?");
    $stmt->execute([(string)($data['id'] ?? '')]);
    $key = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$key) {
        authLogHistory('(passkey)', $ip, 'passkey_failed');
        passkeyReply(400, ['success' => false, 'error' => 'HomeIO doesn\'t know that passkey (it may have been removed). Sign in with your password.']);
    }
    if (authTooManyFailedLogins($key['username'], $ip)) passkeyReply(429, ['success' => false, 'error' => 'Too many failed attempts. Try again later.']);
    try {
        $webauthn->processGet(unb64url($data['clientDataJSON'] ?? ''), unb64url($data['authenticatorData'] ?? ''),
            unb64url($data['signature'] ?? ''), $key['public_key'], $pending['challenge'], (int)$key['sign_count'], true);
    } catch (Throwable $e) {
        authRecordFailedLogin($key['username'], $ip);
        authLogHistory($key['username'], $ip, 'passkey_failed');
        passkeyReply(400, ['success' => false, 'error' => 'The passkey didn\'t check out: ' . $e->getMessage()]);
    }
    $pdo->prepare("UPDATE user_passkeys SET sign_count = ?, last_used_at = NOW() WHERE id = ?")
        ->execute([(int)$webauthn->getSignatureCounter(), $key['id']]);
    $user = ['id' => (int)$key['user_id'], 'username' => $key['username'], 'is_admin' => (int)$key['is_admin']];
    authLoginSucceeded($user);
    authLogHistory($user['username'], $ip, 'passkey');
    unset($_SESSION['pending_2fa']);
    if (!authLoginUser($user, 'passkey')) passkeyReply(403, ['success' => false, 'error' => 'This account is turned off. Ask an administrator.']);
    authMarkMfa();  // the device's own check (user verification) is the second factor
    if (!empty($data['remember'])) authIssueRememberToken($user['id']);
    passkeyReply(200, ['success' => true]);
}

// ---- Managing your own passkeys (signed in)
$user = authCurrentUser();
if (!$user) passkeyReply(401, ['success' => false, 'error' => 'Authentication required']);

// ---- Confirm it's you (also during View as: it's the admin who confirms)
if ($action === 'reauth_options' || $action === 'reauth_finish') {
    $realId = authRealUserId($user);
    $stmt = $pdo->prepare("SELECT p.id, p.credential_id, p.public_key, p.sign_count, u.username
                           FROM user_passkeys p JOIN users u ON u.id = p.user_id WHERE p.user_id = ?");
    $stmt->execute([$realId]);
    $keys = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$keys) passkeyReply(400, ['success' => false, 'error' => 'You have no passkeys']);
    $realName = $keys[0]['username'];
    if ($action === 'reauth_options') {
        // Only this account's passkeys, and the device's own check (fingerprint, face, PIN) required
        $args = $webauthn->getGetArgs(array_map(fn($k) => unb64url($k['credential_id']), $keys), 60, true, true, true, true, true, 'required');
        unset($args->publicKey->extensions);
        $_SESSION['passkey_reauth'] = ['challenge' => $webauthn->getChallenge()->getBinaryString(), 'at' => time()];
        passkeyReply(200, ['success' => true, 'options' => $args]);
    }
    $pending = $_SESSION['passkey_reauth'] ?? null;
    unset($_SESSION['passkey_reauth']);
    if (!$pending || time() - $pending['at'] > 120) passkeyReply(400, ['success' => false, 'error' => 'That took too long. Try again.']);
    if (authTooManyFailedLogins($realName, $ip)) passkeyReply(429, ['success' => false, 'error' => 'Too many failed attempts. Try again later.']);
    $key = current(array_filter($keys, fn($k) => hash_equals($k['credential_id'], (string)($data['id'] ?? ''))));
    try {
        if (!$key) throw new Exception('not one of your passkeys');
        $webauthn->processGet(unb64url($data['clientDataJSON'] ?? ''), unb64url($data['authenticatorData'] ?? ''),
            unb64url($data['signature'] ?? ''), $key['public_key'], $pending['challenge'], (int)$key['sign_count'], true);
    } catch (Throwable $e) {
        authRecordFailedLogin($realName, $ip);
        authLogHistory($realName, $ip, 'reauth_failed');
        passkeyReply(400, ['success' => false, 'error' => 'The passkey didn\'t check out: ' . $e->getMessage()]);
    }
    $pdo->prepare("UPDATE user_passkeys SET sign_count = ?, last_used_at = NOW() WHERE id = ?")
        ->execute([(int)$webauthn->getSignatureCounter(), $key['id']]);
    authMarkMfa();
    authLogHistory($realName, $ip, 'reauth');
    passkeyReply(200, ['success' => true]);
}

if (isset($user['real_user'])) passkeyReply(403, ['success' => false, 'error' => 'Not while viewing as someone else']);
if (authViewOnlyAdmin($user)) passkeyReply(403, ['success' => false, 'error' => 'Not for this account']);
$id = (int)$user['id'];

$list = function () use ($pdo, $id) {
    $stmt = $pdo->prepare("SELECT id, name, UNIX_TIMESTAMP(created_at) AS created, UNIX_TIMESTAMP(last_used_at) AS used
                           FROM user_passkeys WHERE user_id = ? ORDER BY id");
    $stmt->execute([$id]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'created' => (int)$r['created'],
                                'used' => $r['used'] ? (int)$r['used'] : null], $stmt->fetchAll(PDO::FETCH_ASSOC));
};

if ($_SERVER['REQUEST_METHOD'] === 'GET') passkeyReply(200, ['success' => true, 'passkeys' => $list(), 'host' => $host]);

switch ($action) {
    case 'register_options':
        authRequireRecentMfa($user, false);  // a first passkey can always be added; another needs proof
        $stmt = $pdo->prepare("SELECT credential_id FROM user_passkeys WHERE user_id = ?");
        $stmt->execute([$id]);
        $exclude = array_map(fn($c) => unb64url($c), $stmt->fetchAll(PDO::FETCH_COLUMN));
        // A discoverable credential (a real passkey: sign in without a username), the device's own check required
        $args = $webauthn->getCreateArgs(pack('N', $id), $user['username'], $user['username'], 60, 'required', 'required', null, $exclude);
        // Only standard options: the library adds a made-up "exts" extension and asks for attestation (proof of the
        // device's make), and Android's credential manager refuses both ("unknown error ... credential manager").
        // HomeIO doesn't need attestation: 'none', and ask only whether the key was saved as a passkey.
        $args->publicKey->attestation = 'none';
        $args->publicKey->extensions = (object)['credProps' => true];
        $_SESSION['passkey_register'] = ['challenge' => $webauthn->getChallenge()->getBinaryString(), 'at' => time()];
        passkeyReply(200, ['success' => true, 'options' => $args]);

    case 'register_finish':
        $pending = $_SESSION['passkey_register'] ?? null;
        unset($_SESSION['passkey_register']);
        if (!$pending || time() - $pending['at'] > 120) passkeyReply(400, ['success' => false, 'error' => 'That took too long. Try again.']);
        try {
            $made = $webauthn->processCreate(unb64url($data['clientDataJSON'] ?? ''), unb64url($data['attestationObject'] ?? ''),
                $pending['challenge'], true, true, false);
        } catch (Throwable $e) {
            passkeyReply(400, ['success' => false, 'error' => 'The passkey wasn\'t accepted: ' . $e->getMessage()]);
        }
        $name = trim(mb_substr((string)($data['name'] ?? ''), 0, 80)) ?: 'Passkey';
        $pdo->prepare("INSERT INTO user_passkeys (user_id, credential_id, public_key, sign_count, name) VALUES (?, ?, ?, ?, ?)")
            ->execute([$id, b64url($made->credentialId), $made->credentialPublicKey, (int)$made->signatureCounter, $name]);
        authLogHistory($user['username'], $ip, 'passkey_added');
        authMarkMfa();  // made with the device's own check: a second factor just proven
        passkeyReply(200, ['success' => true, 'passkeys' => $list()]);

    case 'rename':
        $name = trim(mb_substr((string)($data['name'] ?? ''), 0, 80));
        if ($name === '') passkeyReply(400, ['success' => false, 'error' => 'Give it a name']);
        $pdo->prepare("UPDATE user_passkeys SET name = ? WHERE id = ? AND user_id = ?")->execute([$name, (int)($data['id'] ?? 0), $id]);
        passkeyReply(200, ['success' => true, 'passkeys' => $list()]);

    case 'delete':
        authRequireRecentMfa($user);
        $pdo->prepare("DELETE FROM user_passkeys WHERE id = ? AND user_id = ?")->execute([(int)($data['id'] ?? 0), $id]);
        authLogHistory($user['username'], $ip, 'passkey_removed');
        passkeyReply(200, ['success' => true, 'passkeys' => $list()]);
}
passkeyReply(400, ['success' => false, 'error' => 'Unknown action']);
