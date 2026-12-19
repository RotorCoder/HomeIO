<?php
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/api_sign.php';  // signed API requests
$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

try {
    $log->logInfoMsg("Starting VeSync device updater");
    
    // Main processing loop
    while (true) {
        try {
            // Call the API endpoint to update VeSync devices
            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_URL => $config['internal_api_url'] . "update-vesync-devices",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_HTTPHEADER => apiSignedHeaders('GET', $config['internal_api_url'] . "update-vesync-devices", '',
                    ['Content-Type: application/json'])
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
                    $log->logInfoMsg("Updated $deviceCount VeSync devices. API timing: {$result['timing']['devices']['duration']}ms, DB timing: {$result['timing']['states']['duration']}ms");
                }
            } else {
                $log->logErrorMsg("API request failed with code $httpCode: $response");
            }
            
            // Sleep for 300 seconds (5 minutes) before next update
            sleep(30); // picks up changes made in the VeSync app within 30 seconds; the API reuses its login token
            
        } catch (Exception $e) {
            $log->logErrorMsg("Error updating VeSync devices: " . $e->getMessage());
            sleep(30); // Sleep longer on error to prevent rapid error loops
        }
    }
    
} catch (Exception $e) {
    $log->logErrorMsg("Fatal error: " . $e->getMessage());
    exit(5);
}