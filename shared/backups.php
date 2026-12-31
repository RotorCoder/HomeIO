<?php
// backups.php - The Server page's Backups tab (js/server.js): the nightly backups, their copies here and on Backblaze
// B2, and what the off-site package holds. The backup folders are root's, so /usr/local/sbin/homeio-backup-report
// (deploy/backup) lists them into a report whenever a backup finishes; each run's own result and the cron schedule are
// read live here. Copies kept and expiry follow the backup scripts and the bucket's lifecycle rule.

const BACKUP_LATE_HOURS = 26;  // nightly: no new copy for longer than this counts as late

// A nightly cron job's time today or tomorrow, whichever is next (unix); null if it isn't scheduled
function backupNextRun($cronFile) {
    foreach (is_readable($cronFile) ? file($cronFile, FILE_IGNORE_NEW_LINES) : [] as $line) {
        if (preg_match('/^(\d+) (\d+) \* \* \* /', $line, $m)) {
            $today = strtotime(sprintf('today %02d:%02d', $m[2], $m[1]));
            return $today > time() ? $today : strtotime(sprintf('tomorrow %02d:%02d', $m[2], $m[1]));
        }
    }
    return null;
}

function backupStatus() {
    $json = fn($file) => is_readable($file) ? json_decode((string)file_get_contents($file), true) : null;
    $report = $json('/var/lib/homeio-backups/report.json');
    if (!$report) return ['report_at' => null, 'backups' => []];

    $backup = function ($id, $label, $cron, $offsite, $status) use ($report) {
        $here = $report['local'][$id] ?? [];
        $away = $offsite ? ($report['remote'][$id] ?? null) : null;
        $newest = ($offsite ? $away : $here)[0] ?? null;
        $failed = ($status['state'] ?? '') === 'failed' && $status['at'] > ($newest['at'] ?? 0);
        return [
            'id' => $id, 'label' => $label, 'next' => backupNextRun("/etc/cron.d/$cron"),
            'last' => $newest['at'] ?? null, 'size' => $newest['size'] ?? null,
            'state' => $failed ? 'failed' : (!$newest || time() - $newest['at'] > BACKUP_LATE_HOURS * 3600 ? 'late' : 'ok'),
            'error' => $failed ? (string)($status['error'] ?? '') : null,
            'here' => $here, 'away' => $away, 'offsite' => $offsite,
        ];
    };
    $contents = $report['contents'] ?? null;
    unset($contents['key']);
    return [
        'report_at' => $report['at'], 'remote_at' => $report['remote_at'] ?? null, 'remote_error' => $report['remote_error'] ?? null,
        'backups' => [
            $backup('database', 'HomeIO database', 'homeio-db-backup', false, null),
            $backup('offsite', 'HomeIO off-site', 'homeio-offsite-backup', true, $json('/var/lib/homeio-security/offsite.json')),
            $backup('suite', 'Heron Suite', 'business-suite-backup', true, $json('/var/lib/business-suite/backup.json')),
        ],
        'contents' => $contents,
    ];
}
