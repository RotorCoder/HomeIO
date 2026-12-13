<?php
// certs.php - The HTTPS certificates this server hands out, checked the way a browser sees them: each site and port
// is asked for its certificate over TLS (on 127.0.0.1, with the site's name), and its expiry read. Certbot renews them
// (port 80 must stay forwarded for its checks) and /usr/local/sbin/homeio-copy-certs passes rotorcoder.com's to
// Frigate and Zigbee2MQTT. A renewal that fails silently (as rotorcoder.com's did in December 2026, with port 80 not
// forwarded) shows here weeks ahead: runCertificateAlerts() (the schedule runner) sends a System alert once a day for
// any with less than CERT_WARN_DAYS left; the Server page lists them all (system-stats).

const CERT_WARN_DAYS = 20;
const CERT_ENDPOINTS = [
    ['rotorcoder.com', 443, 'HomeIO and rotorcoder.com'],
    ['mittencoder.com', 443, 'mittencoder.com'],
    ['melandsteve.com', 443, 'melandsteve.com'],
    ['rotorcoder.com', 8443, 'File Browser'],
    ['rotorcoder.com', 8971, 'Frigate'],
    ['rotorcoder.com', 8090, 'Zigbee2MQTT'],
];

// [{name, label, port, expires (unix), days, issuer, error}] for each, as served now
function certificateStatus() {
    $result = [];
    foreach (CERT_ENDPOINTS as [$host, $port, $label]) {
        $item = ['name' => $host, 'port' => $port, 'label' => $label, 'expires' => null, 'days' => null, 'error' => null];
        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'peer_name' => $host, 'SNI_enabled' => true,
                                                    'verify_peer' => false, 'verify_peer_name' => false]]);
        $socket = @stream_socket_client("ssl://127.0.0.1:$port", $errno, $errstr, 3, STREAM_CLIENT_CONNECT, $context);
        if ($socket) {
            $cert = openssl_x509_parse(stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null);
            fclose($socket);
            if ($cert) {
                $item['expires'] = $cert['validTo_time_t'];
                $item['days'] = (int)floor(($cert['validTo_time_t'] - time()) / 86400);
                $names = array_map(fn($n) => trim(substr($n, 4)), array_filter(explode(',', $cert['extensions']['subjectAltName'] ?? ''),
                    fn($n) => str_starts_with(trim($n), 'DNS:')));
                if (!in_array($host, $names, true)) $item['error'] = 'certificate is for ' . ($names ? implode(', ', $names) : 'another name');
            } else {
                $item['error'] = 'no certificate';
            }
        } else {
            $item['error'] = "not answering ($errstr)";
        }
        $result[] = $item;
    }
    return $result;
}

// Once a day (09:05): a System alert listing any certificate close to expiry, wrong or not answering
function runCertificateAlerts($pdo, $log) {
    try {
        $problems = [];
        foreach (certificateStatus() as $c) {
            $where = "{$c['label']} ({$c['name']}" . ($c['port'] !== 443 ? ":{$c['port']}" : '') . ')';
            if ($c['error']) $problems[] = "$where: {$c['error']}";
            elseif ($c['days'] < CERT_WARN_DAYS) $problems[] = "$where: expires in {$c['days']} days (" . date('M j', $c['expires']) . ')';
        }
        if (!$problems) return;
        $log->logErrorMsg('Certificates: ' . implode('; ', $problems));
        sendNotification('HTTPS certificate problem', implode("\n", $problems)
            . "\nCertbot should have renewed by now: check that port 80 is forwarded to the server.", 4, ['lock', 'warning'], 'system');
    } catch (Throwable $e) {
        $log->logErrorMsg('Certificate check: ' . $e->getMessage());
    }
}
