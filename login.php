<?php
// login.php
require_once __DIR__ . '/auth.php';

// Already logged in (or restored from a remember-me cookie)
if (authCurrentUser()) {
    header('Location: index.php');
    exit;
}

$error = '';
require_once __DIR__ . '/shared/totp.php';
require_once __DIR__ . '/shared/demo.php';
require_once __DIR__ . '/shared/oidc.php';
$oidcOn = (bool)oidcConfig();
// Keycloak only (auth.php): the password form exists just for HomeIO's screenshot tool, on this server itself
$localForm = !authKeycloakOnly() || authFromThisServer();

// The public demo (shared/demo.php): one tap signs in as its view-only demo account. No password is checked and
// nothing here exists outside the demo's own database and config.
if (demoMode()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $stmt = authDb()->prepare("SELECT id, username, is_admin FROM users WHERE username = ?");
        $stmt->execute([$config['demo_user'] ?? 'demo']);
        $demoUser = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($demoUser) {
            authLoginSucceeded($demoUser);
            authLoginUser($demoUser, 'demo');
            header('Location: index.php');
            exit;
        }
        $error = 'The demo isn\'t set up right now. Try again in a minute.';
    }
}
const TWO_FACTOR_SECONDS = 300;  // the code step is open this long after the password
const TWO_FACTOR_TRIES = 5;      // wrong codes allowed before starting over

// Two-factor (shared/totp.php): after the right password, a user with it on is asked for a code before they're in.
// The half-done sign-in waits in the session (pending_2fa) for TWO_FACTOR_SECONDS.
authStartSession();
$pending = $_SESSION['pending_2fa'] ?? null;
if ($pending && time() - $pending['at'] > TWO_FACTOR_SECONDS) {
    unset($_SESSION['pending_2fa']);
    $pending = null;
    $error = 'That took too long. Sign in again.';
}
if (isset($_GET['restart'])) {
    unset($_SESSION['pending_2fa']);
    header('Location: login.php');
    exit;
}

