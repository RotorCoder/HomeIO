<?php
// Changes made to the thermostat outside HomeIO, on its own buttons or in the Sensi app, for the Activity log. Sensi doesn't
// say who changed something, or which of the two it was, so they're worked out from two readings in a row and what HomeIO sent:
//   - the mode or the fan setting changed, and HomeIO didn't ask for it
//   - the temperature changed and its schedule is now on hold: the schedule's own changes never start a hold
//   - a hold ended before its time

require_once __DIR__ . '/activity.php';
const THERMOSTAT_OUTSIDE_NAME = 'Thermostat or Sensi app';
const THERMOSTAT_SENT_SECONDS = 180;  // a change this soon after HomeIO sent the same one is HomeIO's

// before, after: ['mode', 'heat_set', 'cool_set', 'fan_mode', 'hold', and if known 'hold_end' (Unix time), 'scheduling'].
// sent: what HomeIO sent lately, as [name, value] pairs ('setpoint', 'mode', 'fan'; 'resume' is any mode).
// at: when the second reading was taken. Returns activity commands (shared/activity.php describeActivityCommand).
function thermostatOutsideChanges(array $before, array $after, array $sent, $at) {
    foreach (['mode', 'fan_mode', 'hold'] as $key) {
        if (($before[$key] ?? '') === '' || ($after[$key] ?? '') === '') return [];
    }
    $homeio = function ($name, $value = null) use ($sent) {
        foreach ($sent as [$n, $v]) {
            if ($n === 'resume' && $name === 'mode') return true;
            if ($n === $name && ($value === null || (string)$v === (string)$value)) return true;
        }
        return false;
    };
    $changes = [];
    $modeChanged = $before['mode'] !== $after['mode'];
    if ($modeChanged && !$homeio('mode', $after['mode'])) $changes[] = ['name' => 'mode', 'value' => $after['mode']];

    $column = ['heat' => 'heat_set', 'aux' => 'heat_set', 'cool' => 'cool_set'][$after['mode']] ?? null;
    $held = $after['hold'] !== 'off';
    if ($column && isset($before[$column], $after[$column])) {
        $moved = (int)$before[$column] !== (int)$after[$column];
        $byHand = $held ? $moved || $before['hold'] === 'off' : $moved && !$modeChanged && ($after['scheduling'] ?? 'on') === 'off';
        if ($byHand && !$homeio('setpoint', (int)$after[$column])) $changes[] = ['name' => 'setpoint', 'value' => (int)$after[$column]];
    }
    if (!$held && $before['hold'] !== 'off' && !$modeChanged && !$homeio('mode') && array_key_exists('hold_end', $before)
        && (!$before['hold_end'] || $at < $before['hold_end'] - 60)) {
        $changes[] = ['name' => 'resume'];
    }
    if ($before['fan_mode'] !== $after['fan_mode'] && !$homeio('fan', $after['fan_mode'])) $changes[] = ['name' => 'fan', 'value' => $after['fan_mode']];
    return $changes;
}

// The last reading before this one (while it was online), to compare the next with; call it before storing that one
function thermostatLastReading($pdo, $id) {
    $stmt = $pdo->prepare("SELECT mode, heat_set, cool_set, fan_mode, hold FROM sensi_history
                           WHERE thermostat_id = ? AND online = 1 ORDER BY recorded_at DESC, id DESC LIMIT 1");
    $stmt->execute([$id]);
    $reading = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$reading) return null;
    // When a hold was to end is only in the state itself
    $stmt = $pdo->prepare("SELECT state FROM sensi_thermostats WHERE id = ?");
    $stmt->execute([$id]);
    $state = json_decode($stmt->fetchColumn() ?: '', true) ?: [];
    if (($state['hold_mode'] ?? 'off') !== 'off') $reading['hold_end'] = (int)($state['hold_end'] ?? 0);
    return $reading;
}

// Log what was changed outside HomeIO between the last reading and this state from Sensi. Never stops the service.
function logThermostatOutsideChanges($pdo, $id, $name, $before, array $state) {
    try {
        if (!$before || ($state['status'] ?? '') !== 'online') return;
        $stmt = $pdo->prepare("SELECT command FROM command_queue WHERE brand = 'sensi' AND device = ?
                               AND (status = 'pending' OR processed_at >= NOW() - INTERVAL " . THERMOSTAT_SENT_SECONDS . " SECOND)");
        $stmt->execute([$id]);
        $names = ['set_temperature' => ['setpoint', 'target_temp'], 'set_operating_mode' => ['mode', 'value'], 'set_fan_mode' => ['fan', 'value']];
        $sent = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $command) {
            [$event, $data] = (json_decode($command, true) ?: []) + [null, []];
            if (isset($names[$event])) $sent[] = [$names[$event][0], $data[$names[$event][1]] ?? null];
        }
        $after = ['mode' => $state['operating_mode'] ?? '', 'heat_set' => $state['current_heat_temp'] ?? null, 'cool_set' => $state['current_cool_temp'] ?? null,
                  'fan_mode' => $state['fan_mode'] ?? '', 'hold' => $state['hold_mode'] ?? '', 'scheduling' => $state['scheduling'] ?? 'on'];
        foreach (thermostatOutsideChanges($before, $after, $sent, time()) as $command) {
            logActivity($pdo, 'user', THERMOSTAT_OUTSIDE_NAME, 'thermostat', $id, $name, $command);
        }
    } catch (Throwable $e) {
        error_log('HomeIO thermostat changes error: ' . $e->getMessage());
    }
}
