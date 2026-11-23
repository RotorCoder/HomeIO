<?php
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

try {
    $log->logInfoMsg("Starting Govee device updater");
    
    // Every minute, a full update with each device's state (1 Govee call + one per device), so changes made
    // in the Govee app show up within a minute. With 4 devices that is about 7,200 of the 10,000 daily calls;
    // each added device costs another 1,440 a day.
    while (true) {
        try {
            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_URL => $config['internal_api_url'] . "update-govee-devices",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_HTTPHEADER => [
                    'X-API-Key: ' . $config['homeio_api_key'],
                    'Content-Type: application/json'
                ]
            ]);
            
            $response = curl_exec($curl);
            if ($response === false) {
                $error = curl_error($curl);
                $log->logErrorMsg("Curl error: " . $error);
            }
            
            $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            
            if ($httpCode === 200) {
                $result = json_decode($response, true);
                if ($result['success']) {
                    $devices = $result['devices'] ?? [];
                    $deviceCount = count($devices);
                    $log->logInfoMsg("Updated $deviceCount Govee devices. API timing: {$result['timing']['devices']['duration']}ms, DB timing: {$result['timing']['states']['duration']}ms");
                }
            } else {
                $log->logErrorMsg("API request failed with code $httpCode: $response");
            }
            
            sleep(60);
            
        } catch (Exception $e) {
            $log->logErrorMsg("Error updating devices: " . $e->getMessage());
            sleep(5); // Sleep longer on error to prevent rapid error loops
        }
    }
    
} catch (Exception $e) {
    $log->logErrorMsg("Fatal error: " . $e->getMessage());
    exit(5);
}