<?php
// error.php - Custom error handler for HomeIO
session_start();

// Get error code from URL parameter or default to 404
$error_code = isset($_GET['code']) ? intval($_GET['code']) : 404;

// Set the appropriate HTTP response code
http_response_code($error_code);

// Define error messages and descriptions
$error_data = [
    403 => [
        'title' => 'Access Forbidden',
        'message' => 'You don\'t have permission to access this resource.',
        'icon' => 'fa-ban',
        'color' => '#e74c3c'
    ],
    404 => [
        'title' => 'Page Not Found',
        'message' => 'The page you requested could not be found.',
        'icon' => 'fa-question-circle',
        'color' => '#9e9e9e'
    ],
    500 => [
        'title' => 'Server Error',
        'message' => 'Something went wrong on our end. Please try again later.',
        'icon' => 'fa-exclamation-triangle',
        'color' => '#e67e22'
    ]
];

// Use default data if error code is not defined
if (!isset($error_data[$error_code])) {
    $error_code = 500;
}

$error = $error_data[$error_code];
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#181818">
    <title><?php echo $error['title']; ?> - HomeIO</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g" crossorigin="anonymous">
    <link rel="apple-touch-icon" sizes="180x180" href="/homeio/assets/images/apple-touch-icon.png">
    <link rel="icon" type="image/png" sizes="32x32" href="/homeio/assets/images/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/homeio/assets/images/favicon-16x16.png">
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
        .error-container {
            background-color: #242424;
            border: 1px solid #3a3a3a;
            border-radius: 8px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.4);
            padding: 2rem;
            width: 100%;
            max-width: 500px;
            text-align: center;
        }
        .error-icon {
            font-size: 4rem;
            margin-bottom: 1.5rem;
            color: <?php echo $error['color']; ?>;
        }
        .error-title {
            font-size: 2rem;
            color: #e6e6e6;
            margin-bottom: 1rem;
        }
        .error-code {
            font-size: 1.2rem;
            color: #9e9e9e;
            margin-bottom: 1.5rem;
        }
        .error-message {
            font-size: 1.1rem;
            color: #c8c8c8;
            margin-bottom: 2rem;
            line-height: 1.5;
        }
        .back-link {
            display: inline-block;
            background-color: #d4d4d4;
            color: #181818;
            padding: 0.75rem 1.5rem;
            border-radius: 0.375rem;
            text-decoration: none;
            font-weight: 500;
            transition: background-color 0.2s;
        }
        .back-link:hover {
            background-color: #f0f0f0;
        }
        .links {
            margin-top: 1.5rem;
            display: flex;
            justify-content: center;
            gap: 1rem;
        }
        .links a {
            color: #e6e6e6;
            text-decoration: none;
        }
        .links a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <div class="error-container">
        <div class="error-icon">
            <i class="fas <?php echo $error['icon']; ?>"></i>
        </div>
        <h1 class="error-title"><?php echo $error['title']; ?></h1>
        <div class="error-code">Error <?php echo $error_code; ?></div>
        <p class="error-message"><?php echo $error['message']; ?></p>
        
        <a href="/homeio/" class="back-link">Go to Homepage</a>
        
        <div class="links">
            <?php if (isset($_SESSION['user_id'])): ?>
                <a href="/homeio/logout.php">Log Out</a>
            <?php else: ?>
                <a href="/homeio/login.php">Log In</a>
            <?php endif; ?>
            
            <?php if (isset($_SERVER['HTTP_REFERER'])): ?>
                <a href="<?php echo htmlspecialchars($_SERVER['HTTP_REFERER']); ?>">Go Back</a>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>