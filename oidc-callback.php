<?php
// oidc-callback.php - Back from Keycloak (shared/oidc.php): the code is swapped for tokens over the loopback, the ID token
// is checked (signature, issuer, audience, expiry, nonce), and the person is signed in to their HomeIO account, or, for
// a step-up, the account already signed in is confirmed. Failures go to Login History as oidc_failed.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/shared/oidc.php';

$c = oidcConfig();
if (!$c) authMessagePage(404, 'Not available', 'Signing in with Keycloak isn\'t turned on.');
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (!authFromAllowedCountry()) {
    authLogHistory('(keycloak)', $ip, 'blocked');
    authMessagePage(403, 'Not available', 'Signing in isn\'t available from your location.');
}

try {
    [$claims, $idToken, $flow] = oidcFinish($c, $_GET);
} catch (OidcUserError $e) {
    authMessagePage(400, 'Not signed in', $e->getMessage());
} catch (Throwable $e) {
    error_log('HomeIO OIDC callback: ' . $e->getMessage());
    authLogHistory('(keycloak)', $ip, 'oidc_failed');
    authMessagePage(400, 'Not signed in', 'Keycloak\'s answer couldn\'t be checked, so you weren\'t signed in. Try again.');
}

$name = (string)($claims['preferred_username'] ?? $claims['sub']);
// Only members of HomeIO Users (Active Directory, through Keycloak's groups claim) may use HomeIO, linked account or not
$memberOf = array_map(fn($g) => ltrim((string)$g, '/'), (array)($claims['groups'] ?? []));
if (!in_array(OIDC_USERS_GROUP, $memberOf, true)) {
    authLogHistory($name, $ip, 'oidc_no_account');
    authMessagePage(403, 'Not a HomeIO user', "Keycloak signed you in as \"$name\", but you're not in the HomeIO Users group. An administrator can add you in Keycloak (Users › $name › Groups).");
}
$isAdmin = in_array('homeio-admin', (array)($claims['roles'] ?? []), true) ? 1 : 0;
$mfa = oidcProvedMfa($claims);

// Step-up: the same person, freshly signed in at Keycloak with a second factor
if ($flow['stepup']) {
    $current = authCurrentUser();
    $realId = $current ? authRealUserId($current) : 0;
    $stmt = authDb()->prepare("SELECT oidc_sub FROM users WHERE id = ?");
    $stmt->execute([$realId]);
    $fresh = time() - (int)$claims['auth_time'] <= OIDC_STEPUP_MAX_AGE;
    if (!$current || !hash_equals((string)$stmt->fetchColumn(), $claims['sub']) || !$mfa || !$fresh) {
        authLogHistory($current['real_user']['username'] ?? $current['username'] ?? $name, $ip, 'reauth_failed');
        authMessagePage(403, 'Not confirmed', !$mfa ? 'Keycloak didn\'t ask for your second factor, so this didn\'t count. Set up an authenticator app or passkey in your Keycloak account.'
            : 'That was a different Keycloak account than the one signed in here.');
    }
    authMarkMfa();
    $_SESSION['oidc_mfa'] = true;
    authLogHistory($current['real_user']['username'] ?? $current['username'], $ip, 'reauth');
    header('Location: ' . oidcSafeReturn($flow['return']));
    exit;
}

try {
    $user = oidcFindUser($claims, $linked);
} catch (PDOException $e) {
    error_log('HomeIO OIDC user lookup: ' . $e->getMessage());
    authMessagePage(503, 'Not signed in', 'Signing in is temporarily unavailable.');
}
if (!$user) {
    try {
        $user = oidcProvision($claims);  // a member of HomeIO Users in the directory: their account is made now
    } catch (PDOException $e) {
        error_log('HomeIO OIDC provisioning: ' . $e->getMessage());
    }
}
if (!$user) {
    authLogHistory($name, $ip, 'oidc_no_account');
    authMessagePage(403, 'No HomeIO account', "Keycloak signed you in as \"$name\", but there's no HomeIO account for that user and you're not in the HomeIO Users group. An administrator can add you to it in Active Directory.");
}
if ($linked) authLogHistory($user['username'], $ip, 'oidc_linked');

// Keycloak's realm role decides who's an administrator (HomeIO's view-only screenshot login is never linked)
if ((int)$user['is_admin'] !== $isAdmin) {
    authDb()->prepare("UPDATE users SET is_admin = ? WHERE id = ?")->execute([$isAdmin, $user['id']]);
    $user['is_admin'] = $isAdmin;
}

// As authLoginSucceeded, but logged as "oidc" so Login History shows which way they signed in
authClearFailedLogins($user['username'], $ip);
authLogHistory($user['username'], $ip, 'oidc');
authDb()->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);
if (!authLoginUser($user, 'keycloak')) {
    authMessagePage(403, 'Account turned off', 'Your HomeIO account is turned off. Ask an administrator.');
}
$_SESSION['oidc'] = ['sub' => $claims['sub'], 'sid' => $claims['sid'] ?? null];
$_SESSION['oidc_id_token'] = $idToken;
if ($mfa) {
    authMarkMfa();
    $_SESSION['oidc_mfa'] = true;
}
// Stay signed in on this device, like the Remember me box (ended with the Keycloak session: back-channel logout)
authIssueRememberToken($user['id']);
oidcRecordSession($claims);
header('Location: ' . oidcSafeReturn($flow['return']));
