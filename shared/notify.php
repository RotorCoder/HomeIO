<?php
// Phone alerts through ntfy, and the Washer & Dryer, sump pump and other alerts that use them.
//
// Recipients (Configuration > Notifications, js/notifications.js): each an ntfy topic (on ntfy.sh unless it names
// another server) that someone's ntfy app subscribes to, with the kinds of alert it gets (NOTIFY_CATEGORIES). Kept in
// settings.ntfy_recipients; the first time, the topic in config.php ($config['ntfy']) becomes one getting everything.
//
// Alerts as they happen (shared/power.php calls applianceAlert): a machine started / finished.
// Alerts checked every minute (scripts/schedule_runner.php calls runLaundryAlerts):
//   reminders     - a load finished and the clothes are still in the machine: once at each of remind_minutes (e.g.
//                   10, 30 and 60 minutes after). The washer's are over once the dryer starts (or it's unloaded), the
//                   dryer's once its door opens.
//   running long  - a machine has run longer than its limit (sent even in quiet hours)
//   plug problem  - a washer or dryer plug switched off for a minute, or offline for a few (and when it's back)
//   door open     - a door has been open (its light on) for a while
// Settings live in settings.laundry_alerts; what was already sent, in settings.laundry_alert_state.

const LAUNDRY_ALERT_DEFAULTS = [
    'done' => true,
    'started' => false,
    'remind_minutes' => [10, 30, 60],  // after a load finishes, while the clothes are still in it; [] = off
    'long_washer_minutes' => 120,  // 0 = off
    'long_dryer_minutes' => 90,
    'plug_problem' => true,
    'door_minutes' => 10,          // a door left open (its light on) this long; 0 = off
    'quiet_start' => '',           // "22:00"; both empty = no quiet hours
    'quiet_end' => '',
    'lights' => []                 // color lights turned red while a load waits to be emptied (shared/laundry_light.php)
];
const LAUNDRY_PLUG_PROBLEM_MINUTES = 5;   // offline this long (a plug drops off briefly now and then)
const LAUNDRY_PLUG_OFF_MINUTES = 1;       // switched off this long: the machine has no power

// The kinds of alert, each sent only to the recipients that have it ticked
const NOTIFY_CATEGORIES = [
    'washer' => 'Washer (done, started, clothes left in it, running long, door, plug)',
    'dryer' => 'Dryer (done, started, running long, door, plug)',
    'pump' => 'Sump pump (switched off, offline, hasn\'t run, running long)',
    'climate' => 'Heating and cooling (heaters and fans in Auto switched off when their sensor stops, the furnace running more than the weather explains)',
    'cameras' => 'Cameras (a person, car or animal seen, with a picture)',
    'sensors' => 'Sensors (a reading too high or too low for the time set in the sensor\'s Alerts tab)',
    'system' => 'System (a sensor\'s battery low, Govee requests running low)',
    'power' => 'Power (power cuts: on UPS battery, power back, UPS battery low)',
    'security' => 'Security (high-severity internet threats the gateway detects, security updates installed)'
];
const NOTIFY_DEFAULT_SERVER = 'https://ntfy.sh';

// ---- Blackout: each recipient can have hours (quiet_start to quiet_end, "22:00"; may cross midnight) when alerts
// aren't sent to them. Urgent ones (priority 5: the sump pump off or stuck on, power out, the UPS nearly empty...) still are,
// unless they turned that off (quiet_urgent). What a blackout kept back isn't sent later: it's in the log.
// ---- Log: every alert, with who it went to, who had a blackout and who it failed for, kept NOTIFY_LOG_DAYS days
// (table notification_log; Configuration > Notifications, js/notifications.js).
const NOTIFY_URGENT = 5;
const NOTIFY_LOG_DAYS = 90;
require_once __DIR__ . '/schema_cache.php';

function notifyBlackout(array $r, $now = null) {
    return laundryQuietNow(['quiet_start' => $r['quiet_start'] ?? '', 'quiet_end' => $r['quiet_end'] ?? ''], $now);
}

function ensureNotificationLog($pdo) {
    static $done = false;
    if ($done) return;
    if (!schemaReady(__FUNCTION__, __FILE__)) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS notification_log (id INT AUTO_INCREMENT PRIMARY KEY, sent_at DATETIME NOT NULL,
                    title VARCHAR(255) NOT NULL, message TEXT NOT NULL, priority TINYINT NOT NULL, category VARCHAR(40) NULL,
                    picture TINYINT(1) NOT NULL DEFAULT 0, recipients TEXT NOT NULL, KEY idx_sent (sent_at))");
        schemaMarkReady(__FUNCTION__, __FILE__);
    }
    $done = true;
}

