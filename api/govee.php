<?php

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

require_once __DIR__ . '/../shared/govee_lan.php';

// The color a Govee light is showing, as #rrggbb for its icon (js/devices.js deviceIconColor): its RGB color, or in
// white mode (a color temperature in kelvin, color all zero) the tint of that white. Null when it says neither.
function goveeLightColor($color, $kelvin) {
    $kelvin = (int)$kelvin;
    if ($kelvin > 0) {
        // Kelvin to RGB (Tanner Helland's fit of the blackbody curve), 1000-40000 K
        $t = max(1000, min(40000, $kelvin)) / 100;
        $r = $t <= 66 ? 255 : 329.698727446 * pow($t - 60, -0.1332047592);
        $g = $t <= 66 ? 99.4708025861 * log($t) - 161.1195681661 : 288.1221695283 * pow($t - 60, -0.0755148492);
        $b = $t >= 66 ? 255 : ($t <= 19 ? 0 : 138.5177312231 * log($t - 10) - 305.0447927307);
        $color = ['r' => $r, 'g' => $g, 'b' => $b];
    }
    if (!is_array($color) || !isset($color['r'], $color['g'], $color['b'])) return null;
    $rgb = array_map(fn($k) => (int)round(max(0, min(255, (float)$color[$k]))), ['r', 'g', 'b']);
    if (!array_sum($rgb)) return null;  // all zero: no color reported
    return vsprintf('#%02x%02x%02x', $rgb);
}

class GoveeRoutes {
    private $app;
    private $config;
    private $log;
    private $pdo;
    
    public function __construct($app, $config, $log) {
        $this->app = $app;
        $this->config = $config;
        $this->log = $log;
        
        // Initialize Govee API configuration
        if (empty($this->config['govee_api_key']) || empty($this->config['govee_api_url'])) {
            $this->log->logErrorMsg("Govee API configuration missing in config");
        }
        
        // Initialize database connection
        try {
            $this->pdo = getDatabaseConnection($config);
            
            // The color each light shows (goveeLightColor), for its icon
            if (!schemaReady('devices_light_color', __FILE__)) {
                $this->pdo->exec("ALTER TABLE devices ADD COLUMN IF NOT EXISTS light_color VARCHAR(7) NULL");
                schemaMarkReady('devices_light_color', __FILE__);
            }

            // Create govee_api_calls table if it doesn't exist (once: shared/schema_cache.php)
            if (!schemaReady('govee_api_calls', __FILE__)) $this->pdo->exec("
                CREATE TABLE IF NOT EXISTS govee_api_calls (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    `API-RateLimit-Remaining` INT,
                    `API-RateLimit-Reset` DATETIME,
                    `API-RateLimit-Limit` INT,
                    `X-RateLimit-Limit` INT,
                    `X-RateLimit-Remaining` INT,
                    `X-RateLimit-Reset` DATETIME,
                    `X-Response-Time` INT,
                    `Date` DATETIME
                )
            ");
            schemaMarkReady('govee_api_calls', __FILE__);
        } catch (Exception $e) {
            $this->log->logErrorMsg("Failed to initialize database connection: " . $e->getMessage());
            throw $e;
        }
    }

    private function logAPICall($headers) {
        // Parse all known rate limit headers
        $values = [
            'API-RateLimit-Remaining' => null,
            'API-RateLimit-Reset' => null,
            'API-RateLimit-Limit' => null,
            'X-RateLimit-Limit' => null,
            'X-RateLimit-Remaining' => null,
            'X-RateLimit-Reset' => null,
            'X-Response-Time' => null
        ];
    
        // If headers is a string, split it into lines
        if (is_string($headers)) {
            $headerLines = array_filter(explode("\r\n", $headers));
        } else {
            $headerLines = $headers;
        }
    
        foreach ($headerLines as $line) {
            $line = trim($line);
            if (empty($line)) continue;
            
            // Skip the HTTP/1.1 status line
            if (strpos($line, 'HTTP/') === 0) continue;
            
            if (strpos($line, ':') === false) continue;
            
            list($name, $value) = array_map('trim', explode(':', $line, 2));
            
            switch (strtolower($name)) {
                case 'api-ratelimit-remaining':
                    $values['API-RateLimit-Remaining'] = (int)$value;
                    break;
                case 'api-ratelimit-reset':
                    $values['API-RateLimit-Reset'] = date('Y-m-d H:i:s', (int)$value);
                    break;
                case 'api-ratelimit-limit':
                    $values['API-RateLimit-Limit'] = (int)$value;
                    break;
                case 'x-ratelimit-limit':
                    $values['X-RateLimit-Limit'] = (int)$value;
                    break;
                case 'x-ratelimit-remaining':
                    $values['X-RateLimit-Remaining'] = (int)$value;
                    break;
                case 'x-ratelimit-reset':
                    $values['X-RateLimit-Reset'] = date('Y-m-d H:i:s', (int)$value);
                    break;
                case 'x-response-time':
                    $values['X-Response-Time'] = (int)str_replace(['ms', ' '], '', $value);
                    break;
            }
        }
    
        // Insert into database
        $sql = "INSERT INTO govee_api_calls (
            `API-RateLimit-Remaining`,
            `API-RateLimit-Reset`,
            `API-RateLimit-Limit`,
            `X-RateLimit-Limit`,
            `X-RateLimit-Remaining`,
            `X-RateLimit-Reset`,
            `X-Response-Time`,
            `Date`
        ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $values['API-RateLimit-Remaining'],
            $values['API-RateLimit-Reset'],
            $values['API-RateLimit-Limit'],
            $values['X-RateLimit-Limit'],
            $values['X-RateLimit-Remaining'],
            $values['X-RateLimit-Reset'],
            $values['X-Response-Time']
        ]);
        
