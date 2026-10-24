<?php
// auth.php - Session and "remember me" authentication shared by every entry point

require_once __DIR__ . '/config/config.php';

const AUTH_VERSION = 2;                 // sessions created before this scheme are rejected
const REMEMBER_COOKIE = 'homeio_remember';
const REMEMBER_DAYS = 30;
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

function authStartSession() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_only_cookies', 1);
    ini_set('session.use_strict_mode', 1);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/homeio/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
}

function authSetRememberCookie($value, $expires) {
    setcookie(REMEMBER_COOKIE, $value, [
        'expires'  => $expires,
        'path'     => '/homeio/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}

// Establish a fresh session for $user (row with id, username, is_admin)
function authLoginUser(array $user) {
    authStartSession();
    session_regenerate_id(true);
    $_SESSION = [
        'auth_version' => AUTH_VERSION,
        'user_id'      => (int)$user['id'],
        'username'     => $user['username'],
        'is_admin'     => (int)$user['is_admin']
    ];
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
}

// Restore a session from the remember-me cookie, rotating the validator on every use
function authTryRememberCookie() {
    $cookie = $_COOKIE[REMEMBER_COOKIE] ?? '';
    if (!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $cookie, $m)) {
        return null;
    }
    [, $selector, $validator] = $m;

    $pdo = authDb();
    $stmt = $pdo->prepare("
        SELECT us.id AS session_id, us.refresh_token, u.id, u.username, u.is_admin
        FROM user_sessions us
        JOIN users u ON u.id = us.user_id
        WHERE us.token = ? AND us.is_active = 1 AND us.expires_at > NOW()
    ");
    $stmt->execute([$selector]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        authSetRememberCookie('', time() - 3600);
        return null;
    }

    if (!hash_equals($row['refresh_token'], hash('sha256', $validator))) {
        // Valid selector with a wrong validator means the cookie was copied and already used: revoke it
        $pdo->prepare("UPDATE user_sessions SET is_active = 0 WHERE id = ?")->execute([$row['session_id']]);
        authSetRememberCookie('', time() - 3600);
        return null;
    }

    $newValidator = bin2hex(random_bytes(32));
    $expires = time() + REMEMBER_DAYS * 86400;
    $pdo->prepare("
        UPDATE user_sessions
        SET refresh_token = ?, expires_at = FROM_UNIXTIME(?), last_active_at = NOW()
        WHERE id = ?
    ")->execute([hash('sha256', $newValidator), $expires, $row['session_id']]);
    authSetRememberCookie("$selector:$newValidator", $expires);

    authLoginUser($row);
    return $row;
}

// Returns the logged-in user (id, username, is_admin) or null
function authCurrentUser() {
    authStartSession();

    if (($_SESSION['auth_version'] ?? null) === AUTH_VERSION && isset($_SESSION['user_id'])) {
        // Re-check the account so deleted users and demoted admins lose access immediately
        $stmt = authDb()->prepare("SELECT id, username, is_admin FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user) {
            $_SESSION['is_admin'] = (int)$user['is_admin'];
            return $user;
        }
    }

    $_SESSION = [];
    return authTryRememberCookie();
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

// For JSON endpoints: reply 401/403 instead of redirecting
function authRequireApi($adminOnly = false) {
    $user = authCurrentUser();
    if (!$user || ($adminOnly && !$user['is_admin'])) {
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

    if (authTooManyFailedLogins($username, $ip)) {
        $error = 'Too many failed attempts. Try again in ' . FAILED_LOGIN_WINDOW_MINUTES . ' minutes.';
        authLogHistory($username, $ip, 'blocked');
        return null;
    }

    $stmt = authDb()->prepare("SELECT id, username, password, is_admin FROM users WHERE username = ?");
    $stmt->execute([$username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($password, $user['password'])) {
        authRecordFailedLogin($username, $ip);
        authLogHistory($username, $ip, $user ? 'bad_password' : 'unknown_user');
        $error = 'Invalid username or password';
        return null;
    }

    authClearFailedLogins($username, $ip);
    authLogHistory($username, $ip, 'success');
    authDb()->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);
    unset($user['password']);
    return $user;
}

function authLogout() {
    authStartSession();

    $cookie = $_COOKIE[REMEMBER_COOKIE] ?? '';
    if (preg_match('/^([a-f0-9]{24}):/', $cookie, $m)) {
        authDb()->prepare("UPDATE user_sessions SET is_active = 0 WHERE token = ?")->execute([$m[1]]);
    }
    authSetRememberCookie('', time() - 3600);

    $_SESSION = [];
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 3600, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    session_destroy();
}
