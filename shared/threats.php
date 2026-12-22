<?php
// threats.php - Internet threats: the UniFi gateway's threat detection (IDS/IPS) alerts, as summed up every minute by
// /usr/local/sbin/homeio-unifi-clients into /var/lib/homeio-unifi/threats.json (deploy/homeio-unifi-clients).
// The Internet Threats page (js/threats.js, api/index.php internet-threats) shows them; runThreatAlerts() sends a
// Security phone alert for new high-severity ones (the schedule runner, every minute).

const THREATS_FILE = '/var/lib/homeio-unifi/threats.json';
const THREAT_ALERT_GAP_SECONDS = 600;  // new high-severity alerts within this of the last phone alert wait for the next

// Web requests from the internet that this server refused or couldn't find (probes for secrets, admin pages...),
// from /usr/local/sbin/homeio-web-probes (every 5 minutes; deploy/homeio-web-probes)
function webProbeReport() {
    $report = json_decode(@file_get_contents('/var/lib/homeio-web/probes.json') ?: 'null', true);
    return is_array($report) ? $report : null;
}

function threatReport() {
    $report = json_decode(@file_get_contents(THREATS_FILE) ?: 'null', true);
    if (!is_array($report)) return null;
    // Left out entirely (2026-12-22, the owner's choice): internet-wide scanners knocking on this server from outside.
    // UniFi calls them "Threat detected (known destination client)": a scanning service on its threat list (Palo Alto
    // Networks, Shadowserver...) contacting the forwarded web ports. They get nothing (non-US addresses are dropped,
    // probes are blacked out, HomeIO needs a sign-in), and the USG can't block them without falling over. Anything
    // else still shows and alerts - including a device inside the network contacting a known-bad address.
    $report['alerts'] = array_values(array_filter($report['alerts'] ?? [], fn($a) => !threatIsInboundScanner($a)));
    return $report;
}

function threatIsInboundScanner(array $a) {
    if (stripos((string)($a['signature'] ?? ''), 'known destination client') === false) return false;
    $src = (string)($a['src_ip'] ?? '');
    // From outside the network (a public address), to one of ours
    return filter_var($src, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

// Once: Security alerts go to whoever already gets System alerts
function ensureSecurityCategory($pdo) {
    if (notifySetting($pdo, 'security_category_added')) return;
    $recipients = notifyRecipients();
    foreach ($recipients as &$r) {
        if (in_array('system', $r['categories'] ?? [], true) && !in_array('security', $r['categories'], true)) $r['categories'][] = 'security';
    }
    unset($r);
    notifySaveSetting($pdo, 'ntfy_recipients', $recipients);
    notifySaveSetting($pdo, 'security_category_added', true);
}

// Every minute: one phone alert for the high-severity alerts (severity 1) that came in since the last look, at most
// one every THREAT_ALERT_GAP_SECONDS (those in between join the next). The first run only notes where things stand.
function runThreatAlerts($pdo, $log) {
    try {
        $report = threatReport();
        if (!$report) return;
        ensureSecurityCategory($pdo);
        $state = notifySetting($pdo, 'threat_alert_state');
        $newest = max(array_merge([0], array_column($report['alerts'], 'time')));
        if (!isset($state['seen'])) {
            notifySaveSetting($pdo, 'threat_alert_state', ['seen' => $newest, 'sent_at' => 0]);
            return;
        }
        if (time() - ($state['sent_at'] ?? 0) < THREAT_ALERT_GAP_SECONDS) return;
        $new = array_values(array_filter($report['alerts'], fn($a) => $a['time'] > $state['seen'] && (int)($a['severity'] ?? 9) === 1));
        if ($new) {
            usort($new, fn($a, $b) => $b['time'] <=> $a['time']);
            $a = $new[0];
            $from = $a['src_ip'] . ($a['src_country'] ? " ({$a['src_country']})" : '');
            $to = $a['device'] ?? $a['dst_ip'] ?? 'your network';
            $what = ($a['action'] ?? '') === 'blocked' ? 'Blocked' : 'Detected (not blocked)';
            $more = count($new) > 1 ? ' and ' . (count($new) - 1) . ' more' : '';
            if (notifyConfigured('security')) {
                sendNotification('Internet threat', "$what: " . ($a['signature'] ?? 'a threat') . " from $from to $to$more. "
                    . 'See Configuration > Internet Threats.', 4, ['shield', 'warning'], 'security');
            }
            $log->logInfoMsg('Threat alert: ' . count($new) . ' high-severity');
            $state['sent_at'] = time();
        }
        $state['seen'] = max($state['seen'], $newest);
        notifySaveSetting($pdo, 'threat_alert_state', $state);
    } catch (Throwable $e) {
        $log->logErrorMsg('Threat alerts: ' . $e->getMessage());
    }
}
