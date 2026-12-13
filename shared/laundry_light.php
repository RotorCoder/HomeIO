<?php
// The Washer & Dryer lights: color lights (settings.laundry_alerts 'lights') that turn red while a finished load
// waits to be emptied, the same "Done" the card shows (js/devices.js applianceCardStatus), and go back to how they
// were once both machines are emptied (or started again). Checked every few seconds by scripts/schedule_runner.php.
//
// What each was before (on/off and color, read from the light as it turns red) and how far along it is are kept in
// settings.laundry_light_state: {lights: {device id: {active, saved: {on, color | kelvin}} or {then_off}}}.
require_once __DIR__ . '/power.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/device_commands.php';
require_once __DIR__ . '/command_wake.php';
require_once __DIR__ . '/govee_lan.php';

const LAUNDRY_LIGHT_COLOR = ['r' => 255, 'g' => 0, 'b' => 0];
const LAUNDRY_DONE_HOURS = 3;          // as js/devices.js APPLIANCE_DONE_HOURS
const LAUNDRY_DONE_SENSED_HOURS = 48;  // as js/devices.js APPLIANCE_DONE_SENSED_HOURS

// The machines ('washer', 'dryer') with a finished load still in them, as their card says "Done"
function laundryLoadsWaiting($pdo) {
    $card = notifySetting($pdo, 'laundry_card');
    $waiting = [];
    $row = $pdo->prepare("SELECT * FROM devices WHERE device = ?");
    $lastCycle = $pdo->prepare("SELECT started_at, ended_at FROM appliance_cycles WHERE device = ? AND ended_at IS NOT NULL
                                ORDER BY id DESC LIMIT 1");
    foreach (['washer', 'dryer'] as $role) {
        if (empty($card[$role])) continue;
        $row->execute([$card[$role]]);
        $device = $row->fetch(PDO::FETCH_ASSOC);
        $settings = $device ? applianceSettings($device) : null;
        if (!$settings || $device['appliance_state'] === 'running') continue;
        $lastCycle->execute([$card[$role]]);
        $last = $lastCycle->fetch(PDO::FETCH_ASSOC);
        if (!$last || applianceUnloaded($pdo, $device, $settings, $last)) continue;
        $sensed = ($settings['type'] === 'dryer' && (float)($device['appliance_door_watts'] ?? 0) > 0)
            || ($settings['type'] === 'washer' && !empty($card['dryer']));
        $hours = $sensed ? LAUNDRY_DONE_SENSED_HOURS : LAUNDRY_DONE_HOURS;
        if (time() - strtotime($last['ended_at']) < $hours * 3600) $waiting[] = $role;
    }
    return $waiting;
}

// A Govee light's on/off and color now: on the LAN if it answers there, otherwise from Govee's cloud. null if unknown.
function laundryLightRead($pdo, $device) {
    global $config;
    $lan = goveeLanDevices($pdo);
    if (isset($lan[$device['device']])) {
        $state = goveeLanStatuses($pdo, [$device['device'] => $lan[$device['device']]])[$device['device']] ?? null;
        if ($state) return ['on' => $state['on'], 'kelvin' => $state['kelvin'] ?: null, 'color' => $state['kelvin'] ? null : $state['color']];
    }
    if (empty($config['govee_api_key'])) return null;
    $curl = curl_init('https://developer-api.govee.com/v1/devices/state?device=' . urlencode($device['device'])
        . '&model=' . urlencode($device['model']));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Govee-API-Key: ' . $config['govee_api_key']]]);
    $body = json_decode(curl_exec($curl) ?: '', true);
    curl_close($curl);
    $state = [];
    foreach ($body['data']['properties'] ?? [] as $property) {
        if (is_array($property)) $state = array_merge($state, $property);
    }
    if (!isset($state['powerState'])) return null;
    $kelvin = (int)($state['colorTem'] ?? $state['colorTemInKelvin'] ?? 0);
    return ['on' => $state['powerState'] === 'on', 'kelvin' => $kelvin ?: null, 'color' => $kelvin ? null : ($state['color'] ?? null)];
}

function laundryLightQueue($pdo, $device, array $command) {
    $pdo->prepare("INSERT INTO command_queue (device, model, command, brand) VALUES (?, ?, ?, ?)")
        ->execute([$device['device'], $device['model'], json_encode($command), $device['brand']]);
    wakeCommandProcessor();
}

function laundryLightName($device) {
    return ($device['preferredName'] ?? '') !== '' ? $device['preferredName'] : $device['device_name'];
}

// Every few seconds: red while a load waits, back to how it was after. Never throws.
function runLaundryLight($pdo, $log) {
    try {
        $state = notifySetting($pdo, 'laundry_light_state');
        if (isset($state['device'])) $state = ['lights' => [$state['device'] => $state]];  // saved when it was one light
        $lights = $state['lights'] ?? [];
        $chosen = laundryAlertSettings($pdo)['lights'];
        // The chosen lights, and any no longer chosen that are still red (they go back first)
        $targets = array_values(array_unique(array_merge($chosen, array_keys($lights))));
        if (!$targets) return;
        $waiting = laundryLoadsWaiting($pdo);
        $before = $lights;
        foreach ($targets as $target) {
            $lights[$target] = laundryLightStep($pdo, $log, $target, $lights[$target] ?? [],
                $waiting && in_array($target, $chosen, true) ? $waiting : []);
            if (!$lights[$target]) unset($lights[$target]);
        }
        if ($lights != $before) notifySaveSetting($pdo, 'laundry_light_state', $lights ? ['lights' => $lights] : []);
    } catch (Throwable $e) {
        $log->logErrorMsg('Laundry light: ' . $e->getMessage());
    }
}

// One light: its state after this check ({active, saved} while red, {then_off} while going back, [] otherwise)
function laundryLightStep($pdo, $log, $target, array $state, array $waiting) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM devices WHERE device = ?");
        $stmt->execute([$target]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$device) return [];
        $name = laundryLightName($device);

        // Put back, step two: switched off again once its color has gone back (a color sent to a light that's off
        // switches it on, so the color goes first)
        if (!empty($state['then_off'])) {
            $pending = $pdo->prepare("SELECT 1 FROM command_queue WHERE device = ? AND status IN ('pending', 'processing') LIMIT 1");
            $pending->execute([$target]);
            if ($pending->fetchColumn()) return $state;
            queueDeviceCommand($pdo, 'device', $target, 'turn', 'off');
            return [];
        }

        $active = !empty($state['active']);
        if ($waiting && !$active) {
            $saved = laundryLightRead($pdo, $device)
                ?? ['on' => $device['powerState'] === 'on', 'kelvin' => null, 'color' => null];
            if (!$saved['on']) queueDeviceCommand($pdo, 'device', $target, 'turn', 'on');
            laundryLightQueue($pdo, $device, ['name' => 'color', 'value' => LAUNDRY_LIGHT_COLOR]);
            $what = implode(' and ', array_map('ucfirst', $waiting));
            logActivity($pdo, 'auto', 'Washer & Dryer', 'device', $target, $name,
                ['name' => 'color', 'value' => LAUNDRY_LIGHT_COLOR, 'label' => 'turned red (' . strtolower($what) . ' done)']);
            $log->logInfoMsg("Laundry light: $name red ($what done)");
            return ['active' => true, 'saved' => $saved];
        }
        if (!$waiting && $active) {
            $saved = $state['saved'] ?? [];
            if (!empty($saved['kelvin'])) {
                laundryLightQueue($pdo, $device, ['name' => 'colorTem', 'value' => (int)$saved['kelvin']]);
            } elseif (!empty($saved['color'])) {
                laundryLightQueue($pdo, $device, ['name' => 'color', 'value' => $saved['color']]);
            }
            logActivity($pdo, 'auto', 'Washer & Dryer', 'device', $target, $name,
                ['name' => 'color', 'value' => $saved['color'] ?? null, 'label' => 'put back (laundry emptied)']);
            $log->logInfoMsg("Laundry light: $name put back");
            // Off before (or switched off since): off again after its color is back
            return empty($saved['on']) || $device['preferredPowerState'] === 'off' ? ['then_off' => true] : [];
        }
        return $state;
    } catch (Throwable $e) {
        $log->logErrorMsg("Laundry light $target: " . $e->getMessage());
        return $state;
    }
}
