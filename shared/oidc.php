<?php
// shared/oidc.php - Sign in with Keycloak (OpenID Connect, 2026-12-20). HomeIO is a confidential OIDC client of the
// Keycloak realm "homeio" (deploy/keycloak): Authorization Code flow with PKCE (S256), state and nonce, client secret
// sent over the loopback (HTTP Basic). No OIDC library: the ID token's RS256 signature is checked here against the
// realm's published keys (JWKS), then iss, aud/azp, exp/iat, nonce and auth_time.
//
//   oidc-login.php      -> to Keycloak (?stepup=1: a fresh sign-in, password and second factor, to confirm it's you)
//   oidc-callback.php   -> back from Keycloak: the code is swapped for tokens, the person is signed in (or confirmed)
//   oidc-backchannel-logout.php <- Keycloak: that Keycloak session ended (signed out there, or an admin ended it):
//                          the HomeIO sessions and remember-me logins it started end too
//   logout.php          -> also ends the Keycloak session (RP-initiated logout with id_token_hint)
//
// Accounts: a Keycloak user is a HomeIO user by its subject (users.oidc_sub). The first time, an existing HomeIO account
// with the same username is linked to it (Keycloak's realm has no self-registration: only an administrator makes
// Keycloak users). Nobody is created here. The realm role homeio-admin (the ID token's "roles" claim) decides
// is_admin at each sign-in. A second factor in Keycloak (amr "otp" or "hwk") counts as HomeIO's step-up MFA.
//
// Config ($config['oidc']): enabled, issuer (the public URL, as in the tokens), internal_issuer (the same realm over the
// loopback, for the server's own calls), client_id, secret_file, redirect_uri. Never in the demo.

require_once __DIR__ . '/demo.php';

const OIDC_FLOW_SECONDS = 600;      // a sign-in started at Keycloak must come back within this
const OIDC_CLOCK_SKEW = 60;         // seconds of clock difference allowed on iat/exp
const OIDC_MFA_AMR = ['otp', 'hwk', 'swk', 'mfa'];  // Keycloak's AMR references for a second factor (deploy/keycloak)
const OIDC_STEPUP_MAX_AGE = 120;    // a step-up's auth_time must be this recent

function oidcConfig() {
    global $config;
    $c = $config['oidc'] ?? null;
    if (empty($c['enabled']) || demoMode()) return null;
    return $c;
}

function oidcSecret(array $c) {
    $secret = trim((string)@file_get_contents($c['secret_file'] ?? '/etc/homeio/oidc-client-secret'));
    if (strlen($secret) < 16) throw new RuntimeException('OIDC client secret missing');
    return $secret;
}

// A public endpoint URL (from discovery) as the server reaches it: over the loopback, not out and back through Apache
function oidcInternalUrl(array $c, $url) {
    if (!empty($c['internal_issuer']) && strpos($url, $c['issuer']) === 0) {
        return $c['internal_issuer'] . substr($url, strlen($c['issuer']));
    }
    return $url;
}

