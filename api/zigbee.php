<?php
// Zigbee devices (plugs and the like), through Zigbee2MQTT and the local Mosquitto broker (/opt/zigbee2mqtt).
// zigbee_devices maps each HomeIO device to its Zigbee2MQTT device: devices moved from the Hue bridge keep their
// old HomeIO id (so rooms, groups, schedules and names carry over); new ones use their IEEE address as the id.
// scripts/zigbee_monitor.php keeps the state, availability and power readings up to date from MQTT.
//
// /process-zigbee-commands    (scripts/zigbee_processor.php): switch devices from the command queue

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ZigbeeRoutes {
    const BASE_TOPIC = 'zigbee2mqtt';
    const CONFIRM_SECONDS = 3;  // how long a device has to report the new state before its command counts as failed

    private $app;
    private $config;
    private $log;

    public function __construct($app, $config, $log) {
        $this->app = $app;
        $this->config = $config;
        $this->log = $log;
    }

    public function register() {
        $zigbee = $this;
        $this->app->get('/process-zigbee-commands', function (Request $request, Response $response) use ($zigbee) {
            try {
                return sendSuccessResponse($response, $zigbee->processCommands((int)($request->getQueryParams()['max'] ?? 5)));
            } catch (Exception $e) {
                return sendErrorResponse($response, $e, $zigbee->log);
            }
        });
    }

    public static function ensureTables($pdo) {
        static $done = false;
        if ($done) return;
        if (schemaReady('zigbee_devices', __FILE__)) {  // already run (shared/schema_cache.php)
            $done = true;
            return;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS zigbee_devices (
            ieee VARCHAR(20) NOT NULL PRIMARY KEY,
            device VARCHAR(64) NOT NULL UNIQUE,
            friendly_name VARCHAR(100) NOT NULL,
            energy_base DOUBLE NULL,
            energy_base_date DATE NULL
        )");
        $done = true;
        schemaMarkReady('zigbee_devices', __FILE__);
    }

    // Publish one MQTT message (a kept connection to the local broker, shared/mqtt.php)
    public static function publish($topic, array $payload) {
        if (!homeioPublish($topic, json_encode($payload))) {
            throw new Exception('MQTT publish failed: the broker is unreachable');
        }
    }

    private function lookup($pdo, $deviceId) {
        self::ensureTables($pdo);
        $stmt = $pdo->prepare("SELECT z.friendly_name, d.online, d.supportCmds FROM zigbee_devices z
                               JOIN devices d ON d.device = z.device WHERE z.device = ?");
        $stmt->execute([$deviceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new Exception('Not a Zigbee2MQTT device');
        }
        return $row;
    }

    // The Refresh button: ask the device for its state now; zigbee_monitor.php saves the answer
    public function refreshDevice($deviceId) {
        $pdo = getDatabaseConnection($this->config);
        $device = $this->lookup($pdo, $deviceId);
        $topic = self::BASE_TOPIC . '/' . $device['friendly_name'] . '/get';
        $request = ['state' => ''];
        if (in_array('power', json_decode($device['supportCmds'] ?? '[]', true) ?: [], true)) {
            $request += ['power' => '', 'voltage' => '', 'energy' => ''];
        }
        self::publish($topic, $request);
        usleep(800000);  // give the answer a moment to arrive and be saved
        $stmt = $pdo->prepare("SELECT power FROM devices WHERE device = ?");
        $stmt->execute([$deviceId]);
        $power = $stmt->fetchColumn();
        return ['device' => $deviceId, 'power' => $power === false || $power === null ? null : (float)$power];
    }

    public function processCommands($max) {
        $pdo = getDatabaseConnection($this->config);
        $pdo->exec("UPDATE command_queue SET status = 'pending', processed_at = NULL
                    WHERE status = 'processing' AND brand = 'zigbee' AND processed_at < NOW() - INTERVAL 5 MINUTE");
        $stmt = $pdo->prepare("SELECT id, device, command FROM command_queue WHERE status = 'pending' AND brand = 'zigbee'
                               ORDER BY created_at, id LIMIT " . max(1, min(20, $max)));
        $stmt->execute();
        $commands = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$commands) {
            return ['processed' => 0, 'results' => []];
        }

        // Only the newest command per device matters; older ones are skipped
        $latest = [];
        foreach ($commands as $command) {
            $latest[$command['device']] = $command;
        }
        $done = $pdo->prepare("UPDATE command_queue SET status = ?, processed_at = CURRENT_TIMESTAMP, error_message = ? WHERE id = ?");
        $results = [];
        // Each command is sent, then counted done only once Zigbee2MQTT reports the device in that state (it does
        // after the device acknowledges), so a plug that doesn't answer shows as a failed command
        $mqtt = new MqttClient();
        $mqtt->connect();
        $waiting = [];  // friendly name -> [command id, expected state]
        foreach ($commands as $command) {
            if ($latest[$command['device']]['id'] !== $command['id']) {
                $done->execute(['skipped', 'Superseded by a newer command', $command['id']]);
                continue;
            }
            $pdo->prepare("UPDATE command_queue SET status = 'processing', processed_at = CURRENT_TIMESTAMP WHERE id = ?")
                ->execute([$command['id']]);
            try {
                $device = $this->lookup($pdo, $command['device']);
                if (!$device['online']) {
                    throw new Exception('Device is offline in Zigbee2MQTT');
                }
                $cmd = json_decode($command['command'], true) ?: [];
                $name = $cmd['name'] ?? '';
                if ($name === 'turn') {
                    $payload = ['state' => $cmd['value'] === 'on' ? 'ON' : 'OFF'];
                } elseif ($name === 'brightness' && in_array('brightness', json_decode($device['supportCmds'] ?? '[]', true) ?: [], true)) {
                    $level = max(1, min(100, (int)round($cmd['value'])));
                    $payload = ['state' => 'ON', 'brightness' => (int)round($level * 254 / 100)];
                } else {
                    throw new Exception("This Zigbee device can't do '$name'");
                }
                $topic = self::BASE_TOPIC . '/' . $device['friendly_name'];
                $mqtt->subscribe([$topic]);
                $mqtt->publish("$topic/set", json_encode($payload));
                $this->log->logInfoMsg("Zigbee: {$device['friendly_name']} " . json_encode($payload));
                $waiting[$topic] = [$command['id'], $payload['state']];
            } catch (Exception $e) {
                $done->execute(['failed', substr($e->getMessage(), 0, 250), $command['id']]);
                $results[] = ['command_id' => $command['id'], 'success' => false, 'error' => $e->getMessage()];
            }
        }
        $deadline = microtime(true) + self::CONFIRM_SECONDS;
        while ($waiting && ($left = $deadline - microtime(true)) > 0) {
            foreach ($mqtt->wait($left) as [$topic, $message]) {
                $state = json_decode($message, true)['state'] ?? null;
                if (!isset($waiting[$topic]) || $state !== $waiting[$topic][1]) continue;
                $done->execute(['completed', null, $waiting[$topic][0]]);
                $results[] = ['command_id' => $waiting[$topic][0], 'success' => true];
                unset($waiting[$topic]);
            }
        }
        foreach ($waiting as $topic => [$id]) {
            $this->log->logErrorMsg("Zigbee: no answer from " . substr($topic, strlen(self::BASE_TOPIC) + 1));
            $done->execute(['failed', 'No answer from the device', $id]);
            $results[] = ['command_id' => $id, 'success' => false, 'error' => 'No answer from the device'];
        }
        $mqtt->close();
        return ['processed' => count($results), 'results' => $results];
    }
}
