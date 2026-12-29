<?php
// ups_monitor.php - Watches the server's UPS for power cuts (homeio-ups.service). Every UPS_CHECK_SECONDS it reads
// the UPS through NUT (shared/ups.php):
// - on battery: an outage is recorded (power_outages) and noted in Activity; still on battery after
//   UPS_ALERT_SECONDS (a flicker isn't worth a phone alert), a "Power is out" alert (Power, shared/notify.php; urgent, so it comes through a blackout)
// - power back: the outage's length recorded, noted in Activity, and a "Power is back" alert if one went out
// - low battery: an urgent alert (NUT's upsmon is about to shut the server down cleanly)
// - "replace battery" from the UPS: an alert once a day; the UPS unreadable for UPS_LOST_SECONDS: an alert once
// The UPS is published on MQTT too (homeio/state/ups, retained) for anything that wants it live.
// It also watches the generator's Mobile Link Wi-Fi module (shared/generator.php): off the network for
// GENERATOR_ALERT_SECONDS, a Power alert once; back on, another. And the Bluetooth adapters (shared/bluetooth.php): one
// not working for a few minutes is a System alert. And the house's power line as the plugs measure it
// (shared/line_power.php, Electricity > House power): frequency (or voltage) out of range for a while is a Power alert.
// After an outage it tells when the house is back on the utility from the generator (utilityWatch there).
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/notify.php';
require_once __DIR__ . '/../shared/activity.php';
require_once __DIR__ . '/../shared/mqtt.php';
require_once __DIR__ . '/../shared/ups.php';
require_once __DIR__ . '/../shared/generator.php';
require_once __DIR__ . '/../shared/bluetooth.php';
require_once __DIR__ . '/../shared/line_power.php';
$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

const UPS_CHECK_SECONDS = 2;
const UPS_ALERT_SECONDS = 5;    // on battery this long before the phone is told
const BACK_ALERT_WAIT_SECONDS = 900;  // "Power is back" waits this long at most for the internet to answer
const UPS_LOST_SECONDS = 60;    // unreadable this long: told once
const GENERATOR_CHECK_SECONDS = 30;
const GENERATOR_ALERT_SECONDS = 600;  // the generator's Wi-Fi gone this long before the phone is told

$log->logInfoMsg('Starting UPS monitor');
$pdo = notifyPdo();
ensurePowerOutageTable($pdo);
ensurePowerCategory($pdo);

