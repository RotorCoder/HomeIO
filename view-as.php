<?php
// view-as.php - An administrator's "View as" (auth.php authViewAsTarget). POST {"user_id": n} starts seeing HomeIO
// as that user in this session; POST {"stop": true} goes back. Only an administrator can start it; anyone in the
// session can stop it.
require_once __DIR__ . '/auth.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function viewAsReply($code, array $body) {
    http_response_code($code);
    echo json_encode($body);
    exit;
}

// Same-origin POSTs only
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== $_SERVER['HTTP_HOST'])) {
    viewAsReply(403, ['success' => false, 'error' => 'Refused']);
}

$user = authCurrentUser();
if (!$user) viewAsReply(401, ['success' => false, 'error' => 'Authentication required']);
$data = json_decode((string)file_get_contents('php://input'), true) ?: [];

if (!empty($data['stop'])) {
    unset($_SESSION['view_as']);
    viewAsReply(200, ['success' => true]);
}

$real = $user['real_user'] ?? null;  // already viewing as someone: switch from the real admin
$adminId = $real ? $real['id'] : (int)$user['id'];
if (!$real && !$user['is_admin']) viewAsReply(403, ['success' => false, 'error' => 'Administrator access required']);
$targetId = (int)($data['user_id'] ?? 0);
if ($targetId === $adminId) {
    unset($_SESSION['view_as']);
    viewAsReply(200, ['success' => true]);
}
authRequireRecentMfa($user);  // acting as someone else: a second factor proven in the last few minutes (auth.php)
$stmt = authDb()->prepare("SELECT username FROM users WHERE id = ?");
$stmt->execute([$targetId]);
$name = $stmt->fetchColumn();
if ($name === false) viewAsReply(404, ['success' => false, 'error' => 'No such user']);
$_SESSION['view_as'] = $targetId;
viewAsReply(200, ['success' => true, 'username' => $name]);
