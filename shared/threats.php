<?php
// threats.php - Internet threats: the UniFi gateway's threat detection (IDS/IPS) alerts, as summed up every minute by
// /usr/local/sbin/homeio-unifi-clients into /var/lib/homeio-unifi/threats.json (deploy/homeio-unifi-clients).
// The Internet Threats page (js/threats.js, api/index.php internet-threats) shows them; runThreatAlerts() sends a
// Security phone alert for new high-severity ones (the schedule runner, every minute).

const THREATS_FILE = '/var/lib/homeio-unifi/threats.json';
const THREAT_ALERT_GAP_SECONDS = 600;  // new high-severity alerts within this of the last phone alert wait for the next

// Web requests from the internet that this server refused or couldn't find (probes for secrets, admin pages...),
// from /usr/local/sbin/homeio-web-probes (every 5 minutes; deploy/homeio-web-probes). For a chosen period
// (shared/history_period.php) it's summed up here from the requests of its days, as periods.chosen.
function webProbeReport($period = null) {
    $report = json_decode(@file_get_contents('/var/lib/homeio-web/probes.json') ?: 'null', true);
    if (!is_array($report)) return null;
    if ($period) $report['periods'] = ['chosen' => webProbePeriod($period)];
    return $report;
}

// The same figures homeio-web-probes makes for its periods. Its days: [[time, address, country, method, path, status, probe], ...]
function webProbePeriod(array $period) {
    $sum = ['requests' => 0, 'refused' => 0, 'not_found' => 0, 'other_failed' => 0, 'served' => 0, 'probes' => 0];
    $byIp = $ipPaths = $ipCountry = $paths = $pathStatus = $pathProbe = $countries = $countryIps = $recent = [];
    for ($day = date('Y-m-d', $period['start']); $day <= date('Y-m-d', $period['end'] - 1); $day = date('Y-m-d', strtotime("$day +1 day"))) {
        foreach (json_decode(@file_get_contents("/var/lib/homeio-web/days/$day.json") ?: '[]', true) ?: [] as [$t, $ip, $country, $method, $path, $status, $probe]) {
            if ($t < $period['start'] || $t >= $period['end']) continue;
            $sum['requests']++;
            $sum[in_array($status, [401, 403], true) ? 'refused' : ($status === 404 ? 'not_found' : ($status >= 400 ? 'other_failed' : 'served'))]++;
            if ($probe) $sum['probes']++;
            $byIp[$ip] = ($byIp[$ip] ?? 0) + 1;
            $ipCountry[$ip] = $country;
            $countries[$country ?? '??'] = ($countries[$country ?? '??'] ?? 0) + 1;
            $countryIps[$country ?? '??'][$ip] = true;
            if ($status < 400) continue;
            $plain = explode('?', $path)[0];
            $paths[$plain] = ($paths[$plain] ?? 0) + 1;
            $pathStatus[$plain][$status] = ($pathStatus[$plain][$status] ?? 0) + 1;
            $pathProbe[$plain] = ($pathProbe[$plain] ?? false) || $probe;
            $ipPaths[$ip][$plain] = ($ipPaths[$ip][$plain] ?? 0) + 1;
            $recent[] = [$t, $ip, $country, $method, $path, $status];
        }
        $recent = array_slice($recent, -100);  // (each day's are in order)
    }
    $top = function (array $counts, int $n) { arsort($counts); return array_slice($counts, 0, $n, true); };
    $rows = fn(array $counts, callable $row) => array_map($row, array_map('strval', array_keys($counts)), $counts);
    return $sum + ['addresses' => count($byIp),
        'paths' => $rows($top($paths, 25), fn($p, $n) => [$p, $n, (object)$pathStatus[$p], $pathProbe[$p]]),
        'addresses_top' => $rows($top($byIp, 15), fn($ip, $n) => [$ip, $ipCountry[$ip], $n, array_map('strval', array_keys($top($ipPaths[$ip] ?? [], 3)))]),
        'countries' => $rows($top($countries, 20), fn($c, $n) => [$c, $n, count($countryIps[$c])]),
        'recent' => array_reverse($recent)];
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