// recipients: [{name, result: 'sent' | 'blackout' | 'failed'}]. Never throws.
function logNotification($title, $message, $priority, $category, $picture, array $recipients) {
    try {
        $pdo = notifyPdo();
        ensureNotificationLog($pdo);
        $pdo->prepare("INSERT INTO notification_log (sent_at, title, message, priority, category, picture, recipients) VALUES (NOW(), ?, ?, ?, ?, ?, ?)")
            ->execute([mb_substr($title, 0, 255), $message, $priority, $category, $picture ? 1 : 0, json_encode($recipients)]);
        if (mt_rand(1, 50) === 1) $pdo->exec("DELETE FROM notification_log WHERE sent_at < NOW() - INTERVAL " . NOTIFY_LOG_DAYS . " DAY");
    } catch (Throwable $e) {
        error_log('HomeIO notification log: ' . $e->getMessage());
    }
}

// period: shared/history_period.php
function notificationLog($pdo, $period, $category = null, $limit = 500) {
    ensureNotificationLog($pdo);
    $stmt = $pdo->prepare("SELECT id, sent_at AS at, title, message, priority, category, picture, recipients FROM notification_log
                           WHERE sent_at >= ? AND sent_at < ?"
        . ($category !== null ? ' AND category = ?' : '') . " ORDER BY id DESC LIMIT " . (int)$limit);
    $stmt->execute(array_merge([$period['from'], $period['to']], $category !== null ? [$category] : []));
    return array_map(fn($r) => ['priority' => (int)$r['priority'], 'picture' => (bool)$r['picture'],
                                'recipients' => json_decode($r['recipients'], true) ?: []] + $r, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

// ---- Startup quiet. For STARTUP_QUIET_SECONDS after the server boots, alerts are held (table held_alerts) instead of
// sent: devices haven't reported yet, so readings from before the restart look stale (the sump pump plug "offline"
// right after every reboot). Once the quiet ends, the first sendNotification or flushHeldAlerts call (the UPS monitor
// runs it every loop) sends what's left, each marked with when it happened; a "... offline"/"... switched off" alert
// followed by its "... back" during the quiet cancels out, so a reboot blip says nothing. Power alerts (the UPS) are
// never held: a power cut at startup is real and time-critical.
const STARTUP_QUIET_SECONDS = 300;

function homeioStartingUp() {
    $test = getenv('HOMEIO_TEST_UPTIME');  // tests only: pretend the server has been up this many seconds
    $up = $test !== false ? (float)$test : (float)@file_get_contents('/proc/uptime');
    return $up > 0 && $up < STARTUP_QUIET_SECONDS;
}

function heldAlertsTable($pdo) {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS held_alerts (id INT AUTO_INCREMENT PRIMARY KEY, held_at DATETIME NOT NULL,
                title VARCHAR(255) NOT NULL, message TEXT NOT NULL, priority TINYINT NOT NULL, tags VARCHAR(255) NOT NULL,
                category VARCHAR(40) NULL, only_to VARCHAR(80) NULL, click VARCHAR(500) NULL, actions TEXT NULL)");
    $done = true;
}

// "Sump Pump plug offline" -> ['problem', 'sump pump plug']; "Sump Pump plug back online" -> ['back', 'sump pump plug']
function heldAlertKind($title) {
    $t = strtolower(trim($title));
    if (preg_match('/^(.*?)\s+(?:is\s+)?(?:offline|switched off)$/', $t, $m)) return ['problem', $m[1]];
    if (preg_match('/^(.*?)\s+(?:is\s+)?back(?:\s+online|\s+on)?$/', $t, $m)) return ['back', $m[1]];
    return [null, null];
}

function flushHeldAlerts() {
    static $done = false, $flushing = false;
    if ($done || $flushing || homeioStartingUp()) return;
    $flushing = true;
    try {
        $pdo = notifyPdo();
        heldAlertsTable($pdo);
        $pdo->beginTransaction();
        $rows = $pdo->query("SELECT * FROM held_alerts ORDER BY id FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) $pdo->exec("DELETE FROM held_alerts WHERE id <= " . (int)end($rows)['id']);
        $pdo->commit();
        // A problem and its "back" both during the quiet: neither is worth saying
        $drop = [];
        foreach ($rows as $i => $r) {
            [$kind, $key] = heldAlertKind($r['title']);
            if ($kind !== 'back') continue;
            for ($j = $i - 1; $j >= 0; $j--) {
                [$k2, $key2] = heldAlertKind($rows[$j]['title']);
                if ($k2 === 'problem' && $key2 === $key && !isset($drop[$j])) {
                    $drop[$j] = $drop[$i] = true;
                    break;
                }
            }
        }
        foreach ($rows as $i => $r) {
            if (isset($drop[$i])) continue;
            sendNotification($r['title'], $r['message'] . "\n(At " . date('g:i A', strtotime($r['held_at'])) . ', while HomeIO was starting up.)',
                (int)$r['priority'], json_decode($r['tags'], true) ?: [], $r['category'], $r['only_to'], null, $r['click'],
                json_decode($r['actions'] ?? '[]', true) ?: []);
        }
        if ($rows) error_log('HomeIO startup quiet over: ' . (count($rows) - count($drop)) . ' held alert(s) sent, ' . count($drop) . ' cancelled out');
        $done = true;
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('Held alerts: ' . $e->getMessage());
    } finally {
        $flushing = false;
    }
}

function notifyPdo() {
    global $config;
    static $pdo = null;
    // A service keeps this for days, and the database restarts for its updates: a connection that no longer answers is replaced
    if ($pdo && PHP_SAPI === 'cli') {
        try {
            @$pdo->query('SELECT 1')->fetchColumn();
        } catch (Throwable $e) {
            $pdo = null;
        }
    }
    if (!$pdo) {
        $db = $config['db_config'];
        $pdo = new PDO("mysql:host={$db['host']};dbname={$db['dbname']};charset=utf8mb4", $db['user'], $db['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
    return $pdo;
}

// [{id, name, server, topic, categories: [...], enabled, quiet_start, quiet_end, quiet_urgent}]
function notifyRecipients() {
    global $config;
    try {
        $pdo = notifyPdo();
        $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = 'ntfy_recipients'");
        $stmt->execute();
        $stored = $stmt->fetchColumn();
        if ($stored !== false) return json_decode($stored, true) ?: [];
        // First use: the topic in config.php, getting everything
        $recipients = [];
        if (!empty($config['ntfy']['topic'])) {
            $recipients[] = ['id' => 'main', 'name' => 'Me', 'server' => $config['ntfy']['server'] ?? NOTIFY_DEFAULT_SERVER,
                             'topic' => $config['ntfy']['topic'], 'categories' => array_keys(NOTIFY_CATEGORIES), 'enabled' => true];
        }
        notifySaveSetting($pdo, 'ntfy_recipients', $recipients);
        return $recipients;
    } catch (Exception $e) {
        error_log('HomeIO ntfy recipients error: ' . $e->getMessage());
        return [];
    }
}

// Once: a kind of alert added later goes to whoever already gets System alerts. Power (with the UPS, scripts/ups_monitor.php)
// and Sensors (shared/sensor_alerts.php, from the schedule runner)
function ensurePowerCategory($pdo) {
    ensureNotifyCategory($pdo, 'power');
}

function ensureNotifyCategory($pdo, $category) {
    if (notifySetting($pdo, "{$category}_category_added")) return;
    $recipients = notifyRecipients();
    foreach ($recipients as &$r) {
        if (in_array('system', $r['categories'] ?? [], true) && !in_array($category, $r['categories'], true)) $r['categories'][] = $category;
    }
    unset($r);
    notifySaveSetting($pdo, 'ntfy_recipients', $recipients);
    notifySaveSetting($pdo, "{$category}_category_added", true);
}

// Whether anyone gets alerts (of this kind)
function notifyConfigured($category = null) {
    foreach (notifyRecipients() as $r) {
        if (!empty($r['enabled']) && ($category === null || in_array($category, $r['categories'] ?? [], true))) return true;
    }
    return false;
}

// Send one alert to each recipient that gets this kind (category, a NOTIFY_CATEGORIES key; null: everyone), or to
// one recipient (only: its id, e.g. a test; sent in a blackout too). Returns whether it's dealt with: at least one ntfy
// topic took it, or a blackout kept it back (so what triggered it doesn't try again every minute). priority: 1 (min) to 5
// (urgent), 3 is normal. tags: ntfy emoji names (e.g. 'white_check_mark'). Never throws: an alert failing must not
// stop what triggered it.
// attachment: a picture's bytes (JPEG) sent with the alert (the message then goes in a header); click: a URL the
// alert opens when tapped
// actions: ntfy buttons on the alert, as ntfy's Actions header writes them ("http, Snooze 4 h, https://..., method=POST")
function sendNotification($title, $message, $priority = 3, array $tags = [], $category = null, $only = null,
                          $attachment = null, $click = null, array $actions = []) {
    if ($category !== 'power' && homeioStartingUp()) {  // startup quiet: held, sent (or cancelled) once it's over
        try {
            $pdo = notifyPdo();
            heldAlertsTable($pdo);
            $pdo->prepare("INSERT INTO held_alerts (held_at, title, message, priority, tags, category, only_to, click, actions)
                           VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([mb_substr($title, 0, 255), $message, max(1, min(5, (int)$priority)), json_encode($tags), $category,
                           $only, $click, $actions ? json_encode($actions) : null]);
            return true;  // the caller treats it as sent; the quiet's end decides
        } catch (Throwable $e) {
            error_log('Holding alert failed, sending now: ' . $e->getMessage());
        }
    }
    flushHeldAlerts();
    $priority = max(1, min(5, (int)$priority));
    $headers = ['Title: ' . str_replace(["\r", "\n"], ' ', $title), "Priority: $priority"];
    if ($tags) $headers[] = 'Tags: ' . implode(',', $tags);
    if ($click) $headers[] = 'Click: ' . $click;
    if ($actions) $headers[] = 'Actions: ' . implode('; ', $actions);
    if ($attachment !== null) {
        $headers[] = 'Filename: picture.jpg';
        $headers[] = 'Message: ' . str_replace(["\r", "\n"], ' ', $message);
    }
    $any = false;
    $results = [];
    foreach (notifyRecipients() as $r) {
        if ($only !== null ? ($r['id'] ?? null) !== $only
            : (empty($r['enabled']) || ($category !== null && !in_array($category, $r['categories'] ?? [], true)))) continue;
        if (empty($r['topic'])) continue;
        if ($only === null && notifyBlackout($r) && !($priority >= NOTIFY_URGENT && ($r['quiet_urgent'] ?? true))) {
            $results[] = ['name' => $r['name'], 'result' => 'blackout'];
            $any = true;
            continue;
        }
        $curl = curl_init(rtrim($r['server'] ?: NOTIFY_DEFAULT_SERVER, '/') . '/' . rawurlencode($r['topic']));
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $attachment !== null ? 'PUT' : 'POST',
            CURLOPT_POSTFIELDS => $attachment ?? $message,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => $attachment !== null ? 20 : 8
        ]);
        curl_exec($curl);
        $ok = curl_getinfo($curl, CURLINFO_HTTP_CODE) === 200;
        if (!$ok) error_log("HomeIO ntfy alert to {$r['name']} failed: " . curl_error($curl) . ' HTTP ' . curl_getinfo($curl, CURLINFO_HTTP_CODE));
        curl_close($curl);
        $any = $any || $ok;
        $results[] = ['name' => $r['name'], 'result' => $ok ? 'sent' : 'failed'];
    }
    logNotification($title, $message, $priority, $category, $attachment !== null, $results);
    return $any;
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

const LAUNDRY_REMIND_CHOICES = [5, 10, 15, 20, 30, 45, 60, 90, 120, 180];

function laundryAlertSettings($pdo) {
    $stored = notifySetting($pdo, 'laundry_alerts');
    $settings = array_merge(LAUNDRY_ALERT_DEFAULTS, array_intersect_key($stored, LAUNDRY_ALERT_DEFAULTS));
    // Saved before reminders could be several: its one washer reminder, or none
    if (!array_key_exists('remind_minutes', $stored) && array_key_exists('wet_minutes', $stored)) {
        $settings['remind_minutes'] = (int)$stored['wet_minutes'] > 0 ? [(int)$stored['wet_minutes']] : [];
    }
    // Saved when it was one light
    if (!array_key_exists('lights', $stored) && !empty($stored['light'])) $settings['lights'] = [$stored['light']];
    $settings['lights'] = array_values(array_unique(array_map('strval', (array)$settings['lights'])));
    $settings['remind_minutes'] = array_values(array_unique(array_map('intval', (array)$settings['remind_minutes'])));
    sort($settings['remind_minutes']);
    return $settings;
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
                [$role === 'washer' ? 'shirt' : 'dash', 'white_check_mark'], $role);
        } elseif ($event === 'started' && $settings['started']) {
            sendNotification("$label started", 'A new load is running.', 2, [$role === 'washer' ? 'shirt' : 'dash'], $role);
        }
    } catch (Exception $e) {
        error_log('HomeIO laundry alert error: ' . $e->getMessage());
    }
}

// Every minute: wet clothes, running too long, plug problems. Returns the alerts sent.
function runLaundryAlerts($pdo, $log) {
    if (!notifyConfigured('washer') && !notifyConfigured('dryer')) return 0;
    $card = notifySetting($pdo, 'laundry_card');
    if (empty($card['washer']) && empty($card['dryer'])) return 0;
    $settings = laundryAlertSettings($pdo);
    $quiet = laundryQuietNow($settings);
    $state = notifySetting($pdo, 'laundry_alert_state');
    $before = $state;
    $sent = 0;
    $send = function ($title, $message, $priority, $tags, $category) use (&$sent, $log) {
        if (sendNotification($title, $message, $priority, $tags, $category)) {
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

    // Reminders: a load finished and its clothes are still in the machine, at each of remind_minutes after it ended.
    // One that came due in quiet hours (or while this wasn't running) isn't sent late: only the latest one due is.
    $remind = $settings['remind_minutes'];
    foreach (['washer', 'dryer'] as $role) {
        $cycle = $cycles[$role];
        if (!$remind || !$cycle || !$cycle['ended_at']) continue;
        $sentFor = $state["remind_$role"] ?? [];
        if (($sentFor['cycle'] ?? null) != $cycle['id']) $sentFor = ['cycle' => $cycle['id'], 'sent' => []];
        $waited = (time() - strtotime($cycle['ended_at'])) / 60;
        $stmt = $pdo->prepare("SELECT appliance_unloaded_at FROM devices WHERE device = ?");
        $stmt->execute([$card[$role]]);
        $unloadedAt = $stmt->fetchColumn();
        $emptied = $unloadedAt && strtotime($unloadedAt) >= strtotime($cycle['ended_at']);
        if ($role === 'washer' && !$emptied && $cycles['dryer']) {
            $emptied = strtotime($cycles['dryer']['started_at']) >= strtotime($cycle['ended_at']);  // moved to the dryer
        }
        $due = array_values(array_filter($remind, fn($m) => $waited >= $m && !in_array($m, $sentFor['sent'], true)));
        if ($emptied || $waited > max($remind) + 180) {
            $sentFor['sent'] = $remind;  // emptied, or too long ago to remind about now
        } elseif ($due && !$quiet && $waited < end($due) + 15) {
            $label = $role === 'washer' ? 'washer' : 'dryer';
            $send("Clothes are still in the $label", "The $label finished " . laundryMinutesText($waited) . ' ago'
                . ($role === 'washer' && !empty($card['dryer']) ? ' and the dryer hasn\'t started.' : '.'), 4,
                [$role === 'washer' ? 'shirt' : 'dash', 'hourglass'], $role);
            $sentFor['sent'] = array_values(array_unique(array_merge($sentFor['sent'], $due)));
        } elseif ($due && $waited >= end($due) + 15) {
            $sentFor['sent'] = array_values(array_unique(array_merge($sentFor['sent'], $due)));  // missed (quiet hours): skip
        }
        $state["remind_$role"] = $sentFor;
    }

    foreach (['washer', 'dryer'] as $role) {
        if (empty($card[$role])) continue;
        $label = $role === 'washer' ? 'Washer' : 'Dryer';

        // Running too long: sent even in quiet hours (a stuck dryer is a safety question)
        $limit = (int)$settings["long_{$role}_minutes"];
        $cycle = $cycles[$role];
        if ($limit > 0 && $cycle && !$cycle['ended_at'] && $cycle['minutes'] >= $limit && ($state["long_$role"] ?? null) != $cycle['id']) {
            $send("$label still running", "It has been running for " . laundryMinutesText($cycle['minutes']) . '. Worth a look.', 5, ['warning'], $role);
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
                    . ' and its light is on.', 3, ['door'], $role);
                $state["door_$role"] = $doorSince;
            }
        }

        // Plug problem: switched off for a minute (the machine has no power) or offline for a few; once, until it's
        // fine again, then a note that it's back
        if ($settings['plug_problem']) {
            $stmt = $pdo->prepare("SELECT online, powerState FROM devices WHERE device = ?");
            $stmt->execute([$card[$role]]);
            $plug = $stmt->fetch(PDO::FETCH_ASSOC);
            $problem = !$plug ? null : (!$plug['online'] ? 'is offline' : ($plug['powerState'] === 'off' ? 'is switched off' : null));
            if (!$problem) {
                if (!empty($state["plug_$role"]['sent']) && !$quiet) {
                    $send("$label plug is back", $state["plug_$role"]['problem'] === 'is switched off'
                        ? "It's switched on again." : 'HomeIO can see it again.', 2, ['white_check_mark'], $role);
                }
                unset($state["plug_$role"]);
            } else {
                $since = ($state["plug_$role"]['problem'] ?? null) === $problem ? ($state["plug_$role"]['since'] ?? time()) : time();
                $state["plug_$role"] = ['since' => $since, 'problem' => $problem,
                                        'sent' => ($state["plug_$role"]['problem'] ?? null) === $problem && !empty($state["plug_$role"]['sent'])];
                $wait = ($problem === 'is switched off' ? LAUNDRY_PLUG_OFF_MINUTES : LAUNDRY_PLUG_PROBLEM_MINUTES) * 60;
                if (!$state["plug_$role"]['sent'] && time() - $since >= $wait && !$quiet) {
                    $send("$label plug $problem", $problem === 'is switched off'
                        ? "The " . strtolower($label) . " has no power until it's switched back on (its card's power, or the plug's button)."
                        : "HomeIO can't tell when the " . strtolower($label) . " runs until it's back.", 4, ['electric_plug'], $role);
                    $state["plug_$role"]['sent'] = true;
                }
            }
        }
    }

    if ($state !== $before) notifySaveSetting($pdo, 'laundry_alert_state', $state);
    return $sent;
}

// ---- Sump pump alerts (the pump plug's Alerts tab). Sent at any hour: they're about the pump, not convenience.
//   switched off  - the pump plug is switched off (the pump has no power!): urgent, straight away, and again once
//                   it's back on (Keep on switches it back on within a minute or two)
//   offline       - the pump plug hasn't answered for PUMP_OFFLINE_MINUTES (HomeIO can't see it run), and again
//                   when it's back
//   hasn't run    - no run for idle_hours
//   running long  - a run has gone past long_seconds (sent while it's still running, by shared/power.php)
// Settings in settings.pump_alerts as {device: {...}}; what was already sent, in settings.pump_alert_state.

const PUMP_ALERT_DEFAULTS = ['switched_off' => true, 'offline' => true, 'idle_hours' => 24, 'long_seconds' => 30];  // 0 = off
const PUMP_OFFLINE_MINUTES = 5;

function pumpAlertSettings($pdo, $device) {
    $all = notifySetting($pdo, 'pump_alerts');
    return array_merge(PUMP_ALERT_DEFAULTS, array_intersect_key($all[$device] ?? [], PUMP_ALERT_DEFAULTS));
}

function savePumpAlertSettings($pdo, $device, $data) {
    $settings = [
        'switched_off' => !empty($data['switched_off']),
        'offline' => !empty($data['offline']),
        'idle_hours' => max(0, min(720, (int)($data['idle_hours'] ?? 0))),
        'long_seconds' => max(0, min(3600, (int)($data['long_seconds'] ?? 0)))
    ];
    $all = notifySetting($pdo, 'pump_alerts');
    $all[$device] = $settings;
    notifySaveSetting($pdo, 'pump_alerts', $all);
    return $settings;
}

// A run going past its limit: called on each reading while a pump runs (shared/power.php), sent once per run
function pumpLongRunCheck($pdo, $device, $name, $since, $now) {
    $settings = pumpAlertSettings($pdo, $device);
    $limit = (int)$settings['long_seconds'];
    if ($limit <= 0 || strtotime($now) - strtotime($since) < $limit) return;
    $state = notifySetting($pdo, 'pump_alert_state');
    if (($state[$device]['long_sent'] ?? null) === $since) return;
    $state[$device]['long_sent'] = $since;
    notifySaveSetting($pdo, 'pump_alert_state', $state);
    sendNotification("$name running long", "It has been running for over $limit seconds. Worth a look: a stuck float or a lot of water coming in.",
        5, ['warning', 'droplet'], 'pump');
}

// Every minute (scripts/schedule_runner.php): offline and hasn't-run alerts for each pump plug. Returns alerts sent.
function runPumpAlerts($pdo, $log) {
    if (!notifyConfigured('pump')) return 0;
    $pumps = $pdo->query("SELECT device, COALESCE(NULLIF(preferredName, ''), device_name) AS name, online, power_updated,
                                 powerState, power_lock
                          FROM devices WHERE appliance_type = 'pump'")->fetchAll(PDO::FETCH_ASSOC);
    if (!$pumps) return 0;
    $state = notifySetting($pdo, 'pump_alert_state');
    $before = $state;
    $sent = 0;
    $send = function ($title, $message, $priority, $tags) use (&$sent, $log) {
        if (sendNotification($title, $message, $priority, $tags, 'pump')) {
            $sent++;
            $log->logInfoMsg("Alert sent: $title");
        }
    };
    foreach ($pumps as $pump) {
        $id = $pump['device'];
        $settings = pumpAlertSettings($pdo, $id);
        $pumpState = $state[$id] ?? [];

        // Switched off: the pump has no power. Straight away, at any hour; then "back on"
        $off = $pump['online'] && $pump['powerState'] === 'off';
        if ($off && $settings['switched_off'] && empty($pumpState['off_sent'])) {
            $send("{$pump['name']} plug switched off", 'The sump pump has no power! '
                . ($pump['power_lock'] === 'keep_on' ? 'Keep on is switching it back on; you\'ll get a note once it is.' : 'Switch it back on now.'),
                5, ['rotating_light', 'electric_plug']);
            $pumpState['off_sent'] = true;
        } elseif (!$off && !empty($pumpState['off_sent']) && $pump['online']) {
            $send("{$pump['name']} plug back on", 'The sump pump has power again.', 3, ['white_check_mark']);
            $pumpState['off_sent'] = false;
        }

        // Offline: not answering (or no reading) for a few minutes; once per outage, then "back online"
        $quietFor = $pump['power_updated'] ? time() - strtotime($pump['power_updated']) : PHP_INT_MAX;
        $offline = !$pump['online'] || $quietFor > PUMP_OFFLINE_MINUTES * 60;
        if ($offline && $settings['offline'] && empty($pumpState['offline_sent'])
            && ($quietFor > PUMP_OFFLINE_MINUTES * 60 || !empty($pumpState['offline_since']) && time() - $pumpState['offline_since'] >= PUMP_OFFLINE_MINUTES * 60)) {
            $send("{$pump['name']} plug offline", "It hasn't answered for " . PUMP_OFFLINE_MINUTES . " minutes, so HomeIO can't see the pump run. "
                . "The pump itself is still plugged in and should still work.", 4, ['warning', 'electric_plug']);
            $pumpState['offline_sent'] = true;
        } elseif (!$offline && !empty($pumpState['offline_sent'])) {
            $send("{$pump['name']} plug back online", 'HomeIO can see the pump again.', 3, ['white_check_mark']);
            $pumpState['offline_sent'] = false;
        }
        $pumpState['offline_since'] = $offline ? ($pumpState['offline_since'] ?? time()) : null;

        // Hasn't run: no run started for idle_hours; once per quiet spell (a new run resets it)
        $hours = (int)$settings['idle_hours'];
        $stmt = $pdo->prepare("SELECT id, started_at FROM appliance_cycles WHERE device = ? ORDER BY started_at DESC LIMIT 1");
        $stmt->execute([$id]);
        $last = $stmt->fetch(PDO::FETCH_ASSOC);
        $since = $last ? strtotime($last['started_at']) : null;
        $spell = $last ? $last['id'] : 'none';
        if ($hours > 0 && !$offline && $since !== null && time() - $since >= $hours * 3600 && ($pumpState['idle_sent'] ?? null) != $spell) {
            $send("{$pump['name']} hasn't run in $hours hours", 'Its last run was ' . date('D g:i A', $since) . '. Fine in dry weather; '
                . 'worth a check after rain or snowmelt.', 3, ['droplet']);
            $pumpState['idle_sent'] = $spell;
        }
        $state[$id] = $pumpState;
    }
    if ($state !== $before) notifySaveSetting($pdo, 'pump_alert_state', $state);
    return $sent;
}

// ---- Govee cloud allowance (api/govee.php records Govee's limit figures with every reply in govee_api_calls):
// 10,000 requests a day per account. goveeUsage() for the Services page; an alert once per day when it runs low.
const GOVEE_LOW_REMAINING = 1000;

function goveeUsage($pdo) {
    try {
        $row = $pdo->query("SELECT `X-RateLimit-Remaining` AS remaining, `X-RateLimit-Limit` AS `limit`, `X-RateLimit-Reset` AS reset
                            FROM govee_api_calls WHERE `X-RateLimit-Remaining` IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return null;  // no Govee requests recorded yet
    }
    if (!$row || !$row['limit']) return null;
    $reset = $row['reset'] ? strtotime($row['reset']) : null;
    $limit = (int)$row['limit'];
    // Past its reset time, the allowance is full again (nothing asked of Govee since)
    $remaining = $reset && $reset < time() ? $limit : (int)$row['remaining'];
    return ['remaining' => $remaining, 'limit' => $limit, 'used' => $limit - $remaining,
            'reset' => $reset && $reset > time() ? $reset : null, 'low' => $remaining < GOVEE_LOW_REMAINING];
}

// Every minute (scripts/schedule_runner.php): one alert per day when Govee requests are running low
function runGoveeLimitAlert($pdo, $log) {
    if (!notifyConfigured('system')) return 0;
    $usage = goveeUsage($pdo);
    if (!$usage || !$usage['low'] || !$usage['reset']) return 0;
    $sentFor = notifySetting($pdo, 'govee_limit_alert')['reset'] ?? null;
    if ($sentFor == $usage['reset']) return 0;  // already said so for this day
    notifySaveSetting($pdo, 'govee_limit_alert', ['reset' => $usage['reset']]);
    $ok = sendNotification('Govee requests running low', number_format($usage['remaining']) . ' of ' . number_format($usage['limit'])
        . " left for today (resets " . date('g:i A', $usage['reset']) . "). If they run out, Govee lights wait until then.", 4, ['warning'], 'system');
    if ($ok) $log->logInfoMsg('Alert sent: Govee requests running low');
    return $ok ? 1 : 0;
}

// ---- A sensor's battery is low: below the Low limit in Sensors > Config (shared/comfort_zones.php) in every reading of
// the last hour: GVH5100 sensors now and then report a battery 5 to 15% off for a few minutes. Once per battery: again only
// after it has been well above the limit (BATTERY_REPLACED_ABOVE more), so one hovering around the limit doesn't alert over
// and over. Not air conditioners' sensors (no battery) or hidden ones. settings sensor_battery_alerts: mac => {at, battery}.
const BATTERY_REPLACED_ABOVE = 20;
const BATTERY_ALERT_RETRY_SECONDS = 3600;  // an alert that couldn't be sent

function runSensorBatteryAlerts($pdo, $log) {
    if (!notifyConfigured('system')) return 0;
    require_once __DIR__ . '/comfort_zones.php';
    $low = comfortZones($pdo)['battery'][0];
    $before = $state = notifySetting($pdo, 'sensor_battery_alerts');
    $hidden = notifySetting($pdo, 'sensor_hidden');
    $hour = $pdo->prepare("SELECT COUNT(*) AS n, MIN(battery) AS lowest, MAX(battery) AS highest FROM thermometer_history
                           WHERE mac = ? AND timestamp > NOW() - INTERVAL 1 HOUR AND battery > 0");  // 0: none reported yet
    $sent = 0;
    foreach ($pdo->query("SELECT mac, COALESCE(NULLIF(display_name, ''), name) AS name, battery FROM thermometers
                          WHERE battery > 0 AND model NOT LIKE '% AC'")->fetchAll(PDO::FETCH_ASSOC) as $sensor) {
        $mac = $sensor['mac'];
        $told = $state[$mac] ?? null;
        $isLow = (int)$sensor['battery'] < $low;
        if (!$isLow && !$told) continue;
        $hour->execute([$mac]);
        $readings = $hour->fetch(PDO::FETCH_ASSOC);
        if ((int)$readings['n'] < 3) continue;
        if ($told && (int)$readings['lowest'] >= $low + BATTERY_REPLACED_ABOVE) {
            unset($state[$mac]);
            continue;
        }
        if (!$isLow || (int)$readings['highest'] >= $low || in_array($mac, $hidden, true)) continue;
        if ($told && (!empty($told['sent']) || time() - $told['at'] < BATTERY_ALERT_RETRY_SECONDS)) continue;
        $ok = sendNotification("{$sensor['name']} sensor battery low", "The {$sensor['name']} sensor's battery is at {$sensor['battery']}%. "
            . 'Replace it soon, or its readings will stop.', 3, ['battery'], 'system');
        $state[$mac] = ['at' => time(), 'battery' => (int)$sensor['battery'], 'sent' => $ok];
        if ($ok) {
            $sent++;
            $log->logInfoMsg("Alert sent: {$sensor['name']} sensor battery low ({$sensor['battery']}%)");
        }
    }
    if ($state !== $before) notifySaveSetting($pdo, 'sensor_battery_alerts', $state);
    return $sent;
}

// ---- Camera alerts (Frigate, the listener scripts/frigate_monitor.php): which objects on which
// camera send an alert, and how long one camera and object stays quiet after an alert. Settings in
// settings.camera_alerts as {cameras: {<frigate camera>: [labels]}, cooldown_minutes}.
const CAMERA_ALERT_DEFAULTS = ['cameras' => ['driveway' => ['person', 'car'], 'garage' => ['person'], 'nursery' => []],
                               'cooldown_minutes' => 5];

function cameraAlertSettings($pdo) {
    $stored = notifySetting($pdo, 'camera_alerts');
    return ['cameras' => array_merge(CAMERA_ALERT_DEFAULTS['cameras'], (array)($stored['cameras'] ?? [])),
            'cooldown_minutes' => (int)($stored['cooldown_minutes'] ?? CAMERA_ALERT_DEFAULTS['cooldown_minutes'])];
}

// Snoozed cameras: no alerts from them until then (settings.camera_snooze: {<frigate camera>: unix time}). Set in
// Configuration > Notifications > Camera alerts, or by the Snooze button on an alert (camera-snooze.php).
function cameraSnoozes($pdo) {
    return array_filter(array_map('intval', (array)notifySetting($pdo, 'camera_snooze')), fn($until) => $until > time());
}

function setCameraSnooze($pdo, $camera, $until) {  // until: unix time, or 0 to resume
    $snoozes = cameraSnoozes($pdo);
    if ($until > time()) $snoozes[$camera] = (int)$until; else unset($snoozes[$camera]);
    notifySaveSetting($pdo, 'camera_snooze', $snoozes);
    return $snoozes;
}

// The signed link behind an alert's Snooze button: it needs no login (the ntfy app opens it), works for that camera
// and number of hours only, and only for a day. The secret is made on first use and stays in the database.
function cameraSnoozeSecret($pdo) {
    $secret = notifySetting($pdo, 'camera_snooze_secret');
    if (empty($secret['key'])) {
        $secret = ['key' => bin2hex(random_bytes(32))];
        notifySaveSetting($pdo, 'camera_snooze_secret', $secret);
    }
    return $secret['key'];
}

function cameraSnoozeToken($pdo, $camera, $hours, $expires) {
    return substr(hash_hmac('sha256', "$camera|$hours|$expires", cameraSnoozeSecret($pdo)), 0, 32);
}

function cameraSnoozeUrl($pdo, $camera, $hours, $base = 'https://rotorcoder.com/homeio/') {
    $expires = time() + 86400;
    return $base . 'camera-snooze.php?' . http_build_query(['c' => $camera, 'h' => $hours, 'e' => $expires,
        't' => cameraSnoozeToken($pdo, $camera, $hours, $expires)]);
}


// Once a day (the schedule runner, at 04:35): the Govee call log (govee_api_calls, a row per cloud request) trimmed to
// GOVEE_CALL_LOG_DAYS. Only its newest row is ever read (the allowance above); it had grown to 800,000 rows. Small
// batches, so Govee commands logging their calls never wait on it.
const GOVEE_CALL_LOG_DAYS = 2;
function pruneGoveeCallLog($pdo, $log) {
    $deleted = 0;
    do {
        $count = $pdo->exec("DELETE FROM govee_api_calls WHERE date_inserted < NOW() - INTERVAL " . GOVEE_CALL_LOG_DAYS . " DAY ORDER BY id LIMIT 5000");
        $deleted += $count;
    } while ($count > 0);
    if ($deleted) $log->logInfoMsg("Govee call log: $deleted old rows deleted");
}
