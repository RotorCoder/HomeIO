<?php
// Kasa (TP-Link) smart plugs, through the homeio-kasa service on 127.0.0.1:1986 (scripts/kasa_service.py), which
// talks to the plugs on the local network. The Kasa login in config.php is sent with each request.
//
// /update-kasa-devices      (scripts/kasa_updater.php, every few seconds): save each plug's state and power
// /process-kasa-commands    (scripts/kasa_processor.php): switch plugs from the command queue

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class KasaRoutes {
    const SERVICE_URL = 'http://127.0.0.1:1986';

    private $app;
    private $config;
    private $log;

    public function __construct($app, $config, $log) {
        $this->app = $app;
        $this->config = $config;
        $this->log = $log;
    }

    public function register() {
        $kasa = $this;
        $this->app->get('/update-kasa-devices', function (Request $request, Response $response) use ($kasa) {
            try {
                return sendSuccessResponse($response, ['devices' => $kasa->updateDevices()]);
            } catch (Exception $e) {
                return sendErrorResponse($response, $e, $kasa->log);
            }
        });
        $this->app->get('/process-kasa-commands', function (Request $request, Response $response) use ($kasa) {
            try {
                return sendSuccessResponse($response, $kasa->processCommands((int)($request->getQueryParams()['max'] ?? 5)));
            } catch (Exception $e) {
                return sendErrorResponse($response, $e, $kasa->log);
            }
        });
    }

    public function configured() {
        return !empty($this->config['kasa']['username']) && !empty($this->config['kasa']['password']);
    }

    private function call($path, array $body = []) {
        if (!$this->configured()) {
            throw new Exception('No Kasa login in config.php');
        }
        $curl = curl_init(self::SERVICE_URL . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(array_merge($body, [
                'username' => $this->config['kasa']['username'],
                'password' => $this->config['kasa']['password'],
                // Plugs a broadcast can't reach (another subnet, behind NAT): asked at these addresses
                'hosts' => array_values($this->config['kasa']['hosts'] ?? [])
            ]))
        ]);
        $raw = curl_exec($curl);
        $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($raw === false) {
            throw new Exception("Kasa service unreachable ($error); is homeio-kasa running?");
        }
        $result = json_decode($raw, true);
        if ($code !== 200 || !is_array($result)) {
            throw new Exception('Kasa: ' . ($result['error'] ?? "HTTP $code"));
        }
        return $result;
    }

    // Save every plug the service knows; returns them as saved
    public function updateDevices() {
        $pdo = getDatabaseConnection($this->config);
        $saved = [];
        $plugs = $this->call('/state')['devices'];
        foreach ($plugs as $plug) {
            $saved[] = $this->saveDevice($pdo, $plug);
        }
        // Each plug's MAC and address for Network Clients (shared/device_network.php), every 10 minutes is plenty
        $stamp = sys_get_temp_dir() . '/homeio-kasa-network';
        if (time() - (int)@filemtime($stamp) >= 600) {
            foreach ($plugs as $plug) saveDeviceNetwork($pdo, (string)$plug['id'], $plug['mac'] ?? null, $plug['host'] ?? null);
            @touch($stamp);  // only once they're saved
        }
        return $saved;
    }

    private function saveDevice($pdo, $plug) {
        $id = (string)$plug['id'];
        $online = !empty($plug['online']);
        $stmt = $pdo->prepare("SELECT device, powerState FROM devices WHERE device = ?");
        $stmt->execute([$id]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);

        $values = [
            'brand' => 'kasa',
            'model' => substr((string)$plug['model'], 0, 50),
            'device_name' => substr((string)($plug['alias'] ?: $plug['model']), 0, 100),
            'controllable' => 1,
            'retrievable' => 1,
            'online' => $online ? 1 : 0,
            // 'power' marks a plug that reports what it draws (the Power button, appliances)
            'supportCmds' => json_encode(!empty($plug['measures_power']) ? ['turn', 'power'] : ['turn'])
        ];
        if ($online && $plug['on'] !== null) {
            $values['powerState'] = $plug['on'] ? 'on' : 'off';
        } elseif (!$current) {
            $values['powerState'] = 'off';
        }
        if (!$current) {
            $values['preferredPowerState'] = $values['powerState'];  // a new plug's card starts at its real state
        }

        if ($current) {
            $sets = implode(', ', array_map(fn($column) => "$column = ?", array_keys($values)));
            $pdo->prepare("UPDATE devices SET $sets WHERE device = ?")->execute([...array_values($values), $id]);
        } else {
            $columns = implode(', ', array_keys($values));
            $marks = implode(', ', array_fill(0, count($values) + 1, '?'));
            $pdo->prepare("INSERT INTO devices (device, $columns) VALUES ($marks)")->execute([$id, ...array_values($values)]);
            $this->log->logInfoMsg("Added Kasa plug {$values['device_name']} ({$values['model']})");
        }

        if ($online && !empty($plug['measures_power']) && $plug['power'] !== null) {
            // Every reading the service took since the last call (about one a second), in order and at the time it
            // was taken, so short runs (a sump pump's few seconds) get their true start and end
            $samples = is_array($plug['samples'] ?? null) ? $plug['samples'] : [];
            if ($samples) {
                $last = count($samples) - 1;
                foreach ($samples as $i => $sample) {
                    [$at, $watts, $volts] = $sample;
                    recordPowerReading($pdo, $id, (float)$watts, $volts, $i === $last ? $plug['energy_today'] : null,
                        date('Y-m-d H:i:s', (int)floor($at)), !empty($sample[3]));
                }
            } else {
                recordPowerReading($pdo, $id, (float)$plug['power'], $plug['voltage'], $plug['energy_today']);
            }
        }
        return $values + ['device' => $id, 'power' => $plug['power'] ?? null];
    }

    // The Refresh button: the service reads each plug every few seconds, so its latest is current
    public function refreshDevice($deviceId) {
        foreach ($this->updateDevices() as $device) {
            if ($device['device'] === $deviceId) {
                return $device;
            }
        }
        throw new Exception('This Kasa plug was not found on the network');
    }

    public function processCommands($max) {
        $pdo = getDatabaseConnection($this->config);
        $pdo->exec("UPDATE command_queue SET status = 'pending', processed_at = NULL
                    WHERE status = 'processing' AND brand = 'kasa' AND processed_at < NOW() - INTERVAL 5 MINUTE");
        $stmt = $pdo->prepare("SELECT id, device, command FROM command_queue WHERE status = 'pending' AND brand = 'kasa'
                               ORDER BY created_at, id LIMIT " . max(1, min(20, $max)));
        $stmt->execute();
        $commands = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$commands) {
            return ['processed' => 0, 'results' => []];
        }

        // Only the newest command per plug matters; older ones are skipped
        $latest = [];
        foreach ($commands as $command) {
            $latest[$command['device']] = $command;
        }
        $done = $pdo->prepare("UPDATE command_queue SET status = ?, processed_at = CURRENT_TIMESTAMP, error_message = ? WHERE id = ?");
        $results = [];
        foreach ($commands as $command) {
            if ($latest[$command['device']]['id'] !== $command['id']) {
                $done->execute(['skipped', 'Superseded by a newer command', $command['id']]);
                continue;
            }
            $pdo->prepare("UPDATE command_queue SET status = 'processing', processed_at = CURRENT_TIMESTAMP WHERE id = ?")
                ->execute([$command['id']]);
            try {
                $cmd = json_decode($command['command'], true) ?: [];
                if (($cmd['name'] ?? '') !== 'turn') {
                    throw new Exception('Kasa plugs only turn on and off');
                }
                $result = $this->call('/set', ['id' => $command['device'], 'on' => $cmd['value'] === 'on']);
                $this->saveDevice($pdo, $result['device']);
                $done->execute(['completed', null, $command['id']]);
                $results[] = ['command_id' => $command['id'], 'success' => true];
            } catch (Exception $e) {
                $done->execute(['failed', substr($e->getMessage(), 0, 250), $command['id']]);
                $results[] = ['command_id' => $command['id'], 'success' => false, 'error' => $e->getMessage()];
            }
        }
        return ['processed' => count($results), 'results' => $results];
    }
}
