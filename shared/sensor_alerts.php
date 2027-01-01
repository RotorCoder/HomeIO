<?php
// sensor_alerts.php - Phone alerts for a sensor's readings (its Alerts tab, js/sensor-alerts.js): a reading below its low
// limit or above its high one for so many minutes without a break, again every so often while it stays there (repeat), then a
// note once it's back within them.
// Any reading a sensor gives can have limits (SENSOR_ALERT_READINGS). The thermostat's own sensor is "thermostat:<id>",
// as elsewhere. Temperatures are kept in °F, like everything stored.
//   settings.sensor_alerts       {sensor: {reading: {low, high, minutes, repeat}}}  (null: no limit on that side; repeat in
//                                minutes, 0: sent once)
//   settings.sensor_alert_state  {sensor: {reading: {side, limit, since, sent, tried, peak, ok_since}}}, times in Unix
//                                seconds; written only by runSensorReadingAlerts
// Checked by the schedule runner, as readings arrive (scripts/schedule_runner.php). Sent to everyone with Sensors ticked
// in Configuration > Notifications. Hidden sensors, and a reading that's hidden (Hide humidity), don't alert.

// unit as written after a number; low_only: too much of it isn't a problem; min/max: what a limit may be
const SENSOR_ALERT_READINGS = [
    'temperature' => ['label' => 'Temperature', 'unit' => '°F', 'min' => -60, 'max' => 250],
    'humidity' => ['label' => 'Humidity', 'unit' => '%', 'min' => 0, 'max' => 100],
    'light' => ['label' => 'Light', 'unit' => ' lux', 'min' => 0, 'max' => 100000],
    'battery' => ['label' => 'Battery', 'unit' => '%', 'min' => 0, 'max' => 100, 'low_only' => true],
    'signal' => ['label' => 'Signal', 'unit' => ' dBm', 'min' => -120, 'max' => 0, 'low_only' => true],
    'link' => ['label' => 'Link quality', 'unit' => '', 'min' => 0, 'max' => 255, 'low_only' => true]
];
const SENSOR_ALERT_MINUTES = 30;          // for a reading whose time hasn't been chosen
const SENSOR_ALERT_MAX_MINUTES = 1440;
const SENSOR_ALERT_STALE_SECONDS = 1800;  // no reading for this long: nothing is known, so nothing is counted or sent
const SENSOR_ALERT_OK_SECONDS = 300;      // back within its limits this long before saying so (it may hover at one)
const SENSOR_ALERT_RETRY_SECONDS = 60;    // an alert that couldn't be sent

// {sensor: {name, updated (Unix), stale, readings: {reading: value}}}: every sensor shown in HomeIO and what it reads now
function sensorAlertReadings($pdo, $only = null) {
    $hidden = notifySetting($pdo, 'sensor_hidden');
    $noHumidity = notifySetting($pdo, 'sensor_humidity_hidden');
    $sensors = [];
    $rows = $pdo->query("SELECT t.mac, COALESCE(NULLIF(t.display_name, ''), t.name) AS name, t.model, t.temp, t.humidity, t.battery, t.rssi,
                                t.lqi, h.light_lux, UNIX_TIMESTAMP(t.updated) AS updated
                         FROM thermometers t LEFT JOIN hue_sensors h ON h.mac = t.mac")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        if (in_array($row['mac'], $hidden, true) || $only !== null && $row['mac'] !== $only) continue;
        $sensors[$row['mac']] = ['name' => $row['name'], 'updated' => (int)$row['updated'],
            'stale' => time() - (int)$row['updated'] > SENSOR_ALERT_STALE_SECONDS,
            'readings' => array_filter([
                'temperature' => $row['temp'],
                'humidity' => in_array($row['mac'], $noHumidity, true) ? null : $row['humidity'],
                'light' => $row['light_lux'],
                'battery' => (int)$row['battery'] > 0 && !str_ends_with((string)$row['model'], ' AC') ? $row['battery'] : null,
                'signal' => (int)$row['rssi'] < 0 ? $row['rssi'] : null,
                'link' => $row['lqi']
            ], fn($v) => $v !== null)];
    }
    // The thermostat's row only changes when a reading does, so whether it's online says if it's current
    foreach ($pdo->query("SELECT id, name, temp, humidity, online, UNIX_TIMESTAMP(updated) AS updated FROM sensi_thermostats")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = 'thermostat:' . $row['id'];
        if ($only !== null && $key !== $only) continue;
        $sensors[$key] = ['name' => $row['name'] ?: 'Thermostat', 'updated' => (int)$row['updated'], 'stale' => !$row['online'],
            'readings' => array_filter(['temperature' => $row['temp'], 'humidity' => $row['humidity']], fn($v) => $v !== null)];
    }
    foreach ($sensors as &$sensor) $sensor['readings'] = array_map(fn($v) => round((float)$v, 1), $sensor['readings']);
    return $sensors;
}

