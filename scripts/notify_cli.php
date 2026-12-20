<?php
// scripts/notify_cli.php - Send one HomeIO alert from a script that isn't PHP (the updaters in deploy/; shared/notify.php):
//   php notify_cli.php <category> <priority 1-5> <title> <message> [tag,tag]
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../shared/notify.php';
[, $category, $priority, $title, $message] = array_pad($argv, 5, '');
if ($title === '' || $message === '') exit("usage: notify_cli.php <category> <priority> <title> <message> [tags]\n");
sendNotification($title, $message, max(1, min(5, (int)$priority)), array_filter(explode(',', $argv[5] ?? '')), $category ?: null);
echo "Alert sent: $title\n";
