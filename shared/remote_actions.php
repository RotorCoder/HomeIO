<?php
// Remote buttons can run several actions. remote_button_mappings keeps one row per action, numbered by
// `position` (0 = the first action, and the row an unmapped button is registered with). remote_buttons
// records the first action a press ran in target_type/target_id/command and any others in extra_actions.

function ensureRemoteActionSchema($pdo) {
    static $done = false;
    if ($done) return;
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
    $done = true;
}
