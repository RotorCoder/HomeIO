<?php
// Switches Kasa plugs from the command queue (api/kasa.php). Runs as kasa-processor.service.
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require __DIR__ . '/command_processor.php';

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

runCommandProcessor($config, $log, 'kasa', 'Kasa');
