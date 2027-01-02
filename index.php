<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/shared/api_sign.php';
require_once __DIR__ . '/shared/app_build.php';
$homeioUser = authRequirePage();

// If we got here, the user is logged in
header("Strict-Transport-Security: max-age=31536000; includeSubDomains; preload");
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: SAMEORIGIN");

// Everything the first view needs (the page-start API: rooms, room readings, devices, groups, cards), put in the page
// so it draws without waiting on any requests (before: three, one after another). js/api-secure.js fetchRooms,
// js/ui.js createTabs and js/main.js loadInitialData use it once; if it couldn't be had they ask as before.
$pageStart = null;
$curl = curl_init($config['internal_api_url'] . 'page-start');
curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 5,
                          // Signed (shared/api_sign.php), scopes included: the API trusts these headers only with the signature
                          CURLOPT_HTTPHEADER => apiSignedHeaders('GET', $config['internal_api_url'] . 'page-start', '',
                              array_merge(authRoomsHeader($homeioUser),
                              ($hiddenPages = authUserHiddenPages($homeioUser)) ? ['X-HomeIO-Hidden-Pages: ' . json_encode($hiddenPages)] : []))]);
$body = curl_exec($curl);
if ($body !== false && curl_getinfo($curl, CURLINFO_HTTP_CODE) === 200) {
    $decoded = json_decode($body, true);
    if (!empty($decoded['success'])) $pageStart = $decoded;
}
curl_close($curl);
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
        <meta name="theme-color" content="#181818">
        <meta name="homeio-build" content="<?php echo htmlspecialchars(homeioBuild()); ?>">
        <title>HomeIO</title>
        <link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g">
        <link rel="apple-touch-icon" sizes="180x180" href="assets/images/apple-touch-icon.png">
        <link rel="icon" type="image/png" sizes="32x32" href="assets/images/favicon-32x32.png">
        <link rel="icon" type="image/png" sizes="16x16" href="assets/images/favicon-16x16.png">
        <link rel="manifest" href="assets/images/site.webmanifest?v=20261027b">
        <link rel="stylesheet" href="assets/css/styles.css?v=202701012110">
        <link rel="stylesheet" href="assets/css/dark.css?v=202701012200">
        <link rel="stylesheet" href="assets/css/desktop.css?v=202701012250" media="(min-width: 1024px)">
        <!-- First: binds data-on* handlers (no inline JavaScript is allowed: Content-Security-Policy) -->
        <script src="js/actions.js?v=202612202330"></script>
        <script src="js/date-range.js?v=202612301530"></script>
        <script src="js/year-history.js?v=202612301530"></script>
        <script src="assets/vendor/chartjs/chart.min.js" integrity="sha384-7NrRHqlWUj2hJl3a/dZj/a1GxuQc56mJ3aYsEnydBYrY1jR+RSt6SBvK3sHfj+mJ"></script>
        <script src="assets/vendor/chartjs/chartjs-adapter-date-fns.bundle.min.js" integrity="sha384-cVMg8E3QFwTvGCDuK+ET4PD341jF3W8nO1auiXfuZNQkzbUUiBGLsIQUE+b1mxws"></script>
        <script src="js/theme.js?v=20261027d"></script>
        <!-- Data for js/boot.js (JSON, not script: the Content-Security-Policy allows no inline JavaScript) -->
        <script type="application/json" id="homeio-user">
            <?php // The logged-in user, so the menu can leave out admin-only screens (the server enforces it too).
                  // A view-only admin (the screenshot login) sees the admin menus too; the server still refuses its admin actions ?>
            <?= json_encode(['username' => $homeioUser['username'],
                'is_admin' => (bool)$homeioUser['is_admin'] || authViewOnlyAdmin($homeioUser),
                'view_only' => authViewOnlyAdmin($homeioUser),
                'demo' => !empty($config['demo']),  // the public demo (shared/demo.php)
                // An administrator with no second factor is asked to set one up (js/reauth.js; auth.php step-up MFA)
                'mfa_setup' => $homeioUser['is_admin'] && !isset($homeioUser['real_user']) && !authHasMfa((int)$homeioUser['id']),
                'rooms' => authUserRooms($homeioUser),  // null = every room; else only these (shared/room_access.php)
                'viewing_as_by' => $homeioUser['real_user']['username'] ?? null,  // an admin's View as (auth.php)
                'hidden_pages' => authUserHiddenPages($homeioUser),  // Users > Pages: 'cameras', 'map', 'map-<view>'
                'hidden_rooms' => authUserMyHiddenRooms($homeioUser),  // Rooms > Show in my tabs (my-rooms.php)
                'temp_unit' => ($homeioUser['temp_unit'] ?? null) === 'C' ? 'C' : 'F',
                'page_time' => microtime(true)], JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?>
        </script>
    </head>
    <body>
        <?php require_once __DIR__ . '/config/config.php'; ?>
        <?php if (isset($homeioUser['real_user'])): ?>
        <!-- An admin's View as (Users > a user > View as): shows whose eyes this is, and the way back -->
        <div class="view-as-bar" role="status">
            <i class="fas fa-user-secret"></i>
            <span>Viewing as <strong><?= htmlspecialchars($homeioUser['username']) ?></strong></span>
            <button type="button" data-onclick="stopViewAs()"><i class="fas fa-arrow-rotate-left"></i> Back to <?= htmlspecialchars($homeioUser['real_user']['username']) ?></button>
        </div>
        <?php endif; ?>
        <?php if (!empty($config['demo'])): ?>
        <!-- The public demo (shared/demo.php): made-up home, separate from any real one -->
        <div class="view-as-bar demo-bar" role="status" title="A made-up home; it resets every 30 minutes">
            <i class="fas fa-flask"></i>
            <span><strong>Demo</strong> · resets every 30 min</span>
            <a href="https://github.com/RotorCoder/HomeIO" style="color: inherit" aria-label="HomeIO on GitHub"><i class="fab fa-github"></i></a>
        </div>
        <?php endif; ?>
        <div class="container">
            <div class="error-message" id="error-message"></div>
            <div id="tabs" class="tabs"></div>
            <div id="tab-contents"></div>
        </div>
        
        <?php require __DIR__ . '/templates/config-popup.php'; ?>
        <?php require __DIR__ . '/templates/history-popup.php'; ?>
        <?php require __DIR__ . '/templates/all-temps-popup.php'; ?>
        <?php require __DIR__ . '/templates/house-map-popup.php'; ?>
        <?php require __DIR__ . '/templates/cameras-popup.php'; ?>
        <?php require __DIR__ . '/templates/room-popup.php'; ?>
        <?php require __DIR__ . '/templates/group-popup.php'; ?>
        <?php require __DIR__ . '/templates/remote-popup.php'; ?>
        <?php require __DIR__ . '/templates/user-popup.php'; ?>
        <?php require __DIR__ . '/templates/icon-picker-popup.php'; ?>
        <?php require __DIR__ . '/templates/window-popup.php'; ?>
        <?php require __DIR__ . '/templates/weather-popup.php'; ?>
        
        <script type="application/json" id="homeio-start"><?= json_encode($pageStart, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
        <script src="js/boot.js?v=202612202100"></script>
        <?php if (!empty($config['demo'])): ?><script src="js/demo-visit.js?v=202612221000"></script><?php endif; ?>
        <script src="js/units.js?v=20261217a"></script>
        <script src="js/chart-phone.js?v=202612290800"></script>
        <script src="js/api-secure.js?v=202701010200"></script>
        <script src="js/ui.js?v=202701012100"></script>
        <script src="js/custom-icons.js?v=202612312330"></script>
        <script src="js/devices.js?v=202701011830"></script>
        <script src="js/groups.js?v=202701012100"></script>
        <script src="js/config.js?v=202701011430"></script>
        <script src="js/timer-popup.js?v=202612240140"></script>
        <script src="js/comfort-zones.js?v=202701011730"></script>
        <script src="js/data-table.js?v=202612281945"></script>
        <script src="js/choice-popup.js?v=202612301730"></script>
        <script src="js/temperature.js?v=202701011800"></script>
        <script src="js/sensor-alerts.js?v=202612312359"></script>
        <script src="js/signal-history.js?v=202701011900"></script>
        <script src="js/all-temps.js?v=202612301530"></script>
        <script src="js/zone-settings.js?v=202612250000"></script>
        <script src="js/house-map.js?v=202701010040"></script>
        <script src="js/live-video.js?v=20261216a"></script>
        <script src="js/cameras.js?v=202701011400"></script>
        <script src="js/frigate.js?v=202612202100"></script>
        <script src="js/weather.js?v=20261217u"></script>
        <script src="js/windows.js?v=202612202100"></script>
        <script src="js/thermostat.js?v=202701011900"></script>
        <script src="js/efficiency.js?v=202701011900"></script>
        <script src="js/plug-thermostat.js?v=202612260045"></script>
        <script src="js/main.js?v=202701010200"></script>
        <script src="js/rooms.js?v=202701011900"></script>
        <script src="js/icon-picker.js?v=20261215a"></script>
        <script src="js/remote.js?v=202701011430"></script>
        <script src="js/users.js?v=202612301530"></script>
        <script src="js/webauthn.js?v=202612191306"></script>
        <script src="js/account.js?v=202612210200"></script>
        <script src="js/sessions.js?v=202612210200"></script>
        <script src="js/demo-visitors.js?v=202612221110"></script>
        <script src="js/reauth.js?v=202612212100"></script>
        <script src="js/fuel.js?v=202701011430"></script>
        <script src="js/activity.js?v=202701011900"></script>
        <script src="js/power.js?v=202701011900"></script>
        <script src="js/electricity.js?v=202701011900"></script>
        <script src="js/network.js?v=202701011900"></script>
        <script src="js/threats.js?v=202701011900"></script>
        <script src="js/zigbee-map.js?v=202612240800"></script>
        <script src="js/laundry.js?v=202701011830"></script>
        <script src="js/fridge.js?v=202701011830"></script>
        <script src="js/scenes.js?v=202701011430"></script>
        <script src="js/notifications.js?v=202701011900"></script>
        <script src="js/server.js?v=202701011500"></script>
        <script src="js/popups.js?v=202701011900"></script>
        <script src="js/desktop.js?v=202701012255"></script>
        <script src="js/app-build.js?v=202612222140"></script>
    </body>
</html>
