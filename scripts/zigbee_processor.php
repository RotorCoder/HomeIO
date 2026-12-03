<?php
// Switches Zigbee2MQTT devices from the command queue (api/zigbee.php). Runs as zigbee-processor.service.
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require __DIR__ . '/command_processor.php';

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

runCommandProcessor($config, $log, 'zigbee', 'Zigbee');