// Carried on from before a restart: an outage still open
$outage = $pdo->query("SELECT id, UNIX_TIMESTAMP(started_at) AS started, alerted, lowest_charge FROM power_outages
                       WHERE ended_at IS NULL ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
$lowAlerted = false;
$lastSeen = time();
$lostAlerted = false;
$replaceAlertedDay = null;
$published = null;
$backMessage = null;  // a "Power is back" alert waiting for the internet, until $backUntil
$backUntil = 0;

// The generator's Wi-Fi module: told once when it has been off the network for GENERATOR_ALERT_SECONDS, and again when
// it's back. The "offline since" time is kept in settings so a restart neither forgets nor repeats an alert.
$nextGeneratorCheck = 0;
$nextBluetoothCheck = 0;
$nextLineCheck = 0;
$nextUtilityCheck = 0;
function generatorWatch($pdo, $outage, $log) {
    $wifi = generatorWifi();
    if (!$wifi || !$wifi['known'] || !$wifi['fresh']) return;  // no evidence either way
    $state = notifySetting($pdo, 'generator_wifi') ?: ['offline_since' => null, 'alerted' => false];
    $now = time();
    if ($wifi['online']) {
        if (!empty($state['alerted'])) {
            $gone = powerDurationText($now - (int)$state['offline_since']);
            $log->logInfoMsg("Generator Wi-Fi back after $gone");
            powerActivity($pdo, "generator's Wi-Fi is back (gone $gone)");
            sendNotification('Generator back online', "The generator's Mobile Link Wi-Fi is back on the network after $gone.",
                2, ['white_check_mark'], 'power');
        }
        if ($state['offline_since'] !== null || !empty($state['alerted'])) notifySaveSetting($pdo, 'generator_wifi', ['offline_since' => null, 'alerted' => false]);
        return;
    }
    if ($state['offline_since'] === null) {
        $state['offline_since'] = $now;
        notifySaveSetting($pdo, 'generator_wifi', $state);
    }
    if (empty($state['alerted']) && $now - (int)$state['offline_since'] >= GENERATOR_ALERT_SECONDS) {
        $state['alerted'] = true;
        notifySaveSetting($pdo, 'generator_wifi', $state);
        $gone = powerDurationText($now - (int)$state['offline_since']);
        $log->logErrorMsg("Generator Wi-Fi gone for $gone");
        powerActivity($pdo, "generator's Wi-Fi has been off the network for $gone");
        sendNotification('Generator offline', "The generator's Mobile Link Wi-Fi has been off the network for $gone. "
            . ($outage ? 'Power is out right now: check that the generator is running. ' : '')
            . 'If the Mobile Link app shows it offline too, the generator\'s controller or Wi-Fi module may have lost power '
            . '(check its breaker), or Wi-Fi in the garage may be down.', $outage ? 4 : 3, ['warning', 'zap'], 'power');
    }
}

function measureBattery($pdo, $outage, $seconds, $log) {
    if (!isset($outage['charge_from']) || $outage['lowest_charge'] === null) return;
    $loads = $outage['loads'] ?? [];
    $test = upsSaveBatteryTest($pdo, $seconds, (int)$outage['charge_from'], (int)$outage['lowest_charge'],
        $loads ? array_sum($loads) / count($loads) : null, $outage['rated_full'] ?? null);
    if ($test) $log->logInfoMsg("Battery measured: {$test['pct_per_second']} %/s at {$test['load']}% load, full "
        . powerDurationText($test['full_seconds']) . ($test['health'] !== null ? ", health {$test['health']}%" : ''));
}

function internetAnswers() {
    $socket = @fsockopen('ssl://' . parse_url(NOTIFY_DEFAULT_SERVER, PHP_URL_HOST), 443, $errno, $error, 3);
    if ($socket) fclose($socket);
    return (bool)$socket;
}

function powerActivity($pdo, $label) {
    logActivity($pdo, 'auto', 'Power', 'power', 'ups', 'Power', ['name' => 'power', 'label' => $label]);
}

while (true) {
    try { $pdo = notifyPdo(); } catch (Throwable $e) { /* the database is restarting: each check below says so, and it's tried again next time */ }
    flushHeldAlerts();  // alerts held during the startup quiet (shared/notify.php) go out as soon as it's over
    if (time() >= $nextBluetoothCheck) {
        $nextBluetoothCheck = time() + 60;
        try {
            bluetoothWatch($pdo, $log);
        } catch (Throwable $e) {
            $log->logErrorMsg('Bluetooth watch: ' . $e->getMessage());
        }
    }
    if (time() >= $nextLineCheck) {
        $nextLineCheck = time() + 5;
        try {
            lineWatch($pdo, $log);
        } catch (Throwable $e) {
            $log->logErrorMsg('Line watch: ' . $e->getMessage());
        }
    }
    if (!$outage && time() >= $nextUtilityCheck) {
        $nextUtilityCheck = time() + 60;
        try {
            utilityWatch($pdo, $log);
        } catch (Throwable $e) {
            $log->logErrorMsg('Utility watch: ' . $e->getMessage());
        }
    }
    if (time() >= $nextGeneratorCheck) {
        $nextGeneratorCheck = time() + GENERATOR_CHECK_SECONDS;
        try {
            generatorWatch($pdo, $outage, $log);
        } catch (Throwable $e) {
            $log->logErrorMsg('Generator watch: ' . $e->getMessage());
        }
    }
    try {
        $ups = upsSummary(upsQuery());
        $now = time();
        if (!$ups) {
            if (!$lostAlerted && $now - $lastSeen >= UPS_LOST_SECONDS) {
                $lostAlerted = true;
                $log->logErrorMsg("Can't read the UPS");
                sendNotification("Can't read the UPS", "HomeIO hasn't heard from the server's UPS for a minute (USB cable, or the NUT driver). "
                    . 'Power cuts won\'t be noticed until it\'s back.', 3, ['electric_plug', 'warning'], 'power');
            }
            sleep(UPS_CHECK_SECONDS);
            continue;
        }
        if ($lostAlerted) {
            $log->logInfoMsg('UPS readable again');
            sendNotification('UPS back', 'HomeIO can read the server\'s UPS again.', 2, ['electric_plug'], 'power');
        }
        $lastSeen = $now;
        $lostAlerted = false;

        if ($ups['on_battery']) {
            if (!$outage) {
                $pdo->prepare("INSERT INTO power_outages (started_at, lowest_charge) VALUES (NOW(), ?)")->execute([$ups['charge']]);
                $outage = ['id' => $pdo->lastInsertId(), 'started' => $now, 'alerted' => 0, 'lowest_charge' => $ups['charge'],
                           // for measuring the battery (shared/ups.php upsSaveBatteryTest): where it started, what the UPS
                           // promised for a full battery, and the load through the spell
                           'charge_from' => $ups['charge'], 'loads' => [],
                           'rated_full' => $ups['charge'] && $ups['runtime_seconds'] ? (int)round($ups['runtime_seconds'] * 100 / $ups['charge']) : null];
                $log->logInfoMsg("On battery ({$ups['charge']}%)");
                powerActivity($pdo, 'went out: the server is on its UPS battery');
            }
            if ($ups['load'] !== null) $outage['loads'][] = $ups['load'];
            if ($ups['charge'] !== null && ($outage['lowest_charge'] === null || $ups['charge'] < $outage['lowest_charge'])) {
                $outage['lowest_charge'] = $ups['charge'];
                $pdo->prepare("UPDATE power_outages SET lowest_charge = ? WHERE id = ?")->execute([$ups['charge'], $outage['id']]);
            }
            if (!$outage['alerted'] && $now - $outage['started'] >= UPS_ALERT_SECONDS) {
                $outage['alerted'] = 1;
                $pdo->prepare("UPDATE power_outages SET alerted = 1 WHERE id = ?")->execute([$outage['id']]);
                // How long it lasts, as measured on this battery (never the UPS's own guess: far too long)
                $measured = upsWithMeasured($pdo, $ups)['measured'] ?? null;
                $left = $measured ? ', about ' . powerDurationText($measured['to_shutdown_seconds']) . ' before the server shuts down, as measured'
                                  : '';
                sendNotification('Power is out', "The server is running on its UPS battery ({$ups['charge']}%$left). "
                    . "If the generator takes over, it'll say power is back (not during your blackout hours).", 5, ['zap', 'warning'], 'power');
            }
            if ($ups['low_battery'] && !$lowAlerted) {
                $lowAlerted = true;
                measureBattery($pdo, $outage, $now - $outage['started'], $log);  // now: the server is about to be shut down
                $log->logErrorMsg("Low battery ({$ups['charge']}%)");
                powerActivity($pdo, "UPS battery low ({$ups['charge']}%): the server is shutting down");
                sendNotification('UPS battery low', "The server's UPS is down to {$ups['charge']}%. The server is shutting down "
                    . 'cleanly and starts again when power returns.', 5, ['rotating_light', 'zap'], 'power');
            }
        } elseif ($outage) {
            $seconds = $now - $outage['started'];
            $pdo->prepare("UPDATE power_outages SET ended_at = NOW(), seconds = ? WHERE id = ?")->execute([$seconds, $outage['id']]);
            $log->logInfoMsg('Power back after ' . powerDurationText($seconds));
            // Long enough with a big enough drop: a new measurement of the battery (one that ran it down to the shutdown was
            // measured then: what's needed for it isn't kept over a restart)
            measureBattery($pdo, $outage, $seconds, $log);
            powerActivity($pdo, 'came back after ' . powerDurationText($seconds));
            if ($outage['alerted']) {
                $backMessage = 'Power came back after ' . powerDurationText($seconds)
                    . " (utility or generator). The UPS battery got down to {$outage['lowest_charge']}%.";
                $backUntil = $now + BACK_ALERT_WAIT_SECONDS;
            }
            $outage = null;
            $lowAlerted = false;
        }

        // Once the internet answers: after a shutdown the server is often up before the network is
        if ($backMessage !== null && ($now >= $backUntil || internetAnswers())) {
            $message = $backMessage;
            $backMessage = null;
            sendNotification('Power is back', $message, 3, ['zap', 'white_check_mark'], 'power');
        }

        if ($ups['replace_battery'] && $replaceAlertedDay !== date('Y-m-d')) {
            $replaceAlertedDay = date('Y-m-d');
            sendNotification('Replace the UPS battery', "The server's UPS says its battery needs replacing.", 3, ['battery'], 'power');
        }

        // Published when something shown changes (the charge and minutes move a little all the time)
        $shown = json_encode($ups);
        if ($shown !== $published) {
            $published = $shown;
            homeioPublish('homeio/state/ups', $shown, true);
        }
    } catch (Throwable $e) {
        $log->logErrorMsg('UPS monitor: ' . $e->getMessage());
    }
    sleep(UPS_CHECK_SECONDS);
}
