<?php
// shared/sessions.php - Signed-in devices (2026-12-20). Every sign-in is a row in auth_sessions: who, how (password,
// password + code, passkey, Keycloak), from where (IP, browser), when, and its remember-me token if it has one. So:
//   - people see where they're signed in and can sign a device out (account-sessions.php; Account > Signed-in devices),
//     and administrators can do the same for anyone (Users > a user > Sessions);
//   - Keycloak's back-channel logout finds the sessions a Keycloak session started (shared/oidc.php);
//   - a new device, or a sign-in right after failed attempts, sends a Security alert (sessionsSignInAlert).
// Signing a device out ends its PHP session (the file is destroyed) and its remember-me token, so it's out at once.
// Tracking never blocks a sign-in: a database problem is logged and the sign-in goes on.

const SESSION_IDLE_SECONDS = 1440;     // a session without remember-me lapses after this idle (session.gc_maxlifetime)
const SESSION_TOUCH_SECONDS = 300;     // last-seen is written at most this often
const SESSION_KEEP_DAYS = 90;          // ended and lapsed rows are kept this long (sign-in alerts look back over them)
const SIGNIN_ALERT_FAILURES = 3;       // a success after this many failures (15 minutes) is reported

// ---- Recording
function sessionsStarted(array $user, $method, $rememberSelector = null) {
    try {
        $pdo = authDb();
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $agent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        if ($method === 'remember' && $rememberSelector) {
            // A remembered device coming back: the same row, now on a new PHP session
            $stmt = $pdo->prepare("UPDATE auth_sessions SET php_session = ?, last_seen_at = NOW(), ip_address = ?, user_agent = ?
                                   WHERE remember_selector = ? AND user_id = ? AND ended_at IS NULL");
            $stmt->execute([session_id(), $ip, $agent, $rememberSelector, $user['id']]);
            if ($stmt->rowCount() > 0) {
                $id = $pdo->prepare("SELECT id FROM auth_sessions WHERE remember_selector = ? AND ended_at IS NULL");
                $id->execute([$rememberSelector]);
                $_SESSION['auth_session_id'] = (int)$id->fetchColumn();
                $_SESSION['seen_at'] = time();
                return;
            }
        }
        $pdo->prepare("INSERT INTO auth_sessions (user_id, php_session, remember_selector, method, ip_address, user_agent)
                       VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$user['id'], session_id(), $rememberSelector, substr((string)$method, 0, 20), $ip, $agent]);
        $_SESSION['auth_session_id'] = (int)$pdo->lastInsertId();
        $_SESSION['seen_at'] = time();
        if ($method !== 'remember') sessionsSignInAlert($user, $method, $ip, $agent);
        if (random_int(1, 50) === 1) {
            $pdo->exec("DELETE FROM auth_sessions WHERE COALESCE(ended_at, last_seen_at) < NOW() - INTERVAL " . SESSION_KEEP_DAYS . " DAY");
        }
    } catch (Throwable $e) {
        error_log('HomeIO session tracking: ' . $e->getMessage());
    }
}

// The remember-me token issued for this session (auth.php authIssueRememberToken)
function sessionsAttachRemember($selector) {
    if (empty($_SESSION['auth_session_id'])) return;
    try {
        authDb()->prepare("UPDATE auth_sessions SET remember_selector = ? WHERE id = ?")->execute([$selector, $_SESSION['auth_session_id']]);
    } catch (Throwable $e) {
        error_log('HomeIO session tracking: ' . $e->getMessage());
    }
}

// Every request of a signed-in session: last seen (at most every SESSION_TOUCH_SECONDS)
function sessionsTouch() {
    if (empty($_SESSION['auth_session_id']) || time() - (int)($_SESSION['seen_at'] ?? 0) < SESSION_TOUCH_SECONDS) return;
    $_SESSION['seen_at'] = time();
    try {
        authDb()->prepare("UPDATE auth_sessions SET last_seen_at = NOW(), ip_address = ? WHERE id = ? AND ended_at IS NULL")
            ->execute([(string)($_SERVER['REMOTE_ADDR'] ?? ''), $_SESSION['auth_session_id']]);
    } catch (Throwable $e) {
        error_log('HomeIO session tracking: ' . $e->getMessage());
    }
}

