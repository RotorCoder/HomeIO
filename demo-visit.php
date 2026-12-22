<?php
// demo-visit.php - The public demo's page-load report (js/demo-visit.js): what the browser says about itself, added
// to this visit (shared/demo_visits.php). Only in the demo; elsewhere it doesn't exist (404).
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/shared/demo_visits.php';
header('Cache-Control: no-store');
if (!demoMode() || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(404);
    exit;
}
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== $_SERVER['HTTP_HOST']) {
    http_response_code(403);
    exit;
}
if (!authCurrentUser()) {
    http_response_code(401);
    exit;
}
$data = json_decode((string)file_get_contents('php://input', false, null, 0, 4096), true);
if (is_array($data)) demoVisitClient($data);
http_response_code(204);
