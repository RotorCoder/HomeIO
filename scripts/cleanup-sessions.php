<?php
// cleanup-sessions.php - Run nightly from /etc/cron.d/homeio-cleanup
require_once __DIR__ . '/../config/config.php';

try {
    $pdo = new PDO(
        "mysql:host={$config['db_config']['host']};dbname={$config['db_config']['dbname']};charset=utf8mb4",
        $config['db_config']['user'],
        $config['db_config']['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    
    // Delete expired sessions 
    $stmt = $pdo->prepare("
        DELETE FROM user_sessions 
        WHERE expires_at < NOW() OR 
              (is_active = 0 AND last_active_at < DATE_SUB(NOW(), INTERVAL 30 DAY))
    ");
    $stmt->execute();
    
    echo "Deleted " . $stmt->rowCount() . " expired sessions.\n";

    // Failed logins only matter for the throttling window
    $stmt = $pdo->prepare("DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY");
    $stmt->execute();
    echo "Deleted " . $stmt->rowCount() . " old failed login attempts.\n";

    // Login audit history is kept for 90 days
    $stmt = $pdo->prepare("DELETE FROM login_history WHERE attempted_at < NOW() - INTERVAL 90 DAY");
    $stmt->execute();
    echo "Deleted " . $stmt->rowCount() . " old login history entries.\n";
    
} catch (PDOException $e) {
    echo "Error cleaning up sessions: " . $e->getMessage() . "\n";
}