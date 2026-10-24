<?php
// verify-session.php - lets the frontend check (and restore from remember-me) its session
require_once __DIR__ . '/auth.php';

header('Content-Type: application/json');

try {
    $user = authCurrentUser();
} catch (PDOException $e) {
    error_log('HomeIO session check error: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Session check unavailable']);
    exit;
}

echo json_encode($user
    ? ['success' => true, 'message' => 'Session valid', 'username' => $user['username']]
    : ['success' => false, 'message' => 'No valid session found']);
