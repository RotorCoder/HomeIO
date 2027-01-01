<?php
// room_access.php - Users who see only some rooms (Users > a user > Rooms; users.rooms, auth.php authUserRooms).
// api-proxy.php and index.php send their room ids in X-HomeIO-Rooms; api/index.php then lets them use only the
// endpoints a room page needs (ROOM_ACCESS_ROUTES), only for what's in those rooms, and leaves everything else out
// of what it sends back. Admins never send the header, so nothing here changes what they see.

// What a room-limited user's page may ask for: the room tabs and their cards, controlling them, and the history,
// schedules and settings view behind a card's gear (read only: update-device-config could add devices to a group)
const ROOM_ACCESS_ROUTES = ['page-start', 'rooms', 'dashboard-update', 'dashboard-version', 'all-devices', 'cameras',
    'room-temperature', 'queue-command', 'refresh-device', 'update-device-state', 'timer', 'device-config',
    'device-schedules', 'device-state-history', 'power-history', 'thermometer-history', 'thermostat-history', 'thermostat-timeline', 'thermostat-efficiency',
    'thermostat-command', 'run-scene', 'plug-climate', 'weather', 'outside-temperature', 'rain-history', 'window-advice', 'thermometer-list', 'house-map-layout'];
// Of those, the ones that only read (plug-climate and timer also save on POST: only for their own devices, below)
const ROOM_ACCESS_FILTERED = ['page-start', 'rooms', 'dashboard-update', 'all-devices', 'cameras', 'thermometer-list'];

// Everything those rooms hold: room ids, devices (and the devices of their groups, and the washer/dryer plugs when
// the Washer & Dryer card is in one), groups, cameras, thermostats and the sensors their cards read
function roomAccessScope(PDO $pdo, array $rooms) {
    $rooms = array_map('intval', $rooms);
    $in = fn($list) => (bool)array_intersect(array_map('intval', (array)$list), $rooms);
    $scope = ['rooms' => array_fill_keys($rooms, true), 'devices' => [], 'groups' => [], 'cameras' => [],
              'thermostats' => [], 'macs' => [], 'scenes' => []];
    foreach ($pdo->query("SELECT id, devices FROM rooms") as $row) {
        if (!in_array((int)$row['id'], $rooms, true)) continue;
        foreach (json_decode($row['devices'] ?? '', true) ?: [] as $id) $scope['devices'][(string)$id] = true;
    }
    foreach ($pdo->query("SELECT id, rooms, devices FROM device_groups") as $group) {
        $groupRooms = json_decode($group['rooms'] ?? '', true) ?: [];
        if (!$in($groupRooms) && !isset($scope['devices'][(string)$group['id']])) continue;
        $scope['groups'][(string)$group['id']] = true;
        foreach (json_decode($group['devices'] ?? '', true) ?: [] as $id) $scope['devices'][(string)$id] = true;
    }
    foreach (cameraList($pdo) as $camera) {
        if ($in($camera['rooms'] ?? [])) $scope['cameras'][(string)$camera['id']] = true;
    }
    foreach (queryThermostats($pdo) as $thermostat) {
        if ($in($thermostat['rooms'] ?? []) || $in($thermostat['sensor_rooms'] ?? [])) {
            $scope['thermostats'][(string)$thermostat['id']] = true;
            $scope['macs']['thermostat:' . $thermostat['id']] = true;
        }
    }
    $laundry = laundryCard($pdo);
    if ($in($laundry['rooms'] ?? [])) {
        foreach (['washer', 'dryer'] as $which) if (!empty($laundry[$which])) $scope['devices'][(string)$laundry[$which]] = true;
    }
    // The scenes on a card in their rooms: what those set may be elsewhere (putting the card there allows it)
    foreach (sceneCardList($pdo) as $card) {
        if ($in($card['rooms'])) foreach ($card['scenes'] as $id) $scope['scenes'][(string)$id] = true;
    }
    $fridge = fridgeCard($pdo);
    if ($in($fridge['rooms'])) {
        foreach (FRIDGE_SPACES as $space) if ($fridge[$space]) $scope['macs'][(string)$fridge[$space]['mac']] = true;
    }
    foreach (queryRoomTemperatures($pdo) as $roomId => $sensors) {
        if (!in_array((int)$roomId, $rooms, true)) continue;
        foreach ($sensors as $sensor) $scope['macs'][(string)$sensor['mac']] = true;
    }
    // A plug in thermostat mode or with a sensor on its card reads a sensor that may be in another room
    foreach ([activePlugClimates($pdo), cardSensorReadings($pdo)] as $byDevice) {
        foreach ($byDevice as $device => $reading) {
            if (isset($scope['devices'][(string)$device]) && !empty($reading['sensor'])) $scope['macs'][(string)$reading['sensor']] = true;
        }
    }
    return $scope;
}

// May a room-limited request name this? $key is the parameter (device, group, id, mac, room); $type is the
// request's "type" (device or group) when it has one
function roomAccessAllows(array $scope, string $key, $value, $type = null) {
    if (is_array($value)) {
        foreach ($value as $one) if (!roomAccessAllows($scope, $key, $one, $type)) return false;
        return true;
    }
    $value = (string)$value;
    switch ($key) {
        case 'room':   return isset($scope['rooms'][(int)$value]);
        case 'mac':    return isset($scope['macs'][$value]);
        case 'device': return isset($scope['devices'][$value]);
        case 'group':  return isset($scope['groups'][$value]);
        case 'scene':  return isset($scope['scenes'][$value]);
        case 'id':
            if ($type === 'group') return isset($scope['groups'][$value]);
            if ($type === 'device') return isset($scope['devices'][$value]);
            return isset($scope['devices'][$value]) || isset($scope['groups'][$value]) || isset($scope['thermostats'][$value]);
    }
    return true;
}

