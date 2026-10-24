<?php
// scripts/set-password.php - set a HomeIO user's password from the server shell
// Usage: php scripts/set-password.php <username> [--admin] [--create]

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../auth.php';

$args = array_slice($argv, 1);
$username = $args[0] ?? '';
$makeAdmin = in_array('--admin', $args, true);
$create = in_array('--create', $args, true);

if ($username === '' || $username[0] === '-') {
    fwrite(STDERR, "Usage: php scripts/set-password.php <username> [--admin] [--create]\n");
    exit(1);
}

$stmt = authDb()->prepare("SELECT id FROM users WHERE username = ?");
$stmt->execute([$username]);
$userId = $stmt->fetchColumn();

if (!$userId && !$create) {
    fwrite(STDERR, "No user '$username'. Add --create to create it.\n");
    exit(1);
}

function readHidden($prompt) {
    fwrite(STDOUT, $prompt);
    shell_exec('stty -echo');
    $value = rtrim(fgets(STDIN), "\r\n");
    shell_exec('stty echo');
    fwrite(STDOUT, "\n");
    return $value;
}

$password = readHidden('New password: ');
if (strlen($password) < 12) {
    fwrite(STDERR, "Password must be at least 12 characters.\n");
    exit(1);
}
if (readHidden('Repeat password: ') !== $password) {
    fwrite(STDERR, "Passwords do not match.\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
if ($userId) {
    authDb()->prepare("UPDATE users SET password = ?" . ($makeAdmin ? ", is_admin = 1" : "") . " WHERE id = ?")
        ->execute([$hash, $userId]);
    // Changing a password signs out every remembered device
    authDb()->prepare("UPDATE user_sessions SET is_active = 0 WHERE user_id = ?")->execute([$userId]);
} else {
    authDb()->prepare("INSERT INTO users (username, password, is_admin) VALUES (?, ?, ?)")
        ->execute([$username, $hash, $makeAdmin ? 1 : 0]);
}

echo "Password set for '$username'.\n";
