<?php
// scripts/security_update_alert.php - After security updates install by themselves (homeio-apt-upgrade auto, every 5 minutes;
// deploy/server-security), a Security alert says what went in and what's left: services that couldn't be restarted, or
// a server restart to finish (a new kernel). Run as root by homeio-apt-upgrade:
//   php security_update_alert.php <apt exit code> <package> [<package>...]
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../shared/notify.php';

$rc = (int)($argv[1] ?? 0);
$packages = array_values(array_unique(array_map(fn($p) => preg_replace('/:[a-z0-9]+$/', '', $p), array_slice($argv, 2))));
$report = json_decode((string)@file_get_contents('/var/lib/homeio-security/report.json'), true) ?: [];
$os = $report['os'] ?? [];
$reboot = !empty($os['reboot_needed']);
$services = array_map(fn($s) => is_array($s) ? ($s['name'] ?? $s['service'] ?? $s['unit'] ?? '?') : (string)$s, (array)($os['services_to_restart'] ?? []));

if ($rc !== 0) {
    sendNotification('Security updates failed to install',
        'The automatic security update didn\'t finish cleanly' . ($packages ? ' (' . implode(', ', array_slice($packages, 0, 8)) . ')' : '')
        . '. Configuration › Server shows its output.', 4, ['warning', 'shield'], 'security');
    exit;
}
if (!$packages) exit;  // nothing actually went in

$list = implode(', ', array_slice($packages, 0, 8)) . (count($packages) > 8 ? ' and ' . (count($packages) - 8) . ' more' : '');
$message = count($packages) . ' package' . (count($packages) === 1 ? '' : 's') . " updated: $list.";
if ($reboot) {
    $message .= ' A server restart is needed to finish (a new kernel): Configuration › Server › Restart Server, when it suits.';
} elseif ($services) {
    $message .= ' Still running old code (restart them from Configuration › Server): ' . implode(', ', array_slice($services, 0, 6)) . '.';
} else {
    $message .= ' Nothing else to do (anything using them was restarted).';
}
sendNotification($reboot ? 'Security updates installed: restart needed' : 'Security updates installed', $message,
    $reboot ? 4 : 3, ['shield', 'white_check_mark'], 'security');
echo "Alert sent: $message\n";
