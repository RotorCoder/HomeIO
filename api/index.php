<?php
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Factory\AppFactory;

require __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/api_sign.php';
require_once __DIR__ . '/../shared/demo.php';

// Load brand-specific route handlers
require __DIR__ . '/govee.php';
require __DIR__ . '/hue.php';
require __DIR__ . '/vesync.php';
require __DIR__ . '/kasa.php';
require __DIR__ . '/zigbee.php';
require __DIR__ . '/../shared/command_wake.php';
require_once __DIR__ . '/../shared/schema_cache.php';  // ensure*() run once (not every request)
require __DIR__ . '/../shared/mqtt.php';
require __DIR__ . '/../shared/activity.php';
require __DIR__ . '/../shared/device_commands.php';
require __DIR__ . '/../shared/schedules.php';
require __DIR__ . '/../shared/timers.php';
require __DIR__ . '/../shared/climate.php';
require __DIR__ . '/../shared/hue_sync.php';
require __DIR__ . '/../shared/hue_sensors.php';
require __DIR__ . '/../shared/remote_actions.php';
require_once __DIR__ . '/../shared/history_period.php';  // the time a history request covers
require __DIR__ . '/../shared/power.php';
require __DIR__ . '/../shared/sensor_history.php';
require __DIR__ . '/../shared/ups.php';
require __DIR__ . '/../shared/generator.php';
require __DIR__ . '/../shared/threats.php';
require __DIR__ . '/../shared/ip_guard.php';
require __DIR__ . '/../shared/certs.php';
require __DIR__ . '/../shared/backups.php';
require __DIR__ . '/../shared/fridge_card.php';
require_once __DIR__ . '/../shared/scenes.php';
require_once __DIR__ . '/../shared/sensor_alerts.php';
require __DIR__ . '/../shared/device_network.php';
require __DIR__ . '/../shared/zigbee_map.php';
require_once __DIR__ . '/../shared/comfort_zones.php';
require __DIR__ . '/../shared/camera_privacy.php';
require __DIR__ . '/../shared/camera_viewers.php';
require __DIR__ . '/../shared/lg.php';
require __DIR__ . '/../shared/room_access.php';
require __DIR__ . '/../shared/camera_view_log.php';
require __DIR__ . '/../shared/line_power.php';
require __DIR__ . '/../shared/fuel.php';
require_once __DIR__ . '/../shared/device_signal.php';
require_once __DIR__ . '/../shared/efficiency.php';
require __DIR__ . '/weather.php';
require __DIR__ . '/windows.php';
require __DIR__ . '/sensi.php';

// Every request must be signed by a caller on this server (shared/api_sign.php): an HMAC over the method, path, time,
// body and the identity/scope headers, at most a minute old. The key itself never travels, and a caller can't
// change whose scopes a request carries without breaking the signature. (The old static X-API-Key was retired
// 2026-12-19.)
function validateApiKey($request, $handler) {
    $body = (string)$request->getBody();
    $request->getBody()->rewind();
    $problem = apiCheckSignature($request->getMethod(), (string)($_SERVER['REQUEST_URI'] ?? ''), $body,
        fn($name) => trim((string)($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? '')));
    if ($problem === null) return $handler->handle($request);

    error_log("HomeIO API: refused ($problem) " . ($_SERVER['REQUEST_URI'] ?? '?'));
    $response = new \Slim\Psr7\Response();
    $response->getBody()->write(json_encode(['success' => false, 'error' => 'Request not signed or signature invalid']));
    return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
}

// Helper Functions
function sendErrorResponse($response, $error, $log = null) {
    if ($log) {
        $log->logErrorMsg($error->getMessage());
    }
    
    $payload = json_encode([
        'success' => false,
        'error' => $error->getMessage()
    ]);
    
    $response->getBody()->write($payload);
    return $response
        ->withHeader('Content-Type', 'application/json')
        ->withStatus(500);
}

function sendSuccessResponse($response, $data, $status = 200) {
    $payload = json_encode(array_merge(
        ['success' => true],
        $data
    ));
    
    $response->getBody()->write($payload);
    return $response
        ->withHeader('Content-Type', 'application/json')
        ->withStatus($status);
}

function measureExecutionTime($callback) {
    $start = microtime(true);
    $result = $callback();
    $duration = round((microtime(true) - $start) * 1000);
    
    return [
        'result' => $result,
        'duration' => $duration
    ];
}

function validateRequiredParams($params, $required) {
    $missing = array_filter($required, function($param) use ($params) {
        return !isset($params[$param]);
    });
    
    if (!empty($missing)) {
        throw new Exception('Missing required parameters: ' . implode(', ', $missing));
    }
    
    return true;
}

