<?php
// ups_monitor.php - Watches the server's UPS for power cuts (homeio-ups.service). Every UPS_CHECK_SECONDS it reads
// the UPS through NUT (shared/ups.php):
// - on battery: an outage is recorded (power_outages) and noted in Activity; still on battery after
//   UPS_ALERT_SECONDS (a flicker isn't worth a phone alert), a "Power is out" alert (Power, shared/notify.php)
// - power back: the outage's length recorded, noted in Activity, and a "Power is back" alert if one went out
// - low battery: an urgent alert (NUT's upsmon is about to shut the server down cleanly)
// - "replace battery" from the UPS: an alert once a day; the UPS unreadable for UPS_LOST_SECONDS: an alert once
// The UPS is published on MQTT too (homeio/state/ups, retained) for anything that wants it live.
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/notify.php';
require_once __DIR__ . '/../shared/activity.php';
require_once __DIR__ . '/../shared/mqtt.php';
require_once __DIR__ . '/../shared/ups.php';
$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

const UPS_CHECK_SECONDS = 2;
const UPS_ALERT_SECONDS = 5;    // on battery this long before the phone is told
const UPS_LOST_SECONDS = 60;    // unreadable this long: told once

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

function powerActivity($pdo, $label) {
    logActivity($pdo, 'auto', 'Power', 'power', 'ups', 'Power', ['name' => 'power', 'label' => $label]);
}

while (true) {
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
                $outage = ['id' => $pdo->lastInsertId(), 'started' => $now, 'alerted' => 0, 'lowest_charge' => $ups['charge']];
                $log->logInfoMsg("On battery ({$ups['charge']}%)");
                powerActivity($pdo, 'went out: the server is on its UPS battery');
            }
            if ($ups['charge'] !== null && ($outage['lowest_charge'] === null || $ups['charge'] < $outage['lowest_charge'])) {
                $outage['lowest_charge'] = $ups['charge'];
                $pdo->prepare("UPDATE power_outages SET lowest_charge = ? WHERE id = ?")->execute([$ups['charge'], $outage['id']]);
            }
            if (!$outage['alerted'] && $now - $outage['started'] >= UPS_ALERT_SECONDS) {
                $outage['alerted'] = 1;
                $pdo->prepare("UPDATE power_outages SET alerted = 1 WHERE id = ?")->execute([$outage['id']]);
                sendNotification('Power is out', "The server is running on its UPS battery ({$ups['charge']}%, about "
                    . "{$ups['runtime_minutes']} min at this load). If the generator takes over, it'll say power is back.",
                    4, ['zap', 'warning'], 'power');
            }
            if ($ups['low_battery'] && !$lowAlerted) {
                $lowAlerted = true;
                $log->logErrorMsg("Low battery ({$ups['charge']}%)");
                powerActivity($pdo, "UPS battery low ({$ups['charge']}%): the server is shutting down");
                sendNotification('UPS battery low', "The server's UPS is down to {$ups['charge']}%. The server is shutting down "
                    . 'cleanly and starts again when power returns.', 5, ['rotating_light', 'zap'], 'power');
            }
        } elseif ($outage) {
            $seconds = $now - $outage['started'];
            $pdo->prepare("UPDATE power_outages SET ended_at = NOW(), seconds = ? WHERE id = ?")->execute([$seconds, $outage['id']]);
            $log->logInfoMsg('Power back after ' . powerDurationText($seconds));
            powerActivity($pdo, 'came back after ' . powerDurationText($seconds));
            if ($outage['alerted']) {
                sendNotification('Power is back', 'Power came back after ' . powerDurationText($seconds)
                    . " (utility or generator). The UPS battery got down to {$outage['lowest_charge']}%.", 3, ['zap', 'white_check_mark'], 'power');
            }
            $outage = null;
            $lowAlerted = false;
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
        try { $pdo = notifyPdo(); } catch (Throwable $e2) { /* next time */ }
    }
    sleep(UPS_CHECK_SECONDS);
}
