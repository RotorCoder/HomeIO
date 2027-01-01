<?php
// Hue remotes run on the Hue Bridge where they can. A Hue remote button whose HomeIO action only touches Hue lights
// is programmed on the bridge itself, so a press works at the bridge's speed (no wait for its once-a-second event
// stream) and even with HomeIO down; HomeIO's own setup (the remote's page) stays the one place it's set.
//
// Can run on the bridge: one action, on a Hue light or a group of only Hue lights, that is
//   a brightness (Low / Medium / High, each light's own preset in HomeIO, or a fixed %) -> recall a scene
//   Off                                                                                  -> all off
//   a toggle between Off and one brightness                                              -> the scene, again for off
// For each target HomeIO keeps a Hue zone ("HomeIO <name>") holding exactly its lights, and the scenes its buttons
// recall there; scenes are kept at the lights' current presets (a preset changed in HomeIO changes the scene).
// Any other HomeIO action on a Hue remote button is left to HomeIO, and the bridge's own action for that press is
// set to do nothing so the press isn't acted on twice. Buttons HomeIO has no action for keep whatever the Hue app set.
//
// syncHueRemotes() does it all and only writes what differs: run after a button, preset or group changes, and hourly.
// hue_sync_buttons notes which presses run on the bridge (the remote runner then leaves them alone).

require_once __DIR__ . '/schema_cache.php';  // ensure*() run once (not every request)
const HUE_SYNC_ZONE_PREFIX = 'HomeIO ';
const HUE_SYNC_HOLD_OFFSET = 10;  // a remote's hold presses are button + 10 (scripts/hue_remote_monitor.php)

function ensureHueSyncTables($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS hue_sync_targets (
        target_key VARCHAR(80) NOT NULL PRIMARY KEY,
        zone_rid VARCHAR(64) NOT NULL,
        scenes TEXT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hue_sync_buttons (
        remote_name VARCHAR(20) NOT NULL,
        button_number INT NOT NULL,
        on_bridge TINYINT(1) NOT NULL DEFAULT 0,
        PRIMARY KEY (remote_name, button_number)
    )");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

function hueSyncRequest($method, $resource, $body = null) {
    global $config;
    $curl = curl_init("https://{$config['hue_bridge_ip']}/clip/v2/resource/$resource");
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_SSL_VERIFYPEER => 0,
        CURLOPT_HTTPHEADER => ['hue-application-key: ' . $config['hue_api_key'], 'Content-Type: application/json']
    ]);
    if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body));
    $response = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $json = json_decode((string)$response, true);
    if ($code < 200 || $code >= 300 || !empty($json['errors'])) {
        throw new Exception("Hue bridge $method $resource: HTTP $code " . json_encode($json['errors'] ?? $response));
    }
    return $json['data'] ?? [];
}

// Whether a press runs on the bridge (for the remote runner)
function hueButtonOnBridge($pdo, $remote, $button) {
    try {
        $stmt = $pdo->prepare("SELECT on_bridge FROM hue_sync_buttons WHERE remote_name = ? AND button_number = ?");
        $stmt->execute([$remote, $button]);
        return (bool)$stmt->fetchColumn();
    } catch (PDOException $e) {
        return false;  // not synced yet
    }
}

// Presses that run on the bridge, as remote => [button => true], for the remote page
function hueButtonsOnBridge($pdo) {
    ensureHueSyncTables($pdo);
    $out = [];
    foreach ($pdo->query("SELECT remote_name, button_number FROM hue_sync_buttons WHERE on_bridge = 1") as $row) {
        $out[$row['remote_name']][(int)$row['button_number']] = true;
    }
    return $out;
}

