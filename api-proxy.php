<?php
// api-proxy.php
// Proxy between the logged-in browser and the HomeIO API; the API key never leaves the server
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/shared/api_sign.php';
require_once __DIR__ . '/shared/demo.php';

// Endpoints that change users or system services
const ADMIN_ENDPOINTS = ['users', 'update-user', 'user-rooms', 'user-cameras', 'user-pages', 'user-temp-unit', 'user-room-order', 'line-alerts', 'ip-blocks', 'delete-user', 'control-service', 'reboot-host', 'login-history', 'admin-links',
                         'notify-recipients', 'server-security', 'server-security-scan', 'server-upgrade', 'camera-alerts',
                         'network-clients', 'internet-threats', 'zigbee-map', 'zigbee-map-scan', 'camera-viewers', 'camera-views',
                         'demo-visitors'];
// Of those, the ones that only read: a view-only admin (auth.php) may GET these, nothing else
const ADMIN_VIEW_ENDPOINTS = ['users', 'login-history', 'admin-links', 'notify-recipients', 'server-security', 'camera-alerts',
                              'network-clients', 'internet-threats', 'zigbee-map', 'camera-viewers', 'camera-views', 'ip-blocks',
                              'demo-visitors'];

header('Content-Type: application/json');

// Same-origin app: refuse cross-site requests outright
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== $_SERVER['HTTP_HOST']) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Cross-origin request refused']);
    exit;
}

$endpoint = $_GET['endpoint'] ?? '';
$endpointName = strtok($endpoint, '?');
if ($endpointName === false || !preg_match('#^[a-z0-9-]+$#', $endpointName)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Missing or invalid endpoint parameter']);
    exit;
}

$user = authRequireApi(in_array($endpointName, ADMIN_ENDPOINTS, true),
    $_SERVER['REQUEST_METHOD'] === 'GET' && in_array($endpointName, ADMIN_VIEW_ENDPOINTS, true));
// Zero trust (auth.php step-up MFA): an administrator needs a second factor set up to use any admin screen, and one
// proven in the last few minutes to change anything (a remember-me cookie alone can't add users, reboot, unblock...)
if (in_array($endpointName, ADMIN_ENDPOINTS, true) && $user['is_admin']) {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') authRequireMfaEnrolled($user);
    else authRequireRecentMfa($user);
}
// Lock off (shared/device_commands.php): unlocking a device that's locked off needs a second factor proven just now
if ($endpointName === 'update-device-config' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $sent = json_decode((string)file_get_contents('php://input'), true);
    if (is_array($sent) && array_key_exists('power_lock', $sent) && $sent['power_lock'] !== 'lock_off' && isset($sent['device'])) {
        $stmt = authDb()->prepare("SELECT power_lock FROM devices WHERE device = ?");
        $stmt->execute([(string)$sent['device']]);
        if ($stmt->fetchColumn() === 'lock_off') authRequireMfaNow($user, 'Unlocking this device');
    }
}
// The public demo: each call counted for the visit, device switches noted (shared/demo_visits.php)
if (demoMode()) {
    require_once __DIR__ . '/shared/demo_visits.php';
    demoVisitAction($endpointName, $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_METHOD'] === 'POST' ? file_get_contents('php://input') : null);
}
// The public demo answers only its own reads and device switching (shared/demo.php)
if (($refusal = demoRefusal($endpointName, $_SERVER['REQUEST_METHOD'])) !== null) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => $refusal, 'demo' => true]);
    exit;
}
session_write_close(); // don't hold the session lock while waiting on the API

// Users > a user > Pages: the House Map's data isn't served to someone it's hidden from
if (in_array($endpointName, ['house-map-layout', 'save-house-map-layout'], true)) authRequireVisiblePage($user, 'map');

// Construct the full API URL 
$baseApiUrl = $config['internal_api_url'] ?? $config['api_url'];
$url = $baseApiUrl . $endpoint;

// Setup cURL session
$ch = curl_init();

// Set method and get request data
$method = $_SERVER['REQUEST_METHOD'];
$data = null;

if ($method === 'POST' || $method === 'PUT') {
    $data = file_get_contents('php://input');
}

// Setup cURL options
curl_setopt_array($ch, [
    CURLOPT_URL => $url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => $method,
    // Signed (shared/api_sign.php): the key stays here, and the user's identity and scopes are covered by the signature
    CURLOPT_HTTPHEADER => apiSignedHeaders($method, $url, (string)$data, array_merge([
        'Content-Type: application/json',
        'X-HomeIO-User: ' . str_replace(["\r", "\n"], '', authActingName($user))  // for the Activity log
    ], authRoomsHeader($user),  // a user who sees only some rooms (shared/room_access.php)
       ($hiddenPages = authUserHiddenPages($user)) ? ['X-HomeIO-Hidden-Pages: ' . json_encode($hiddenPages)] : []))  // Users > Pages
]);

// Add data for POST or PUT requests
if ($data && ($method === 'POST' || $method === 'PUT')) {
    curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
}

// Execute the request
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

// Check for cURL errors
if (curl_errno($ch)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Curl error: ' . curl_error($ch)]);
    curl_close($ch);
    exit;
}

// Close cURL session
curl_close($ch);

// Return the response with the same status code
http_response_code($httpCode);
echo $response;