// A reply with only what those rooms hold: the room list, devices, groups, cameras, thermostats, the Washer & Dryer
// card (only when it's in one of them), room readings and the per-device extras (timers, thermostat mode, sensors)
function roomAccessFilter(array $data, array $scope) {
    $inRooms = fn($list) => array_values(array_filter(array_map('intval', (array)$list), fn($id) => isset($scope['rooms'][$id])));
    if (isset($data['rooms']) && is_array($data['rooms'])) {
        $data['rooms'] = array_values(array_filter($data['rooms'], fn($r) => isset($scope['rooms'][(int)($r['id'] ?? 0)])));
    }
    if (isset($data['devices']) && is_array($data['devices'])) {
        $data['devices'] = array_values(array_filter($data['devices'], fn($d) => isset($scope['devices'][(string)($d['device'] ?? '')])));
    }
    if (isset($data['thermometers']) && is_array($data['thermometers']) && empty($scope['all_sensors'])) {
        $data['thermometers'] = array_values(array_filter($data['thermometers'], fn($t) => isset($scope['macs'][(string)($t['mac'] ?? '')])));
    }
    if (isset($data['groups']) && is_array($data['groups'])) {
        $data['groups'] = array_values(array_filter($data['groups'], fn($g) => isset($scope['groups'][(string)($g['id'] ?? '')])));
    }
    if (isset($data['cameras']) && is_array($data['cameras'])) {
        $cameras = [];
        foreach ($data['cameras'] as $camera) {
            if (!isset($scope['cameras'][(string)($camera['id'] ?? '')])) continue;
            $camera['rooms'] = $inRooms($camera['rooms'] ?? []);
            $cameras[] = roomAccessCameraNoFootage($camera);
        }
        $data['cameras'] = $cameras;
    }
    if (isset($data['thermostats']) && is_array($data['thermostats'])) {
        $thermostats = [];
        foreach ($data['thermostats'] as $thermostat) {
            $id = (string)($thermostat['id'] ?? '');
            if (!isset($scope['thermostats'][$id]) && !isset($scope['sensor_thermostats'][$id])) continue;
            $thermostat['rooms'] = $inRooms($thermostat['rooms'] ?? []);
            $thermostat['sensor_rooms'] = $inRooms($thermostat['sensor_rooms'] ?? []);
            $thermostats[] = $thermostat;
        }
        $data['thermostats'] = $thermostats;
    }
    if (isset($data['laundry']) && is_array($data['laundry'])) {
        $data['laundry']['rooms'] = $inRooms($data['laundry']['rooms'] ?? []);
        if (!$data['laundry']['rooms']) $data['laundry'] = ['washer' => null, 'dryer' => null, 'rooms' => []];
    }
    if (isset($data['fridge']) && is_array($data['fridge'])) {
        $data['fridge']['rooms'] = $inRooms($data['fridge']['rooms'] ?? []);
        if (!$data['fridge']['rooms']) $data['fridge'] = ['fridge' => null, 'freezer' => null, 'rooms' => []];
    }
    if (isset($data['scene_cards']) && is_array($data['scene_cards'])) {
        $cards = array_map(fn($card) => ['rooms' => $inRooms($card['rooms'] ?? [])] + $card, $data['scene_cards']);
        $data['scene_cards'] = array_values(array_filter($cards, fn($card) => $card['rooms']));
    }
    foreach (['room_temperatures'] as $key) {
        if (isset($data[$key]) && is_array($data[$key])) {
            $data[$key] = (object)array_filter($data[$key], fn($id) => isset($scope['rooms'][(int)$id]), ARRAY_FILTER_USE_KEY);
        }
    }
    // Timers are keyed "device:<id>" / "group:<id>"
    if (isset($data['timers']) && is_array($data['timers'])) {
        $data['timers'] = (object)array_filter($data['timers'], function ($key) use ($scope) {
            [$type, $id] = array_pad(explode(':', (string)$key, 2), 2, '');
            return isset($scope[$type === 'group' ? 'groups' : 'devices'][$id]);
        }, ARRAY_FILTER_USE_KEY);
    }
    foreach (['climates', 'card_sensors'] as $key) {
        if (isset($data[$key]) && is_array($data[$key])) {
            $data[$key] = (object)array_filter($data[$key], fn($id) => isset($scope['devices'][(string)$id]) || isset($scope['groups'][(string)$id]),
                                               ARRAY_FILTER_USE_KEY);
        }
    }
    return $data;
}

// Footage (frigate.php) covers every camera, so a user limited to some rooms or cameras gets no Footage button
function roomAccessCameraNoFootage(array $camera) {
    $camera['footage'] = false;
    $camera['frigate_ui'] = null;
    return $camera;
}

// The House Map's Temps view (Users > Pages) shows every sensor: a room-limited user who has it gets every sensor's
// readings and history, and the thermostat's reading (not its controls: its rooms are left out, so no card)
function roomAccessAllSensors(PDO $pdo, array $scope) {
    foreach ($pdo->query("SELECT mac FROM thermometers") as $row) $scope['macs'][(string)$row['mac']] = true;
    foreach (queryThermostats($pdo) as $thermostat) {
        $scope['macs']['thermostat:' . $thermostat['id']] = true;
        $scope['sensor_thermostats'][(string)$thermostat['id']] = true;
    }
    return $scope;
}
