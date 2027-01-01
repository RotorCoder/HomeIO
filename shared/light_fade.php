<?php
// light_fade.php - Lights that change slowly: a scene or an automation's step can spread a brightness or an off over some
// time ("Fade over 10 minutes"). Two kinds of light can:
//   Hue             the bridge and the bulb do it, from one command with a duration (api/hue.php)
//   Govee, on the LAN   no fade of its own: the Govee command processor (scripts/command_processor.php) sends its steps,
//                   up to ten a second (goveeFadeTick below). Lights only reached through Govee's cloud don't fade.
//
// A fade is a queued command with "fade": seconds in it. A trigger on command_queue notes it in light_fades, and drops it
// when any other on, off or brightness is queued for that light, whatever queued it: that ends a Govee fade at once (a Hue
// light just does the new command). While a light fades, scripts/state_synchronizer.php leaves its card on where it's going.

require_once __DIR__ . '/schema_cache.php';  // ensure*() run once (not every request)

const LIGHT_FADE_MAX = 3600;       // seconds
const LIGHT_FADE_TICK = 0.1;       // the shortest time between a Govee light's steps
const LIGHT_FADE_GRACE = 5;        // seconds after its end that a fade still counts, for the light to report

function ensureLightFades($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    // started_at and ends_at: Unix time. target_level 0: off. from_level and last_level: a Govee fade under way
    $pdo->exec("CREATE TABLE IF NOT EXISTS light_fades (
        device VARCHAR(255) NOT NULL PRIMARY KEY,
        command_id INT NOT NULL,
        target_level INT NOT NULL,
        started_at DOUBLE NOT NULL,
        ends_at DOUBLE NOT NULL,
        from_level INT NULL,
        last_level INT NULL
    )");
    $pdo->exec("DROP TRIGGER IF EXISTS homeio_light_fade");
    $pdo->exec("CREATE TRIGGER homeio_light_fade AFTER INSERT ON command_queue FOR EACH ROW
        BEGIN
            DECLARE cmd VARCHAR(20) DEFAULT JSON_VALUE(NEW.command, '$.name');
            DECLARE secs DOUBLE DEFAULT JSON_VALUE(NEW.command, '$.fade');
            IF NEW.status = 'pending' AND cmd IN ('turn', 'brightness') THEN
                DELETE FROM light_fades WHERE device = NEW.device;
                IF secs > 0 THEN
                    INSERT INTO light_fades (device, command_id, target_level, started_at, ends_at)
                    VALUES (NEW.device, NEW.id, IF(cmd = 'turn', 0, CAST(JSON_VALUE(NEW.command, '$.value') AS INT)),
                            UNIX_TIMESTAMP(NOW(6)), UNIX_TIMESTAMP(NOW(6)) + secs);
                END IF;
            END IF;
        END");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}

// The lights that can fade, as device => true
function lightsThatFade($pdo) {
    $ids = $pdo->query("SELECT device FROM devices WHERE brand = 'hue' AND supportCmds LIKE '%\"brightness\"%'")->fetchAll(PDO::FETCH_COLUMN);
    try {
        $ids = array_merge($ids, $pdo->query("SELECT d.device FROM devices d JOIN govee_lan l ON l.device = d.device
                                              WHERE d.brand = 'govee' AND d.supportCmds LIKE '%\"brightness\"%'")->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        // no Govee light found on the LAN yet
    }
    return array_fill_keys(array_map('strval', $ids), true);
}

// A fade as it's kept: whole seconds, 0 for none; an exception if it isn't a time a fade can take
function cleanFade($seconds) {
    if ($seconds === null || $seconds === '' || (is_numeric($seconds) && (float)$seconds === 0.0)) return 0;
    if (!is_numeric($seconds) || $seconds < 1 || $seconds > LIGHT_FADE_MAX) throw new Exception('A fade takes 1 second to 1 hour');
    return (int)$seconds;
}

// "5 sec", "10 min", "1 h"
function describeFade($seconds) {
    if ($seconds < 60) return "$seconds sec";
    return $seconds < 3600 ? round($seconds / 60, 1) . ' min' : round($seconds / 3600, 1) . ' h';
}

// The lights on their way to off, as device => true: still lit, but not to be taken for on
function lightsFadingOff($pdo) {
    ensureLightFades($pdo);
    return array_fill_keys($pdo->query("SELECT device FROM light_fades WHERE target_level = 0 AND ends_at > UNIX_TIMESTAMP(NOW(6))")->fetchAll(PDO::FETCH_COLUMN), true);
}

// ---- Govee lights on the LAN (needs shared/govee_lan.php)

// Commands sent without waiting for anything back, from a port of their own: 4002, where replies arrive, stays free
function goveeFadeSend($ip, array $commands) {
    $socket = @stream_socket_client("udp://$ip:" . GOVEE_LAN_CMD_PORT, $errno, $errstr, 1);
    if (!$socket) return;
    foreach ($commands as $i => [$cmd, $data]) {
        if ($i) usleep(30000);  // let each one land before the next
        @fwrite($socket, json_encode(['msg' => ['cmd' => $cmd, 'data' => (object)$data]]));
    }
    fclose($socket);
}

// The level a fade should be at now. Never under 1 on the way: 0 is off, which only its end is.
function fadeLevel($from, $target, $start, $end, $now) {
    $part = $end > $start ? max(0, min(1, ($now - $start) / ($end - $start))) : 1;
    return max(1, (int)round($from + ($target - $from) * $part));
}

// Moves every fading Govee light on. Returns the seconds until the next step is due, or null when none is fading.
function goveeFadeTick($pdo, $log) {
    ensureLightFades($pdo);
    try {
        $fades = $pdo->query("SELECT f.*, l.ip, d.preferredColorTem, d.supportCmds FROM light_fades f
            JOIN devices d ON d.device = f.device AND d.brand = 'govee' JOIN govee_lan l ON l.device = f.device")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return null;  // no Govee light found on the LAN yet
    }
    $wait = null;
    foreach ($fades as $fade) {
        $device = $fade['device'];
        $target = (int)$fade['target_level'];
        $mine = [$device, $fade['command_id']];  // (another command may have replaced it meanwhile)
        $drop = fn() => $pdo->prepare("DELETE FROM light_fades WHERE device = ? AND command_id = ?")->execute($mine);
        // It didn't answer, or didn't end as it should: the plain command, which can also go through the cloud
        $plain = function () use ($pdo, $log, $device, $target, $drop) {
            $drop();
            $log->logInfoMsg("Fade: $device didn't answer on the LAN; sending its end state instead");
            $pdo->prepare("INSERT INTO command_queue (device, model, command, brand) SELECT device, model, ?, brand FROM devices WHERE device = ?")
                ->execute([json_encode($target ? ['name' => 'brightness', 'value' => $target] : ['name' => 'turn', 'value' => 'off']), $device]);
        };
        if ($fade['from_level'] === null) {
            $now = goveeLanStatuses($pdo, [$device => $fade['ip']])[$device] ?? goveeLanStatuses($pdo, [$device => $fade['ip']])[$device] ?? null;
            if (!$now) { $plain(); $wait = 0; continue; }
            $from = $now['on'] ? max(1, $now['brightness']) : 0;
            if (!$from && !$target) { $drop(); continue; }  // off already
            if (!$from) {
                // From off: on at its lowest, with the warmth it's set to come on at
                $commands = [['brightness', ['value' => 1]], ['turn', ['value' => 1]], ['brightness', ['value' => 1]]];
                if ($fade['preferredColorTem'] && in_array('colorTem', json_decode($fade['supportCmds'] ?: '[]', true) ?: [], true)) {
                    $commands[] = ['colorwc', ['color' => ['r' => 0, 'g' => 0, 'b' => 0], 'colorTemInKelvin' => (int)$fade['preferredColorTem']]];
                }
                goveeFadeSend($fade['ip'], $commands);
            }
            $fade['from_level'] = $from;
            $fade['last_level'] = max(1, $from);
            $pdo->prepare("UPDATE light_fades SET from_level = ?, last_level = ? WHERE device = ? AND command_id = ?")->execute([$from, $fade['last_level'], ...$mine]);
            $log->logInfoMsg("Fade: $device from $from% to $target% over " . describeFade((int)round($fade['ends_at'] - $fade['started_at'])));
        }
        $now = microtime(true);
        if ($now >= $fade['ends_at']) {
            $state = goveeLanCommand($pdo, $device, $fade['ip'], [$target ? ['name' => 'brightness', 'value' => $target] : ['name' => 'turn', 'value' => 'off']]);
            if (!$state || $state['on'] !== ($target > 0)) { $plain(); $wait = 0; continue; }
            $pdo->prepare("UPDATE devices SET powerState = ?, brightness = ?, online = 1 WHERE device = ?")
                ->execute([$state['on'] ? 'on' : 'off', $state['brightness'], $device]);
            $drop();
            if (function_exists('homeioPublish')) homeioPublish('homeio/nudge', 'command');  // pages show it now
            $log->logInfoMsg("Fade: $device done");
            continue;
        }
        $level = fadeLevel((int)$fade['from_level'], $target, $fade['started_at'], $fade['ends_at'], $now);
        if ($level !== (int)$fade['last_level']) {
            goveeFadeSend($fade['ip'], [['brightness', ['value' => $level]]]);
            $pdo->prepare("UPDATE light_fades SET last_level = ? WHERE device = ? AND command_id = ?")->execute([$level, ...$mine]);
        }
        $perLevel = ($fade['ends_at'] - $fade['started_at']) / max(1, abs($target - (int)$fade['from_level']));
        $next = max(LIGHT_FADE_TICK, min(1, $perLevel / 2, $fade['ends_at'] - $now));
        $wait = $wait === null ? $next : min($wait, $next);
    }
    return $wait;
}