        return $values;
    }
    
    private function canMakeRequest() {
        // Get the most recent rate limit information
        $stmt = $this->pdo->query("
            SELECT 
                `API-RateLimit-Remaining`,
                `API-RateLimit-Reset`,
                `X-RateLimit-Remaining`,
                `X-RateLimit-Reset`
            FROM govee_api_calls
            ORDER BY id DESC
            LIMIT 1
        ");
        
        $limits = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$limits) {
            return true; // If no limits are recorded, allow the request
        }
        
        $now = time();
        
        // Check API rate limit
        if ($limits['API-RateLimit-Remaining'] !== null) {
            $resetTime = strtotime($limits['API-RateLimit-Reset']);
            if ($now < $resetTime && $limits['API-RateLimit-Remaining'] <= 0) {
                return false;
            }
        }
        
        // Check X rate limit
        if ($limits['X-RateLimit-Remaining'] !== null) {
            $resetTime = strtotime($limits['X-RateLimit-Reset']);
            if ($now < $resetTime && $limits['X-RateLimit-Remaining'] <= 0) {
                return false;
            }
        }
        
        return true;
    }
    
    // Seconds until the limit that ran out resets, from the newest logged reply (0 if neither ran out).
    // Only the exhausted limit counts: the daily reset is always hours away, so also waiting on it when just
    // the per-minute limit ran out used to stall Govee commands until the next day.
    private function getWaitTime() {
        $limits = $this->pdo->query("
            SELECT `API-RateLimit-Remaining`, `API-RateLimit-Reset`, `X-RateLimit-Remaining`, `X-RateLimit-Reset`
            FROM govee_api_calls
            ORDER BY id DESC
            LIMIT 1
        ")->fetch(PDO::FETCH_ASSOC);
        if (!$limits) {
            return 0;
        }

        $now = time();
        $waitTime = 0;
        foreach (['API-RateLimit', 'X-RateLimit'] as $limit) {
            $remaining = $limits["$limit-Remaining"];
            $resetTime = $limits["$limit-Reset"] ? strtotime($limits["$limit-Reset"]) : 0;
            if ($remaining !== null && $remaining <= 0 && $resetTime > $now) {
                $waitTime = max($waitTime, $resetTime - $now);
            }
        }
        return $waitTime;
    }

    public function register() {
        $goveeInstance = $this;  // Store instance reference
    
        // Update Govee devices route
        // ?new_only=1 fetches just the device list (one API call) and adds devices HomeIO doesn't have yet
        $this->app->get('/update-govee-devices', function (Request $request, Response $response) use ($goveeInstance) {
            try {
                $timing = [];
                $newOnly = !empty($request->getQueryParams()['new_only']);
                $result = measureExecutionTime(function() use ($goveeInstance, &$timing, $newOnly) {
                    // Initialize API timing measurement
                    $api_timing = measureExecutionTime(function() use ($goveeInstance) {
                        $goveeResponse = $goveeInstance->getDevices();
                        if ($goveeResponse['statusCode'] !== 200) {
                            throw new Exception('Failed to get devices from Govee API');
                        }
                        
                        $devices = json_decode($goveeResponse['body'], true);
                        if (!$devices || !isset($devices['data']['devices'])) {
                            throw new Exception('Failed to parse Govee API response');
                        }
                        
                        return $devices['data']['devices'];
                    });
                    $timing['devices'] = ['duration' => $api_timing['duration']];
                    
                    // Process each device
                    $states_timing = measureExecutionTime(function() use ($api_timing, $goveeInstance, $newOnly) {
                        $updated_devices = array();
                        $known = $newOnly ? $goveeInstance->pdo->query("SELECT device FROM devices WHERE brand = 'govee'")->fetchAll(PDO::FETCH_COLUMN) : [];
                        // Lights with LAN Control answer locally, which saves their cloud state calls
                        $lan = $newOnly ? [] : goveeLanStatuses($goveeInstance->pdo, goveeLanDevices($goveeInstance->pdo));

                        foreach ($api_timing['result'] as $device) {
                            if ($newOnly && in_array($device['device'], $known, true)) continue;
                            $updated_devices[] = $goveeInstance->updateDeviceDatabase($device, $lan[$device['device']] ?? null);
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
                return sendErrorResponse($response, $e, $goveeInstance->log);
            }
        });
    
        // The LAN lights' state, read locally (every second by scripts/govee_updater.php): changes made in the Govee
        // app or with the light's own button show up at once. Looks for LAN lights again every few minutes, and
        // straight away when one stops answering (its address may have changed).
        $this->app->get('/update-govee-lan', function (Request $request, Response $response) use ($goveeInstance) {
            try {
                return sendSuccessResponse($response, $goveeInstance->updateLan());
            } catch (Exception $e) {
                return sendErrorResponse($response, $e, $goveeInstance->log);
            }
        });

        // Process command queue for Govee devices
        $this->app->get('/process-govee-commands', function (Request $request, Response $response) use ($goveeInstance) {
            try {
                $maxCommands = $request->getQueryParams()['max'] ?? 5;
                $result = $goveeInstance->processBatch($maxCommands);
                return sendSuccessResponse($response, $result);
            } catch (Exception $e) {
                return sendErrorResponse($response, $e, $goveeInstance->log);
            }
        });
    }

    public function getDevices() {
        $this->log->logInfoMsg("Getting all devices from Govee API");
        
        if (!$this->canMakeRequest()) {
            throw new Exception("Rate limit reached. Please try again later.");
        }
        
        $curl = curl_init();
        
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://developer-api.govee.com/v1/devices',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_HTTPHEADER => array(
                'Govee-API-Key: ' . $this->config['govee_api_key'],
                'Content-Type: application/json'
            )
        ));
        
        $response = curl_exec($curl);
        
        if ($response === false) {
            $error = curl_error($curl);
            curl_close($curl);
            throw new Exception('Failed to connect to Govee API: ' . $error);
        }
        
        $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        $headers = substr($response, 0, $header_size);
        $body = substr($response, $header_size);
        $statusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        
        curl_close($curl);
        
        // Log API rate limits
        $this->logAPICall($headers);
        
        return [
            'body' => $body,
            'statusCode' => $statusCode
        ];
    }

    public function getDeviceState($device) {
        //$this->log->logInfoMsg("Getting state for Govee device: {$device['device']}");
        
        if (!$this->canMakeRequest()) {
            throw new Exception("Rate limit reached. Please try again later.");
        }
        
        $curl = curl_init();
        
        curl_setopt_array($curl, [
            CURLOPT_URL => 'https://developer-api.govee.com/v1/devices/state?device=' . 
                          urlencode($device['device']) . "&model=" . urlencode($device['model']),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_HTTPHEADER => [
                'Govee-API-Key: ' . $this->config['govee_api_key'],
                'Content-Type: application/json'
            ]
        ]);
        
        $response = curl_exec($curl);
        
        if ($response === false) {
            $error = curl_error($curl);
            curl_close($curl);
            throw new Exception('Failed to get device state: ' . $error);
        }
        
        $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        $headers = substr($response, 0, $header_size);
        $body = substr($response, $header_size);
        $statusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        
        curl_close($curl);
        
        // Log API rate limits
        $this->logAPICall($headers);
        
        if ($statusCode !== 200) {
            throw new Exception("Failed to get device state (HTTP $statusCode)");
        }
        
        $result = json_decode($body, true);
        if (!isset($result['data']['properties']) || !is_array($result['data']['properties'])) {
            return null;
        }

        // Govee returns properties as a list of single-key objects: [{"online":true},{"powerState":"on"},...]
        $state = [];
        foreach ($result['data']['properties'] as $property) {
            if (is_array($property)) {
                $state = array_merge($state, $property);
            }
        }
        return $state;
    }

    public function getNextBatch($limit = 20) {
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
    
            // Get next batch of pending Govee commands
            $stmt = $this->pdo->prepare("
                SELECT id, device, model, command 
                FROM command_queue
                WHERE status = 'pending'
                AND brand = 'govee'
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

    public function processBatch($maxCommands = 5) {
        try {
            if (!$this->canMakeRequest() && !goveeLanDevices($this->pdo)) {
                return [
                    'success' => false,
                    'message' => 'Rate limit reached, try again later'
                ];
            }
            
            // Get next batch of commands
            $commands = $this->getNextBatchWithSuperseding($maxCommands);

            // Lights with LAN Control: sent on the home network (instant); any that don't answer go by the cloud
            $lanResults = [];
            $commands = $this->sendLanCommands($commands, $lanResults);
            
            // The whole batch goes out at once (Govee's per-minute limit is per device), so a group of
            // bulbs switches together instead of one after another
            $requests = [];
            foreach ($commands as $command) {
                $requests[$command['id']] = [$command['device'], $command['model'], json_decode($command['command'], true)];
            }
            // A brightness sent to a light that's off lights it, but Govee's cloud keeps reporting it off (only a
            // turn-on changes what it reports), so the updater read it back as off and HomeIO showed it off.
            // Turn it on first, then set the brightness.
            $turnOnFirst = [];
            $isOn = $this->pdo->prepare("SELECT powerState = 'on' FROM devices WHERE device = ?");
            foreach ($requests as $id => [$device, $model, $cmd]) {
                if (($cmd['name'] ?? '') !== 'brightness') continue;
                $isOn->execute([$device]);
                if (!$isOn->fetchColumn()) $turnOnFirst[$id] = [$device, $model, ['name' => 'turn', 'value' => 'on']];
            }
            foreach ($this->sendCommands($turnOnFirst) as $id => $outcome) {
                if ($outcome instanceof Exception) {
                    $this->log->logErrorMsg("Turn on before brightness failed for {$turnOnFirst[$id][0]}: " . $outcome->getMessage());
                }
            }
            $sent = $this->sendCommands($requests);

            $results = [];
            $followUps = [];
            // A light given its own color in this batch doesn't get the preferred warmth after its turn-on
            $colored = [];
            foreach ($requests as [$device, $model, $cmd]) {
                if (in_array($cmd['name'] ?? '', ['color', 'colorTem'], true)) $colored[$device] = true;
            }
            foreach ($commands as $command) {
                $outcome = $sent[$command['id']];
                if ($outcome instanceof Exception) {
                    $this->markCommandComplete($command['id'], false, $outcome->getMessage());
                    $results[] = [
                        'command_id' => $command['id'],
                        'error' => $outcome->getMessage(),
                        'success' => false
                    ];
                    continue;
                }

                $this->markCommandComplete($command['id'], true);
                $results[] = [
                    'command_id' => $command['id'],
                    'result' => $outcome,
                    'success' => true
                ];

                // Govee takes one setting per request, so the preferred warmth follows a turn-on or dim
                $cmd = $requests[$command['id']][2];
                $turnsOn = ($cmd['name'] ?? '') === 'brightness' || (($cmd['name'] ?? '') === 'turn' && ($cmd['value'] ?? '') === 'on');
                if ($turnsOn && empty($colored[$command['device']]) && ($kelvin = $this->preferredColorTemp($command['device']))) {
                    $followUps[$command['id']] = [$command['device'], $command['model'], ['name' => 'colorTem', 'value' => $kelvin]];
                }
            }
            foreach ($this->sendCommands($followUps) as $id => $outcome) {
                if ($outcome instanceof Exception) {
                    $this->log->logErrorMsg("Preferred color temperature failed for {$followUps[$id][0]}: " . $outcome->getMessage());
                }
            }
            
            $results = array_merge($lanResults, $results);
            return [
                'success' => true,
                'processed' => count($results),
                'results' => $results
            ];
            
        } catch (Exception $e) {
            throw new Exception('Failed to process Govee commands: ' . $e->getMessage());
        }
    }
    
    // New method to get commands with superseding logic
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
            ");
            $stmt->execute();
    
            // First, get all pending commands for Govee devices
            $stmt = $this->pdo->prepare("
                SELECT cq.id, cq.device, cq.model, cq.command, cq.created_at
                FROM command_queue cq
                WHERE cq.status = 'pending'
                AND cq.brand = 'govee'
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
                    UPDATE command_queue
                    SET status = 'processing',
                        processed_at = CURRENT_TIMESTAMP
                    WHERE id IN ($placeholders)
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
                            UPDATE command_queue
                            SET status = 'skipped',
                                processed_at = CURRENT_TIMESTAMP,
                                error_message = 'Superseded by newer command'
                            WHERE id IN ($skipPlaceholders)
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

    public function sendCommand($device, $model, $cmd) {
        $curl = $this->prepareCommand($device, $model, $cmd);
        return $this->finishCommand($device, $cmd, $curl, curl_exec($curl));
    }

    // Sends several commands at the same time, one Govee request each, so a group of bulbs switches together.
    // $commands is key => [device, model, cmd]; returns key => result array, or the Exception for that command.
    public function sendCommands($commands) {
        $multi = curl_multi_init();
        $handles = [];
        $results = [];
        foreach ($commands as $key => [$device, $model, $cmd]) {
            try {
                $handles[$key] = $this->prepareCommand($device, $model, $cmd);
                curl_multi_add_handle($multi, $handles[$key]);
            } catch (Exception $e) {
                $results[$key] = $e;
            }
        }

        do {
            $status = curl_multi_exec($multi, $running);
            if ($running && curl_multi_select($multi, 1.0) === -1) {
                usleep(10000);
            }
        } while ($running && $status === CURLM_OK);

        // Transfer errors are reported per handle by curl_multi_info_read, not curl_errno
        $errors = [];
        while ($info = curl_multi_info_read($multi)) {
            $errors[spl_object_id($info['handle'])] = $info['result'];
        }

        foreach ($handles as $key => $curl) {
            [$device, $model, $cmd] = $commands[$key];
            $code = $errors[spl_object_id($curl)] ?? CURLE_OK;
            $response = curl_multi_getcontent($curl);
            curl_multi_remove_handle($multi, $curl);
            try {
                if ($code !== CURLE_OK) {
                    curl_close($curl);
                    throw new Exception("Curl error ($code): " . curl_strerror($code));
                }
                $results[$key] = $this->finishCommand($device, $cmd, $curl, $response);
            } catch (Exception $e) {
                $results[$key] = $e;
            }
        }
        curl_multi_close($multi);
        return $results;
    }

    // Validates a command and returns a ready curl handle for it (not yet sent)
    private function prepareCommand($device, $model, $cmd) {
        $this->log->logInfoMsg("Sending command to Govee API for device: $device");
        
        // Validate basic parameters
        if (!$device || !$model) {
            throw new Exception('Device and model are required');
        }
        
        // Validate command structure
        if (!is_array($cmd) || !isset($cmd['name'])) {
            throw new Exception('Invalid command format');
        }
        
        // Transform command based on type
        $goveeCmd = [];
        
        switch ($cmd['name']) {
            case 'brightness':
                if (!isset($cmd['value']) || !is_numeric($cmd['value'])) {
                    throw new Exception('Brightness value must be a number');
                }
                $goveeCmd = [
                    'name' => 'brightness',
                    'value' => (int)$cmd['value']
                ];
                break;
                
            case 'turn':
                if (!isset($cmd['value']) || !in_array($cmd['value'], ['on', 'off'])) {
                    throw new Exception('Turn command must specify "on" or "off"');
                }
                $goveeCmd = [
                    'name' => 'turn',
                    'value' => $cmd['value']
                ];
                break;

            case 'colorTem':
                if (!isset($cmd['value']) || !is_numeric($cmd['value'])) {
                    throw new Exception('Color temperature must be a number (Kelvin)');
                }
                $goveeCmd = [
                    'name' => 'colorTem',
                    'value' => (int)$cmd['value']
                ];
                break;

            case 'color':  // {r, g, b}, 0-255 each
                if (!is_array($cmd['value'] ?? null)) {
                    throw new Exception('Color must be {r, g, b}');
                }
                $goveeCmd = [
                    'name' => 'color',
                    'value' => array_map(fn($k) => max(0, min(255, (int)($cmd['value'][$k] ?? 0))), ['r' => 'r', 'g' => 'g', 'b' => 'b'])
                ];
                break;
                
            default:
                throw new Exception('Unsupported command type: ' . $cmd['name']);
        }
        
        // The per-minute limit is worth waiting out; the daily one isn't (it resets hours later)
        if (!$this->canMakeRequest()) {
            $waitTime = $this->getWaitTime();
            if ($waitTime > 60) {
                throw new Exception("Govee daily API limit reached; it resets in " . round($waitTime / 3600, 1) . " hours");
            }
            if ($waitTime > 0) {
                sleep($waitTime);
            }
        }
        
        $curl = curl_init();
        
        if ($curl === false) {
            throw new Exception('Failed to initialize curl');
        }
        
        $payload = json_encode([
            'device' => $device,
            'model' => $model,
            'cmd' => $goveeCmd
        ]);

        //$this->log->logInfoMsg("Command payload: " . $payload);
        
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://developer-api.govee.com/v1/devices/control',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => array(
                'Govee-API-Key: ' . $this->config['govee_api_key'],
                'Content-Type: application/json'
            )
        ));

        return $curl;
    }

    // Checks Govee's reply to a sent command, logs the rate limits and updates the device row
    private function finishCommand($device, $cmd, $curl, $response) {
        if ($response === false) {
            $error = curl_error($curl);
            $errno = curl_errno($curl);
            curl_close($curl);
            throw new Exception("Curl error ($errno): $error");
        }
        
        $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        $headers = substr($response, 0, $header_size);
        $body = substr($response, $header_size);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        
        curl_close($curl);
        
        //$this->log->logInfoMsg("Govee API response (HTTP $httpCode): $body");
        
        // Log API rate limits
        $this->logAPICall($headers);
        
        if ($httpCode !== 200) {
            throw new Exception("Failed to communicate with Govee API (HTTP $httpCode): $body");
        }
        
        $result = json_decode($body, true);
        
        // Check for Govee API errors
        if (isset($result['code']) && $result['code'] !== 200) {
            throw new Exception($result['message'] ?? 'Failed to send command to device');
        }
        
        try {
            // Update device state in database
            $stmt = $this->pdo->prepare("
                UPDATE devices 
                SET powerState = CASE 
                        WHEN :cmd_name = 'turn' THEN :cmd_value 
                        WHEN :cmd_name = 'brightness' THEN 'on'
                        ELSE powerState 
                    END,
                    brightness = CASE 
                        WHEN :cmd_name = 'brightness' THEN :brightness_value
                        ELSE brightness 
                    END,
                    light_color = COALESCE(:light_color, light_color),
                    online = 1
                WHERE device = :device
            ");
            
            $stmt->execute([
                'cmd_name' => $cmd['name'],
                'cmd_value' => $cmd['name'] === 'turn' ? $cmd['value'] : null,
                'brightness_value' => $cmd['name'] === 'brightness' ? (int)$cmd['value'] : null,
                // A color or white-temperature command: the icon shows it now (the next read confirms it)
                'light_color' => $cmd['name'] === 'color' ? goveeLightColor($cmd['value'], 0)
                               : ($cmd['name'] === 'colorTem' ? goveeLightColor(null, $cmd['value']) : null),
                'device' => $device
            ]);
            
        } catch (Exception $e) {
            $this->log->logErrorMsg("Failed to update device state in database: " . $e->getMessage());
            // Don't throw here as the command was successful
        }
        
        return [
            'success' => true,
            'message' => 'Command sent successfully'
        ];
    }

    // Sends the batch's commands for LAN lights on the home network and checks each took (by reading the light back).
    // Fills $done with their results and returns the commands still to send by the cloud.
    private function sendLanCommands(array $commands, array &$done) {
        $lan = goveeLanDevices($this->pdo);
        // A fade only works on the LAN: one that would go by the cloud is done at once instead
        foreach ($commands as $command) {
            if (!isset($lan[$command['device']]) && !empty(json_decode($command['command'], true)['fade'])) {
                $this->pdo->prepare("DELETE FROM light_fades WHERE device = ? AND command_id = ?")->execute([$command['device'], $command['id']]);
            }
        }
        if (!$lan) return $commands;
        $isOn = $this->pdo->prepare("SELECT powerState = 'on' FROM devices WHERE device = ?");
        $rest = [];
        foreach ($commands as $command) {
            $ip = $lan[$command['device']] ?? null;
            $cmd = json_decode($command['command'], true);
            $name = $cmd['name'] ?? '';
            if (!$ip || !in_array($name, ['turn', 'brightness', 'colorTem', 'color'], true)) { $rest[] = $command; continue; }
            if (!empty($cmd['fade'])) {
                // The command processor fades it from here (shared/light_fade.php goveeFadeTick)
                $this->markCommandComplete($command['id'], true);
                $done[] = ['command_id' => $command['id'], 'result' => ['success' => true, 'message' => 'Fading on the LAN'], 'success' => true];
                continue;
            }
            $send = [$cmd];
            // Brightness on a light that's off: switch it on first
            if ($name === 'brightness') {
                $isOn->execute([$command['device']]);
                if (!$isOn->fetchColumn()) array_unshift($send, ['name' => 'turn', 'value' => 'on']);
            }
            // The preferred warmth follows a turn-on or dim
            $turnsOn = $name === 'brightness' || ($name === 'turn' && ($cmd['value'] ?? '') === 'on');
            if ($turnsOn && ($kelvin = $this->preferredColorTemp($command['device']))) $send[] = ['name' => 'colorTem', 'value' => $kelvin];

            $state = goveeLanCommand($this->pdo, $command['device'], $ip, $send);
            $wantOn = $name === 'turn' ? $cmd['value'] === 'on' : ($name === 'brightness' ? true : null);
            if (!$state || ($wantOn !== null && $state['on'] !== $wantOn)) {
                $this->log->logInfoMsg("Govee LAN: {$command['device']} at $ip didn't take $name; sending by the cloud");
                $rest[] = $command;
                continue;
            }
            $this->saveLanState($command['device'], $state);
            $this->markCommandComplete($command['id'], true);
            $done[] = ['command_id' => $command['id'], 'result' => ['success' => true, 'message' => 'Sent on the LAN'], 'success' => true];
        }
        return $rest;
    }

    // Records a LAN light's state on its device row, if it changed
    private function saveLanState($device, array $state) {
        $power = $state['on'] ? 'on' : 'off';
        $color = goveeLightColor($state['color'] ?? null, $state['kelvin'] ?? 0);  // null: keep the one known
        $this->pdo->prepare("UPDATE devices SET powerState = ?, brightness = ?, light_color = COALESCE(?, light_color), online = 1
                             WHERE device = ? AND (powerState <=> ? = 0 OR brightness <=> ? = 0 OR online <> 1
                                                   OR (? IS NOT NULL AND light_color <=> ? = 0))")
            ->execute([$power, $state['brightness'], $color, $device, $power, $state['brightness'], $color, $color]);
    }

    // The LAN lights' state now (the /update-govee-lan route). Looks for LAN lights every 5 minutes, and at once when a
    // known one doesn't answer.
    public function updateLan() {
        $stamp = '/tmp/homeio-govee-lan.discovered';
        $lan = goveeLanDevices($this->pdo);
        $states = goveeLanStatuses($this->pdo, $lan);
        $missing = array_diff_key($lan, $states);
        $discovered = false;
        $last = @filemtime($stamp) ?: 0;
        if (time() - $last >= 300 || ($missing && time() - $last >= 15)) {
            @touch($stamp);
            @chmod($stamp, 0666);
            $found = goveeLanDiscover($this->pdo, $this->config);
            $discovered = true;
            foreach (array_diff_key($found, $lan) as $device => $info) {
                $this->log->logInfoMsg("Govee LAN: found $device ({$info['sku']}) at {$info['ip']}");
            }
            if (array_diff_key($found, $lan) || ($missing && array_intersect_key($found, $missing))) {
                $lan = goveeLanDevices($this->pdo);
                $states = goveeLanStatuses($this->pdo, $lan);
            }
        }
        $known = $this->pdo->query("SELECT device FROM devices WHERE brand = 'govee'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($states as $device => $state) {
            if (in_array($device, $known, true)) $this->saveLanState($device, $state);
        }
        return ['lan_devices' => count($lan), 'answered' => count($states), 'discovered' => $discovered];
    }

    // Re-read one device now (the Refresh button): the device list for its details, then its state
    public function refreshDevice($deviceId) {
        $goveeResponse = $this->getDevices();
        if ($goveeResponse['statusCode'] !== 200) {
            throw new Exception('Failed to get devices from Govee API');
        }
        foreach (json_decode($goveeResponse['body'], true)['data']['devices'] ?? [] as $device) {
            if ($device['device'] === $deviceId) {
                return $this->updateDeviceDatabase($device);
            }
        }
        throw new Exception('Govee no longer lists this device');
    }

    // $lanState: the light's state as read on the LAN (goveeLanStatuses), used instead of asking the cloud
    public function updateDeviceDatabase($device, $lanState = null) {
        if (!$this->pdo) {
            throw new Exception("Database connection not initialized");
        }

        if ($lanState) {
            $state = ['online' => true, 'powerState' => $lanState['on'] ? 'on' : 'off', 'brightness' => $lanState['brightness'],
                      'color' => $lanState['color'] ?? null, 'colorTemInKelvin' => $lanState['kelvin'] ?? 0];
        } else {
            try {
                // Get device state separately since Govee requires individual calls
                $state = $this->getDeviceState($device);
            } catch (Exception $e) {
                $this->log->logErrorMsg("Failed to get state for device {$device['device']}: " . $e->getMessage());
                $state = null;
            }
        }
        
        $stmt = $this->pdo->prepare("SELECT * FROM devices WHERE device = ?");
        $stmt->execute([$device['device']]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // CHANGE HERE: Use the actual supportCmds from the device data instead of hardcoding
        $supportCmds = [];
        if (isset($device['supportCmds']) && is_array($device['supportCmds'])) {
            $supportCmds = $device['supportCmds'];
        }
        
        $new_values = [
            'device' => $device['device'],
            'model' => $device['model'],
            'device_name' => $device['deviceName'],
            'controllable' => 1,
            'retrievable' => 1,
            'supportCmds' => json_encode($supportCmds),  // Use the actual supportCmds
            'brand' => 'govee',
            'online' => isset($state['online']) ? (filter_var($state['online'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : 1,
            'powerState' => $state['powerState'] ?? null,
            'brightness' => $state['brightness'] ?? null,
            // The color it shows (Govee reports color {r,g,b}, or colorTemInKelvin / colorTem in white mode)
            'light_color' => goveeLightColor($state['color'] ?? null, $state['colorTemInKelvin'] ?? $state['colorTem'] ?? 0)
        ];
        
        if (!$current) {
            $this->log->logInfoMsg("New Govee device detected: {$device['device']}");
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
        $params = [':device' => $device['device']];
        
        foreach ($new_values as $key => $value) {
            if ($value === null && (!isset($current[$key]) || $current[$key] === null)) {
                continue;
            }
            if ($key === 'light_color' && $value === null) continue;  // not reported this time (a scene): keep the last
            
            if ($key === 'online') {
                $current_value = (bool)$current[$key];
                $new_value = (bool)$value;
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
            $this->log->logInfoMsg("Updated Govee device {$device['device']}: " . implode(", ", $changes));
        }
        
        return $new_values;
    }
}