<?php
// Phone alerts through ntfy ($config['ntfy']: server and a private topic the ntfy app subscribes to), and the
// Washer & Dryer alerts that use them.
//
// Alerts as they happen (shared/power.php calls applianceAlert): a machine started / finished.
// Alerts checked every minute (scripts/schedule_runner.php calls runLaundryAlerts):
//   wet clothes   - the washer finished a while ago and the dryer hasn't run since
//   running long  - a machine has run longer than its limit (sent even in quiet hours)
//   plug problem  - a washer or dryer plug has been offline or switched off for a few minutes
//   door open     - a door has been open (its light on) for a while
// Settings live in settings.laundry_alerts; what was already sent, in settings.laundry_alert_state.

const LAUNDRY_ALERT_DEFAULTS = [
    'done' => true,
    'started' => false,
    'wet_minutes' => 30,           // 0 = off
    'long_washer_minutes' => 120,  // 0 = off
    'long_dryer_minutes' => 90,
    'plug_problem' => true,
    'door_minutes' => 10,          // a door left open (its light on) this long; 0 = off
    'quiet_start' => '',           // "22:00"; both empty = no quiet hours
    'quiet_end' => ''
];
const LAUNDRY_PLUG_PROBLEM_MINUTES = 5;

function notifyConfigured() {
    global $config;
    return !empty($config['ntfy']['server']) && !empty($config['ntfy']['topic']);
}

// Send one alert; returns whether ntfy took it. priority: 1 (min) to 5 (urgent), 3 is normal. tags: ntfy emoji
// names (e.g. 'white_check_mark'). Never throws: an alert failing must not stop what triggered it.
function sendNotification($title, $message, $priority = 3, array $tags = []) {
    global $config;
    if (!notifyConfigured()) return false;
    $headers = ['Title: ' . str_replace(["\r", "\n"], ' ', $title), 'Priority: ' . max(1, min(5, (int)$priority))];
    if ($tags) $headers[] = 'Tags: ' . implode(',', $tags);
    $curl = curl_init(rtrim($config['ntfy']['server'], '/') . '/' . rawurlencode($config['ntfy']['topic']));
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $message,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8
    ]);
    curl_exec($curl);
    $ok = curl_getinfo($curl, CURLINFO_HTTP_CODE) === 200;
    if (!$ok) error_log('HomeIO ntfy alert failed: ' . curl_error($curl) . ' HTTP ' . curl_getinfo($curl, CURLINFO_HTTP_CODE));
    curl_close($curl);
    return $ok;
}

function notifySetting($pdo, $name) {
    $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = ?");
    $stmt->execute([$name]);
    return json_decode($stmt->fetchColumn() ?: '', true) ?: [];
}

