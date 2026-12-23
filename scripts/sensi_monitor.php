<?php
// Sensi thermostat monitor (systemd service sensi-monitor).
//
// Sensi only sends a thermostat's state when a connection opens; an open connection gets no further updates.
// So, like the community integration, this reconnects every SENSI_REFRESH_SECONDS to read the current state
// (and SENSI_CONFIRM_SECONDS after sending a command, to pick up the thermostat's confirmation), stores it in
// sensi_thermostats, and sends queued commands (command_queue brand 'sensi') the moment the API wakes it. Sensi has no official API; this follows the community Home Assistant integration
// (github.com/rfc5841/sensif): an OAuth refresh token (copied once from manager.sensicomfort.com, stored
// in settings as sensi_refresh_token) buys 4-hour access tokens, and each refresh rotates the refresh token.
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/command_wake.php';
require_once __DIR__ . '/../shared/activity.php';
require_once __DIR__ . '/../shared/sensi.php';
require_once __DIR__ . '/../shared/mqtt.php';
require_once __DIR__ . '/../shared/climate_limits.php';

const SENSI_OAUTH_URL = 'https://oauth.sensiapi.io/token';
const SENSI_CLIENT_ID = 'fleet';
const SENSI_CLIENT_SECRET = 'JLFjJmketRhj>M9uoDhusYKyi?zUyNqhGB)H2XiwLEF#KcGKrRD2JZsDQ7ufNven';  // from the Sensi app, via sensif
const SENSI_HOST = 'rt.sensiapi.io';
const SENSI_PATH = '/thermostat/?transport=websocket&capabilities=display_humidity,fan_mode_settings,'
    . 'continuous_backlight,degrees_fc,display_time,circulating_fan,operating_mode_settings,keypad_lockout';
const SENSI_TOKEN_MARGIN = 900;       // refresh the access token this long before it expires
const SENSI_REJECTED_WAIT = 300;      // after Sensi rejects the refresh token, try again this much later
const SENSI_RECONNECT_WAIT = 5;       // after an error
const SENSI_REFRESH_SECONDS = 30;     // reconnect this often to read the current state
const SENSI_CONFIRM_SECONDS = 10;     // re-read this soon after sending a command (sooner returns the old state)

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

