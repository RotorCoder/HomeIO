<?php
// Keeps Hue device states in the database current. Listens to the bridge's event stream and runs the
// update-hue-devices sync as soon as a light changes (from HomeIO, the Hue app or a wall switch), plus a
// full sync every minute in case an event is missed or the stream drops.
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require_once __DIR__ . '/../shared/api_sign.php';  // signed API requests
$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

const HUE_SYNC_SECONDS = 60;      // full sync even when no events arrive
const HUE_EVENT_DEBOUNCE = 0.2;   // let a burst of events (group or scene change) settle into one sync
const HUE_RECONNECT_SECONDS = 5;

function syncHueDevices($config, $log) {
    static $curl = null;
    $curl = $curl ?: curl_init();  // kept open so syncs reuse the connection
    curl_setopt_array($curl, [
        CURLOPT_URL => $config['internal_api_url'] . "update-hue-devices",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => apiSignedHeaders('GET', $config['internal_api_url'] . "update-hue-devices", '',
            ['Content-Type: application/json'])
    ]);
    $response = curl_exec($curl);
    $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if ($response === false || $httpCode !== 200) {
        $log->logErrorMsg("Hue sync failed" . ($response === false ? ": " . curl_error($curl) : " with code $httpCode: $response"));
        curl_close($curl);
        $curl = null;
        return;
    }
    $result = json_decode($response, true);
    if (empty($result['success'])) {
        $log->logErrorMsg("Hue sync failed: " . ($result['error'] ?? $response));
    }
}

// True when a server-sent event batch from the bridge includes a light, room/zone or reachability change
function hasLightChange($json) {
    foreach (json_decode($json, true) ?: [] as $event) {
        foreach ($event['data'] ?? [] as $item) {
            if (in_array($item['type'] ?? '', ['light', 'grouped_light', 'zigbee_connectivity'], true)) return true;
        }
    }
    return false;
}

$log->logInfoMsg("Starting Hue device updater");

while (true) {
    try {
        $buffer = '';
        $changedAt = null;
        $stream = curl_init("https://{$config['hue_bridge_ip']}/eventstream/clip/v2");
        curl_setopt_array($stream, [
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 0,
            // The bridge sends keep-alives; treat 5 quiet minutes as a dead connection
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 300,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_SSL_VERIFYPEER => 0,
            CURLOPT_HTTPHEADER => [
                'hue-application-key: ' . $config['hue_api_key'],
                'Accept: text/event-stream'
            ],
            CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use (&$buffer, &$changedAt) {
                $buffer .= str_replace("\r\n", "\n", $chunk);
                // Server-sent events are separated by a blank line
                while (($end = strpos($buffer, "\n\n")) !== false) {
                    $message = substr($buffer, 0, $end);
                    $buffer = substr($buffer, $end + 2);
                    $data = '';
                    foreach (explode("\n", $message) as $line) {
                        if (strncmp($line, 'data:', 5) === 0) {
                            $data .= ltrim(substr($line, 5));
                        }
                    }
                    if ($data !== '' && $changedAt === null && hasLightChange($data)) {
                        $changedAt = microtime(true);
                    }
                }
                return strlen($chunk);
            }
        ]);

        // Run the stream through curl_multi so syncs can happen between reads
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $stream);
        syncHueDevices($config, $log);
        $lastSync = microtime(true);

        do {
            $status = curl_multi_exec($multi, $running);
            if ($running && curl_multi_select($multi, 0.1) === -1) {
                usleep(100000);
            }
            $now = microtime(true);
            if (($changedAt !== null && $now - $changedAt >= HUE_EVENT_DEBOUNCE) || $now - $lastSync >= HUE_SYNC_SECONDS) {
                $changedAt = null;
                syncHueDevices($config, $log);
                $lastSync = microtime(true);
            }
        } while ($running && $status === CURLM_OK);

        $error = curl_error($stream);
        curl_multi_remove_handle($multi, $stream);
        curl_multi_close($multi);
        curl_close($stream);
        $log->logInfoMsg("Event stream ended" . ($error ? ": $error" : '') . "; reconnecting");
    } catch (Throwable $e) {
        $log->logErrorMsg("Hue updater error: " . $e->getMessage());
    }
    sleep(HUE_RECONNECT_SECONDS);
}
