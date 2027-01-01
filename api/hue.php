<?php

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class HueRoutes {
    private $app;
    private $config;
    private $log;
    private $pdo;
    
    public function __construct($app, $config, $log) {
        $this->app = $app;
        $this->config = $config;
        $this->log = $log;
        
        // Initialize Hue bridge configuration
        $this->bridgeIP = $config['hue_bridge_ip'];
        $this->apiKey = $config['hue_api_key'];
        
        if (empty($this->bridgeIP) || empty($this->apiKey)) {
            $this->log->logErrorMsg("Hue bridge configuration missing in config");
        }
        
        // Initialize database connection
        try {
            $this->pdo = getDatabaseConnection($config);
        } catch (Exception $e) {
            $this->log->logErrorMsg("Failed to initialize database connection: " . $e->getMessage());
            throw $e;
        }
    }
    
    public function register() {
        $hueInstance = $this;  // Store instance reference
    
        // Update Hue devices route
        $this->app->get('/update-hue-devices', function (Request $request, Response $response) use ($hueInstance) {
            try {
                $timing = [];
                $result = measureExecutionTime(function() use ($hueInstance, &$timing) {
                    // Initialize API timing measurement
                    $api_timing = measureExecutionTime(function() use ($hueInstance) {
                        $hueResponse = $hueInstance->getDevices();
                        if ($hueResponse['statusCode'] !== 200) {
                            throw new Exception('Failed to get devices from Hue Bridge');
                        }
                        
                        $devices = json_decode($hueResponse['body'], true);
                        if (!$devices || !isset($devices['data'])) {
                            throw new Exception('Failed to parse Hue Bridge response');
                        }
                        
                        return $devices;
                    });
                    $timing['devices'] = ['duration' => $api_timing['duration']];
                    
                    // Process each device
                    $states_timing = measureExecutionTime(function() use ($api_timing, $hueInstance) {
                        $pdo = getDatabaseConnection($hueInstance->config);
                        $updated_devices = array();
                        $connectivity = $hueInstance->getConnectivity();
                        
                        foreach ($api_timing['result']['data'] as $device) {
                            $updated_devices[] = $hueInstance->updateDeviceDatabase($device, $connectivity);
                        }
                        return $updated_devices;
                    });
                    
                    $timing['states'] = ['duration' => $states_timing['duration']];
                    
                    return [
                        'devices' => $states_timing['result'],
                        'updated' => date('c'),
                        'timing' => $timing
                    ];
                });
                
                return sendSuccessResponse($response, $result['result']);
            } catch (Exception $e) {
                return sendErrorResponse($response, $e, $hueInstance->log);
            }
        });
    
        // Process command queue for Hue devices
        $this->app->get('/process-hue-commands', function (Request $request, Response $response) use ($hueInstance) {
            try {
                $maxCommands = $request->getQueryParams()['max'] ?? 5;
                $result = $hueInstance->processBatch($maxCommands);
                return sendSuccessResponse($response, $result);
            } catch (Exception $e) {
                return sendErrorResponse($response, $e, $hueInstance->log);
            }
        });
    }
    
    public function getNextBatch($limit = 5) {
        $this->pdo->beginTransaction();
        try {
            // Add timeout check - reset commands stuck processing for >5 minutes
            $stmt = $this->pdo->prepare("
                UPDATE command_queue 
                SET status = 'pending',
                    processed_at = NULL
                WHERE status = 'processing' 
                AND processed_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)
            ");
            $stmt->execute();
    
            // Get next batch of pending Hue commands
            $stmt = $this->pdo->prepare("
                SELECT id, device, model, command 
                FROM command_queue
                WHERE status = 'pending'
                AND brand = 'hue'
                ORDER BY created_at ASC, id ASC
                LIMIT :limit
            ");
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            $commands = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Mark these commands as processing
            if (!empty($commands)) {
                $ids = array_column($commands, 'id');
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $this->pdo->prepare("
                    UPDATE command_queue
                    SET status = 'processing',
                        processed_at = CURRENT_TIMESTAMP
                    WHERE id IN ($placeholders)
                ");
                $stmt->execute($ids);
            }
            
            $this->pdo->commit();
            return $commands;
            
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
    
    public function getNextBatchWithSuperseding($limit = 20) {
        $this->pdo->beginTransaction();
        try {
            // Add timeout check - reset commands stuck processing for >5 minutes
            $stmt = $this->pdo->prepare("
                UPDATE command_queue 
                SET status = 'pending',
                    processed_at = NULL
                WHERE status = 'processing' 
                AND processed_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)
                AND brand = 'hue'
            ");
            $stmt->execute();
    
            // First, get all pending commands for Hue devices
            $stmt = $this->pdo->prepare("
                SELECT cq.id, cq.device, cq.model, cq.command, cq.created_at
                FROM command_queue cq
                WHERE cq.status = 'pending'
                AND cq.brand = 'hue'
                ORDER BY cq.created_at ASC, cq.id ASC
            ");
            $stmt->execute();
            $allCommands = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Group commands by device
            $commandsByDevice = [];
            foreach ($allCommands as $command) {
                $deviceId = $command['device'];
                if (!isset($commandsByDevice[$deviceId])) {
                    $commandsByDevice[$deviceId] = [];
                }
                $commandsByDevice[$deviceId][] = $command;
            }
            
            // For each device, keep only the latest command of each type
            $finalCommands = [];
            foreach ($commandsByDevice as $deviceId => $deviceCommands) {
                $latestByType = [];
                
                foreach ($deviceCommands as $command) {
                    $cmdData = json_decode($command['command'], true);
                    $cmdType = $cmdData['name'] ?? 'unknown';
                    
                    // For each command type, keep track of the latest command
                    if (!isset($latestByType[$cmdType]) || 
                        strtotime($command['created_at']) >= strtotime($latestByType[$cmdType]['created_at'])) {
                        $latestByType[$cmdType] = $command;
                    }
                }
                
                // Add all latest commands to final list
                foreach ($latestByType as $type => $command) {
                    $finalCommands[] = $command;
                }
            }
            
            // Sort by created_at and limit to requested number
            usort($finalCommands, function($a, $b) {
                return strtotime($a['created_at']) - strtotime($b['created_at']);
            });
            $finalCommands = array_slice($finalCommands, 0, $limit);
            
            // Mark selected commands as processing
            if (!empty($finalCommands)) {
                $ids = array_column($finalCommands, 'id');
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $this->pdo->prepare("
                    UPDATE `command_queue`
                    SET `status` = 'processing',
                        `processed_at` = CURRENT_TIMESTAMP
                    WHERE `id` IN ($placeholders)
                ");
                $stmt->execute($ids);
                
                // Mark superseded commands as skipped
                if (count($allCommands) > count($finalCommands)) {
                    // Get IDs of commands we're not processing
                    $processedIds = array_column($finalCommands, 'id');
                    $skippedIds = array_values(array_filter(array_column($allCommands, 'id'), function($id) use ($processedIds) {
                        return !in_array($id, $processedIds);
                    }));
                    
                    if (!empty($skippedIds)) {
                        $skipPlaceholders = implode(',', array_fill(0, count($skippedIds), '?'));
                        $stmt = $this->pdo->prepare("
                            UPDATE `command_queue`
                            SET `status` = 'skipped',
                                `processed_at` = CURRENT_TIMESTAMP,
                                `error_message` = 'Superseded by newer command'
                            WHERE `id` IN ($skipPlaceholders)
                        ");
                        $stmt->execute($skippedIds);
                        
                        $this->log->logInfoMsg("Skipped " . count($skippedIds) . " superseded commands");
                    }
                }
            }
            
            $this->pdo->commit();
            return $finalCommands;
            
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
    
    public function markCommandComplete($id, $success = true, $errorMessage = null) {
        $stmt = $this->pdo->prepare("
            UPDATE command_queue
            SET 
                status = :status,
                processed_at = CURRENT_TIMESTAMP,
                error_message = :error_message
            WHERE id = :id
        ");
        
        $stmt->execute([
            'status' => $success ? 'completed' : 'failed',
            'error_message' => $errorMessage,
            'id' => $id
        ]);
    }

    public function getDevices() {
        global $log;
        $log->logInfoMsg("Getting all devices from Hue Bridge");
        $curl = curl_init();
        
        curl_setopt_array($curl, array(
            CURLOPT_URL => "https://{$this->bridgeIP}/clip/v2/resource/light",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_SSL_VERIFYPEER => 0,
            CURLOPT_HTTPHEADER => array(
                'hue-application-key: ' . $this->apiKey
            )
        ));
        
        $response = curl_exec($curl);
        $statusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        
        if ($response === false) {
            $error = curl_error($curl);
            curl_close($curl);
            throw new Exception('Failed to connect to Hue Bridge: ' . $error);
        }
        
        curl_close($curl);
        
        return [
            'body' => $response,
            'statusCode' => $statusCode
        ];
    }
    
    // Send the batch's commands to the bridge all at once (each light on its own connection, in parallel), so a
    // button or group that changes several lights changes them together, in about the time of one request
    public function processBatch($maxCommands = 5) {
        try {
            $commands = $this->getNextBatchWithSuperseding($maxCommands);
            $results = [];
            $multi = curl_multi_init();
            curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, 6);  // a few at a time: the bridge is small
            $pending = [];  // command id => [command, curl handle]
            foreach ($commands as $command) {
                try {
                    $curl = $this->lightRequest($command['device'], json_decode($command['command'], true));
                    curl_multi_add_handle($multi, $curl);
                    $pending[$command['id']] = [$command, $curl];
                } catch (Exception $e) {
                    $this->markCommandComplete($command['id'], false, $e->getMessage());
                    $results[] = ['command_id' => $command['id'], 'error' => $e->getMessage(), 'success' => false];
                }
            }
            do {
                $status = curl_multi_exec($multi, $running);
                if ($running) curl_multi_select($multi, 0.5);
            } while ($running && $status === CURLM_OK);

            foreach ($pending as $id => [$command, $curl]) {
                try {
                    $this->checkLightResponse($curl);
                    $this->markCommandComplete($id, true);
                    $results[] = ['command_id' => $id, 'result' => ['success' => true, 'message' => 'Command sent successfully'], 'success' => true];
                } catch (Exception $e) {
                    $this->markCommandComplete($id, false, $e->getMessage());
                    $results[] = ['command_id' => $id, 'error' => $e->getMessage(), 'success' => false];
                }
                curl_multi_remove_handle($multi, $curl);
                curl_close($curl);
            }
            curl_multi_close($multi);

            return [
                'success' => true,
                'processed' => count($results),
                'results' => $results
            ];
        } catch (Exception $e) {
            throw new Exception('Failed to process Hue commands: ' . $e->getMessage());
        }
    }

    // Hue takes color temperature in mirek (1,000,000 / Kelvin), 153 (6500 K) to 500 (2000 K)
    private static function kelvinToMirek($kelvin) {
        return max(153, min(500, (int)round(1000000 / max(1, (int)$kelvin))));
    }

    // The device's preferred color temperature in Kelvin, or null when it's "leave as is" or not supported
    private function preferredColorTemp($device) {
        $stmt = $this->pdo->prepare("SELECT preferredColorTem, supportCmds FROM devices WHERE device = ?");
        $stmt->execute([$device]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || !$row['preferredColorTem'] || !in_array('colorTem', json_decode($row['supportCmds'] ?: '[]', true) ?: [], true)) {
            return null;
        }
        return (int)$row['preferredColorTem'];
    }

    // A ready-to-send request for one light's command (run by processBatch); the bridge fades the change as usual
    private function lightRequest($device, $cmd) {
        // Validate basic parameters
        if (!$device) {
            throw new Exception('Device ID is required');
        }
        
        // Validate command structure
        if (!is_array($cmd) || !isset($cmd['name'])) {
            throw new Exception('Invalid command format');
        }
        
        // Transform command based on type
        $hueCmd = [];
        
        // Handle different command types
        switch ($cmd['name']) {
            case 'brightness':
                if (!isset($cmd['value']) || !is_numeric($cmd['value'])) {
                    throw new Exception('Brightness value must be a number');
                }
                $hueCmd = [
                    'on' => [
                        'on' => true
                    ],
                    'dimming' => [
                        'brightness' => (int)$cmd['value']
                    ]
                ];
                break;
                
            case 'turn':
                if (!isset($cmd['value']) || !in_array($cmd['value'], ['on', 'off'])) {
                    throw new Exception('Turn command must specify "on" or "off"');
                }
                $hueCmd = [
                    'on' => [
                        'on' => ($cmd['value'] === 'on')
                    ]
                ];
                break;

            case 'colorTem':
                if (!isset($cmd['value']) || !is_numeric($cmd['value'])) {
                    throw new Exception('Color temperature must be a number (Kelvin)');
                }
                $hueCmd = ['color_temperature' => ['mirek' => self::kelvinToMirek($cmd['value'])]];
                break;
                
            default:
                throw new Exception('Unsupported command type: ' . $cmd['name']);
        }

        // Turning on (or dimming, which also turns on) applies the device's preferred warmth in the same request
        if (!empty($hueCmd['on']['on']) && ($kelvin = $this->preferredColorTemp($device))) {
            $hueCmd['color_temperature'] = ['mirek' => self::kelvinToMirek($kelvin)];
        }
        // A slow change (shared/light_fade.php): the bridge and the bulb do it, in milliseconds
        if (!empty($cmd['fade'])) $hueCmd['dynamics'] = ['duration' => (int)$cmd['fade'] * 1000];
    

        if (empty($this->bridgeIP) || empty($this->apiKey)) {
            throw new Exception('Hue bridge configuration missing');
        }
        $url = "https://{$this->bridgeIP}/clip/v2/resource/light/{$device}";
        $curl = curl_init();
        if ($curl === false) {
            throw new Exception('Failed to initialize curl');
        }
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_SSL_VERIFYPEER => 0,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => array(
                'hue-application-key: ' . $this->apiKey,
                'Content-Type: application/json'
            ),
            CURLOPT_POSTFIELDS => json_encode($hueCmd)
        ));
        $this->log->logInfoMsg("Sending command to Hue bridge at " . gmdate('H:i:s') . sprintf('.%03dZ', (int)(fmod(microtime(true), 1) * 1000))
            . ": $url " . json_encode($hueCmd));
        return $curl;
    }

    // Whether the bridge took a light's command (throws with the reason if not)
    private function checkLightResponse($curl) {
        $response = curl_multi_getcontent($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if ($httpCode === 0) {
            throw new Exception("Failed to connect to Hue bridge at {$this->bridgeIP}: " . curl_error($curl));
        }
        $this->log->logInfoMsg("Hue bridge response (HTTP $httpCode): $response");
        // 207: the bridge accepted the command but can't reach the light (often switched off at the wall)
        if ($httpCode === 207 && strpos((string)$response, 'communication_error') !== false) {
            throw new Exception("Light not reachable by the Hue bridge (switched off at the wall or out of range)");
        }
        if ($httpCode !== 200) {
            throw new Exception("Failed to communicate with Hue bridge (HTTP $httpCode): $response");
        }
        $result = json_decode((string)$response, true);
        if (is_array($result) && isset($result[0]['error'])) {
            throw new Exception($result[0]['error']['description']);
        }
    }

    // Zigbee status of each Hue device ("connected", "connectivity_issue", ...), keyed by device id.
    // Lights point at their device through owner.rid. Null if the bridge couldn't be asked.
    public function getConnectivity() {
        $curl = curl_init("https://{$this->bridgeIP}/clip/v2/resource/zigbee_connectivity");
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_SSL_VERIFYPEER => 0,
            CURLOPT_HTTPHEADER => ['hue-application-key: ' . $this->apiKey]
        ]);
        $response = curl_exec($curl);
        $statusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($response === false || $statusCode !== 200) {
            return null;
        }
        $connectivity = [];
        foreach (json_decode($response, true)['data'] ?? [] as $item) {
            $connectivity[$item['owner']['rid']] = $item['status'];
        }
        return $connectivity;
    }

    // Re-read one light from the bridge now (the Refresh button)
    public function refreshDevice($deviceId) {
        $hueResponse = $this->getDevices();
        if ($hueResponse['statusCode'] !== 200) {
            throw new Exception('Failed to get devices from Hue Bridge');
        }
        foreach (json_decode($hueResponse['body'], true)['data'] ?? [] as $device) {
            if ($device['id'] === $deviceId) {
                return $this->updateDeviceDatabase($device, $this->getConnectivity());
            }
        }
        throw new Exception('The Hue Bridge no longer lists this light');
    }

    public function updateDeviceDatabase($device, $connectivity = null) {
        if (!$this->pdo) {
            throw new Exception("Database connection not initialized");
        }
    
        global $log;
        //$log->logInfoMsg("Raw Hue device data: " . json_encode($device, JSON_PRETTY_PRINT));
        
        $stmt = $this->pdo->prepare("SELECT * FROM devices WHERE device = ?");
        $stmt->execute([$device['id']]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($current && $current['brand'] !== 'hue') {
            return $current;  // moved off the bridge (e.g. to Zigbee2MQTT): its new brand keeps it up to date
        }
        
        // Online means the bridge can reach the light over Zigbee (what the Hue app shows as reachable);
        // when connectivity couldn't be read, keep the light online rather than greying everything out
        $ownerStatus = $connectivity[$device['owner']['rid'] ?? ''] ?? null;
        $new_values = [
            'device' => $device['id'],
            'model' => $device['metadata']['archetype'],
            'device_name' => $device['metadata']['name'],
            'controllable' => 1,
            'retrievable' => 1,
            // Only what this light can actually do (white-only bulbs have no color_temperature, plugs no dimming)
            'supportCmds' => json_encode(array_values(array_filter([
                'turn',
                isset($device['dimming']) ? 'brightness' : null,
                isset($device['color_temperature']) ? 'colorTem' : null,
                isset($device['color']) ? 'color' : null
            ]))),
            'brand' => 'hue',
            'online' => $ownerStatus === null ? true : $ownerStatus === 'connected',
            'powerState' => $device['on']['on'] ? 'on' : 'off',
            // The bridge reports its lowest dim level as 0; the Hue app shows it as 1%
            'brightness' => isset($device['dimming']) ? max(1, round($device['dimming']['brightness'])) : null,
            'colorTemp' => isset($device['color_temperature']) ? $device['color_temperature']['mirek'] : null
        ];

        
        if (!$current) {
            $log->logInfoMsg("New Hue device detected: {$device['id']}");
            $updates = [];
            $params = [];
            foreach ($new_values as $key => $value) {
                if ($value !== null) {
                    $updates[] = "$key = :$key";
                    $params[":$key"] = $value;
                }
            }
            
            if (!empty($updates)) {
                $sql = "INSERT INTO devices SET " . implode(", ", $updates);
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($params);
            }
            return $new_values;
        }
        
        $changes = [];
        $updates = [];
        $params = [':device' => $device['id']];
        
        foreach ($new_values as $key => $value) {
            if ($value === null && (!isset($current[$key]) || $current[$key] === null)) {
                continue;
            }
            
            if ($key === 'online') {
                $current_value = (bool)$current[$key];
                $new_value = (bool)$value;
            } else if (is_numeric($value) && isset($current[$key]) && is_numeric($current[$key])) {
                // For numeric values like brightness, ensure we're comparing as numbers
                $current_value = (float)$current[$key];
                $new_value = (float)$value;
            } else {
                $current_value = $current[$key];
                $new_value = $value;
            }
            
            if ($current_value !== $new_value) {
                $changes[] = "$key changed from $current_value to $new_value";
                $updates[] = "$key = :$key";
                $params[":$key"] = $key === 'online' ? ($value ? 1 : 0) : $value;
            }
        }
        
        if (!empty($updates)) {
            $sql = "UPDATE devices SET " . implode(", ", $updates) . " WHERE device = :device";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $log->logInfoMsg("Updated Hue device {$device['id']}: " . implode(", ", $changes));
        }
        
        return $new_values;
    }
}