// What the bridge should do for one HomeIO button's actions: ['target' => key, 'lights' => [...], 'kind' => 'scene' |
// 'off', 'level' => 'high' | '40' ..., 'with_off' => bool], or null when it has to stay with HomeIO
function hueBridgePlan($pdo, $actions, $hueLights) {
    if (count($actions) !== 1) return null;
    $action = $actions[0];
    if ($action['target_type'] === 'scene') return null;  // HomeIO's own scenes
    if ($action['target_type'] === 'group') {
        $stmt = $pdo->prepare("SELECT devices FROM device_groups WHERE id = ?");
        $stmt->execute([$action['target_id']]);
        $lights = array_values(array_map('strval', json_decode($stmt->fetchColumn() ?: '[]', true) ?: []));
    } else {
        $lights = [(string)$action['target_id']];
    }
    if (!$lights || array_diff($lights, array_keys($hueLights))) return null;  // not only Hue lights
    $plan = ['target' => "{$action['target_type']}:{$action['target_id']}", 'lights' => $lights, 'with_off' => false];
    switch ($action['command_name']) {
        case 'brightness':
            return $plan + ['kind' => 'scene', 'level' => (string)$action['command_value']];
        case 'turn':
            return $action['command_value'] === 'off' ? $plan + ['kind' => 'off', 'level' => null] : null;
        case 'toggle':
            $states = json_decode($action['toggle_states'] ?? '[]', true) ?: [];
            $level = array_values(array_diff($states, ['off']));
            if (count($states) === 2 && in_array('off', $states, true) && count($level) === 1 && $level[0] !== 'on') {
                return ['with_off' => true] + $plan + ['kind' => 'scene', 'level' => $level[0]];
            }
            return null;
    }
    return null;
}

// Each light's brightness for a level: its HomeIO preset (low / medium / high) or a fixed %
function hueLevelBrightness($pdo, $light, $level) {
    if (ctype_digit($level)) return max(1, min(100, (int)$level));
    $stmt = $pdo->prepare("SELECT low, medium, high FROM devices WHERE device = ?");
    $stmt->execute([$light]);
    $presets = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return max(1, min(100, (int)($presets[$level] ?? ['low' => 25, 'medium' => 50, 'high' => 100][$level] ?? 100)));
}

function hueSceneName($level) {
    return ctype_digit($level) ? "$level%" : ucfirst($level);
}