function notifySaveSetting($pdo, $name, $value) {
    $pdo->prepare("INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute([$name, json_encode($value)]);
}

function laundryAlertSettings($pdo) {
    return array_merge(LAUNDRY_ALERT_DEFAULTS, array_intersect_key(notifySetting($pdo, 'laundry_alerts'), LAUNDRY_ALERT_DEFAULTS));
}

// Whether now is in the quiet hours (a window may cross midnight)
function laundryQuietNow($settings, $now = null) {
    $start = $settings['quiet_start'];
    $end = $settings['quiet_end'];
    if (!$start || !$end || $start === $end) return false;
    $time = date('H:i', $now ?? time());
    return $start < $end ? ($time >= $start && $time < $end) : ($time >= $start || $time < $end);
}

// The machine a plug watches on the Washer & Dryer card ('washer' / 'dryer'), or null
function laundryRole($pdo, $deviceId) {
    $card = notifySetting($pdo, 'laundry_card');
    foreach (['washer', 'dryer'] as $role) {
        if (($card[$role] ?? null) === $deviceId) return $role;
    }
    return null;
}

function laundryMinutesText($minutes) {
    $minutes = max(0, (int)$minutes);
    return $minutes >= 60 ? intdiv($minutes, 60) . ' h' . ($minutes % 60 ? ' ' . ($minutes % 60) . ' min' : '') : "$minutes min";
}

// From shared/power.php when a watched machine starts or finishes. Never throws.
function applianceAlert($pdo, $deviceId, $event, $minutes = 0) {
    try {
        $role = laundryRole($pdo, $deviceId);
        if (!$role) return;
        $settings = laundryAlertSettings($pdo);
        if (laundryQuietNow($settings)) return;
        $label = $role === 'washer' ? 'Washer' : 'Dryer';
        if ($event === 'finished' && $settings['done']) {
            sendNotification("$label is done", "Ran " . laundryMinutesText($minutes) . '.', 4,
                [$role === 'washer' ? 'shirt' : 'dash', 'white_check_mark']);
        } elseif ($event === 'started' && $settings['started']) {
            sendNotification("$label started", 'A new load is running.', 2, [$role === 'washer' ? 'shirt' : 'dash']);
        }
    } catch (Exception $e) {
        error_log('HomeIO laundry alert error: ' . $e->getMessage());
    }
}

// Every minute: wet clothes, running too long, plug problems. Returns the alerts sent.
function runLaundryAlerts($pdo, $log) {
    if (!notifyConfigured()) return 0;
    $card = notifySetting($pdo, 'laundry_card');
    if (empty($card['washer']) && empty($card['dryer'])) return 0;
    $settings = laundryAlertSettings($pdo);
    $quiet = laundryQuietNow($settings);
    $state = notifySetting($pdo, 'laundry_alert_state');
    $before = $state;
    $sent = 0;
    $send = function ($title, $message, $priority, $tags) use (&$sent, $log) {
        if (sendNotification($title, $message, $priority, $tags)) {
            $sent++;
            $log->logInfoMsg("Alert sent: $title");
        }
    };

    $latest = $pdo->prepare("SELECT id, started_at, ended_at, TIMESTAMPDIFF(MINUTE, started_at, COALESCE(ended_at, NOW())) AS minutes
                             FROM appliance_cycles WHERE device = ? ORDER BY id DESC LIMIT 1");
    $cycles = [];
    foreach (['washer', 'dryer'] as $role) {
        $cycles[$role] = null;
        if (!empty($card[$role])) {
            $latest->execute([$card[$role]]);
            $cycles[$role] = $latest->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    }

    // Wet clothes: the washer's last load ended a while ago and the dryer hasn't started since
    $washer = $cycles['washer'];
    if ($settings['wet_minutes'] > 0 && $washer && $washer['ended_at'] && !empty($card['dryer'])
        && ($state['wet_sent'] ?? null) != $washer['id']) {
        $waited = (time() - strtotime($washer['ended_at'])) / 60;
        $dryer = $cycles['dryer'];
        $dryerSince = $dryer && strtotime($dryer['started_at']) >= strtotime($washer['ended_at']);
        if ($dryerSince || $waited > $settings['wet_minutes'] + 180) {
            $state['wet_sent'] = $washer['id'];  // dried, or too long ago to remind about now
        } elseif ($waited >= $settings['wet_minutes'] && !$quiet) {
            $send('Clothes are still in the washer', 'The washer finished ' . laundryMinutesText($waited) . ' ago and the dryer hasn\'t started.', 4, ['shirt', 'droplet']);
            $state['wet_sent'] = $washer['id'];
        }
    }

    foreach (['washer', 'dryer'] as $role) {
        if (empty($card[$role])) continue;
        $label = $role === 'washer' ? 'Washer' : 'Dryer';

        // Running too long: sent even in quiet hours (a stuck dryer is a safety question)
        $limit = (int)$settings["long_{$role}_minutes"];
        $cycle = $cycles[$role];
        if ($limit > 0 && $cycle && !$cycle['ended_at'] && $cycle['minutes'] >= $limit && ($state["long_$role"] ?? null) != $cycle['id']) {
            $send("$label still running", "It has been running for " . laundryMinutesText($cycle['minutes']) . '. Worth a look.', 5, ['warning']);
            $state["long_$role"] = $cycle['id'];
        }

        // Door left open: once per opening
        if ($settings['door_minutes'] > 0) {
            $stmt = $pdo->prepare("SELECT appliance_door_since FROM devices WHERE device = ?");
            $stmt->execute([$card[$role]]);
            $doorSince = $stmt->fetchColumn();
            if ($doorSince && time() - strtotime($doorSince) >= $settings['door_minutes'] * 60
                && ($state["door_$role"] ?? null) !== $doorSince && !$quiet) {
                $send("$label door is open", 'It has been open ' . laundryMinutesText((time() - strtotime($doorSince)) / 60)
                    . ' and its light is on.', 3, ['door']);
                $state["door_$role"] = $doorSince;
            }
        }

        // Plug problem: offline or switched off for a few minutes; once, until it's fine again
        if ($settings['plug_problem']) {
            $stmt = $pdo->prepare("SELECT online, powerState FROM devices WHERE device = ?");
            $stmt->execute([$card[$role]]);
            $plug = $stmt->fetch(PDO::FETCH_ASSOC);
            $problem = !$plug ? null : (!$plug['online'] ? 'is offline' : ($plug['powerState'] === 'off' ? 'is switched off' : null));
            if (!$problem) {
                unset($state["plug_$role"]);
            } else {
                $since = $state["plug_$role"]['since'] ?? time();
                $state["plug_$role"] = ['since' => $since, 'sent' => $state["plug_$role"]['sent'] ?? false];
                if (!$state["plug_$role"]['sent'] && time() - $since >= LAUNDRY_PLUG_PROBLEM_MINUTES * 60 && !$quiet) {
                    $send("$label plug $problem", "HomeIO can't tell when the " . strtolower($label) . " runs until it's back.", 3, ['electric_plug']);
                    $state["plug_$role"]['sent'] = true;
                }
            }
        }
    }

    if ($state !== $before) notifySaveSetting($pdo, 'laundry_alert_state', $state);
    return $sent;
}
