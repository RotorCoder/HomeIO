<?php
// scenes.php - Scenes: one button that sets several devices at once ("Movie night": the lamps low, the TV light on), and
// the scene cards their buttons sit on, in any rooms (js/scenes.js; Configuration > Scenes). Automations (shared/schedules.php)
// and remote buttons (scripts/ble_remote_monitor.php) start one with requestScene; the rest is used by the API only.
//
// A scene's actions, as JSON: [{type, id, do, value?, color?, fan?}, ...], one for each device, group or thermostat.
//   off, on             anything that switches
//   brightness          a dimmable light: value in %, color '#rrggbb' (optional; 'on' takes one too) where it has one
//   auto                a plug with thermostat mode: value is the temperature (or humidity) it's set to, or none to leave it
//   cool                an air conditioner: value is its temperature, fan LOW, MID, HIGH or AUTO (each optional)
//   heat, cool          a thermostat: value is its temperature (optional)
// off and brightness can have fade: the seconds the lights that can take over it (shared/light_fade.php)

require_once __DIR__ . '/schema_cache.php';  // ensure*() run once (not every request)

const SCENE_NAME_MAX = 40;
const SCENE_AC_TEMPS = [60, 86];  // as its card's + and - (js/devices.js stepAcTarget)
const SCENE_AC_FANS = ['LOW', 'MID', 'HIGH', 'AUTO'];

