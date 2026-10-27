<?php
require_once __DIR__ . '/../config/config.php';
require $config['sharedpath'].'/logger.php';
require __DIR__ . '/command_processor.php';

$log = new logger(basename(__FILE__, '.php')."_", __DIR__);

runCommandProcessor($config, $log, 'vesync', 'VeSync');
