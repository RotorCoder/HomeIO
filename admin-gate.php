<?php
// admin-gate.php - The way in to the admin tools that aren't HomeIO pages (auth.php admin gate): Zigbee2MQTT,
// phpMyAdmin and Keycloak's admin console (Frigate goes through frigate-sso.php, which also signs in to Frigate). Apache sends anyone without a
// valid gate cookie here. An administrator with a second factor proven in the last few minutes gets the cookie and is
// sent on; one who hasn't is asked "Confirm it's you" first. Everyone else is refused.
//   GET ?to=zigbee | phpmyadmin | frigate
require_once __DIR__ . '/auth.php';

$user = authRequirePage();
$to = (string)($_GET['to'] ?? '');
$targets = [
    'zigbee'     => $config['zigbee2mqtt_url'] ?? null,
    'phpmyadmin' => '/phpMyAdmin/',
    'keycloak'   => '/auth/admin/homeio/console/',
    'frigate'    => 'frigate-sso.php',
];
if (empty($targets[$to])) authMessagePage(404, 'Not found', 'There\'s no such admin tool.');
if ($to === 'frigate') {
    header('Location: frigate-sso.php', true, 302);
    exit;
}
if (!authGateAdmin($user)) authMessagePage(403, 'Administrators only', 'Only HomeIO administrators can open this.');
if (!authHasMfa((int)$user['id'])) {
    authMessagePage(403, 'Set up a second factor', 'Administrators need two-factor sign-in or a passkey to open admin tools. Set one up under Account.');
}
if (!authMfaFresh()) authStepUpPage('index.php');
session_write_close();
if (!authIssueGateCookie($user)) authMessagePage(500, 'Not available', 'The admin gate isn\'t set up on the server.');
header('Cache-Control: no-store');
header('Location: ' . $targets[$to], true, 302);
