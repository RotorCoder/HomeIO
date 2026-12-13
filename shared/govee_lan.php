<?php
// govee_lan.php - Govee's local LAN API: lights with "LAN Control" switched on in the Govee app answer on the home
// network, so HomeIO controls and reads them directly (a few milliseconds, no cloud, no daily limit). Others, and any
// that stop answering, go through Govee's cloud API as before (api/govee.php).
//
// The protocol is JSON over UDP:
//   scan      -> device port 4001 (multicast 239.255.255.250, or each address of a routed subnet); replies come to 4002
//   devStatus, turn, brightness, colorwc -> the device's port 4003; a devStatus reply comes to 4002
// Every reply arrives on this server's port 4002 (the firewall allows it from the LAN and the IoT network), so one
// process at a time holds that port (a lock file), and an exchange takes milliseconds.
//
// Where each device is: the govee_lan table (device id -> address), refreshed by goveeLanDiscover() every few minutes
// and whenever a known device stops answering. Subnets to scan: $config['govee_lan_scan'] (e.g. ['192.168.10.0/24']).

const GOVEE_LAN_REPLY_PORT = 4002;
const GOVEE_LAN_SCAN_PORT = 4001;
const GOVEE_LAN_CMD_PORT = 4003;
const GOVEE_LAN_LOCK = '/tmp/homeio-govee-lan.lock';
const GOVEE_LAN_TIMEOUT = 0.6;   // seconds to wait for a device's reply (they answer in ~15 ms)

function goveeLanEnsureTable(PDO $pdo) {
    static $done = false;
    if ($done) return;
    $exists = $pdo->query("SHOW TABLES LIKE 'govee_lan'")->fetchColumn();
    if (!$exists) {
        $pdo->exec("CREATE TABLE govee_lan (
            device VARCHAR(64) PRIMARY KEY,
            ip VARCHAR(45) NOT NULL,
            sku VARCHAR(32) NULL,
            seen_at DATETIME NOT NULL,
            answered_at DATETIME NULL
        )");
    }
    $done = true;
}