function oidcHttp($url, array $post = null, $basicAuth = null) {
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 3,
             CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
             CURLOPT_HTTPHEADER => ['Accept: application/json']];
    if ($post !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
    }
    if ($basicAuth !== null) {
        $opts[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
        $opts[CURLOPT_USERPWD] = $basicAuth;
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $json = is_string($body) ? json_decode($body, true) : null;
    if ($code !== 200 || !is_array($json)) {
        $why = is_array($json) ? ($json['error_description'] ?? $json['error'] ?? '') : curl_error($ch);
        throw new RuntimeException("OIDC request to " . parse_url($url, PHP_URL_PATH) . " failed ($code) $why");
    }
    return $json;
}

// The realm's discovery document (its endpoints), checked to be for the configured issuer
function oidcDiscovery(array $c) {
    static $doc = null;
    if ($doc === null) {
        $doc = oidcHttp(oidcInternalUrl($c, $c['issuer'] . '/.well-known/openid-configuration'));
        if (($doc['issuer'] ?? '') !== $c['issuer']) throw new RuntimeException('OIDC discovery: wrong issuer');
    }
    return $doc;
}

function oidcB64UrlDecode($s) {
    $out = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    if ($out === false) throw new RuntimeException('Bad base64url');
    return $out;
}

function oidcB64Url($bin) {
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

// An RSA public key (JWK n, e) as PEM: DER SubjectPublicKeyInfo built by hand
function oidcRsaPem($n, $e) {
    $int = function ($bytes) {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || ord($bytes[0]) > 0x7f) $bytes = "\0" . $bytes;
        return "\x02" . oidcDerLength(strlen($bytes)) . $bytes;
    };
    $rsaKey = $int(oidcB64UrlDecode($n)) . $int(oidcB64UrlDecode($e));
    $rsaKey = "\x30" . oidcDerLength(strlen($rsaKey)) . $rsaKey;
    $bitString = "\x03" . oidcDerLength(strlen($rsaKey) + 1) . "\0" . $rsaKey;
    $algorithm = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";  // rsaEncryption, NULL
    $spki = "\x30" . oidcDerLength(strlen($algorithm . $bitString)) . $algorithm . $bitString;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function oidcDerLength($len) {
    if ($len < 0x80) return chr($len);
    $bytes = ltrim(pack('N', $len), "\0");
    return chr(0x80 | strlen($bytes)) . $bytes;
}

// A signed JWT from the realm: signature (RS256, a key from its JWKS by kid), issuer and audience. Returns the claims.
function oidcVerifyJwt(array $c, $jwt) {
    $parts = explode('.', (string)$jwt);
    if (count($parts) !== 3) throw new RuntimeException('Not a JWT');
    $header = json_decode(oidcB64UrlDecode($parts[0]), true);
    $claims = json_decode(oidcB64UrlDecode($parts[1]), true);
    if (!is_array($header) || !is_array($claims)) throw new RuntimeException('Bad JWT');
    if (($header['alg'] ?? '') !== 'RS256') throw new RuntimeException('Unexpected JWT algorithm');  // never "none" or HS*

    $jwks = oidcHttp(oidcInternalUrl($c, oidcDiscovery($c)['jwks_uri']));
    $key = null;
    foreach ($jwks['keys'] ?? [] as $k) {
        if (($k['kid'] ?? null) === ($header['kid'] ?? '') && ($k['kty'] ?? '') === 'RSA' && ($k['use'] ?? 'sig') === 'sig') {
            $key = $k;
            break;
        }
    }
    if (!$key) throw new RuntimeException('JWT signed with an unknown key');
    $ok = openssl_verify($parts[0] . '.' . $parts[1], oidcB64UrlDecode($parts[2]), oidcRsaPem($key['n'], $key['e']), OPENSSL_ALGO_SHA256);
    if ($ok !== 1) throw new RuntimeException('JWT signature invalid');

    if (($claims['iss'] ?? '') !== $c['issuer']) throw new RuntimeException('JWT from the wrong issuer');
    $aud = (array)($claims['aud'] ?? []);
    if (!in_array($c['client_id'], $aud, true)) throw new RuntimeException('JWT not for this client');
    if (count($aud) > 1 && ($claims['azp'] ?? '') !== $c['client_id']) throw new RuntimeException('JWT azp mismatch');
    $now = time();
    if (isset($claims['iat']) && $claims['iat'] > $now + OIDC_CLOCK_SKEW) throw new RuntimeException('JWT issued in the future');
    if (!isset($claims['sub']) || !is_string($claims['sub']) || $claims['sub'] === '') throw new RuntimeException('JWT has no subject');
    return $claims;
}

// The ID token from a sign-in: as above, plus not expired, our nonce, and an auth_time
function oidcVerifyIdToken(array $c, $jwt, $nonce) {
    $claims = oidcVerifyJwt($c, $jwt);
    if (!isset($claims['exp']) || $claims['exp'] < time() - OIDC_CLOCK_SKEW) throw new RuntimeException('ID token expired');
    if (!is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])) throw new RuntimeException('ID token nonce mismatch');
    if (!isset($claims['auth_time'])) throw new RuntimeException('ID token has no auth_time');
    return $claims;
}

// Did this sign-in prove a second factor at Keycloak?
function oidcProvedMfa(array $claims) {
    return (bool)array_intersect(OIDC_MFA_AMR, (array)($claims['amr'] ?? []));
}

// ---- Starting a sign-in (oidc-login.php)
function oidcAuthorizeUrl(array $c, $stepUp, $return) {
    authStartSession();
    $state = oidcB64Url(random_bytes(24));
    $nonce = oidcB64Url(random_bytes(24));
    $verifier = oidcB64Url(random_bytes(48));
    $_SESSION['oidc_flow'] = ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'at' => time(),
                              'stepup' => (bool)$stepUp, 'return' => $return];
    $params = [
        'response_type' => 'code',
        'client_id' => $c['client_id'],
        'redirect_uri' => $c['redirect_uri'],
        'scope' => 'openid',
        'state' => $state,
        'nonce' => $nonce,
        'code_challenge' => oidcB64Url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
    ];
    if ($stepUp) {
        $params['prompt'] = 'login';  // a fresh sign-in at Keycloak, not its SSO cookie
        $params['max_age'] = 0;
    }
    return oidcDiscovery($c)['authorization_endpoint'] . '?' . http_build_query($params);
}

