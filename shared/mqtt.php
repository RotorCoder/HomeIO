<?php
// mqtt.php - A small MQTT 3.1.1 client for HomeIO's own events on the local Mosquitto broker (127.0.0.1:1883, only
// reachable from this server). QoS 0 only: an event that's missed is caught by the next periodic check, since
// the database stays the record of everything; MQTT only says "something changed, look now".
//
// Topics:
//   homeio/state/dashboard  retained: {version, update} - what the dashboard-update API returns (scripts/event_hub.php)
//   homeio/state/power      retained: {version, update} - power-now
//   homeio/changed          {sections: [...]} - which parts of the dashboard changed (the schedule runner reacts)
//   homeio/nudge            something was just written: the hub looks now instead of at its next check
//                           (homeioNudge(); the payload just says who, for debugging)
//   homeio/reading/<sensor> {temp, humidity}: a sensor reading was just saved (the schedule runner reacts)
//   homeio/live/<kind>      for open pages, not kept: camera (a new snapshot), detection (Frigate saw
//                           something), activity (a new Activity log entry)
//   homeio/remote           a remote button press was queued (scripts/ble_remote_monitor.php runs it now)
//
// homeioPublish() is fire-and-forget for any script; MqttClient is for the long-running ones that also listen.
//
// Signing in (zero trust, 2026-12-19): the broker takes no anonymous clients. HomeIO signs in as "homeio" with the
// password in /etc/homeio/mqtt.json (root:www-data 0640, outside git), and may use only its topics
// (/etc/mosquitto/acl, deploy/mosquitto-acl). The mosquitto_sub/pub the monitors run read the same login from
// /etc/homeio/mqtt-cli (homeioMqttCliEnv()), so it never shows on a command line.

const HOMEIO_MQTT_HOST = '127.0.0.1';  // (MQTT_HOST is taken by the Zigbee and Frigate monitors)
const HOMEIO_MQTT_PORT = 1883;
const HOMEIO_MQTT_LOGIN_FILE = '/etc/homeio/mqtt.json';
const HOMEIO_MQTT_CLI_CONFIG = '/etc/homeio/mqtt-cli';

// ['username' => ..., 'password' => ...], or null when the login file can't be read
function homeioMqttLogin() {
    static $login = false;
    if ($login === false) {
        $data = json_decode((string)@file_get_contents(HOMEIO_MQTT_LOGIN_FILE), true);
        $login = is_array($data) && isset($data['username'], $data['password']) ? $data : null;
        if (!$login) error_log('HomeIO MQTT: can\'t read ' . HOMEIO_MQTT_LOGIN_FILE . ' (connecting without a login)');
    }
    return $login;
}

// For a mosquitto_sub / mosquitto_pub command line: the environment prefix that gives it HomeIO's login
function homeioMqttCliEnv() {
    return 'XDG_CONFIG_HOME=' . escapeshellarg(HOMEIO_MQTT_CLI_CONFIG) . ' ';
}

class MqttClient {
    private $socket = null;
    private $buffer = '';
    private $lastSent = 0;
    private $keepAlive;
    private $topics = [];
    private $nextPacketId = 1;

    public function __construct($clientId = null, $keepAlive = 30) {
        $this->clientId = $clientId ?? 'homeio-' . getmypid() . '-' . bin2hex(random_bytes(3));
        $this->keepAlive = $keepAlive;
    }

    public $clientId;

    public function connected() {
        return $this->socket !== null;
    }

    // Seconds since anything was sent (past the keep-alive, the broker has dropped the connection)
    public function idle() {
        return microtime(true) - $this->lastSent;
    }

    // Throws if the broker can't be reached
    public function connect($timeout = 2.0) {
        global $config;
        if (!empty($config['demo'])) throw new Exception('No MQTT in the demo');  // shared/demo.php
        $this->close();
        $socket = @stream_socket_client('tcp://' . HOMEIO_MQTT_HOST . ':' . HOMEIO_MQTT_PORT, $errno, $errstr, $timeout);
        if (!$socket) throw new Exception("MQTT broker unreachable: $errstr");
        stream_set_timeout($socket, (int)ceil($timeout));
        $this->socket = $socket;
        $this->buffer = '';
        $login = homeioMqttLogin();
        $flags = 0x02 | ($login ? 0xC0 : 0);  // clean session; username + password
        $body = self::str('MQTT') . chr(4) . chr($flags) . pack('n', $this->keepAlive) . self::str($this->clientId)
              . ($login ? self::str($login['username']) . self::str($login['password']) : '');
        $this->write(chr(0x10) . self::len(strlen($body)) . $body);
        $packet = $this->readPacket(microtime(true) + $timeout);
        if (!$packet || $packet[0] >> 4 !== 2 || ord($packet[1][1] ?? "\x05") !== 0) {
            $this->close();
            throw new Exception('MQTT broker refused the connection');
        }
        if ($this->topics) $this->sendSubscribe($this->topics);
    }

