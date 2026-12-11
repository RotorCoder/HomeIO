<?php
// camera-snooze.php?c=<frigate camera>&h=<hours>&e=<expires>&t=<token>: the Snooze button on a camera alert (the ntfy
// app calls it, without a login). The token, made by shared/notify.php cameraSnoozeUrl(), is good only for that camera
// and number of hours, and for a day. POST snoozes; a GET (opened in a browser) only says what it would do.
require_once __DIR__ . '/config/config.php';
$config = isset($config) ? $config : [];
require_once __DIR__ . '/shared/notify.php';

function snoozeReply($code, $title, $text) {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo "<!doctype html><meta name='viewport' content='width=device-width'><title>HomeIO</title>"
        . "<body style='font-family:sans-serif;background:#111;color:#eee;display:grid;place-items:center;height:90vh;margin:0'>"
        . "<div style='text-align:center'><h2>" . htmlspecialchars($title) . "</h2><p>" . htmlspecialchars($text) . "</p></div>";
    exit;
}

$camera = (string)($_GET['c'] ?? '');
$hours = (int)($_GET['h'] ?? 0);
$expires = (int)($_GET['e'] ?? 0);
$token = (string)($_GET['t'] ?? '');
if (!preg_match('/^[a-z0-9_-]{1,32}$/', $camera) || $hours < 1 || $hours > 24 || !preg_match('/^[0-9a-f]{32}$/', $token)) {
    snoozeReply(400, 'Snooze', 'This link is not valid.');
}
try {
    $pdo = notifyPdo();
    if ($expires < time()) snoozeReply(410, 'Snooze', 'This button has expired. Snooze it in HomeIO under Notifications.');
    if (!hash_equals(cameraSnoozeToken($pdo, $camera, $hours, $expires), $token)) snoozeReply(403, 'Snooze', 'This link is not valid.');
    $until = time() + $hours * 3600;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        setCameraSnooze($pdo, $camera, $until);
        error_log("HomeIO: $camera camera alerts snoozed until " . date('Y-m-d H:i', $until) . ' (alert button)');
        snoozeReply(200, 'Snoozed', ucfirst($camera) . ' camera alerts are quiet until ' . date('g:i A', $until) . '.');
    }
    snoozeReply(200, 'Snooze', "The button on the alert quiets $camera camera alerts for $hours hours.");
} catch (Exception $e) {
    error_log('HomeIO camera snooze error: ' . $e->getMessage());
    snoozeReply(500, 'Snooze', 'Something went wrong.');
}