// A same-site page to go back to (only HomeIO's own pages)
function oidcSafeReturn($url) {
    $url = (string)$url;
    $base = authCookiePath();
    if ($url === '' || strpos($url, $base) !== 0 || strpos($url, '//') !== false || preg_match('/[\x00-\x1f\\\\]/', $url)) {
        return $base;
    }
    return $url;
}

// ---- Back from Keycloak (oidc-callback.php): the code swapped for tokens. Returns [claims, id_token].
function oidcFinish(array $c, array $query) {
    authStartSession();
    $flow = $_SESSION['oidc_flow'] ?? null;
    unset($_SESSION['oidc_flow']);
    if (!$flow || time() - $flow['at'] > OIDC_FLOW_SECONDS) throw new OidcUserError('That sign-in took too long or was already used. Try again.');
    if (!is_string($query['state'] ?? null) || !hash_equals($flow['state'], $query['state'])) throw new RuntimeException('OIDC state mismatch');
    if (isset($query['error'])) {
        throw new OidcUserError($query['error'] === 'access_denied' ? 'Sign-in was canceled.' : 'Keycloak couldn\'t sign you in.');
    }
    if (!is_string($query['code'] ?? null) || $query['code'] === '') throw new RuntimeException('OIDC callback without a code');

    $tokens = oidcHttp(oidcInternalUrl($c, oidcDiscovery($c)['token_endpoint']), [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'redirect_uri' => $c['redirect_uri'],
        'code_verifier' => $flow['verifier'],
    ], rawurlencode($c['client_id']) . ':' . rawurlencode(oidcSecret($c)));
    if (($tokens['token_type'] ?? '') === '' || empty($tokens['id_token'])) throw new RuntimeException('OIDC token reply without an ID token');
    $claims = oidcVerifyIdToken($c, $tokens['id_token'], $flow['nonce']);
    return [$claims, $tokens['id_token'], $flow];
}

class OidcUserError extends RuntimeException {}

