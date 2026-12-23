<?php
// app-build.php - The current page build (shared/app_build.php), for js/app-build.js. Nothing else: no sign-in needed.
require_once __DIR__ . '/shared/app_build.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo json_encode(['build' => homeioBuild()]);
