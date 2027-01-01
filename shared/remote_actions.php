<?php
// Remote buttons can run several actions. remote_button_mappings keeps one row per action, numbered by
// `position` (0 = the first action, and the row an unmapped button is registered with). remote_buttons
// records the first action a press ran in target_type/target_id/command and any others in extra_actions.

require_once __DIR__ . '/schema_cache.php';  // ensure*() run once (not every request)
function ensureRemoteActionSchema($pdo) {
    static $done = false;
    if ($done) return;
    if (schemaReady(__FUNCTION__, __FILE__)) {  // already run (shared/schema_cache.php)
        $done = true;
        return;
    }
    $hasPosition = $pdo->query("
        SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'remote_button_mappings' AND column_name = 'position'
    ")->fetchColumn();
    if (!$hasPosition) {
        $pdo->exec("ALTER TABLE remote_button_mappings
            ADD COLUMN position TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER button_number,
            DROP INDEX IF EXISTS unique_button,
            ADD UNIQUE KEY unique_button_action (remote_name, button_number, position)");
    }
    $pdo->exec("ALTER TABLE remote_buttons ADD COLUMN IF NOT EXISTS extra_actions TEXT NULL AFTER command");
    // When it was pressed, to the millisecond (Activity shows it)
    $pdo->exec("ALTER TABLE remote_buttons MODIFY `timestamp` DATETIME(3) DEFAULT CURRENT_TIMESTAMP(3)");
    // A button can also start a scene (shared/scenes.php): target_type and command_name 'scene'
    $pdo->exec("ALTER TABLE remote_button_mappings MODIFY target_type ENUM('device','group','scene') NULL,
        MODIFY command_name ENUM('toggle','turn','brightness','scene') NOT NULL");
    $done = true;
    schemaMarkReady(__FUNCTION__, __FILE__);
}
