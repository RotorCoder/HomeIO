<?php
// ip_guard.php - HomeIO's side of the automatic blackout (homeio-autoban, deploy/homeio-autoban; 2026-12-19):
// - ipGuardState(): the blocks now, recent history and the allowlist (/var/lib/homeio-ban/state.json, read only)
// - ipGuardRequest(): ask the blocker to block / unblock / allow / un-allow an address (a file in its inbox)
// - ipGuardCountryAllowed(): login.php's own US-only check, a second wall behind the firewall's (homeio-geoblock): the
//   same ranges, written by the blocker as a PHP array of sorted [low, high] integers
// The Network page's Threats tab shows and changes these (api/index.php ip-blocks, js/threats.js); runBanAlerts() sends
// a Security alert when someone is blocked for failed sign-ins.

const IP_GUARD_DIR = '/var/lib/homeio-ban';

function ipGuardState() {
    $state = json_decode(@file_get_contents(IP_GUARD_DIR . '/state.json') ?: 'null', true);
    if (!is_array($state)) return null;
    $state['bans'] = array_values($state['bans'] ?? []);  // permanent: until unblocked
    usort($state['bans'], fn($a, $b) => $b['at'] <=> $a['at']);
    $state['history'] = array_reverse($state['history'] ?? []);
    $state['running'] = trim((string)@shell_exec('systemctl is-active homeio-autoban 2>/dev/null')) === 'active';
    unset($state['offences']);
    return $state;
}

function ipGuardRequest(string $action, string $ip, array $extra = []) {
    if (!in_array($action, ['block', 'unblock', 'allow', 'unallow'], true)) throw new Exception('Unknown action');
    $ip = trim($ip);
    $plain = preg_replace('#/\d+$#', '', $ip);
    if (!filter_var($plain, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) throw new Exception('Enter an IPv4 address (or a range like 1.2.3.0/24 to allow)');
    if ($action === 'block' && $plain !== $ip) throw new Exception('Block one address at a time');
    if ($action === 'block' && !filter_var($plain, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        throw new Exception('That address is on a private network: it is never blocked');
    }
    $file = IP_GUARD_DIR . '/inbox/' . microtime(true) . '-' . bin2hex(random_bytes(4)) . '.json';
    if (@file_put_contents($file, json_encode(['action' => $action, 'ip' => $ip] + $extra)) === false) {
        throw new Exception('The blocker isn\'t taking requests (homeio-autoban)');
    }
    // It picks requests up every 2 s and deletes the file once done: wait for that, so the answer shows the change
    for ($i = 0; $i < 40 && file_exists($file); $i++) usleep(200000);
    if (file_exists($file)) throw new Exception('The blocker hasn\'t picked that up yet (is homeio-autoban running?)');
    usleep(300000);
}

// Is this address in the allowed countries (the US) or a private network? true when the list can't be read (the
// firewall still filters), so a missing file never locks everyone out
function ipGuardCountryAllowed(string $ip) {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return true;  // IPv6: this server has none public
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return true;
    static $ranges = null;
    if ($ranges === null) {
        $file = IP_GUARD_DIR . '/geo_allowed.php';
        $ranges = is_readable($file) ? (include $file) : false;
    }
    if (!is_array($ranges) || !$ranges) return true;
    $n = ip2long($ip);
    $lo = 0;
    $hi = count($ranges) - 1;
    while ($lo <= $hi) {
        $mid = ($lo + $hi) >> 1;
        if ($n < $ranges[$mid][0]) $hi = $mid - 1;
        elseif ($n > $ranges[$mid][1]) $lo = $mid + 1;
        else return true;
    }
    return false;
}

// Every minute (scripts/schedule_runner.php, beside runThreatAlerts): a Security alert for each address blocked for
// failed sign-ins since the last look (probing bots are blocked quietly: there are many every day)
function runBanAlerts($pdo, $log) {
    try {
        $state = ipGuardState();
        if (!$state) return;
        $seen = (int)(notifySetting($pdo, 'ban_alerts_seen')['at'] ?? 0);
        $newest = $seen;
        foreach (array_reverse($state['history']) as $entry) {
            if (($entry['at'] ?? 0) <= $seen) continue;
            $newest = max($newest, (int)$entry['at']);
            if ($seen === 0 || ($entry['reason'] ?? '') !== 'login') continue;  // the first run only notes where things stand
            sendNotification('Blocked a sign-in attacker',
                "{$entry['ip']}" . (!empty($entry['country']) ? " ({$entry['country']})" : '') . " is blocked for good: "
                . "{$entry['detail']}. Network › Threats to unblock it.",
                3, ['no_entry', 'lock'], 'security');
            $log->logInfoMsg("Ban alert: {$entry['ip']} {$entry['detail']}");
        }
        if ($newest !== $seen) notifySaveSetting($pdo, 'ban_alerts_seen', ['at' => $newest]);
    } catch (Throwable $e) {
        $log->logErrorMsg('Ban alerts: ' . $e->getMessage());
    }
}
