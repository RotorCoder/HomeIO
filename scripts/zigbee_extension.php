<?php
// scripts/zigbee_extension.php - Installs (or updates) HomeIO's Zigbee2MQTT extension, scripts/zigbee_sensor_signal.js,
// over MQTT, without a restart:
//   sudo php scripts/zigbee_extension.php
//   sudo php scripts/zigbee_extension.php remove
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../shared/mqtt.php';
$op = ($argv[1] ?? '') === 'remove' ? 'remove' : 'save';
$request = ['name' => 'homeio-sensor-signal.js'];
if ($op === 'save') {
    $request['code'] = @file_get_contents(__DIR__ . '/zigbee_sensor_signal.js') ?: exit("Can't read scripts/zigbee_sensor_signal.js\n");
}
$mqtt = new MqttClient('homeio-zigbee-extension-' . getmypid());
$mqtt->connect();
$mqtt->subscribe(["zigbee2mqtt/bridge/response/extension/$op"]);
$mqtt->publish("zigbee2mqtt/bridge/request/extension/$op", json_encode($request));
$deadline = microtime(true) + 20;
while (($left = $deadline - microtime(true)) > 0) {
    foreach ($mqtt->wait($left) as [$topic, $payload]) {
        $reply = json_decode($payload, true);
        $ok = ($reply['status'] ?? '') === 'ok';
        echo $request['name'], ': ', $ok ? "$op done" : ($reply['error'] ?? $payload), "\n";
        exit($ok ? 0 : 1);
    }
}
echo "Zigbee2MQTT didn't answer\n";
exit(1);