function getDatabaseConnection($config) {
    return new PDO(
        "mysql:host={$config['db_config']['host']};dbname={$config['db_config']['dbname']};charset=utf8mb4",
        $config['db_config']['user'],
        $config['db_config']['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

// Small key/value store for app settings and the weather cache
// Sensors hidden in Sensors: their readings are left out everywhere else on the site
function hiddenSensorMacs($pdo) {
    return json_decode(getSetting($pdo, 'sensor_hidden') ?? '[]', true) ?: [];
}

// Sensors whose humidity is hidden (their settings; e.g. one in the refrigerator): it's still recorded, but left out of
// the readings, graphs and tables the site shows. Conditions and plugs that read it still can.
function hiddenHumidityMacs($pdo) {
    return json_decode(getSetting($pdo, 'sensor_humidity_hidden') ?? '[]', true) ?: [];
}

// A sensor's history rows without their humidity
function withoutHumidity(array $rows) {
    return array_map(fn($row) => array_merge($row, ['humidity' => null]), $rows);
}

// Who made a request, for the Activity log: the logged-in user api-proxy passes along, else "API"
function requestUser(Request $request) {
    return substr($request->getHeaderLine('X-HomeIO-User'), 0, 50) ?: 'API';
}

function getSetting($pdo, $name) {
    ensureSettingsTable($pdo);
    $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = ?");
    $stmt->execute([$name]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : $value;
}

function setSetting($pdo, $name, $value) {
    ensureSettingsTable($pdo);
    $pdo->prepare("REPLACE INTO settings (name, value) VALUES (?, ?)")->execute([$name, $value]);
}

function ensureSettingsTable($pdo) {
    if (schemaReady(__FUNCTION__, __FILE__)) return;  // already run (shared/schema_cache.php)
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        name VARCHAR(64) PRIMARY KEY,
        value MEDIUMTEXT,
        updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");
    schemaMarkReady(__FUNCTION__, __FILE__);
}

function hasDevicePendingCommand($pdo, $device) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as count 
        FROM command_queue 
        WHERE device = ? 
        AND status IN ('pending', 'processing')
    ");
    $stmt->execute([$device]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    return ($result['count'] > 0);
}


function getGroupDevices($pdo, $groupId) {
    $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
    $stmt->execute([$groupId]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    return $result ? json_decode($result['devices'], true) : [];
}

// Create Slim app and configure middleware
$app = AppFactory::create();
$app->setBasePath($config['api_base_path'] ?? '/homeio/api');  // the demo's copy is under its own path (shared/demo.php)
$app->addRoutingMiddleware();

// A user who sees only some rooms (shared/room_access.php): api-proxy.php and index.php send their room ids in
// X-HomeIO-Rooms. Only the endpoints a room page needs, only for what's in those rooms, and replies trimmed to them.
$app->add(function (Request $request, $handler) use ($config) {
    $header = $request->getHeaderLine('X-HomeIO-Rooms');
    $camerasHeader = $request->getHeaderLine('X-HomeIO-Cameras');  // Users > a user > Cameras: only these
    if ($header === '' && $camerasHeader === '') return $handler->handle($request);
    $refuse = function ($message) {
        $response = new \Slim\Psr7\Response(403);
        $response->getBody()->write(json_encode(['success' => false, 'error' => $message]));
        return $response->withHeader('Content-Type', 'application/json');
    };
    $route = basename($request->getUri()->getPath());
    $cameras = $camerasHeader === '' ? null : json_decode($camerasHeader, true);
    if ($camerasHeader !== '' && !is_array($cameras)) return $refuse('Bad camera list');
    if ($header === '') {
        // Every room, only some cameras: other cameras are left out of replies, and their settings refused
        $params = array_merge($request->getQueryParams(), json_decode((string)$request->getBody(), true) ?: []);
        $request->getBody()->rewind();
        if (str_starts_with($route, 'camera-') && $route !== 'camera-order' && $route !== 'camera-views') {
            foreach (['camera', 'id'] as $key) {
                if (isset($params[$key]) && !in_array((string)$params[$key], $cameras, true)) return $refuse('Not one of your cameras');
            }
        }
        $response = $handler->handle($request);
        if (!in_array($route, ROOM_ACCESS_FILTERED, true)) return $response;
        $data = json_decode((string)$response->getBody(), true);
        if (!is_array($data) || !isset($data['cameras']) || !is_array($data['cameras'])) return $response;
        $data['cameras'] = array_values(array_map('roomAccessCameraNoFootage',
            array_filter($data['cameras'], fn($c) => in_array((string)($c['id'] ?? ''), $cameras, true))));
        $fresh = new \Slim\Psr7\Response($response->getStatusCode());
        $fresh->getBody()->write(json_encode($data));
        return $fresh->withHeader('Content-Type', 'application/json');
    }
    $rooms = json_decode($header, true);
    if (!is_array($rooms)) return $refuse('Bad room list');
    if (!in_array($route, ROOM_ACCESS_ROUTES, true)) return $refuse('Not available for your account');
    $scope = roomAccessScope(getDatabaseConnection($config), $rooms);
    $hiddenPages = json_decode($request->getHeaderLine('X-HomeIO-Hidden-Pages') ?: '[]', true) ?: [];
    if (!in_array('map-temps', $hiddenPages, true)) {  // the House Map's Temps view shows every sensor
        $scope = roomAccessAllSensors(getDatabaseConnection($config), $scope);
        $scope['all_sensors'] = true;
    } elseif ($route === 'house-map-layout') {
        return $refuse('Not available for your account');
    }
    if ($cameras !== null) $scope['cameras'] = array_fill_keys(array_map('strval', $cameras), true);  // chosen one by one
    $body = (string)$request->getBody();
    $request->getBody()->rewind();
    foreach ([$request->getQueryParams(), json_decode($body, true) ?: []] as $params) {
        if (!is_array($params)) continue;
        foreach (['device', 'group', 'id', 'mac', 'room', 'scene'] as $key) {
            if (isset($params[$key]) && $params[$key] !== '' && !roomAccessAllows($scope, $key, $params[$key], $params['type'] ?? null)) {
                return $refuse('That isn\'t in your rooms');
            }
        }
    }
    $response = $handler->handle($request);
    if (!in_array($route, ROOM_ACCESS_FILTERED, true)) return $response;
    $data = json_decode((string)$response->getBody(), true);
    if (!is_array($data)) return $response;
    $fresh = new \Slim\Psr7\Response($response->getStatusCode());
    $fresh->getBody()->write(json_encode(roomAccessFilter($data, $scope)));
    return $fresh->withHeader('Content-Type', 'application/json');
});

// Hue remotes run on the Hue Bridge where they can (shared/hue_sync.php): a change to a remote's buttons is pushed
// to the bridge straight away (any problem comes back as hue_sync_error); a change to a device's presets or a group
// is picked up by the schedule runner within a minute (so saving a setting doesn't wait on the bridge)
$app->add(function (Request $request, $handler) use ($config) {
    $response = $handler->handle($request);
    if ($request->getMethod() !== 'POST' || $response->getStatusCode() !== 200) return $response;
    $route = basename($request->getUri()->getPath());
    if (in_array($route, ['update-remote-mapping', 'copy-remote-mappings', 'delete-remote-mapping'], true)) {
        $pdo = getDatabaseConnection($config);
        if ($error = syncHueRemotesQuietly($pdo)) {
            $body = json_decode((string)$response->getBody(), true);
            if (is_array($body)) {
                $body['hue_sync_error'] = $error;
                $fresh = new \Slim\Psr7\Response();
                $fresh->getBody()->write(json_encode($body));
                return $fresh->withHeader('Content-Type', 'application/json');
            }
        }
    } elseif (in_array($route, ['update-device-config', 'update-device-group', 'delete-device-group'], true)) {
        setSetting(getDatabaseConnection($config), 'hue_sync_pending', '1');
    }
    return $response;
});
// A user's own room order (auth.php authUserRoomOrder, sent by api-proxy.php / index.php): the room lists sent to
// them get tab_order by it - rooms it lists first, in its order; any others (new rooms) after, in the shared order
const ROOM_ORDER_ROUTES = ['page-start', 'rooms', 'dashboard-update', 'all-devices'];
$app->add(function (Request $request, $handler) {
    $response = $handler->handle($request);
    $header = $request->getHeaderLine('X-HomeIO-Room-Order');
    if ($header === '' || !in_array(basename($request->getUri()->getPath()), ROOM_ORDER_ROUTES, true)) return $response;
    $order = json_decode($header, true);
    $data = json_decode((string)$response->getBody(), true);
    if (!is_array($order) || !is_array($data) || !isset($data['rooms']) || !is_array($data['rooms'])) return $response;
    $rank = array_flip(array_map('intval', $order));
    $sorted = $data['rooms'];
    usort($sorted, fn($a, $b) => [$rank[(int)$a['id']] ?? PHP_INT_MAX, (int)($a['tab_order'] ?? 0)]
                             <=> [$rank[(int)$b['id']] ?? PHP_INT_MAX, (int)($b['tab_order'] ?? 0)]);
    if (array_key_exists('tab_order', $data['rooms'][0] ?? [])) {
        foreach ($sorted as $i => &$room) $room['tab_order'] = $i + 1;
        unset($room);
        $data['rooms'] = $sorted;  // (the all-devices room list is alphabetical, for pickers: left as it is)
    }
    $fresh = new \Slim\Psr7\Response($response->getStatusCode());
    $fresh->getBody()->write(json_encode($data));
    return $fresh->withHeader('Content-Type', 'application/json');
});

// A change to the rooms (their tabs, order, names, icons, what's in them, who sees which) tells every open page to
// redraw its room tabs at once (js/api-secure.js liveHandlers.rooms), not only the page that made it
const ROOM_LAYOUT_ROUTES = ['room-tab', 'update-room', 'add-room', 'delete-room', 'update-room-order', 'camera-rooms', 'user-rooms', 'user-room-order'];
$app->add(function (Request $request, $handler) {
    $response = $handler->handle($request);
    if ($request->getMethod() === 'POST' && $response->getStatusCode() === 200
        && in_array(basename($request->getUri()->getPath()), ROOM_LAYOUT_ROUTES, true)) {
        homeioPublish('homeio/live/rooms', json_encode(['at' => microtime(true)]));
    }
    return $response;
});
// Live updates (scripts/event_hub.php): a request that may have changed what the dashboard shows tells the hub to
// look now: any change, and the command processors' process-* and the Refresh button's refresh-* calls. The device
// updaters' update-* calls run every second or so and usually change nothing, so they only do when the devices'
// shown state (deviceStateFingerprint) is different afterwards.
function deviceStateFingerprint($config) {
    return getDatabaseConnection($config)->query("
        SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', device, powerState, brightness, colorTemp, light_color, online, ROUND(power, 1),
                                          preferredPowerState, preferredBrightness, appliance_state, appliance_since,
                                          appliance_door_since, appliance_unloaded_at, appliance_drying_since)
                                ORDER BY device SEPARATOR ';'))
        FROM devices")->fetchColumn();
}

$app->add(function (Request $request, $handler) use ($config) {
    $route = basename($request->getUri()->getPath());
    $updater = $request->getMethod() === 'GET' && str_starts_with($route, 'update-');
    $before = $updater ? deviceStateFingerprint($config) : null;
    $response = $handler->handle($request);
    if ($updater ? deviceStateFingerprint($config) !== $before
                 : $request->getMethod() !== 'GET' || preg_match('/^(process|refresh)-/', $route)) {
        homeioNudge($route);
    }
    return $response;
});
// Signature check (validateApiKey) added last, so it runs first: nothing else, the scope checks included, sees an
// unsigned or altered request (Slim runs the most recently added middleware first)
$app->add('validateApiKey');
// Errors are logged, but no details (stack traces, file paths) go back: api-proxy.php passes replies to the browser
$app->addErrorMiddleware(false, true, true);

// Initialize logger
$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

// Initialize route handlers
$goveeRoutes = new GoveeRoutes($app, $config, $log);
$goveeRoutes->register();

$hueRoutes = new HueRoutes($app, $config, $log);
$hueRoutes->register();

$vesyncRoutes = new VeSyncRoutes($app, $config, $log);
$vesyncRoutes->register();

$kasaRoutes = new KasaRoutes($app, $config, $log);
$kasaRoutes->register();

$zigbeeRoutes = new ZigbeeRoutes($app, $config, $log);
$zigbeeRoutes->register();

$windowRoutes = new WindowRoutes($app, $config);
$windowRoutes->register();

$weatherRoutes = new WeatherRoutes($app, $config);
$weatherRoutes->register();

$sensiRoutes = new SensiRoutes($app, $config);
$sensiRoutes->register();

$app->post('/delete-device-group', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['groupId']);
        
        $pdo = getDatabaseConnection($config);
        
        $stmt = $pdo->prepare("DELETE FROM device_groups WHERE id = ?");
        $stmt->execute([$data['groupId']]);
        ensureScheduleTable($pdo);
        $pdo->prepare("DELETE FROM device_schedules WHERE target_type = 'group' AND target_id = ?")->execute([$data['groupId']]);

        return sendSuccessResponse($response, ['message' => 'Group deleted successfully']);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->get('/available-groups', function (Request $request, Response $response) use ($config, $log) {
    try {
        validateRequiredParams($request->getQueryParams(), ['model']);
        $model = $request->getQueryParams()['model'];
        
        $pdo = getDatabaseConnection($config);
        $stmt = $pdo->prepare("SELECT id, name FROM device_groups WHERE model = ?");
        $stmt->execute([$model]);
        
        return sendSuccessResponse($response, ['groups' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->get('/group-devices', function (Request $request, Response $response) use ($config) {
    try {
        validateRequiredParams($request->getQueryParams(), ['groupId']);
        $groupId = $request->getQueryParams()['groupId'];
        
        $pdo = getDatabaseConnection($config);
        
        // First get the devices list from device_groups
        $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
        $stmt->execute([$groupId]);
        $group = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$group) {
            throw new Exception('Group not found');
        }
        
        // Parse the JSON devices array
        $deviceIds = json_decode($group['devices'], true);
        if (!$deviceIds) {
            return sendSuccessResponse($response, ['devices' => []]);
        }
        
        // Now get the device details for each device in the group
        $placeholders = str_repeat('?,', count($deviceIds) - 1) . '?';
        $stmt = $pdo->prepare("
            SELECT device, device_name, powerState, online 
            FROM devices 
            WHERE device IN ($placeholders)
        ");
        $stmt->execute($deviceIds);
        
        return sendSuccessResponse($response, ['devices' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/update-device-group', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        $pdo = getDatabaseConnection($config);
        
        // Handle updates vs creates
        if (isset($data['id'])) {
            // Update existing group
            validateRequiredParams($data, ['name', 'model']);
            
            // Update group data
            $stmt = $pdo->prepare("
                UPDATE device_groups 
                SET name = ?,
                    model = ?,
                    devices = ?,
                    rooms = ?
                WHERE id = ?
            ");
            
            $stmt->execute([
                $data['name'],
                $data['model'],
                json_encode($data['devices'] ?? []),
                json_encode($data['rooms'] ?? []),  // Store rooms as JSON array
                $data['id']
            ]);
            
        } else {
            // Create new group
            validateRequiredParams($data, ['name', 'model']);
            
            // New groups go to the end of the list
            $stmt = $pdo->prepare("
                INSERT INTO device_groups 
                (name, model, devices, rooms, tab_order) 
                SELECT ?, ?, ?, ?, COALESCE(MAX(tab_order), 0) + 1 FROM device_groups
            ");
            
            $stmt->execute([
                $data['name'],
                $data['model'], 
                json_encode($data['devices'] ?? []),
                json_encode($data['rooms'] ?? [])  // Store rooms as JSON array
            ]);
            
            $groupId = $pdo->lastInsertId();
        }

        return sendSuccessResponse($response, ['message' => 'Group updated successfully', 'group_id' => (int)($groupId ?? $data['id'])]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Move a group one place up or down; renumbers every group so the order stays 1..n
$app->post('/move-group', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['id', 'direction']);
        if (!in_array($data['direction'], ['up', 'down'], true)) {
            throw new Exception('Direction must be "up" or "down"');
        }

        $pdo = getDatabaseConnection($config);
        $pdo->beginTransaction();

        $ids = $pdo->query("SELECT id FROM device_groups ORDER BY tab_order, name FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
        $index = array_search((int)$data['id'], array_map('intval', $ids), true);
        if ($index === false) {
            $pdo->rollBack();
            throw new Exception('Group not found');
        }

        $target = $data['direction'] === 'up' ? $index - 1 : $index + 1;
        if ($target >= 0 && $target < count($ids)) {
            [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];
        }

        $stmt = $pdo->prepare("UPDATE device_groups SET tab_order = ? WHERE id = ?");
        foreach ($ids as $position => $id) {
            $stmt->execute([$position + 1, $id]);
        }
        $pdo->commit();

        return sendSuccessResponse($response, ['message' => 'Group moved']);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->get('/rooms', function (Request $request, Response $response) use ($config) {
    try {
        // Add connection error handling
        try {
            $pdo = getDatabaseConnection($config);
        } catch (Exception $e) {
            throw new Exception('Database connection failed: ' . $e->getMessage());
        }

        // Add query error handling
        try {
            $rooms = roomTabsData($pdo);
        } catch (Exception $e) {
            throw new Exception('Failed to fetch rooms: ' . $e->getMessage());
        }
        
        return sendSuccessResponse($response, ['rooms' => $rooms]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// The rooms for the tabs (the rooms API)
function roomTabsData($pdo) {
    ensureRoomTabWith($pdo);
    return $pdo->query("SELECT id, room_name, tab_order, icon, card_order, tab_with, tab_icon FROM rooms ORDER BY tab_order")
        ->fetchAll(PDO::FETCH_ASSOC);
}

// Everything the page needs to draw itself, in one: index.php puts it in the page, so the first view needs no
// requests after the page itself (before: rooms, then dashboard-update, then all-devices, one after another)
$app->get('/page-start', function (Request $request, Response $response) use ($config) {
    try {
        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, [
            'comfort_zones' => comfortZones($pdo),
            'rooms' => roomTabsData($pdo),
            'room_temperatures' => (object)queryRoomTemperatures($pdo),
            'all_devices' => allDevicesData($pdo)
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// A room shown as the second half of another room's tab (rooms.tab_with: that room's id; null = its own tab)
function ensureRoomTabWith($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    $pdo->exec("ALTER TABLE rooms ADD COLUMN IF NOT EXISTS tab_with INT NULL");
    // tab_icon 0: a room shown on another's tab leaves its icon off the tab button (still on its room page)
    $pdo->exec("ALTER TABLE rooms ADD COLUMN IF NOT EXISTS tab_icon TINYINT(1) NOT NULL DEFAULT 1");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

$app->post('/room-tab', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['id']);
        $pdo = getDatabaseConnection($config);
        ensureRoomTabWith($pdo);
        $id = (int)$data['id'];
        if (array_key_exists('tab_icon', $data) && !array_key_exists('tab_with', $data)) {
            // Only whether its icon shows on the tab button it shares
            $pdo->prepare("UPDATE rooms SET tab_icon = ? WHERE id = ?")->execute([$data['tab_icon'] ? 1 : 0, $id]);
            return sendSuccessResponse($response, ['tab_icon' => (bool)$data['tab_icon']]);
        }
        $with = isset($data['tab_with']) && $data['tab_with'] !== '' && $data['tab_with'] !== null ? (int)$data['tab_with'] : null;
        $rooms = [];
        foreach ($pdo->query("SELECT id, tab_with FROM rooms") as $row) $rooms[(int)$row['id']] = $row['tab_with'];
        if (!array_key_exists($id, $rooms) || $id === 1) throw new Exception('Unknown room');
        if ($with !== null) {
            if ($with === $id || !array_key_exists($with, $rooms) || $with === 1) throw new Exception('Choose another room');
            if ($rooms[$with] !== null) throw new Exception('That room is already shown on another room\'s tab');
            if (in_array($id, array_map(fn($v) => $v === null ? null : (int)$v, $rooms), true)) {
                throw new Exception('Another room is shown on this room\'s tab');
            }
        }
        $pdo->prepare("UPDATE rooms SET tab_with = ? WHERE id = ?")->execute([$with, $id]);
        return sendSuccessResponse($response, ['tab_with' => $with]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Save the display order of a room's device and group cards.
// order is a list of keys: "d:<device id>" for devices, "g:<group id>" for groups.
$app->post('/update-room-order', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['id', 'order']);
        if (!is_array($data['order']) || count($data['order']) > 500) {
            throw new Exception('order must be a list of up to 500 items');
        }
        $order = [];
        foreach ($data['order'] as $key) {
            if (!is_string($key) || !preg_match('/^[dg]:[A-Za-z0-9:_-]{1,64}$/', $key)) {
                throw new Exception('Invalid order item');
            }
            $order[] = $key;
        }

        $pdo = getDatabaseConnection($config);
        $stmt = $pdo->prepare("UPDATE rooms SET card_order = ? WHERE id = ?");
        $stmt->execute([json_encode(array_values(array_unique($order))), (int)$data['id']]);
        if ($stmt->rowCount() === 0) {
            $check = $pdo->prepare("SELECT COUNT(*) FROM rooms WHERE id = ?");
            $check->execute([(int)$data['id']]);
            if (!$check->fetchColumn()) {
                throw new Exception('Room not found');
            }
        }

        return sendSuccessResponse($response, ['message' => 'Room order saved']);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/update-room', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['id', 'room_name', 'icon', 'tab_order']);
        
        $pdo = getDatabaseConnection($config);
        
        $stmt = $pdo->prepare("
            UPDATE rooms 
            SET room_name = ?,
                icon = ?,
                tab_order = ?
            WHERE id = ?
        ");
        
        $stmt->execute([
            $data['room_name'],
            $data['icon'],
            $data['tab_order'],
            $data['id']
        ]);
        
        return sendSuccessResponse($response, ['message' => 'Room updated successfully']);
        
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/add-room', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['room_name', 'icon', 'tab_order']);
        
        $pdo = getDatabaseConnection($config);
        
        $stmt = $pdo->prepare("
            INSERT INTO rooms (room_name, icon, tab_order)
            VALUES (?, ?, ?)
        ");
        
        $stmt->execute([
            $data['room_name'],
            $data['icon'],
            $data['tab_order']
        ]);
        
        return sendSuccessResponse($response, [
            'message' => 'Room added successfully',
            'room_id' => $pdo->lastInsertId()
        ]);
        
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/delete-room', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['id']);
        
        $pdo = getDatabaseConnection($config);

        // First let's just try to delete the room without the device check for testing
        $stmt = $pdo->prepare("DELETE FROM rooms WHERE id = ? AND id != 1");
        $stmt->execute([$data['id']]);
        
        if ($stmt->rowCount() === 0) {
            throw new Exception('Room not found or cannot be deleted');
        }

        // Sensors reading in it now read in their other rooms only
        ensureSensorRooms($pdo);
        $gone = (int)$data['id'];
        foreach ($pdo->query("SELECT mac, rooms FROM thermometers WHERE rooms LIKE '%$gone%'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            saveSensorRooms($pdo, 'sensor', $row['mac'], array_diff(sensorRoomList($row['rooms']), [$gone]));
        }
        foreach ($pdo->query("SELECT id, sensor_rooms FROM sensi_thermostats WHERE sensor_rooms LIKE '%$gone%'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            saveSensorRooms($pdo, 'thermostat', $row['id'], array_diff(sensorRoomList($row['sensor_rooms']), [$gone]));
        }
        
        return sendSuccessResponse($response, ['message' => 'Room deleted successfully']);
        
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->get('/device-config', function (Request $request, Response $response) use ($config) {
    try {
        validateRequiredParams($request->getQueryParams(), ['device']);
        $deviceId = $request->getQueryParams()['device'];
        
        $pdo = getDatabaseConnection($config);
        
        // First check if this is a group ID (only all-digit IDs; MariaDB would cast "682a0c16-..." to 682)
        $isGroup = false;
        if (ctype_digit((string)$deviceId)) {
            $groupStmt = $pdo->prepare("SELECT id FROM device_groups WHERE id = ?");
            $groupStmt->execute([$deviceId]);
            $isGroup = $groupStmt->fetch(PDO::FETCH_ASSOC);
        }
        
        if ($isGroup) {
            // Handle group configuration
            $groupDataStmt = $pdo->prepare("
                SELECT dg.*, 
                       GROUP_CONCAT(DISTINCT r.id) as room_ids,
                       d.low, d.medium, d.high, d.preferredColorTem
                FROM device_groups dg
                LEFT JOIN (
                    -- The group's main device is the first in its list
                    SELECT d.* 
                    FROM devices d 
                    INNER JOIN device_groups dg2 ON d.device = JSON_UNQUOTE(JSON_EXTRACT(dg2.devices, '$[0]'))
                    WHERE dg2.id = ?
                ) d ON 1=1
                LEFT JOIN rooms r ON JSON_CONTAINS(r.devices, JSON_QUOTE(dg.id))
                WHERE dg.id = ?
                GROUP BY dg.id
            ");
            $groupDataStmt->execute([$deviceId, $deviceId]);
            $groupData = $groupDataStmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$groupData) {
                throw new Exception('Group not found');
            }
            
            // Parse the rooms JSON
            $rooms = json_decode($groupData['rooms'] ?? '[]', true);
            
            return sendSuccessResponse($response, array_merge(
                [
                    'low' => $groupData['low'] ?? 25,
                    'medium' => $groupData['medium'] ?? 50,
                    'high' => $groupData['high'] ?? 100,
                    'preferredColorTem' => $groupData['preferredColorTem'],  // no default: saving would write it to every member
                    'preferredName' => $groupData['name'] ?? '',
                    'icon' => $groupData['icon'] ?? null,  // its own icon (empty: the default for its name)
                ],
                ['rooms' => $rooms ?? []]
            ));
        } else {
            // Get device configuration
            ensurePowerTables($pdo);
            ensurePowerLock($pdo);
            $stmt = $pdo->prepare("SELECT low, medium, high, preferredColorTem, show_in_room, preferredName, icon, spin_when_on,
                                          brand, model, supportCmds, appliance_type, appliance_watts, appliance_idle_minutes,
                                          appliance_door_watts, appliance_off_watts, appliance_drying_watts, power_lock, show_power, in_use_watts
                                   FROM devices WHERE device = ?");
            $stmt->execute([$deviceId]);
            $deviceConfig = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$deviceConfig) {
                throw new Exception('Device not found');
            }
            // Plugs that report their power draw get a Power history button and can watch an appliance
            $deviceConfig['measures_power'] = deviceMeasuresPower($deviceConfig);
            $deviceConfig['appliance_types'] = APPLIANCE_TYPES;
            $deviceConfig['in_use_default'] = IN_USE_WATTS;
            unset($deviceConfig['brand'], $deviceConfig['model'], $deviceConfig['supportCmds']);
            // A sensor whose humidity the card shows (display only), and the sensors to choose from
            ensureCardSensorColumn($pdo);
            $stmt = $pdo->prepare("SELECT card_sensor FROM devices WHERE device = ?");
            $stmt->execute([$deviceId]);
            $deviceConfig['card_sensor'] = $stmt->fetchColumn() ?: '';
            $deviceConfig['sensors'] = array_values(array_map(fn($s) => ['id' => $s['id'], 'name' => $s['name']],
                array_filter(climateSensors($pdo), fn($s) => $s['humidity'] !== null)));

            // Get rooms this device belongs to
            $roomStmt = $pdo->prepare("SELECT id FROM rooms WHERE JSON_CONTAINS(devices, ?)");
            $roomStmt->execute([json_encode($deviceId)]);
            $rooms = $roomStmt->fetchAll(PDO::FETCH_COLUMN);

            // Get groups this device belongs to
            $groupStmt = $pdo->prepare("
                SELECT id FROM device_groups 
                WHERE JSON_CONTAINS(devices, ?)
            ");
            $groupStmt->execute([json_encode($deviceId)]);
            $groups = $groupStmt->fetchAll(PDO::FETCH_COLUMN);

            return sendSuccessResponse($response, array_merge(
                $deviceConfig,
                ['rooms' => $rooms, 'groups' => $groups]
            ));
        }
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Color temperature presets offered in device settings, in Kelvin; null means "leave as is"
const COLOR_TEMP_PRESETS = [2700, 4000, 5000, 6500];

// '' or null clears the setting; anything else must be one of the presets
function parseColorTempSetting($value) {
    if ($value === '' || $value === null) return null;
    if (!in_array((int)$value, COLOR_TEMP_PRESETS, true)) {
        throw new Exception('Invalid color temperature');
    }
    return (int)$value;
}

// A newly chosen warmth shows straight away on lights that are already on and support it
function applyColorTempNow($pdo, $devices, $kelvin) {
    if (!$kelvin || !$devices) return;
    $placeholders = implode(',', array_fill(0, count($devices), '?'));
    $stmt = $pdo->prepare("
        INSERT INTO command_queue (device, model, command, brand)
        SELECT device, model, ?, brand FROM devices
        WHERE device IN ($placeholders) AND powerState = 'on' AND JSON_CONTAINS(supportCmds, '\"colorTem\"')
    ");
    $stmt->execute(array_merge([json_encode(['name' => 'colorTem', 'value' => $kelvin])], $devices));
    if ($stmt->rowCount()) {
        wakeCommandProcessor();
    }
}

// Group cards take their brightness presets from their member devices, so saving a group's
// presets updates every member; name and rooms belong to the group itself
function updateGroupConfig($pdo, $data, $response) {
    if (!ctype_digit((string)$data['device'])) {
        throw new Exception('Invalid group ID');
    }
    $groupId = (int)$data['device'];

    $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
    $stmt->execute([$groupId]);
    $members = $stmt->fetchColumn();
    if ($members === false) {
        throw new Exception('Group not found');
    }
    $members = json_decode($members ?: '[]', true) ?: [];

    $updates = [];
    $params = [];
    foreach (['low', 'medium', 'high'] as $field) {
        if (isset($data[$field]) && (int)$data[$field] > 0) {
            $updates[] = "$field = ?";
            $params[] = (int)$data[$field];
        }
    }
    $colorTemp = null;
    if (array_key_exists('preferredColorTem', $data)) {
        $colorTemp = parseColorTempSetting($data['preferredColorTem']);
        $updates[] = "preferredColorTem = ?";
        $params[] = $colorTemp;
    }
    if ($updates && $members) {
        $placeholders = implode(',', array_fill(0, count($members), '?'));
        $pdo->prepare("UPDATE devices SET " . implode(', ', $updates) . " WHERE device IN ($placeholders)")
            ->execute(array_merge($params, $members));
        applyColorTempNow($pdo, $members, $colorTemp);
    }

    $name = trim($data['preferredName'] ?? '');
    if ($name !== '') {
        $pdo->prepare("UPDATE device_groups SET name = ? WHERE id = ?")->execute([$name, $groupId]);
    }

    // Its own icon, like a device's (a Font Awesome name or one HomeIO draws; empty = the default for its name)
    if (array_key_exists('icon', $data)) {
        $icon = trim((string)$data['icon']);
        if ($icon !== '' && !preg_match('/^fa-[a-z0-9-]{1,60}$/', $icon)) {
            throw new Exception('Invalid icon name');
        }
        $pdo->exec("ALTER TABLE device_groups ADD COLUMN IF NOT EXISTS icon VARCHAR(64) NULL");
        $pdo->prepare("UPDATE device_groups SET icon = ? WHERE id = ?")->execute([$icon !== '' ? $icon : null, $groupId]);
    }

    if (isset($data['rooms']) && is_array($data['rooms'])) {
        $roomIds = array_values(array_unique(array_map('intval', $data['rooms'])));
        $pdo->prepare("UPDATE device_groups SET rooms = ? WHERE id = ?")->execute([json_encode($roomIds), $groupId]);
    }

    return sendSuccessResponse($response, ['message' => 'Group updated successfully']);
}

// The configured cameras, plus "views": extra cards of a camera with their own name and zoom (e.g. two cards of
// one camera in a room, zoomed on different spots). Each entry has its rooms and zoom; 'source' is the camera
// whose picture it shows. Never a camera's address or login.
function cameraList($pdo) {
    global $config;
    $rooms = json_decode(getSetting($pdo, 'camera_rooms') ?? '', true) ?: [];
    $zooms = json_decode(getSetting($pdo, 'camera_zoom') ?? '', true) ?: [];
    $views = json_decode(getSetting($pdo, 'camera_views') ?? '', true) ?: [];
    $list = [];
    $cameras = [];
    // The order set in Camera Settings (camera_order: camera ids); cameras it doesn't list follow in config.php order
    $order = array_flip(json_decode(getSetting($pdo, 'camera_order') ?? '', true) ?: []);
    $configured = $config['cameras'] ?? [];
    $privacy = cameraPrivacy($pdo);  // Camera Settings > Privacy: {id: {since, until}} for cameras hidden now
    usort($configured, fn($a, $b) => ($order[$a['id']] ?? PHP_INT_MAX) <=> ($order[$b['id']] ?? PHP_INT_MAX));
    foreach ($configured as $camera) {
        $entry = [
            'id' => $camera['id'],
            'source' => $camera['id'],
            'name' => $camera['name'] ?? $camera['id'],
            'configured' => ($camera['user'] ?? '') !== '' && ($camera['password'] ?? '') !== '',
            // port-9000-only cameras have no RTSP: snapshots only, unless config.php gives an RTSP address (a bridge)
            'live' => ($camera['type'] ?? '') !== 'port9000' || !empty($camera['rtsp_url']),
            // its full-quality stream is H.264, so the full-screen view can use it in any browser
            'main_h264' => !empty($camera['main_h264']),
            // Picture shape ("32/9") from config.php, so cards start at the right size before a picture arrives
            'aspect' => preg_match('#^\d+(\.\d+)?\s*/\s*\d+(\.\d+)?$#', $camera['aspect'] ?? '') ? $camera['aspect'] : null,
            // Footage it uploads over FTP (camera-recordings.php): only cameras with a folder on the recordings drive
            'recordings' => is_dir(rtrim($config['camera_recordings_path'] ?? '/srv/cameras', '/') . '/'
                . basename($camera['ftp_dir'] ?? $camera['id'])),
            // Snapshots saved every few seconds (scripts/camera_snapshot_capture.py), for cameras with 'capture'
            'snapshots' => !empty($camera['capture']),
            // ...and kept as a history (off once Frigate records the camera: then only the latest picture is kept)
            'snapshot_history' => !empty($camera['capture']) && ($camera['capture_history'] ?? true) !== false,
            // Frigate records its footage and detections (frigate.php, js/frigate.js)
            'footage' => !empty($camera['frigate']),
            'frigate_ui' => !empty($camera['frigate']) && !empty($config['frigate_ui_url']) ? 'frigate-sso.php' : null,  // signed in for admins
            'privacy' => $privacy[$camera['id']] ?? null,  // its views share it (they're the same picture)
            // The public demo's cameras (shared/demo.php): a looping clip (open-licensed) instead of a real camera
            'demo_video' => demoMode() ? ($camera['demo_video'] ?? null) : null,
            'demo_poster' => demoMode() ? ($camera['demo_poster'] ?? null) : null,
            'demo_credit' => demoMode() ? ($camera['demo_credit'] ?? null) : null,
        ];
        $cameras[$camera['id']] = $entry;
        $list[] = $entry + ['rooms' => $rooms[$camera['id']] ?? [], 'zoom' => $zooms[$camera['id']] ?? null];
    }
    foreach ($views as $id => $view) {
        if (!isset($cameras[$view['camera'] ?? ''])) continue;  // its camera was taken out of config.php
        $list[] = ['id' => $id, 'name' => $view['name']] + $cameras[$view['camera']]
            + ['view' => true, 'rooms' => $rooms[$id] ?? [], 'zoom' => $zooms[$id] ?? null];
    }
    return $list;
}

// The Washer & Dryer card: which plug watches each machine, and the rooms showing the card. The machines' status
// comes from those plugs' appliance status in the device list.
function laundryCard($pdo) {
    $saved = json_decode(getSetting($pdo, 'laundry_card') ?? '', true) ?: [];
    return [
        'washer' => $saved['washer'] ?? null,
        'dryer' => $saved['dryer'] ?? null,
        'rooms' => array_values(array_map('intval', $saved['rooms'] ?? []))
    ];
}

// Scenes and the cards their buttons are on (shared/scenes.php, js/scenes.js). GET -> {scenes, cards, targets: what a
// scene can set, each with how it is now}. POST save-scene {id?, name, icon, actions}, save-scene-card {id?, name, rooms,
// scenes}, delete-scene and order-scenes {kind: 'scene' or 'card', id / ids}; run-scene {scene} sets everything in it.
$app->get('/scenes', function (Request $request, Response $response) use ($config) {
    try {
        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, ['scenes' => sceneList($pdo), 'cards' => sceneCardList($pdo), 'targets' => array_values(sceneTargets($pdo))]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

foreach (['save-scene' => fn($pdo, $data) => ['id' => saveScene($pdo, $data)],
          'save-scene-card' => fn($pdo, $data) => ['id' => saveSceneCard($pdo, $data)],
          'delete-scene' => function ($pdo, $data) { deleteScene($pdo, $data['kind'] ?? '', $data['id'] ?? 0); return []; },
          'order-scenes' => function ($pdo, $data) { orderScenes($pdo, $data['kind'] ?? '', (array)($data['ids'] ?? [])); return []; }] as $route => $change) {
    $app->post("/$route", function (Request $request, Response $response) use ($config, $log, $change) {
        try {
            $data = json_decode($request->getBody()->getContents(), true) ?: [];
            $pdo = getDatabaseConnection($config);
            return sendSuccessResponse($response, $change($pdo, $data) + ['scenes' => sceneList($pdo), 'cards' => sceneCardList($pdo)]);
        } catch (Exception $e) {
            return sendErrorResponse($response, $e, $log);
        }
    });
}

$app->post('/run-scene', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        validateRequiredParams($data, ['scene']);
        // source, quiet, off and fade are for HomeIO's own scripts (requestScene): a person's request always names them
        $options = $request->hasHeader('X-HomeIO-User') ? [] : array_intersect_key($data, ['source' => 1, 'quiet' => 1, 'off' => 1, 'fade' => 1]);
        return sendSuccessResponse($response, runScene(getDatabaseConnection($config), $data['scene'], requestUser($request), $log, $options));
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// The Refrigerator card's sensors and rooms (shared/fridge_card.php): POST {fridge, freezer, rooms, limits}, any of them
$app->post('/fridge-card', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        $card = saveFridgeCard(getDatabaseConnection($config), $data);
        homeioNudge('fridge-card');
        return sendSuccessResponse($response, ['fridge' => $card]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Change the card: washer / dryer (a plug that measures power, or '' for none) and/or rooms. A chosen plug watches
// that machine; one taken off the card goes back to being a normal plug.
$app->post('/laundry-card', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        $pdo = getDatabaseConnection($config);
        ensurePowerTables($pdo);
        $card = laundryCard($pdo);
        $next = $card;
        foreach (['washer', 'dryer'] as $role) {
            if (array_key_exists($role, $data)) $next[$role] = $data[$role] === '' || $data[$role] === null ? null : (string)$data[$role];
        }
        if ($next['washer'] !== null && $next['washer'] === $next['dryer']) {
            throw new Exception('The washer and dryer need different plugs');
        }
        foreach (['washer', 'dryer'] as $role) {
            if ($next[$role] === null) continue;
            $stmt = $pdo->prepare("SELECT brand, model, supportCmds FROM devices WHERE device = ?");
            $stmt->execute([$next[$role]]);
            $device = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$device || !deviceMeasuresPower($device)) {
                throw new Exception("The $role's plug must be one that measures power");
            }
        }
        if (array_key_exists('rooms', $data)) {
            if (!is_array($data['rooms'])) throw new Exception('Invalid rooms');
            $next['rooms'] = array_values(array_unique(array_map('intval', $data['rooms'])));
        }

        foreach (['washer', 'dryer'] as $role) {
            $old = $card[$role];
            if ($old !== null && $old !== $next['washer'] && $old !== $next['dryer']) {
                $stmt = $pdo->prepare("SELECT appliance_type FROM devices WHERE device = ?");
                $stmt->execute([$old]);
                if ($stmt->fetchColumn() === $role) setApplianceType($pdo, $old, null);  // left alone if changed since
            }
        }
        foreach (['washer', 'dryer'] as $role) {
            if ($next[$role] !== null) setApplianceType($pdo, $next[$role], $role);
        }
        setSetting($pdo, 'laundry_card', json_encode($next));
        return sendSuccessResponse($response, ['laundry' => $next]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Washer & Dryer: mark a finished load as taken out by hand (e.g. a wash that won't go in the dryer), so the card
// stops showing Done and its "still in the machine" reminders stop. Body: {role: washer|dryer}
$app->post('/laundry-emptied', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        $role = $data['role'] ?? '';
        if (!in_array($role, ['washer', 'dryer'], true)) throw new Exception('role must be washer or dryer');
        $pdo = getDatabaseConnection($config);
        ensurePowerTables($pdo);
        $device = laundryCard($pdo)[$role] ?? null;
        if (!$device) throw new Exception("No $role plug chosen");
        $stmt = $pdo->prepare("UPDATE devices SET appliance_unloaded_at = NOW() WHERE device = ? AND appliance_state <> 'running'");
        $stmt->execute([$device]);
        if (!$stmt->rowCount()) throw new Exception("The $role is running");
        $name = $pdo->prepare("SELECT COALESCE(preferredName, device_name) FROM devices WHERE device = ?");
        $name->execute([$device]);
        logActivity($pdo, 'user', requestUser($request), 'device', $device, (string)$name->fetchColumn(), ['name' => 'unload', 'value' => 'manual']);
        return sendSuccessResponse($response, []);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Washer & Dryer alerts (shared/notify.php): the settings, and where the phone subscribes
$app->get('/laundry-alerts', function (Request $request, Response $response) use ($config) {
    try {
        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, [
            'settings' => laundryAlertSettings($pdo),
            // Lights that can show a color, for the one that turns red while a load waits
            'lights' => $pdo->query("SELECT device AS id, COALESCE(NULLIF(preferredName, ''), device_name) AS name FROM devices
                                     WHERE supportCmds LIKE '%\"color\"%' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC),
            // Who gets washer / dryer alerts (names only: topics are in Notifications, for admins)
            'recipients' => array_values(array_map(fn($r) => ['name' => $r['name'],
                    'washer' => in_array('washer', $r['categories'] ?? [], true), 'dryer' => in_array('dryer', $r['categories'] ?? [], true)],
                array_filter(notifyRecipients(), fn($r) => !empty($r['enabled'])
                    && array_intersect(['washer', 'dryer'], $r['categories'] ?? []))))
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/laundry-alerts', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        $pdo = getDatabaseConnection($config);
        $settings = laundryAlertSettings($pdo);
        foreach (['done', 'started', 'plug_problem'] as $key) {
            if (array_key_exists($key, $data)) $settings[$key] = (bool)$data[$key];
        }
        if (array_key_exists('remind_minutes', $data)) {
            $remind = array_values(array_unique(array_map('intval', (array)$data['remind_minutes'])));
            if (array_diff($remind, LAUNDRY_REMIND_CHOICES)) throw new Exception('Invalid reminder times');
            sort($remind);
            $settings['remind_minutes'] = $remind;
        }
        foreach (['long_washer_minutes' => 600, 'long_dryer_minutes' => 600, 'door_minutes' => 240] as $key => $max) {
            if (!array_key_exists($key, $data)) continue;
            $minutes = (int)$data[$key];
            if ($minutes < 0 || $minutes > $max) throw new Exception("Minutes must be 0 (off) to $max");
            $settings[$key] = $minutes;
        }
        foreach (['quiet_start', 'quiet_end'] as $key) {
            if (!array_key_exists($key, $data)) continue;
            if ($data[$key] !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $data[$key])) throw new Exception('Invalid quiet hours');
            $settings[$key] = $data[$key];
        }
        if (array_key_exists('lights', $data)) {
            $lights = array_values(array_unique(array_map('strval', (array)$data['lights'])));
            $stmt = $pdo->prepare("SELECT 1 FROM devices WHERE device = ? AND supportCmds LIKE '%\"color\"%'");
            foreach ($lights as $light) {
                $stmt->execute([$light]);
                if (!$stmt->fetchColumn()) throw new Exception('A chosen light can\'t show a color');
            }
            $settings['lights'] = $lights;
        }
        notifySaveSetting($pdo, 'laundry_alerts', $settings);
        return sendSuccessResponse($response, ['settings' => $settings]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// A test alert: to one recipient (id), or to everyone who gets washer or dryer alerts (the Washer & Dryer Alerts tab)
$app->post('/test-notification', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        $id = isset($data['id']) ? (string)$data['id'] : null;
        $title = 'HomeIO test';
        $message = 'Alerts from HomeIO will arrive like this.';
        if ($id !== null) {
            $ok = sendNotification($title, $message, 3, ['bell'], null, $id);
        } else {
            if (!notifyConfigured('washer') && !notifyConfigured('dryer')) throw new Exception('Nobody gets washer or dryer alerts (Configuration > Notifications)');
            $ok = false;  // once to each of them, even one getting both
            foreach (notifyRecipients() as $r) {
                if (!empty($r['enabled']) && array_intersect(['washer', 'dryer'], $r['categories'] ?? [])) {
                    $ok = sendNotification($title, $message, 3, ['bell'], null, $r['id']) || $ok;
                }
            }
        }
        if (!$ok) throw new Exception('ntfy did not accept the alert');
        return sendSuccessResponse($response, ['message' => 'Sent']);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Camera alerts (Configuration > Notifications, admins): which objects on which camera alert, and the cooldown. The
// cameras and the objects Frigate watches for on each come from Frigate itself (scripts/frigate_monitor.php sends).
$app->get('/camera-alerts', function (Request $request, Response $response) use ($config) {
    try {
        $names = [];
        foreach ($config['cameras'] ?? [] as $camera) {
            if (!empty($camera['frigate'])) $names[$camera['frigate']] = $camera['name'] ?? $camera['frigate'];
        }
        $cameras = [];
        $curl = curl_init(rtrim($config['frigate_url'] ?? 'http://127.0.0.1:5000', '/') . '/api/config');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10]);
        $frigate = json_decode((string)curl_exec($curl), true);
        curl_close($curl);
        foreach ($frigate['cameras'] ?? [] as $id => $camera) {
            $cameras[] = ['id' => $id, 'name' => $names[$id] ?? ucfirst($id), 'labels' => $camera['objects']['track'] ?? []];
        }
        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, ['settings' => cameraAlertSettings($pdo), 'snoozed' => (object)cameraSnoozes($pdo),
                                               'cameras' => $cameras, 'frigate_running' => $frigate !== null]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/camera-alerts', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        if (isset($data['snooze'])) {  // {snooze: {camera, until}}: quiet that camera until then (0: resume)
            $camera = (string)($data['snooze']['camera'] ?? '');
            $until = (int)($data['snooze']['until'] ?? 0);
            if (!preg_match('/^[a-z0-9_-]{1,32}$/', $camera)) throw new Exception('Invalid camera');
            if ($until > time() + 7 * 86400) throw new Exception('Snooze can be at most a week');
            return sendSuccessResponse($response, ['snoozed' => (object)setCameraSnooze(getDatabaseConnection($config), $camera, $until)]);
        }
        $cameras = [];
        foreach ((array)($data['cameras'] ?? []) as $camera => $labels) {
            if (!preg_match('/^[a-z0-9_-]{1,32}$/', (string)$camera)) throw new Exception('Invalid camera');
            $cameras[$camera] = array_values(array_unique(array_filter((array)$labels, fn($l) => preg_match('/^[a-z_]{1,24}$/', (string)$l))));
        }
        $cooldown = (int)($data['cooldown_minutes'] ?? 5);
        if ($cooldown < 0 || $cooldown > 240) throw new Exception('Cooldown must be 0 to 240 minutes');
        $settings = ['cameras' => $cameras, 'cooldown_minutes' => $cooldown];
        notifySaveSetting(getDatabaseConnection($config), 'camera_alerts', $settings);
        return sendSuccessResponse($response, ['settings' => $settings]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Configuration > Notifications (js/notifications.js, admins only): who gets which alerts, as ntfy topics
$app->get('/notify-recipients', function (Request $request, Response $response) use ($config) {
    try {
        return sendSuccessResponse($response, ['recipients' => notifyRecipients(), 'categories' => NOTIFY_CATEGORIES,
                                               'default_server' => NOTIFY_DEFAULT_SERVER]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/notify-recipients', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        if (!isset($data['recipients']) || !is_array($data['recipients']) || count($data['recipients']) > 20) {
            throw new Exception('Invalid recipients');
        }
        $clean = [];
        $ids = [];
        $before = array_column(notifyRecipients(), null, 'id');
        foreach ($data['recipients'] as $r) {
            $name = trim((string)($r['name'] ?? ''));
            $topic = trim((string)($r['topic'] ?? ''));
            $server = trim((string)($r['server'] ?? '')) ?: NOTIFY_DEFAULT_SERVER;
            $id = preg_match('/^[a-z0-9]{1,24}$/', (string)($r['id'] ?? '')) ? $r['id'] : bin2hex(random_bytes(6));
            if ($name === '' || mb_strlen($name) > 40) throw new Exception('Each recipient needs a name (up to 40 characters)');
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $topic)) throw new Exception("$name: the topic can only use letters, numbers, - and _");
            if (!preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?/?$#', $server)) throw new Exception("$name: the server must look like https://ntfy.sh");
            if (isset($ids[$id])) $id = bin2hex(random_bytes(6));
            $ids[$id] = true;
            // Blackout hours: both or neither (not sent, by a page from before them: as they were)
            $quiet = array_key_exists('quiet_start', $r) ? $r : ($before[$id] ?? []);
            $start = (string)($quiet['quiet_start'] ?? '');
            $end = (string)($quiet['quiet_end'] ?? '');
            if ($start === '' || $end === '') $start = $end = '';
            foreach ([$start, $end] as $time) if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) throw new Exception("$name: invalid blackout time");
            if ($start !== '' && $start === $end) throw new Exception("$name: the blackout must start and end at different times");
            $clean[] = ['quiet_start' => $start, 'quiet_end' => $end, 'quiet_urgent' => (bool)($quiet['quiet_urgent'] ?? true),
                        'id' => $id, 'name' => $name, 'server' => rtrim($server, '/'), 'topic' => $topic,
                        'categories' => array_values(array_intersect(array_keys(NOTIFY_CATEGORIES), (array)($r['categories'] ?? []))),
                        'enabled' => !empty($r['enabled'])];
        }
        notifySaveSetting(getDatabaseConnection($config), 'ntfy_recipients', $clean);
        return sendSuccessResponse($response, ['recipients' => $clean]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Configuration > Notifications: the alerts sent (or kept back by a blackout), newest first. ?days= (1, 7, 30), &category=
$app->get('/notification-log', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        $category = isset(NOTIFY_CATEGORIES[$params['category'] ?? '']) ? $params['category'] : null;
        return sendSuccessResponse($response, ['entries' => notificationLog(getDatabaseConnection($config), historyPeriod($params, max(1, min(NOTIFY_LOG_DAYS, (int)($params['days'] ?? 7))) * 86400), $category),
                                               'categories' => NOTIFY_CATEGORIES, 'limit' => 500]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Which rooms show a camera's or view's card; a view in no room any more is deleted
$app->post('/camera-rooms', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['id', 'rooms']);
        $pdo = getDatabaseConnection($config);
        if (!in_array($data['id'], array_column(cameraList($pdo), 'id'), true) || !is_array($data['rooms'])) {
            throw new Exception('Unknown camera or invalid rooms');
        }
        $saved = json_decode(getSetting($pdo, 'camera_rooms') ?? '', true) ?: [];
        $saved[$data['id']] = array_values(array_unique(array_map('intval', $data['rooms'])));
        $views = json_decode(getSetting($pdo, 'camera_views') ?? '', true) ?: [];
        if (!$saved[$data['id']] && isset($views[$data['id']])) {
            unset($views[$data['id']], $saved[$data['id']]);
            setSetting($pdo, 'camera_views', json_encode((object)$views));
            $zooms = json_decode(getSetting($pdo, 'camera_zoom') ?? '', true) ?: [];
            unset($zooms[$data['id']]);
            setSetting($pdo, 'camera_zoom', json_encode((object)$zooms));
        }
        setSetting($pdo, 'camera_rooms', json_encode((object)$saved));
        return sendSuccessResponse($response, ['rooms' => $saved[$data['id']] ?? []]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Camera Settings: the order cameras are listed in (the Cameras page and everywhere cameras are listed)
$app->post('/camera-order', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        $ids = array_column($config['cameras'] ?? [], 'id');
        if (!isset($data['order']) || !is_array($data['order']) || array_diff($data['order'], $ids)) {
            throw new Exception('order must list camera ids');
        }
        $pdo = getDatabaseConnection($config);
        setSetting($pdo, 'camera_order', json_encode(array_values(array_unique($data['order']))));
        return sendSuccessResponse($response, ['order' => array_column(array_filter(cameraList($pdo), fn($c) => empty($c['view'])), 'id')]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Camera Settings > Privacy: hide a camera's live picture from everyone. {camera, minutes}: for that long (0: until
// turned off); {camera, off: true}: show it again. Pages drop the picture within a second (the live hub).
$app->post('/camera-privacy', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        $id = (string)($data['camera'] ?? '');
        if (!in_array($id, array_column($config['cameras'] ?? [], 'id'), true)) throw new Exception('Unknown camera');
        $pdo = getDatabaseConnection($config);
        if (!empty($data['off'])) {
            $privacy = setCameraPrivacy($pdo, $id, null);
        } else {
            $minutes = (int)($data['minutes'] ?? -1);
            if ($minutes < 0 || $minutes > 7 * 24 * 60) throw new Exception('minutes must be 0 (until turned off) to a week');
            $privacy = setCameraPrivacy($pdo, $id, $minutes ? time() + $minutes * 60 : 0);
        }
        $log->logInfoMsg("Camera privacy: $id " . (isset($privacy[$id]) ? ($privacy[$id]['until'] ? 'on until ' . date('Y-m-d H:i', $privacy[$id]['until']) : 'on until turned off') : 'off'));
        return sendSuccessResponse($response, ['privacy' => (object)$privacy]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Camera Settings > Dashboards (administrators): screens paired to show camera live views without a login
// (camera-view.php, shared/camera_viewers.php). GET lists them; POST {name, cameras}: a one-time pairing code;
// POST {revoke: id}: unpair that screen (or cancel its code).
// Camera Settings > Activity: who watched which live camera and when (shared/camera_view_log.php), ?days= (1-90)
$app->get('/camera-views', function (Request $request, Response $response) use ($config) {
    try {
        $days = max(1, min(90, (int)($request->getQueryParams()['days'] ?? 7)));
        // automated: the screenshot login (config.php screenshot_user) or a headless browser, hidden unless asked for
        $bot = $config['screenshot_user']['username'] ?? null;
        $views = array_map(fn($v) => $v + ['automated' => ($bot !== null && ($v['viewer'] === $bot || str_starts_with($v['viewer'], "$bot ")))
            || str_contains((string)$v['user_agent'], 'HeadlessChrome')], cameraViewList(getDatabaseConnection($config), historyPeriod($request->getQueryParams(), $days * 86400)));
        return sendSuccessResponse($response, ['views' => $views, 'now' => time()]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->get('/camera-viewers', function (Request $request, Response $response) use ($config) {
    try {
        return sendSuccessResponse($response, ['viewers' => cameraViewerList(getDatabaseConnection($config)),
                                               'code_minutes' => CAMERA_VIEWER_CODE_MINUTES]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/camera-viewers', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        $pdo = getDatabaseConnection($config);
        if (isset($data['revoke'])) {
            cameraViewerRevoke($pdo, (int)$data['revoke']);
            $log->logInfoMsg('Camera dashboard ' . (int)$data['revoke'] . ' unpaired');
            return sendSuccessResponse($response, ['viewers' => cameraViewerList($pdo)]);
        }
        $made = cameraViewerCreateCode($pdo, $config, (string)($data['name'] ?? ''), (array)($data['cameras'] ?? []));
        $log->logInfoMsg('Camera dashboard code made for "' . trim((string)$data['name']) . '"');
        return sendSuccessResponse($response, $made + ['viewers' => cameraViewerList($pdo)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Another card of a camera ("Nursery 2"), put in a room straight away
$app->post('/camera-view', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['camera', 'room']);
        $pdo = getDatabaseConnection($config);
        $camera = null;
        foreach (cameraList($pdo) as $entry) {
            if ($entry['id'] === $data['camera'] && empty($entry['view'])) $camera = $entry;
        }
        if (!$camera) throw new Exception('Unknown camera');
        $views = json_decode(getSetting($pdo, 'camera_views') ?? '', true) ?: [];
        $count = 2 + count(array_filter($views, fn($v) => ($v['camera'] ?? '') === $camera['id']));
        for ($n = $count; isset($views["{$camera['id']}-v$n"]); $n++);
        $id = "{$camera['id']}-v$n";
        $views[$id] = ['camera' => $camera['id'], 'name' => "{$camera['name']} $n"];
        setSetting($pdo, 'camera_views', json_encode((object)$views));
        $rooms = json_decode(getSetting($pdo, 'camera_rooms') ?? '', true) ?: [];
        $rooms[$id] = [(int)$data['room']];
        setSetting($pdo, 'camera_rooms', json_encode((object)$rooms));
        return sendSuccessResponse($response, ['id' => $id, 'name' => $views[$id]['name']]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// A camera's or view's zoom ({s, u, v}: scale and the picture point at the middle, 0-1), or null for none
$app->post('/camera-zoom', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['id']);
        $pdo = getDatabaseConnection($config);
        if (!in_array($data['id'], array_column(cameraList($pdo), 'id'), true)) throw new Exception('Unknown camera');
        $zooms = json_decode(getSetting($pdo, 'camera_zoom') ?? '', true) ?: [];
        $zoom = $data['zoom'] ?? null;
        if (is_array($zoom) && is_numeric($zoom['s'] ?? null) && (float)$zoom['s'] > 1.01) {
            $clamp = fn($n, $lo, $hi) => round(min($hi, max($lo, (float)$n)), 4);
            $zooms[$data['id']] = ['s' => $clamp($zoom['s'], 1, 6), 'u' => $clamp($zoom['u'] ?? .5, 0, 1), 'v' => $clamp($zoom['v'] ?? .5, 0, 1)];
        } else {
            unset($zooms[$data['id']]);
        }
        setSetting($pdo, 'camera_zoom', json_encode((object)$zooms));
        return sendSuccessResponse($response, ['zoom' => $zooms[$data['id']] ?? null]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Cameras page
$app->get('/cameras', function (Request $request, Response $response) use ($config, $log) {
    try {
        $cameras = cameraList(getDatabaseConnection($config));
        return sendSuccessResponse($response, ['cameras' => $cameras]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// House Map: where things sit on the floor plans, one layout per layer, each {id: {x, y, floor}} with x/y in percent
// of that floor's plan and floor 'main' or 'basement'. Layers: temps (a thermometer's MAC or "thermostat:<id>",
// settings house_map_layout), cameras (camera or view id, house_map_cameras), devices (device id, house_map_devices).
// Anything left out isn't on that layer.
const HOUSE_MAP_LAYERS = ['temps' => 'house_map_layout', 'cameras' => 'house_map_cameras', 'devices' => 'house_map_devices'];

$app->get('/house-map-layout', function (Request $request, Response $response) use ($config, $log) {
    try {
        $pdo = getDatabaseConnection($config);
        $layers = [];
        $hidden = json_decode($request->getHeaderLine('X-HomeIO-Hidden-Pages') ?: '[]', true) ?: [];  // Users > Pages
        foreach (HOUSE_MAP_LAYERS as $layer => $setting) {
            if (in_array("map-$layer", $hidden, true)) continue;
            $layout = json_decode(getSetting($pdo, $setting) ?? '', true);
            $layers[$layer] = (object)(is_array($layout) ? $layout : []);
        }
        $layers += ['temps' => (object)[]];
        // 'layout' (the temps layer) for a page that hasn't reloaded since layers came in
        return sendSuccessResponse($response, ['layers' => $layers, 'layout' => $layers['temps']]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->post('/save-house-map-layout', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        if (!isset($data['layout']) || !is_array($data['layout'])) {
            throw new Exception('layout is required');
        }
        $layer = $data['layer'] ?? 'temps';
        if (!isset(HOUSE_MAP_LAYERS[$layer])) {
            throw new Exception('Invalid layer');
        }
        if (in_array("map-$layer", json_decode($request->getHeaderLine('X-HomeIO-Hidden-Pages') ?: '[]', true) ?: [], true)) {
            throw new Exception('Not available for your account');
        }
        $layout = [];
        foreach ($data['layout'] as $id => $spot) {
            if (!is_string($id) || strlen($id) > 80 || !is_array($spot)
                || !is_numeric($spot['x'] ?? null) || !is_numeric($spot['y'] ?? null)) {
                throw new Exception('Invalid layout entry');
            }
            $floor = $spot['floor'] ?? 'main';
            if (!in_array($floor, ['main', 'basement'], true)) {
                throw new Exception('Invalid floor');
            }
            $layout[$id] = [
                'x' => round(max(0, min(100, (float)$spot['x'])), 2),
                'y' => round(max(0, min(100, (float)$spot['y'])), 2),
                'floor' => $floor
            ];
        }
        $pdo = getDatabaseConnection($config);
        setSetting($pdo, HOUSE_MAP_LAYERS[$layer], json_encode((object)$layout));
        return sendSuccessResponse($response, ['layer' => $layer, 'layout' => (object)$layout]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Schedules shown in a device's or group's settings
$app->get('/device-schedules', function (Request $request, Response $response) use ($config, $log) {
    try {
        $params = $request->getQueryParams();
        validateRequiredParams($params, ['type', 'id']);

        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, [
            'schedules' => scheduleRows($pdo, $params['type'], $params['id']),
            'sun' => scheduleSunToday($config),
            'fades' => array_map('strval', array_keys(lightsThatFade($pdo))),
            'motion_sensors' => motionSensorChoices($pdo),
            'condition_sensors' => conditionSensorChoices($pdo)
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Every schedule, with what it controls, for the Schedules screen
$app->get('/all-schedules', function (Request $request, Response $response) use ($config, $log) {
    try {
        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, ['schedules' => scheduleRows($pdo), 'sun' => scheduleSunToday($config), 'scenes' => sceneChoices($pdo),
            'fades' => array_map('strval', array_keys(lightsThatFade($pdo))),  // the lights that can change slowly (shared/light_fade.php)
            'motion_sensors' => motionSensorChoices($pdo), 'condition_sensors' => conditionSensorChoices($pdo)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// The scenes an automation or a remote button can start: [{id, name, icon}]
function sceneChoices($pdo) {
    return array_map(fn($scene) => ['id' => $scene['id'], 'name' => $scene['name'], 'icon' => $scene['icon']], sceneList($pdo));
}

// Schedules as the screens show them: one device's or group's, or (without a target) all of them, each then
// with its target and the target's current name (null if the device or group is gone)
function scheduleRows($pdo, $type = null, $id = null) {
    ensureScheduleTable($pdo);
    ensureSceneTables($pdo);
    $where = $type !== null ? 'WHERE s.target_type = ? AND s.target_id = ?' : '';
    $stmt = $pdo->prepare("
        SELECT s.id, s.target_type, s.target_id, s.action, s.trigger_type AS `trigger`,
               TIME_FORMAT(s.run_time, '%H:%i') AS time, s.offset_minutes AS `offset`,
               TIME_FORMAT(s.end_time, '%H:%i') AS end_time, s.days, s.run_date, s.enabled,
               s.last_run, s.sensor, s.off_minutes, s.max_lux, s.motion_window, s.conditions, s.condition_match, s.steps,
               s.reading, s.reading_op, s.reading_value,
               COALESCE((SELECT COALESCE(NULLIF(t.display_name, ''), t.name) FROM thermometers t WHERE t.mac = s.sensor),
                        (SELECT th.name FROM sensi_thermostats th WHERE CONCAT('thermostat:', th.id) = s.sensor)) AS sensor_name,
               -- a device set to stay on (Lock on / Keep on) has its schedules held off
               (s.target_type = 'device' AND EXISTS (SELECT 1 FROM devices d WHERE d.device = s.target_id AND d.power_lock IS NOT NULL)) AS locked,
               CASE s.target_type
                   WHEN 'device' THEN (SELECT COALESCE(NULLIF(d.preferredName, ''), d.device_name) FROM devices d WHERE d.device = s.target_id)
                   WHEN 'scene' THEN (SELECT sc.name FROM scenes sc WHERE sc.id = s.target_id)
                   ELSE (SELECT g.name FROM device_groups g WHERE g.id = s.target_id)
               END AS target_name
        FROM device_schedules s $where
        ORDER BY FIELD(s.trigger_type, 'sunrise', 'time', 'sunset', 'keep', 'motion', 'reading'), s.run_time, s.offset_minutes, s.id
    ");
    $stmt->execute($type !== null ? [$type, $id] : []);
    return array_map(function ($row) {
        $row['id'] = (int)$row['id'];
        $row['offset'] = (int)$row['offset'];
        $row['enabled'] = (bool)$row['enabled'];
        $row['locked'] = (bool)$row['locked'];
        $row['days'] = $row['days'] === '' ? [] : array_map('intval', explode(',', $row['days']));
        $row['off_minutes'] = $row['off_minutes'] !== null ? (int)$row['off_minutes'] : null;
        $row['max_lux'] = $row['max_lux'] !== null ? (float)$row['max_lux'] : null;
        $row['motion_window'] = (bool)$row['motion_window'];
        $row['conditions'] = json_decode($row['conditions'] ?? '', true) ?: [];
        $row['steps'] = json_decode($row['steps'] ?? '', true) ?: [['type' => 'set', 'action' => $row['action']]];
        $row['reading_value'] = $row['reading_value'] !== null ? (float)$row['reading_value'] : null;
        return $row;
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

// One automation's history, newest first (its editor's Activity tab): the last 30 days, up to 300 lines
$app->get('/automation-activity', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        validateRequiredParams($params, ['id']);
        $pdo = getDatabaseConnection($config);
        ensureScheduleTable($pdo);
        $stmt = $pdo->prepare("SELECT at, kind, text FROM automation_log WHERE schedule_id = ? AND at > NOW() - INTERVAL 30 DAY
                               ORDER BY id DESC LIMIT 300");
        $stmt->execute([(int)$params['id']]);
        return sendSuccessResponse($response, ['entries' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Motion sensors an automation can use: [{id, name}]
function motionSensorChoices($pdo) {
    ensureHueSensorTable($pdo);
    return $pdo->query("SELECT h.mac AS id, COALESCE(NULLIF(t.display_name, ''), t.name) AS name
                        FROM hue_sensors h JOIN thermometers t USING (mac) ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
}

// Sensors a condition can read: [{id, name, humidity, light}] (thermometers, the thermostat, Hue motion sensors)
function conditionSensorChoices($pdo) {
    ensureHueSensorTable($pdo);
    $hidden = hiddenSensorMacs($pdo);
    $light = array_flip($pdo->query("SELECT mac FROM hue_sensors")->fetchAll(PDO::FETCH_COLUMN));
    $out = [];
    foreach ($pdo->query("SELECT mac, COALESCE(NULLIF(display_name, ''), name) AS name, humidity FROM thermometers ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (in_array($row['mac'], $hidden, true)) continue;
        $out[] = ['id' => $row['mac'], 'name' => $row['name'], 'humidity' => $row['humidity'] !== null, 'light' => isset($light[$row['mac']])];
    }
    try {
        foreach ($pdo->query("SELECT id, name FROM sensi_thermostats ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = ['id' => "thermostat:{$row['id']}", 'name' => $row['name'], 'humidity' => true, 'light' => false];
        }
    } catch (PDOException $e) {
        // no thermostat
    }
    return $out;
}

// Today's sun times, shown next to the Sunrise/Sunset choices
function scheduleSunToday($config) {
    $sun = scheduleSunTimes(scheduleNow()->format('Y-m-d'), $config['weather_location'] ?? null);
    return $sun ? ['sunrise' => $sun['sunrise']->format('H:i'), 'sunset' => $sun['sunset']->format('H:i')] : null;
}

// Add a schedule, or change one (with id); saving (or re-enabling) never runs a time already past today
$app->post('/save-device-schedule', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        $pdo = getDatabaseConnection($config);
        ensureScheduleTable($pdo);

        $existing = null;
        if (!empty($data['id'])) {
            $stmt = $pdo->prepare("SELECT * FROM device_schedules WHERE id = ?");
            $stmt->execute([$data['id']]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                throw new Exception('Schedule not found');
            }
        } else {
            validateRequiredParams($data, ['type', 'target']);
            if (!isset($data['action']) && !isset($data['steps'])) throw new Exception('Add something for it to do');
        }

        $type = $existing['target_type'] ?? $data['type'];
        $target = $existing['target_id'] ?? (string)$data['target'];
        $action = $data['action'] ?? $existing['action'];
        $trigger = $data['trigger'] ?? $existing['trigger_type'] ?? 'time';
        $time = $data['time'] ?? ($existing ? substr($existing['run_time'], 0, 5) : null);
        $offset = (int)($data['offset'] ?? $existing['offset_minutes'] ?? 0);
        $endTime = $data['end_time'] ?? ($existing && $existing['end_time'] ? substr($existing['end_time'], 0, 5) : null);
        $days = isset($data['days'])
            ? $data['days']
            : ($existing['days'] === '' ? [] : array_map('intval', explode(',', $existing['days'])));
        // Then: steps (actions and waits) from the editor; the first action is also kept in `action`
        $steps = $existing['steps'] ?? null;
        if (isset($data['steps'])) {
            [$steps, $action] = cleanAutomationSteps($data['steps'], $type, $target, $pdo, $trigger === 'keep');
        } elseif (isset($data['action'])) {
            $steps = null;
        }
        $enabled = isset($data['enabled']) ? (bool)$data['enabled'] : true;
        // "Only if" conditions (shared/schedules.php): kept as they are unless sent
        $conditions = array_key_exists('conditions', $data) ? cleanAutomationConditions($data['conditions']) : ($existing['conditions'] ?? null);
        $conditionMatch = ($data['condition_match'] ?? $existing['condition_match'] ?? 'all') === 'any' ? 'any' : 'all';
        if ($enabled && $type === 'device') {
            ensurePowerLock($pdo);
            $stmt = $pdo->prepare("SELECT power_lock FROM devices WHERE device = ?");
            $stmt->execute([$target]);
            if ($stmt->fetchColumn()) {
                throw new Exception('This device is locked on or off (On/off in its settings), so its schedules stay off');
            }
        }

        if (!in_array($type, ['device', 'group', 'scene'], true)) {
            throw new Exception('Invalid device type');
        }
        if ($type === 'scene') {
            sceneExists($pdo, 'scenes', $target);
            if ($trigger === 'keep') throw new Exception('Keep during holds a device or group, not a scene');
        }
        if (!in_array($action, $type === 'scene' ? SCHEDULE_SCENE_ACTIONS : SCHEDULE_ACTIONS, true)) {
            throw new Exception('Invalid action');
        }
        if ($action === 'auto' && ($type !== 'device' || !plugCanAuto($pdo, $target))) {
            throw new Exception('Set up thermostat mode in its settings (General tab) to schedule Auto');
        }
        if (!in_array($trigger, SCHEDULE_TRIGGERS, true)) {
            throw new Exception('Invalid trigger');
        }
        $validTime = fn($t) => is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
        $sensor = $data['sensor'] ?? $existing['sensor'] ?? null;
        $offMinutes = array_key_exists('off_minutes', $data) ? $data['off_minutes'] : ($existing['off_minutes'] ?? null);
        $maxLux = array_key_exists('max_lux', $data) ? $data['max_lux'] : ($existing['max_lux'] ?? null);
        $motionWindow = isset($data['motion_window']) ? (bool)$data['motion_window'] : (bool)($existing['motion_window'] ?? false);
        $reading = $data['reading'] ?? $existing['reading'] ?? null;
        $readingOp = $data['reading_op'] ?? $existing['reading_op'] ?? null;
        $readingValue = $data['reading_value'] ?? $existing['reading_value'] ?? null;
        if ($trigger === 'reading') {
            // When a sensor's reading crosses a value (shared/schedules.php runReadingAutomations)
            if (!in_array($reading, ['temp', 'humidity', 'light'], true)) throw new Exception('Pick the reading');
            if (!in_array($readingOp, ['below', 'above'], true)) throw new Exception('Pick drops below or rises above');
            if (!is_numeric($readingValue)) throw new Exception('Enter the value');
            $known = in_array((string)$sensor, array_column(conditionSensorChoices($pdo), 'id'), true);
            if (!$known) throw new Exception('Pick the sensor');
            $readingValue = (float)$readingValue;
            $time = '00:00';
            $endTime = null;
            $offset = 0;
            $offMinutes = $maxLux = null;
            $motionWindow = false;
        } else {
            $reading = $readingOp = $readingValue = null;
        }
        if ($trigger === 'reading') {
            // checked above
        } elseif ($trigger === 'motion') {
            // When a motion sensor sees motion (shared/schedules.php runMotionAutomations)
            ensureHueSensorTable($pdo);
            $stmt = $pdo->prepare("SELECT 1 FROM hue_sensors WHERE mac = ?");
            $stmt->execute([(string)$sensor]);
            if (!$stmt->fetchColumn()) throw new Exception('Pick the motion sensor');
            $offMinutes = null;  // "off after" is a wait and an Off in its steps now
            // Light, times and the like are "only if" conditions now, not options of their own
            $maxLux = null;
            $motionWindow = false;
            $time = '00:00';
            $endTime = null;
            $offset = 0;
        } elseif ($trigger !== 'reading') {
            $sensor = $offMinutes = $maxLux = null;
            $motionWindow = false;
        }
        if ($trigger === 'motion' || $trigger === 'reading') {
            // checked above
        } elseif ($trigger === 'keep') {
            // Hold the state from time to end_time
            if (!$validTime($time) || !$validTime($endTime)) {
                throw new Exception('Pick a start and end time');
            }
            if ($time === $endTime) {
                throw new Exception('The start and end times must differ');
            }
            $offset = 0;
        } elseif ($trigger === 'time') {
            if (!$validTime($time)) {
                throw new Exception('Invalid time');
            }
            $offset = 0;
        } else {
            if (!scheduleSunTimes(scheduleNow()->format('Y-m-d'), $config['weather_location'] ?? null)) {
                throw new Exception('Sunrise and sunset need the location (weather_location) set in config.php');
            }
            if (abs($offset) > SCHEDULE_MAX_OFFSET) {
                throw new Exception('Offset must be within ' . SCHEDULE_MAX_OFFSET . ' minutes');
            }
            $time = '00:00';  // not used for sun times
        }
        if (!is_array($days)) {
            throw new Exception('Invalid days');
        }
        $days = array_values(array_unique(array_map('intval', $days)));
        foreach ($days as $day) {
            if ($day < 0 || $day > 6) {
                throw new Exception('Invalid day');
            }
        }
        sort($days);
        $daysStr = implode(',', $days);
        if (in_array($trigger, ['keep', 'motion', 'reading'], true) && $daysStr === '') {
            throw new Exception($trigger === 'keep' ? 'Pick the days to keep it' : 'Pick the days it works on');
        }
        if ($trigger !== 'keep' && !($trigger === 'motion' && $motionWindow)) {
            $endTime = null;
        }
        $runDate = $daysStr === '' && !in_array($trigger, ['keep', 'motion', 'reading'], true)
            ? scheduleOnceDate($trigger, $time, $offset, $config['weather_location'] ?? null) : null;
        // A keep schedule acts straight away if its window is on; the others never run a time already past
        $lastRun = in_array($trigger, ['keep', 'motion', 'reading'], true) ? null : scheduleNow()->format('Y-m-d H:i:s');

        if ($existing) {
            $pdo->prepare("
                UPDATE device_schedules SET action = ?, trigger_type = ?, run_time = ?, offset_minutes = ?, end_time = ?,
                    days = ?, run_date = ?, enabled = ?, last_run = ?, sensor = ?, off_minutes = ?, max_lux = ?, motion_window = ?,
                    conditions = ?, condition_match = ?, steps = ?, reading = ?, reading_op = ?, reading_value = ?, reading_past = NULL
                WHERE id = ?
            ")->execute([$action, $trigger, $time, $offset, $endTime, $daysStr, $runDate, $enabled ? 1 : 0, $lastRun,
                $sensor, $offMinutes, $maxLux, $motionWindow ? 1 : 0, $conditions, $conditionMatch, $steps,
                $reading, $readingOp, $readingValue, $existing['id']]);
            $id = (int)$existing['id'];
        } else {
            $pdo->prepare("
                INSERT INTO device_schedules (target_type, target_id, action, trigger_type, run_time, offset_minutes,
                    end_time, days, run_date, enabled, last_run, created_by, sensor, off_minutes, max_lux, motion_window,
                    conditions, condition_match, steps, reading, reading_op, reading_value)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([$type, $target, $action, $trigger, $time, $offset, $endTime, $daysStr, $runDate, $enabled ? 1 : 0,
                $lastRun, requestUser($request), $sensor, $offMinutes, $maxLux, $motionWindow ? 1 : 0, $conditions, $conditionMatch, $steps,
                $reading, $readingOp, $readingValue]);
            $id = (int)$pdo->lastInsertId();
        }

        return sendSuccessResponse($response, ['id' => $id]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->post('/delete-device-schedule', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['id']);
        $pdo = getDatabaseConnection($config);
        ensureScheduleTable($pdo);
        $pdo->prepare("DELETE FROM device_schedules WHERE id = ?")->execute([$data['id']]);
        return sendSuccessResponse($response, ['id' => (int)$data['id']]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Refresh button in the device settings: re-read one device's state from its brand now instead of
// waiting for the next background update
$app->post('/refresh-device', function (Request $request, Response $response) use ($config, $log, $goveeRoutes, $hueRoutes, $vesyncRoutes, $kasaRoutes, $zigbeeRoutes) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['device']);

        $pdo = getDatabaseConnection($config);
        $stmt = $pdo->prepare("SELECT brand FROM devices WHERE device = ?");
        $stmt->execute([$data['device']]);
        $brand = $stmt->fetchColumn();

        $handlers = ['govee' => $goveeRoutes, 'hue' => $hueRoutes, 'vesync' => $vesyncRoutes, 'kasa' => $kasaRoutes, 'zigbee' => $zigbeeRoutes];
        if (!isset($handlers[$brand])) {
            throw new Exception($brand ? "Refreshing $brand devices is not supported" : 'Unknown device');
        }
        $refreshed = $handlers[$brand]->refreshDevice($data['device']);

        // Plugs that measure power also report what they're drawing now
        return sendSuccessResponse($response, [
            'device' => $data['device'],
            'power' => is_array($refreshed) && array_key_exists('power', $refreshed) ? $refreshed['power'] : null
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->post('/update-device-config', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['device']);
        
        $pdo = getDatabaseConnection($config);

        if (!empty($data['isGroup'])) {
            return updateGroupConfig($pdo, $data, $response);
        }

        // Build update query dynamically based on provided fields
        $updates = [];
        $params = [];

        // Map fields to database columns (removed 'room' from the mappings)
        $fieldMappings = [
            'preferredName' => 'preferredName',
            'low' => 'low',
            'medium' => 'medium', 
            'high' => 'high',
            'preferredPowerState' => 'preferredPowerState',
            'preferredBrightness' => 'preferredBrightness',
            'preferredColorTem' => 'preferredColorTem',
            'deviceGroup' => 'deviceGroup',
            'icon' => 'icon',
            'spin_when_on' => 'spin_when_on',
            'show_power' => 'show_power',
            'appliance_type' => 'appliance_type',
            'appliance_watts' => 'appliance_watts',
            'appliance_idle_minutes' => 'appliance_idle_minutes',
            'appliance_door_watts' => 'appliance_door_watts',
            'appliance_off_watts' => 'appliance_off_watts',
            'appliance_drying_watts' => 'appliance_drying_watts',
            'in_use_watts' => 'in_use_watts',
            'card_sensor' => 'card_sensor',
            'power_lock' => 'power_lock'
        ];

        // Lock on / Keep on (shared/device_commands.php). A device set to stay on has no schedules running:
        // setting it switches its schedules off (they stay listed, and can be switched on again once it's Normal)
        if (isset($data['power_lock'])) {
            if ($data['power_lock'] !== '' && !in_array($data['power_lock'], POWER_LOCKS, true)) {
                throw new Exception('Invalid on/off setting');
            }
            ensurePowerLock($pdo);
            if ($data['power_lock'] !== '') {
                ensureScheduleTable($pdo);
                $pdo->prepare("UPDATE device_schedules SET enabled = 0 WHERE target_type = 'device' AND target_id = ?")
                    ->execute([$data['device']]);
            }
            // Lock off: off now, out of Auto, no timer (unlocking is checked by api-proxy.php: a fresh second factor)
            if ($data['power_lock'] === 'lock_off') {
                ensureClimateTable($pdo);
                $pdo->prepare("UPDATE plug_climate SET auto = 0 WHERE device = ?")->execute([$data['device']]);
                cancelTimer($pdo, 'device', $data['device']);
                $name = queueDeviceCommand($pdo, 'device', $data['device'], 'turn', 'off');
                logActivity($pdo, 'user', requestUser($request), 'device', $data['device'], $name, ['name' => 'turn', 'value' => 'off']);
            }
        }

        // Watching a plug as an appliance (shared/power.php): a kind, and optional own watts / idle minutes
        $applianceChanged = false;
        if (isset($data['appliance_type']) || isset($data['appliance_watts']) || isset($data['appliance_idle_minutes'])) {
            ensurePowerTables($pdo);
        }
        if (isset($data['appliance_type'])) {
            if ($data['appliance_type'] !== '' && !isset(APPLIANCE_TYPES[$data['appliance_type']])) {
                throw new Exception('Invalid appliance type');
            }
            $stmt = $pdo->prepare("SELECT appliance_type FROM devices WHERE device = ?");
            $stmt->execute([$data['device']]);
            $applianceChanged = (string)$stmt->fetchColumn() !== (string)$data['appliance_type'];
        }
        if (isset($data['appliance_watts']) && $data['appliance_watts'] !== '') {
            $data['appliance_watts'] = (float)$data['appliance_watts'];
            if ($data['appliance_watts'] < 1 || $data['appliance_watts'] > 3000) {
                throw new Exception('Running watts must be 1 to 3000');
            }
        }
        if (isset($data['appliance_off_watts']) && $data['appliance_off_watts'] !== '') {
            $data['appliance_off_watts'] = round((float)$data['appliance_off_watts'], 1);
            if ($data['appliance_off_watts'] < 0.1 || $data['appliance_off_watts'] > 100) {
                throw new Exception('Done right away below must be 0.1 to 100 W');
            }
            ensurePowerTables($pdo);
        }
        if (isset($data['appliance_door_watts']) && $data['appliance_door_watts'] !== '') {
            $data['appliance_door_watts'] = round((float)$data['appliance_door_watts'], 1);
            if ($data['appliance_door_watts'] < 0.5 || $data['appliance_door_watts'] > 200) {
                throw new Exception('Door light must be 0.5 to 200 W');
            }
            ensurePowerTables($pdo);
        }
        if (isset($data['card_sensor'])) {  // a sensor whose humidity the card shows: one HomeIO knows, or none
            ensureCardSensorColumn($pdo);
            if ($data['card_sensor'] !== '' && !climateSensor($pdo, (string)$data['card_sensor'])) throw new Exception('Unknown sensor');
        }
        if (isset($data['appliance_drying_watts']) && $data['appliance_drying_watts'] !== '') {
            $data['appliance_drying_watts'] = (float)$data['appliance_drying_watts'];  // a dehumidifier's compressor
            if ($data['appliance_drying_watts'] < 1 || $data['appliance_drying_watts'] > 3000) {
                throw new Exception('The watts must be 1 to 3000');
            }
            ensurePowerTables($pdo);
        }
        if (isset($data['in_use_watts'])) {  // when what's on a plug counts as in use, on its Activity
            ensurePowerTables($pdo);
            if ($data['in_use_watts'] !== '') {
                $data['in_use_watts'] = round((float)$data['in_use_watts'], 1);
                if ($data['in_use_watts'] < 0.5 || $data['in_use_watts'] > 3000) throw new Exception('In use from must be 0.5 to 3000 W');
            }
        }
        if (isset($data['appliance_idle_minutes']) && $data['appliance_idle_minutes'] !== '') {
            $data['appliance_idle_minutes'] = (int)$data['appliance_idle_minutes'];
            if ($data['appliance_idle_minutes'] < 1 || $data['appliance_idle_minutes'] > 60) {
                throw new Exception('Done after must be 1 to 60 minutes');
            }
        }

        // The icon ends up in a class attribute, so only accept a Font Awesome icon name (empty = default icon)
        if (isset($data['icon']) && $data['icon'] !== '' && !preg_match('/^fa-[a-z0-9-]{1,60}$/', $data['icon'])) {
            throw new Exception('Invalid icon name');
        }
        if (isset($data['spin_when_on']) && $data['spin_when_on'] !== '') {
            $data['spin_when_on'] = $data['spin_when_on'] ? 1 : 0;
        }
        if (isset($data['show_power']) && $data['show_power'] !== '') {
            $data['show_power'] = $data['show_power'] ? 1 : 0;  // the power draw badge on its card
        }
        $colorTempChanged = false;
        if (array_key_exists('preferredColorTem', $data)) {
            $data['preferredColorTem'] = parseColorTempSetting($data['preferredColorTem']) ?? '';
            $stmt = $pdo->prepare("SELECT preferredColorTem FROM devices WHERE device = ?");
            $stmt->execute([$data['device']]);
            $colorTempChanged = (string)$stmt->fetchColumn() !== (string)$data['preferredColorTem'];
        }

        foreach ($fieldMappings as $requestField => $dbField) {
            if (isset($data[$requestField])) {
                // Handle empty string values
                if ($data[$requestField] === '') {
                    $updates[] = "$dbField = NULL";
                } else {
                    $updates[] = "$dbField = :$dbField";
                    $params[":$dbField"] = $data[$requestField];
                }
            }
        }

        // Add device parameter
        $params[':device'] = $data['device'];
        
        if (!empty($updates)) {
            $sql = "UPDATE devices SET " . implode(', ', $updates) . " WHERE device = :device";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        }
        if ($colorTempChanged && $data['preferredColorTem'] !== '') {
            applyColorTempNow($pdo, [$data['device']], $data['preferredColorTem']);
        }
        if ($applianceChanged) {
            // A new kind (or none) starts fresh: the next reading decides running or idle
            $pdo->prepare("UPDATE devices SET appliance_state = NULL, appliance_since = NULL, appliance_last_active = NULL WHERE device = ?")
                ->execute([$data['device']]);
            $pdo->prepare("UPDATE appliance_cycles SET ended_at = NOW() WHERE device = ? AND ended_at IS NULL")->execute([$data['device']]);
            // The Washer & Dryer card follows: a plug no longer a washer (or dryer) leaves that spot
            $card = laundryCard($pdo);
            foreach (['washer', 'dryer'] as $role) {
                if ($card[$role] === $data['device'] && $data['appliance_type'] !== $role) $card[$role] = null;
            }
            setSetting($pdo, 'laundry_card', json_encode($card));
        }

        // Handle room assignments if provided: only touch rooms whose membership changes,
        // so the device keeps its position in rooms it stays in
        if (isset($data['rooms']) && is_array($data['rooms'])) {
            $roomIds = array_values(array_unique(array_map('intval', $data['rooms'])));
            $deviceJson = json_encode($data['device']);

            // Remove from rooms that are no longer selected
            $sql = "
                UPDATE rooms
                SET devices = JSON_REMOVE(
                    devices,
                    JSON_UNQUOTE(JSON_SEARCH(devices, 'one', ?))
                )
                WHERE JSON_CONTAINS(devices, ?)";
            $params = [$data['device'], $deviceJson];
            if ($roomIds) {
                $sql .= " AND id NOT IN (" . implode(',', array_fill(0, count($roomIds), '?')) . ")";
                $params = array_merge($params, $roomIds);
            }
            $pdo->prepare($sql)->execute($params);

            // Add to selected rooms that don't already contain it
            if ($roomIds) {
                $placeholders = implode(',', array_fill(0, count($roomIds), '?'));
                $stmt = $pdo->prepare("
                    UPDATE rooms
                    SET devices = JSON_ARRAY_APPEND(COALESCE(devices, JSON_ARRAY()), '$', ?)
                    WHERE id IN ($placeholders)
                      AND NOT JSON_CONTAINS(COALESCE(devices, JSON_ARRAY()), ?)
                ");
                $stmt->execute(array_merge([$data['device']], $roomIds, [$deviceJson]));
            }
        }
        
        return sendSuccessResponse($response, ['message' => 'Device updated successfully']);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/update-device-state', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['device', 'command', 'value']);
        
        $pdo = getDatabaseConnection($config);
        
        // Check if device is part of a group
        $stmt = $pdo->prepare("SELECT deviceGroup FROM devices WHERE device = ?");
        $stmt->execute([$data['device']]);
        $deviceGroup = $stmt->fetchColumn();
        
        $devicesToUpdate = [];
        if ($deviceGroup) {
            // If device is part of a group, get all devices in the group
            $devicesToUpdate = getGroupDevices($pdo, $deviceGroup);
        } else {
            // Otherwise just update the single device
            $devicesToUpdate = [$data['device']];
        }
        
        foreach ($devicesToUpdate as $deviceId) {
            // Get current device state
            $stmt = $pdo->prepare("SELECT preferredPowerState, preferredBrightness FROM devices WHERE device = ?");
            $stmt->execute([$deviceId]);
            $currentState = $stmt->fetch(PDO::FETCH_ASSOC);
            
            switch($data['command']) {
                case 'brightness':
                    $brightness = (int)$data['value'];
                    $stmt = $pdo->prepare("UPDATE devices SET preferredBrightness = ?, preferredPowerState = 'on' WHERE device = ?");
                    $stmt->execute([$brightness, $deviceId]);
                    
                    // Always queue the command - remove state checking
                    $shouldQueueCommand = true;
                    break;
                
                case 'turn':
                    $stmt = $pdo->prepare("UPDATE devices SET preferredPowerState = ? WHERE device = ?");
                    $stmt->execute([$data['value'], $deviceId]);
                    
                    // Always queue the command - remove state checking
                    $shouldQueueCommand = true;
                    break;
                
                default:
                    throw new Exception('Invalid command type');
            }
            
            if ($shouldQueueCommand) {
                $stmt = $pdo->prepare("
                    INSERT INTO command_queue 
                    (device, model, command, brand) 
                    SELECT device, model, :command, brand
                    FROM devices
                    WHERE device = :device
                ");
                
                $stmt->execute([
                    'command' => json_encode([
                        'name' => $data['command'],
                        'value' => $data['value']
                    ]),
                    'device' => $deviceId
                ]);
            }
        }
        
        wakeCommandProcessor();  // brand comes from the devices table, so wake every processor
        return sendSuccessResponse($response, ['message' => 'Device state preferences updated successfully']);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->post('/queue-command', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['type', 'id', 'command', 'value']);
        
        $pdo = getDatabaseConnection($config);
        if ($data['command'] === 'auto') {
            // The card's Auto button: thermostat mode takes over (shared/climate.php)
            if ($data['type'] !== 'device') throw new Exception('Auto is for a plug with thermostat mode');
            enterPlugAuto($pdo, $data['id'], 'user', requestUser($request), $log);
            return sendSuccessResponse($response, ['message' => 'Set to Auto']);
        }
        leavePlugAuto($pdo, $data['type'], $data['id']);  // On, Off or a brightness leaves Auto
        $targetName = queueDeviceCommand($pdo, $data['type'], $data['id'], $data['command'], $data['value'], true);
        demoApplyCommands($pdo);  // the demo's fake devices do it at once (shared/demo.php); nothing elsewhere
        logActivity($pdo, 'user', requestUser($request), $data['type'], (string)$data['id'], $targetName,
            ['name' => $data['command'], 'value' => $data['value']]);
        if ($data['command'] === 'turn' && $data['value'] === 'off') {
            cancelTimer($pdo, $data['type'], $data['id']);  // switched off by hand: its timer is done
        }

        return sendSuccessResponse($response, ['message' => 'Device command queued successfully']);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Command handling
$app->post('/send-command', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['device', 'model', 'cmd', 'brand']);
        
        $pdo = getDatabaseConnection($config);
        $stmt = $pdo->prepare("
            INSERT INTO command_queue 
            (device, model, command, brand) 
            VALUES 
            (:device, :model, :command, :brand)
        ");

        $stmt->execute([
            'device' => $data['device'],
            'model' => $data['model'],
            'command' => json_encode($data['cmd']),
            'brand' => $data['brand']
        ]);
        wakeCommandProcessor($data['brand']);

        return sendSuccessResponse($response, [
            'message' => 'Command queued successfully',
            'command_id' => $pdo->lastInsertId()
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Thermometer routes
// Everything the open page refreshes, in one request: devices, rooms and room temperatures
function dashboardData($pdo) {
    return [
        'comfort_zones' => comfortZones($pdo),
        'cameras' => cameraList($pdo),
        'laundry' => laundryCard($pdo),
        'fridge' => fridgeCard($pdo),
        'scene_cards' => sceneCards($pdo),
        'devices' => queryAllDevices($pdo),
        'rooms' => $pdo->query("SELECT id, room_name, tab_order, icon, card_order FROM rooms ORDER BY tab_order")->fetchAll(PDO::FETCH_ASSOC),
        'room_temperatures' => (object)queryRoomTemperatures($pdo),
        'thermostats' => queryThermostats($pdo),
        'timers' => (object)activeTimers($pdo),
        'climates' => (object)activePlugClimates($pdo),
        'card_sensors' => (object)cardSensorReadings($pdo)
    ];
}

// Thermostat mode for a plug (shared/climate.php). GET ?device= -> {climate, sensors, modes}; POST {device, enabled,
// sensor, mode, low, high} saves it.
// A sump pump plug's alerts (shared/notify.php): GET ?device= -> {alerts, configured}; POST {device, offline,
// idle_hours, long_seconds}
$app->get('/pump-alerts', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        validateRequiredParams($params, ['device']);
        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, ['alerts' => pumpAlertSettings($pdo, $params['device']), 'configured' => notifyConfigured()]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/pump-alerts', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['device']);
        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, ['alerts' => savePumpAlertSettings($pdo, $data['device'], $data)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// A sensor's alerts (shared/sensor_alerts.php, js/sensor-alerts.js): GET ?sensor= -> {readings, stale, configured}; POST
// {sensor, reading, low, high, minutes, repeat} saves one reading's limits
$app->get('/sensor-alerts', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        validateRequiredParams($params, ['sensor']);
        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, sensorAlerts($pdo, $params['sensor']) + ['configured' => notifyConfigured('sensors')]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/sensor-alerts', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        validateRequiredParams($data, ['sensor', 'reading']);
        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, saveSensorAlert($pdo, $data) + ['configured' => notifyConfigured('sensors')]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->get('/plug-climate', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        validateRequiredParams($params, ['device']);
        $pdo = getDatabaseConnection($config);
        $hidden = hiddenSensorMacs($pdo);
        $sensors = array_values(array_filter(climateSensors($pdo), fn($sensor) => !in_array($sensor['id'], $hidden, true)));
        return sendSuccessResponse($response, ['climate' => getPlugClimate($pdo, $params['device']), 'sensors' => $sensors]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/plug-climate', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['device']);
        $pdo = getDatabaseConnection($config);
        $climate = isset($data['setpoint'])  // just the temperature, from its card
            ? setPlugSetpoint($pdo, $data['device'], $data['setpoint'], requestUser($request))
            : savePlugClimate($pdo, $data['device'], $data, requestUser($request));
        return sendSuccessResponse($response, ['climate' => $climate]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// A device's or group's timer: GET ?type=&id= -> {timer: {off_at, minutes} or null}. POST {type, id, minutes}:
// turn it on and off again after that many minutes; minutes 0 cancels the timer (shared/timers.php).
$app->get('/timer', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        validateRequiredParams($params, ['type', 'id']);
        return sendSuccessResponse($response, ['timer' => getTimer(getDatabaseConnection($config), $params['type'], $params['id'])]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/timer', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['type', 'id']);
        $pdo = getDatabaseConnection($config);
        if ((int)($data['minutes'] ?? 0) === 0) {
            cancelTimer($pdo, $data['type'], $data['id'], requestUser($request));
        } else {
            startTimer($pdo, $data['type'], $data['id'], $data['minutes'], requestUser($request), $data['run_as'] ?? 'on');
        }
        return sendSuccessResponse($response, ['timer' => getTimer($pdo, $data['type'], $data['id'])]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->get('/dashboard-update', function (Request $request, Response $response) use ($config) {
    try {
        return sendSuccessResponse($response, dashboardData(getDatabaseConnection($config)));
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Fingerprint of dashboard-update, so the page can check every second and fetch the full data only when it changed
$app->get('/dashboard-version', function (Request $request, Response $response) use ($config) {
    try {
        return sendSuccessResponse($response, ['version' => md5(json_encode(dashboardData(getDatabaseConnection($config))))]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->get('/room-temperature', function (Request $request, Response $response) use ($config) {
    try {
        validateRequiredParams($request->getQueryParams(), ['room']);
        
        $pdo = getDatabaseConnection($config);
        $room = $request->getQueryParams()['room'];
        
        return sendSuccessResponse($response, [
            'thermometers' => queryRoomTemperatures($pdo, $room)[$room] ?? []
        ]);
        
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->get('/thermometer-list', function (Request $request, Response $response) use ($config) {
    try {
        $pdo = getDatabaseConnection($config);
        ensureSensorRooms($pdo);
        
        $stmt = $pdo->prepare("
            SELECT 
                t.mac,
                t.name,
                t.display_name,
                t.model,
                t.room as room_id,
                t.rooms,
                r.room_name,
                t.temp,
                t.humidity,
                t.rssi,
                t.lqi,
                t.lqi_via,
                t.battery,
                t.updated
            FROM thermometers t
            LEFT JOIN rooms r ON t.room = r.id
            ORDER BY t.name
        ");
        $stmt->execute();
        $thermometers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Sensors whose "not updating" warning is muted on the Sensors menu (kept in settings, since the
        // Bluetooth receivers write the thermometers table)
        $muted = json_decode(getSetting($pdo, 'sensor_alert_muted') ?? '[]', true) ?: [];
        $hidden = hiddenSensorMacs($pdo);
        $humidityHidden = hiddenHumidityMacs($pdo);
        $hueExtras = hueSensorExtras($pdo);  // Hue motion sensors: motion and light level too
        // Air conditioners' sensors (shared/lg.php): the unit's Wi-Fi MAC as their address
        $acAddresses = [];
        foreach ($pdo->query("SELECT d.device, n.mac FROM devices d JOIN device_network n ON n.device = d.device
                              WHERE d.brand IN ('lg', 'midea')") as $row) $acAddresses[acSensorKey($row['device'])] = $row['mac'];
        $outside = json_decode(getSetting($pdo, 'sensor_outside') ?? '{}', true) ?: [];
        $zigbeeNames = zigbeeHomeioNames($pdo);  // the device a Zigbee sensor is connected through
        foreach ($thermometers as &$thermometer) {
            if (isset($acAddresses[$thermometer['mac']])) $thermometer['address'] = $acAddresses[$thermometer['mac']];
            if (isset($hueExtras[$thermometer['mac']])) $thermometer['hue'] = $hueExtras[$thermometer['mac']];
            if ($thermometer['lqi_via']) $thermometer['lqi_via'] = $zigbeeNames[$thermometer['lqi_via']] ?? 'the dongle';
            $thermometer['alert_muted'] = in_array($thermometer['mac'], $muted, true);
            $thermometer['hidden'] = in_array($thermometer['mac'], $hidden, true);
            $thermometer['has_humidity'] = $thermometer['humidity'] !== null;
            $thermometer['humidity_hidden'] = in_array($thermometer['mac'], $humidityHidden, true);
            if ($thermometer['humidity_hidden']) $thermometer['humidity'] = null;
            $thermometer['outside'] = $outside[$thermometer['mac']] ?? null;  // null: not said (the page goes by its name)
            $thermometer['rooms'] = sensorRoomList($thermometer['rooms']);  // every room showing its reading
        }
        unset($thermometer);
        
        $roomStmt = $pdo->query("SELECT id, room_name FROM rooms WHERE id != 1 ORDER BY room_name");
        $rooms = $roomStmt->fetchAll(PDO::FETCH_ASSOC);

        return sendSuccessResponse($response, [
            'thermometers' => $thermometers,
            'rooms' => $rooms
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/update-thermometer', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['mac']);
        
        $pdo = getDatabaseConnection($config);

        // alert_muted alone just mutes or unmutes the sensor's warning on the Sensors menu
        if (array_key_exists('alert_muted', $data)) {
            $muted = json_decode(getSetting($pdo, 'sensor_alert_muted') ?? '[]', true) ?: [];
            $muted = array_values(array_diff($muted, [$data['mac']]));
            if ($data['alert_muted']) {
                $muted[] = $data['mac'];
            }
            setSetting($pdo, 'sensor_alert_muted', json_encode($muted));
        }

        // hidden alone hides or shows the sensor; hidden sensors drop out of the rest of the site
        if (array_key_exists('hidden', $data)) {
            $hidden = array_values(array_diff(hiddenSensorMacs($pdo), [$data['mac']]));
            if ($data['hidden']) {
                $hidden[] = $data['mac'];
            }
            setSetting($pdo, 'sensor_hidden', json_encode($hidden));
        }

        // humidity_hidden alone leaves its humidity out of what the site shows (hiddenHumidityMacs), or shows it again
        if (array_key_exists('humidity_hidden', $data)) {
            $hidden = array_values(array_diff(hiddenHumidityMacs($pdo), [$data['mac']]));
            if ($data['humidity_hidden']) $hidden[] = $data['mac'];
            setSetting($pdo, 'sensor_humidity_hidden', json_encode($hidden));
        }

        // Inside the house or outside it (Sensors, in two sections): settings sensor_outside, mac => true / false
        if (array_key_exists('outside', $data)) {
            $outside = json_decode(getSetting($pdo, 'sensor_outside') ?? '{}', true) ?: [];
            $outside[$data['mac']] = (bool)$data['outside'];
            setSetting($pdo, 'sensor_outside', json_encode($outside));
        }

        // The rooms showing its reading: a list ('rooms'), or one room ('room', '' for none) from an older page
        if (array_key_exists('rooms', $data) && is_array($data['rooms'])) {
            saveSensorRooms($pdo, 'sensor', $data['mac'], $data['rooms']);
        } elseif (array_key_exists('room', $data)) {
            saveSensorRooms($pdo, 'sensor', $data['mac'], $data['room'] ? [$data['room']] : []);
        }

        if (array_key_exists('display_name', $data)) {
            $pdo->prepare("UPDATE thermometers SET display_name = ? WHERE mac = ?")
                ->execute([$data['display_name'] ?: null, $data['mac']]);
        }
        
        return sendSuccessResponse($response, ['message' => 'Thermometer updated successfully']);
        
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Users > Demo visitors (admin; js/demo-visitors.js): who visited the public demo, from its own database
// (shared/demo_visits.php; this account may only read that one table). Newest first, the last 500 visits.
$app->get('/demo-visitors', function (Request $request, Response $response) use ($config) {
    try {
        require_once __DIR__ . '/../shared/sessions.php';
        require_once __DIR__ . '/../shared/ip_intel.php';
        $pdo = getDatabaseConnection($config);
        $db = preg_replace('/[^A-Za-z0-9_]/', '', $config['demo_database'] ?? 'homeio_demo');
        $rows = $pdo->query("SELECT *, UNIX_TIMESTAMP(COALESCE(landed_at, started_at)) AS started, UNIX_TIMESTAMP(last_seen_at) AS last_seen,
                                    UNIX_TIMESTAMP(signed_in_at) AS signed_in
                             FROM `$db`.demo_visits ORDER BY COALESCE(landed_at, started_at) DESC, id DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
        $own = ['127.0.0.1', '::1', (string)gethostbyname('rotorcoder.com')];
        // Where each address is and what kind of network (shared/ip_intel.php; cached 30 days)
        $intel = ipIntelMany($pdo, array_column($rows, 'ip_address'));
        foreach ($rows as &$row) {
            $row['intel'] = $intel[$row['ip_address']] ?? null;
            $row['device'] = sessionsDeviceName($row['user_agent']);
            $row['where'] = in_array($row['ip_address'], $own, true) ? 'this server (HomeIO\'s own tests)'
                : (filter_var($row['ip_address'], FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ? null : 'home network');
        }
        return sendSuccessResponse($response, ['visits' => $rows]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// The time slot a reading falls in for a sensor's longer ranges (js/temperature.js calculateHourlyAverages has the same): an hour
// for 7 days, 4 hours for 30, 12 for 90, a day for a year, by the clock
function sensorHistoryBucket($hours, $column) {
    if ($hours < 720) return "DATE_FORMAT($column, '%Y-%m-%d %H:00')";
    if ($hours >= 8760) return "DATE_FORMAT($column, '%Y-%m-%d 00:00')";
    $size = $hours >= 2160 ? 12 : 4;
    return "CONCAT(DATE($column), ' ', LPAD(FLOOR(HOUR($column) / $size) * $size, 2, '0'), ':00')";
}

$app->get('/thermometer-history', function (Request $request, Response $response) use ($config) {
    try {
        validateRequiredParams($request->getQueryParams(), ['mac']);
        $mac = $request->getQueryParams()['mac'];
        $hours = isset($request->getQueryParams()['hours']) ? (int)$request->getQueryParams()['hours'] : 24;
        $period = historyPeriod($request->getQueryParams(), max(1, $hours) * 3600);

        $pdo = getDatabaseConnection($config);

        // The thermostat ("thermostat:<id>", a room header reading) has its temperature and humidity in
        // sensi_history, in the same shape, so the same history popup shows it
        if (strpos($mac, 'thermostat:') === 0) {
            ensureSensiTable($pdo);
            $id = substr($mac, strlen('thermostat:'));
            $stmt = $pdo->prepare("SELECT name FROM sensi_thermostats WHERE id = ?");
            $stmt->execute([$id]);
            $name = $stmt->fetchColumn();
            if ($hours >= 168) {  // averaged, with the exact highs and lows, as a sensor's (below)
                $stmt = $pdo->prepare("SELECT " . sensorHistoryBucket($hours, 'recorded_at') . " AS timestamp, ROUND(AVG(temp), 2) AS temperature,
                                              ROUND(AVG(humidity), 2) AS humidity, NULL AS battery, NULL AS rssi
                                       FROM sensi_history WHERE thermostat_id = ? AND recorded_at >= ? AND recorded_at < ? AND temp IS NOT NULL
                                       GROUP BY 1 ORDER BY 1 DESC");
                $stmt->execute([$id, $period['from'], $period['to']]);
                $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $stats = [];
                foreach (['temperature' => 'temp', 'humidity' => 'humidity'] as $field => $column) {
                    foreach (['high' => 'DESC', 'low' => 'ASC'] as $which => $order) {
                        $find = $pdo->prepare("SELECT $column AS value, DATE_FORMAT(recorded_at, '%Y-%m-%d %H:%i') AS timestamp FROM sensi_history
                                               WHERE thermostat_id = ? AND recorded_at >= ? AND recorded_at < ? AND $column IS NOT NULL ORDER BY $column $order, recorded_at LIMIT 1");
                        $find->execute([$id, $period['from'], $period['to']]);
                        if ($row = $find->fetch(PDO::FETCH_ASSOC)) $stats[$field][$which] = ['value' => (float)$row['value'], 'timestamp' => $row['timestamp']];
                    }
                }
                return sendSuccessResponse($response, ['history' => $history, 'stats' => (object)$stats, 'device_name' => $name ?: 'Thermostat']);
            }
            $format = $hours == 1 ? '%Y-%m-%d %H:%i:%s' : '%Y-%m-%d %H:%i';
            $stmt = $pdo->prepare("
                SELECT temp AS temperature, humidity, NULL AS battery, NULL AS rssi,
                       DATE_FORMAT(recorded_at, '$format') AS timestamp
                FROM sensi_history
                WHERE thermostat_id = ? AND recorded_at >= ? AND recorded_at < ? AND temp IS NOT NULL
                ORDER BY recorded_at DESC
            ");
            $stmt->execute([$id, $period['from'], $period['to']]);
            return sendSuccessResponse($response, [
                'history' => $stmt->fetchAll(PDO::FETCH_ASSOC),
                'device_name' => $name ?: 'Thermostat'
            ]);
        }
        
        // Get device name and room info
        $stmt = $pdo->prepare("
            SELECT name, display_name, room
            FROM thermometers 
            WHERE mac = ?
        ");
        $stmt->execute([$mac]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $name = $device ? ($device['display_name'] ?: $device['name']) : 'Unknown Device';
        $noHumidity = in_array($mac, hiddenHumidityMacs($pdo), true);

        // 7, 30 and 90 days: averaged here from the 15-minute summary (shared/sensor_history.php), in the buckets the chart
        // draws (sensorHistoryBucket), instead of sending every reading (30 days was 40,000 of them, 3.8 MB).
        // The highs and lows are still the exact readings and times: the summary finds the 15 minutes they're in,
        // then the raw readings there give them.
        if ($hours >= 168) {
            freshSensorSummary($pdo, $mac);
            $bucket = sensorHistoryBucket($hours, 'timestamp');
            $since = date('Y-m-d H:i:s', intdiv($period['start'], 900) * 900);
            $stmt = $pdo->prepare("
                SELECT $bucket AS bucket,
                       ROUND(SUM(temp_sum) / NULLIF(SUM(temp_n), 0), 2) AS temperature,
                       ROUND(SUM(humidity_sum) / NULLIF(SUM(humidity_n), 0), 2) AS humidity,
                       ROUND(SUM(rssi_sum) / NULLIF(SUM(rssi_n), 0), 1) AS rssi,
                       ROUND(SUM(battery_sum) / NULLIF(SUM(battery_n), 0), 1) AS battery,
                       ROUND(SUM(lqi_sum) / NULLIF(SUM(lqi_n), 0)) AS lqi
                FROM thermometer_history_15min
                WHERE mac = ? AND timestamp >= ? AND timestamp < ?
                GROUP BY 1
                ORDER BY 1 DESC
            ");
            $stmt->execute([$mac, $since, $period['to']]);
            $history = array_map(fn($row) => ['temperature' => $row['temperature'], 'humidity' => $row['humidity'],
                'battery' => $row['battery'], 'rssi' => $row['rssi'], 'lqi' => $row['lqi'], 'timestamp' => $row['bucket']], $stmt->fetchAll(PDO::FETCH_ASSOC));

            $stats = [];
            foreach (['temperature' => ['temp_max', 'temp_min'], 'humidity' => ['humidity_max', 'humidity_min']] as $field => [$maxCol, $minCol]) {
                foreach (['high' => [$maxCol, 'DESC'], 'low' => [$minCol, 'ASC']] as $which => [$col, $order]) {
                    $find = $pdo->prepare("SELECT timestamp FROM thermometer_history_15min
                                           WHERE mac = ? AND timestamp >= ? AND timestamp < ? AND $col IS NOT NULL ORDER BY $col $order, timestamp LIMIT 1");
                    $find->execute([$mac, $since, $period['to']]);
                    $start = $find->fetchColumn();
                    if (!$start) continue;
                    $exact = $pdo->prepare("SELECT $field AS value, DATE_FORMAT(timestamp, '%Y-%m-%d %H:%i') AS timestamp
                                            FROM thermometer_history WHERE mac = ? AND timestamp >= ? AND timestamp < ? + INTERVAL 15 MINUTE
                                              AND $field IS NOT NULL ORDER BY $field $order, timestamp LIMIT 1");
                    $exact->execute([$mac, $start, $start]);
                    if ($row = $exact->fetch(PDO::FETCH_ASSOC)) $stats[$field][$which] = ['value' => (float)$row['value'], 'timestamp' => $row['timestamp']];
                }
            }
            if ($noHumidity) {
                $history = withoutHumidity($history);
                unset($stats['humidity']);
            }
            return sendSuccessResponse($response, ['history' => $history, 'stats' => (object)$stats,
                'averaged_minutes' => $hours >= 8760 ? 1440 : ($hours >= 2160 ? 720 : ($hours >= 720 ? 240 : 60)), 'device_name' => $name]);
        }

        // Get the history based on hours parameter
        // Special case for 1 hour (60 minutes) view
        if ($hours == 1) {
            $stmt = $pdo->prepare("
                SELECT 
                    temperature,
                    humidity,
                    battery,
                    rssi,
                    lqi,
                    DATE_FORMAT(timestamp, '%Y-%m-%d %H:%i:%s') as timestamp
                FROM thermometer_history 
                WHERE mac = ? 
                AND timestamp >= ? AND timestamp < ?
                ORDER BY timestamp DESC
            ");
        } else {
            $stmt = $pdo->prepare("
                SELECT 
                    temperature,
                    humidity,
                    battery,
                    rssi,
                    lqi,
                    DATE_FORMAT(timestamp, '%Y-%m-%d %H:%i') as timestamp
                FROM thermometer_history 
                WHERE mac = ? 
                AND timestamp >= ? AND timestamp < ?
                ORDER BY timestamp DESC
            ");
        }
        
        $stmt->execute([$mac, $period['from'], $period['to']]);
        $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        return sendSuccessResponse($response, [
            'history' => $noHumidity ? withoutHumidity($history) : $history,
            'device_name' => $name
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->get('/all-thermometer-history', function (Request $request, Response $response) use ($config) {
    try {
        // Range: "today" (since midnight) or a number of hours; each maps to an averaging bucket so the
        // response stays small (~100-200 points per sensor)
        $range = $request->getQueryParams()['hours'] ?? '24';
        $bucketMinutes = ['today' => 15, '24' => 15, '48' => 30, '168' => 60, '720' => 240, '2160' => 720, '8760' => 1440];
        if (!isset($bucketMinutes[$range])) {
            throw new Exception('Invalid hours parameter');
        }
        $bucketSeconds = $bucketMinutes[$range] * 60;
        $period = historyPeriod($request->getQueryParams(), $range === 'today' ? time() - strtotime('today') : (int)$range * 3600);
        ['start' => $start, 'end' => $end] = $period;
        $shift = $range === '8760' ? (int)date('Z', $start) : 0;  // a year's days start at midnight here, not in UTC

        $pdo = getDatabaseConnection($config);
        // From the 15-minute summary (shared/sensor_history.php), its newest buckets brought up to date first: every
        // range's buckets (15 min to 12 h) are whole 15-minute buckets, so the averages, sums and min/max are the
        // same as from the raw readings (the first bucket may start up to 15 minutes before the range)
        freshSensorSummary($pdo);

        // An explicit MAC list lets MariaDB range-scan the primary key (mac, timestamp)
        $macs = sensorHistoryMacs($pdo);
        $macs = array_values(array_diff($macs, hiddenSensorMacs($pdo)));
        $empty = ['history' => [], 'sensors' => [], 'stats' => (object)[], 'nights' => [],
                  'bucket_minutes' => $bucketMinutes[$range], 'start' => date('Y-m-d H:i:s', $start), 'end' => date('Y-m-d H:i:s', $end)];
        if (!$macs) {
            return sendSuccessResponse($response, $empty);
        }
        $placeholders = implode(',', array_fill(0, count($macs), '?'));

        $stmt = $pdo->prepare("
            SELECT
                b.mac,
                COALESCE(NULLIF(t.display_name, ''), t.name, d.device_name, b.mac) as device_name,
                DATE_FORMAT(FROM_UNIXTIME(b.bucket * ? - $shift), '%Y-%m-%d %H:%i') as timestamp,
                b.temperature,
                b.humidity,
                b.temp_min, b.temp_max, b.humidity_min, b.humidity_max, b.temp_sum, b.humidity_sum, b.readings, b.temp_n, b.humidity_n
            FROM (
                SELECT
                    mac,
                    FLOOR((UNIX_TIMESTAMP(timestamp) + $shift) / ?) as bucket,
                    ROUND(SUM(temp_sum) / NULLIF(SUM(temp_n), 0), 1) as temperature,
                    ROUND(SUM(humidity_sum) / NULLIF(SUM(humidity_n), 0), 1) as humidity,
                    MIN(temp_min) as temp_min, MAX(temp_max) as temp_max,
                    MIN(humidity_min) as humidity_min, MAX(humidity_max) as humidity_max,
                    SUM(temp_sum) as temp_sum, SUM(humidity_sum) as humidity_sum, SUM(readings) as readings,
                    SUM(temp_n) as temp_n, SUM(humidity_n) as humidity_n
                FROM thermometer_history_15min
                WHERE mac IN ($placeholders)
                  AND timestamp >= FROM_UNIXTIME(FLOOR(? / 900) * 900) AND timestamp < ?
                GROUP BY mac, bucket
            ) b
            LEFT JOIN thermometers t ON b.mac = t.mac
            LEFT JOIN devices d ON b.mac = d.device
            ORDER BY b.bucket ASC
        ");
        $stmt->execute(array_merge([$bucketSeconds, $bucketSeconds], $macs, [$start, $period['to']]));

        // Min/avg/max per sensor come from the raw readings in each bucket (the bucket averages smooth out peaks);
        // the time of an extreme is the start of its bucket
        $history = [];
        $stats = [];
        $humidityHidden = hiddenHumidityMacs($pdo);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $record) {
            if (in_array($record['mac'], $humidityHidden, true)) {
                $record = array_merge($record, ['humidity' => null, 'humidity_min' => null, 'humidity_max' => null, 'humidity_sum' => 0, 'humidity_n' => 0]);
            }
            $history[] = [
                'device_name' => $record['device_name'],
                'mac' => $record['mac'],
                'temperature' => $record['temperature'] === null ? null : floatval($record['temperature']),
                'humidity' => $record['humidity'] === null ? null : floatval($record['humidity']),
                'timestamp' => $record['timestamp']
            ];
            $s = &$stats[$record['mac']];
            $s = $s ?? ['temp_sum' => 0, 'humidity_sum' => 0, 'temp_n' => 0, 'humidity_n' => 0];
            foreach (['temp_min' => -1, 'temp_max' => 1, 'humidity_min' => -1, 'humidity_max' => 1] as $key => $direction) {
                if ($record[$key] === null) continue;
                $value = (float)$record[$key];
                if (!isset($s[$key]) || ($value - $s[$key]) * $direction > 0) {
                    $s[$key] = $value;
                    $s[$key . '_at'] = $record['timestamp'];
                }
            }
            $s['temp_sum'] += (float)$record['temp_sum'];
            $s['humidity_sum'] += (float)$record['humidity_sum'];
            $s['temp_n'] += (int)$record['temp_n'];          // averages over the readings that had that value:
            $s['humidity_n'] += (int)$record['humidity_n'];  // a sensor with no humidity has no humidity average (not 0)
            unset($s);
        }
        foreach ($stats as &$s) {
            $s['temp_avg'] = $s['temp_n'] ? round($s['temp_sum'] / $s['temp_n'], 1) : null;
            $s['humidity_avg'] = $s['humidity_n'] ? round($s['humidity_sum'] / $s['humidity_n'], 1) : null;
            unset($s['temp_sum'], $s['humidity_sum'], $s['temp_n'], $s['humidity_n']);
        }
        unset($s);

        // Latest reading per sensor for the summary cards
        $hiddenSensors = hiddenSensorMacs($pdo);
        $sensors = array_values(array_filter($pdo->query("
            SELECT mac, COALESCE(NULLIF(display_name, ''), name) as name, temp, humidity,
                   IF(mac LIKE 'AC%' AND model LIKE '% AC', NULL, battery) AS battery,  -- an air conditioner's sensor has none
                   DATE_FORMAT(updated, '%Y-%m-%d %H:%i') as updated
            FROM thermometers
        ")->fetchAll(PDO::FETCH_ASSOC), fn($sensor) => !in_array($sensor['mac'], $hiddenSensors, true)));
        foreach ($sensors as &$sensor) if (in_array($sensor['mac'], $humidityHidden, true)) $sensor['humidity'] = null;
        unset($sensor);

        // Change over the last hour: the last 15 minutes against an hour before that
        $stmt = $pdo->prepare("
            SELECT mac,
                   AVG(CASE WHEN timestamp >= NOW() - INTERVAL 15 MINUTE THEN temperature END) AS recent,
                   AVG(CASE WHEN timestamp < NOW() - INTERVAL 60 MINUTE THEN temperature END) AS earlier
            FROM thermometer_history
            WHERE mac IN ($placeholders) AND timestamp >= NOW() - INTERVAL 75 MINUTE
            GROUP BY mac
        ");
        $stmt->execute($macs);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($stats[$row['mac']]) && $row['recent'] !== null && $row['earlier'] !== null) {
                $stats[$row['mac']]['trend'] = round($row['recent'] - $row['earlier'], 1);
            }
        }

        // Sunset to sunrise for each night in the range, for shading the charts
        $nights = [];
        $location = $config['weather_location'] ?? null;
        if ($location && ($location['lat'] || $location['lon'])) {
            for ($day = strtotime('-1 day', strtotime(date('Y-m-d', $start))); $day <= $end + 86400 * 2; $day = strtotime('+1 day', $day)) {
                $today = date_sun_info($day + 43200, $location['lat'], $location['lon']);
                $tomorrow = date_sun_info(strtotime('+1 day', $day) + 43200, $location['lat'], $location['lon']);
                if (is_int($today['sunset']) && is_int($tomorrow['sunrise'])) {
                    $nights[] = [date('Y-m-d H:i:s', $today['sunset']), date('Y-m-d H:i:s', $tomorrow['sunrise'])];
                }
            }
        }

        return sendSuccessResponse($response, [
            'history' => $history,
            'sensors' => $sensors,
            'stats' => (object)$stats,
            'nights' => $nights,
            'bucket_minutes' => $bucketMinutes[$range],
            'start' => date('Y-m-d H:i:s', $start),
            'end' => date('Y-m-d H:i:s', $end)
        ]);

    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// A sensor's reading can show in several rooms' headers: thermometers.rooms and sensi_thermostats.sensor_rooms
// hold JSON lists of room ids. They replaced the single room / sensor_room columns, which are copied over once
// and then kept as the first room listed (for anything still reading them).
function ensureSensorRooms($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    ensureSensiTable($pdo);
    $pdo->exec("ALTER TABLE thermometers ADD COLUMN IF NOT EXISTS rooms TEXT NULL");
    $pdo->exec("UPDATE thermometers SET rooms = IF(room IS NULL, '[]', JSON_ARRAY(room)) WHERE rooms IS NULL");
    $pdo->exec("ALTER TABLE sensi_thermostats ADD COLUMN IF NOT EXISTS sensor_rooms TEXT NULL");
    $pdo->exec("UPDATE sensi_thermostats SET sensor_rooms = IF(sensor_room IS NULL, '[]', JSON_ARRAY(sensor_room)) WHERE sensor_rooms IS NULL");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// A rooms list as stored (JSON) or sent (array): unique room ids
function sensorRoomList($rooms) {
    $list = is_array($rooms) ? $rooms : (json_decode((string)$rooms, true) ?: []);
    return array_values(array_unique(array_filter(array_map('intval', is_array($list) ? $list : []))));
}

// Save a thermometer's or the thermostat's rooms ($kind 'sensor' or 'thermostat')
function saveSensorRooms($pdo, $kind, $id, array $rooms) {
    ensureSensorRooms($pdo);
    $rooms = sensorRoomList($rooms);
    $first = $rooms[0] ?? null;
    if ($kind === 'thermostat') {
        $pdo->prepare("UPDATE sensi_thermostats SET sensor_rooms = ?, sensor_room = ? WHERE id = ?")->execute([json_encode($rooms), $first, $id]);
    } else {
        $pdo->prepare("UPDATE thermometers SET rooms = ?, room = ? WHERE mac = ?")->execute([json_encode($rooms), $first, $id]);
    }
    return $rooms;
}

// Shared by /all-devices and /dashboard-update
function queryAllDevices($pdo) {
    $stmt = $pdo->prepare("
        SELECT d.*, 
               GROUP_CONCAT(DISTINCT r.room_name) as room_names,
               GROUP_CONCAT(DISTINCT r.id) as room_ids,
               g.name as group_name,
               g.devices as group_devices,
               g.id as group_id
        FROM devices d
        LEFT JOIN rooms r ON JSON_CONTAINS(r.devices, JSON_QUOTE(d.device))
        LEFT JOIN device_groups g ON JSON_CONTAINS(g.devices, JSON_QUOTE(d.device))
        GROUP BY d.device
        ORDER BY d.brand, d.model, d.device_name
    ");
    $stmt->execute();
    $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // Power readings change every few seconds: leave them out so the dashboard only redraws when something it
    // shows changes. Appliances get their status (running/idle, since when, last cycle) instead.
    ensurePowerTables($pdo);
    ensurePowerLock($pdo);
    $acs = array_intersect(['lg', 'midea'], array_column($devices, 'brand')) ? lgAcStates($pdo) : [];
    $waiting = deviceResumeWaiting($pdo);  // changes kept for devices that are offline (shared/device_resume.php)
    foreach ($devices as &$device) {
        if (isset($acs[$device['device']])) $device['ac'] = $acs[$device['device']];  // air conditioners (shared/lg.php)
        $kept = $waiting[$device['device']] ?? null;
        $device['waiting'] = !empty($kept['by_user']);
        if ($kept && $kept['name'] === 'ac' && isset($device['ac'])) {  // its card shows what it'll be set to
            foreach (['mode' => 'mode', 'target' => 'target_f', 'fan' => 'fan'] as $from => $to) if (isset($kept['value'][$from])) $device['ac'][$to] = $kept['value'][$from];
        }
        $device['appliance'] = applianceStatus($pdo, $device);
        $device['measures_power'] = deviceMeasuresPower($device);
        unset($device['power'], $device['voltage'], $device['energy_today'], $device['power_updated'],
              $device['appliance_last_active'], $device['appliance_last_on'], $device['updated'], $device['power_lock_retry'],
              $device['appliance_drying_last'], $device['appliance_recent']);  // change with every reading while running
    }
    return $devices;
}

// Plugs that report what they draw: VeSync outlets with energy monitoring and Kasa plugs that measure it
function deviceMeasuresPower($device) {
    if ($device['brand'] === 'vesync') return in_array($device['model'], VeSyncRoutes::POWER_OUTLETS, true);
    if ($device['brand'] === 'kasa') return in_array('power', json_decode($device['supportCmds'] ?? '[]', true) ?: [], true);
    if ($device['brand'] === 'zigbee') return in_array('power', json_decode($device['supportCmds'] ?? '[]', true) ?: [], true);
    return false;
}

// Latest reading of each sensor assigned to a room, as room id => sensors (one room when $room is given)
function queryRoomTemperatures($pdo, $room = null) {
    ensureSensorRooms($pdo);
    $stmt = $pdo->prepare("
        SELECT 
            t.rooms,
            t.mac,
            t.name,
            t.display_name,
            ROUND(t.temp) AS temp,  -- whole degrees: the page isn't redrawn for tenths
            t.humidity,
            t.updated
        -- the sensor's live reading (2026-12-22), as on the cards of plugs it runs (shared/climate.php), not the last
        -- history row (kept at most once a minute): the room header and a heater's card showed different numbers
        FROM thermometers t
        WHERE t.rooms IS NOT NULL AND t.rooms <> '[]' AND t.temp IS NOT NULL
        ORDER BY t.display_name, t.name
    ");
    $stmt->execute();
    $byRoom = [];
    $hidden = hiddenSensorMacs($pdo);
    $humidityHidden = hiddenHumidityMacs($pdo);
    $add = function ($row) use (&$byRoom, $room) {
        $rooms = sensorRoomList($row['rooms']);
        unset($row['rooms']);
        foreach ($rooms as $roomId) {
            if ($room === null || (int)$room === $roomId) $byRoom[$roomId][] = $row;
        }
    };
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (in_array($row['mac'], $humidityHidden, true)) $row['humidity'] = null;
        if (!in_array($row['mac'], $hidden, true)) $add($row);
    }
    // The thermostat reads in its rooms too, after their thermometers; "thermostat:<id>" tells the page to open the
    // thermostat's history
    $rows = $pdo->query("SELECT sensor_rooms AS rooms, CONCAT('thermostat:', id) AS mac, name, name AS display_name,
                                ROUND(temp) AS temp, humidity, updated
                         FROM sensi_thermostats WHERE sensor_rooms IS NOT NULL AND sensor_rooms <> '[]' AND temp IS NOT NULL
                         ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) $add($row);
    return $byRoom;
}

// What the all-devices API returns: devices, groups, rooms (for pickers) and what the cards show
function allDevicesData($pdo) {
    $devices = queryAllDevices($pdo);

    // Get all groups
    $stmt = $pdo->prepare("
        SELECT g.*,
               GROUP_CONCAT(DISTINCT r.room_name) as room_names,
               GROUP_CONCAT(DISTINCT r.id) as room_ids
        FROM device_groups g
        LEFT JOIN rooms r ON JSON_CONTAINS(r.devices, JSON_QUOTE(g.id))
        GROUP BY g.id
        ORDER BY g.tab_order, g.name
    ");
    $stmt->execute();
    $groups = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get room list for dropdown
    $roomStmt = $pdo->query("SELECT id, room_name FROM rooms ORDER BY room_name");
    $rooms = $roomStmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'devices' => $devices,
        'groups' => $groups,
        'rooms' => $rooms,
        'cameras' => cameraList($pdo),
        'laundry' => laundryCard($pdo),
        'fridge' => fridgeCard($pdo),
        'scene_cards' => sceneCards($pdo),
        'thermostats' => queryThermostats($pdo),
        'timers' => (object)activeTimers($pdo),
        'climates' => (object)activePlugClimates($pdo),
        'card_sensors' => (object)cardSensorReadings($pdo)
    ];
}

$app->get('/all-devices', function (Request $request, Response $response) use ($config) {
    try {
        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, allDevicesData($pdo));
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// What the Hue app makes each Hue remote button do (read-only, from the bridge's automations).
// Returns { remote_name: { button_number: "description" } } using the same remote names and
// numbering as hue_remote_monitor.php: tap = control id 1-4, hold = control id + 10.
$app->get('/hue-remote-config', function (Request $request, Response $response) use ($config) {
    try {
        $hue = function ($resource) use ($config) {
            $curl = curl_init("https://{$config['hue_bridge_ip']}/clip/v2/resource/$resource");
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_SSL_VERIFYPEER => 0,
                CURLOPT_HTTPHEADER => ['hue-application-key: ' . $config['hue_api_key']]
            ]);
            $body = curl_exec($curl);
            $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            if ($code !== 200) {
                throw new Exception("Hue Bridge request for $resource failed ($code)");
            }
            return json_decode($body, true)['data'] ?? [];
        };

        $names = [];
        $remoteDevices = [];
        foreach (['device', 'room', 'zone', 'scene'] as $type) {
            foreach ($hue($type) as $item) {
                $names[$item['id']] = $item['metadata']['name'] ?? $type;
                // Product and button count for every Hue device with buttons (the remotes)
                if ($type === 'device') {
                    $buttons = count(array_filter($item['services'] ?? [], fn($s) => $s['rtype'] === 'button'));
                    if ($buttons > 0) {
                        $remoteDevices[substr($item['metadata']['name'] ?? 'Hue remote', 0, 20)] = [
                            'id' => $item['id'],
                            'product' => $item['product_data']['product_name'] ?? 'Hue remote',
                            'model' => $item['product_data']['model_id'] ?? null,  // e.g. RWL022: its icon
                            'buttons' => $buttons,
                            'last_press' => null
                        ];
                    }
                }
            }
        }
        // Control ids, plus each remote's latest press as the bridge remembers it
        // (covers presses from before HomeIO started listening)
        $controlIds = [];
        $lastPress = [];
        foreach ($hue('button') as $button) {
            $controlIds[$button['id']] = (int)($button['metadata']['control_id'] ?? 0);
            $owner = $button['owner']['rid'] ?? null;
            $updated = $button['button']['button_report']['updated'] ?? null;
            if ($owner && $updated && (!isset($lastPress[$owner]) || $updated > $lastPress[$owner])) {
                $lastPress[$owner] = $updated;
            }
        }
        foreach ($remoteDevices as &$device) {
            if (isset($lastPress[$device['id']])) {
                // Bridge time is UTC; send local server time like the rest of the API
                $device['last_press'] = date('Y-m-d H:i:s', strtotime($lastPress[$device['id']]));
            }
            unset($device['id']);
        }
        unset($device);

        $describeAction = function ($action) use ($names) {
            if (is_string($action)) {
                return [
                    'dim_up' => 'Brighten',
                    'dim_down' => 'Dim',
                    'all_off' => 'Lights off',
                    'all_on' => 'Lights on'
                ][$action] ?? str_replace('_', ' ', ucfirst($action));
            }
            if (isset($action['recall']['rid'])) {
                return ($names[$action['recall']['rid']] ?? 'a scene') . ' scene';
            }
            return 'Hue action';
        };
        $describe = function ($handler) use ($describeAction) {
            if (isset($handler['action'])) {
                return $describeAction($handler['action']);
            }
            // One scene; with_off makes a second press turn the lights off
            foreach (['recall_single_extended', 'recall_single'] as $single) {
                if (isset($handler[$single])) {
                    $actions = $handler[$single]['actions'] ?? $handler[$single];
                    $text = $describeAction($actions[0]['action'] ?? null);
                    return !empty($handler[$single]['with_off']['enabled']) ? "$text, again for off" : $text;
                }
            }
            foreach (['scene_cycle_extended', 'scene_cycle'] as $cycle) {
                if (isset($handler[$cycle])) {
                    $slots = $handler[$cycle]['slots'] ?? $handler[$cycle];
                    $steps = [];
                    foreach ($slots as $slot) {
                        $steps[] = $describeAction($slot[0]['action'] ?? null);
                    }
                    return 'Cycles ' . implode(' → ', $steps);
                }
            }
            if (isset($handler['time_based']) || isset($handler['time_based_extended'])) {
                return 'Scene by time of day';
            }
            return 'Hue action';
        };

        $result = [];
        foreach ($hue('behavior_instance') as $instance) {
            $setup = $instance['configuration'] ?? [];
            $deviceId = $setup['device']['rid'] ?? null;
            if (!$deviceId || empty($setup['buttons']) || ($instance['enabled'] ?? true) === false) {
                continue;
            }
            $remote = substr($names[$deviceId] ?? 'Hue remote', 0, 20);
            foreach ($setup['buttons'] as $buttonId => $handlers) {
                $number = $controlIds[$buttonId] ?? 0;
                if (!$number) continue;
                $where = $names[$handlers['where'][0]['group']['rid'] ?? ''] ?? null;
                $suffix = $where ? " ($where)" : '';
                // "Do nothing" in the Hue app leaves the press free for a HomeIO action
                $active = fn($handler) => is_array($handler) && ($handler['action'] ?? null) !== 'do_nothing';
                if ($active($handlers['on_short_release'] ?? null)) {
                    $result[$remote][$number] = $describe($handlers['on_short_release']) . $suffix;
                }
                if ($active($handlers['on_long_press'] ?? null)) {
                    $result[$remote][$number + 10] = $describe($handlers['on_long_press']) . $suffix;
                } elseif ($active($handlers['on_repeat'] ?? null)) {
                    $result[$remote][$number + 10] = 'Keeps going: ' . lcfirst($describe($handlers['on_repeat'])) . $suffix;
                }
            }
        }

        // Presses HomeIO has programmed on the bridge (shared/hue_sync.php): the page says so instead of "Hue app"
        $onBridge = [];
        try {
            $onBridge = hueButtonsOnBridge(getDatabaseConnection($config));
        } catch (Throwable $e) {
            // not synced yet
        }
        return sendSuccessResponse($response, ['remotes' => (object)$result, 'devices' => (object)$remoteDevices,
            'on_bridge' => (object)$onBridge]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Press history for one remote, newest first
$app->get('/remote-history', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        if (empty($params['remote'])) {
            throw new Exception('remote is required');
        }
        $limit = max(1, min(500, (int)($params['limit'] ?? 100)));
        $pdo = getDatabaseConnection($config);
        ensureRemoteActionSchema($pdo);

        try {
            $stmt = $pdo->prepare("
                SELECT id, button_number, status, timestamp, target_type, target_id, command, extra_actions
                FROM remote_buttons
                WHERE remote_name = ?
                ORDER BY timestamp DESC, id DESC
                LIMIT $limit
            ");
            $stmt->execute([$params['remote']]);
        } catch (PDOException $e) {
            // History columns not added yet: presses only, no actions
            $stmt = $pdo->prepare("
                SELECT id, button_number, status, timestamp
                FROM remote_buttons
                WHERE remote_name = ?
                ORDER BY timestamp DESC, id DESC
                LIMIT $limit
            ");
            $stmt->execute([$params['remote']]);
        }

        return sendSuccessResponse($response, ['presses' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->get('/remote-mappings', function (Request $request, Response $response) use ($config) {
    try {
        $pdo = getDatabaseConnection($config);
        $stmt = $pdo->query("
            SELECT * FROM remote_button_mappings 
            ORDER BY remote_name, button_number
        ");
        $mappings = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Preferred names; empty until the remote_names table exists
        $names = [];
        try {
            $names = $pdo->query("SELECT remote_name, display_name FROM remote_names")->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $e) {
            // table not created yet
        }

        // Last press and press count per remote; Hue presses are tagged "hue:" in raw_data
        $stats = [];
        $rows = $pdo->query("
            SELECT remote_name, MAX(timestamp) AS last_seen, COUNT(*) AS presses,
                   MAX(raw_data LIKE 'hue:%') AS is_hue
            FROM remote_buttons
            GROUP BY remote_name
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $stats[$row['remote_name']] = [
                'last_seen' => $row['last_seen'],
                'presses' => (int)$row['presses'],
                'is_hue' => (bool)$row['is_hue']
            ];
        }

        return sendSuccessResponse($response, [
            'mappings' => $mappings,
            'scenes' => sceneChoices($pdo),
            'names' => (object)$names,
            'stats' => (object)$stats,
            'hidden' => json_decode(getSetting($pdo, 'remote_hidden') ?? '[]', true) ?: []
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Set or clear (empty display_name) a remote's preferred name
$app->post('/rename-remote', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['remote']);
        $remote = (string)$data['remote'];
        $name = trim((string)($data['display_name'] ?? ''));
        if (mb_strlen($remote) > 50 || mb_strlen($name) > 50) {
            throw new Exception('Names can be at most 50 characters');
        }

        $pdo = getDatabaseConnection($config);
        try {
            if ($name === '') {
                $pdo->prepare("DELETE FROM remote_names WHERE remote_name = ?")->execute([$remote]);
            } else {
                $pdo->prepare("
                    INSERT INTO remote_names (remote_name, display_name) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE display_name = VALUES(display_name)
                ")->execute([$remote, $name]);
            }
        } catch (PDOException $e) {
            throw new Exception('Remote names are not set up on the server yet (remote_names table missing)');
        }

        return sendSuccessResponse($response, ['message' => 'Remote name saved']);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Activity: device actions by people (activity_log), remotes (remote_buttons presses that ran a command)
// and automations, newest first. days: 1, 7, 30 or 90. Optional type (device, group or thermostat) and id: only actions
// on that one; for a device that includes actions on the groups it's in.
// The range asked for: days=1, 7, 30 or 90, or hours=1 (the last 60 minutes), in seconds
function activityRangeSeconds($params) {
    if (isset($params['hours'])) {
        if ((int)$params['hours'] !== 1) throw new Exception('hours must be 1');
        return 3600;
    }
    $days = (int)($params['days'] ?? 1);
    if (!in_array($days, [1, 7, 30, 90, 365], true)) throw new Exception('days must be 1, 7, 30, 90 or 365');
    return $days * 86400;
}

$app->get('/activity', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        $period = historyPeriod($params, activityRangeSeconds($params));
        $pdo = getDatabaseConnection($config);
        ensureActivityTable($pdo);
        ensureRemoteActionSchema($pdo);

        // The targets to show, as "type:id" keys; null for everything
        $targets = null;
        $logWhere = $remoteWhere = '';
        $args = $remoteArgs = [$period['from'], $period['to']];
        if (isset($params['type'], $params['id'])) {
            $type = $params['type'];
            $id = (string)$params['id'];
            if (!in_array($type, ['device', 'group', 'thermostat'], true) || $id === '') {
                throw new Exception('type must be device, group or thermostat, with an id');
            }
            $targets = ["$type:$id"];
            if ($type === 'device') {
                foreach ($pdo->query("SELECT id, devices FROM device_groups")->fetchAll(PDO::FETCH_KEY_PAIR) as $groupId => $members) {
                    if (in_array($id, array_map('strval', json_decode($members ?: '[]', true) ?: []), true)) {
                        $targets[] = "group:$groupId";
                    }
                }
            }
            $marks = implode(',', array_fill(0, count($targets), '?'));
            $logWhere = " AND CONCAT(target_type, ':', target_id) IN ($marks)";
            $args = array_merge($args, $targets);
            // A press's extra actions are JSON: rows that may mention a target are kept here, then checked exactly
            $like = implode(' OR ', array_fill(0, count($targets), 'rb.extra_actions LIKE ?'));
            $remoteWhere = " AND (CONCAT(rb.target_type, ':', rb.target_id) IN ($marks) OR $like)";
            $remoteArgs = array_merge($remoteArgs, $targets, array_map(function ($key) {
                return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], substr($key, strpos($key, ':') + 1)) . '%';
            }, $targets));
        }

        $stmt = $pdo->prepare("
            SELECT created_at AS at, source_type, source_name, NULL AS button, target_type, target_id, target_name, command,
                   NULL AS extra_actions, id
            FROM activity_log
            WHERE created_at >= ? AND created_at < ?$logWhere
            UNION ALL
            SELECT rb.timestamp, 'remote', COALESCE(rn.display_name, rb.remote_name), rb.button_number,
                   rb.target_type, rb.target_id, NULL, rb.command, rb.extra_actions, rb.id
            FROM remote_buttons rb
            LEFT JOIN remote_names rn ON rn.remote_name = rb.remote_name
            WHERE rb.timestamp >= ? AND rb.timestamp < ? AND rb.status = 'executed' AND rb.target_type IN ('device', 'group', 'scene')$remoteWhere
            ORDER BY at DESC, id DESC
            LIMIT 1000
        ");
        $stmt->execute(array_merge($args, $remoteArgs));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Current names, so a renamed device shows its new name
        $names = [
            'device' => $pdo->query("SELECT device, COALESCE(NULLIF(preferredName, ''), device_name) FROM devices")->fetchAll(PDO::FETCH_KEY_PAIR),
            'group' => $pdo->query("SELECT id, name FROM device_groups")->fetchAll(PDO::FETCH_KEY_PAIR),
            'scene' => array_column(sceneList($pdo), 'name', 'id'),
            'thermostat' => []
        ];
        try {
            $names['thermostat'] = $pdo->query("SELECT id, name FROM sensi_thermostats")->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $e) {
            // no thermostat table yet
        }

        // A press that ran several actions shows one entry per action
        $entries = [];
        foreach ($rows as $row) {
            $actions = [[$row['target_type'], $row['target_id'], $row['target_name'], json_decode($row['command'] ?? '', true) ?: []]];
            foreach (json_decode($row['extra_actions'] ?? '', true) ?: [] as $extra) {
                $actions[] = [$extra['target_type'] ?? null, $extra['target_id'] ?? null, null, $extra['command'] ?? []];
            }
            foreach ($actions as [$targetType, $targetId, $targetName, $command]) {
                if ($targets !== null && !in_array("$targetType:$targetId", $targets, true)) continue;
                $entries[] = [
                    'at' => $row['at'],
                    'source_type' => $row['source_type'],
                    'source_name' => $row['source_name'],
                    'button' => $row['button'] !== null ? (int)$row['button'] : null,
                    'target_type' => $targetType,
                    'target_name' => $names[$targetType][$targetId] ?? $targetName ?? $targetId,
                    'action' => describeActivityCommand($command)
                ];
            }
        }

        return sendSuccessResponse($response, ['entries' => $entries, 'limited' => count($entries) === 1000]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Electricity > House power (shared/line_power.php): the house's voltage and frequency now (averaged across the plugs
// reporting them) and over ?hours= (1, 24, 168, 720, 2160), and the alert settings
$app->get('/line-power', function (Request $request, Response $response) use ($config) {
    try {
        $pdo = getDatabaseConnection($config);
        ensurePowerTables($pdo);
        return sendSuccessResponse($response, ['now' => linePowerNow($pdo),
            'history' => linePowerHistory($pdo, (int)($request->getQueryParams()['hours'] ?? 24), $request->getQueryParams()),
            'source' => powerSource($pdo),
            'alerts' => linePowerSettings($pdo)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Electricity > UPS and Generator: the server's UPS with its battery as measured, the last power cuts (shared/ups.php),
// what's feeding the house (shared/line_power.php) and the generator's Wi-Fi module (shared/generator.php)
$app->get('/power-status', function (Request $request, Response $response) use ($config) {
    try {
        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, ['ups' => upsWithMeasured($pdo, upsSummary(upsQuery())), 'outages' => recentPowerOutages($pdo),
            'source' => powerSource($pdo), 'voltage' => linePowerNow($pdo)['voltage'], 'generator' => generatorWifi()]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Save the House power alerts: {frequency: {enabled, low, high}, voltage: {...}, seconds}
$app->post('/line-alerts', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        return sendSuccessResponse($response, ['alerts' => linePowerSaveSettings(getDatabaseConnection($config), $data)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Sensors > Config (administrators): where each comfort zone starts (shared/comfort_zones.php). Pages get them with the
// dashboard data, so a change shows on every open page.
$app->post('/comfort-zones', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        $zones = saveComfortZones(getDatabaseConnection($config), $data);
        homeioNudge('comfort-zones');
        return sendSuccessResponse($response, ['zones' => $zones]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->get('/electricity-rate', function (Request $request, Response $response) use ($config, $log) {
    try {
        return sendSuccessResponse($response, ['rate' => electricityRate(getDatabaseConnection($config))]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->post('/electricity-rate', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        return sendSuccessResponse($response, ['rate' => saveElectricityRate(getDatabaseConnection($config), $data['rate'] ?? null)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// A plug's power draw over the last 1, 24, 168, 720 or 2160 hours, averaged into steps (1 min, 2 min, 15 min, 1 hour or 3 hours) with
// each step's peak, plus its latest reading. energy_kwh estimates use over the period (readings ~1 a minute).
// What each plug that measures power draws now, for the cards' corner badges: {watts: {device: watts}}. Plugs
// offline or without a reading in the last 2 minutes are left out.
$app->get('/power-now', function (Request $request, Response $response) use ($config) {
    try {
        $pdo = getDatabaseConnection($config);
        ensurePowerTables($pdo);
        $watts = [];
        // (the demo's plugs report nothing live: their seeded watts count whenever they were written)
        $rows = $pdo->query("SELECT device, brand, model, supportCmds, power FROM devices
                             WHERE online = 1 AND power IS NOT NULL" . (demoMode() ? '' : " AND power_updated > NOW() - INTERVAL 2 MINUTE"));
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (deviceMeasuresPower($row)) $watts[$row['device']] = round((float)$row['power'], 1);
        }
        return sendSuccessResponse($response, ['watts' => (object)$watts]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// A plug's year by the month: energy, and an appliance's loads, runs or drying (shared/year_history.php). start and end: a calendar year
$app->get('/year-history', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        validateRequiredParams($params, ['device']);
        require_once __DIR__ . '/../shared/year_history.php';
        $pdo = getDatabaseConnection($config);
        return sendSuccessResponse($response, powerYear($pdo, (string)$params['device'], historyPeriod($params, YEAR_HOURS * 3600)) + ['rate' => electricityRate($pdo)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->get('/power-history', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        validateRequiredParams($params, ['device']);
        $steps = [1 => 60, 24 => 120, 168 => 900, 720 => 3600, 2160 => 10800];  // 60 min: each reading (about one a minute)
        $hours = (int)($params['hours'] ?? 24);
        if (!isset($steps[$hours])) {
            throw new Exception('hours must be 1, 24, 168, 720 or 2160');
        }
        $step = $steps[$hours];
        $period = historyPeriod($params, $hours * 3600);
        $pdo = getDatabaseConnection($config);

        ensurePowerTables($pdo);
        $stmt = $pdo->prepare("SELECT device, power, voltage, frequency, energy_today, power_updated, online, powerState, appliance_type,
                                      appliance_watts, appliance_idle_minutes, appliance_state, appliance_since
                               FROM devices WHERE device = ?");
        $stmt->execute([$params['device']]);
        $now = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$now) {
            throw new Exception('Device not found');
        }

        // An appliance's cycles in the period, newest first (a running one has no end yet)
        $appliance = applianceStatus($pdo, $now);
        $cycles = [];
        if ($appliance) {
            $appliance['watts'] = applianceSettings($now)['watts'];
            // A sump pump can run hundreds of times a month, each for seconds: all of them, with seconds
            $limit = $appliance['type'] === 'pump' ? 15000 : 1000;
            $stmt = $pdo->prepare("
                SELECT started_at, ended_at, TIMESTAMPDIFF(MINUTE, started_at, COALESCE(ended_at, NOW())) AS minutes,
                       TIMESTAMPDIFF(SECOND, started_at, COALESCE(ended_at, NOW())) AS seconds,
                       ROUND(energy_kwh, 4) AS energy_kwh, ROUND(peak_power) AS peak_power
                FROM appliance_cycles
                WHERE device = ? AND COALESCE(ended_at, NOW()) > ? AND started_at < ?
                ORDER BY started_at DESC LIMIT $limit
            ");
            $stmt->execute([$params['device'], $period['from'], $period['to']]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cycle) {
                $cycles[] = ['started_at' => $cycle['started_at'], 'ended_at' => $cycle['ended_at'], 'minutes' => (int)$cycle['minutes'],
                             'seconds' => (int)$cycle['seconds'],
                             'energy_kwh' => (float)$cycle['energy_kwh'], 'peak_power' => (float)$cycle['peak_power']];
            }
        }
        // A refrigerator: its cooling, heating and idle stretches (shared/power.php updateFridgeState)
        $modes = $appliance && $appliance['type'] === 'fridge' ? fridgeModes($pdo, $params['device'], $period) : [];
        // A dehumidifier: its drying (compressor) stretches in the period too, newest first
        $drying = [];
        if ($appliance && $appliance['type'] === 'dehumidifier') {
            $appliance['drying_watts'] = applianceSettings($now)['drying_watts'];
            $stmt = $pdo->prepare("
                SELECT started_at, ended_at, TIMESTAMPDIFF(SECOND, started_at, COALESCE(ended_at, NOW())) AS seconds,
                       ROUND(energy_kwh, 4) AS energy_kwh
                FROM appliance_drying
                WHERE device = ? AND COALESCE(ended_at, NOW()) > ? AND started_at < ?
                ORDER BY started_at DESC LIMIT 15000
            ");
            $stmt->execute([$params['device'], $period['from'], $period['to']]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $run) {
                $drying[] = ['started_at' => $run['started_at'], 'ended_at' => $run['ended_at'], 'seconds' => (int)$run['seconds'],
                             'energy_kwh' => (float)$run['energy_kwh']];
            }
        }

        $points = [];
        $line = [];
        $energy = 0.0;
        try {
            $stmt = $pdo->prepare("
                SELECT FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(recorded_at) / $step) * $step) AS at,
                       ROUND(AVG(power), 1) AS avg, ROUND(MAX(power), 1) AS max, COUNT(*) AS samples,
                       ROUND(AVG(voltage), 1) AS volts, ROUND(MIN(voltage), 1) AS volts_min, ROUND(MAX(voltage), 1) AS volts_max,
                       ROUND(AVG(frequency), 2) AS hz, ROUND(MIN(frequency), 2) AS hz_min, ROUND(MAX(frequency), 2) AS hz_max
                FROM device_power_log
                WHERE device = ? AND recorded_at >= ? AND recorded_at < ?
                GROUP BY at ORDER BY at
            ");
            $stmt->execute([$params['device'], $period['from'], $period['to']]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $points[] = ['at' => $row['at'], 'avg' => (float)$row['avg'], 'max' => (float)$row['max']];
                // The line itself (voltage, frequency), for plugs that measure them
                if ($row['volts'] !== null || $row['hz'] !== null) {
                    $line[] = ['at' => $row['at'],
                        'volts' => $row['volts'] === null ? null : (float)$row['volts'],
                        'volts_min' => $row['volts_min'] === null ? null : (float)$row['volts_min'],
                        'volts_max' => $row['volts_max'] === null ? null : (float)$row['volts_max'],
                        'hz' => $row['hz'] === null ? null : (float)$row['hz'],
                        'hz_min' => $row['hz_min'] === null ? null : (float)$row['hz_min'],
                        'hz_max' => $row['hz_max'] === null ? null : (float)$row['hz_max']];
                }
                $energy += $row['avg'] * $row['samples'] / 60 / 1000;  // each reading stands for about a minute
            }
        } catch (PDOException $e) {
            // nothing recorded yet (no device_power_log table)
        }
        // Kasa plugs meter their own energy (kWh so far today, back to 0 at midnight): add up how much that grew over
        // the period, from the last count before it. Exact, where the estimate above counts each minute's one reading
        // as the whole minute. Other plugs keep the estimate (energy_measured false).
        $measured = false;
        $brand = $pdo->prepare("SELECT brand FROM devices WHERE device = ?");
        $brand->execute([$params['device']]);
        if (in_array($brand->fetchColumn(), ['kasa', 'zigbee'], true)) {
            $stmt = $pdo->prepare("
                (SELECT id, recorded_at, energy_today FROM device_power_log
                 WHERE device = ? AND energy_today IS NOT NULL AND recorded_at < ?
                 ORDER BY recorded_at DESC, id DESC LIMIT 1)
                UNION ALL
                (SELECT id, recorded_at, energy_today FROM device_power_log
                 WHERE device = ? AND energy_today IS NOT NULL AND recorded_at >= ? AND recorded_at < ?)
                ORDER BY recorded_at, id  -- (several in the same second: a pump running)
            ");
            $stmt->execute([$params['device'], $period['from'], $params['device'], $period['from'], $period['to']]);
            $counted = 0.0;
            $last = null;  // one row at a time: 90 days is over 100,000 of them
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $count = (float)$row['energy_today'];
                $day = substr($row['recorded_at'], 0, 10);
                if ($last) {
                    // a new day (or the plug restarting its count) starts again from 0. Some plugs do that a minute after midnight:
                    // until then the count just carries on
                    $counted += $count >= $last[1] && ($day === $last[0] || strtotime($row['recorded_at']) - $last[2] < 3600) ? $count - $last[1] : $count;
                    $measured = true;
                }
                $last = [$day, $count, strtotime($row['recorded_at'])];
            }
            if ($measured) $energy = $counted;
        }

        return sendSuccessResponse($response, [
            'step' => $step,
            'points' => $points,
            'line' => $line,
            'energy_kwh' => round($energy, 3),
            'energy_measured' => $measured,  // from the plug's own meter, not estimated
            'rate' => electricityRate($pdo),  // $ per kWh, for the costs shown
            'appliance' => $appliance,
            'cycles' => $cycles,
            'drying' => $drying,
            'modes' => $modes,
            'runs_per_day' => $appliance && $appliance['type'] === 'pump' && $hours >= 168 ? pumpRunsPerDay($pdo, $params['device'], intdiv($hours, 24), $period) : null,
            'run_before' => $appliance && $appliance['type'] === 'pump' && $hours === 1 ? pumpRunBefore($pdo, $params['device'], $period['from']) : null,
            'runs_per_block' => $appliance && $appliance['type'] === 'pump' && in_array($hours, [24, 168], true) ? pumpRunsPerBlock($pdo, $params['device'], $hours === 24 ? 1 : 6, $period) : null,
            'current' => [
                'power' => $now['power'] !== null ? (float)$now['power'] : null,
                'voltage' => $now['voltage'] !== null ? (float)$now['voltage'] : null,
                'frequency' => $now['frequency'] !== null ? (float)$now['frequency'] : null,
                'energy_today' => $now['energy_today'] !== null ? (float)$now['energy_today'] : null,
                'at' => $now['power_updated'],
                'online' => (bool)$now['online'],
                'on' => $now['powerState'] === 'on'
            ]
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// A device's (or group's) on/off, brightness and online state over the last 1, 7, 30 or 90 days, for the Activity tab's
// graph: the state when the period began, then each change ({t: unix time, on, brightness, online}). dimmable: show
// brightness. A group combines its members: on while any is on, at the brightest one's level, offline only when all are.
// A plug watching a washer, dryer or other appliance shows when that was running instead (mode 'running'), from its loads.
$app->get('/device-state-history', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        $period = historyPeriod($params, activityRangeSeconds($params));
        // What came after a period that's over isn't part of it
        $within = fn($points) => array_values(array_filter($points, fn($p) => $p['t'] < $period['end']));
        $pdo = getDatabaseConnection($config);
        ensureStateLog($pdo);
        if (isset($params['group'])) {
            $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
            $stmt->execute([$params['group']]);
            $members = $stmt->fetchColumn();
            if ($members === false) throw new Exception('Group not found');
            $devices = array_values(array_unique(array_map('strval', json_decode($members ?: '[]', true) ?: [])));
        } else {
            validateRequiredParams($params, ['device']);
            $devices = [(string)$params['device']];
        }
        $dimmable = false;
        if ($devices) {
            $marks = implode(',', array_fill(0, count($devices), '?'));
            $stmt = $pdo->prepare("SELECT supportCmds FROM devices WHERE device IN ($marks)");
            $stmt->execute($devices);
            $found = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if (!$found && !isset($params['group'])) throw new Exception('Device not found');
            foreach ($found as $cmds) {
                $dimmable = $dimmable || in_array('brightness', json_decode($cmds ?: '[]', true) ?: [], true);
            }
        }
        // A plug that measures power or has thermostat mode: when it was on, working and in Auto (js/activity.js drawPlugActivity)
        if (!empty($params['plug']) && !isset($params['group'])) {
            $timeline = plugTimeline($pdo, $devices[0], $period);
            if ($timeline) return sendSuccessResponse($response, $timeline);
        }
        $since = $period['from'];
        if (!isset($params['group'])) {
            $stmt = $pdo->prepare("SELECT appliance_type FROM devices WHERE device = ?");
            $stmt->execute([$devices[0]]);
            $applianceType = $stmt->fetchColumn();
            if ($applianceType === 'fridge') {  // Heating (0) / Idle (50) / Cooling (100); offline where nothing was recorded
                ensurePowerTables($pdo);
                $points = [];
                $start = strtotime($since);
                $last = $start;
                foreach (array_reverse(fridgeModes($pdo, $devices[0], $period)) as $run) {
                    $from = max($start, strtotime($run['started_at']));
                    if ($points && $from > $last) $points[] = ['t' => $last, 'on' => false, 'brightness' => null, 'online' => false];
                    $points[] = ['t' => $from, 'on' => true, 'brightness' => ['heating' => 0, 'idle' => 50, 'cooling' => 100][$run['mode']], 'online' => true];
                    $last = $run['ended_at'] !== null ? strtotime($run['ended_at']) : $period['end'];
                }
                if ($points && $last < $period['end'] - 60) $points[] = ['t' => $last, 'on' => false, 'brightness' => null, 'online' => false];
                $first = $pdo->prepare("SELECT UNIX_TIMESTAMP(MIN(started_at)) FROM appliance_modes WHERE device = ?");
                $first->execute([$devices[0]]);
                return sendSuccessResponse($response, ['points' => $within($points), 'dimmable' => false, 'mode' => 'fridge',
                    'since' => $start, 'recorded_since' => $first->fetchColumn() ?: null]);
            }
            if ($applianceType === 'dehumidifier') {
                // Off / Fan / Drying: its runs (the fan going) and its drying stretches (the compressor), as a level
                // (brightness 50 = fan, 100 = drying)
                ensurePowerTables($pdo);
                $changes = [];  // [time, which, on]
                foreach (['appliance_cycles' => 'fan', 'appliance_drying' => 'dry'] as $table => $which) {
                    $stmt = $pdo->prepare("SELECT started_at, ended_at FROM $table WHERE device = ? AND (ended_at IS NULL OR ended_at >= ?)");
                    $stmt->execute([$devices[0], $since]);
                    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $run) {
                        $changes[] = [max(strtotime($run['started_at']), strtotime($since)), $which, true];
                        if ($run['ended_at'] !== null) $changes[] = [strtotime($run['ended_at']), $which, false];
                    }
                }
                usort($changes, fn($x, $y) => [$x[0], $x[2]] <=> [$y[0], $y[2]]);  // an end before a start at the same second
                $points = [['t' => strtotime($since), 'on' => false, 'brightness' => null, 'online' => true]];
                $on = ['fan' => false, 'dry' => false];
                foreach ($changes as [$t, $which, $state]) {
                    $on[$which] = $state;
                    $level = $on['dry'] ? 100 : ($on['fan'] ? 50 : 0);
                    $point = ['t' => $t, 'on' => $level > 0, 'brightness' => $level ?: null, 'online' => true];
                    if (end($points)['t'] === $t) array_pop($points);
                    if (end($points) && end($points)['brightness'] === $point['brightness']) continue;
                    $points[] = $point;
                }
                return sendSuccessResponse($response, ['points' => $within($points), 'dimmable' => false, 'mode' => 'dehumidifier',
                    'since' => strtotime($since), 'recorded_since' => null]);
            }
            if (in_array($applianceType, ['washer', 'dryer', 'other', 'pump'], true)) {
                ensurePowerTables($pdo);
                $stmt = $pdo->prepare("SELECT started_at, ended_at FROM appliance_cycles
                                       WHERE device = ? AND (ended_at IS NULL OR ended_at >= ?) ORDER BY started_at");
                $stmt->execute([$devices[0], $since]);
                $points = [['t' => strtotime($since), 'on' => false, 'brightness' => null, 'online' => true]];
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cycle) {
                    // a load already going when the period began counts from its start (sorting keeps it after the first point)
                    $points[] = ['t' => max(strtotime($cycle['started_at']), strtotime($since)), 'on' => true, 'brightness' => null, 'online' => true];
                    if ($cycle['ended_at'] !== null) {
                        $points[] = ['t' => strtotime($cycle['ended_at']), 'on' => false, 'brightness' => null, 'online' => true];
                    }
                }
                usort($points, fn($x, $y) => $x['t'] <=> $y['t']);
                return sendSuccessResponse($response, ['points' => $within($points), 'dimmable' => false, 'mode' => 'running',
                    'since' => strtotime($since), 'recorded_since' => null]);
            }
        }
        $before = $pdo->prepare("SELECT changed_at, power_state, brightness, online FROM device_state_log
                                 WHERE device = ? AND changed_at < ? ORDER BY changed_at DESC, id DESC LIMIT 1");
        $during = $pdo->prepare("SELECT changed_at, power_state, brightness, online FROM device_state_log
                                 WHERE device = ? AND changed_at >= ? AND changed_at < ? ORDER BY changed_at, id");
        $events = [];  // [time, member index, order, state]
        foreach ($devices as $i => $device) {
            $before->execute([$device, $since]);
            $during->execute([$device, $since, $period['to']]);
            foreach (array_merge($before->fetchAll(PDO::FETCH_ASSOC), $during->fetchAll(PDO::FETCH_ASSOC)) as $n => $r) {
                $events[] = [strtotime($r['changed_at']), $i, $n, [
                    'on' => $r['power_state'] === 'on',
                    'brightness' => $r['brightness'] !== null ? (int)$r['brightness'] : null,
                    'online' => (bool)$r['online']
                ]];
            }
        }
        usort($events, fn($x, $y) => [$x[0], $x[1], $x[2]] <=> [$y[0], $y[1], $y[2]]);
        // Walk the changes in time order, keeping each member's latest state, and note the combined state each time
        // it changes (changes at the same second count as one)
        $points = [];
        $states = [];
        foreach ($events as $k => [$t, $i, , $state]) {
            $states[$i] = $state;
            if (isset($events[$k + 1]) && $events[$k + 1][0] === $t) continue;
            $online = array_filter($states, fn($m) => $m['online']);
            $lit = array_filter($online, fn($m) => $m['on']);
            $levels = array_filter(array_column($lit, 'brightness'), fn($b) => $b !== null);
            $point = [
                't' => $t,
                'on' => (bool)$lit,
                'brightness' => $levels ? max($levels) : null,
                'online' => (bool)$online
            ];
            $lastPoint = end($points);
            if ($lastPoint && array_slice($lastPoint, 1) === array_slice($point, 1)) continue;
            $points[] = $point;
        }
        return sendSuccessResponse($response, [
            'points' => $points,
            'dimmable' => $dimmable,
            'since' => strtotime($since),
            'recorded_since' => $pdo->query("SELECT UNIX_TIMESTAMP(MIN(changed_at)) FROM device_state_log")->fetchColumn()
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// The temperature outside for each bar of a usage graph (shared/sensor_history.php outsideTemperatures): hours=1 (every 5
// minutes), days=1 (every hour), 7, 30 or 90 (every day), or a chosen period
$app->get('/outside-temperature', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        $seconds = activityRangeSeconds($params);
        $each = $seconds <= 3600 ? 300 : ($seconds <= 86400 ? 3600 : 86400);
        return sendSuccessResponse($response, ['temps' => outsideTemperatures(getDatabaseConnection($config), historyPeriod($params, $seconds), $each)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Changes whenever a new action is logged (by a person, an automation or a remote press), so the open
// Activity page knows when to reload without fetching the whole list every few seconds
$app->get('/activity-version', function (Request $request, Response $response) use ($config) {
    try {
        $pdo = getDatabaseConnection($config);
        ensureActivityTable($pdo);
        $version = $pdo->query("
            SELECT CONCAT((SELECT COALESCE(MAX(id), 0) FROM activity_log), ':',
                          (SELECT COALESCE(MAX(id), 0) FROM remote_buttons WHERE status = 'executed'))
        ")->fetchColumn();
        return sendSuccessResponse($response, ['version' => $version]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Hide or show a remote in the Remotes list (its buttons keep working either way)
$app->post('/hide-remote', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['remote']);
        $pdo = getDatabaseConnection($config);
        $hidden = json_decode(getSetting($pdo, 'remote_hidden') ?? '[]', true) ?: [];
        $hidden = array_values(array_diff($hidden, [(string)$data['remote']]));
        if (!empty($data['hidden'])) {
            $hidden[] = (string)$data['remote'];
        }
        setSetting($pdo, 'remote_hidden', json_encode($hidden));
        return sendSuccessResponse($response, ['hidden' => $hidden]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// A button's actions, in order (mapping: the first, for older callers)
$app->get('/remote-mapping', function (Request $request, Response $response) use ($config) {
    try {
        validateRequiredParams($request->getQueryParams(), ['remote', 'button']);

        $pdo = getDatabaseConnection($config);
        ensureRemoteActionSchema($pdo);
        $stmt = $pdo->prepare("
            SELECT * FROM remote_button_mappings
            WHERE remote_name = ? AND button_number = ? AND mapped = 1
            ORDER BY position
        ");
        $stmt->execute([
            $request->getQueryParams()['remote'],
            $request->getQueryParams()['button']
        ]);

        $mappings = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return sendSuccessResponse($response, ['mapping' => $mappings[0] ?? false, 'mappings' => $mappings]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Check one action from the button picker; returns it ready to store
function validateRemoteAction($action) {
    foreach (['target_type', 'target_id', 'command_name'] as $field) {
        if (empty($action[$field])) {
            throw new Exception("Each action needs a $field");
        }
    }
    if (!in_array($action['target_type'], ['device', 'group', 'scene'], true)) {
        throw new Exception('Invalid target type');
    }
    if ($action['target_type'] === 'scene') {  // starting it is all a button does with one
        return ['target_type' => 'scene', 'target_id' => (string)(int)$action['target_id'], 'command_name' => 'scene',
                'command_value' => null, 'toggle_states' => null];
    }
    $value = $action['command_value'] ?? null;
    $states = null;
    switch ($action['command_name']) {
        case 'toggle':
            $states = array_values(array_intersect(['off', 'on', 'low', 'medium', 'high'], (array)($action['toggle_states'] ?? [])));
            if (!$states) {
                throw new Exception('A toggle needs at least one state');
            }
            $value = null;
            break;
        case 'turn':
            if (!in_array($value, ['on', 'off'], true)) {
                throw new Exception('On/Off must be on or off');
            }
            break;
        case 'brightness':
            // A preset (looked up in the device's settings at each press) or a fixed 1-100%
            $value = strtolower(trim((string)$value));
            if (ctype_digit($value) && (int)$value >= 1 && (int)$value <= 100) {
                $value = (string)(int)$value;
            } elseif (!in_array($value, ['low', 'medium', 'high'], true)) {
                throw new Exception('Brightness must be Low, Medium, High or a percentage from 1 to 100');
            }
            break;
        default:
            throw new Exception('Invalid command type');
    }
    return [
        'target_type' => $action['target_type'],
        'target_id' => (string)$action['target_id'],
        'command_name' => $action['command_name'],
        'command_value' => $value,
        'toggle_states' => $states !== null ? json_encode($states) : null
    ];
}

// Save a button's actions: `actions` (a list, run in order) replaces whatever the button had.
// A single action in the old top-level fields still works.
$app->post('/update-remote-mapping', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['remote_name', 'button_number']);
        $actions = $data['actions'] ?? [$data];
        if (!is_array($actions) || !$actions) {
            throw new Exception('Add at least one action');
        }
        if (count($actions) > 10) {
            throw new Exception('A button can have up to 10 actions');
        }
        $actions = array_map('validateRemoteAction', array_values($actions));

        $pdo = getDatabaseConnection($config);
        ensureRemoteActionSchema($pdo);
        foreach ($actions as $action) if ($action['target_type'] === 'scene') sceneExists($pdo, 'scenes', $action['target_id']);
        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM remote_button_mappings WHERE remote_name = ? AND button_number = ?")
                ->execute([$data['remote_name'], $data['button_number']]);
            $insert = $pdo->prepare("
                INSERT INTO remote_button_mappings
                (remote_name, button_number, position, target_type, target_id, command_name, command_value, toggle_states, mapped)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
            ");
            foreach ($actions as $position => $action) {
                $insert->execute([
                    $data['remote_name'], $data['button_number'], $position, $action['target_type'], $action['target_id'],
                    $action['command_name'], $action['command_value'], $action['toggle_states']
                ]);
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        return sendSuccessResponse($response, ['message' => 'Mapping updated successfully', 'actions' => count($actions)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Copy every button action from one remote to another of the same kind, replacing the target's own.
// Govee remote names start with their model (GV5125...), which must match; the screen only offers Hue
// remotes of the same product.
$app->post('/copy-remote-mappings', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['from', 'to']);
        $from = (string)$data['from'];
        $to = (string)$data['to'];
        if ($from === $to) {
            throw new Exception('Pick a different remote to copy from');
        }
        $goveeModel = fn($name) => preg_match('/^GV(\d{4})/', $name, $m) ? $m[1] : null;
        if ($goveeModel($from) !== $goveeModel($to)) {
            throw new Exception('Settings can only be copied between remotes of the same kind');
        }

        $pdo = getDatabaseConnection($config);
        ensureRemoteActionSchema($pdo);
        $stmt = $pdo->prepare("
            SELECT button_number, position, target_type, target_id, command_name, command_value, toggle_states
            FROM remote_button_mappings
            WHERE remote_name = ? AND mapped = 1 AND target_id IS NOT NULL
            ORDER BY button_number, position
        ");
        $stmt->execute([$from]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            throw new Exception('That remote has no actions to copy');
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM remote_button_mappings WHERE remote_name = ?")->execute([$to]);
            $insert = $pdo->prepare("
                INSERT INTO remote_button_mappings
                (remote_name, button_number, position, target_type, target_id, command_name, command_value, toggle_states, mapped)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
            ");
            foreach ($rows as $row) {
                $insert->execute([$to, $row['button_number'], $row['position'], $row['target_type'], $row['target_id'],
                    $row['command_name'], $row['command_value'], $row['toggle_states']]);
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }

        $buttons = count(array_unique(array_column($rows, 'button_number')));
        return sendSuccessResponse($response, ['buttons' => $buttons, 'actions' => count($rows)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Remove all of a button's actions; its first row stays as an unmapped button
$app->post('/delete-remote-mapping', function (Request $request, Response $response) use ($config) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['remote_name', 'button_number']);

        $pdo = getDatabaseConnection($config);
        ensureRemoteActionSchema($pdo);
        $pdo->prepare("DELETE FROM remote_button_mappings WHERE remote_name = ? AND button_number = ? AND position > 0")
            ->execute([$data['remote_name'], $data['button_number']]);
        $pdo->prepare("
            UPDATE remote_button_mappings
            SET mapped = 0,
                target_type = NULL,
                target_id = NULL,
                command_name = 'toggle',
                command_value = NULL,
                toggle_states = NULL
            WHERE remote_name = ? AND button_number = ?
        ")->execute([$data['remote_name'], $data['button_number']]);
        return sendSuccessResponse($response, ['message' => 'Mapping deleted successfully']);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// HomeIO's systemd services and their display names
function homeioServices() {
    return [
        'ble-remote-monitor' => 'Bluetooth Remote Processor',
        'hue-remote-monitor' => 'Hue Remote Listener',
        'zigbee-monitor' => 'Zigbee Listener',
        'zigbee-processor' => 'Zigbee Command Processor',
        'state-synchronizer' => 'Device State Synchronizer',
        'govee-processor' => 'Govee Command Processor',
        'govee-updater' => 'Govee Device Updater',
        'hue-processor' => 'Hue Command Processor',
        'hue-updater' => 'Hue Device Updater',
        'vesync-processor' => 'VeSync Command Processor',
        'vesync-updater' => 'VeSync Device Updater',
        'homeio-kasa' => 'Kasa Plug Reader',
        'kasa-processor' => 'Kasa Command Processor',
        'kasa-updater' => 'Kasa Device Updater',
        'sensi-monitor' => 'Sensi Thermostat Monitor',
        'govee-thermometer' => 'Govee Thermometer Receiver',
        'govee-remote' => 'Govee Remote Receiver',
        'frigate-monitor' => 'Camera Alert Listener',
        'homeio-events' => 'Live Update Hub',
        'homeio-events-ws' => 'Live Update Relay',
        'homeio-ups' => 'UPS Monitor',
        'homeio-lg' => 'LG Air Conditioners',
        'homeio-midea' => 'Midea Air Conditioners',
        'homeio-midea-bridge' => 'Midea Local Bridge'
    ];
}

$app->get('/service-status', function (Request $request, Response $response) {
    try {
        $serviceStatuses = [];
        
        foreach (homeioServices() as $serviceName => $serviceTitle) {
            // Use systemctl to get service status
            exec("systemctl is-active $serviceName.service 2>&1", $output, $returnVar);
            $status = trim(implode('', $output));
            $output = [];

            // When it last started, so a restart visibly resets "Running since"
            exec("systemctl show $serviceName.service -p ActiveEnterTimestamp --value 2>&1", $output);
            $since = strtotime(trim(implode('', $output)));
            $output = [];
            
            $serviceStatuses[] = [
                'name' => $serviceName,
                'title' => $serviceTitle,
                'status' => $status,
                'since' => $status === 'active' && $since ? $since : null
            ];
        }

        return sendSuccessResponse($response, ['services' => $serviceStatuses]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// What's on the recordings drive (/srv/cameras) and how long each kind is kept, from the hourly
// /usr/local/sbin/homeio-footage-report (deploy/homeio-footage-report): camera folders named as in config.php
function footageReport($config) {
    $report = json_decode(@file_get_contents('/var/lib/homeio-footage/report.json') ?: 'null', true);
    if (!is_array($report)) return null;
    $names = [];
    foreach ($config['cameras'] ?? [] as $camera) {
        if (!empty($camera['id'])) $names[$camera['id']] = $camera['name'] ?? $camera['id'];
        if (!empty($camera['ftp_dir'])) $names[$camera['ftp_dir']] = $camera['name'] ?? $camera['ftp_dir'];
    }
    foreach ($report['kinds'] as &$kind) {
        if (!empty($kind['camera']) && isset($names[$kind['camera']])) {
            $kind['name'] = $names[$kind['camera']] . ($kind['kind'] === 'uploads' ? ' camera uploads' : ' snapshot history');
        }
    }
    unset($kind);
    return $report;
}

// Network Clients (js/network.js): every device the UniFi controller knows and its traffic, from the
// /usr/local/sbin/homeio-unifi-clients summary (every 5 minutes; deploy/homeio-unifi-clients). Admins only (api-proxy.php).
$app->get('/network-clients', function (Request $request, Response $response) use ($config) {
    $report = json_decode(@file_get_contents('/var/lib/homeio-unifi/clients.json') ?: 'null', true);
    if (is_array($report)) {
        // Each client that's a HomeIO device gets its HomeIO name (shared/device_network.php)
        $report['clients'] = linkNetworkClients(getDatabaseConnection($config), $config, $report['clients']);
    }
    return sendSuccessResponse($response, ['report' => is_array($report) ? $report : null]);
});

// Internet Threats (js/threats.js): the gateway's threat detection alerts (shared/threats.php). Admins only (api-proxy.php).
// ?start= and end=: the web requests of that period (the alerts are all sent; the page picks)
$app->get('/internet-threats', function (Request $request, Response $response) {
    try {
        $period = historyPeriod($request->getQueryParams(), 86400);
        return sendSuccessResponse($response, ['report' => threatReport(), 'web' => webProbeReport($period['chosen'] ? $period : null)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Server page > Certificates (js/server.js): each HTTPS certificate as served now (shared/certs.php)
// Network > Threats > Blocked addresses (shared/ip_guard.php, homeio-autoban): GET the blocks, history and allowlist;
// POST {action: block|unblock|allow|unallow, ip, note}; blocks are permanent until unblocked
$app->get('/ip-blocks', function (Request $request, Response $response) {
    try {
        return sendSuccessResponse($response, ['state' => ipGuardState()]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/ip-blocks', function (Request $request, Response $response) use ($log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        ipGuardRequest((string)($data['action'] ?? ''), (string)($data['ip'] ?? ''),
            ['note' => (string)($data['note'] ?? ''), 'by' => requestUser($request)]);
        return sendSuccessResponse($response, ['state' => ipGuardState()]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->get('/certificates', function (Request $request, Response $response) {
    return sendSuccessResponse($response, ['certificates' => certificateStatus(), 'warn_days' => CERT_WARN_DAYS]);
});

// A device's connection for its settings: how it's connected and how strong the signal is (shared/device_network.php)
$app->get('/device-connection', function (Request $request, Response $response) use ($config) {
    try {
        validateRequiredParams($request->getQueryParams(), ['device']);
        return sendSuccessResponse($response, ['connection' => deviceConnection(getDatabaseConnection($config), $config,
            $request->getQueryParams()['device'])]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// A device's signal over time (js/signal-history.js, shared/device_signal.php): Wi-Fi in dBm, or Zigbee link quality
$app->get('/device-signal-history', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        validateRequiredParams($params, ['device']);
        $steps = [1 => 60, 24 => 300, 168 => 1800, 720 => 7200, 2160 => 21600, 8760 => 86400];
        $hours = (int)($params['hours'] ?? 24);
        if (!isset($steps[$hours])) throw new Exception('hours must be 1, 24, 168, 720, 2160 or 8760');
        $pdo = getDatabaseConnection($config);
        $kind = deviceConnection($pdo, $config, $params['device'])['signal_kind'] ?? null;
        if (!$kind) throw new Exception('This device has no signal to show');
        return sendSuccessResponse($response, deviceSignalHistory($pdo, $params['device'], $kind, historyPeriod($params, $hours * 3600), $steps[$hours]));
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// The thermostat's Efficiency tab (js/efficiency.js, shared/efficiency.php): each day's heating or cooling against the weather
$app->get('/thermostat-efficiency', function (Request $request, Response $response) use ($config) {
    try {
        $params = $request->getQueryParams();
        validateRequiredParams($params, ['id']);
        $hours = (int)($params['hours'] ?? 2160);
        if (!in_array($hours, [168, 720, 2160, 8760], true)) throw new Exception('hours must be 168, 720, 2160 or 8760');
        $mode = ($params['mode'] ?? 'heat') === 'cool' ? 'cool' : 'heat';
        return sendSuccessResponse($response, efficiencyReport(getDatabaseConnection($config), (string)$params['id'], $mode, historyPeriod($params, $hours * 3600)));
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Its cost settings: {furnace_btu: input an hour, gas_price: $ per Ccf, ... (shared/efficiency.php EFFICIENCY_DEFAULTS)}
$app->post('/efficiency-settings', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        return sendSuccessResponse($response, ['settings' => saveEfficiencySettings(getDatabaseConnection($config), $data)]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Devices > Table view (js/ui.js): for every device, its connection (as in its settings) and what it draws now
$app->get('/device-details', function (Request $request, Response $response) use ($config) {
    try {
        $pdo = getDatabaseConnection($config);
        ensurePowerTables($pdo);
        $out = [];
        foreach ($pdo->query("SELECT device, brand, model, supportCmds, online, power, power_updated > NOW() - INTERVAL 2 MINUTE AS fresh
                              FROM devices")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['device']] = [
                'connection' => deviceConnection($pdo, $config, $row['device']),
                'watts' => $row['online'] && $row['fresh'] && $row['power'] !== null && deviceMeasuresPower($row) ? round((float)$row['power'], 1) : null,
            ];
        }
        return sendSuccessResponse($response, ['devices' => (object)$out]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Zigbee Map (js/zigbee-map.js, shared/zigbee_map.php): GET the last scan; POST to scan now (some seconds)
$app->get('/zigbee-map', function (Request $request, Response $response) use ($config) {
    try {
        return sendSuccessResponse($response, ['map' => lastZigbeeMap(getDatabaseConnection($config))]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/zigbee-map-scan', function (Request $request, Response $response) use ($config, $log) {
    try {
        set_time_limit(ZIGBEE_MAP_TIMEOUT + 30);
        return sendSuccessResponse($response, ['map' => scanZigbeeMap(getDatabaseConnection($config))]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Camera Settings > Recordings drive (js/cameras.js)
$app->get('/footage-report', function (Request $request, Response $response) use ($config) {
    return sendSuccessResponse($response, ['report' => footageReport($config)]);
});

// Fuel use (shared/fuel.php; Device settings > Fuel, js/fuel.js): a fuel-burning device's refills and what it costs to run
$app->get('/fuel', function (Request $request, Response $response) use ($config, $log) {
    try {
        validateRequiredParams($request->getQueryParams(), ['device']);
        return sendSuccessResponse($response, fuelSummary(getDatabaseConnection($config), (string)$request->getQueryParams()['device']));
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->post('/fuel-settings', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        validateRequiredParams($data, ['device']);
        $pdo = getDatabaseConnection($config);
        saveFuelSettings($pdo, (string)$data['device'], !empty($data['enabled']), $data);
        return sendSuccessResponse($response, fuelSummary($pdo, (string)$data['device']));
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->post('/fuel-fill', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        validateRequiredParams($data, ['device', 'amount']);
        $pdo = getDatabaseConnection($config);
        addFuelFill($pdo, (string)$data['device'], $data, requestUser($request));
        return sendSuccessResponse($response, fuelSummary($pdo, (string)$data['device']));
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->post('/fuel-fill-delete', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        validateRequiredParams($data, ['id']);
        $pdo = getDatabaseConnection($config);
        $device = deleteFuelFill($pdo, (int)$data['id']);
        return sendSuccessResponse($response, fuelSummary($pdo, $device));
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Links to other management pages on this server, for the Services page (admin only via api-proxy). Each goes through
// the HomeIO admin gate (admin-gate.php, frigate-sso.php; auth.php): a fresh second factor, then Apache lets them in
$app->get('/admin-links', function (Request $request, Response $response) use ($config) {
    $links = [];
    if (!empty($config['zigbee2mqtt_url'])) {
        $links[] = ['title' => 'Zigbee2MQTT', 'icon' => 'fa-network-wired', 'url' => 'admin-gate.php?to=zigbee',
                    'note' => 'Pair and manage Zigbee devices (home network only, admins with a second factor)'];
    }
    if (!empty($config['frigate_ui_url'])) {
        // frigate-sso.php also signs in to Frigate
        $links[] = ['title' => 'Frigate', 'icon' => 'fa-film', 'url' => 'frigate-sso.php',
                    'note' => 'Camera recordings, events and detection settings, opened signed in (home network only, admins with a second factor)'];
    }
    if (!empty($config['unifi_ui_url'])) {
        // Not behind the admin gate: UniFi's own port, with its own login
        $links[] = ['title' => 'UniFi Network', 'icon' => 'fa-wifi', 'url' => $config['unifi_ui_url'],
                    'note' => 'Router, switch and Wi-Fi (home network only, its own login; the browser warns about its certificate the first time)'];
    }
    if (is_dir('/var/www/html/phpMyAdmin')) {
        $links[] = ['title' => 'phpMyAdmin', 'icon' => 'fa-database', 'url' => 'admin-gate.php?to=phpmyadmin',
                    'note' => 'The HomeIO database (home network only, admins with a second factor; then its own login)'];
    }
    return sendSuccessResponse($response, ['links' => $links]);
});

// CPU, memory, disk and uptime for the server, plus memory and CPU time per HomeIO service.
// Service CPU is cumulative nanoseconds; the page turns it into a percentage between refreshes.
// Configuration > Server (js/server.js, admins): the vulnerability report /usr/local/sbin/homeio-security-scan writes as
// root (CVEs in installed packages, pending updates, PHP library advisories, Docker images), whether a scan or an
// update is running, and the update's output. The scan and the updates run as systemd jobs (sudoers.d/homeio-security).
// The automatic updaters (deploy/server-security, deploy/docker; the Server page's Updates tab): each one's timer (on, next
// run), and what the Docker and PHP-library updaters last did
function serverAutomaticUpdates(callable $active) {
    $next = function ($timer) {
        $when = trim((string)shell_exec('systemctl show -p NextElapseUSecRealtime --value ' . escapeshellarg($timer) . ' 2>/dev/null'));
        return $when !== '' && ($t = strtotime($when)) ? $t : null;
    };
    $tail = function ($file, $lines) {
        return is_readable($file) ? array_slice(file($file, FILE_IGNORE_NEW_LINES) ?: [], -$lines) : [];
    };
    $timer = fn($name) => ['on' => $active($name), 'next' => $next($name)];
    $docker = is_readable('/var/lib/homeio-docker-update/state.json')
        ? json_decode((string)file_get_contents('/var/lib/homeio-docker-update/state.json'), true) : null;
    return [
        'security' => $timer('homeio-apt-upgrade-auto.timer'),
        'weekly' => $timer('homeio-apt-upgrade-weekly.timer'),
        'docker' => $timer('homeio-docker-update.timer') + ['running' => $active('homeio-docker-update.service'),
            'state' => $docker ?: (object)[], 'log' => $tail('/var/lib/homeio-docker-update/update.log', 8)],
        'composer' => $timer('homeio-composer-update.timer') + ['log' => $tail('/var/lib/homeio-composer-update/update.log', 3)],
    ];
}

$app->get('/server-security', function (Request $request, Response $response) use ($config) {
    try {
        $dir = '/var/lib/homeio-security';
        $report = is_file("$dir/report.json") ? json_decode(file_get_contents("$dir/report.json"), true) : null;
        $upgrade = is_file("$dir/upgrade.json") ? json_decode(file_get_contents("$dir/upgrade.json"), true) : null;
        $active = fn($unit) => trim((string)shell_exec('systemctl is-active ' . escapeshellarg($unit) . ' 2>/dev/null')) === 'active'
            || trim((string)shell_exec('systemctl is-active ' . escapeshellarg($unit) . ' 2>/dev/null')) === 'activating';
        $log = null;
        if ($upgrade && is_file("$dir/upgrade.log")) {
            $lines = file("$dir/upgrade.log", FILE_IGNORE_NEW_LINES) ?: [];
            $log = implode("\n", array_slice($lines, -80));
        }
        return sendSuccessResponse($response, [
            'report' => $report,
            'scanning' => $active('homeio-security-scan.service'),
            'upgrading' => $active('homeio-apt-upgrade@security.service') || $active('homeio-apt-upgrade@all.service')
                || $active('homeio-apt-upgrade@auto.service') || $active('homeio-apt-upgrade@soaked.service'),  // the automatic ones too
            'auto_security' => $active('homeio-apt-upgrade-auto.timer'),
            'upgrade' => $upgrade,
            'upgrade_log' => $log,
            'automatic' => serverAutomaticUpdates($active),
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Server page > PC specs (admins): the parts, as /usr/local/sbin/homeio-hardware-report found them at boot, and the
// operating system as it is now
$app->get('/server-hardware', function (Request $request, Response $response) {
    try {
        $file = '/var/lib/homeio-hardware/report.json';
        $debian = trim((string)@file_get_contents('/etc/debian_version'));
        preg_match('/^VERSION_CODENAME=(\w+)/m', (string)@file_get_contents('/etc/os-release'), $codename);
        return sendSuccessResponse($response, [
            'hardware' => is_readable($file) ? json_decode((string)file_get_contents($file), true) : null,
            'os' => ['name' => "Debian $debian" . ($codename ? " ($codename[1])" : ''), 'kernel' => php_uname('r')],
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

// Server page > Backups (admins): the nightly backups, their copies here and off-site (shared/backups.php)
$app->get('/server-backups', function (Request $request, Response $response) {
    try {
        return sendSuccessResponse($response, backupStatus());
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/server-security-scan', function (Request $request, Response $response) use ($config, $log) {
    try {
        exec('sudo -n /bin/systemctl start --no-block homeio-security-scan.service 2>&1', $out, $code);
        if ($code !== 0) throw new Exception('Could not start the scan: ' . implode(' ', $out));
        return sendSuccessResponse($response, ['started' => true]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->post('/server-upgrade', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        $mode = $data['mode'] ?? '';
        if (!in_array($mode, ['security', 'all'], true)) throw new Exception('mode must be security or all');
        foreach (['security', 'all', 'auto'] as $running) {  // one at a time: a second press is refused, not queued
            if (in_array(trim((string)shell_exec("systemctl is-active homeio-apt-upgrade@$running.service 2>/dev/null")), ['active', 'activating'], true)) {
                throw new Exception('Updates are already being installed');
            }
        }
        exec('sudo -n /bin/systemctl start --no-block ' . escapeshellarg("homeio-apt-upgrade@$mode.service") . ' 2>&1', $out, $code);
        if ($code !== 0) throw new Exception('Could not start the update: ' . implode(' ', $out));
        $log->logInfoMsg("Server updates ($mode) started from the Server page");
        return sendSuccessResponse($response, ['started' => true]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->get('/system-stats', function (Request $request, Response $response) use ($config) {
    try {
        $cpuTimes = function () {
            // Floats: PHP here is 32-bit and these counters outgrow its integers
            $fields = array_map('floatval', array_slice(preg_split('/\s+/', strtok(file_get_contents('/proc/stat'), "\n")), 1));
            $idle = $fields[3] + ($fields[4] ?? 0);  // idle + iowait
            return [array_sum($fields), $idle];
        };
        [$total1, $idle1] = $cpuTimes();
        usleep(300000);
        [$total2, $idle2] = $cpuTimes();
        $cpuPercent = $total2 > $total1 ? round(100 * (1 - ($idle2 - $idle1) / ($total2 - $total1)), 1) : 0;

        $meminfo = [];
        foreach (file('/proc/meminfo') as $line) {
            if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) $meminfo[$m[1]] = (float)$m[2] * 1024;
        }

        $services = [];
        $units = array_map(fn($name) => escapeshellarg("$name.service"), array_keys(homeioServices()));
        exec('systemctl show ' . implode(' ', $units) . ' -p Id -p MemoryCurrent -p CPUUsageNSec 2>/dev/null', $output);
        $unit = [];
        foreach (array_merge($output, ['']) as $line) {
            if ($line === '') {
                if (isset($unit['Id'])) {
                    $services[preg_replace('/\.service$/', '', $unit['Id'])] = [
                        'memory' => is_numeric($unit['MemoryCurrent'] ?? null) ? (float)$unit['MemoryCurrent'] : null,
                        'cpu_nsec' => is_numeric($unit['CPUUsageNSec'] ?? null) ? (float)$unit['CPUUsageNSec'] : null
                    ];
                }
                $unit = [];
            } elseif (strpos($line, '=') !== false) {
                [$key, $value] = explode('=', $line, 2);
                $unit[$key] = $value;
            }
        }

        $load = array_map('floatval', array_slice(explode(' ', file_get_contents('/proc/loadavg')), 0, 3));
        $diskTotal = disk_total_space('/');
        $diskFree = disk_free_space('/');
        // Every drive: the system disk, and the camera recordings drive when it's mounted (its own device)
        $disks = [['name' => 'System disk', 'path' => '/', 'total' => $diskTotal, 'used' => $diskTotal - $diskFree]];
        $recordings = rtrim($config['camera_recordings_path'] ?? '/srv/cameras', '/');
        if (is_dir($recordings) && @stat($recordings)['dev'] !== @stat('/')['dev']) {
            $recTotal = @disk_total_space($recordings);
            $recFree = @disk_free_space($recordings);
            if ($recTotal) {
                $disks[] = ['name' => 'Recordings disk', 'path' => $recordings, 'total' => $recTotal, 'used' => $recTotal - $recFree];
            }
        }

        return sendSuccessResponse($response, [
            'cpu' => [
                'percent' => $cpuPercent,
                'cores' => preg_match_all('/^processor\s/m', file_get_contents('/proc/cpuinfo')),
                'load' => $load
            ],
            'memory' => [
                'total' => $meminfo['MemTotal'] ?? 0,
                'used' => ($meminfo['MemTotal'] ?? 0) - ($meminfo['MemAvailable'] ?? 0),
                'swap_total' => $meminfo['SwapTotal'] ?? 0,
                'swap_used' => ($meminfo['SwapTotal'] ?? 0) - ($meminfo['SwapFree'] ?? 0)
            ],
            'disk' => ['total' => $diskTotal, 'used' => $diskTotal - $diskFree],
            'disks' => $disks,
            'uptime' => (int)floatval(file_get_contents('/proc/uptime')),
            'govee' => goveeUsage(getDatabaseConnection($config)),  // Govee cloud requests today (shared/notify.php)
            'services' => (object)$services,
            'sampled' => microtime(true)
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->get('/service-logs', function (Request $request, Response $response) use ($config) {
    try {
        validateRequiredParams($request->getQueryParams(), ['service']);
        $serviceName = $request->getQueryParams()['service'];
        
        // Whitelist of allowed services
        $allowedServices = [
            'govee-processor', 
            'hue-processor', 
            'vesync-processor',
            'ble-remote-monitor',
            'hue-remote-monitor',
            'zigbee-monitor',
            'zigbee-processor',
            'govee-updater',
            'hue-updater',
            'vesync-updater',
            'state-synchronizer',
            'sensi-monitor',
            'homeio-kasa',
            'kasa-processor',
            'kasa-updater',
            'govee-thermometer',
            'govee-remote',
            'frigate-monitor',
            'homeio-events',
            'homeio-events-ws',
            'homeio-ups',
            'homeio-lg',
            'homeio-midea',
            'homeio-midea-bridge'
        ];

        // Validate service name
        if (!in_array($serviceName, $allowedServices)) {
            throw new Exception('Invalid service name');
        }
        
        // Use journalctl to fetch the logs
        $command = "journalctl -u $serviceName.service -n 100 --no-pager -r";
        exec($command, $output, $returnVar);
        
        if ($returnVar !== 0) {
            throw new Exception("Failed to fetch logs for $serviceName");
        }
        
        return sendSuccessResponse($response, [
            'logs' => $output
        ]);
        
    } catch (Exception $e) {
        return sendErrorResponse($response, $e);
    }
});

$app->post('/control-service', function (Request $request, Response $response) use ($log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['service', 'action']);

        // Whitelist of allowed services
        $allowedServices = [
            'govee-processor', 
            'hue-processor', 
            'vesync-processor',
            'ble-remote-monitor',
            'hue-remote-monitor',
            'zigbee-monitor',
            'zigbee-processor',
            'govee-updater',
            'hue-updater',
            'vesync-updater',
            'state-synchronizer',
            'sensi-monitor',
            'homeio-kasa',
            'kasa-processor',
            'kasa-updater',
            'govee-thermometer',
            'govee-remote',
            'frigate-monitor',
            'homeio-events',
            'homeio-events-ws',
            'homeio-ups',
            'homeio-lg',
            'homeio-midea',
            'homeio-midea-bridge'
        ];

        // Validate service name
        $serviceName = $data['service'];
        if (!in_array($serviceName, $allowedServices)) {
            throw new Exception('Invalid service name');
        }

        // Validate action
        $action = $data['action'];
        if (!in_array($action, ['start', 'stop', 'restart'])) {
            throw new Exception('Invalid action');
        }

        // Construct systemctl command
        $fullServiceName = $serviceName . '.service';
        
        // Use exec with escapeshellcmd to prevent command injection
        $output = [];
        $returnVar = null;
        $command = escapeshellcmd("sudo systemctl $action $fullServiceName");
        exec($command, $output, $returnVar);

        // Check if the command was successful
        if ($returnVar !== 0) {
            throw new Exception("Failed to $action service: " . implode("\n", $output));
        }

        // Give a short pause to allow service state to update
        sleep(1);

        // Verify the new service status
        exec("systemctl is-active $fullServiceName 2>&1", $statusOutput, $statusReturnVar);
        $status = trim(implode('', $statusOutput));

        return sendSuccessResponse($response, [
            'message' => ucfirst($action) . ' command sent successfully',
            'status' => $status
        ]);

    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Reboot the Linux host (admin only via api-proxy). The reboot is delayed
// a few seconds so this response reaches the browser first.
$app->post('/reboot-host', function (Request $request, Response $response) use ($log) {
    try {
        $log->logInfoMsg("Host reboot requested");
        exec('(sleep 3; sudo -n /bin/systemctl reboot) > /dev/null 2>&1 &', $output, $returnVar);
        if ($returnVar !== 0) {
            throw new Exception('Failed to schedule reboot');
        }
        return sendSuccessResponse($response, ['message' => 'Server is restarting']);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Login attempt history for the last N days (admin only via api-proxy)
$app->get('/login-history', function (Request $request, Response $response) use ($config, $log) {
    try {
        $days = (int)($request->getQueryParams()['days'] ?? 7);
        $days = max(1, min(90, $days));
        $pdo = getDatabaseConnection($config);
        // The screenshot login's successful logins (one per screenshot) are left out; its failures still show
        $skip = " AND NOT (username = ? AND result = 'success')";
        $period = historyPeriod($request->getQueryParams(), $days * 86400);
        $args = [$period['from'], $period['to'], $config['screenshot_user']['username'] ?? ''];

        $stmt = $pdo->prepare("
            SELECT result, COUNT(*) AS count
            FROM login_history
            WHERE attempted_at >= ? AND attempted_at < ?$skip
            GROUP BY result
        ");
        $stmt->execute($args);
        $summary = ['success' => 0, 'bad_password' => 0, 'unknown_user' => 0, 'blocked' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $summary[$row['result']] = (int)$row['count'];
        }

        $stmt = $pdo->prepare("
            SELECT COUNT(DISTINCT ip_address)
            FROM login_history
            WHERE attempted_at >= ? AND attempted_at < ?$skip
        ");
        $stmt->execute($args);
        $summary['unique_ips'] = (int)$stmt->fetchColumn();

        // IPs with failed or blocked attempts, worst first
        $stmt = $pdo->prepare("
            SELECT ip_address,
                   SUM(result <> 'success') AS failures,
                   SUM(result = 'success') AS successes,
                   MAX(attempted_at) AS last_seen,
                   SUBSTRING(GROUP_CONCAT(DISTINCT username ORDER BY username SEPARATOR ', '), 1, 200) AS usernames
            FROM login_history
            WHERE attempted_at >= ? AND attempted_at < ?$skip
            GROUP BY ip_address
            HAVING failures > 0
            ORDER BY failures DESC, last_seen DESC
            LIMIT 15
        ");
        $stmt->execute($args);
        $topIps = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("
            SELECT attempted_at, username, ip_address, result, user_agent
            FROM login_history
            WHERE attempted_at >= ? AND attempted_at < ?$skip
            ORDER BY attempted_at DESC, id DESC
            LIMIT 500
        ");
        $stmt->execute($args);
        $attempts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return sendSuccessResponse($response, [
            'days' => $days,
            'summary' => $summary,
            'top_ips' => $topIps,
            'attempts' => $attempts
        ]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Get all users
$app->get('/users', function (Request $request, Response $response) use ($config, $log) {
    try {
        $pdo = getDatabaseConnection($config);
        $stmt = $pdo->query("
            SELECT id, username, is_admin, rooms, cameras, hidden_pages, temp_unit, room_order, totp_enabled, created_at, last_login,
                   disabled_at, disabled_reason
            FROM users
            ORDER BY username
        ");
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as &$user) {
            $rooms = json_decode((string)$user['rooms'], true);
            $user['rooms'] = is_array($rooms) ? array_map('intval', $rooms) : null;  // null = every room
            $cameras = json_decode((string)$user['cameras'], true);
            $user['cameras'] = is_array($cameras) ? array_map('strval', $cameras) : null;  // null = their rooms' cameras
            $user['temp_unit'] = $user['temp_unit'] === 'C' ? 'C' : 'F';
            $order = json_decode((string)$user['room_order'], true);
            $user['room_order'] = is_array($order) ? array_map('intval', $order) : null;  // null: the shared order
            $pages = json_decode((string)$user['hidden_pages'], true);
            $user['hidden_pages'] = is_array($pages) ? $pages : null;  // null: never set; else 'cameras', 'map', 'map-<view>'
        }
        unset($user);

        // The shared room order (rooms.tab_order), for users who have no order of their own (Users > Room order)
        $shared = array_map('intval', $pdo->query("SELECT id FROM rooms ORDER BY tab_order, id")->fetchAll(PDO::FETCH_COLUMN));
        return sendSuccessResponse($response, ['users' => $users, 'shared_room_order' => $shared]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Update or create user
$app->post('/update-user', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        $pdo = getDatabaseConnection($config);
        
        if (isset($data['id']) && $data['id']) {
            // Update existing user
            if ($data['password']) {
                // Update with new password
                $stmt = $pdo->prepare("
                    UPDATE users 
                    SET username = ?, 
                        password = ?, 
                        is_admin = ? 
                    WHERE id = ?
                ");
                
                $password_hash = password_hash($data['password'], PASSWORD_DEFAULT);
                $stmt->execute([
                    $data['username'],
                    $password_hash,
                    $data['is_admin'],
                    $data['id']
                ]);
            } else {
                // Update without changing password
                $stmt = $pdo->prepare("
                    UPDATE users 
                    SET username = ?, 
                        is_admin = ? 
                    WHERE id = ?
                ");
                
                $stmt->execute([
                    $data['username'],
                    $data['is_admin'],
                    $data['id']
                ]);
            }
            
            return sendSuccessResponse($response, ['message' => 'User updated successfully']);
        } else {
            // Create new user
            validateRequiredParams($data, ['username', 'password', 'is_admin']);
            
            $stmt = $pdo->prepare("
                INSERT INTO users (username, password, is_admin, created_at)
                VALUES (?, ?, ?, CURRENT_TIMESTAMP)
            ");
            
            $password_hash = password_hash($data['password'], PASSWORD_DEFAULT);
            $stmt->execute([
                $data['username'],
                $password_hash,
                $data['is_admin']
            ]);
            
            return sendSuccessResponse($response, [
                'message' => 'User created successfully',
                'user_id' => $pdo->lastInsertId()
            ]);
        }
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// The rooms a user sees (shared/room_access.php): {id, rooms: null for every room, or a list of room ids}
$app->post('/user-rooms', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        validateRequiredParams($data, ['id']);
        $pdo = getDatabaseConnection($config);
        $rooms = null;
        if (isset($data['rooms']) && is_array($data['rooms'])) {
            $known = array_map('intval', $pdo->query("SELECT id FROM rooms")->fetchAll(PDO::FETCH_COLUMN));
            $rooms = array_values(array_intersect(array_unique(array_map('intval', $data['rooms'])), $known));
        }
        $pdo->prepare("UPDATE users SET rooms = ? WHERE id = ?")->execute([$rooms === null ? null : json_encode($rooms), (int)$data['id']]);
        $log->logInfoMsg('User ' . (int)$data['id'] . ' rooms: ' . ($rooms === null ? 'all' : json_encode($rooms)));
        return sendSuccessResponse($response, ['rooms' => $rooms]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// The cameras a user may watch: {id, cameras: null for the cameras in their rooms, or a list of camera ids}
$app->post('/user-cameras', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        validateRequiredParams($data, ['id']);
        $pdo = getDatabaseConnection($config);
        $cameras = null;
        if (isset($data['cameras']) && is_array($data['cameras'])) {
            $known = array_map(fn($c) => (string)$c['id'], $config['cameras'] ?? []);
            $cameras = array_values(array_intersect(array_unique(array_map('strval', $data['cameras'])), $known));
        }
        $pdo->prepare("UPDATE users SET cameras = ? WHERE id = ?")->execute([$cameras === null ? null : json_encode($cameras), (int)$data['id']]);
        $log->logInfoMsg('User ' . (int)$data['id'] . ' cameras: ' . ($cameras === null ? 'by rooms' : json_encode($cameras)));
        return sendSuccessResponse($response, ['cameras' => $cameras]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Pages hidden from a user (auth.php authUserHiddenPages): {id, hidden: ['cameras', 'map']}
$app->post('/user-pages', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        validateRequiredParams($data, ['id']);
        $hidden = array_values(array_intersect(['cameras', 'map', 'map-temps', 'map-cameras', 'map-devices'], (array)($data['hidden'] ?? [])));
        // Saved even when empty ([]): for a room-limited user, set-but-empty means "the House Map's Temps view on"
        getDatabaseConnection($config)->prepare("UPDATE users SET hidden_pages = ? WHERE id = ?")
            ->execute([json_encode($hidden), (int)$data['id']]);
        $log->logInfoMsg('User ' . (int)$data['id'] . ' hidden pages: ' . ($hidden ? implode(', ', $hidden) : 'none'));
        return sendSuccessResponse($response, ['hidden_pages' => $hidden]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// The unit a user's temperatures are shown in (js/units.js): {id, unit: 'F' | 'C'}. Settings stay in °F.
$app->post('/user-temp-unit', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        validateRequiredParams($data, ['id']);
        $unit = ($data['unit'] ?? 'F') === 'C' ? 'C' : 'F';
        getDatabaseConnection($config)->prepare("UPDATE users SET temp_unit = ? WHERE id = ?")
            ->execute([$unit === 'C' ? 'C' : null, (int)$data['id']]);
        $log->logInfoMsg('User ' . (int)$data['id'] . " temperatures in °$unit");
        return sendSuccessResponse($response, ['unit' => $unit]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// A user's own room order (auth.php authUserRoomOrder): {id, order: [room ids] or null for the shared order}
$app->post('/user-room-order', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true) ?: [];
        validateRequiredParams($data, ['id']);
        $pdo = getDatabaseConnection($config);
        $order = null;
        if (isset($data['order']) && is_array($data['order'])) {
            $known = array_map('intval', $pdo->query("SELECT id FROM rooms")->fetchAll(PDO::FETCH_COLUMN));
            $order = array_values(array_intersect(array_unique(array_map('intval', $data['order'])), $known));
        }
        $pdo->prepare("UPDATE users SET room_order = ? WHERE id = ?")->execute([$order === null ? null : json_encode($order), (int)$data['id']]);
        return sendSuccessResponse($response, ['order' => $order]);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

// Delete user
$app->post('/delete-user', function (Request $request, Response $response) use ($config, $log) {
    try {
        $data = json_decode($request->getBody()->getContents(), true);
        validateRequiredParams($data, ['id']);
        
        $pdo = getDatabaseConnection($config);
        $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
        $stmt->execute([$data['id']]);
        
        return sendSuccessResponse($response, ['message' => 'User deleted successfully']);
    } catch (Exception $e) {
        return sendErrorResponse($response, $e, $log);
    }
});

$app->run();