<?php
// The House Map floor plan, for logged-in users only. The image lives in config/ (which Apache never
// serves and git ignores), because it is a picture of the home.
require_once __DIR__ . '/auth.php';
authRequireVisiblePage(authRequireApi(), 'map');  // the whole house: not when the House Map is hidden from them (or they see only some rooms)

// ?floor= picks the plan; only these names, so nothing else in config/ can be asked for
const HOUSE_MAP_FLOORS = ['main' => 'house-map', 'basement' => 'house-map-basement'];
$base = HOUSE_MAP_FLOORS[$_GET['floor'] ?? 'main'] ?? null;
if (!$base) {
    http_response_code(404);
    exit;
}

// The redrawn SVG plan first, then an original picture
$file = null;
foreach (['svg', 'png', 'jpg', 'webp'] as $ext) {
    if (is_file(__DIR__ . "/config/$base.$ext")) {
        $file = __DIR__ . "/config/$base.$ext";
        break;
    }
}
if (!$file) {
    http_response_code(404);
    exit;
}

$mime = ['svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][pathinfo($file, PATHINFO_EXTENSION)];
header("Content-Type: $mime");
header('X-Content-Type-Options: nosniff');
// An SVG opened on its own is a document: no scripts, nothing loaded from elsewhere
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, max-age=86400');  // private: never kept by shared caches
readfile($file);
