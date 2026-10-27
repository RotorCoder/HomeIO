<?php
// login.php
require_once __DIR__ . '/auth.php';

// Already logged in (or restored from a remember-me cookie)
if (authCurrentUser()) {
    header('Location: index.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $rememberMe = isset($_POST['remember_me']);

    if ($username === '' || $password === '') {
        $error = 'Username and password are required';
    } else {
        try {
            $user = authAttemptLogin($username, $password, $error);
            if ($user) {
                authLoginUser($user);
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
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g" crossorigin="anonymous">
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
    </div>
    
</body>
</html>