// Holds port 4002 for $fn's exchange: fn(resource $socket) -> result. Null if the port can't be had in time.
function goveeLanWithSocket(callable $fn) {
    $lock = fopen(GOVEE_LAN_LOCK, 'c');
    if (!$lock) return null;
    @chmod(GOVEE_LAN_LOCK, 0666);  // shared by the web server and the services
    $until = microtime(true) + 3;
    while (!flock($lock, LOCK_EX | LOCK_NB)) {
        if (microtime(true) > $until) { fclose($lock); return null; }
        usleep(5000);
    }
    try {
        $socket = @stream_socket_server('udp://0.0.0.0:' . GOVEE_LAN_REPLY_PORT, $errno, $errstr, STREAM_SERVER_BIND);
        if (!$socket) return null;
        try {
            return $fn($socket);
        } finally {
            fclose($socket);
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function goveeLanSend($socket, $ip, $port, $cmd, $data) {
    $payload = json_encode(['msg' => ['cmd' => $cmd, 'data' => (object)$data]]);
    // Sent from the bound socket, so the device sees the same source; its reply goes to port 4002 regardless
    return @stream_socket_sendto($socket, $payload, 0, "$ip:$port") !== false;
}

// Replies until $deadline (microtime), as [ip, decoded msg]; stops early once $enough returns true
function goveeLanReceive($socket, $deadline, ?callable $enough = null) {
    $replies = [];
    while (($left = $deadline - microtime(true)) > 0) {
        $read = [$socket]; $write = $except = null;
        if (!@stream_select($read, $write, $except, (int)$left, (int)(fmod($left, 1) * 1e6))) break;
        $data = stream_socket_recvfrom($socket, 4096, 0, $peer);
        $msg = json_decode((string)$data, true)['msg'] ?? null;
        if (!$msg) continue;
        $replies[] = [preg_replace('/:\d+$/', '', (string)$peer), $msg];
        if ($enough && $enough($replies)) break;
    }
    return $replies;
}

// Every address of the configured subnets (only /24s and smaller, to keep the scan quick)
function goveeLanScanTargets($config) {
    $targets = [];
    foreach ((array)($config['govee_lan_scan'] ?? []) as $cidr) {
        if (!preg_match('#^(\d+\.\d+\.\d+\.\d+)/(\d+)$#', $cidr, $m) || (int)$m[2] < 24) continue;
        $base = ip2long($m[1]) & (-1 << (32 - (int)$m[2]));
        $count = 1 << (32 - (int)$m[2]);
        for ($i = 1; $i < $count - 1; $i++) $targets[] = long2ip($base + $i);
    }
    return $targets;
}

// Finds the devices that answer on the LAN and records where they are. Returns device id => ['ip', 'sku'].
function goveeLanDiscover(PDO $pdo, $config) {
    goveeLanEnsureTable($pdo);
    $found = goveeLanWithSocket(function ($socket) use ($config) {
        $scan = ['account_topic' => 'reserve'];
        foreach ([0, 1] as $round) {  // twice: UDP can drop one
            goveeLanSend($socket, '239.255.255.250', GOVEE_LAN_SCAN_PORT, 'scan', $scan);
            foreach (goveeLanScanTargets($config) as $ip) goveeLanSend($socket, $ip, GOVEE_LAN_SCAN_PORT, 'scan', $scan);
        }
        $found = [];
        foreach (goveeLanReceive($socket, microtime(true) + 1.5) as [$peer, $msg]) {
            $data = $msg['data'] ?? [];
            if (($msg['cmd'] ?? '') !== 'scan' || empty($data['device'])) continue;
            $found[$data['device']] = ['ip' => $data['ip'] ?? $peer, 'sku' => $data['sku'] ?? null];
        }
        return $found;
    });
    if ($found === null) return [];
    $save = $pdo->prepare("INSERT INTO govee_lan (device, ip, sku, seen_at) VALUES (?, ?, ?, NOW())
                           ON DUPLICATE KEY UPDATE ip = VALUES(ip), sku = VALUES(sku), seen_at = NOW()");
    foreach ($found as $device => $info) $save->execute([$device, $info['ip'], $info['sku']]);
    return $found;
}

// Known LAN devices: device id => ip (seen in the last day; one that stopped answering drops out after that)
function goveeLanDevices(PDO $pdo) {
    goveeLanEnsureTable($pdo);
    return $pdo->query("SELECT device, ip FROM govee_lan WHERE seen_at > NOW() - INTERVAL 1 DAY")->fetchAll(PDO::FETCH_KEY_PAIR);
}

// The state of several devices at once: device id => ['on' => bool, 'brightness' => 0-100, 'kelvin' => int|0,
// 'color' => [r,g,b]] for those that answered
function goveeLanStatuses(PDO $pdo, array $devices) {
    if (!$devices) return [];
    $byIp = array_flip($devices);
    $result = goveeLanWithSocket(function ($socket) use ($devices, $byIp) {
        foreach ($devices as $ip) goveeLanSend($socket, $ip, GOVEE_LAN_CMD_PORT, 'devStatus', []);
        $states = [];
        $replies = goveeLanReceive($socket, microtime(true) + GOVEE_LAN_TIMEOUT, function ($replies) use ($devices) {
            return count(array_unique(array_column($replies, 0))) >= count($devices);
        });
        foreach ($replies as [$peer, $msg]) {
            if (($msg['cmd'] ?? '') !== 'devStatus' || !isset($byIp[$peer])) continue;
            $d = $msg['data'] ?? [];
            $states[$byIp[$peer]] = ['on' => !empty($d['onOff']), 'brightness' => (int)($d['brightness'] ?? 0),
                                     'kelvin' => (int)($d['colorTemInKelvin'] ?? 0), 'color' => $d['color'] ?? null];
        }
        return $states;
    }) ?? [];
    if ($result) {
        $mark = $pdo->prepare("UPDATE govee_lan SET answered_at = NOW() WHERE device = ?");
        foreach (array_keys($result) as $device) $mark->execute([$device]);
    }
    return $result;
}

// Sends HomeIO commands (['name' => turn|brightness|colorTem|color, 'value' => ...]) to one device and checks it took them
// by reading its state back. Returns the state after, or null if it didn't answer (the caller falls back to the cloud).
function goveeLanCommand(PDO $pdo, $device, $ip, array $commands) {
    $state = goveeLanWithSocket(function ($socket) use ($ip, $commands) {
        foreach ($commands as $cmd) {
            switch ($cmd['name']) {
                case 'turn':
                    goveeLanSend($socket, $ip, GOVEE_LAN_CMD_PORT, 'turn', ['value' => $cmd['value'] === 'on' ? 1 : 0]);
                    break;
                case 'brightness':
                    goveeLanSend($socket, $ip, GOVEE_LAN_CMD_PORT, 'brightness', ['value' => max(1, min(100, (int)$cmd['value']))]);
                    break;
                case 'colorTem':
                    goveeLanSend($socket, $ip, GOVEE_LAN_CMD_PORT, 'colorwc',
                        ['color' => ['r' => 0, 'g' => 0, 'b' => 0], 'colorTemInKelvin' => (int)$cmd['value']]);
                    break;
                case 'color':  // value {r, g, b}
                    $rgb = array_map(fn($k) => max(0, min(255, (int)($cmd['value'][$k] ?? 0))), ['r' => 'r', 'g' => 'g', 'b' => 'b']);
                    goveeLanSend($socket, $ip, GOVEE_LAN_CMD_PORT, 'colorwc', ['color' => $rgb, 'colorTemInKelvin' => 0]);
                    break;
            }
            usleep(30000);  // let each one land before the next
        }
        // Read back (twice if the first reply is missed)
        foreach ([0, 1] as $try) {
            goveeLanSend($socket, $ip, GOVEE_LAN_CMD_PORT, 'devStatus', []);
            foreach (goveeLanReceive($socket, microtime(true) + GOVEE_LAN_TIMEOUT, fn($r) => true) as [$peer, $msg]) {
                if ($peer === $ip && ($msg['cmd'] ?? '') === 'devStatus') {
                    $d = $msg['data'] ?? [];
                    return ['on' => !empty($d['onOff']), 'brightness' => (int)($d['brightness'] ?? 0),
                            'kelvin' => (int)($d['colorTemInKelvin'] ?? 0)];
                }
            }
        }
        return null;
    });
    if ($state) $pdo->prepare("UPDATE govee_lan SET answered_at = NOW() WHERE device = ?")->execute([$device]);
    return $state;
}
