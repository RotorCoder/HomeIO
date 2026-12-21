<?php
// auth.php - Session and "remember me" authentication shared by every entry point

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/shared/sessions.php';  // signed-in devices: auth_sessions

const AUTH_VERSION = 2;                 // sessions created before this scheme are rejected
const REMEMBER_COOKIE = 'homeio_remember';
const REMEMBER_DAYS = 30;
const REMEMBER_GRACE_SECONDS = 300;    // the previous validator still works this long after a rotation
const MAX_FAILED_LOGINS = 5;            // per username + IP ...
const FAILED_LOGIN_WINDOW_MINUTES = 15; // ... within this window

function authDb() {
    global $config;
    static $pdo = null;

    if ($pdo === null) {
        $db = $config['db_config'];
        $pdo = new PDO(
            "mysql:host={$db['host']};dbname={$db['dbname']};charset=utf8mb4",
            $db['user'],
            $db['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }
    return $pdo;
}

// The path HomeIO's cookies are scoped to: /homeio/, or the demo's own (config.php cookie_path; shared/demo.php)
function authCookiePath() {
    global $config;
    return $config['cookie_path'] ?? '/homeio/';
}

function authStartSession() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_only_cookies', 1);
    ini_set('session.use_strict_mode', 1);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => authCookiePath(),
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
}

function authSetRememberCookie($value, $expires) {
    setcookie(REMEMBER_COOKIE, $value, [
        'expires'  => $expires,
        'path'     => authCookiePath(),
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}

// Establish a fresh session for $user (row with id, username, is_admin). $method: how they proved who they are
// (password, password+code, passkey, keycloak, demo; remember = a remembered device, $rememberSelector its token).
// A turned-off account (users.disabled_at: directory sync, an administrator) gets no session: false.
function authLoginUser(array $user, $method = 'password', $rememberSelector = null) {
    authStartSession();
    if (authAccountDisabled($user['id'])) {
        $_SESSION = [];
        authLogHistory($user['username'], $_SERVER['REMOTE_ADDR'] ?? '', 'disabled');
        return false;
    }
    session_regenerate_id(true);
    $_SESSION = [
        'auth_version' => AUTH_VERSION,
        'user_id'      => (int)$user['id'],
        'username'     => $user['username'],
        'is_admin'     => (int)$user['is_admin']
    ];
    sessionsStarted($user, $method, $rememberSelector);
    return true;
}

// Keycloak only (2026-12-20, $config['oidc']['only']): people sign in through Keycloak - its password plus an
// authenticator code, or a passkey - and nowhere else. HomeIO's own password form, codes and passkeys are refused. The
// one exception: the view-only screenshot account, from this server itself (HomeIO's own screenshot tool).
function authKeycloakOnly() {
    global $config;
    require_once __DIR__ . '/shared/demo.php';
    return !empty($config['oidc']['enabled']) && !empty($config['oidc']['only']) && !demoMode();
}

function authFromThisServer() {
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
}

function authLocalLoginAllowed($username) {
    global $config;
    if (!authKeycloakOnly()) return true;
    $shot = $config['screenshot_user']['username'] ?? null;
    return $shot !== null && strcasecmp((string)$username, $shot) === 0 && authFromThisServer();
}

// Turned off (directory sync: left HomeIO Users or disabled in AD; or by an administrator)?
function authAccountDisabled($userId) {
    try {
        $stmt = authDb()->prepare("SELECT disabled_at IS NOT NULL FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        return (bool)$stmt->fetchColumn();
    } catch (PDOException $e) {
        return false;  // the column not there yet (a database without it): nothing is turned off
    }
}

// ---- Step-up MFA (zero trust, 2026-12-19): sensitive actions need a fresh proof of a second factor, not just a session.
// A TOTP code or a passkey (login.php, passkey.php, reauth.php) stamps the session with mfa_at. Admin changes (api-proxy.php
// ADMIN_ENDPOINTS writes, View as, Frigate admin sign-in) and changes to sign-in methods need it within MFA_FRESH_SECONDS,
// else they get 403 {reauth: true} and the page asks "Confirm it's you" (js/reauth.js). A session restored from the
// remember-me cookie, or a password-only sign-in, has no stamp. Administrators must have two-factor or a passkey at all
// (403 {mfa_setup: true} otherwise); they can still set one up (account-2fa.php, passkey.php), so no one is locked out.
const MFA_FRESH_SECONDS = 600;

function authMarkMfa() {
    authStartSession();
    $_SESSION['mfa_at'] = time();
}

function authMfaFresh() {
    authStartSession();
    return time() - (int)($_SESSION['mfa_at'] ?? 0) <= MFA_FRESH_SECONDS;
}

// The person really signed in (the admin, during View as)
function authRealUserId(array $user) {
    return (int)($user['real_user']['id'] ?? $user['id']);
}

// Has this account a second factor: two-factor codes on, or at least one passkey?
function authHasMfa($userId) {
    $stmt = authDb()->prepare("SELECT (SELECT totp_enabled FROM users WHERE id = ?) AS totp,
                                      (SELECT COUNT(*) FROM user_passkeys WHERE user_id = ?) AS passkeys");
    $stmt->execute([$userId, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    // ...or this session came from Keycloak, whose realm makes everyone set up a second factor (shared/oidc.php): it can
    // confirm with a fresh Keycloak sign-in (js/reauth.js "Confirm with Keycloak")
    return !empty($row['totp']) || (int)$row['passkeys'] > 0 || !empty($_SESSION['oidc_mfa']) || !empty($_SESSION['oidc']);
}

function authMfaReply(array $body) {
    http_response_code(403);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['success' => false] + $body);
    exit;
}

// An administrator must have a second factor set up (else 403 {mfa_setup: true})
function authRequireMfaEnrolled(array $user) {
    if (!authHasMfa(authRealUserId($user))) {
        authMfaReply(['mfa_setup' => true, 'error' => 'Administrators need two-factor sign-in or a passkey: set one up in Account']);
    }
}

// A sensitive action: a second factor proven in the last MFA_FRESH_SECONDS (else 403 {reauth: true}). $setupRequired:
// an account with no second factor is refused (admins) rather than let through (a user setting up their first one)
function authRequireRecentMfa(array $user, $setupRequired = true) {
    if (authMfaFresh()) return;
    if (!authHasMfa(authRealUserId($user))) {
        if (!$setupRequired) return;
        authRequireMfaEnrolled($user);
    }
    authMfaReply(['reauth' => true, 'error' => 'Confirm it\'s you first']);
}

// ---- Admin gate (zero trust, 2026-12-19): the admin tools that aren't HomeIO pages - Frigate (:8971), Zigbee2MQTT
// (:8090) and phpMyAdmin (/phpMyAdmin) - sit behind Apache, which lets a request through only with this cookie: an
// HMAC-signed "user id + expiry" that HomeIO hands an administrator after a fresh second factor (admin-gate.php,
// frigate-sso.php). Apache checks it on every request (RewriteMap prg, deploy/homeio-gate-map), along with the user
// still being an administrator. Being on the home network is no longer enough. The key is /etc/homeio/gate.key:
// replacing it signs everyone out of the admin tools.
const GATE_COOKIE = 'homeio_gate';
const GATE_HOURS = 8;
const GATE_KEY_FILE = '/etc/homeio/gate.key';

// May this user open the admin tools? An administrator (not the view-only login, not during View as)
function authGateAdmin(array $user) {
    return !empty($user['is_admin']) && !isset($user['real_user']);
}

function authIssueGateCookie(array $user) {
    $key = trim((string)@file_get_contents(GATE_KEY_FILE));
    if (strlen($key) < 32) {
        error_log('HomeIO admin gate: ' . GATE_KEY_FILE . ' is missing or too short');
        return false;
    }
    $expires = time() + GATE_HOURS * 3600;
    $payload = 'v1.' . (int)$user['id'] . '.' . $expires;
    setcookie(GATE_COOKIE, (int)$user['id'] . '.' . $expires . '.' . hash_hmac('sha256', $payload, $key), [
        'expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'
    ]);
    return true;
}

// A page that asks "Confirm it's you" (js/reauth.js) and opens itself again once confirmed; $cancelUrl if cancelled
function authStepUpPage($cancelUrl) {
    session_write_close();
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    $v = @filemtime(__DIR__ . '/js/reauth.js') . @filemtime(__DIR__ . '/js/webauthn.js') . @filemtime(__DIR__ . '/js/stepup-page.js');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
       . '<title>Confirm it\'s you - HomeIO</title><style>body{background:#181818;margin:0}</style></head>'
       . '<body data-cancel="' . htmlspecialchars($cancelUrl, ENT_QUOTES) . '">'
       . "<script src=\"js/webauthn.js?v=$v\"></script><script src=\"js/reauth.js?v=$v\"></script>"
       . "<script src=\"js/stepup-page.js?v=$v\"></script>"
       . '</body></html>';
    exit;
}

// A plain message page (admin-gate.php, frigate-sso.php)
function authMessagePage($code, $title, $text) {
    http_response_code($code);
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
       . '<title>' . htmlspecialchars($title) . ' - HomeIO</title><style>body{background:#181818;color:#e6e6e6;font-family:-apple-system,'
       . 'BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;display:flex;justify-content:center;align-items:center;min-height:100vh;margin:0;padding:1rem;'
       . 'box-sizing:border-box}div{background:#242424;border:1px solid #3a3a3a;border-radius:8px;padding:1.5rem;max-width:380px}h1{font-size:1.2rem;'
       . 'margin:0 0 .5rem}p{color:#b0b0b0;line-height:1.4}a{color:#d4d4d4}</style></head><body><div><h1>' . htmlspecialchars($title)
       . '</h1><p>' . htmlspecialchars($text) . '</p><p><a href="index.php">Back to HomeIO</a></p></div></body></html>';
    exit;
}

// Create a persistent login: the cookie holds selector:validator, the DB holds only a hash of the validator
function authIssueRememberToken($userId) {
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $expires = time() + REMEMBER_DAYS * 86400;

    $stmt = authDb()->prepare("
        INSERT INTO user_sessions
        (user_id, token, refresh_token, user_agent, ip_address, created_at, expires_at, last_active_at, is_active)
        VALUES (?, ?, ?, ?, ?, NOW(), FROM_UNIXTIME(?), NOW(), 1)
    ");
    $stmt->execute([
        $userId,
        $selector,
        hash('sha256', $validator),
        substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
        $_SERVER['REMOTE_ADDR'] ?? null,
        $expires
    ]);

    authSetRememberCookie("$selector:$validator", $expires);
    sessionsAttachRemember($selector);
    return $selector;
}

// Restore a session from the remember-me cookie, rotating the validator on every use.
// Requests sent together (a phone page waking up fires several) all carry the same cookie: the first
// rotates it, and the rest still get in with the previous validator for REMEMBER_GRACE_SECONDS.
function authTryRememberCookie() {
    $cookie = $_COOKIE[REMEMBER_COOKIE] ?? '';
    if (!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $cookie, $m)) {
        return null;
    }
    [, $selector, $validator] = $m;

    $pdo = authDb();
    $pdo->exec("ALTER TABLE user_sessions
        ADD COLUMN IF NOT EXISTS prev_refresh_token VARCHAR(255) NULL,
        ADD COLUMN IF NOT EXISTS rotated_at DATETIME NULL");
    $stmt = $pdo->prepare("
        SELECT us.id AS session_id, us.refresh_token, us.prev_refresh_token,
               us.rotated_at > NOW() - INTERVAL ? SECOND AS in_grace, u.id, u.username, u.is_admin, u.rooms, u.cameras, u.hidden_pages, u.my_hidden_rooms, u.temp_unit, u.room_order
        FROM user_sessions us
        JOIN users u ON u.id = us.user_id
        WHERE us.token = ? AND us.is_active = 1 AND us.expires_at > NOW() AND u.disabled_at IS NULL
    ");
    $stmt->execute([REMEMBER_GRACE_SECONDS, $selector]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        authSetRememberCookie('', time() - 3600);
        return null;
    }

    $hash = hash('sha256', $validator);
    if (hash_equals($row['refresh_token'], $hash)) {
        $newValidator = bin2hex(random_bytes(32));
        $expires = time() + REMEMBER_DAYS * 86400;
        $rotate = $pdo->prepare("
            UPDATE user_sessions
            SET prev_refresh_token = refresh_token, refresh_token = ?, rotated_at = NOW(),
                expires_at = FROM_UNIXTIME(?), last_active_at = NOW()
            WHERE id = ? AND refresh_token = ?
        ");
        $rotate->execute([hash('sha256', $newValidator), $expires, $row['session_id'], $hash]);
        // No row changed means a parallel request rotated it first; its response sets the new cookie
        if ($rotate->rowCount() > 0) {
            authSetRememberCookie("$selector:$newValidator", $expires);
        }
    } elseif (!($row['in_grace'] && $row['prev_refresh_token'] && hash_equals($row['prev_refresh_token'], $hash))) {
        // An old validator outside the grace window means the cookie was copied and already used: revoke it
        $pdo->prepare("UPDATE user_sessions SET is_active = 0 WHERE id = ?")->execute([$row['session_id']]);
        authSetRememberCookie('', time() - 3600);
        return null;
    }

    if (!authLoginUser($row, 'remember', $selector)) return null;
    return $row;
}

// Returns the logged-in user (id, username, is_admin) or null
function authCurrentUser() {
    authStartSession();
    // From outside the allowed countries (the US; shared/ip_guard.php, a second wall behind the firewall's), nobody is
    // signed in: a stolen cookie or remember-me token can't be used from abroad
    if (!authFromAllowedCountry()) return null;

    if (($_SESSION['auth_version'] ?? null) === AUTH_VERSION && isset($_SESSION['user_id'])) {
        // Re-check the account so deleted users and demoted admins lose access immediately
        // (a turned-off account is out at its next request: users.disabled_at)
        $stmt = authDb()->prepare("SELECT id, username, is_admin, rooms, cameras, hidden_pages, my_hidden_rooms, temp_unit, room_order FROM users WHERE id = ? AND disabled_at IS NULL");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user) {
            $_SESSION['is_admin'] = (int)$user['is_admin'];
            sessionsTouch();
            return authViewAsTarget($user);
        }
    }

    // Not signed in: start clean, but keep a sign-in waiting for its two-factor code (login.php, shared/totp.php)
    $_SESSION = isset($_SESSION['pending_2fa']) ? ['pending_2fa' => $_SESSION['pending_2fa']] : [];
    return authTryRememberCookie();
}

// The rooms a user may see (Users > a user > Rooms): a list of room ids, or null for every room. Admins (and the
// view-only screenshot login) always see every room. api-proxy.php passes the list to the API (X-HomeIO-Rooms),
// which leaves everything else out and refuses the rest (api/index.php roomAccess*)
function authUserRooms($user) {
    if (!$user || $user['is_admin'] || authViewOnlyAdmin($user)) return null;
    $rooms = json_decode((string)($user['rooms'] ?? ''), true);
    return is_array($rooms) ? array_values(array_unique(array_map('intval', $rooms))) : null;
}

// The cameras a user may watch (Users > a user > Cameras): a list of camera ids, or null for the cameras in the
// rooms they see (every camera for someone who sees every room). Admins can always watch every camera.
function authUserCameras($user) {
    if (!$user || $user['is_admin'] || authViewOnlyAdmin($user)) return null;
    $cameras = json_decode((string)($user['cameras'] ?? ''), true);
    return is_array($cameras) ? array_values(array_unique(array_map('strval', $cameras))) : null;
}

// The user's own room order (Rooms arrows, or Users > a user > Room order): room ids, or null for the shared order
function authUserRoomOrder($user) {
    $order = json_decode((string)($user['room_order'] ?? ''), true);
    return is_array($order) ? array_values(array_map('intval', $order)) : null;
}

// The headers that tell the API a request is limited to some rooms and/or cameras (none for someone unlimited), and
// the user's own room order (X-HomeIO-Room-Order: the API sorts the room lists it sends by it)
function authRoomsHeader($user) {
    $headers = [];
    if (($order = authUserRoomOrder($user)) !== null) $headers[] = 'X-HomeIO-Room-Order: ' . json_encode($order);
    if (($rooms = authUserRooms($user)) !== null) $headers[] = 'X-HomeIO-Rooms: ' . json_encode($rooms);
    if (($cameras = authUserCameras($user)) !== null) $headers[] = 'X-HomeIO-Cameras: ' . json_encode($cameras);
    return $headers;
}

// May this user watch this camera? Their chosen cameras (Users > Cameras) if they have a list; else whether it's
// in one of their rooms (Rooms > a room's cameras, settings.camera_rooms); always for a user who sees every room
function authCameraAllowed($user, $cameraId) {
    $cameras = authUserCameras($user);
    if ($cameras !== null) return in_array((string)$cameraId, $cameras, true);  // chosen one by one
    $rooms = authUserRooms($user);
    if ($rooms === null) return true;
    $stmt = authDb()->prepare("SELECT value FROM settings WHERE name = 'camera_rooms'");
    $stmt->execute();
    $cameraRooms = json_decode((string)$stmt->fetchColumn(), true) ?: [];
    return (bool)array_intersect(array_map('intval', (array)($cameraRooms[$cameraId] ?? [])), $rooms);
}

// For pages that show the whole house (the house map): a user who sees only some rooms gets a 403
function authRequireAllRooms($user, $cameras = false) {
    if (authUserRooms($user) === null && (!$cameras || authUserCameras($user) === null)) return;
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Not available for your account']);
    exit;
}

// View as (Users > a user > View as): an administrator sees and uses HomeIO exactly as that user would - their
// rooms, their menus, no admin screens - until they stop (view-as.php). Only for the session it was started in. The
// user returned carries real_user (the admin) so the Activity log and the banner can say who it really is.
function authViewAsTarget(array $user) {
    $targetId = (int)($_SESSION['view_as'] ?? 0);
    if (!$targetId) return $user;
    if (!$user['is_admin'] || $targetId === (int)$user['id']) {
        unset($_SESSION['view_as']);
        return $user;
    }
    $stmt = authDb()->prepare("SELECT id, username, is_admin, rooms, cameras, hidden_pages, my_hidden_rooms, temp_unit, room_order FROM users WHERE id = ?");
    $stmt->execute([$targetId]);
    $target = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        unset($_SESSION['view_as']);
        return $user;
    }
    $target['real_user'] = ['id' => (int)$user['id'], 'username' => $user['username']];
    return $target;
}

// The name for the Activity log: "sjones (as Mel)" while viewing as someone
function authActingName($user) {
    $name = $user['username'];
    return isset($user['real_user']) ? $user['real_user']['username'] . " (as $name)" : $name;
}

// Pages hidden from a user (Users > a user > Pages): 'cameras' (the Cameras page), 'map' (the whole House Map) and
// the House Map's views 'map-temps', 'map-cameras', 'map-devices'. Its Cameras and Devices views show the whole
// house, so they're always hidden from someone who sees only some rooms; such a user gets no House Map at all until
// an admin sets their pages (then the Temps view is theirs if ticked). With every view hidden, the map is too.
// Never anything for admins.
const AUTH_PAGES = ['cameras', 'map', 'map-temps', 'map-cameras', 'map-devices'];
const AUTH_MAP_VIEWS = ['map-temps', 'map-cameras', 'map-devices'];
function authUserHiddenPages($user) {
    if (!$user || $user['is_admin'] || authViewOnlyAdmin($user)) return [];
    $saved = json_decode((string)($user['hidden_pages'] ?? ''), true);
    $pages = array_values(array_intersect(is_array($saved) ? $saved : [], AUTH_PAGES));
    if (authUserRooms($user) !== null) {
        $pages = array_merge($pages, ['map-cameras', 'map-devices']);
        if (!is_array($saved)) $pages[] = 'map';  // never set: no House Map
    }
    if (!array_diff(AUTH_MAP_VIEWS, $pages)) $pages[] = 'map';
    if (in_array('map', $pages, true)) $pages = array_merge($pages, AUTH_MAP_VIEWS);
    return array_values(array_unique($pages));
}

// For a page's own files (house-map-image.php): a 403 when it's hidden from this user
function authRequireVisiblePage($user, $page) {
    if (!in_array($page, authUserHiddenPages($user), true)) return;
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Not available for your account']);
    exit;
}

// Rooms the user left off their own tabs (Rooms > Show in my tabs, my-rooms.php): only what they see
function authUserMyHiddenRooms($user) {
    $rooms = json_decode((string)($user['my_hidden_rooms'] ?? ''), true);
    return is_array($rooms) ? array_values(array_map('intval', $rooms)) : [];
}

// For footage of every camera (frigate.php): also refused to a user who may watch only some cameras
function authRequireAllCameras($user) {
    authRequireAllRooms($user, true);
}

// Is this request from the allowed countries (or a private network)? shared/ip_guard.php
function authFromAllowedCountry() {
    require_once __DIR__ . '/shared/ip_guard.php';
    return ipGuardCountryAllowed((string)($_SERVER['REMOTE_ADDR'] ?? ''));
}

// For pages: send anonymous visitors to the login form
function authRequirePage() {
    $user = authCurrentUser();
    if (!$user) {
        header('Location: login.php');
        exit;
    }
    return $user;
}

// View-only admin: the screenshot login (config.php $config['screenshot_user']) sees every menu an admin sees, so
// its pages can be checked, but can't do anything only an admin may (users, services, reboot)
function authViewOnlyAdmin($user) {
    global $config;
    $name = $config['screenshot_user']['username'] ?? null;
    return $user && !$user['is_admin'] && $name !== null && $user['username'] === $name;
}

// For JSON endpoints: reply 401/403 instead of redirecting. $viewOk: an admin endpoint that only reads, which a
// view-only admin may use too
function authRequireApi($adminOnly = false, $viewOk = false) {
    $user = authCurrentUser();
    if (!$user || ($adminOnly && !$user['is_admin'] && !($viewOk && authViewOnlyAdmin($user)))) {
        http_response_code($user ? 403 : 401);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'error'   => $user ? 'Administrator access required' : 'Authentication required'
        ]);
        exit;
    }
    return $user;
}

function authTooManyFailedLogins($username, $ip) {
    $stmt = authDb()->prepare("
        SELECT COUNT(*) FROM login_attempts
        WHERE username = ? AND ip_address = ? AND attempted_at > NOW() - INTERVAL ? MINUTE
    ");
    $stmt->execute([$username, $ip, FAILED_LOGIN_WINDOW_MINUTES]);
    return $stmt->fetchColumn() >= MAX_FAILED_LOGINS;
}

function authRecordFailedLogin($username, $ip) {
    authDb()->prepare("INSERT INTO login_attempts (username, ip_address) VALUES (?, ?)")
        ->execute([substr($username, 0, 50), $ip]);
}

function authClearFailedLogins($username, $ip) {
    authDb()->prepare("DELETE FROM login_attempts WHERE username = ? AND ip_address = ?")
        ->execute([$username, $ip]);
}

// Permanent audit trail of every login attempt (purged after 90 days by cleanup-sessions.php).
// Never let a logging failure block a login.
function authLogHistory($username, $ip, $result) {
    try {
        authDb()->prepare("
            INSERT INTO login_history (username, ip_address, result, user_agent) VALUES (?, ?, ?, ?)
        ")->execute([
            substr($username, 0, 50),
            $ip,
            $result,
            substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255)
        ]);
    } catch (PDOException $e) {
        error_log('HomeIO login history error: ' . $e->getMessage());
    }
}

// Check credentials; returns the user row or null. Throttles repeated failures.
function authAttemptLogin($username, $password, &$error) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';

    if (!authFromAllowedCountry()) {
        $error = 'Signing in isn\'t available from your location.';
        authLogHistory($username, $ip, 'blocked');
        return null;
    }

    if (!authLocalLoginAllowed($username)) {
        $error = 'Sign in with Keycloak.';
        authLogHistory($username, $ip, 'blocked');
        return null;
    }

    if (authTooManyFailedLogins($username, $ip)) {
        $error = 'Too many failed attempts. Try again in ' . FAILED_LOGIN_WINDOW_MINUTES . ' minutes.';
        authLogHistory($username, $ip, 'blocked');
        return null;
    }

    $stmt = authDb()->prepare("SELECT id, username, password, is_admin, totp_enabled, disabled_at FROM users WHERE username = ?");
    $stmt->execute([$username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($password, $user['password'])) {
        authRecordFailedLogin($username, $ip);
        authLogHistory($username, $ip, $user ? 'bad_password' : 'unknown_user');
        $error = 'Invalid username or password';
        return null;
    }

    unset($user['password']);
    if (!empty($user['disabled_at'])) {
        // Right password, but the account is turned off
        authLogHistory($username, $ip, 'disabled');
        $error = 'This account is turned off. Ask an administrator.';
        return null;
    }
    unset($user['disabled_at']);
    if (!empty($user['totp_enabled'])) {
        // Two-factor on (shared/totp.php): the password was right, but they're not in until the code is (login.php)
        authLogHistory($username, $ip, 'password_ok');
        $user['needs_2fa'] = true;
        return $user;
    }
    authLoginSucceeded($user);
    return $user;
}

// The last step of signing in passed (the password, or the two-factor code after it)
function authLoginSucceeded(array $user) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    authClearFailedLogins($user['username'], $ip);
    authLogHistory($user['username'], $ip, 'success');
    authDb()->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);
}

function authLogout() {
    authStartSession();
    if (!empty($_SESSION['auth_session_id'])) {
        try {
            authDb()->prepare("UPDATE auth_sessions SET ended_at = NOW(), ended_reason = 'signed_out' WHERE id = ?")
                ->execute([$_SESSION['auth_session_id']]);
        } catch (PDOException $e) {
            error_log('HomeIO session tracking: ' . $e->getMessage());
        }
    }

    $cookie = $_COOKIE[REMEMBER_COOKIE] ?? '';
    if (preg_match('/^([a-f0-9]{24}):/', $cookie, $m)) {
        authDb()->prepare("UPDATE user_sessions SET is_active = 0 WHERE token = ?")->execute([$m[1]]);
    }
    authSetRememberCookie('', time() - 3600);
    setcookie(GATE_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);

    $_SESSION = [];
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 3600, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    session_destroy();
}
