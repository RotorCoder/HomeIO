<?php
// my-rooms.php - The logged-in user's own room tabs: {"order": [...]} their tab order (Rooms > the arrows), and
// Rooms > a room > "Show in my tabs": rooms the logged-in user leaves off their own tab bar (an admin
// setting up a room for someone else, say). Only what they see: the room stays in Rooms, and everyone else's tabs
// are unchanged. POST {"room": id, "show": true|false} -> {"hidden_rooms": [...]}. Not during View as (it would
// change the other user's list).
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/shared/mqtt.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function myRoomsReply($code, array $body) {
    http_response_code($code);
    echo json_encode($body);
    exit;
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== $_SERVER['HTTP_HOST'])) {
    myRoomsReply(403, ['success' => false, 'error' => 'Refused']);
}
$user = authCurrentUser();
if (!$user) myRoomsReply(401, ['success' => false, 'error' => 'Authentication required']);
if (isset($user['real_user'])) myRoomsReply(403, ['success' => false, 'error' => 'Not while viewing as someone else']);
session_write_close();

$data = json_decode((string)file_get_contents('php://input'), true) ?: [];
$pdo = authDb();

// {"order": [room ids]}: their own tab order (Rooms > the arrows); null goes back to the shared order
if (array_key_exists('order', $data)) {
    $order = null;
    if (is_array($data['order'])) {
        $known = array_map('intval', $pdo->query("SELECT id FROM rooms")->fetchAll(PDO::FETCH_COLUMN));
        $order = array_values(array_intersect(array_unique(array_map('intval', $data['order'])), $known));
    }
    $pdo->prepare("UPDATE users SET room_order = ? WHERE id = ?")->execute([$order === null ? null : json_encode($order), (int)$user['id']]);
    homeioPublish('homeio/live/my-rooms', json_encode(['user' => $user['username'], 'hidden_rooms' => authUserMyHiddenRooms($user), 'at' => microtime(true)]));
    myRoomsReply(200, ['success' => true, 'order' => $order]);
}

$room = (int)($data['room'] ?? 0);
$exists = $pdo->prepare("SELECT 1 FROM rooms WHERE id = ?");
$exists->execute([$room]);
if (!$room || !$exists->fetchColumn()) myRoomsReply(404, ['success' => false, 'error' => 'No such room']);

$hidden = authUserMyHiddenRooms($user);
$hidden = empty($data['show']) ? array_values(array_unique(array_merge($hidden, [$room])))
                               : array_values(array_diff($hidden, [$room]));
$pdo->prepare("UPDATE users SET my_hidden_rooms = ? WHERE id = ?")->execute([$hidden ? json_encode($hidden) : null, (int)$user['id']]);
// That person's other open pages (another phone, a desktop) redraw their tabs at once (js/api-secure.js)
homeioPublish('homeio/live/my-rooms', json_encode(['user' => $user['username'], 'hidden_rooms' => $hidden, 'at' => microtime(true)]));
myRoomsReply(200, ['success' => true, 'hidden_rooms' => $hidden]);
