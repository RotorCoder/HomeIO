<?php
// oidc-login.php - "Sign in with Keycloak" (shared/oidc.php): off to Keycloak's sign-in page, with PKCE, state and nonce.
//   ?stepup=1&return=<page>   a fresh sign-in at Keycloak (password and second factor) to confirm it's you (js/reauth.js)
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/shared/oidc.php';

$c = oidcConfig();
if (!$c) authMessagePage(404, 'Not available', 'Signing in with Keycloak isn\'t turned on.');
if (!authFromAllowedCountry()) authMessagePage(403, 'Not available', 'Signing in isn\'t available from your location.');

$stepUp = !empty($_GET['stepup']);
if ($stepUp && !authCurrentUser()) $stepUp = false;  // nobody to confirm: an ordinary sign-in
try {
    $url = oidcAuthorizeUrl($c, $stepUp, oidcSafeReturn($_GET['return'] ?? ''));
} catch (Throwable $e) {
    error_log('HomeIO OIDC: ' . $e->getMessage());
    authMessagePage(503, 'Keycloak isn\'t answering', 'Signing in with Keycloak isn\'t working right now. Sign in with your HomeIO password instead.');
}
header('Cache-Control: no-store');
header('Location: ' . $url, true, 302);
