<?php
// account-sessions.php - Signed-in devices (shared/sessions.php) and turning accounts off/on.
//   GET                          -> your sessions (the person really signed in, during View as too)
//   GET  ?user_id=N              -> that user's sessions and account state (administrators; the view-only login may look)
//   POST {action: 'end', id}                     -> sign one of your devices out
//   POST {action: 'end_others'}                  -> sign out everywhere but here
//   POST {action: 'end', id, user_id}            -> an administrator signs one of someone's devices out
//   POST {action: 'end_all', user_id}            -> ...or all of them
//   POST {action: 'disable' | 'enable', user_id} -> an administrator turns an account off (it's signed out everywhere)
//                                                   or back on. Not your own account.
// Administrators' actions on other people need a fresh second factor (auth.php step-up) and are in Login History.
require_once __DIR__ . '/auth.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function sessionsReply($code, array $body) {
    http_response_code($code);
    echo json_encode($body);
    exit;
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== $_SERVER['HTTP_HOST']) sessionsReply(403, ['success' => false, 'error' => 'Refused']);
require_once __DIR__ . '/shared/demo.php';
if (demoMode()) sessionsReply(403, ['success' => false, 'error' => 'Not available in the demo']);
$user = authCurrentUser();
if (!$user) sessionsReply(401, ['success' => false, 'error' => 'Authentication required']);
$me = authRealUserId($user);
$myName = $user['real_user']['username'] ?? $user['username'];
$realIsAdmin = !empty($user['real_user']) ? !empty($user['real_user']['is_admin']) : !empty($user['is_admin']);
$pdo = authDb();
$ip = $_SERVER['REMOTE_ADDR'] ?? '';

function sessionsTarget(PDO $pdo, $id) {
    $stmt = $pdo->prepare("SELECT id, username, is_admin, disabled_at, disabled_reason, oidc_sub IS NOT NULL AS keycloak FROM users WHERE id = ?");
    $stmt->execute([$id]);
    $target = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$target) sessionsReply(404, ['success' => false, 'error' => 'No such user']);
    return $target;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['user_id'])) {
        if (!$realIsAdmin && !authViewOnlyAdmin($user)) sessionsReply(403, ['success' => false, 'error' => 'Administrator access required']);
        $target = sessionsTarget($pdo, (int)$_GET['user_id']);
        $list = sessionsList((int)$target['id']);
        if ((int)$target['id'] !== $me) foreach ($list as &$s) $s['current'] = false;
        sessionsReply(200, ['success' => true, 'sessions' => $list, 'disabled' => $target['disabled_at'] !== null,
            'disabled_reason' => $target['disabled_reason'], 'keycloak' => (bool)$target['keycloak']]);
    }
    sessionsReply(200, ['success' => true, 'sessions' => sessionsList($me)]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') sessionsReply(405, ['success' => false, 'error' => 'POST only']);
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) sessionsReply(415, ['success' => false, 'error' => 'JSON only']);
if (authViewOnlyAdmin($user)) sessionsReply(403, ['success' => false, 'error' => 'Not for this account']);
$data = json_decode((string)file_get_contents('php://input'), true) ?: [];
$action = (string)($data['action'] ?? '');
$targetId = isset($data['user_id']) ? (int)$data['user_id'] : $me;

// Your own devices
if ($targetId === $me && in_array($action, ['end', 'end_others'], true)) {
    $current = (int)($_SESSION['auth_session_id'] ?? 0);
    if ($action === 'end_others') {
        $n = sessionsEndAll($me, 'ended_by_user', $myName, $current);
        authLogHistory($myName, $ip, 'session_ended');
        sessionsReply(200, ['success' => true, 'ended' => $n]);
    }
    $id = (int)($data['id'] ?? 0);
    if ($id === $current) sessionsReply(400, ['success' => false, 'error' => 'That\'s this device: use Sign out instead']);
    if (!sessionsEnd($id, $me, 'ended_by_user', $myName)) sessionsReply(404, ['success' => false, 'error' => 'That device is already signed out']);
    authLogHistory($myName, $ip, 'session_ended');
    sessionsReply(200, ['success' => true]);
}

// Someone else's: administrators only, with a fresh second factor
if (!$realIsAdmin) sessionsReply(403, ['success' => false, 'error' => 'Administrator access required']);
authRequireRecentMfa($user);
$target = sessionsTarget($pdo, $targetId);
$who = "$myName (admin)";
switch ($action) {
    case 'end':
        if (!sessionsEnd((int)($data['id'] ?? 0), (int)$target['id'], 'ended_by_admin', $who)) sessionsReply(404, ['success' => false, 'error' => 'That device is already signed out']);
        authLogHistory($target['username'], $ip, 'session_ended');
        sessionsReply(200, ['success' => true]);
    case 'end_all':
        $n = sessionsEndAll((int)$target['id'], 'ended_by_admin', $who);
        authLogHistory($target['username'], $ip, 'session_ended');
        sessionsReply(200, ['success' => true, 'ended' => $n]);
    case 'disable':
    case 'enable':
        if ((int)$target['id'] === $me) sessionsReply(400, ['success' => false, 'error' => 'You can\'t turn off your own account']);
        if ($action === 'disable') {
            $pdo->prepare("UPDATE users SET disabled_at = NOW(), disabled_reason = ? WHERE id = ?")->execute(["admin: turned off by $myName", $target['id']]);
            $n = sessionsEndAll((int)$target['id'], 'account_disabled', $who);
            authLogHistory($target['username'], $ip, 'account_disabled');
            sessionsReply(200, ['success' => true, 'ended' => $n]);
        }
        $pdo->prepare("UPDATE users SET disabled_at = NULL, disabled_reason = NULL WHERE id = ?")->execute([$target['id']]);
        authLogHistory($target['username'], $ip, 'account_enabled');
        sessionsReply(200, ['success' => true]);
}
sessionsReply(400, ['success' => false, 'error' => 'Unknown action']);