if (!demoMode() && $_SERVER['REQUEST_METHOD'] === 'POST' && $pending && isset($_POST['code'])) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    try {
        $used = authTooManyFailedLogins($pending['username'], $ip) ? null
              : totpVerifyLogin(authDb(), (int)$pending['id'], (string)$_POST['code']);
        if ($used) {
            $user = ['id' => $pending['id'], 'username' => $pending['username'], 'is_admin' => $pending['is_admin']];
            unset($_SESSION['pending_2fa']);
            authLoginSucceeded($user);
            authLoginUser($user, 'password+code');
            authMarkMfa();  // a second factor just proven: admin actions need no new check for a while (auth.php)
            if ($pending['remember']) authIssueRememberToken($user['id']);
            if ($used === 'backup') $_SESSION['backup_code_used'] = true;  // index.php could remind them; codes left in Account
            header('Location: index.php');
            exit;
        }
        authRecordFailedLogin($pending['username'], $ip);
        authLogHistory($pending['username'], $ip, '2fa_failed');
        $_SESSION['pending_2fa']['tries'] = ($pending['tries'] ?? 0) + 1;
        if ($_SESSION['pending_2fa']['tries'] >= TWO_FACTOR_TRIES) {
            unset($_SESSION['pending_2fa']);
            $pending = null;
            $error = 'Too many wrong codes. Sign in again.';
        } else {
            $pending = $_SESSION['pending_2fa'];
            $error = 'That code didn\'t work. Try the newest one from your app, or a backup code.';
        }
    } catch (PDOException $e) {
        error_log('HomeIO two-factor error: ' . $e->getMessage());
        $error = 'Login is temporarily unavailable';
    }
} elseif (!demoMode() && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $rememberMe = isset($_POST['remember_me']);

    if ($username === '' || $password === '') {
        $error = 'Username and password are required';
    } else {
        try {
            $user = authAttemptLogin($username, $password, $error);
            if ($user && !empty($user['needs_2fa'])) {
                $_SESSION['pending_2fa'] = ['id' => (int)$user['id'], 'username' => $user['username'],
                    'is_admin' => (int)$user['is_admin'], 'remember' => $rememberMe, 'at' => time(), 'tries' => 0];
                header('Location: login.php');  // the code step
                exit;
            }
            if ($user) {
                authLoginUser($user, 'password');
                if ($rememberMe) {
                    authIssueRememberToken($user['id']);
                }
                header('Location: index.php');
                exit;
            }
        } catch (PDOException $e) {
            error_log('HomeIO login error: ' . $e->getMessage());
            $error = 'Login is temporarily unavailable';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#181818">
    <title>Login - HomeIO</title>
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
            background-color: #181818;
            color: #e6e6e6;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            padding: 1rem;
        }
        .login-container {
            background-color: #242424;
            border: 1px solid #3a3a3a;
            border-radius: 8px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.4);
            padding: 2rem;
            width: 100%;
            max-width: 400px;
        }
        .logo {
            text-align: center;
            margin-bottom: 1.5rem;
        }
        .logo h1 {
            font-size: 2rem;
            color: #e6e6e6;
        }
        .error-message {
            background-color: rgba(220, 38, 38, .15);
            border: 1px solid #dc2626;
            color: #fca5a5;
            padding: 0.75rem;
            border-radius: 0.375rem;
            margin-bottom: 1rem;
            display: <?php echo $error ? 'block' : 'none'; ?>;
        }
        form {
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }
        .input-group {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
        }
        label {
            font-weight: 500;
            color: #c8c8c8;
        }
        input[type="text"],
        input[type="password"] {
            padding: 0.75rem;
            border: 1px solid #3a3a3a;
            border-radius: 0.375rem;
            font-size: 1rem;
            background-color: #181818;
            color: #e6e6e6;
        }
        input[type="text"]:focus,
        input[type="password"]:focus {
            outline: none;
            border-color: #9e9e9e;
        }
        /* Keep browser autofill from turning the fields white */
        input:-webkit-autofill {
            -webkit-box-shadow: 0 0 0 1000px #181818 inset;
            -webkit-text-fill-color: #e6e6e6;
            caret-color: #e6e6e6;
        }
        input[type="checkbox"] {
            accent-color: #d4d4d4;
        }
        .passkey-or {
            display: flex;
            align-items: center;
            gap: .75rem;
            margin: 1.25rem 0 1rem;
            color: #777;
            font-size: .85rem;
        }
        .passkey-or::before, .passkey-or::after {
            content: '';
            flex: 1;
            border-top: 1px solid #333;
        }
        .passkey-btn {
            width: 100%;
            background: transparent !important;
            border: 1px solid #444 !important;
            color: #ddd !important;
        }
        a.keycloak-btn.keycloak-only {
            background: #d4d4d4 !important; color: #181818 !important; border-color: #d4d4d4 !important; margin-top: 0;
        }
        .keycloak-note {
            text-align: center; color: #9a9a9a; font-size: .85rem; margin-top: .6rem;
        }
        a.keycloak-btn {
            display: flex; align-items: center; justify-content: center; gap: .5rem; text-decoration: none; margin-top: .6rem;
            width: 100%; padding: 0.75rem; border-radius: 0.375rem; font-size: 1rem; font-weight: 500;
        }
        .passkey-btn i {
            margin-right: .4rem;
        }
        .twofa-note {
            margin-bottom: 1rem;
            color: #b0b0b0;
            font-size: .95rem;
            line-height: 1.4;
        }
        .twofa-restart {
            margin-top: 1rem;
            text-align: center;
            font-size: .9rem;
        }
        .twofa-restart a {
            color: #9e9e9e;
        }
        #code {
            letter-spacing: .2em;
            font-size: 1.2rem;
            text-align: center;
        }
        .remember-me {
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        button {
            background-color: #d4d4d4;
            color: #181818;
            padding: 0.75rem;
            border: none;
            border-radius: 0.375rem;
            font-size: 1rem;
            font-weight: 500;
            cursor: pointer;
            transition: background-color 0.2s;
        }
        button:hover {
            background-color: #f0f0f0;
        }
        .loading {
            text-align: center;
            padding: 1rem;
            color: #9e9e9e;
        }
    </style>
</head>
<body>
    <div class="login-container">
        <div class="logo">
            <h1><i class="fas fa-home"></i> HomeIO</h1>
        </div>
        <div class="error-message" id="error-message">
            <?php echo htmlspecialchars($error); ?>
        </div>
        <?php if (demoMode()): ?>
        <!-- The public demo: a sign-in that lets everyone in (shared/demo.php) -->
        <form id="login-form" method="POST" action="login.php">
            <p class="twofa-note">This is a <strong>demo</strong> with made-up rooms and devices, separate from any real home.
                Switch things on and off as you like; settings are read-only and everything resets every 30 minutes.</p>
            <div class="input-group">
                <label for="username">Username</label>
                <input type="text" id="username" name="username" value="demo" readonly>
            </div>
            <div class="input-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" value="demo-password" readonly>
            </div>
            <button type="submit" autofocus>Enter the demo</button>
            <p class="twofa-restart"><a href="https://github.com/RotorCoder/HomeIO">HomeIO on GitHub</a></p>
        </form>
        <?php elseif ($pending): ?>
        <!-- Two-factor: the code step (shared/totp.php) -->
        <form id="login-form" method="POST" action="login.php" autocomplete="off">
            <p class="twofa-note">Enter the 6-digit code from your authenticator app for <strong><?php echo htmlspecialchars($pending['username']); ?></strong>,
                or one of your backup codes.</p>
            <div class="input-group">
                <label for="code">Code</label>
                <input type="text" id="code" name="code" required autofocus inputmode="numeric" autocomplete="one-time-code"
                       maxlength="11" pattern="[0-9A-Za-z\- ]*">
            </div>
            <button type="submit">Verify</button>
            <p class="twofa-restart"><a href="login.php?restart=1">Sign in as someone else</a></p>
        </form>
        <?php else: ?>
        <?php if ($localForm): ?>
        <form id="login-form" method="POST" action="login.php">
            <div class="input-group">
                <label for="username">Username</label>
                <input type="text" id="username" name="username" required>
            </div>
            <div class="input-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" required>
            </div>
            <div class="remember-me">
                <input type="checkbox" id="remember_me" name="remember_me" value="1">
                <label for="remember_me">Remember me</label>
            </div>
            <button type="submit">Log In</button>
        </form>
        <!-- Passkeys (passkey.php, js/webauthn.js): the device's own lock instead of a password and code -->
        <div class="passkey-login" id="passkey-login" hidden>
            <div class="passkey-or"><span>or</span></div>
            <button type="button" class="passkey-btn" id="passkey-btn"><i class="fas fa-fingerprint"></i> Sign in with a passkey</button>
        </div>
        <script src="js/webauthn.js?v=202612191215"></script>
        <script src="js/login.js?v=202612202100"></script>
        <?php endif; ?>
        <?php if ($oidcOn): ?>
        <!-- Keycloak (OpenID Connect; shared/oidc.php, oidc-login.php): the realm's own sign-in, with its second factor -->
        <div class="passkey-login">
            <a class="passkey-btn keycloak-btn<?= $localForm ? '' : ' keycloak-only' ?>" href="oidc-login.php"><i class="fas fa-key"></i> Sign in with Keycloak</a>
            <?php if (!$localForm): ?><p class="keycloak-note">Your password and authenticator code, or a passkey.</p><?php endif; ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
    
</body>
</html>