function sensiDb($config) {
    $db = $config['db_config'];
    return new PDO("mysql:host={$db['host']};dbname={$db['dbname']};charset=utf8mb4", $db['user'], $db['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function sensiSetting($pdo, $name, $value = null) {
    if ($value === null) {
        $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = ?");
        $stmt->execute([$name]);
        return $stmt->fetchColumn() ?: null;
    }
    $pdo->prepare("REPLACE INTO settings (name, value) VALUES (?, ?)")->execute([$name, $value]);
}

function tokenExpiry($jwt) {
    $claims = json_decode(base64_decode(strtr(explode('.', $jwt . '..')[1], '-_', '+/')), true);
    return (int)($claims['exp'] ?? 0);
}

// A current access token, refreshing (and storing the rotated refresh token) when it's close to expiring
function sensiAccessToken($pdo, $log, $force = false) {
    $access = sensiSetting($pdo, 'sensi_access_token');
    if (!$force && $access && tokenExpiry($access) - time() > SENSI_TOKEN_MARGIN) {
        return $access;
    }
    $refresh = sensiSetting($pdo, 'sensi_refresh_token');
    if (!$refresh) {
        throw new Exception('No Sensi refresh token in settings (sensi_refresh_token)');
    }
    $ch = curl_init(SENSI_OAUTH_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'client_id' => SENSI_CLIENT_ID,
            'client_secret' => SENSI_CLIENT_SECRET,
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh
        ]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded; charset=utf-8', 'Accept: */*']
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $tokens = json_decode((string)$body, true);
    if ($code !== 200 || empty($tokens['access_token'])) {
        $reason = $tokens['error'] ?? "HTTP $code";
        if ($reason === 'invalid_token') {
            $log->logErrorMsg("Sensi rejected the refresh token: copy a new one from manager.sensicomfort.com");
            sleep(SENSI_REJECTED_WAIT);
        }
        throw new Exception("Sensi token refresh failed: $reason");
    }
    sensiSetting($pdo, 'sensi_access_token', $tokens['access_token']);
    if (!empty($tokens['refresh_token'])) {
        sensiSetting($pdo, 'sensi_refresh_token', $tokens['refresh_token']);
    }
    $log->logInfoMsg("Refreshed Sensi access token");
    return $tokens['access_token'];
}

// Minimal websocket client for Sensi's socket.io endpoint
class SensiSocket {
    public $sock;

    public function __construct($accessToken) {
        $this->sock = stream_socket_client('tls://' . SENSI_HOST . ':443', $errno, $errstr, 15, STREAM_CLIENT_CONNECT,
            stream_context_create(['ssl' => ['SNI_enabled' => true, 'peer_name' => SENSI_HOST]]));
        if (!$this->sock) {
            throw new Exception("Can't reach Sensi: $errstr");
        }
        stream_set_timeout($this->sock, 15);
        $key = base64_encode(random_bytes(16));
        fwrite($this->sock, "GET " . SENSI_PATH . " HTTP/1.1\r\nHost: " . SENSI_HOST . "\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n"
            . "Authorization: bearer $accessToken\r\n\r\n");
        $head = '';
        while (!str_contains($head, "\r\n\r\n") && ($line = fgets($this->sock)) !== false) {
            $head .= $line;
        }
        $status = strtok($head, "\r\n");
        if (!str_contains((string)$status, ' 101 ')) {
            throw new Exception("Sensi refused the connection: " . ($status ?: 'no reply'));
        }
    }

    private function readExactly($length) {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($this->sock, $length - strlen($data));
            if ($chunk === false || ($chunk === '' && feof($this->sock))) {
                return null;
            }
            if ($chunk === '' && stream_get_meta_data($this->sock)['timed_out']) {
                return null;
            }
            $data .= $chunk;
        }
        return $data;
    }

    // Next complete message as [opcode, payload], or null when the connection closed
    public function read() {
        $message = '';
        $opcode = null;
        do {
            $head = $this->readExactly(2);
            if ($head === null) return null;
            $fin = ord($head[0]) & 0x80;
            $op = ord($head[0]) & 0x0f;
            $len = ord($head[1]) & 0x7f;
            if ($len === 126) {
                $len = unpack('n', $this->readExactly(2) ?? "\0\0")[1];
            } elseif ($len === 127) {
                $len = unpack('J', $this->readExactly(8) ?? str_repeat("\0", 8))[1];
            }
            $payload = $len ? $this->readExactly($len) : '';
            if ($payload === null) return null;
            if ($op === 9) {  // ping: answer and keep reading
                $this->send($payload, 10);
                continue;
            }
            $opcode = $opcode ?? $op;
            $message .= $payload;
        } while (!$fin || $opcode === null);
        return [$opcode, $message];
    }

    public function send($text, $opcode = 1) {
        $mask = random_bytes(4);
        $len = strlen($text);
        if ($len < 126) {
            $head = chr(0x80 | $opcode) . chr(0x80 | $len);
        } elseif ($len < 65536) {
            $head = chr(0x80 | $opcode) . chr(0x80 | 126) . pack('n', $len);
        } else {
            $head = chr(0x80 | $opcode) . chr(0x80 | 127) . pack('J', $len);
        }
        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $text[$i] ^ $mask[$i % 4];
        }
        fwrite($this->sock, $head . $mask . $masked);
    }

    public function hasBufferedData() {
        return stream_get_meta_data($this->sock)['unread_bytes'] > 0;
    }

    public function close() {
        @fclose($this->sock);
    }
}

// Store the state Sensi sent; rooms (set in HomeIO) are left alone. Returns whether it included any state.
function storeSensiState($pdo, $devices, $log) {
    static $lastLogged = [];
    static $limitSent = [];  // thermostat + heat/cool -> when a setpoint was last put back
    $found = false;
    $stmt = $pdo->prepare("
        INSERT INTO sensi_thermostats (id, name, model, temp, humidity, scale, mode, heat_set, cool_set, fan, running, online, rooms, state)
        VALUES (:id, :name, :model, :temp, :humidity, :scale, :mode, :heat_set, :cool_set, :fan, :running, :online, '[]', :state)
        ON DUPLICATE KEY UPDATE name = VALUES(name), model = VALUES(model), temp = VALUES(temp), humidity = VALUES(humidity),
            scale = VALUES(scale), mode = VALUES(mode), heat_set = VALUES(heat_set), cool_set = VALUES(cool_set),
            fan = VALUES(fan), running = VALUES(running), online = VALUES(online), state = VALUES(state)
    ");
    foreach ($devices as $device) {
        if (empty($device['icd_id']) || !isset($device['state'])) continue;  // the first message can be just the device list
        $found = true;
        $s = $device['state'];
        $demand = $s['demand_status'] ?? [];
        $running = ($demand['heat'] ?? 0) > 0 || ($demand['aux'] ?? 0) > 0 ? 'heat'
            : (($demand['cool'] ?? 0) > 0 ? 'cool' : (($demand['fan'] ?? 0) > 0 ? 'fan' : 'idle'));
        $stmt->execute([
            'id' => $device['icd_id'],
            'name' => $device['registration']['name'] ?? 'Thermostat',
            'model' => $device['registration']['product_type'] ?? null,
            'temp' => $s['display_temp'] ?? null,
            'humidity' => $s['humidity'] ?? null,
            'scale' => $s['display_scale'] ?? 'f',
            'mode' => $s['operating_mode'] ?? null,
            'heat_set' => $s['current_heat_temp'] ?? null,
            'cool_set' => $s['current_cool_temp'] ?? null,
            'fan' => $s['fan_mode'] ?? null,
            'running' => $running,
            'online' => ($s['status'] ?? '') === 'online' ? 1 : 0,
            'state' => json_encode($s)
        ]);
        // Logged when something changed, so the log shows each change without a line every refresh
        $line = sprintf("State: %s° %s%% %s, heat %s / cool %s, fan %s, %s, %s",
            $s['display_temp'] ?? '?', $s['humidity'] ?? '?', $s['operating_mode'] ?? '?',
            $s['current_heat_temp'] ?? '?', $s['current_cool_temp'] ?? '?', $s['fan_mode'] ?? '?', $running, $s['status'] ?? '?');
        // Every reading is kept in sensi_history: set temperature, current temperature, and whether heat,
        // cool and the fan are running
        $mode = $s['operating_mode'] ?? null;
        $setTemp = in_array($mode, ['heat', 'aux'], true) ? ($s['current_heat_temp'] ?? null)
            : ($mode === 'cool' ? ($s['current_cool_temp'] ?? null) : null);
        $pdo->prepare("
            INSERT INTO sensi_history (thermostat_id, temp, humidity, mode, set_temp, heat_set, cool_set, fan_mode,
                heat_demand, aux_demand, cool_demand, fan_demand, hold, online)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $device['icd_id'], $s['display_temp'] ?? null, $s['humidity'] ?? null, $mode, $setTemp,
            $s['current_heat_temp'] ?? null, $s['current_cool_temp'] ?? null, $s['fan_mode'] ?? null,
            (int)($demand['heat'] ?? 0), (int)($demand['aux'] ?? 0), (int)($demand['cool'] ?? 0), (int)($demand['fan'] ?? 0),
            $s['hold_mode'] ?? null, ($s['status'] ?? '') === 'online' ? 1 : 0
        ]);

        // Fan turned On (here, in the Sensi app or at the thermostat) starts its timer (the thermostat's settings;
        // none when set to stay on); Auto clears it
        $pdo->prepare("
            UPDATE sensi_thermostats SET fan_off_at = CASE
                WHEN fan <> 'on' THEN NULL
                WHEN fan_off_at IS NULL THEN " . SENSI_FAN_OFF_AT_SQL . "
                ELSE fan_off_at END
            WHERE id = ?
        ")->execute([$device['icd_id']]);
        // A setpoint outside the house's temperature limits (set at the thermostat or in the Sensi app): put back
        // (shared/climate_limits.php), at most once a minute each so one the thermostat won't take isn't sent every refresh
        $limits = climateLimits($pdo);
        $opMode = $s['operating_mode'] ?? '';
        foreach ([['heat', $s['current_heat_temp'] ?? null, in_array($opMode, ['heat', 'aux', 'auto'], true)],
                  ['cool', $s['current_cool_temp'] ?? null, in_array($opMode, ['cool', 'auto'], true)]] as [$kind, $set, $applies]) {
            if (!$applies || !is_numeric($set)) continue;
            $to = $kind === 'heat' ? min((int)$set, $limits['heat_max']) : max((int)$set, $limits['cool_min']);
            $key = $device['icd_id'] . $kind;
            if ($to === (int)$set || time() - ($limitSent[$key] ?? 0) < 60) continue;
            $limitSent[$key] = time();
            $pdo->prepare("INSERT INTO command_queue (device, model, command, brand) VALUES (?, 'sensi', ?, 'sensi')")
                ->execute([$device['icd_id'], json_encode(['set_temperature', ['target_temp' => $to, 'mode' => $kind,
                    'scale' => $s['display_scale'] ?? 'f', 'icd_id' => $device['icd_id']]])]);
            $log->logInfoMsg("$kind setpoint {$set}° is outside the temperature limits: putting it back to {$to}°");
            logActivity($pdo, 'auto', 'Temperature limits', 'thermostat', $device['icd_id'], $device['registration']['name'] ?? null,
                ['name' => 'setpoint', 'value' => $to]);
        }
        if (($lastLogged[$device['icd_id']] ?? '') !== $line) {
            $log->logInfoMsg($line);
            $lastLogged[$device['icd_id']] = $line;
        }
    }
    return $found;
}

// Queue Fan Auto for any thermostat whose fan timer has run out
function expireSensiFanTimers($pdo, $log) {
    $ids = $pdo->query("SELECT id FROM sensi_thermostats WHERE fan = 'on' AND fan_off_at <= UNIX_TIMESTAMP()")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        $pdo->prepare("INSERT INTO command_queue (device, model, command, brand) VALUES (?, 'sensi', ?, 'sensi')")
            ->execute([$id, json_encode(['set_fan_mode', ['value' => 'auto', 'icd_id' => $id]])]);
        $pdo->prepare("UPDATE sensi_thermostats SET fan = 'auto', fan_off_at = NULL WHERE id = ?")->execute([$id]);
        $log->logInfoMsg("Fan timer ended for $id: back to Auto");
        logActivity($pdo, 'auto', 'Fan timer', 'thermostat', $id, null, ['name' => 'fan', 'value' => 'auto']);
    }
}

// Send every queued command over the open connection; returns how many were sent
function sendSensiCommands($pdo, $socket, $log) {
    // not_before (a Unix time) delays a command: ending a hold sends Off, then the mode a few seconds later
    $commands = $pdo->query("
        SELECT id, command FROM command_queue
        WHERE brand = 'sensi' AND status = 'pending' AND (not_before IS NULL OR not_before <= UNIX_TIMESTAMP())
        ORDER BY id
    ")
        ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($commands as $command) {
        $socket->send('421' . $command['command']);  // socket.io event with acknowledgement id 1, as the Sensi app sends
        $pdo->prepare("UPDATE command_queue SET status = 'completed', processed_at = NOW() WHERE id = ?")->execute([$command['id']]);
        $log->logInfoMsg("Sent Sensi command: {$command['command']}");
    }
    return count($commands);
}

$log->logInfoMsg("Starting Sensi monitor");
$wake = @stream_socket_server('udp://127.0.0.1:' . COMMAND_WAKE_PORTS['sensi'], $errno, $errstr, STREAM_SERVER_BIND);
if ($wake) {
    stream_set_blocking($wake, false);
}

$failed = true;  // log the first connection and the first one after an error, not every refresh
while (true) {
    $socket = null;
    $planned = false;
    try {
        $pdo = sensiDb($config);
        ensureSensiTable($pdo);
        $token = sensiAccessToken($pdo, $log);
        $socket = new SensiSocket($token);
        if ($failed) {
            $log->logInfoMsg("Connected to Sensi");
            $failed = false;
        }

        $pingInterval = 25;
        $serverPings = false;   // newer socket.io servers ping us; older ones expect our pings
        $lastPing = time();
        $lastHeartbeat = 0;
        $lastQueueCheck = 0;
        $ready = false;
        $refreshAt = time() + SENSI_REFRESH_SECONDS;

        while (true) {
            $now = time();
            if ($now - $lastHeartbeat >= 30) {
                sensiSetting($pdo, 'sensi_heartbeat', (string)$now);
                $lastHeartbeat = $now;
            }
            if (tokenExpiry($token) - $now < SENSI_TOKEN_MARGIN) {
                $planned = true;  // the next connection refreshes the token first
                break;
            }
            if (!$serverPings && $now - $lastPing >= $pingInterval) {
                $socket->send('2');
                $lastPing = $now;
            }
            if ($ready && $now - $lastQueueCheck >= 1) {  // safety net for a missed wake-up, and delayed commands
                expireSensiFanTimers($pdo, $log);
                if (sendSensiCommands($pdo, $socket, $log)) {
                    $refreshAt = min($refreshAt, $now + SENSI_CONFIRM_SECONDS);
                }
                $lastQueueCheck = $now;
            }
            if ($now >= $refreshAt) {
                $planned = true;
                break;
            }

            $read = [$socket->sock];
            if ($wake) $read[] = $wake;
            $write = $except = null;
            if (!$socket->hasBufferedData() && !@stream_select($read, $write, $except, 1)) {
                continue;
            }

            if ($wake && in_array($wake, $read, true)) {
                do {
                    $data = @stream_socket_recvfrom($wake, 16);
                } while ($data !== false && $data !== '');
                if ($ready && sendSensiCommands($pdo, $socket, $log)) {
                    $refreshAt = min($refreshAt, time() + SENSI_CONFIRM_SECONDS);
                }
            }

            if ($socket->hasBufferedData() || in_array($socket->sock, $read, true)) {
                $frame = $socket->read();
                if ($frame === null || $frame[0] === 8) {
                    $log->logInfoMsg("Sensi closed the connection");
                    break;
                }
                $message = $frame[1];
                if ($message === '2') {
                    $socket->send('3');
                    $serverPings = true;
                } elseif (str_starts_with($message, '0{')) {
                    $open = json_decode(substr($message, 1), true);
                    $pingInterval = max(5, (int)(($open['pingInterval'] ?? 25000) / 1000));
                } elseif ($message === '40') {
                    $ready = true;
                    if (sendSensiCommands($pdo, $socket, $log)) {
                        $refreshAt = min($refreshAt, time() + SENSI_CONFIRM_SECONDS);
                    }
                } elseif (str_starts_with($message, '44')) {
                    $log->logInfoMsg("Sensi says the access token is no longer valid; refreshing");
                    sensiAccessToken($pdo, $log, true);
                    break;
                } elseif (str_starts_with($message, '42')) {
                    $event = json_decode(substr($message, 2), true);
                    if (($event[0] ?? '') === 'state' && is_array($event[1] ?? null)) {
                        storeSensiState($pdo, $event[1], $log);
                        homeioNudge('sensi');  // pages show it now (scripts/event_hub.php)
                    }
                }
            }
        }
    } catch (Throwable $e) {
        $log->logErrorMsg("Sensi monitor: " . $e->getMessage());
        $failed = true;
    }
    if ($socket) $socket->close();
    if (!$planned) {
        $failed = true;
        sleep(SENSI_RECONNECT_WAIT);
    }
}