// The HomeIO account for these claims. By subject (Keycloak's user id); else by the Active Directory objectGUID (the
// ad_guid claim: Keycloak's LDAP_ID), which never changes even if Keycloak re-imports the user under a new id - then the
// link moves to the new id; else (once) an unlinked account with the same username. The GUID is recorded as it's seen.
function oidcFindUser(array $claims, &$linked) {
    $pdo = authDb();
    $linked = false;
    $guid = is_string($claims['ad_guid'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', $claims['ad_guid']) ? strtolower($claims['ad_guid']) : null;
    $stmt = $pdo->prepare("SELECT id, username, is_admin, oidc_ad_guid FROM users WHERE oidc_sub = ?");
    $stmt->execute([$claims['sub']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user && $guid) {
        $stmt = $pdo->prepare("SELECT id, username, is_admin, oidc_ad_guid FROM users WHERE oidc_ad_guid = ?");
        $stmt->execute([$guid]);
        if ($user = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $pdo->prepare("UPDATE users SET oidc_sub = ? WHERE id = ?")->execute([$claims['sub'], $user['id']]);
            error_log("HomeIO OIDC: {$user['username']} relinked to a new Keycloak id by their AD objectGUID");
        }
    }
    if (!$user) {
        $name = (string)($claims['preferred_username'] ?? '');
        if ($name === '') return null;
        $stmt = $pdo->prepare("SELECT id, username, is_admin, oidc_ad_guid FROM users WHERE username = ? AND oidc_sub IS NULL");
        $stmt->execute([$name]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) return null;
        $set = $pdo->prepare("UPDATE users SET oidc_sub = ? WHERE id = ? AND oidc_sub IS NULL");
        $set->execute([$claims['sub'], $user['id']]);
        if ($set->rowCount() !== 1) return null;
        $linked = true;
    }
    if ($guid && $user['oidc_ad_guid'] !== $guid) {
        $pdo->prepare("UPDATE users SET oidc_ad_guid = ? WHERE id = ?")->execute([$guid, $user['id']]);
    }
    unset($user['oidc_ad_guid']);
    return $user;
}

// ---- Keycloak sessions -> HomeIO sessions (auth_sessions, shared/sessions.php), for back-channel logout
function oidcRecordSession(array $claims) {
    if (empty($_SESSION['auth_session_id'])) return;
    authDb()->prepare("UPDATE auth_sessions SET oidc_sid = ?, oidc_sub = ? WHERE id = ?")
        ->execute([(string)($claims['sid'] ?? ''), $claims['sub'], $_SESSION['auth_session_id']]);
}

// End the HomeIO side of a Keycloak session (by sid, or every session of a subject). Returns the user ids it signed out.
function oidcEndSessions($sid, $sub) {
    $pdo = authDb();
    if ($sid !== null && $sid !== '') {
        $stmt = $pdo->prepare("SELECT * FROM auth_sessions WHERE oidc_sid = ? AND ended_at IS NULL");
        $stmt->execute([$sid]);
    } else {
        $stmt = $pdo->prepare("SELECT * FROM auth_sessions WHERE oidc_sub = ? AND ended_at IS NULL");
        $stmt->execute([$sub]);
    }
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // (Keycloak's own request: no session of its own to keep; no cookie is sent back)
    ini_set('session.use_cookies', '0');
    foreach ($rows as $row) sessionsEndRow($row, 'keycloak_logout', 'Keycloak');
    return array_values(array_unique(array_map(fn($r) => (int)$r['user_id'], $rows)));
}

// ---- Just-in-time provisioning (2026-12-20): someone Keycloak signs in who has no HomeIO account yet gets one, if the
// directory says they belong (the ID token's groups include OIDC_USERS_GROUP: AD's "HomeIO Users", through Keycloak).
// It starts with no rooms or cameras (least privilege) until an administrator gives them some; administrators are
// alerted. Leaving the group, or being disabled in AD, turns the account off again (scripts/directory_sync.php).
const OIDC_USERS_GROUP = 'HomeIO Users';
const OIDC_ADMIN_ROLE = 'homeio-admin';

function oidcProvision(array $claims) {
    $groups = array_map(fn($g) => ltrim((string)$g, '/'), (array)($claims['groups'] ?? []));
    $name = (string)($claims['preferred_username'] ?? '');
    if (!in_array(OIDC_USERS_GROUP, $groups, true) || !preg_match('/^[A-Za-z0-9._-]{1,50}$/', $name)) return null;
    $pdo = authDb();
    $exists = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
    $exists->execute([$name]);
    if ($exists->fetchColumn()) return null;  // a local account of that name that's linked to someone else: never merged
    $isAdmin = in_array(OIDC_ADMIN_ROLE, (array)($claims['roles'] ?? []), true) ? 1 : 0;
    // No usable password: this account signs in through Keycloak (an administrator can set one later in Users)
    $guid = is_string($claims['ad_guid'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', $claims['ad_guid']) ? strtolower($claims['ad_guid']) : null;
    $pdo->prepare("INSERT INTO users (username, password, is_admin, rooms, cameras, oidc_sub, oidc_ad_guid, provisioned_by)
                   VALUES (?, ?, ?, '[]', '[]', ?, ?, 'keycloak')")
        ->execute([$name, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $isAdmin, $claims['sub'], $guid]);
    $user = ['id' => (int)$pdo->lastInsertId(), 'username' => $name, 'is_admin' => $isAdmin];
    authLogHistory($name, $_SERVER['REMOTE_ADDR'] ?? '', 'oidc_provisioned');
    require_once __DIR__ . '/notify.php';
    sendNotification('HomeIO account created', "$name signed in with Keycloak for the first time, so HomeIO made their account"
        . ($isAdmin ? ' (an administrator, from the HomeIO Admins group)' : '') . '. It has no rooms or cameras yet: give them some in Users.',
        3, ['bust_in_silhouette'], 'security');
    return $user;
}

// The end-session URL for logout.php (null when this session didn't come from Keycloak)
function oidcLogoutUrl($idToken) {
    $c = oidcConfig();
    if (!$c || !$idToken) return null;
    try {
        $end = oidcDiscovery($c)['end_session_endpoint'] ?? null;
    } catch (Throwable $e) {
        error_log('HomeIO OIDC logout: ' . $e->getMessage());
        return null;
    }
    if (!$end) return null;
    return $end . '?' . http_build_query(['id_token_hint' => $idToken, 'client_id' => $c['client_id'],
        'post_logout_redirect_uri' => $c['post_logout_redirect_uri'] ?? 'https://rotorcoder.com' . authCookiePath() . 'login.php']);
}