function ensureSceneTables($pdo) {
    if (schemaReady(__FUNCTION__, __FILE__)) return;  // already run (shared/schema_cache.php)
    $pdo->exec("CREATE TABLE IF NOT EXISTS scenes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        icon VARCHAR(64) NULL,
        actions TEXT NOT NULL,
        sort_order INT NOT NULL DEFAULT 0
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS scene_cards (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        rooms TEXT NOT NULL,
        scenes TEXT NOT NULL,
        sort_order INT NOT NULL DEFAULT 0
    )");
    $pdo->exec("ALTER TABLE scene_cards ADD COLUMN IF NOT EXISTS hide_name TINYINT(1) NOT NULL DEFAULT 0");  // just its buttons
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// Every scene, in order
function sceneList($pdo) {
    ensureSceneTables($pdo);
    return array_map(fn($row) => ['id' => (int)$row['id'], 'name' => $row['name'], 'icon' => $row['icon'] ?: null,
                                  'actions' => json_decode($row['actions'], true) ?: []],
        $pdo->query("SELECT id, name, icon, actions FROM scenes ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC));
}

function sceneCardList($pdo) {
    ensureSceneTables($pdo);
    return array_map(fn($row) => ['id' => (int)$row['id'], 'name' => $row['name'],
                                  'rooms' => array_map('intval', json_decode($row['rooms'], true) ?: []),
                                  'scenes' => array_map('intval', json_decode($row['scenes'], true) ?: []),
                                  'hide_name' => (bool)$row['hide_name']],
        $pdo->query("SELECT id, name, rooms, scenes, hide_name FROM scene_cards ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC));
}

// What a scene can set, as "type:id" => {type, id, name, icon, kind, ...what it can do, state: how it is now, as an action}.
// kind: switch, light, ac, thermostat or group (a group does what its first device does, as its card)
function sceneTargets($pdo) {
    ensurePowerLock($pdo);
    ensureClimateTable($pdo);
    $climates = [];
    foreach ($pdo->query("SELECT device, auto, mode, low, high FROM plug_climate WHERE enabled = 1")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mode = CLIMATE_MODES[$row['mode']] ?? null;
        if (!$mode || $row['low'] === null || $row['high'] === null) continue;
        $climates[$row['device']] = ['auto' => (bool)$row['auto'], 'value' => (float)($mode['on_when'] === 'low' ? $row['high'] : $row['low']),
                                     'unit' => $mode['measure'] === 'temp' ? '°' : '%'];
    }
    $acs = null;
    $fades = lightsThatFade($pdo);
    $targets = [];
    foreach ($pdo->query("SELECT * FROM devices ORDER BY COALESCE(NULLIF(preferredName, ''), device_name)")->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $can = json_decode($d['supportCmds'] ?: '[]', true) ?: [];
        if (!in_array('turn', $can, true)) continue;
        $ac = null;
        if (in_array('ac', $can, true)) {
            $acs ??= lgAcStates($pdo);
            $ac = $acs[$d['device']] ?? ['mode' => null, 'target_f' => null, 'fan' => null];
        }
        $climate = $d['power_lock'] === null ? ($climates[$d['device']] ?? null) : null;
        $target = ['type' => 'device', 'id' => (string)$d['device'], 'name' => $d['preferredName'] ?: $d['device_name'], 'icon' => $d['icon'] ?: null,
            'kind' => $ac ? 'ac' : (in_array('brightness', $can, true) ? 'light' : 'switch'),
            'dimmable' => !$ac && in_array('brightness', $can, true),
            'color' => $d['brand'] === 'govee' && in_array('color', $can, true),  // Hue's commands don't take one (api/hue.php)
            'fade' => isset($fades[(string)$d['device']]),
            'presets' => [(int)($d['low'] ?? 25), (int)($d['medium'] ?? 50), (int)($d['high'] ?? 100)],
            'auto' => $climate ? ['value' => $climate['value'], 'unit' => $climate['unit']] : null,
            'fans' => $ac ? ($d['brand'] === 'lg' ? ['LOW', 'MID', 'HIGH'] : SCENE_AC_FANS) : null,
            'locked' => $d['power_lock'] ?: null, 'online' => (bool)$d['online']];
        $on = ($d['preferredPowerState'] ?: $d['powerState']) === 'on';
        $level = $d['preferredBrightness'] ?? $d['brightness'];
        if ($climate && $climate['auto']) $state = ['do' => 'auto', 'value' => $climate['value']];
        elseif (!$on) $state = ['do' => 'off'];
        elseif ($ac) $state = ['do' => 'cool'] + array_filter(['value' => $ac['target_f'], 'fan' => $ac['fan']]);
        elseif ($target['dimmable'] && $level) $state = ['do' => 'brightness', 'value' => (int)$level];
        else $state = ['do' => 'on'];
        if ($target['color'] && $on && preg_match('/^#[0-9a-f]{6}$/i', (string)$d['light_color'])) $state['color'] = strtolower($d['light_color']);
        $target['state'] = $state;
        $targets['device:' . $d['device']] = $target;
    }
    foreach ($pdo->query("SELECT id, name, icon, devices FROM device_groups ORDER BY tab_order, name")->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $members = array_values(array_filter(array_map('strval', json_decode($g['devices'] ?: '[]', true) ?: []), fn($id) => isset($targets["device:$id"])));
        if (!$members) continue;
        $first = $targets['device:' . $members[0]];
        $state = $first['state'];
        if (!in_array($state['do'], ['off', 'on', 'brightness'], true)) $state = ['do' => $state['do'] === 'cool' ? 'on' : 'off'];
        $color = count(array_filter($members, fn($id) => $targets["device:$id"]['color'])) > 0;
        if (!$color) unset($state['color']);
        $targets['group:' . $g['id']] = ['type' => 'group', 'id' => (string)$g['id'], 'name' => $g['name'], 'icon' => $g['icon'] ?: $first['icon'],
            'kind' => 'group', 'dimmable' => $first['dimmable'], 'color' => $color, 'presets' => $first['presets'],
            'fade' => (bool)array_filter($members, fn($id) => $targets["device:$id"]['fade']),
            'auto' => null, 'fans' => null, 'locked' => null, 'online' => (bool)array_filter($members, fn($id) => $targets["device:$id"]['online']),
            'members' => $members, 'state' => $state];
    }
    ensureSensiTable($pdo);
    foreach ($pdo->query("SELECT id, name, mode, heat_set, cool_set, online FROM sensi_thermostats ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $mode = $t['mode'] === 'aux' ? 'heat' : $t['mode'];
        $targets['thermostat:' . $t['id']] = ['type' => 'thermostat', 'id' => (string)$t['id'], 'name' => $t['name'] ?: 'Thermostat', 'icon' => 'fa-temperature-half',
            'kind' => 'thermostat', 'dimmable' => false, 'color' => false, 'presets' => null, 'auto' => null, 'fans' => null, 'locked' => null,
            'online' => (bool)$t['online'], 'ranges' => SENSI_SETPOINT_RANGES,
            'state' => in_array($mode, ['heat', 'cool'], true) ? array_filter(['do' => $mode, 'value' => (int)$t["{$mode}_set"]])
                                                               : ['do' => $mode === 'off' ? 'off' : 'other']];  // Sensi's own Auto: no scene sets that
    }
    return $targets;
}

// One action as it's kept, or an exception saying what's wrong with it. $target: from sceneTargets
function cleanSceneAction(array $action, array $target) {
    $do = (string)($action['do'] ?? '');
    $value = $action['value'] ?? null;
    if ($value === '') $value = null;
    $clean = ['type' => $target['type'], 'id' => $target['id'], 'do' => $do];
    $between = function ($low, $high, $unit = '°') use ($value, $target) {
        if (!is_numeric($value) || $value < $low || $value > $high) throw new Exception("{$target['name']} can be set from $low$unit to $high$unit");
        return (int)round($value);
    };
    $allowed = ['off'];
    if ($target['kind'] === 'thermostat') array_push($allowed, 'heat', 'cool');
    elseif ($target['kind'] === 'ac') $allowed[] = 'cool';
    else $allowed[] = 'on';
    if ($target['dimmable']) $allowed[] = 'brightness';
    if ($target['auto']) $allowed[] = 'auto';
    if (!in_array($do, $allowed, true)) throw new Exception("Choose what {$target['name']} should do");

    if ($do === 'brightness') $clean['value'] = $between(1, 100, '%');
    if (!empty($target['fade']) && in_array($do, ['off', 'brightness'], true) && ($fade = cleanFade($action['fade'] ?? 0))) $clean['fade'] = $fade;
    if ($do === 'auto' && $value !== null) $clean['value'] = $target['auto']['unit'] === '%' ? $between(5, 95, '%') : $between(32, 100);
    if (in_array($do, ['heat', 'cool'], true) && $value !== null) {
        $clean['value'] = $between(...($target['kind'] === 'ac' ? SCENE_AC_TEMPS : SENSI_SETPOINT_RANGES[$do]));
    }
    if ($target['kind'] === 'ac' && $do === 'cool' && !empty($action['fan'])) {
        if (!in_array($action['fan'], $target['fans'], true)) throw new Exception("{$target['name']} doesn't have that fan speed");
        $clean['fan'] = $action['fan'];
    }
    if ($target['color'] && in_array($do, ['on', 'brightness'], true) && !empty($action['color'])) {
        if (!preg_match('/^#[0-9a-f]{6}$/i', (string)$action['color'])) throw new Exception('Invalid color');
        $clean['color'] = strtolower($action['color']);
    }
    return $clean;
}

function cleanSceneName($name, $what) {
    $name = trim((string)$name);
    if ($name === '') throw new Exception("Give the $what a name");
    if (mb_strlen($name) > SCENE_NAME_MAX) throw new Exception('Use a name of up to ' . SCENE_NAME_MAX . ' characters');
    return $name;
}

// Add a scene (no id) or change one: {id?, name, icon, actions}. Returns its id.
function saveScene($pdo, array $data) {
    ensureSceneTables($pdo);
    $name = cleanSceneName($data['name'] ?? '', 'scene');
    $icon = (string)($data['icon'] ?? '');
    if ($icon !== '' && !preg_match('/^[a-z0-9 -]{1,64}$/i', $icon)) throw new Exception('Invalid icon');
    if (!is_array($data['actions'] ?? null)) throw new Exception('Invalid devices');
    $targets = sceneTargets($pdo);
    $actions = [];
    foreach ($data['actions'] as $action) {
        if (!is_array($action)) throw new Exception('Invalid devices');
        $key = ($action['type'] ?? '') . ':' . ($action['id'] ?? '');
        if (isset($targets[$key])) $actions[$key] = cleanSceneAction($action, $targets[$key]);  // (a device removed from HomeIO drops out)
    }
    if (!$actions) throw new Exception('Add at least one device');
    $values = [$name, $icon !== '' ? $icon : null, json_encode(array_values($actions))];
    if (!empty($data['id'])) {
        sceneExists($pdo, 'scenes', $data['id']);
        $pdo->prepare("UPDATE scenes SET name = ?, icon = ?, actions = ? WHERE id = ?")->execute([...$values, (int)$data['id']]);
        return (int)$data['id'];
    }
    $pdo->prepare("INSERT INTO scenes (name, icon, actions, sort_order) SELECT ?, ?, ?, COALESCE(MAX(sort_order), 0) + 1 FROM scenes")->execute($values);
    return (int)$pdo->lastInsertId();
}

// Add a scene card (no id) or change one: {id?, name, rooms, scenes, hide_name}, any of them for one that exists. Returns its id.
function saveSceneCard($pdo, array $data) {
    ensureSceneTables($pdo);
    $card = ['name' => '', 'rooms' => [], 'scenes' => [], 'hide_name' => false];
    if (!empty($data['id'])) {
        sceneExists($pdo, 'scene_cards', $data['id']);
        foreach (sceneCardList($pdo) as $saved) if ($saved['id'] === (int)$data['id']) $card = $saved;
    }
    $name = cleanSceneName($data['name'] ?? $card['name'], 'card');
    foreach (['rooms', 'scenes'] as $list) {
        if (!array_key_exists($list, $data)) continue;
        if (!is_array($data[$list])) throw new Exception("Invalid $list");
        $card[$list] = array_values(array_unique(array_map('intval', $data[$list])));
    }
    $known = array_column(sceneList($pdo), 'id');
    $values = [$name, json_encode($card['rooms']), json_encode(array_values(array_intersect($card['scenes'], $known))),
               !empty($data['hide_name'] ?? $card['hide_name']) ? 1 : 0];
    if (!empty($data['id'])) {
        $pdo->prepare("UPDATE scene_cards SET name = ?, rooms = ?, scenes = ?, hide_name = ? WHERE id = ?")->execute([...$values, (int)$data['id']]);
        return (int)$data['id'];
    }
    $pdo->prepare("INSERT INTO scene_cards (name, rooms, scenes, hide_name, sort_order) SELECT ?, ?, ?, ?, COALESCE(MAX(sort_order), 0) + 1 FROM scene_cards")->execute($values);
    return (int)$pdo->lastInsertId();
}

function sceneExists($pdo, $table, $id) {
    $stmt = $pdo->prepare('SELECT 1 FROM ' . ($table === 'scenes' ? 'scenes' : 'scene_cards') . ' WHERE id = ?');
    $stmt->execute([(int)$id]);
    if (!$stmt->fetchColumn()) throw new Exception($table === 'scenes' ? 'That scene no longer exists' : 'That card no longer exists');
}

// kind 'scene' (it also leaves the cards it's on, and its automations and remote button actions go) or 'card' (its scenes stay)
function deleteScene($pdo, $kind, $id) {
    ensureSceneTables($pdo);
    if ($kind === 'card') {
        $pdo->prepare("DELETE FROM scene_cards WHERE id = ?")->execute([(int)$id]);
        return;
    }
    $pdo->prepare("DELETE FROM scenes WHERE id = ?")->execute([(int)$id]);
    ensureScheduleTable($pdo);
    $pdo->prepare("DELETE FROM device_schedules WHERE target_type = 'scene' AND target_id = ?")->execute([(string)(int)$id]);
    ensureRemoteActionSchema($pdo);
    // (a button's first row stays, as one with nothing set: shared/remote_actions.php)
    $pdo->prepare("DELETE FROM remote_button_mappings WHERE target_type = 'scene' AND target_id = ? AND position > 0")->execute([(string)(int)$id]);
    $pdo->prepare("UPDATE remote_button_mappings SET mapped = 0, target_type = NULL, target_id = NULL, command_name = 'toggle', command_value = NULL,
                   toggle_states = NULL WHERE target_type = 'scene' AND target_id = ?")->execute([(string)(int)$id]);
    foreach (sceneCardList($pdo) as $card) {
        if (in_array((int)$id, $card['scenes'], true)) saveSceneCard($pdo, ['id' => $card['id'], 'scenes' => array_diff($card['scenes'], [(int)$id])]);
    }
}

// The order the scenes ('scene') or cards ('card') are listed in
function orderScenes($pdo, $kind, array $ids) {
    ensureSceneTables($pdo);
    $set = $pdo->prepare('UPDATE ' . ($kind === 'card' ? 'scene_cards' : 'scenes') . ' SET sort_order = ? WHERE id = ?');
    foreach (array_values($ids) as $i => $id) $set->execute([$i + 1, (int)$id]);
}

// ---- The cards on the dashboard

// Each card with its scenes' buttons. active: everything the scene sets is that way now
function sceneCards($pdo) {
    $cards = sceneCardList($pdo);
    if (!$cards) return [];
    $scenes = array_column(sceneList($pdo), null, 'id');
    $targets = $scenes ? sceneTargets($pdo) : [];
    $buttons = [];
    foreach ($scenes as $id => $scene) {
        $buttons[$id] = ['id' => $id, 'name' => $scene['name'], 'icon' => $scene['icon'], 'active' => sceneActive($scene['actions'], $targets)];
    }
    foreach ($cards as &$card) {
        $card['scenes'] = array_values(array_filter(array_map(fn($id) => $buttons[$id] ?? null, $card['scenes'])));
    }
    return $cards;
}

function sceneActive(array $actions, array $targets) {
    $checked = 0;
    foreach (sceneSteps($actions, $targets) as [$action, $ids]) {
        foreach ($ids as $key) {
            if (!empty($targets[$key]['locked'])) continue;  // it does what its lock says, whatever the scene
            if (!sceneStateMatches($action, $targets[$key])) return false;
            $checked++;
        }
    }
    return $checked > 0;
}

// Whether one target is the way an action sets it. A group's device that can't dim only has to be on, and one without color any color.
function sceneStateMatches(array $action, array $target) {
    $state = $target['state'];
    $do = $action['do'];
    if ($do === 'brightness' && !$target['dimmable']) $do = 'on';
    if ($do === 'on') {
        if (!in_array($state['do'], ['on', 'brightness', 'cool'], true)) return false;
    } elseif ($state['do'] !== $do) {
        return false;
    }
    if (isset($action['value']) && $do !== 'on' && abs(($state['value'] ?? 0) - $action['value']) > ($do === 'brightness' ? 2 : 0)) return false;
    if (isset($action['fan']) && ($state['fan'] ?? null) !== $action['fan']) return false;
    if (isset($action['color']) && $target['color']) {
        if (!isset($state['color'])) return false;
        $far = 0;
        foreach (sceneRgb($action['color']) as $k => $v) $far += abs($v - sceneRgb($state['color'])[$k]);
        if ($far > 30) return false;  // lights report nearly the color they were sent
    }
    return true;
}

function sceneRgb($hex) {
    return array_combine(['r', 'g', 'b'], array_map('hexdec', str_split(substr($hex, 1), 2)));
}

// The actions as [action, [target keys it sets]], skipping what no longer exists. A device with its own action in the scene
// is left out of its group's: two commands at once could arrive in either order.
function sceneSteps(array $actions, array $targets) {
    $own = [];
    foreach ($actions as $action) if ($action['type'] === 'device') $own['device:' . $action['id']] = true;
    $steps = [];
    foreach ($actions as $action) {
        $key = $action['type'] . ':' . $action['id'];
        if (!isset($targets[$key])) continue;
        $keys = $action['type'] === 'group'
            ? array_values(array_filter(array_map(fn($id) => "device:$id", $targets[$key]['members']), fn($k) => !isset($own[$k])))
            : [$key];
        $steps[] = [$action, $keys];
    }
    return $steps;
}

// ---- Running one

// Sets everything in the scene. What can't be done (a locked device, a heater at its limit) doesn't stop the rest.
// Returns {name, done: how many were set, problems: [what wasn't, and why]}.
// $options, from HomeIO's own scripts (requestScene): source ('Schedule', 'Motion', a remote: what started it, instead of a
// person), quiet (the press is its own Activity entry), off (turn off what the scene turns on; fade: over that many seconds)
function runScene($pdo, $id, $user, $log = null, array $options = []) {
    $scene = array_column(sceneList($pdo), null, 'id')[(int)$id] ?? null;
    if (!$scene) throw new Exception('That scene no longer exists');
    $targets = sceneTargets($pdo);
    $source = mb_substr("Scene: {$scene['name']}", 0, 50);
    $off = !empty($options['off']);
    if ($off) $scene['actions'] = sceneOffActions($scene['actions'], cleanFade($options['fade'] ?? 0));
    if (isset($options['source'])) $user = mb_substr((string)$options['source'], 0, 50);
    if (empty($options['quiet'])) {
        logActivity($pdo, isset($options['source']) ? 'auto' : 'user', $user, 'scene', (string)$scene['id'], $scene['name'],
                    ['name' => 'scene'] + ($off ? ['value' => 'off'] : []));
    }
    $done = 0;
    $problems = [];
    foreach (sceneSteps($scene['actions'], $targets) as [$action, $keys]) {
        $target = $targets[$action['type'] . ':' . $action['id']];
        try {
            if ($action['type'] === 'group') {
                $groupDone = 0;
                foreach ($keys as $key) {
                    try {
                        sceneSetDevice($pdo, $targets[$key], $action, $source, $user, $log);
                        $groupDone++;
                    } catch (Exception $e) {
                        $problems[] = $targets[$key]['name'] . ': ' . $e->getMessage();
                    }
                }
                if ($groupDone) $done++;
                if ($action['do'] === 'off') cancelTimer($pdo, 'group', $action['id']);
            } else {
                if ($action['type'] === 'thermostat') sceneSetThermostat($pdo, $target, $action, $source);
                else sceneSetDevice($pdo, $target, $action, $source, $user, $log);
                $done++;
            }
        } catch (Exception $e) {
            $problems[] = $target['name'] . ': ' . $e->getMessage();
        }
    }
    demoApplyCommands($pdo);  // the demo's fake devices do it at once (shared/demo.php); nothing elsewhere
    return ['name' => $scene['name'], 'done' => $done, 'problems' => $problems];
}

// "Turn off what it turns on": off, for each device and group the scene turns on (a thermostat stays as it is)
function sceneOffActions(array $actions, $fade = 0) {
    return array_values(array_map(fn($a) => ['type' => $a['type'], 'id' => $a['id'], 'do' => 'off'] + ($fade ? ['fade' => $fade] : []),
        array_filter($actions, fn($a) => $a['type'] !== 'thermostat' && $a['do'] !== 'off')));
}

// Start a scene from one of HomeIO's scripts: a signed request to the API, which has everything setting a device needs.
// $options as runScene's. Returns {name, done, problems}; an exception if it couldn't start or set anything.
function requestScene($id, $source, array $options = []) {
    global $config;
    require_once __DIR__ . '/api_sign.php';
    $url = $config['internal_api_url'] . 'run-scene';
    $body = json_encode(['scene' => (int)$id, 'source' => $source] + $options);
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $body, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => apiSignedHeaders('POST', $url, $body, ['Content-Type: application/json'])]);
    $reply = curl_exec($curl);
    $error = curl_error($curl);
    curl_close($curl);
    $result = json_decode((string)$reply, true);
    if (empty($result['success'])) throw new Exception($result['error'] ?? ($error ?: 'HomeIO did not answer'));
    if (!$result['done'] && $result['problems']) throw new Exception(implode('. ', $result['problems']));
    return $result;
}

// For a motion automation: whether everything the scene turns on is on already, at any level (one that only turns things
// off: whether they're all off). Locked devices don't count, nor do thermostats and thermostat mode.
function sceneAlreadySet($pdo, $id) {
    $scene = array_column(sceneList($pdo), null, 'id')[(int)$id] ?? null;
    if (!$scene) return false;
    $devices = [];
    foreach ($pdo->query("SELECT device, power_lock, powerState = 'on' OR preferredPowerState = 'on' AS is_on FROM devices")->fetchAll(PDO::FETCH_ASSOC) as $d) {
        if ($d['power_lock'] === null) $devices["device:{$d['device']}"] = (bool)$d['is_on'];
    }
    foreach (array_keys(lightsFadingOff($pdo)) as $id) if (isset($devices["device:$id"])) $devices["device:$id"] = false;  // on its way off
    $targets = $devices;
    foreach ($pdo->query("SELECT id, devices FROM device_groups")->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $targets["group:{$g['id']}"] = ['members' => array_map('strval', json_decode($g['devices'] ?: '[]', true) ?: [])];
    }
    $on = $off = [];
    foreach (sceneSteps($scene['actions'], $targets) as [$action, $keys]) {
        foreach ($keys as $key) {
            if (!isset($devices[$key]) || $action['do'] === 'auto') continue;
            if ($action['do'] === 'off') $off[] = $devices[$key];
            else $on[] = $devices[$key];
        }
    }
    return $on ? !in_array(false, $on, true) : ($off && !in_array(true, $off, true));
}

// As pressing its card's buttons (api queue-command)
function sceneSetDevice($pdo, array $target, array $action, $source, $user, $log) {
    $id = $target['id'];
    $do = $action['do'];
    if ($do === 'brightness' && !$target['dimmable']) $do = 'on';  // a plain switch in a group of lights
    if ($do === 'off' && in_array($target['locked'], ['locked', 'keep_on'], true)) throw new Exception("it's set to stay on");
    if ($do !== 'off' && $target['locked'] === 'lock_off') throw new Exception("it's locked off");

    if ($do === 'auto') {
        if (isset($action['value']) && (float)$action['value'] !== (float)($target['auto']['value'] ?? 0)) setPlugSetpoint($pdo, $id, $action['value'], $user);
        enterPlugAuto($pdo, $id, 'auto', $source, $log);
        return;
    }
    [$name, $value] = match ($do) {
        'brightness' => ['brightness', (int)$action['value']],
        'cool' => ['ac', ['mode' => 'COOL'] + array_filter(['target' => $action['value'] ?? null, 'fan' => $action['fan'] ?? null])],
        default => ['turn', $do]
    };
    leavePlugAuto($pdo, 'device', $id);
    $fade = !empty($target['fade']) && $name !== 'ac' && $value !== 'on' ? (int)($action['fade'] ?? 0) : 0;
    queueDeviceCommand($pdo, 'device', $id, $name, $value, true, $fade);
    logActivity($pdo, 'auto', $source, 'device', $id, $target['name'], ['name' => $name, 'value' => $value] + ($fade ? ['fade' => $fade] : []));
    if ($do === 'off') cancelTimer($pdo, 'device', $id);
    if (isset($action['color']) && $target['color'] && $do !== 'off') {
        $pdo->prepare("INSERT INTO command_queue (device, model, command, brand) SELECT device, model, ?, brand FROM devices WHERE device = ?")
            ->execute([json_encode(['name' => 'color', 'value' => sceneRgb($action['color'])]), $id]);
        wakeCommandProcessor();
    }
}

function sceneSetThermostat($pdo, array $target, array $action, $source) {
    $switch = $target['state']['do'] !== $action['do'];
    if ($switch) sensiCommand($pdo, $target['id'], 'mode', $action['do'], 'auto', $source);
    // After a change of mode the temperature waits a moment, so the thermostat takes them in order
    if (isset($action['value']) && ($switch || (int)($target['state']['value'] ?? 0) !== $action['value'])) {
        sensiCommand($pdo, $target['id'], 'setpoint', $action['value'], 'auto', $source, $switch ? SENSI_RESUME_DELAY : 0);
    }
}
