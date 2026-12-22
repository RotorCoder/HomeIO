<?php
// shared/ip_intel.php - What an IP address is (2026-12-22, for Users > Demo visitors): where it is, whose network it
// belongs to, and whether it's a home connection, a phone carrier, a business, a data center, a VPN or a proxy, with a
// risk score. From proxycheck.io (HTTPS; 100 lookups a day free without a key, $config['proxycheck_key'] for more),
// asked once per address and kept 30 days in ip_intel, so a list shows straight away the next time.
// Only public addresses are looked up; the address is the only thing sent.

const IP_INTEL_KEEP_DAYS = 30;
const IP_INTEL_MAX_LOOKUPS = 15;  // new lookups per page view (the rest fill in on the next one)

function ensureIpIntelTable($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS ip_intel (
        ip VARCHAR(45) NOT NULL PRIMARY KEY,
        data JSON NULL,
        fetched_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

// Intel for many addresses at once: [ip => intel or null]. Cached ones straight away; up to IP_INTEL_MAX_LOOKUPS new.
function ipIntelMany($pdo, array $ips) {
    ensureIpIntelTable($pdo);
    $public = array_values(array_unique(array_filter($ips, fn($ip) =>
        filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))));
    $out = [];
    if (!$public) return $out;
    $marks = implode(',', array_fill(0, count($public), '?'));
    $stmt = $pdo->prepare("SELECT ip, data FROM ip_intel WHERE ip IN ($marks) AND fetched_at > NOW() - INTERVAL " . IP_INTEL_KEEP_DAYS . " DAY");
    $stmt->execute($public);
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $ip => $data) $out[$ip] = json_decode((string)$data, true);
    $lookups = 0;
    foreach ($public as $ip) {
        if (array_key_exists($ip, $out) || $lookups >= IP_INTEL_MAX_LOOKUPS) continue;
        $lookups++;
        $data = ipIntelFetch($ip);
        if ($data === null) continue;  // the service didn't answer: try again next time
        $pdo->prepare("REPLACE INTO ip_intel (ip, data, fetched_at) VALUES (?, ?, NOW())")->execute([$ip, json_encode($data)]);
        $out[$ip] = $data;
    }
    return $out;
}

function ipIntelFetch($ip) {
    global $config;
    $url = 'https://proxycheck.io/v2/' . rawurlencode($ip) . '?vpn=1&asn=1&risk=1'
         . (!empty($config['proxycheck_key']) ? '&key=' . rawurlencode($config['proxycheck_key']) : '');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3,
                            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'HomeIO']);
    $body = curl_exec($ch);
    $json = is_string($body) ? json_decode($body, true) : null;
    $r = $json[$ip] ?? null;
    if (!is_array($r)) {
        error_log('HomeIO IP lookup failed for ' . $ip . ': ' . ($json['message'] ?? curl_error($ch) ?: 'no answer'));
        return null;
    }
    $pick = fn($k) => isset($r[$k]) && is_scalar($r[$k]) && $r[$k] !== '' ? (string)$r[$k] : null;
    return [
        'city' => $pick('city'), 'region' => $pick('region'), 'regioncode' => $pick('regioncode'), 'country' => $pick('country'),
        'isocode' => $pick('isocode'), 'postcode' => $pick('postcode'), 'timezone' => $pick('timezone'),
        'asn' => $pick('asn'), 'range' => $pick('range'), 'provider' => $pick('provider'), 'organisation' => $pick('organisation'),
        // type: Residential, Wireless (a phone carrier), Business, Hosting (a data center), VPN, ...
        'type' => $pick('type'), 'proxy' => ($r['proxy'] ?? '') === 'yes', 'risk' => isset($r['risk']) ? (int)$r['risk'] : null,
        'operator' => is_array($r['operator'] ?? null) ? ($r['operator']['name'] ?? null) : null,  // a VPN's name, if known
    ];
}