// Which limit a value is past: 'low', 'high' or null
function sensorAlertSide(array $limits, $value) {
    if (($limits['low'] ?? null) !== null && $value < $limits['low']) return 'low';
    if (($limits['high'] ?? null) !== null && $value > $limits['high']) return 'high';
    return null;
}

// For the Alerts tab: each reading the sensor gives (and any other that has limits), its limits, and if it's past one
// now, since when. An unknown or hidden sensor: nothing.
function sensorAlerts($pdo, $key) {
    $sensor = sensorAlertReadings($pdo, $key)[$key] ?? null;
    if (!$sensor) return ['stale' => false, 'readings' => []];
    $saved = notifySetting($pdo, 'sensor_alerts')[$key] ?? [];
    $state = notifySetting($pdo, 'sensor_alert_state')[$key] ?? [];
    $readings = [];
    foreach (SENSOR_ALERT_READINGS as $reading => $about) {
        if (!isset($sensor['readings'][$reading])) continue;
        $limits = $saved[$reading] ?? [];
        $now = $state[$reading] ?? null;
        $past = $now && ($limits[$now['side']] ?? null) === $now['limit'] ? $now : null;
        $readings[] = ['reading' => $reading, 'label' => $about['label'], 'unit' => $about['unit'], 'low_only' => !empty($about['low_only']),
                       'min' => $about['min'], 'max' => $about['max'], 'value' => $sensor['readings'][$reading],
                       'low' => $limits['low'] ?? null, 'high' => $limits['high'] ?? null, 'minutes' => $limits['minutes'] ?? SENSOR_ALERT_MINUTES,
                       'repeat' => $limits['repeat'] ?? 0,
                       'past' => $past ? ['side' => $past['side'], 'since' => $past['since'], 'sent' => !empty($past['sent'])] : null];
    }
    return ['stale' => $sensor['stale'], 'readings' => $readings];
}

// Save one reading's limits: {sensor, reading, low, high, minutes, repeat}; low / high null or '' for none
function saveSensorAlert($pdo, array $data) {
    $key = (string)$data['sensor'];
    $reading = (string)$data['reading'];
    $about = SENSOR_ALERT_READINGS[$reading] ?? null;
    if (!$about) throw new Exception('Unknown reading');
    if (!isset(sensorAlertReadings($pdo, $key)[$key])) throw new Exception('That sensor was not found');
    $limits = [];
    foreach (['low', 'high'] as $side) {
        $value = $data[$side] ?? null;
        if ($value === null || $value === '' || $side === 'high' && !empty($about['low_only'])) {
            $limits[$side] = null;
            continue;
        }
        if (!is_numeric($value)) throw new Exception('Enter a number');
        $value = round((float)$value, 1);
        if ($value < $about['min'] || $value > $about['max']) {
            throw new Exception("{$about['label']} limits go from {$about['min']} to {$about['max']}{$about['unit']}");
        }
        $limits[$side] = $value;
    }
    if ($limits['low'] !== null && $limits['high'] !== null && $limits['low'] >= $limits['high']) {
        throw new Exception('The low limit must be below the high one');
    }
    $minutes = $data['minutes'] ?? SENSOR_ALERT_MINUTES;
    if (!is_numeric($minutes) || $minutes < 0 || $minutes > SENSOR_ALERT_MAX_MINUTES) throw new Exception('Choose how long, up to a day');
    $limits['minutes'] = (int)$minutes;
    $repeat = $data['repeat'] ?? 0;
    if (!is_numeric($repeat) || $repeat < 0 || $repeat > SENSOR_ALERT_MAX_MINUTES) throw new Exception('Choose how often to repeat, up to a day');
    $limits['repeat'] = (int)$repeat;
    $all = notifySetting($pdo, 'sensor_alerts');
    $all[$key][$reading] = $limits;
    notifySaveSetting($pdo, 'sensor_alerts', $all);
    return sensorAlerts($pdo, $key);
}

function sensorAlertText($value, $reading) {
    return rtrim(rtrim(number_format($value, 1), '0'), '.') . SENSOR_ALERT_READINGS[$reading]['unit'];
}