function syncHueRemotes($pdo, $log = null) {
    global $config;
    if (empty($config['hue_bridge_ip']) || empty($config['hue_api_key'])) return;
    ensureHueSyncTables($pdo);
    $note = fn($message) => $log ? $log->logInfoMsg("Hue remotes: $message") : null;

    // The bridge as it is now
    $deviceNames = [];
    foreach (hueSyncRequest('GET', 'device') as $device) {
        $deviceNames[$device['id']] = substr($device['metadata']['name'] ?? '', 0, 20);
    }
    $buttonRids = [];  // remote name => [control number => button rid]
    foreach (hueSyncRequest('GET', 'button') as $button) {
        $owner = $button['owner']['rid'] ?? null;
        if ($owner && isset($deviceNames[$owner])) {
            $buttonRids[$deviceNames[$owner]][(int)($button['metadata']['control_id'] ?? 0)] = $button['id'];
        }
    }
    $hueLights = [];
    foreach (hueSyncRequest('GET', 'light') as $light) $hueLights[$light['id']] = true;
    $zones = [];
    foreach (hueSyncRequest('GET', 'zone') as $zone) $zones[$zone['id']] = $zone;
    $scenes = [];
    foreach (hueSyncRequest('GET', 'scene') as $scene) $scenes[$scene['id']] = $scene;
    $behaviors = [];  // remote device rid => behavior instance
    foreach (hueSyncRequest('GET', 'behavior_instance') as $instance) {
        $remoteRid = $instance['configuration']['device']['rid'] ?? null;
        if ($remoteRid && isset($instance['configuration']['buttons'])) $behaviors[$remoteRid] = $instance;
    }

    // Presses programmed on the bridge last time (one whose HomeIO action is gone is cleared below)
    $wasOnBridge = [];
    foreach ($pdo->query("SELECT remote_name, button_number FROM hue_sync_buttons WHERE on_bridge = 1") as $row) {
        $wasOnBridge[$row['remote_name']][(int)$row['button_number']] = true;
    }

    // HomeIO's actions on Hue remote buttons
    $mapped = [];  // remote => [button number => [actions]]
    $stmt = $pdo->query("SELECT * FROM remote_button_mappings WHERE mapped = 1 AND target_id IS NOT NULL ORDER BY position");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($buttonRids[$row['remote_name']])) $mapped[$row['remote_name']][(int)$row['button_number']][] = $row;
    }

    // What runs on the bridge, and the zones and scenes that needs
    $plans = [];   // remote => [button number => plan]
    $needed = [];  // target key => ['lights' => [...], 'levels' => [level => true], 'name' => ...]
    foreach ($mapped as $remote => $buttons) {
        foreach ($buttons as $number => $actions) {
            $plan = hueBridgePlan($pdo, $actions, $hueLights);
            if (!$plan) continue;
            $plans[$remote][$number] = $plan;
            $needed[$plan['target']]['lights'] = $plan['lights'];
            if ($plan['level'] !== null) $needed[$plan['target']]['levels'][$plan['level']] = true;
        }
    }
    // A short press and its hold share where they act on the bridge: a hold on another target stays with HomeIO
    foreach ($plans as $remote => $buttons) {
        foreach ($buttons as $number => $plan) {
            $short = $number > HUE_SYNC_HOLD_OFFSET ? $number - HUE_SYNC_HOLD_OFFSET : $number;
            $hold = $short + HUE_SYNC_HOLD_OFFSET;
            if (isset($buttons[$short], $buttons[$hold]) && $buttons[$short]['target'] !== $buttons[$hold]['target']) {
                unset($plans[$remote][$hold]);
            }
        }
    }

    // Zones and scenes: one zone per target holding exactly its lights, one scene per level at the lights' presets
    $known = [];
    foreach ($pdo->query("SELECT target_key, zone_rid, scenes FROM hue_sync_targets")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $known[$row['target_key']] = ['zone' => $row['zone_rid'], 'scenes' => json_decode($row['scenes'] ?: '{}', true) ?: []];
    }
    $targetScenes = [];  // target key => [level => scene rid], zone in $targetZones
    $targetZones = [];
    foreach ($needed as $key => $need) {
        [$type, $id] = explode(':', $key, 2);
        $stmt = $pdo->prepare($type === 'group' ? "SELECT name FROM device_groups WHERE id = ?"
            : "SELECT COALESCE(NULLIF(preferredName, ''), device_name) FROM devices WHERE device = ?");
        $stmt->execute([$id]);
        $name = mb_substr(HUE_SYNC_ZONE_PREFIX . ($stmt->fetchColumn() ?: $id), 0, 32);
        $children = array_map(fn($rid) => ['rid' => $rid, 'rtype' => 'light'], $need['lights']);
        $zoneRid = $known[$key]['zone'] ?? null;
        if (!$zoneRid || !isset($zones[$zoneRid])) {
            $created = hueSyncRequest('POST', 'zone', ['type' => 'zone', 'children' => $children,
                'metadata' => ['name' => $name, 'archetype' => 'other']]);
            $zoneRid = $created[0]['rid'];
            $note("made zone \"$name\"");
            $known[$key] = ['zone' => $zoneRid, 'scenes' => []];
        } else {
            $have = array_map(fn($child) => $child['rid'], $zones[$zoneRid]['children'] ?? []);
            sort($have);
            $want = $need['lights'];
            sort($want);
            if ($have !== $want || ($zones[$zoneRid]['metadata']['name'] ?? '') !== $name) {
                hueSyncRequest('PUT', "zone/$zoneRid", ['children' => $children, 'metadata' => ['name' => $name]]);
                $note("updated zone \"$name\"");
            }
        }
        $targetZones[$key] = $zoneRid;
        foreach (array_keys($need['levels'] ?? []) as $level) {
            $level = (string)$level;
            $actions = array_map(fn($rid) => ['target' => ['rid' => $rid, 'rtype' => 'light'],
                'action' => ['on' => ['on' => true], 'dimming' => ['brightness' => (float)hueLevelBrightness($pdo, $rid, $level)]]], $need['lights']);
            $sceneRid = $known[$key]['scenes'][$level] ?? null;
            if (!$sceneRid || !isset($scenes[$sceneRid])) {
                $created = hueSyncRequest('POST', 'scene', ['type' => 'scene', 'metadata' => ['name' => hueSceneName($level)],
                    'group' => ['rid' => $zoneRid, 'rtype' => 'zone'], 'actions' => $actions]);
                $sceneRid = $created[0]['rid'];
                $note("made scene " . hueSceneName($level) . " in \"$name\"");
            } else {
                $current = [];
                foreach ($scenes[$sceneRid]['actions'] ?? [] as $act) {
                    $current[$act['target']['rid']] = round((float)($act['action']['dimming']['brightness'] ?? -1));
                }
                $wanted = [];
                foreach ($actions as $act) $wanted[$act['target']['rid']] = round($act['action']['dimming']['brightness']);
                ksort($current);
                ksort($wanted);
                if ($current !== $wanted) {
                    hueSyncRequest('PUT', "scene/$sceneRid", ['actions' => $actions]);
                    $note("set scene " . hueSceneName($level) . " in \"$name\" to the presets");
                }
            }
            $targetScenes[$key][$level] = $sceneRid;
        }
        // Scenes for levels no button uses any more
        foreach ($known[$key]['scenes'] ?? [] as $level => $sceneRid) {
            if (isset($targetScenes[$key][(string)$level]) || !isset($scenes[$sceneRid])) continue;
            try {
                hueSyncRequest('DELETE', "scene/$sceneRid");
            } catch (Exception $e) {
                $note("couldn't remove an unused scene: " . $e->getMessage());
            }
        }
    }

    // Each Hue remote's button setup on the bridge
    $onBridge = [];
    foreach ($buttonRids as $remote => $rids) {
        $remoteRid = array_search($remote, $deviceNames, true);
        $instance = $remoteRid ? ($behaviors[$remoteRid] ?? null) : null;
        if (!$instance) continue;  // set up in the Hue app first (the bridge has no setup to change)
        $configuration = $instance['configuration'];
        $before = json_encode($configuration);
        foreach ($rids as $number => $buttonRid) {
            foreach ([$number, $number + HUE_SYNC_HOLD_OFFSET] as $press) {
                $event = $press > HUE_SYNC_HOLD_OFFSET ? 'on_long_press' : 'on_short_release';
                $plan = $plans[$remote][$press] ?? null;
                $handlers = $configuration['buttons'][$buttonRid] ?? [];
                if ($plan) {
                    $handlers['where'] = [['group' => ['rid' => $targetZones[$plan['target']], 'rtype' => 'zone']]];
                    $handlers[$event] = $plan['kind'] === 'off' ? ['action' => 'all_off'] : ['recall_single_extended' => [
                        'actions' => [['action' => ['recall' => ['rid' => $targetScenes[$plan['target']][$plan['level']], 'rtype' => 'scene']]]],
                        'with_off' => ['enabled' => $plan['with_off']]
                    ]];
                    if ($event === 'on_long_press') unset($handlers['on_repeat']);
                    $onBridge[$remote][$press] = true;
                } elseif (isset($mapped[$remote][$press]) || isset($wasOnBridge[$remote][$press])) {
                    // HomeIO does this press itself (or no longer has an action for it): the bridge leaves it alone
                    $handlers[$event] = ['action' => 'do_nothing'];
                    if ($event === 'on_long_press') unset($handlers['on_repeat']);
                } else {
                    continue;  // no HomeIO action: whatever the Hue app set stays
                }
                if (!isset($handlers['where'])) {
                    $handlers['where'] = $configuration['buttons'][$buttonRid]['where'] ?? [];
                }
                $configuration['buttons'][$buttonRid] = $handlers;
            }
        }
        if (json_encode($configuration) !== $before) {
            hueSyncRequest('PUT', "behavior_instance/{$instance['id']}", ['configuration' => $configuration]);
            $note("programmed $remote");
        }
    }

    // Note what runs on the bridge; let go of zones (and their scenes) no button uses any more
    $pdo->exec("DELETE FROM hue_sync_buttons");
    $insert = $pdo->prepare("INSERT INTO hue_sync_buttons (remote_name, button_number, on_bridge) VALUES (?, ?, 1)");
    foreach ($onBridge as $remote => $presses) {
        foreach (array_keys($presses) as $press) $insert->execute([$remote, $press]);
    }
    $save = $pdo->prepare("REPLACE INTO hue_sync_targets (target_key, zone_rid, scenes) VALUES (?, ?, ?)");
    foreach ($targetZones as $key => $zoneRid) $save->execute([$key, $zoneRid, json_encode((object)($targetScenes[$key] ?? []))]);
    foreach ($known as $key => $old) {
        if (isset($targetZones[$key])) continue;
        try {
            if (isset($zones[$old['zone']])) {
                hueSyncRequest('DELETE', "zone/{$old['zone']}");  // its scenes go with it
                $note("removed zone for $key (no longer used)");
            }
        } catch (Exception $e) {
            $note("couldn't remove zone for $key: " . $e->getMessage());
        }
        $pdo->prepare("DELETE FROM hue_sync_targets WHERE target_key = ?")->execute([$key]);
    }
}

// Sync without letting a bridge problem stop what triggered it (a saved setting, the runner)
function syncHueRemotesQuietly($pdo, $log = null) {
    try {
        syncHueRemotes($pdo, $log);
        return null;
    } catch (Throwable $e) {
        if ($log) $log->logErrorMsg("Hue remotes sync failed: " . $e->getMessage());
        else error_log("HomeIO Hue remotes sync failed: " . $e->getMessage());
        return $e->getMessage();
    }
}
