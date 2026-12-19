<?php
// Saves Kasa plugs' state and power every 2 seconds (api/kasa.php), from the homeio-kasa service, which reads
// the plugs on the local network itself. Runs as kasa-updater.service.
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/api_sign.php';  // signed API requests
$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

const KASA_UPDATE_SECONDS = 1;  // the service reads the plugs every second too

$log->logInfoMsg("Starting Kasa device updater");
$curl = curl_init();
$lastError = null;
while (true) {
    curl_setopt_array($curl, [
        CURLOPT_URL => $config['internal_api_url'] . "update-kasa-devices",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => apiSignedHeaders('GET', $config['internal_api_url'] . "update-kasa-devices")
    ]);
    $response = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = $code === 200 ? null : "HTTP $code: " . substr((string)$response, 0, 300);
    if ($error !== $lastError) {  // log a problem once, and when it clears, rather than every few seconds
        $error ? $log->logErrorMsg("Kasa update failed: $error") : $log->logInfoMsg("Kasa updates working");
        $lastError = $error;
    }
    sleep($error ? 30 : KASA_UPDATE_SECONDS);
}