// One reading's step: what's remembered about it ($was, null: it was fine) and its value now -> [what to remember,
// what to say: null, 'alert' or 'back']
function sensorAlertStep(array $limits, $was, $value, $now) {
    // Limits changed since: it starts over (and a limit taken away says nothing more)
    if ($was && ($limits[$was['side']] ?? null) !== $was['limit']) $was = null;
    $side = sensorAlertSide($limits, $value);
    if ($side !== null && (!$was || $was['side'] !== $side)) {  // newly past a limit (or straight from one to the other)
        $was = ['side' => $side, 'limit' => $limits[$side], 'since' => $now, 'sent' => false, 'peak' => $value];
    }
    if ($side !== null) {
        unset($was['ok_since']);
        $was['peak'] = $side === 'low' ? min($was['peak'], $value) : max($was['peak'], $value);
        $ago = $now - ($was['tried'] ?? 0);
        $repeat = ($limits['repeat'] ?? 0) * 60;
        $due = $was['sent'] ? $repeat > 0 && $ago >= $repeat
            : $now - $was['since'] >= $limits['minutes'] * 60 && $ago >= SENSOR_ALERT_RETRY_SECONDS;
        return [$was, $due ? 'alert' : null];
    }
    if (!$was || !$was['sent']) return [null, null];  // back before its time was up: the count starts over
    $was['ok_since'] ??= $now;
    return $now - $was['ok_since'] >= SENSOR_ALERT_OK_SECONDS ? [null, 'back'] : [$was, null];
}

// Every check (scripts/schedule_runner.php). Returns alerts sent.
function runSensorReadingAlerts($pdo, $log) {
    $alerts = notifySetting($pdo, 'sensor_alerts');
    $state = $before = notifySetting($pdo, 'sensor_alert_state');
    if (!$alerts && !$state) return 0;
    if (!notifyConfigured('sensors')) return 0;
    $sensors = sensorAlertReadings($pdo);
    $next = [];
    $say = [];
    $now = time();
    foreach ($alerts as $key => $readings) {
        foreach ($readings as $reading => $limits) {
            $was = $state[$key][$reading] ?? null;
            if (!isset($sensors[$key]['readings'][$reading])) continue;  // hidden or gone
            $value = $sensors[$key]['readings'][$reading];
            if ($sensors[$key]['stale']) {  // unknown: one already told about stays so; a count starts over
                if ($was && $was['sent']) $next[$key][$reading] = $was;
                continue;
            }
            [$is, $what] = sensorAlertStep($limits, $was, $value, $now);
            if ($what === 'alert') $is['tried'] = $now;
            if ($is) $next[$key][$reading] = $is;
            if ($what) $say[] = [$what, $key, $reading, $value, $is ?? $was];
        }
    }
    // Remembered before sending: a run cut short can't send the same alert over and over
    if ($next != $before) notifySaveSetting($pdo, 'sensor_alert_state', $next);
    $sent = 0;
    foreach ($say as [$what, $key, $reading, $value, $is]) {
        $name = $sensors[$key]['name'];
        $label = strtolower(SENSOR_ALERT_READINGS[$reading]['label']);
        $limit = ($is['side'] === 'low' ? 'below ' : 'above ') . sensorAlertText($is['limit'], $reading);
        $minutes = intdiv(($is['ok_since'] ?? $now) - $is['since'], 60);
        if ($what === 'alert') {
            $title = "$name $label " . ($is['sent'] ? 'still ' : '') . 'too ' . $is['side'];
            $message = "It's " . sensorAlertText($value, $reading) . ', ' . ($minutes
                ? "and has been $limit for " . laundryMinutesText($minutes) . ' (since ' . date('g:i A', $is['since']) . ').' : "$limit.");
            $ok = sendNotification($title, $message, 4, ['warning'], 'sensors');
            if ($ok) $next[$key][$reading]['sent'] = true;
            elseif ($is['sent']) $next[$key][$reading]['tried'] = $now - $alerts[$key][$reading]['repeat'] * 60 + SENSOR_ALERT_RETRY_SECONDS;  // a repeat: tried again soon
            if ($ok || $is['sent']) notifySaveSetting($pdo, 'sensor_alert_state', $next);
        } else {
            $title = "$name $label back to normal";
            $message = "It's " . sensorAlertText($value, $reading) . ". It was $limit for " . laundryMinutesText(max(1, $minutes))
                . ', ' . ($is['side'] === 'low' ? 'down to ' : 'up to ') . sensorAlertText($is['peak'], $reading) . '.';
            $ok = sendNotification($title, $message, 3, ['white_check_mark'], 'sensors');
        }
        if ($ok) {
            $sent++;
            $log->logInfoMsg("Alert sent: $title");
        }
    }
    return $sent;
}
