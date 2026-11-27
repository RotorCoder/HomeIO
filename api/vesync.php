<?php

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class VeSyncRoutes {
    private $app;
    private $config;
    private $log;
    private $last_update;
    private $update_interval = 60;  // Update device status every 60 seconds
    private $token;
    private $account_id;
    
    public function __construct($app, $config, $log) {
        $this->app = $app;
        $this->config = $config;
        $this->log = $log;
    }

    public function register() {
        $vesyncInstance = $this;  // Store instance reference

        // Update VeSync devices route
        $this->app->get('/update-vesync-devices', function (Request $request, Response $response) use ($vesyncInstance) {
            try {
                $timing = [];
                $result = measureExecutionTime(function() use ($vesyncInstance, &$timing) {
                    // Initialize VeSync login
                    $api_timing = measureExecutionTime(function() use ($vesyncInstance) {
                        if (!$vesyncInstance->ensureSession()) {
                            throw new Exception('Failed to login to VeSync API');
                        }

                        $devices = $vesyncInstance->getDevices();
                        if (!$devices && $vesyncInstance->refreshSession()) {
                            $devices = $vesyncInstance->getDevices(); // the saved token had expired
                        }
                        if (!$devices) {
                            throw new Exception('Failed to get devices from VeSync API');
                        }
                        
                        return $devices;
                    });
                    $timing['devices'] = ['duration' => $api_timing['duration']];
                    
                    // Update device states
                    $states_timing = measureExecutionTime(function() use ($api_timing, $vesyncInstance) {
                        $updated_devices = [];
                        $pdo = getDatabaseConnection($vesyncInstance->config);
                        
                        foreach ($api_timing['result'] as $device) {
                            $vesyncInstance->updateDeviceInDatabase($pdo, $device);
                            $updated_devices[] = $device;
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
                return sendErrorResponse($response, $e, $vesyncInstance->log);
            }
        });

        // Process command queue for VeSync devices
        $this->app->get('/process-vesync-commands', function (Request $request, Response $response) use ($vesyncInstance) {
            try {
                $maxCommands = $request->getQueryParams()['max'] ?? 5;
                $result = $vesyncInstance->processBatch($maxCommands);
                return sendSuccessResponse($response, $result);
            } catch (Exception $e) {
                return sendErrorResponse($response, $e, $vesyncInstance->log);
            }
        });
    }

    private function login() {
        $curl = curl_init();
        
        // Calculate hashed password (MD5)
        $hashed_password = md5($this->config['vesync_api']['password']);
        
        $payload = [
            'email' => $this->config['vesync_api']['user'],
            'password' => $hashed_password,
            'timeZone' => 'America/New_York',
            'acceptLanguage' => 'en',
            'appVersion' => '2.8.6',
            'phoneBrand' => 'SM N9005',
            'phoneOS' => 'Android',
            'traceId' => time(),
            'devToken' => '',
            'userType' => '1',
            'method' => 'login'
        ];
        
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://smartapi.vesync.com/cloud/v1/user/login',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json',
                'Accept-Language: en',
                'User-Agent: VeSync/3.2.39 (com.etekcity.vesyncPlatform; build:5; iOS 15.5.0) Alamofire/5.2.1'
            ),
        ));
        
        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        
        if ($httpCode !== 200) {
            $this->log->logErrorMsg("VeSync login failed with HTTP code: $httpCode", false);
            return false;
        }
        
        $result = json_decode($response, true);
        
        if (!isset($result['result']) || !isset($result['result']['token']) || !isset($result['result']['accountID'])) {
            $this->log->logErrorMsg("VeSync login response missing expected fields: " . substr($response, 0, 300), false);
            return false;
        }
        
        // Store token and account_id for subsequent requests
        $this->token = $result['result']['token'];
        $this->account_id = $result['result']['accountID'];

        return true;
    }

    // The updater polls every 30 seconds, and VeSync answers "request is too frequent" when every poll
    // logs in, so the token is saved in the settings table and reused until VeSync rejects it.
    private function ensureSession() {
        if (isset($this->token, $this->account_id)) {
            return true;
        }
        $pdo = getDatabaseConnection($this->config);
        $saved = json_decode(getSetting($pdo, 'vesync_session') ?? '', true);
        if (!empty($saved['token']) && !empty($saved['accountID'])) {
            $this->token = $saved['token'];
            $this->account_id = $saved['accountID'];
            return true;
        }
        return $this->refreshSession();
    }

    // Log in again (after a request was rejected), at most once every 5 minutes so an outage or a
    // changed password cannot turn into a login every poll
    private function refreshSession() {
        $pdo = getDatabaseConnection($this->config);
        $lastLogin = (int)getSetting($pdo, 'vesync_last_login');
        if (time() - $lastLogin < 300) {
            return false;
        }
        setSetting($pdo, 'vesync_last_login', (string)time());
        $this->token = $this->account_id = null;
        if (!$this->login()) {
            return false;
        }
        setSetting($pdo, 'vesync_session', json_encode(['token' => $this->token, 'accountID' => $this->account_id]));
        return true;
    }

    private function getDevices() {
        if (!isset($this->token) || !isset($this->account_id)) {
            $this->log->logErrorMsg("Missing token or account_id. Login required.", false);
            return false;
        }
        
        $payload = [
            'timeZone' => 'America/New_York',
            'acceptLanguage' => 'en',
            'accountID' => $this->account_id,
            'token' => $this->token,
            'appVersion' => '2.8.6',
            'phoneBrand' => 'SM N9005',
            'phoneOS' => 'Android',
            'traceId' => time(),
            'method' => 'devices',
            'pageNo' => '1',
            'pageSize' => '100'
        ];
        
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://smartapi.vesync.com/cloud/v1/deviceManaged/devices',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 8,  // API timeout is 7 seconds
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',  // Note: Changed from GET to POST
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json',
                'Accept-Language: en',
                'accountId: ' . $this->account_id,
                'tk: ' . $this->token,
                'User-Agent: okhttp/3.12.1'  // Important for some endpoints
            ),
        ));

        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        
        if ($httpCode !== 200) {
            $this->log->logErrorMsg("Failed to get devices with HTTP code: $httpCode: " . substr($response, 0, 300), false);
            return false;
        }
        
        $result = json_decode($response, true);
        
        if (!isset($result['result']) || !isset($result['result']['list'])) {
            $this->log->logErrorMsg("Device list response missing expected fields: " . substr($response, 0, 300), false);
            return false;
        }
        
        return $result['result']['list'];
    }

    // Re-read one device now (the Refresh button), using the saved login like the updater. A plug that measures
    // power has it read now too, whenever it was last read; its watts come back as 'power' (null if unknown).
    public function refreshDevice($deviceId) {
        if (!$this->ensureSession()) {
            throw new Exception('Failed to login to VeSync API');
        }
        $devices = $this->getDevices();
        if (!$devices && $this->refreshSession()) {
            $devices = $this->getDevices();
        }
        if (!$devices) {
            throw new Exception('Failed to get devices from VeSync API');
        }
        foreach ($devices as $device) {
            if ($device['cid'] === $deviceId) {
                return $this->updateDeviceInDatabase(getDatabaseConnection($this->config), $device, true);
            }
        }
        throw new Exception('VeSync no longer lists this device');
    }

    // forcePower: read an outlet's power now, even if it was read less than POWER_READ_SECONDS ago
    private function updateDeviceInDatabase($pdo, $device, $forcePower = false) {
        $stmt = $pdo->prepare("SELECT * FROM devices WHERE device = ?");
        $stmt->execute([$device['cid']]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $new_values = [
            'device' => $device['cid'],
            'model' => $device['deviceType'],
            'device_name' => $device['deviceName'],
            'controllable' => 1,
            'retrievable' => 1,
            'brand' => 'vesync',
            'online' => isset($device['connectionStatus']) && $device['connectionStatus'] === 'online' ? 1 : 0, // Fixed: explicit 1/0 values
            'powerState' => isset($device['deviceStatus']) ? $device['deviceStatus'] : 'off',
            // The UI needs a command list to draw controls; every supported VeSync model can at least turn on/off
            'supportCmds' => !empty($current['supportCmds']) ? $current['supportCmds'] : json_encode(['turn'])
        ];
        
        // Add device-specific properties
        if (isset($device['extension'])) {
            if (isset($device['extension']['fanSpeedLevel'])) {
                $new_values['speed'] = $device['extension']['fanSpeedLevel'];
            }
            if (isset($device['extension']['mode'])) {
                $new_values['mode'] = $device['extension']['mode'];
            }
        }
        
        // Make sure all values are properly typed for the database
        foreach ($new_values as $key => $value) {
            if ($value === '' && in_array($key, ['online', 'controllable', 'retrievable'])) {
                $new_values[$key] = 0; // Convert empty strings to 0 for integer columns
            }
        }
        
        if (!$current) {
            $columns = implode(', ', array_keys($new_values));
            $placeholders = implode(', ', array_fill(0, count($new_values), '?'));
            
            $stmt = $pdo->prepare("INSERT INTO devices ($columns) VALUES ($placeholders)");
            $stmt->execute(array_values($new_values));
        } else {
            $updates = [];
            foreach ($new_values as $key => $value) {
                $updates[] = "$key = ?";
            }
            
            $stmt = $pdo->prepare("UPDATE devices SET " . implode(', ', $updates) . " WHERE device = ?");
            $values = array_values($new_values);
            $values[] = $device['cid'];
            $stmt->execute($values);
        }
        
        // Outlets that measure power: record what they're drawing
        if ($new_values['online'] && in_array($device['deviceType'], self::POWER_OUTLETS, true)) {
            try {
                $reading = $this->recordOutletPower($pdo, $device, $new_values['powerState'] === 'on', $forcePower);
                if ($reading !== null) {
                    $new_values['power'] = $reading['power'];
                }
            } catch (Exception $e) {
                $this->log->logErrorMsg("Power reading failed for {$device['deviceName']}: " . $e->getMessage(), false);
            }
        }
        
        return $new_values;
    }

    // Outlet models that report power, voltage and today's energy
    const POWER_OUTLETS = ['wifi-switch-1.3', 'ESW03-USA', 'ESW01-EU', 'ESW15-USA'];
    // Read a switched-on outlet's power at most this often (the updater polls every 30 seconds)
    const POWER_READ_SECONDS = 55;
    const POWER_KEEP_DAYS = 90;

    private function ensurePowerTables($pdo) {
        static $done = false;
        if ($done) return;
        $pdo->exec("ALTER TABLE devices ADD COLUMN IF NOT EXISTS power_updated DATETIME NULL AFTER voltage");
        $pdo->exec("CREATE TABLE IF NOT EXISTS device_power_log (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            device VARCHAR(64) NOT NULL,
            recorded_at DATETIME NOT NULL,
            power FLOAT NOT NULL,
            voltage FLOAT NULL,
            energy_today FLOAT NULL,
            KEY idx_device_time (device, recorded_at)
        )");
        $done = true;
    }

    // Save an outlet's power now (devices.power etc.) and add it to device_power_log. A switched-off outlet
    // draws nothing, so it's logged as 0 W without asking VeSync. Returns the reading, or null when it was
    // read too recently (unless force) or VeSync didn't answer.
    private function recordOutletPower($pdo, $device, $isOn, $force = false) {
        $this->ensurePowerTables($pdo);
        $stmt = $pdo->prepare("SELECT power_updated FROM devices WHERE device = ?");
        $stmt->execute([$device['cid']]);
        $last = $stmt->fetchColumn();
        if (!$force && $last && time() - strtotime($last) < self::POWER_READ_SECONDS) {
            return null;
        }

        if ($isOn) {
            $reading = $this->getOutletPower($device);
            if ($reading === null) return null;
        } else {
            $reading = ['power' => 0.0, 'voltage' => null, 'energy' => null];
        }

        $now = date('Y-m-d H:i:s');
        $pdo->prepare("UPDATE devices SET power = ?, voltage = COALESCE(?, voltage), energy_today = COALESCE(?, energy_today),
                       power_updated = ? WHERE device = ?")
            ->execute([$reading['power'], $reading['voltage'], $reading['energy'], $now, $device['cid']]);
        $pdo->prepare("INSERT INTO device_power_log (device, recorded_at, power, voltage, energy_today) VALUES (?, ?, ?, ?, ?)")
            ->execute([$device['cid'], $now, $reading['power'], $reading['voltage'], $reading['energy']]);

        if (mt_rand(1, 500) === 1) {  // now and then, drop readings older than the keep period
            $pdo->exec("DELETE FROM device_power_log WHERE recorded_at < NOW() - INTERVAL " . self::POWER_KEEP_DAYS . " DAY");
        }
        return $reading;
    }

    // ['power' => W, 'voltage' => V, 'energy' => kWh today] from VeSync, or null if it didn't answer
    private function getOutletPower($device) {
        $headers = [
            'Content-Type: application/json',
            'Accept-Language: en',
            'accountId: ' . $this->account_id,
            'tk: ' . $this->token,
            'tz: America/New_York'
        ];
        if ($device['deviceType'] === 'wifi-switch-1.3') {  // 7A round outlet
            $url = 'https://smartapi.vesync.com/v1/device/' . rawurlencode($device['cid']) . '/detail';
            $method = 'GET';
            $body = null;
        } else {
            $prefix = $device['deviceType'] === 'ESW15-USA' ? '15a' : '10a';
            $url = "https://smartapi.vesync.com/$prefix/v1/device/devicedetail";
            $method = 'POST';
            $body = json_encode([
                'timeZone' => 'America/New_York',
                'acceptLanguage' => 'en',
                'accountID' => $this->account_id,
                'token' => $this->token,
                'appVersion' => '2.8.6',
                'phoneBrand' => 'SM N9005',
                'phoneOS' => 'Android',
                'traceId' => (string)time(),
                'method' => 'devicedetail',
                'mobileId' => '1234567890123456',
                'uuid' => $device['uuid'] ?? $device['cid']
            ]);
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        $result = json_decode((string)$response, true);
        if ($httpCode !== 200 || !is_array($result) || !isset($result['power']) || (isset($result['code']) && $result['code'] !== 0)) {
            $this->log->logErrorMsg("No power reading for {$device['deviceName']} (HTTP $httpCode): " . substr((string)$response, 0, 200), false);
            return null;
        }
        return [
            'power' => $this->parseOutletNumber($result['power']),
            'voltage' => isset($result['voltage']) ? $this->parseOutletNumber($result['voltage']) : null,
            'energy' => isset($result['energy']) ? (float)$result['energy'] : null
        ];
    }

    // Older 7A firmware sends readings as "hhhh:hhhh" hex pairs
    private function parseOutletNumber($value) {
        if (is_string($value) && strpos($value, ':') !== false) {
            [$a, $b] = explode(':', $value, 2);
            return round((hexdec($a) + hexdec($b)) / 8192, 2);
        }
        return round((float)$value, 2);
    }

    private function getNextBatchWithSuperseding($limit = 20) {
        $pdo = getDatabaseConnection($this->config);
        $pdo->beginTransaction();
        try {
            // Add timeout check - reset commands stuck processing for >5 minutes
            $stmt = $pdo->prepare("
                UPDATE command_queue 
                SET status = 'pending',
                    processed_at = NULL
                WHERE status = 'processing' 
                AND processed_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)
                AND brand = 'vesync'
            ");
            $stmt->execute();
    
            // First, get all pending commands for VeSync devices
            $stmt = $pdo->prepare("
                SELECT cq.id, cq.device, cq.model, cq.command, cq.created_at
                FROM command_queue cq
                WHERE cq.status = 'pending'
                AND cq.brand = 'vesync'
                ORDER BY cq.created_at ASC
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
                        strtotime($command['created_at']) > strtotime($latestByType[$cmdType]['created_at'])) {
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
                $stmt = $pdo->prepare("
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
                        $stmt = $pdo->prepare("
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
            
            $pdo->commit();
            return $finalCommands;
            
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private function markCommandComplete($id, $success = true, $errorMessage = null) {
        $pdo = getDatabaseConnection($this->config);
        $stmt = $pdo->prepare("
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

    private function processBatch($maxCommands = 5) {
        try {
            // Only log in when there is work: the processor polls every 100ms, and a login per poll
            // gets the account rate-limited by VeSync
            $pdo = getDatabaseConnection($this->config);
            $pending = $pdo->query("SELECT COUNT(*) FROM command_queue WHERE status = 'pending' AND brand = 'vesync'")->fetchColumn();
            if ($pending == 0) {
                return [
                    'success' => true,
                    'processed' => 0,
                    'results' => []
                ];
            }

            if (!$this->ensureSession()) {
                throw new Exception('Failed to login to VeSync API for command processing');
            }

            // Get next batch of commands with superseding logic
            $commands = $this->getNextBatchWithSuperseding($maxCommands);

            $results = [];
            foreach ($commands as $command) {
                try {
                    $cmd = json_decode($command['command'], true);
                    try {
                        $result = $this->sendCommand($command['device'], $command['model'], $cmd);
                    } catch (Exception $e) {
                        // The saved token may have expired: log in again and retry once
                        if (!$this->refreshSession()) {
                            throw $e;
                        }
                        $result = $this->sendCommand($command['device'], $command['model'], $cmd);
                    }
                    
                    // Mark command as completed
                    $this->markCommandComplete($command['id'], true);
                    
                    $results[] = [
                        'command_id' => $command['id'],
                        'result' => $result,
                        'success' => true
                    ];
                } catch (Exception $e) {
                    // Mark command as failed
                    $this->markCommandComplete($command['id'], false, $e->getMessage());
                    
                    $results[] = [
                        'command_id' => $command['id'],
                        'error' => $e->getMessage(),
                        'success' => false
                    ];
                }
            }
            
            return [
                'success' => true,
                'processed' => count($results),
                'results' => $results
            ];
        } catch (Exception $e) {
            throw new Exception('Failed to process VeSync commands: ' . $e->getMessage());
        }
    }

    public function sendCommand($deviceId, $deviceModel, $command) {
        if (!isset($command['name'])) {
            throw new Exception('Invalid command format');
        }
    
        if (!isset($this->token) || !isset($this->account_id)) {
            throw new Exception('Not logged in to VeSync API');
        }
    
        // Process command based on device type and command
        try {
            $result = false;
            
            // Different device types use different endpoints and payloads
            switch ($deviceModel) {
                case 'wifi-switch-1.3': // 7A outlet
                    $result = $this->send7ACommand($deviceId, $command);
                    break;
                    
                case 'ESW03-USA': // 10A outlet
                case 'ESW01-EU':
                    $result = $this->send10ACommand($deviceId, $command);
                    break;
                    
                case 'ESW15-USA': // 15A outlet
                    $result = $this->send15ACommand($deviceId, $command);
                    break;
                    
                case 'Core200S':
                case 'Core300S':
                case 'Core400S':
                case 'Core600S':
                    $result = $this->sendAirPurifierCommand($deviceId, $command);
                    break;
                
                case 'LUH-A602S-WUS': // Levoit LV600S model humidifier
                case 'LUH-A602S-WUSR':
                case 'LUH-A602S-WEUR':
                case 'LUH-A602S-WEU':
                case 'LUH-A602S-WJP':
                case 'LUH-A602S-WUSC':
                    $result = $this->sendHumidifierCommand($deviceId, $command);
                    break;
                    
                default:
                    throw new Exception('Unsupported device model: ' . $deviceModel);
            }

            if (!$result) {
                throw new Exception('VeSync rejected the command (device may be offline)');
            }
    
            if ($result) {
                // Update device state in database
                $pdo = getDatabaseConnection($this->config);
                switch($command['name']) {
                    case 'turn':
                        $stmt = $pdo->prepare("UPDATE devices SET powerState = ? WHERE device = ?");
                        $stmt->execute([$command['value'], $deviceId]);
                        break;
                        
                    case 'brightness':
                        $stmt = $pdo->prepare("UPDATE devices SET brightness = ?, powerState = 'on' WHERE device = ?");
                        $stmt->execute([(int)$command['value'], $deviceId]);
                        break;
                        
                    case 'speed':
                        $stmt = $pdo->prepare("UPDATE devices SET speed = ? WHERE device = ?");
                        $stmt->execute([(int)$command['value'], $deviceId]);
                        break;
                        
                    case 'mode':
                        $stmt = $pdo->prepare("UPDATE devices SET mode = ? WHERE device = ?");
                        $stmt->execute([$command['value'], $deviceId]);
                        break;
                }
            }
    
            return [
                'success' => $result,
                'message' => $result ? 'Command sent successfully' : 'Command failed'
            ];
    
        } catch (Exception $e) {
            throw new Exception('Failed to send command: ' . $e->getMessage());
        }
    }
    
    private function sendHumidifierCommand($deviceId, $command) {
        $endpoint = '/cloud/v2/deviceManaged/bypassV2';
        
        // Base payload - ensure structure matches Python's Helpers.bypass_body_v2()
        $basePayload = [
            'timeZone' => 'America/New_York',
            'acceptLanguage' => 'en',
            'accountID' => $this->account_id,
            'token' => $this->token,
            'appVersion' => '2.8.6',
            'phoneBrand' => 'SM N9005',
            'phoneOS' => 'Android',
            'traceId' => time(),
            'cid' => $deviceId,
            'configModule' => 'VeSyncHumid200300S',
            'method' => 'bypassV2',
            'debugMode' => false,
            'deviceRegion' => 'US'
        ];
        
        if ($command['name'] === 'turn') {
            $basePayload['payload'] = [
                'data' => [
                    'enabled' => ($command['value'] === 'on'), // Make sure this is a PHP boolean
                    'id' => 0
                ],
                'method' => 'setSwitch',
                'source' => 'APP'
            ];
        }
        
        // For headers, make sure to exactly match Python's Helpers.bypass_header()
        $headers = [
            'Content-Type: application/json; charset=UTF-8',
            'User-Agent: okhttp/3.12.1'
        ];
        
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://smartapi.vesync.com' . $endpoint,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($basePayload),
            CURLOPT_HTTPHEADER => $headers,
        ));
        
        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        
        // Log the response
        //$this->log->logInfoMsg("Humidifier command response: " . $response);
        //$this->log->logInfoMsg("Sent payload: " . json_encode($basePayload));
        
        $result = json_decode($response, true);
        return (isset($result['code']) && $result['code'] === 0);
    }
    
    private function send7ACommand($deviceId, $command) {
        $endpoint = '';
        $method = 'PUT';
        $payload = [];
        
        switch ($command['name']) {
            case 'turn':
                $endpoint = '/v1/wifi-switch-1.3/' . $deviceId . '/status/' . strtolower($command['value']);
                break;
                
            default:
                throw new Exception('Unsupported command for 7A outlet: ' . $command['name']);
        }
        
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://smartapi.vesync.com' . $endpoint,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json',
                'Accept-Language: en',
                'accountId: ' . $this->account_id,
                'tk: ' . $this->token
            ),
        ));
        
        if (!empty($payload)) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload));
        }

        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        return ($httpCode === 200);
    }
    
    private function send10ACommand($deviceId, $command) {
        $endpoint = '/10a/v1/device/devicestatus';
        $payload = [
            'accountID' => $this->account_id,
            'token' => $this->token,
            'uuid' => $deviceId,
            'timeZone' => 'America/New_York'
        ];
        
        switch ($command['name']) {
            case 'turn':
                $payload['status'] = $command['value'];
                break;
                
            default:
                throw new Exception('Unsupported command for 10A outlet: ' . $command['name']);
        }
        
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://smartapi.vesync.com' . $endpoint,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json',
                'Accept-Language: en',
                'accountId: ' . $this->account_id,
                'tk: ' . $this->token
            ),
        ));

        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        $result = json_decode($response, true);
        return (isset($result['code']) && $result['code'] === 0);
    }
    
    private function send15ACommand($deviceId, $command) {
        $endpoint = '/15a/v1/device/devicestatus';
        $payload = [
            'accountID' => $this->account_id,
            'token' => $this->token,
            'uuid' => $deviceId,
            'timeZone' => 'America/New_York'
        ];
        
        switch ($command['name']) {
            case 'turn':
                $payload['status'] = $command['value'];
                break;
                
            default:
                throw new Exception('Unsupported command for 15A outlet: ' . $command['name']);
        }
        
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://smartapi.vesync.com' . $endpoint,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json',
                'Accept-Language: en',
                'accountId: ' . $this->account_id,
                'tk: ' . $this->token
            ),
        ));

        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        $result = json_decode($response, true);
        return (isset($result['code']) && $result['code'] === 0);
    }
    
    private function sendAirPurifierCommand($deviceId, $command) {
        // Air purifiers use the bypass V2 API
        $endpoint = '/cloud/v2/deviceManaged/bypassV2';
        
        $basePayload = [
            'timeZone' => 'America/New_York',
            'acceptLanguage' => 'en',
            'accountID' => $this->account_id,
            'token' => $this->token,
            'appVersion' => '2.8.6',
            'phoneBrand' => 'SM N9005',
            'phoneOS' => 'Android',
            'traceId' => time(),
            'cid' => $deviceId,
            'configModule' => 'WiFiMeshAirPurifier', // This may need to be adjusted based on device
            'deviceRegion' => 'US'
        ];
        
        switch ($command['name']) {
            case 'turn':
                $basePayload['payload'] = [
                    'data' => [
                        'enabled' => ($command['value'] === 'on'),
                        'id' => 0
                    ],
                    'method' => 'setSwitch',
                    'source' => 'APP'
                ];
                break;
                
            case 'mode':
                $basePayload['payload'] = [
                    'data' => [
                        'mode' => $command['value']
                    ],
                    'method' => 'setPurifierMode',
                    'source' => 'APP'
                ];
                break;
                
            case 'speed':
                $basePayload['payload'] = [
                    'data' => [
                        'id' => 0,
                        'level' => (int)$command['value'],
                        'type' => 'wind',
                        'mode' => 'manual'
                    ],
                    'method' => 'setLevel',
                    'source' => 'APP'
                ];
                break;
                
            default:
                throw new Exception('Unsupported command for Air Purifier: ' . $command['name']);
        }
        
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://smartapi.vesync.com' . $endpoint,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($basePayload),
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json',
                'User-Agent: okhttp/3.12.1'
            ),
        ));

        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        $result = json_decode($response, true);
        return (isset($result['code']) && $result['code'] === 0);
    }
}