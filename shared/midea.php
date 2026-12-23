<?php
// midea.php - Midea-made air conditioners (the Arctic King portable), controlled locally through
// scripts/midea_bridge.py (msmart-ng, 127.0.0.1:47831). scripts/midea_service.php keeps them in devices (brand
// 'midea', supportCmds ["turn","ac"]) and ac_state (shared/lg.php), the same card as the LG units, checking every
// MIDEA_POLL_SECONDS, and runs queued commands as soon as it's woken. Commands as for LG ('turn'; 'ac' {mode?,
// target?, fan?}).
require_once __DIR__ . '/lg.php';

const MIDEA_BRIDGE = '127.0.0.1:47831';
const MIDEA_POLL_SECONDS = 5;  // local: cheap to ask often

function mideaBridge(array $request) {
    $socket = @stream_socket_client('tcp://' . MIDEA_BRIDGE, $errno, $errstr, 3);
    if (!$socket) throw new Exception("Midea bridge not running ($errstr)");
    stream_set_timeout($socket, 20);
    fwrite($socket, json_encode($request) . "\n");
    $line = fgets($socket);
    fclose($socket);
    $reply = json_decode((string)$line, true);
    if (!is_array($reply)) throw new Exception('Midea bridge gave no answer');
    if (empty($reply['ok'])) throw new Exception('Midea: ' . ($reply['error'] ?? 'failed'));
    return $reply;
}

// One unit's state into devices / ac_state; returns whether anything the dashboard shows changed
function mideaStore(PDO $pdo, array $s) {
    lgEnsureTable($pdo);
    $id = 'midea-' . $s['id'];
    $online = !empty($s['online']) ? 1 : 0;
    $stmt = $pdo->prepare("SELECT online, powerState FROM devices WHERE device = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $changed = false;
    if (!$row) {
        $pdo->prepare("INSERT INTO devices (device, brand, model, device_name, controllable, retrievable, supportCmds, online,
                       powerState, preferredPowerState, icon, added) VALUES (?, 'midea', 'Portable AC', ?, 1, 1, '[\"turn\",\"ac\"]', ?, ?, ?, 'fa-snowflake', NOW())")
            ->execute([$id, $s['name'] ?? 'Air conditioner', $online, $s['power'] ?? 'off', $s['power'] ?? 'off']);
        $row = ['online' => $online, 'powerState' => $s['power'] ?? 'off'];
        $changed = true;
    }
    if ($online) {
        $pdo->prepare("UPDATE devices SET online = 1, powerState = ?, preferredPowerState = ? WHERE device = ?")->execute([$s['power'], $s['power'], $id]);
        if (!(int)$row['online'] || $row['powerState'] !== $s['power']) $changed = true;
        $before = $pdo->prepare("SELECT mode, target_f, current_f, fan FROM ac_state WHERE device = ?");
        $before->execute([$id]);
        $old = $before->fetch(PDO::FETCH_ASSOC) ?: [];
        $pdo->prepare("INSERT INTO ac_state (device, mode, target_f, current_f, fan, updated) VALUES (?, ?, ?, ?, ?, NOW())
                       ON DUPLICATE KEY UPDATE mode = VALUES(mode), target_f = VALUES(target_f), current_f = VALUES(current_f),
                       fan = VALUES(fan), updated = NOW()")
            ->execute([$id, $s['mode'], $s['target_f'], $s['current_f'], $s['fan']]);
        foreach (['mode', 'target_f', 'current_f', 'fan'] as $k) if ((string)($old[$k] ?? '') !== (string)$s[$k]) $changed = true;
        if ($s['current_f'] !== null) acSensorReading($pdo, $id, (int)$s['current_f']);
        // Set outside the house's temperature limits (its remote, the app): put back (shared/climate_limits.php)
        $limited = climateLimitAcTarget(climateLimits($pdo), $s['mode'], $s['target_f']);
        if (($s['power'] ?? '') === 'on' && $limited !== null && $limited !== (int)$s['target_f'] && acLimitDue($id)) {
            try {
                mideaBridge(['op' => 'set', 'id' => (string)$s['id'], 'target_f' => $limited]);
                acLimitLog($pdo, $id, $s['target_f'], $limited);
            } catch (Exception $e) {
                error_log("HomeIO: couldn't put {$id} back to {$limited}°: " . $e->getMessage());
            }
        }
    } else {
        $pdo->prepare("UPDATE devices SET online = 0 WHERE device = ?")->execute([$id]);
        if ((int)$row['online']) $changed = true;
    }
    return $changed;
}

function mideaSync(PDO $pdo) {
    $changed = false;
    foreach (mideaBridge(['op' => 'state'])['devices'] ?? [] as $s) $changed = mideaStore($pdo, $s) || $changed;
    return $changed;
}

// Pending commands, in order; returns whether any ran (each one's result is stored straight away)
function mideaProcessCommands(PDO $pdo, $log) {
    $pdo->exec("UPDATE command_queue SET status = 'pending', processed_at = NULL
                WHERE status = 'processing' AND brand = 'midea' AND processed_at < NOW() - INTERVAL 5 MINUTE");
    $rows = $pdo->query("SELECT id, device, command FROM command_queue WHERE status = 'pending' AND brand = 'midea' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $pdo->prepare("UPDATE command_queue SET status = 'processing', processed_at = NOW() WHERE id = ?")->execute([$row['id']]);
        $cmd = json_decode($row['command'], true) ?: [];
        $req = ['op' => 'set', 'id' => preg_replace('/^midea-/', '', $row['device'])];
        if (($cmd['name'] ?? '') === 'turn') $req['power'] = $cmd['value'] === 'on' ? 'on' : 'off';
        elseif (($cmd['name'] ?? '') === 'ac' && is_array($cmd['value'] ?? null)) {
            $v = $cmd['value'];
            if (isset($v['power'])) $req['power'] = $v['power'];
            if (isset($v['mode'])) $req['mode'] = $v['mode'];
            if (isset($v['target'])) $req['target_f'] = (int)$v['target'];
            if (isset($v['fan'])) $req['fan'] = $v['fan'];
        }
        try {
            $reply = mideaBridge($req);
            if (!empty($reply['device'])) mideaStore($pdo, $reply['device']);
            $pdo->prepare("UPDATE command_queue SET status = 'completed', processed_at = NOW(), error_message = NULL WHERE id = ?")->execute([$row['id']]);
        } catch (Exception $e) {
            $pdo->prepare("UPDATE command_queue SET status = 'failed', processed_at = NOW(), error_message = ? WHERE id = ?")
                ->execute([mb_substr($e->getMessage(), 0, 250), $row['id']]);
            $log->logErrorMsg("Midea command for {$row['device']} failed: " . $e->getMessage());
        }
    }
    return (bool)$rows;
}