// ---- Listing: a user's live sessions (not ended; remembered, or used within the idle time)
function sessionsList($userId) {
    $stmt = authDb()->prepare("
        SELECT s.id, s.method, s.ip_address, s.user_agent, s.created_at, s.last_seen_at, s.php_session,
               (us.id IS NOT NULL) AS remembered, UNIX_TIMESTAMP(s.created_at) AS created, UNIX_TIMESTAMP(s.last_seen_at) AS seen
        FROM auth_sessions s
        LEFT JOIN user_sessions us ON us.token = s.remember_selector AND us.is_active = 1 AND us.expires_at > NOW()
        WHERE s.user_id = ? AND s.ended_at IS NULL
          AND (us.id IS NOT NULL OR s.last_seen_at > NOW() - INTERVAL " . SESSION_IDLE_SECONDS . " SECOND)
        ORDER BY s.last_seen_at DESC");
    $stmt->execute([$userId]);
    $current = $_SESSION['auth_session_id'] ?? null;
    return array_map(fn($r) => [
        'id' => (int)$r['id'],
        'current' => (int)$r['id'] === (int)$current,
        'device' => sessionsDeviceName($r['user_agent']),
        'method' => sessionsMethodName($r['method']),
        'where' => sessionsPlace($r['ip_address']),
        'ip' => $r['ip_address'],
        'remembered' => (bool)$r['remembered'],
        'created' => (int)$r['created'],
        'seen' => (int)$r['seen'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

// ---- Ending
function sessionsEnd($sessionId, $userId, $reason, $by) {
    $stmt = authDb()->prepare("SELECT * FROM auth_sessions WHERE id = ? AND user_id = ? AND ended_at IS NULL");
    $stmt->execute([$sessionId, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return false;
    sessionsEndRow($row, $reason, $by);
    return true;
}

// Every session of a user (but $exceptId): a disabled account, "sign out everywhere else"
function sessionsEndAll($userId, $reason, $by, $exceptId = null) {
    $stmt = authDb()->prepare("SELECT * FROM auth_sessions WHERE user_id = ? AND ended_at IS NULL");
    $stmt->execute([$userId]);
    $n = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($exceptId !== null && (int)$row['id'] === (int)$exceptId) continue;
        sessionsEndRow($row, $reason, $by);
        $n++;
    }
    // Remember-me tokens from before session tracking, too (no auth_sessions row)
    if ($exceptId === null) authDb()->prepare("UPDATE user_sessions SET is_active = 0 WHERE user_id = ?")->execute([$userId]);
    return $n;
}

function sessionsEndRow(array $row, $reason, $by) {
    $pdo = authDb();
    if ($row['remember_selector']) {
        $pdo->prepare("UPDATE user_sessions SET is_active = 0 WHERE token = ?")->execute([$row['remember_selector']]);
    }
    sessionsDestroyPhpSession($row['php_session']);
    $pdo->prepare("UPDATE auth_sessions SET ended_at = NOW(), ended_reason = ?, ended_by = ? WHERE id = ?")
        ->execute([substr($reason, 0, 32), substr((string)$by, 0, 50), $row['id']]);
}

// Destroy another PHP session by its id (the caller's own session is put back afterwards). From the command line
// (directory sync) the files may not be ours to reach: that's fine, authCurrentUser refuses a disabled account anyway.
function sessionsDestroyPhpSession($sid) {
    if (!is_string($sid) || !preg_match('/^[A-Za-z0-9,-]{20,128}$/', $sid) || PHP_SAPI === 'cli') return;
    $current = session_status() === PHP_SESSION_ACTIVE ? session_id() : null;
    if ($current === $sid) {  // this very session: emptied, and the caller's response ends it
        $_SESSION = [];
        return;
    }
    $saved = $current ? $_SESSION : null;
    if ($current) session_write_close();
    $cookies = ini_get('session.use_cookies');
    $strict = ini_get('session.use_strict_mode');
    ini_set('session.use_cookies', '0');
    ini_set('session.use_strict_mode', '0');
    session_id($sid);
    if (@session_start()) {
        $_SESSION = [];
        session_destroy();
    }
    ini_set('session.use_cookies', $cookies);
    ini_set('session.use_strict_mode', $strict);
    if ($current) {
        session_id($current);
        @session_start();
        $_SESSION = $saved;
    }
}

// ---- New sign-in alerts (sessionsStarted): a device (browser on a kind of device) this account hasn't signed in from
// in the last 90 days, or a success right after several failures. Administrators' sign-ins are a level higher.
function sessionsSignInAlert(array $user, $method, $ip, $agent) {
    global $config;
    require_once __DIR__ . '/demo.php';
    if (demoMode() || authViewOnlyAdmin($user)) return;  // the demo, and the screenshot login (HomeIO's own tools)
    $pdo = authDb();
    $device = sessionsDeviceName($agent);
    $seen = false;
    $stmt = $pdo->prepare("SELECT DISTINCT user_agent FROM login_history WHERE username = ? AND result IN ('success','passkey','oidc')
                           AND attempted_at > NOW() - INTERVAL 90 DAY AND attempted_at < NOW() - INTERVAL 5 SECOND");
    $stmt->execute([$user['username']]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $old) {
        if (sessionsDeviceName($old) === $device) { $seen = true; break; }
    }
    if (!$seen) {
        $old = $pdo->prepare("SELECT DISTINCT user_agent FROM auth_sessions WHERE user_id = ? AND id <> ? AND created_at > NOW() - INTERVAL 90 DAY");
        $old->execute([$user['id'], (int)($_SESSION['auth_session_id'] ?? 0)]);
        foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $a) {
            if (sessionsDeviceName($a) === $device) { $seen = true; break; }
        }
    }
    $fails = $pdo->prepare("SELECT COUNT(*) FROM login_history WHERE username = ? AND attempted_at > NOW() - INTERVAL 15 MINUTE
                            AND result IN ('bad_password','2fa_failed','passkey_failed','reauth_failed','oidc_failed')");
    $fails->execute([$user['username']]);
    $failures = (int)$fails->fetchColumn();
    if ($seen && $failures < SIGNIN_ALERT_FAILURES) return;

    require_once __DIR__ . '/../config/config.php';
    require_once __DIR__ . '/notify.php';
    $who = $user['username'] . (!empty($user['is_admin']) ? ' (administrator)' : '');
    $what = !$seen ? "New device: $who signed in on $device" : "$who signed in after $failures failed attempts";
    $detail = sessionsMethodName($method) . ' · ' . sessionsPlace($ip) . ($ip !== '' ? " ($ip)" : '')
            . '. If this wasn\'t them, sign that device out (Users › ' . $user['username'] . ' › Sessions) and change the password.';
    sendNotification(!$seen ? 'New sign-in' : 'Sign-in after failed attempts', "$what. $detail",
        !empty($user['is_admin']) ? 4 : 3, ['key'], 'security');
}

// ---- Wording
// "Safari on iPhone": the browser and kind of device, not versions (an update isn't a new device)
function sessionsDeviceName($agent) {
    $a = (string)$agent;
    $os = preg_match('/iPhone/', $a) ? 'iPhone' : (preg_match('/iPad/', $a) ? 'iPad' : (preg_match('/Android/', $a) ? 'Android'
        : (preg_match('/Windows/', $a) ? 'Windows' : (preg_match('/CrOS/', $a) ? 'Chromebook' : (preg_match('/Mac OS X|Macintosh/', $a) ? 'Mac'
        : (preg_match('/Linux/', $a) ? 'Linux' : 'an unknown device'))))));
    $browser = preg_match('/Edg(e|A|iOS)?\//', $a) ? 'Edge' : (preg_match('/SamsungBrowser/', $a) ? 'Samsung Internet'
        : (preg_match('/Firefox|FxiOS/', $a) ? 'Firefox' : (preg_match('/OPR\//', $a) ? 'Opera' : (preg_match('/Chrome|CriOS/', $a) ? 'Chrome'
        : (preg_match('/Safari/', $a) ? 'Safari' : (preg_match('/curl|python|Go-http/i', $a) ? 'a script' : 'a browser'))))));
    if ($os === 'an unknown device' && $browser === 'a browser') return 'an unknown device';
    return "$browser on $os";
}

function sessionsMethodName($method) {
    return ['password' => 'Password', 'password+code' => 'Password and code', 'passkey' => 'Passkey', 'keycloak' => 'Keycloak',
            'demo' => 'Demo', 'remember' => 'Remembered device'][$method] ?? ucfirst((string)$method);
}

// Home network or away (HomeIO admits only US addresses from outside)
function sessionsPlace($ip) {
    if ($ip === null || $ip === '') return 'unknown';
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ? 'away from home' : 'home network';
}
