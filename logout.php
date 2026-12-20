<?php
// logout.php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/shared/oidc.php';

// Signed in with Keycloak: end the Keycloak session too (it comes back to login.php)
authStartSession();
$keycloakLogout = oidcLogoutUrl($_SESSION['oidc_id_token'] ?? null);
authLogout();
if ($keycloakLogout) {
    header('Location: ' . $keycloakLogout);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#0f172a">
    <title>Logged Out - HomeIO</title>
    <link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g">
    <link rel="apple-touch-icon" sizes="180x180" href="assets/images/apple-touch-icon.png">
    <link rel="icon" type="image/png" sizes="32x32" href="assets/images/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="assets/images/favicon-16x16.png">
    <link rel="manifest" href="assets/images/site.webmanifest?v=20261027b">
    <style>
        :root {
            color-scheme: dark;
        }
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background-color: #0f172a;
            color: #e2e8f0;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            padding: 1rem;
        }
        .logout-container {
            background-color: #1e293b;
            border: 1px solid #334155;
            border-radius: 8px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.4);
            padding: 2rem;
            width: 100%;
            max-width: 400px;
            text-align: center;
        }
        .logo {
            margin-bottom: 1.5rem;
        }
        .logo h1 {
            font-size: 2rem;
            color: #60a5fa;
        }
        .message {
            margin-bottom: 1.5rem;
            color: #cbd5e1;
        }
        .login-link {
            display: inline-block;
            background-color: #2563eb;
            color: white;
            padding: 0.75rem 1.5rem;
            border-radius: 0.375rem;
            text-decoration: none;
            font-weight: 500;
            transition: background-color 0.2s;
        }
        .login-link:hover {
            background-color: #1d4ed8;
        }
    </style>
</head>
<body>
    <div class="logout-container">
        <div class="logo">
            <h1><i class="fas fa-home"></i> HomeIO</h1>
        </div>
        <div class="message">
            <p>You have been successfully logged out.</p>
        </div>
        <a href="login.php" class="login-link">Log In Again</a>
    </div>
    
    <script>
        // Remove tokens the old login system kept in browser storage
        ['homeio_username', 'homeio_token', 'homeio_login_time'].forEach(key => {
            localStorage.removeItem(key);
            sessionStorage.removeItem(key);
        });
        
        // Redirect to login page after 3 seconds
        setTimeout(function() {
            window.location.href = 'login.php';
        }, 3000);
    </script>
</body>
</html>