    public function close() {
        if ($this->socket) {
            @fwrite($this->socket, "\xE0\x00");
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    public function publish($topic, $payload, $retain = false) {
        $body = self::str($topic) . $payload;
        $this->write(chr(0x30 | ($retain ? 1 : 0)) . self::len(strlen($body)) . $body);
    }

    // Kept, and sent again after a reconnect
    public function subscribe(array $topics) {
        $this->topics = array_values(array_unique(array_merge($this->topics, $topics)));
        if ($this->socket) $this->sendSubscribe($topics);
    }

    // The messages that arrive within $seconds, as [[topic, payload], ...]: returns as soon as there's at least one
    // (and whatever else has already arrived), or empty after $seconds. Keeps the connection alive. Throws if the
    // connection is lost.
    public function wait($seconds) {
        $deadline = microtime(true) + max(0, $seconds);
        $messages = [];
        do {
            $this->ping();
            $packet = $this->readPacket(min($deadline, microtime(true) + $this->keepAlive / 2));
            if ($packet && $packet[0] >> 4 === 3) {
                $flags = $packet[0] & 0x0F;
                $topicLength = unpack('n', substr($packet[1], 0, 2))[1];
                $offset = 2 + $topicLength + (($flags >> 1) & 3 ? 2 : 0);  // a packet id only above QoS 0
                $messages[] = [substr($packet[1], 2, $topicLength), substr($packet[1], $offset)];
                // Anything else already here comes too
                while (($more = $this->readPacket(0)) && $more[0] >> 4 === 3) {
                    $length = unpack('n', substr($more[1], 0, 2))[1];
                    $messages[] = [substr($more[1], 2, $length), substr($more[1], 2 + $length + ((($more[0] & 0x0F) >> 1) & 3 ? 2 : 0))];
                }
            }
        } while (!$messages && microtime(true) < $deadline);
        return $messages;
    }

    private function ping() {
        if (microtime(true) - $this->lastSent >= $this->keepAlive / 2) $this->write("\xC0\x00");
    }

    private function sendSubscribe(array $topics) {
        $id = $this->nextPacketId++ & 0xFFFF ?: 1;
        $body = pack('n', $id);
        foreach ($topics as $topic) $body .= self::str($topic) . chr(0);
        $this->write(chr(0x82) . self::len(strlen($body)) . $body);
    }

    private function write($data) {
        if (!$this->socket) throw new Exception('MQTT not connected');
        for ($written = 0; $written < strlen($data); $written += $n) {
            $n = @fwrite($this->socket, substr($data, $written));
            if ($n === false || $n === 0) {
                $this->close();
                throw new Exception('MQTT connection lost');
            }
        }
        $this->lastSent = microtime(true);
    }

    // One packet [type byte, body] by $deadline (microtime), or null. Throws if the connection closed.
    private function readPacket($deadline) {
        while (true) {
            $packet = $this->takePacket();
            if ($packet) return $packet;
            if (!$this->socket) throw new Exception('MQTT not connected');
            $wait = max(0, $deadline - microtime(true));
            $read = [$this->socket];
            $none = null;
            $ready = @stream_select($read, $none, $none, (int)$wait, (int)(($wait - (int)$wait) * 1e6));
            if ($ready === false) throw new Exception('MQTT select failed');
            if (!$ready) return null;
            $data = @fread($this->socket, 65536);
            if ($data === false || ($data === '' && feof($this->socket))) {
                $this->close();
                throw new Exception('MQTT connection closed');
            }
            $this->buffer .= $data;
        }
    }

    private function takePacket() {
        $size = strlen($this->buffer);
        if ($size < 2) return null;
        $length = 0;
        $multiplier = 1;
        $i = 1;
        do {
            if ($i >= $size) return null;
            $byte = ord($this->buffer[$i++]);
            $length += ($byte & 0x7F) * $multiplier;
            $multiplier *= 128;
        } while ($byte & 0x80);
        if ($size < $i + $length) return null;
        $packet = [ord($this->buffer[0]), substr($this->buffer, $i, $length)];
        $this->buffer = substr($this->buffer, $i + $length);
        return $packet;
    }

    private static function str($s) {
        return pack('n', strlen($s)) . $s;
    }

    private static function len($n) {
        $out = '';
        do {
            $byte = $n % 128;
            $n = intdiv($n, 128);
            $out .= chr($n > 0 ? $byte | 0x80 : $byte);
        } while ($n > 0);
        return $out;
    }
}

// Publish one message from any script. Never throws and never waits long: events are a speed-up, not a
// requirement. The connection is kept for the rest of the script (one per long-running process).
function homeioPublish($topic, $payload = '1', $retain = false) {
    static $client = null, $failedAt = 0;
    try {
        if (!$client || !$client->connected() || $client->idle() > 50) {
            if (microtime(true) - $failedAt < 5) return false;  // the broker is down: don't try on every call
            if ($client) $client->close();
            $client = new MqttClient(null, 60);
            $client->connect(0.5);
        }
        $client->publish($topic, $payload, $retain);
        return true;
    } catch (Throwable $e) {
        $failedAt = microtime(true);
        if ($client) $client->close();
        return false;
    }
}

// For a script that used to check every $fallback seconds: waits up to $seconds for a message on the client's
// topics instead (connecting as needed), and returns them. While the broker can't be reached it just sleeps
// $fallback seconds, as before, and tries the broker again every 10 seconds.
function homeioMqttWait(MqttClient $client, $seconds, $fallback) {
    static $retryAt = [];
    $key = spl_object_id($client);
    try {
        if (!$client->connected()) {
            if (microtime(true) < ($retryAt[$key] ?? 0)) {
                usleep((int)($fallback * 1e6));
                return [];
            }
            $client->connect(0.5);
        }
        return $client->wait($seconds);
    } catch (Throwable $e) {
        $client->close();
        $retryAt[$key] = microtime(true) + 10;
        usleep((int)($fallback * 1e6));
        return [];
    }
}

// Tell the hub (scripts/event_hub.php) that something the dashboard shows was just saved, so pages see it now
function homeioNudge($who = '1') {
    return homeioPublish('homeio/nudge', $who);
}
